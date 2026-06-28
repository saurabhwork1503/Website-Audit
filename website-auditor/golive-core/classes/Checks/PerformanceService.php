<?php


class PerformanceService extends BaseCheckService
{
    private const CAT = 'performance';

    public function run(): array
    {
        $results = [];
        $html    = $this->fetcher->getHtml();
        $headers = $this->fetcher->getHeaders();
        $size    = strlen($html);

        // Page size
        $sizeKb = round($size / 1024, 1);
        if ($sizeKb < 100) {
            $results[] = $this->pass(self::CAT, 'Page HTML Size', "HTML size: {$sizeKb} KB (Good)", ['raw_value' => "{$sizeKb} KB"]);
        } elseif ($sizeKb < 500) {
            $results[] = $this->warn(self::CAT, 'Page HTML Size', "HTML size: {$sizeKb} KB (Large)", ['raw_value' => "{$sizeKb} KB", 'recommendation' => 'Consider minifying HTML and lazy-loading non-critical resources.']);
        } else {
            $results[] = $this->fail(self::CAT, 'Page HTML Size', "HTML size: {$sizeKb} KB (Too large)", ['priority' => 'high', 'raw_value' => "{$sizeKb} KB", 'recommendation' => 'HTML over 500KB is unusually large. Minify, remove unused code, and offload resources.']);
        }

        // Compression (Gzip / Brotli)
        $encoding = $headers['content-encoding'] ?? '';
        if (str_contains($encoding, 'br')) {
            $results[] = $this->pass(self::CAT, 'Compression (Brotli/Gzip)', 'Brotli compression enabled.', ['raw_value' => $encoding]);
        } elseif (str_contains($encoding, 'gzip') || str_contains($encoding, 'deflate')) {
            $results[] = $this->pass(self::CAT, 'Compression (Brotli/Gzip)', 'Gzip compression enabled.', ['raw_value' => $encoding]);
        } else {
            $results[] = $this->fail(self::CAT, 'Compression (Brotli/Gzip)', 'No compression detected.', [
                'priority'       => 'high',
                'recommendation' => 'Enable Gzip or Brotli compression on the server. This can reduce transfer size by 60–80%.',
            ]);
        }

        // Browser caching
        $cacheControl = $headers['cache-control'] ?? null;
        if ($cacheControl) {
            $results[] = $this->pass(self::CAT, 'Browser Caching Headers', "Cache-Control: {$cacheControl}", ['raw_value' => $cacheControl]);
        } else {
            $results[] = $this->warn(self::CAT, 'Browser Caching Headers', 'No Cache-Control header found.', [
                'recommendation' => 'Add Cache-Control headers to enable browser caching of static assets.',
            ]);
        }

        // Image lazy loading
        $lazyImgs  = $this->fetcher->xpathQuery('//img[@loading="lazy"]');
        $allImgs   = $this->fetcher->xpathQuery('//img');
        $totalImgs = count($allImgs);
        $lazyCount = count($lazyImgs);
        if ($totalImgs === 0) {
            $results[] = $this->pass(self::CAT, 'Image Lazy Loading', 'No images found on page.');
        } elseif ($lazyCount > 0) {
            $results[] = $this->pass(self::CAT, 'Image Lazy Loading', "{$lazyCount}/{$totalImgs} images use lazy loading.");
        } else {
            $results[] = $this->warn(self::CAT, 'Image Lazy Loading', 'No images use native lazy loading.', [
                'recommendation' => 'Add loading="lazy" to below-the-fold images.',
            ]);
        }

        // WebP images
        $imgSrcs = $this->fetcher->xpathQuery('//img/@src');
        $webpCount = 0;
        $totalSrcs = count($imgSrcs);
        foreach ($imgSrcs as $src) {
            if (str_ends_with(strtolower($src->nodeValue), '.webp') || str_ends_with(strtolower($src->nodeValue), '.avif')) {
                $webpCount++;
            }
        }
        if ($totalSrcs === 0) {
            $results[] = $this->pass(self::CAT, 'Modern Image Formats (WebP/AVIF)', 'No images detected.');
        } elseif ($webpCount > 0) {
            $results[] = $this->pass(self::CAT, 'Modern Image Formats (WebP/AVIF)', "{$webpCount}/{$totalSrcs} images use WebP/AVIF format.");
        } else {
            $results[] = $this->warn(self::CAT, 'Modern Image Formats (WebP/AVIF)', 'No WebP or AVIF images detected.', [
                'recommendation' => 'Convert images to WebP format to reduce file size by 25–35%.',
            ]);
        }

        // Render-blocking resources
        $syncStyles  = $this->fetcher->xpathQuery('//link[@rel="stylesheet" and not(@media="print") and not(@onload)]');
        $syncScripts = $this->fetcher->xpathQuery('//script[@src and not(@async) and not(@defer) and not(@type="module")]');
        $blockCount  = count($syncStyles) + count($syncScripts);
        if ($blockCount === 0) {
            $results[] = $this->pass(self::CAT, 'Render-Blocking Resources', 'No obvious render-blocking CSS or JS detected.');
        } elseif ($blockCount <= 3) {
            $results[] = $this->warn(self::CAT, 'Render-Blocking Resources', "{$blockCount} potential render-blocking resource(s) found.", [
                'recommendation' => 'Use async/defer on scripts. Consider critical CSS inlining.',
            ]);
        } else {
            $results[] = $this->fail(self::CAT, 'Render-Blocking Resources', "{$blockCount} render-blocking resources may slow page load.", [
                'priority'       => 'high',
                'recommendation' => 'Add async or defer to JavaScript tags. Load non-critical CSS asynchronously.',
            ]);
        }

        // Minified JS/CSS (heuristic)
        $scriptSrcs = $this->fetcher->xpathQuery('//script/@src');
        $minCount   = 0;
        foreach ($scriptSrcs as $src) {
            if (str_contains($src->nodeValue, '.min.')) $minCount++;
        }
        $results[] = $minCount > 0
            ? $this->pass(self::CAT, 'Minified CSS/JS', "{$minCount} minified resource(s) detected.")
            : $this->warn(self::CAT, 'Minified CSS/JS', 'No .min. resources detected — minification status unclear.', [
                'recommendation' => 'Ensure JavaScript and CSS files are minified in production.',
            ]);

        // PageSpeed API notice
        $results[] = $this->manual(self::CAT, 'Core Web Vitals (LCP, CLS, INP, FCP, TTFB)', 'Core Web Vitals require the Google PageSpeed API key.', [
            'details'        => 'LCP, CLS, INP, FCP, TTFB, and Speed Index can be measured via the PageSpeed Insights API.',
            'recommendation' => 'Add a PAGESPEED_API_KEY to your .env file to enable automated Core Web Vitals checking.',
            'priority'       => 'high',
        ]);

        return $results;
    }
}
