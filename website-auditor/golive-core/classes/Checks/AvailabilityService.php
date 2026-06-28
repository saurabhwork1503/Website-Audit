<?php


class AvailabilityService extends BaseCheckService
{
    private const CAT = 'availability';

    public function run(): array
    {
        $results = [];
        $url     = $this->fetcher->getUrl();
        $code    = $this->fetcher->getStatusCode();
        $final   = $this->fetcher->getFinalUrl() ?? $url;

        // 1. Is the website accessible?
        if ($code >= 200 && $code < 400) {
            $results[] = $this->pass(self::CAT, 'Website Accessible', "Website responded with HTTP {$code}", [
                'priority'  => 'critical',
                'raw_value' => (string) $code,
            ]);
        } elseif ($code === 0) {
            $results[] = $this->fail(self::CAT, 'Website Accessible', 'Website is unreachable. No response received.', [
                'priority'       => 'critical',
                'details'        => 'The server did not respond or the domain may not exist.',
                'recommendation' => 'Verify the domain is registered and DNS is propagated. Check hosting/firewall.',
            ]);
        } else {
            $results[] = $this->fail(self::CAT, 'Website Accessible', "Website returned HTTP {$code}", [
                'priority'       => 'critical',
                'raw_value'      => (string) $code,
                'recommendation' => "Investigate the {$code} error. Check server logs.",
            ]);
        }

        // 2. HTTP status code
        $statusMsg = $this->statusMessage($code);
        $results[] = ($code >= 200 && $code < 400)
            ? $this->pass(self::CAT, 'HTTP Status Code', "HTTP {$code}: {$statusMsg}", ['raw_value' => (string) $code])
            : $this->fail(self::CAT, 'HTTP Status Code', "HTTP {$code}: {$statusMsg}", ['raw_value' => (string) $code, 'priority' => 'critical']);

        // 3. HTTPS availability
        $isHttps = str_starts_with($final, 'https://');
        $results[] = $isHttps
            ? $this->pass(self::CAT, 'HTTPS Available', 'Website is served over HTTPS.', ['priority' => 'critical'])
            : $this->fail(self::CAT, 'HTTPS Available', 'Website is not served over HTTPS.', [
                'priority'       => 'critical',
                'details'        => 'The website does not use HTTPS, meaning traffic is unencrypted.',
                'recommendation' => 'Install an SSL certificate and configure HTTPS. Redirect all HTTP traffic to HTTPS.',
            ]);

        // 4. www vs non-www redirect
        $host       = parse_url($url, PHP_URL_HOST) ?? '';
        $isWww      = str_starts_with($host, 'www.');
        $altScheme  = $isHttps ? 'https://' : 'http://';
        $altHost    = $isWww ? substr($host, 4) : "www.{$host}";
        $altUrl     = $altScheme . $altHost;

        [, $altCode, $altFinal] = $this->fetcher->curlHead($altUrl, true);
        $altHost2 = parse_url($altFinal ?? '', PHP_URL_HOST) ?? '';

        $wwwConsistent = ($altHost2 === $host) || ($altHost2 === $altHost && $altCode === 0);
        $results[] = ($altCode > 0 && ($altCode === $code || str_starts_with((string) $altCode, '3')))
            ? $this->pass(self::CAT, 'www / Non-www Redirect', "Both variants reachable. Final URL: {$altFinal}", ['raw_value' => "{$altUrl} → {$altFinal} ({$altCode})"])
            : $this->warn(self::CAT, 'www / Non-www Redirect', "Alternative variant returned HTTP {$altCode}", [
                'raw_value'      => "{$altUrl} returned {$altCode}",
                'recommendation' => 'Ensure both www and non-www resolve. Redirect one to the other consistently.',
            ]);

        // 5. HTTP to HTTPS redirect
        $httpUrl = 'http://' . $host;
        [, $httpCode, $httpFinal] = $this->fetcher->curlHead($httpUrl, true);
        $httpsRedirect = str_starts_with($httpFinal ?? '', 'https://');
        $results[] = $httpsRedirect
            ? $this->pass(self::CAT, 'HTTP → HTTPS Redirect', 'HTTP traffic is redirected to HTTPS.', ['priority' => 'critical'])
            : $this->warn(self::CAT, 'HTTP → HTTPS Redirect', 'HTTP version may not redirect to HTTPS.', [
                'priority'       => 'high',
                'raw_value'      => "http:// → {$httpFinal} ({$httpCode})",
                'recommendation' => 'Add a server-level redirect from HTTP to HTTPS (301 Permanent).',
            ]);

        // 6. Final resolved URL
        $results[] = $this->pass(self::CAT, 'Final Resolved URL', "Final URL: {$final}", ['raw_value' => $final]);

        // 7. Response time
        $rt = $this->fetcher->getResponseTime();
        if ($rt < 800) {
            $results[] = $this->pass(self::CAT, 'Page Load Response Time', "Response time: {$rt}ms (Excellent)", ['raw_value' => "{$rt}ms"]);
        } elseif ($rt < 2000) {
            $results[] = $this->warn(self::CAT, 'Page Load Response Time', "Response time: {$rt}ms (Acceptable)", [
                'raw_value'      => "{$rt}ms",
                'recommendation' => 'Consider server-side caching, CDN, or code optimization to reduce response time.',
            ]);
        } else {
            $results[] = $this->fail(self::CAT, 'Page Load Response Time', "Response time: {$rt}ms (Too slow)", [
                'priority'       => 'high',
                'raw_value'      => "{$rt}ms",
                'recommendation' => 'Response time is above 2s. Investigate hosting, database queries, and caching.',
            ]);
        }

        // 8. Blocked by firewall?
        $html = strtolower($this->fetcher->getHtml());
        $blocked = str_contains($html, 'access denied') || str_contains($html, 'firewall') || str_contains($html, 'cloudflare error') || str_contains($html, 'this site is blocked');
        $results[] = $blocked
            ? $this->warn(self::CAT, 'Firewall / WAF Check', 'Page content suggests a firewall or WAF may be intercepting traffic.', [
                'recommendation' => 'Whitelist the audit server IP or review WAF rules.',
            ])
            : $this->pass(self::CAT, 'Firewall / WAF Check', 'No obvious firewall block detected.');

        return $results;
    }

    private function statusMessage(int $code): string
    {
        return match(true) {
            $code === 200 => 'OK',
            $code === 301 => 'Moved Permanently',
            $code === 302 => 'Found (Temporary Redirect)',
            $code === 400 => 'Bad Request',
            $code === 401 => 'Unauthorized',
            $code === 403 => 'Forbidden',
            $code === 404 => 'Not Found',
            $code === 429 => 'Too Many Requests',
            $code === 500 => 'Internal Server Error',
            $code === 503 => 'Service Unavailable',
            $code === 0   => 'No Response',
            default       => 'Unknown',
        };
    }
}
