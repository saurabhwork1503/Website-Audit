<?php

declare(strict_types=1);

class ScanRunner
{
    public const CATEGORIES = [
        'availability' => 'Availability',
        'ssl_security' => 'SSL & Security',
        'seo' => 'SEO',
        'performance' => 'Performance',
        'mobile' => 'Mobile & Responsive',
        'forms' => 'Forms & Functionality',
        'contact' => 'Contact & Business Info',
        'tracking' => 'Tracking & Marketing',
        'wordpress' => 'WordPress',
        'shopify' => 'Shopify',
        'post_launch' => 'Post-Launch Checklist',
    ];

    public static function pipelineLabels(): array
    {
        return array_values(self::CATEGORIES);
    }

    public static function runNextStep(int $scanId): array
    {
        @set_time_limit(60);

        $scan = Scan::find($scanId);
        if (!$scan) return ['ok' => false, 'message' => 'Scan not found'];

        if (in_array($scan['status'], ['completed', 'failed', 'cancelled'], true)) {
            return ['ok' => true, 'status' => $scan['status'], 'message' => 'Scan already finished'];
        }

        $auditMode = $scan['audit_mode'] ?? 'one_page';

        if ($auditMode === 'full_website') {
            if ($scan['status'] === 'pending') {
                Scan::update($scanId, [
                    'status' => 'discovering',
                    'started_at' => now_sql(),
                    'current_check' => 'Discovery: starting sitemap detection...',
                    'current_url' => $scan['normalized_url'],
                    'progress' => 1,
                    'estimated_seconds' => 60,
                    'discovery_step_index' => 0,
                ]);
                $scan = Scan::find($scanId);
            }

            if (($scan['status'] ?? '') === 'discovering') {
                return SitemapDiscoveryService::runNextStep($scanId);
            }

            if (($scan['status'] ?? '') === 'needs_sitemap') {
                return ['ok' => true, 'status' => 'needs_sitemap', 'message' => 'Waiting for sitemap URL or crawl option.'];
            }

            return self::runNextFullWebsiteStep($scanId, $scan);
        }

        return self::runNextSinglePageStep($scanId, $scan);
    }

    private static function runNextSinglePageStep(int $scanId, array $scan): array
    {
        try {
            if (($scan['status'] ?? '') === 'pending') {
                Scan::update($scanId, [
                    'status' => 'running',
                    'started_at' => now_sql(),
                    'current_check' => 'Fetching website...',
                    'current_url' => $scan['normalized_url'],
                    'progress' => 1,
                    'estimated_seconds' => 90,
                    'total_urls' => 1,
                    'completed_urls' => 0,
                    'total_checks' => count(self::CATEGORIES),
                    'completed_checks' => 0,
                ]);
                $scan = Scan::find($scanId);
            }

            $cache = json_decode((string)($scan['fetch_cache'] ?? ''), true);
            if (!$cache) {
                Scan::update($scanId, [
                    'current_check' => 'Fetching website HTML and headers...',
                    'current_url' => $scan['normalized_url'],
                    'progress' => 2,
                    'estimated_seconds' => 90,
                ]);
                $fetcher = new HttpFetchService($scan['normalized_url']);
                $fetcher->fetchAll();
                $cache = $fetcher->toCache();
                Scan::update($scanId, [
                    'fetch_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'progress' => 5,
                    'estimated_seconds' => 80,
                ]);
                $scan = Scan::find($scanId);
            }

            $fetcher = HttpFetchService::fromCache($scan['normalized_url'], $cache);
            $pipeline = self::fullPipeline($fetcher);
            $total = count($pipeline);
            $idx = (int)($scan['step_index'] ?? 0);

            if ($idx >= $total) return self::completeScan($scanId);

            $step = $pipeline[$idx];
            $label = $step['label'];

            Scan::update($scanId, [
                'current_check' => "Checking {$label}...",
                'current_url' => $scan['normalized_url'],
                'progress' => max(5, (int)round(($idx / $total) * 90)),
                'estimated_seconds' => max(5, ($total - $idx) * 8),
            ]);

            $results = self::runServiceSafely($step['service'], $step['key'], $label);
            self::saveResults($scanId, $results, $idx * 100, $scan['normalized_url']);

            $newIndex = $idx + 1;
            $progress = (int)round(($newIndex / $total) * 95);

            Scan::update($scanId, [
                'step_index' => $newIndex,
                'completed_checks' => $newIndex,
                'completed_urls' => $newIndex >= $total ? 1 : 0,
                'progress' => $progress,
                'estimated_seconds' => max(0, ($total - $newIndex) * 8),
                'current_check' => $newIndex >= $total ? 'Finalising report...' : 'Waiting for next check...',
                'current_url' => $scan['normalized_url'],
            ]);

            if ($newIndex >= $total) return self::completeScan($scanId);

            return ['ok' => true, 'status' => 'running', 'step' => $label, 'progress' => $progress];
        } catch (Throwable $e) {
            return self::failScan($scanId, $e);
        }
    }

