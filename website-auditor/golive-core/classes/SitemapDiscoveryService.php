<?php

declare(strict_types=1);

class SitemapDiscoveryService
{
    private string $rootUrl;
    private string $baseUrl;
    private string $host;
    private int $maxPages;
    private int $maxDepth;
    private int $maxSitemaps;
    private int $timeout;
    private int $pagesPerCrawlStep;
    private HttpFetchService $http;

    private const COMMON_SITEMAPS = [
        '/sitemap.xml',
        '/sitemap_index.xml',
        '/sitemap-index.xml',
        '/page-sitemap.xml',
        '/post-sitemap.xml',
        '/product-sitemap.xml',
        '/collections/sitemap.xml',
    ];

    private const EXCLUDED_EXTENSIONS = [
        'jpg','jpeg','png','gif','svg','webp','avif','ico','bmp','tif','tiff',
        'pdf','doc','docx','xls','xlsx','ppt','pptx','zip','rar','7z','tar','gz',
        'css','js','map','json','txt','mp4','webm','mov','avi','mp3','wav','woff','woff2','ttf','eot'
    ];

    public function __construct(string $rootUrl)
    {
        $this->rootUrl = normalize_url($rootUrl);
        $parts = parse_url($this->rootUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $this->host = strtolower($parts['host'] ?? '');
        $this->baseUrl = $scheme . '://' . $this->host;
        $this->maxPages = max(1, (int)app_config('crawler.max_pages', 100));
        $this->maxDepth = max(0, (int)app_config('crawler.max_depth', 3));
        $this->maxSitemaps = max(1, (int)app_config('crawler.max_sitemaps', 50));
        $this->timeout = max(3, (int)app_config('crawler.timeout', 6));
        $this->pagesPerCrawlStep = max(1, (int)app_config('crawler.pages_per_crawl_step', 1));
        $this->http = new HttpFetchService($this->baseUrl);
    }

    public static function runNextStep(int $scanId): array
    {
        // Keep each AJAX call short. Long work is split into multiple requests.
        @set_time_limit(30);
        $scan = Scan::find($scanId);
        if (!$scan) return ['ok' => false, 'message' => 'Scan not found'];

        $service = new self($scan['normalized_url']);
        $cache = $service->decodeCache($scan['discovery_cache'] ?? null);
        $step = (int)($scan['discovery_step_index'] ?? ($cache['step_index'] ?? 0));

        try {
            return match ($step) {
                0 => $service->readRobotsStep($scanId, $cache),
                1 => $service->checkCommonSitemapsStep($scanId, $cache),
                2 => $service->parseSitemapsStep($scanId, $cache),
                3 => $service->finaliseSitemapStep($scanId, $cache),
                10 => $service->crawlHomepageStep($scanId, $cache),
                11 => $service->finaliseCrawlStep($scanId, $cache),
                default => $service->invalidDiscoveryStep($scanId),
            };
        } catch (Throwable $e) {
            error_log('Discovery #' . $scanId . ' failed: ' . $e->getMessage());
            Scan::update($scanId, [
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => now_sql(),
            ]);
            return ['ok' => false, 'status' => 'failed', 'message' => $e->getMessage()];
        }
    }

    private function invalidDiscoveryStep(int $scanId): array
    {
        Scan::update($scanId, [
            'status' => 'failed',
            'error_message' => 'Invalid discovery step.',
            'completed_at' => now_sql(),
        ]);
        return ['ok' => false, 'status' => 'failed', 'message' => 'Invalid discovery step'];
    }

    private function defaultCache(array $cache = []): array
    {
        return array_merge([
            'step_index' => 0,
            'robots_url' => $this->baseUrl . '/robots.txt',
            'sitemap_candidates' => [],
            'valid_sitemaps' => [],
            'manual_sitemap_url' => null,
            'discovered_urls' => [],
            'crawl_urls' => [],
            'crawl_queue' => [],
            'crawl_seen' => [],
            'crawl_found' => [],
            'crawl_processed_pages' => 0,
            'messages' => [],
        ], $cache);
    }

    private function decodeCache(?string $raw): array
    {
        $data = $raw ? json_decode((string)$raw, true) : [];
        return $this->defaultCache(is_array($data) ? $data : []);
    }

    private function saveDiscoveryCache(int $scanId, array $cache, int $step, int $progress, string $message, int $eta = 30, ?string $currentUrl = null): void
    {
        $cache['step_index'] = $step;
        $update = [
            'status' => 'discovering',
            'discovery_step_index' => $step,
            'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'progress' => $progress,
            'estimated_seconds' => $eta,
            'current_check' => $message,
        ];
        if ($currentUrl !== null) $update['current_url'] = $currentUrl;
        Scan::update($scanId, $update);
    }

    private function readRobotsStep(int $scanId, array $cache): array
    {
        $cache = $this->defaultCache($cache);
        $robotsUrl = $this->baseUrl . '/robots.txt';
        [$body, $_headers, $code] = $this->http->curlGet($robotsUrl, true, $this->timeout);
        $cache['robots_status'] = $code;
        $cache['robots_url'] = $robotsUrl;

        if ($code >= 200 && $code < 300 && trim($body) !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
                if (preg_match('/^\s*Sitemap\s*:\s*(.+)\s*$/i', $line, $m)) {
                    $candidate = trim($m[1]);
                    if (filter_var($candidate, FILTER_VALIDATE_URL)) {
                        $cache['sitemap_candidates'][] = $candidate;
                    }
                }
            }
            $cache['messages'][] = 'robots.txt checked. Sitemap declarations found: ' . count($cache['sitemap_candidates']);
        } else {
            $cache['messages'][] = 'robots.txt not found or not readable.';
        }

        $cache['sitemap_candidates'] = array_values(array_unique($cache['sitemap_candidates']));
        $this->saveDiscoveryCache($scanId, $cache, 1, 8, 'Discovery: robots.txt checked. Checking common sitemap locations...', 35);
        return ['ok' => true, 'status' => 'discovering', 'progress' => 8];
    }

