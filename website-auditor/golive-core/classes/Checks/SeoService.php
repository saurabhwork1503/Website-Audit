<?php


class SeoService extends BaseCheckService
{
    private const CAT = 'seo';

    public function run(): array
    {
        $results = [];
        $base    = $this->fetcher->getBaseUrl();
        $html    = $this->fetcher->getHtml();

        // ── Title ─────────────────────────────────────────────────────────────

        $title = $this->fetcher->getTitle();
        if (!$title) {
            $results[] = $this->fail(self::CAT, 'Page Title', 'No <title> tag found.', [
                'priority'       => 'critical',
                'recommendation' => 'Add a unique, descriptive <title> tag (50–60 characters).',
            ]);
        } elseif (strlen($title) < 20) {
            $results[] = $this->warn(self::CAT, 'Page Title', "Title is too short: \"{$title}\" (" . strlen($title) . " chars)", [
                'priority'       => 'high',
                'raw_value'      => $title,
                'recommendation' => 'Expand the title to 50–60 characters for best SEO impact.',
            ]);
        } elseif (strlen($title) > 70) {
            $results[] = $this->warn(self::CAT, 'Page Title', "Title may be truncated: \"{$title}\" (" . strlen($title) . " chars)", [
                'raw_value'      => $title,
                'recommendation' => 'Keep title under 60 characters to avoid truncation in SERPs.',
            ]);
        } else {
            $results[] = $this->pass(self::CAT, 'Page Title', "Title: \"{$title}\" (" . strlen($title) . " chars)", ['raw_value' => $title]);
        }

        // ── Meta Description ──────────────────────────────────────────────────

        $desc = $this->fetcher->getMeta('description');
        if (!$desc) {
            $results[] = $this->fail(self::CAT, 'Meta Description', 'Meta description is missing.', [
                'priority'       => 'high',
                'recommendation' => 'Add a compelling meta description (150–160 characters).',
            ]);
        } elseif (strlen($desc) < 70) {
            $results[] = $this->warn(self::CAT, 'Meta Description', "Meta description is short (" . strlen($desc) . " chars).", [
                'raw_value'      => $desc,
                'recommendation' => 'Expand to 150–160 characters for best click-through rates.',
            ]);
        } else {
            $results[] = $this->pass(self::CAT, 'Meta Description', "Meta description present (" . strlen($desc) . " chars).", ['raw_value' => $desc]);
        }

        // ── Meta Robots ───────────────────────────────────────────────────────

        $robots = $this->fetcher->getMeta('robots');
        if ($robots && (str_contains(strtolower($robots), 'noindex') || str_contains(strtolower($robots), 'nofollow'))) {
            $results[] = $this->warn(self::CAT, 'Meta Robots Tag', "Robots meta contains directives: {$robots}", [
                'priority'       => 'critical',
                'raw_value'      => $robots,
                'recommendation' => 'Ensure noindex/nofollow is intentional. Remove if this is a production site.',
            ]);
        } else {
            $results[] = $this->pass(self::CAT, 'Meta Robots Tag', $robots ? "Robots: {$robots}" : 'No restrictive robots meta tag found.', [
                'raw_value' => $robots ?? 'Not set (defaults to index, follow)',
            ]);
        }

        // ── Canonical Tag ─────────────────────────────────────────────────────

        $canonicals = $this->fetcher->xpathQuery('//link[@rel="canonical"]/@href');
        if (empty($canonicals)) {
            $results[] = $this->warn(self::CAT, 'Canonical Tag', 'No canonical tag found.', [
                'priority'       => 'high',
                'recommendation' => 'Add a <link rel="canonical"> tag to indicate the preferred URL.',
            ]);
        } else {
            $canonical = $canonicals[0]->nodeValue ?? '';
            $results[] = $this->pass(self::CAT, 'Canonical Tag', "Canonical: {$canonical}", ['raw_value' => $canonical]);
        }

        // ── H1 Tag ────────────────────────────────────────────────────────────

        $h1s = $this->fetcher->xpathQuery('//h1');
        if (empty($h1s)) {
            $results[] = $this->fail(self::CAT, 'H1 Tag', 'No H1 tag found on the page.', [
                'priority'       => 'high',
                'recommendation' => 'Add one H1 tag containing the primary keyword.',
            ]);
        } elseif (count($h1s) > 1) {
            $results[] = $this->warn(self::CAT, 'Multiple H1 Tags', count($h1s) . ' H1 tags found. There should be only one.', [
                'priority'       => 'medium',
                'raw_value'      => count($h1s) . ' H1 tags',
                'recommendation' => 'Reduce to a single H1 tag per page.',
            ]);
        } else {
            $h1Text = trim($h1s[0]->textContent);
            $results[] = $this->pass(self::CAT, 'H1 Tag', "H1: \"{$h1Text}\"", ['raw_value' => $h1Text]);
        }

        // ── Image Alt Text ────────────────────────────────────────────────────

        $imgs        = $this->fetcher->xpathQuery('//img');
        $missingAlt  = 0;
        $totalImgs   = count($imgs);
        foreach ($imgs as $img) {
            $alt = $img->getAttribute('alt');
            if (trim($alt) === '') $missingAlt++;
        }
        if ($totalImgs === 0) {
            $results[] = $this->pass(self::CAT, 'Image Alt Text', 'No images found on page.');
        } elseif ($missingAlt > 0) {
            $results[] = $this->warn(self::CAT, 'Image Alt Text', "{$missingAlt} of {$totalImgs} images missing alt text.", [
                'priority'       => 'medium',
                'raw_value'      => "{$missingAlt}/{$totalImgs} images without alt",
                'recommendation' => 'Add descriptive alt attributes to all meaningful images.',
            ]);
        } else {
            $results[] = $this->pass(self::CAT, 'Image Alt Text', "All {$totalImgs} images have alt attributes.");
        }

        // ── Sitemap ───────────────────────────────────────────────────────────

        $sitemapUrl  = rtrim($base, '/') . '/sitemap.xml';
        [, $smCode,] = $this->fetcher->curlHead($sitemapUrl, false);
        if ($smCode === 200) {
            $results[] = $this->pass(self::CAT, 'Sitemap.xml', "Sitemap found at {$sitemapUrl}", ['raw_value' => "HTTP {$smCode}"]);
        } else {
            $results[] = $this->fail(self::CAT, 'Sitemap.xml', 'sitemap.xml not found at expected location.', [
                'priority'       => 'high',
                'raw_value'      => "HTTP {$smCode}",
                'recommendation' => 'Create and submit an XML sitemap to Google Search Console.',
            ]);
        }

        // ── Robots.txt ────────────────────────────────────────────────────────

        $robotsUrl   = rtrim($base, '/') . '/robots.txt';
        [$rtBody, , $rtCode] = $this->fetcher->curlGet($robotsUrl, false, 10);
        if ($rtCode === 200) {
            $disallowAll = str_contains($rtBody, 'Disallow: /');
            $results[] = $disallowAll
                ? $this->warn(self::CAT, 'Robots.txt', 'robots.txt found but contains a broad Disallow rule.', [
                    'priority'       => 'critical',
                    'raw_value'      => substr($rtBody, 0, 200),
                    'recommendation' => 'Review robots.txt — a Disallow: / rule can block all crawlers.',
                ])
                : $this->pass(self::CAT, 'Robots.txt', 'robots.txt found and accessible.', ['raw_value' => substr($rtBody, 0, 200)]);
        } else {
            $results[] = $this->fail(self::CAT, 'Robots.txt', 'robots.txt not found.', [
                'priority'       => 'medium',
                'recommendation' => 'Create a robots.txt file at the domain root.',
            ]);
        }

        // ── Open Graph Tags ───────────────────────────────────────────────────

        $ogTitle = $this->fetcher->getMeta('og:title');
        $ogDesc  = $this->fetcher->getMeta('og:description');
        $ogImage = $this->fetcher->getMeta('og:image');

        if ($ogTitle && $ogDesc && $ogImage) {
            $results[] = $this->pass(self::CAT, 'Open Graph Tags', 'og:title, og:description, and og:image all present.', [
                'raw_value' => "og:title={$ogTitle}",
            ]);
        } elseif ($ogTitle || $ogDesc) {
            $missing = array_filter(['og:title' => $ogTitle, 'og:description' => $ogDesc, 'og:image' => $ogImage], fn($v) => !$v);
            $results[] = $this->warn(self::CAT, 'Open Graph Tags', 'Partial Open Graph tags. Missing: ' . implode(', ', array_keys($missing)), [
                'recommendation' => 'Add all three core OG tags for better social media sharing.',
            ]);
        } else {
            $results[] = $this->fail(self::CAT, 'Open Graph Tags', 'No Open Graph tags found.', [
                'priority'       => 'medium',
                'recommendation' => 'Add og:title, og:description, og:image, og:url, and og:type meta tags.',
            ]);
        }

        // ── Twitter Card Tags ─────────────────────────────────────────────────

        $twCard  = $this->fetcher->getMeta('twitter:card');
        $results[] = $twCard
            ? $this->pass(self::CAT, 'Twitter Card Tags', "twitter:card = {$twCard}")
            : $this->warn(self::CAT, 'Twitter Card Tags', 'Twitter Card meta tags not found.', [
                'recommendation' => 'Add twitter:card, twitter:title, and twitter:description.',
            ]);

        // ── Structured Data / JSON-LD ─────────────────────────────────────────

        $jsonLd = $this->fetcher->xpathQuery('//script[@type="application/ld+json"]');
        $results[] = !empty($jsonLd)
            ? $this->pass(self::CAT, 'Schema Markup / JSON-LD', count($jsonLd) . ' JSON-LD block(s) found.', ['raw_value' => count($jsonLd) . ' blocks'])
            : $this->warn(self::CAT, 'Schema Markup / JSON-LD', 'No structured data found.', [
                'recommendation' => 'Add JSON-LD schema markup (Organization, WebSite, BreadcrumbList).',
            ]);

        // ── Favicon ───────────────────────────────────────────────────────────

        $faviconNodes = $this->fetcher->xpathQuery('//link[contains(@rel,"icon")]/@href');
        $faviconUrl   = $faviconNodes[0]->nodeValue ?? null;
        if (!$faviconUrl) {
            $faviconUrl = rtrim($base, '/') . '/favicon.ico';
            [, $favCode,] = $this->fetcher->curlHead($faviconUrl);
            $favFound = $favCode === 200;
        } else {
            $favFound = true;
        }
        $results[] = $favFound
            ? $this->pass(self::CAT, 'Favicon', 'Favicon detected.')
            : $this->warn(self::CAT, 'Favicon', 'No favicon found.', [
                'recommendation' => 'Add a favicon.ico and link it in <head>.',
            ]);

        // ── 404 Page ──────────────────────────────────────────────────────────

        $fake404Url = rtrim($base, '/') . '/this-page-should-not-exist-' . uniqid();
        [, $notFoundCode,] = $this->fetcher->curlHead($fake404Url, false);
        if ($notFoundCode === 404) {
            $results[] = $this->pass(self::CAT, '404 Page Behavior', 'Server correctly returns 404 for non-existent pages.');
        } elseif ($notFoundCode === 200) {
            $results[] = $this->warn(self::CAT, '404 Page Behavior', 'Non-existent page returns HTTP 200 (soft 404).', [
                'priority'       => 'medium',
                'recommendation' => 'Configure server to return proper 404 status for missing pages.',
            ]);
        } else {
            $results[] = $this->warn(self::CAT, '404 Page Behavior', "Non-existent page returns HTTP {$notFoundCode}.", ['raw_value' => "HTTP {$notFoundCode}"]);
        }

        return $results;
    }
}