    private static function runNextFullWebsiteStep(int $scanId, array $scan): array
    {
        try {
            $urls = json_decode((string)($scan['discovered_urls'] ?? ''), true);
            $urls = is_array($urls) ? array_values(array_filter($urls)) : [];
            if (!$urls) throw new RuntimeException('No discovered URLs found for full website audit.');

            $plan = json_decode((string)($scan['audit_plan'] ?? ''), true);
            if (!is_array($plan) || !$plan) {
                $plan = self::buildFullWebsiteAuditPlan($urls);
                Scan::update($scanId, [
                    'audit_plan' => json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'total_checks' => count($plan),
                ]);
                $scan = Scan::find($scanId);
            }

            $totalSteps = count($plan);
            $globalIndex = (int)($scan['step_index'] ?? 0);
            if ($globalIndex >= $totalSteps) return self::completeScan($scanId);

            $task = $plan[$globalIndex];
            $currentUrl = $task['url'] ?? $scan['normalized_url'];
            $urlIndex = (int)($task['url_index'] ?? 0);
            $categoryKey = $task['category'] ?? 'availability';
            $label = self::CATEGORIES[$categoryKey] ?? $categoryKey;
            $isInternal = empty($task['is_home']);

            $cacheWrapper = json_decode((string)($scan['fetch_cache'] ?? ''), true);
            $cache = null;
            if (is_array($cacheWrapper) && ($cacheWrapper['url'] ?? '') === $currentUrl && isset($cacheWrapper['cache'])) {
                $cache = $cacheWrapper['cache'];
            }

            if (!$cache) {
                Scan::update($scanId, [
                    'current_check' => 'Full audit: fetching page ' . ($urlIndex + 1) . '/' . count($urls),
                    'current_url' => $currentUrl,
                    'progress' => self::fullProgress($globalIndex, $totalSteps),
                    'estimated_seconds' => self::etaForFullAudit($globalIndex, $totalSteps),
                    'completed_urls' => self::completedUrlsFromPlan($plan, $globalIndex),
                    'completed_checks' => $globalIndex,
                ]);
                $fetcher = new HttpFetchService($currentUrl);
                $fetcher->fetchAll();
                $cache = $fetcher->toCache();
                Scan::update($scanId, [
                    'fetch_cache' => json_encode(['url' => $currentUrl, 'cache' => $cache], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'current_url' => $currentUrl,
                ]);
            }

            $fetcher = HttpFetchService::fromCache($currentUrl, $cache);
            $service = self::serviceForCategory($fetcher, $categoryKey, $isInternal);

            Scan::update($scanId, [
                'current_check' => 'Full audit: page ' . ($urlIndex + 1) . '/' . count($urls) . ' - checking ' . $label,
                'current_url' => $currentUrl,
                'progress' => self::fullProgress($globalIndex, $totalSteps),
                'estimated_seconds' => self::etaForFullAudit($globalIndex, $totalSteps),
                'completed_urls' => self::completedUrlsFromPlan($plan, $globalIndex),
                'completed_checks' => $globalIndex,
            ]);

            $results = self::runServiceSafely($service, $categoryKey, $label);
            self::saveResults($scanId, $results, $globalIndex * 100, $currentUrl);

            $newIndex = $globalIndex + 1;
            $newCompletedUrls = self::completedUrlsFromPlan($plan, $newIndex);
            $nextUrl = $plan[$newIndex]['url'] ?? null;
            $updates = [
                'step_index' => $newIndex,
                'completed_checks' => $newIndex,
                'completed_urls' => $newCompletedUrls,
                'progress' => self::fullProgress($newIndex, $totalSteps),
                'estimated_seconds' => self::etaForFullAudit($newIndex, $totalSteps),
                'current_check' => $newIndex >= $totalSteps ? 'Finalising full website report...' : 'Waiting for next check...',
                'current_url' => $currentUrl,
            ];

            if ($nextUrl !== $currentUrl) $updates['fetch_cache'] = null;
            Scan::update($scanId, $updates);

            if ($newIndex >= $totalSteps) return self::completeScan($scanId);

            return [
                'ok' => true,
                'status' => 'running',
                'step' => $label,
                'progress' => $updates['progress'],
                'current_url' => $currentUrl,
                'completed_urls' => $newCompletedUrls,
                'total_urls' => count($urls),
            ];
        } catch (Throwable $e) {
            return self::failScan($scanId, $e);
        }
    }

    public static function buildFullWebsiteAuditPlan(array $urls): array
    {
        $plan = [];
        $urls = array_values(array_filter($urls));
        foreach ($urls as $urlIndex => $url) {
            $isHome = $urlIndex === 0;
            $keys = $isHome ? array_keys(self::CATEGORIES) : self::internalPipelineKeysForUrl($url);
            foreach ($keys as $key) {
                $plan[] = [
                    'url' => $url,
                    'url_index' => $urlIndex,
                    'category' => $key,
                    'is_home' => $isHome,
                ];
            }
        }
        return $plan;
    }

    private static function internalPipelineKeysForUrl(string $url): array
    {
        $keys = (array)app_config('crawler.internal_page_checks', ['availability', 'seo', 'mobile']);
        $path = strtolower((string)(parse_url($url, PHP_URL_PATH) ?? ''));
        if (preg_match('#/(contact|contact-us|enquiry|inquiry|rfq|quote|request|career|careers|apply)#i', $path)) {
            $keys[] = 'forms';
            $keys[] = 'contact';
        }
        $ordered = [];
        foreach (array_keys(self::CATEGORIES) as $key) {
            if (in_array($key, $keys, true)) $ordered[] = $key;
        }
        return array_values(array_unique($ordered));
    }

    private static function completedUrlsFromPlan(array $plan, int $completedSteps): int
    {
        if ($completedSteps <= 0 || !$plan) return 0;
        $lastStepByUrl = [];
        foreach ($plan as $idx => $task) {
            $u = (string)($task['url'] ?? '');
            if ($u !== '') $lastStepByUrl[$u] = $idx;
        }
        $count = 0;
        foreach ($lastStepByUrl as $lastIdx) {
            if ($lastIdx < $completedSteps) $count++;
        }
        return $count;
    }

    private static function fullProgress(int $completedSteps, int $totalSteps): int
    {
        if ($totalSteps <= 0) return 20;
        return min(99, 20 + (int)round(($completedSteps / $totalSteps) * 78));
    }

    private static function etaForFullAudit(int $completedSteps, int $totalSteps): int
    {
        $remaining = max(0, $totalSteps - $completedSteps);
        return $remaining * 4;
    }

    public static function statusPayload(int $scanId): array
    {
        $scan = Scan::find($scanId);
        if (!$scan) return ['ok' => false, 'message' => 'Scan not found'];

        $discoveredUrls = json_decode((string)($scan['discovered_urls'] ?? ''), true);
        $discoveredCount = is_array($discoveredUrls) ? count($discoveredUrls) : 0;
        $discoveryCache = json_decode((string)($scan['discovery_cache'] ?? ''), true);

        return [
            'ok' => true,
            'status' => $scan['status'],
            'audit_mode' => $scan['audit_mode'] ?? 'one_page',
            'progress' => (int)($scan['progress'] ?? 0),
            'estimated_secs' => (int)($scan['estimated_seconds'] ?? 0),
            'current_check' => $scan['current_check'] ?? '',
            'current_url' => $scan['current_url'] ?? $scan['normalized_url'],
            'overall_score' => $scan['overall_score'] !== null ? (int)$scan['overall_score'] : null,
            'category_counts' => Scan::categoryCounts($scanId),
            'recent_results' => ScanResult::recentForScan($scanId, 10),
            'total_urls' => (int)($scan['total_urls'] ?? ($discoveredCount ?: 1)),
            'completed_urls' => (int)($scan['completed_urls'] ?? 0),
            'total_checks' => (int)($scan['total_checks'] ?? 0),
            'completed_checks' => (int)($scan['completed_checks'] ?? 0),
            'discovered_urls_count' => $discoveredCount,
            'discovery_messages' => is_array($discoveryCache) ? ($discoveryCache['messages'] ?? []) : [],
            'error_message' => $scan['error_message'] ?? '',
            'redirect' => ($scan['status'] ?? '') === 'completed' ? 'report.php?id=' . $scanId : null,
        ];
    }

    private static function fullPipeline(HttpFetchService $fetcher): array
    {
        $items = [];
        foreach (array_keys(self::CATEGORIES) as $key) {
            $items[] = [
                'key' => $key,
                'label' => self::CATEGORIES[$key],
                'service' => self::serviceForCategory($fetcher, $key, false),
            ];
        }
        return $items;
    }

    private static function serviceForCategory(HttpFetchService $fetcher, string $key, bool $isInternal): BaseCheckService
    {
        return match ($key) {
            'availability' => $isInternal ? new PageAvailabilityLiteService($fetcher) : new AvailabilityService($fetcher),
            'ssl_security' => new SslSecurityService($fetcher),
            'seo' => $isInternal ? new PageSeoLiteService($fetcher) : new SeoService($fetcher),
            'performance' => new PerformanceService($fetcher),
            'mobile' => new MobileService($fetcher),
            'forms' => new FormsService($fetcher),
            'contact' => new ContactService($fetcher),
            'tracking' => new TrackingService($fetcher),
            'wordpress' => new WordPressService($fetcher),
            'shopify' => new ShopifyService($fetcher),
            'post_launch' => new PostLaunchService($fetcher),
            default => new PageAvailabilityLiteService($fetcher),
        };
    }

    private static function runServiceSafely(BaseCheckService $service, string $categoryKey, string $label): array
    {
        try {
            return $service->run();
        } catch (Throwable $e) {
            error_log("Check service failed ({$label}): " . $e->getMessage());
            return [[
                'category' => $categoryKey,
                'check_name' => $label,
                'status' => 'warning',
                'priority' => 'medium',
                'summary' => 'This check could not be completed automatically.',
                'details' => $e->getMessage(),
                'recommendation' => 'Re-run the scan or review this item manually.',
                'raw_value' => null,
            ]];
        }
    }

    private static function saveResults(int $scanId, array $results, int $sortBase, ?string $pageUrl = null): void
    {
        foreach ($results as $idx => $result) {
            $details = $result['details'] ?? '';
            if ($pageUrl) $details = trim("Page URL: {$pageUrl}\n" . $details);
            ScanResult::create([
                'scan_id' => $scanId,
                'page_url' => $pageUrl,
                'category' => $result['category'],
                'check_name' => $result['check_name'],
                'status' => $result['status'],
                'priority' => $result['priority'] ?? 'medium',
                'summary' => $result['summary'] ?? '',
                'details' => $details,
                'recommendation' => $result['recommendation'] ?? '',
                'raw_value' => $result['raw_value'] ?? null,
                'sort_order' => $sortBase + $idx,
            ]);
        }
    }

    private static function completeScan(int $scanId): array
    {
        $score = Scan::calculateOverallScore($scanId);
        $scan = Scan::find($scanId);
        $totalUrls = (int)($scan['total_urls'] ?? 1);
        $totalChecks = (int)($scan['total_checks'] ?? count(self::CATEGORIES));
        Scan::update($scanId, [
            'status' => 'completed',
            'progress' => 100,
            'overall_score' => $score,
            'current_check' => null,
            'estimated_seconds' => 0,
            'completed_urls' => $totalUrls,
            'completed_checks' => $totalChecks,
            'completed_at' => now_sql(),
        ]);
        return ['ok' => true, 'status' => 'completed', 'progress' => 100, 'score' => $score];
    }

    private static function failScan(int $scanId, Throwable $e): array
    {
        error_log('Scan #' . $scanId . ' failed: ' . $e->getMessage());
        Scan::update($scanId, [
            'status' => 'failed',
            'error_message' => $e->getMessage(),
            'completed_at' => now_sql(),
        ]);
        return ['ok' => false, 'status' => 'failed', 'message' => $e->getMessage()];
    }
}