    private function checkCommonSitemapsStep(int $scanId, array $cache): array
    {
        $cache = $this->defaultCache($cache);
        foreach (self::COMMON_SITEMAPS as $path) {
            $cache['sitemap_candidates'][] = $this->baseUrl . $path;
        }
        if (!empty($cache['manual_sitemap_url'])) {
            $cache['sitemap_candidates'][] = $cache['manual_sitemap_url'];
        }
        $cache['sitemap_candidates'] = array_values(array_unique(array_filter($cache['sitemap_candidates'])));

        $valid = [];
        foreach ($cache['sitemap_candidates'] as $url) {
            [$body, $_headers, $code] = $this->http->curlGet($url, true, $this->timeout);
            if ($code >= 200 && $code < 300 && $this->looksLikeSitemap($body, $url)) {
                $valid[] = $url;
            }
            if (count($valid) >= $this->maxSitemaps) break;
        }

        $cache['valid_sitemaps'] = array_values(array_unique(array_merge($cache['valid_sitemaps'] ?? [], $valid)));
        $cache['messages'][] = 'Common sitemap locations checked. Valid sitemaps found: ' . count($cache['valid_sitemaps']);

        if (count($cache['valid_sitemaps']) === 0) {
            $cache['step_index'] = 2;
            Scan::update($scanId, [
                'status' => 'needs_sitemap',
                'discovery_step_index' => 2,
                'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'progress' => 28,
                'estimated_seconds' => 0,
                'current_check' => 'Sitemap not found automatically. Please enter sitemap URL manually or continue with homepage link crawling.',
            ]);
            return ['ok' => true, 'status' => 'needs_sitemap', 'progress' => 28];
        }

        $this->saveDiscoveryCache($scanId, $cache, 2, 35, 'Discovery: sitemap found. Parsing sitemap URLs...', 30);
        return ['ok' => true, 'status' => 'discovering', 'progress' => 35];
    }

    private function parseSitemapsStep(int $scanId, array $cache): array
    {
        $cache = $this->defaultCache($cache);
        $sitemaps = array_values(array_unique($cache['valid_sitemaps'] ?? []));
        if (!empty($cache['manual_sitemap_url'])) {
            array_unshift($sitemaps, $cache['manual_sitemap_url']);
            $sitemaps = array_values(array_unique($sitemaps));
        }

        if (!$sitemaps) {
            Scan::update($scanId, [
                'status' => 'needs_sitemap',
                'progress' => 28,
                'estimated_seconds' => 0,
                'current_check' => 'No sitemap URL available. Please enter sitemap manually or use homepage link crawling.',
                'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            return ['ok' => true, 'status' => 'needs_sitemap', 'progress' => 28];
        }

        [$urls, $parsedSitemaps, $rawUrlCount] = $this->parseSitemapUrls($sitemaps);
        $filteredUrls = $this->filterPageUrls($urls);
        $cache['valid_sitemaps'] = $parsedSitemaps;
        $cache['discovered_urls'] = $filteredUrls;
        $cache['messages'][] = 'Sitemap parsing completed. Raw URLs found: ' . $rawUrlCount . '. Page URLs prepared: ' . count($filteredUrls);

        if (count($filteredUrls) === 0) {
            $hint = $rawUrlCount > 0
                ? 'URLs were found in the sitemap but filtered out. The scanner now allows www/non-www variants, so this usually means the sitemap contains only non-page files or external URLs.'
                : 'No page URLs could be read from the sitemap. This can happen if the sitemap is blocked, returns HTML instead of XML, or the server is timing out.';
            $cache['step_index'] = 2;
            Scan::update($scanId, [
                'status' => 'needs_sitemap',
                'discovery_step_index' => 2,
                'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'progress' => 45,
                'estimated_seconds' => 0,
                'current_check' => 'Sitemap was checked but no valid page URLs were prepared. ' . $hint . ' Enter another sitemap or use homepage link crawling.',
            ]);
            return ['ok' => true, 'status' => 'needs_sitemap', 'progress' => 45];
        }

        $this->saveDiscoveryCache($scanId, $cache, 3, 65, 'Discovery: sitemap parsed. Filtering URLs and preparing audit queue...', 15, $filteredUrls[0] ?? $this->rootUrl);
        return ['ok' => true, 'status' => 'discovering', 'progress' => 65];
    }

    private function finaliseSitemapStep(int $scanId, array $cache): array
    {
        $cache = $this->defaultCache($cache);
        $urls = $this->filterPageUrls($cache['discovered_urls'] ?? []);
        if (!$urls) {
            Scan::update($scanId, [
                'status' => 'needs_sitemap',
                'progress' => 45,
                'estimated_seconds' => 0,
                'current_check' => 'No valid URLs available after filtering. Enter sitemap manually or use homepage crawling.',
            ]);
            return ['ok' => true, 'status' => 'needs_sitemap'];
        }
        return $this->prepareAuditQueue($scanId, $cache, $urls, 'Sitemap discovery completed. Starting full website audit...');
    }

    private function crawlHomepageStep(int $scanId, array $cache): array
    {
        $cache = $this->defaultCache($cache);
        if (empty($cache['crawl_queue'])) {
            $cache['crawl_queue'] = [[$this->rootUrl, 0]];
            $cache['crawl_seen'] = [];
            $cache['crawl_found'] = [];
            $cache['crawl_processed_pages'] = 0;
        }

        $processedThisStep = 0;
        $currentUrl = $this->rootUrl;
        $start = microtime(true);

        while (!empty($cache['crawl_queue']) && count($cache['crawl_found']) < $this->maxPages) {
            if ($processedThisStep >= $this->pagesPerCrawlStep) break;
            if ((microtime(true) - $start) > max(8, $this->timeout + 2)) break;

            $item = array_shift($cache['crawl_queue']);
            $url = is_array($item) ? (string)($item[0] ?? '') : (string)$item;
            $depth = is_array($item) ? (int)($item[1] ?? 0) : 0;
            $url = $this->normaliseDiscoveredUrl($url, $this->baseUrl);
            if (!$url || isset($cache['crawl_seen'][$url])) continue;

            $parts = parse_url($url);
            if (!$this->isSameRegistrableHost(strtolower($parts['host'] ?? ''), $this->host)) continue;
            $path = $parts['path'] ?? '/';
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($ext && in_array($ext, self::EXCLUDED_EXTENSIONS, true)) continue;

            $cache['crawl_seen'][$url] = true;
            $cache['crawl_found'][$url] = true;
            $cache['crawl_processed_pages'] = (int)($cache['crawl_processed_pages'] ?? 0) + 1;
            $currentUrl = $url;
            $processedThisStep++;

            Scan::update($scanId, [
                'current_url' => $currentUrl,
                'current_check' => 'Discovery: crawling internal page ' . count($cache['crawl_found']) . '/' . $this->maxPages,
                'estimated_seconds' => max(5, min(90, (count($cache['crawl_queue']) + 1) * $this->timeout)),
            ]);

            if ($depth >= $this->maxDepth) continue;
            [$body, $_headers, $code] = $this->http->curlGet($url, true, $this->timeout);
            if (!($code >= 200 && $code < 300) || trim($body) === '') continue;

            foreach ($this->extractLinks($body, $url) as $link) {
                $normalised = $this->normaliseDiscoveredUrl($link, $url);
                if (!$normalised || isset($cache['crawl_seen'][$normalised])) continue;
                $parts = parse_url($normalised);
                if (!$this->isSameRegistrableHost(strtolower($parts['host'] ?? ''), $this->host)) continue;
                $path = $parts['path'] ?? '/';
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if ($ext && in_array($ext, self::EXCLUDED_EXTENSIONS, true)) continue;
                if (count($cache['crawl_found']) + count($cache['crawl_queue']) >= ($this->maxPages * 3)) break;
                $cache['crawl_queue'][] = [$normalised, $depth + 1];
            }
        }

        $found = array_keys($cache['crawl_found']);
        $progress = min(64, 45 + (int)round((min(count($found), $this->maxPages) / $this->maxPages) * 19));

        if (empty($cache['crawl_queue']) || count($found) >= $this->maxPages) {
            $urls = $this->filterPageUrls($found);
            $cache['crawl_urls'] = $urls;
            $cache['messages'][] = 'Homepage internal crawl completed. URLs discovered: ' . count($urls);
            $this->saveDiscoveryCache($scanId, $cache, 11, 65, 'Discovery: homepage crawl completed. Preparing audit queue...', 15, $urls[0] ?? $this->rootUrl);
            return ['ok' => true, 'status' => 'discovering', 'progress' => 65];
        }

        $cache['messages'] = array_slice($cache['messages'], -10);
        $this->saveDiscoveryCache(
            $scanId,
            $cache,
            10,
            $progress,
            'Discovery: crawling internal links. Pages found: ' . count($found) . '. Queue: ' . count($cache['crawl_queue']) . '.',
            max(10, min(120, count($cache['crawl_queue']) * $this->timeout)),
            $currentUrl
        );
        return ['ok' => true, 'status' => 'discovering', 'progress' => $progress, 'current_url' => $currentUrl];
    }

    private function finaliseCrawlStep(int $scanId, array $cache): array
    {
        $cache = $this->defaultCache($cache);
        $urls = $this->filterPageUrls($cache['crawl_urls'] ?? array_keys($cache['crawl_found'] ?? []));
        if (!$urls) {
            Scan::update($scanId, [
                'status' => 'failed',
                'error_message' => 'No valid internal URLs were discovered from homepage crawling.',
                'completed_at' => now_sql(),
            ]);
            return ['ok' => false, 'status' => 'failed', 'message' => 'No valid URLs discovered'];
        }
        return $this->prepareAuditQueue($scanId, $cache, $urls, 'Homepage crawl completed. Starting full website audit...');
    }

    private function prepareAuditQueue(int $scanId, array $cache, array $urls, string $message): array
    {
        $urls = array_slice($this->filterPageUrls($urls), 0, $this->maxPages);
        $totalUrls = count($urls);
        $auditPlan = ScanRunner::buildFullWebsiteAuditPlan($urls);
        $totalChecks = count($auditPlan);
        $cache['final_urls'] = $urls;
        $cache['audit_plan_summary'] = [
            'total_pages' => $totalUrls,
            'total_checks' => $totalChecks,
            'homepage_checks' => count(ScanRunner::pipelineLabels()),
            'internal_pages_use_lite_checks' => true,
        ];
        $cache['finalised_at'] = date('c');

        Scan::update($scanId, [
            'status' => 'running',
            'discovery_step_index' => 100,
            'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'discovered_urls' => json_encode($urls, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'audit_plan' => json_encode($auditPlan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'current_url' => $urls[0] ?? $this->rootUrl,
            'total_urls' => $totalUrls,
            'completed_urls' => 0,
            'total_checks' => $totalChecks,
            'completed_checks' => 0,
            'step_index' => 0,
            'fetch_cache' => null,
            'progress' => 20,
            'estimated_seconds' => max(30, $totalChecks * 4),
            'current_check' => $message . ' ' . $totalUrls . ' page(s) prepared. Internal pages will use a faster lite checklist.',
        ]);

        return ['ok' => true, 'status' => 'running', 'progress' => 20, 'total_urls' => $totalUrls];
    }

    private function looksLikeSitemap(string $body, string $url): bool
    {
        $sample = strtolower(substr(trim($body), 0, 5000));
        return str_contains($sample, '<urlset') || str_contains($sample, '<sitemapindex') || str_contains($sample, '<loc');
    }

    private function parseSitemapUrls(array $sitemapUrls): array
    {
        $queue = array_values(array_unique($sitemapUrls));
        $seenSitemaps = [];
        $pageUrls = [];
        $rawUrlCount = 0;

        while ($queue && count($seenSitemaps) < $this->maxSitemaps && count($pageUrls) < $this->maxPages) {
            $sitemapUrl = array_shift($queue);
            if (!$sitemapUrl || isset($seenSitemaps[$sitemapUrl])) continue;
            $seenSitemaps[$sitemapUrl] = true;

            [$body, $_headers, $code] = $this->http->curlGet($sitemapUrl, true, $this->timeout);
            if (!($code >= 200 && $code < 300) || trim($body) === '') continue;

            if (str_ends_with(strtolower(parse_url($sitemapUrl, PHP_URL_PATH) ?? ''), '.gz') || substr($body, 0, 2) === "\x1f\x8b") {
                $decoded = @gzdecode($body);
                if ($decoded !== false) $body = $decoded;
            }

            $type = $this->detectSitemapType($body);
            $locs = $this->extractLocTags($body);
            if (!$locs) $locs = $this->extractUrlsFromText($body);
            $rawUrlCount += count($locs);

            foreach ($locs as $loc) {
                $path = strtolower(parse_url($loc, PHP_URL_PATH) ?? '');
                $looksLikeNestedSitemap = str_contains($path, 'sitemap') && (str_ends_with($path, '.xml') || str_ends_with($path, '.xml.gz'));

                if ($type === 'sitemapindex' || ($type === 'unknown' && $looksLikeNestedSitemap)) {
                    if (!isset($seenSitemaps[$loc]) && count($seenSitemaps) + count($queue) < $this->maxSitemaps) {
                        $queue[] = $loc;
                    }
                    continue;
                }

                $pageUrls[] = $loc;
                if (count($pageUrls) >= $this->maxPages) break;
            }
        }

        return [$pageUrls, array_keys($seenSitemaps), $rawUrlCount];
    }

    private function detectSitemapType(string $xml): string
    {
        $xml = ltrim($xml, "\xEF\xBB\xBF\t\n\r \0\x0B");
        $xml = preg_replace('#<\?xml[^>]*\?>#i', '', $xml) ?? $xml;
        $xml = preg_replace('#<\?xml-stylesheet[^>]*\?>#i', '', $xml) ?? $xml;
        $xml = preg_replace('#<!--.*?-->#s', '', $xml) ?? $xml;
        $xml = ltrim($xml);
        if (preg_match('#^<\s*(?:[a-z0-9_\-]+:)?(urlset|sitemapindex)\b#i', $xml, $m)) {
            return strtolower($m[1]);
        }
        $posUrlset = stripos($xml, '<urlset');
        $posSitemapIndex = stripos($xml, '<sitemapindex');
        if ($posUrlset !== false && ($posSitemapIndex === false || $posUrlset < $posSitemapIndex)) return 'urlset';
        if ($posSitemapIndex !== false) return 'sitemapindex';
        return 'unknown';
    }

    private function filterPageUrls(array $urls): array
    {
        $filtered = [];
        foreach ($urls as $url) {
            $url = $this->normaliseDiscoveredUrl($url, $this->baseUrl);
            if (!$url) continue;
            $parts = parse_url($url);
            $host = strtolower($parts['host'] ?? '');
            if (!$this->isSameRegistrableHost($host, $this->host)) continue;
            $path = $parts['path'] ?? '/';
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($ext && in_array($ext, self::EXCLUDED_EXTENSIONS, true)) continue;
            $filtered[$url] = true;
        }
        $result = array_keys($filtered);
        usort($result, function ($a, $b) {
            if ($this->isHomeUrl($a)) return -1;
            if ($this->isHomeUrl($b)) return 1;
            return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
        });
        return array_slice($result, 0, $this->maxPages);
    }

    private function isHomeUrl(string $url): bool
    {
        $parts = parse_url($url);
        $path = trim((string)($parts['path'] ?? ''), '/');
        return $this->isSameRegistrableHost(strtolower($parts['host'] ?? ''), $this->host) && $path === '';
    }

    private function extractLinks(string $html, string $baseUrl): array
    {
        $links = [];
        if (class_exists('DOMDocument')) {
            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $loaded = @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
            libxml_clear_errors();
            if ($loaded) {
                foreach ($dom->getElementsByTagName('a') as $a) {
                    $href = trim((string)$a->getAttribute('href'));
                    if ($href !== '') $links[] = $href;
                }
            }
        }
        if (!$links && preg_match_all('#<a\s+[^>]*href=["\']([^"\']+)["\']#i', $html, $m)) {
            $links = $m[1];
        }
        return array_values(array_unique($links));
    }

    private function isSameRegistrableHost(string $hostA, string $hostB): bool
    {
        $hostA = $this->hostKey($hostA);
        $hostB = $this->hostKey($hostB);
        return $hostA !== '' && $hostA === $hostB;
    }

    private function hostKey(string $host): string
    {
        $host = strtolower(trim($host));
        return preg_replace('/^www\./i', '', $host) ?? $host;
    }

    private function extractLocTags(string $xml): array
    {
        $locs = [];
        if (preg_match_all('#<loc[^>]*>\s*(.*?)\s*</loc>#is', $xml, $matches)) {
            foreach ($matches[1] as $loc) {
                $loc = trim(html_entity_decode(strip_tags($loc), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                if ($loc !== '' && filter_var($loc, FILTER_VALIDATE_URL)) {
                    $locs[] = $loc;
                }
            }
        }
        return array_values(array_unique($locs));
    }

    private function extractUrlsFromText(string $text): array
    {
        $urls = [];
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match_all('#https?://[^\s<>{}"\']+#i', $text, $matches)) {
            foreach ($matches[0] as $url) {
                $url = rtrim($url, "\t\n\r \0\x0B.,);]");
                if (filter_var($url, FILTER_VALIDATE_URL)) $urls[] = $url;
            }
        }
        return array_values(array_unique($urls));
    }

    private function normaliseDiscoveredUrl(string $url, string $base): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || str_starts_with($url, '#')) return null;
        if (preg_match('#^(mailto|tel|sms|javascript|whatsapp):#i', $url)) return null;

        $url = preg_replace('/#.*$/', '', $url) ?? $url;
        if (str_starts_with($url, '//')) {
            $scheme = parse_url($base, PHP_URL_SCHEME) ?: 'https';
            $url = $scheme . ':' . $url;
        } elseif (str_starts_with($url, '/')) {
            $parts = parse_url($base);
            $url = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? $this->host) . $url;
        } elseif (!preg_match('#^https?://#i', $url)) {
            $baseParts = parse_url($base);
            $scheme = $baseParts['scheme'] ?? 'https';
            $host = $baseParts['host'] ?? $this->host;
            $path = $baseParts['path'] ?? '/';
            $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');
            $url = $scheme . '://' . $host . ($dir === '' || $dir === '.' ? '' : $dir) . '/' . $url;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) return null;

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '/';
        $path = preg_replace('#/+#', '/', $path) ?: '/';
        $query = $parts['query'] ?? '';
        if ($query) {
            parse_str($query, $params);
            foreach (array_keys($params) as $key) {
                if (preg_match('/^(utm_|fbclid|gclid|msclkid)/i', (string)$key)) unset($params[$key]);
            }
            $query = http_build_query($params);
        }
        return rtrim($scheme . '://' . $host . $path . ($query ? '?' . $query : ''), '/');
    }
}
