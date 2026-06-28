<?php



class HttpFetchService
{
    private string  $url;
    private array   $responses  = [];
    private ?string $html       = null;
    private ?DOMDocument $dom   = null;
    private ?DOMXPath    $xpath = null;
    private array   $headers    = [];
    private int     $statusCode = 0;
    private float   $responseTime = 0;
    private array   $sslInfo    = [];
    private ?string $finalUrl   = null;
    private ?string $detectedPlatform = null;

    private const TIMEOUT = 8;

    public function __construct(string $url)
    {
        $this->url = $url;
    }

    // ── Master fetch ─────────────────────────────────────────────────────────

    public function fetchAll(): void
    {
        $this->fetchMain();
        $this->detectPlatform();
    }

    public function fetchMain(): void
    {
        $start = microtime(true);
        [$body, $headers, $code, $finalUrl] = $this->curlGet($this->url, true);
        $this->responseTime = round((microtime(true) - $start) * 1000); // ms
        $this->html         = $body ?: '';
        $this->headers      = $this->parseHeaders($headers);
        $this->statusCode   = $code;
        $this->finalUrl     = $finalUrl;

        if ($this->html) {
            $this->buildDom($this->html);
        }
    }


    private function fallbackGet(string $url, bool $followRedirects = true, int $timeout = self::TIMEOUT): array
    {
        $headers = [];
        $body = '';
        $code = 0;
        $finalUrl = $url;
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => $followRedirects ? 1 : 0,
                'max_redirects' => 5,
                // Do not request gzip in stream fallback because file_get_contents() will not auto-decode it.
                'header' => "User-Agent: Mozilla/5.0 (compatible; WebAuditBot/1.0)\r\n",
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if (is_string($body) && substr($body, 0, 2) === "\x1f\x8b") {
            $decoded = @gzdecode($body);
            if ($decoded !== false) $body = $decoded;
        }
        $headerLines = $http_response_header ?? [];
        foreach ($headerLines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) $code = (int)$m[1];
            if (stripos($line, 'Location:') === 0) $finalUrl = trim(substr($line, 9));
        }
        $headerStr = implode("\r\n", $headerLines);
        return [$body ?: '', $headerStr, $code, $finalUrl ?: $url];
    }

    private function fallbackHead(string $url, bool $followRedirects = true): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'HEAD',
                'timeout' => self::TIMEOUT,
                'ignore_errors' => true,
                'follow_location' => $followRedirects ? 1 : 0,
                'max_redirects' => 5,
                'header' => "User-Agent: Mozilla/5.0 (compatible; WebAuditBot/1.0)\r\n",
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        @file_get_contents($url, false, $context);
        $headerLines = $http_response_header ?? [];
        $code = 0;
        $finalUrl = $url;
        foreach ($headerLines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) $code = (int)$m[1];
            if (stripos($line, 'Location:') === 0) $finalUrl = trim(substr($line, 9));
        }
        return [$this->parseHeaders(implode("\r\n", $headerLines)), $code, $finalUrl ?: $url];
    }

    // ── Curl helper ───────────────────────────────────────────────────────────

    public function curlGet(string $url, bool $followRedirects = true, int $timeout = self::TIMEOUT): array
    {
        if (!function_exists('curl_init')) {
            return $this->fallbackGet($url, $followRedirects, $timeout);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => $followRedirects,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(4, max(2, $timeout)),
            CURLOPT_LOW_SPEED_LIMIT => 256,
            CURLOPT_LOW_SPEED_TIME  => min(4, max(2, $timeout)),
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; WebAuditBot/1.0)',
            CURLOPT_ENCODING       => '',
        ]);

        $raw        = curl_exec($ch);
        $code       = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $finalUrl   = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $error      = curl_error($ch);
        curl_close($ch);

        if (($error || $raw === false) && stripos((string)$error, 'ssl') !== false) {
            // Windows/XAMPP often fails HTTPS fetches because PHP has no CA bundle configured.
            // Retry the fetch without local certificate verification so sitemap/page discovery does not fail.
            // SSL validity is still checked separately in the SSL/Security checklist.
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER         => true,
                CURLOPT_FOLLOWLOCATION => $followRedirects,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(4, max(2, $timeout)),
                CURLOPT_LOW_SPEED_LIMIT => 256,
                CURLOPT_LOW_SPEED_TIME  => min(4, max(2, $timeout)),
                CURLOPT_NOSIGNAL       => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; WebAuditBot/1.0)',
                CURLOPT_ENCODING       => '',
            ]);
            $raw        = curl_exec($ch);
            $code       = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $finalUrl   = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $error      = curl_error($ch);
            curl_close($ch);
        }

        if ($error || $raw === false) {
            error_log("cURL error for {$url}: {$error}");
            return ['', '', 0, $url];
        }

        $headerStr = substr($raw, 0, $headerSize);
        $body      = substr($raw, $headerSize);

        return [$body, $headerStr, $code, $finalUrl];
    }

    public function curlHead(string $url, bool $followRedirects = true): array
    {
        if (!function_exists('curl_init')) {
            return $this->fallbackHead($url, $followRedirects);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => $followRedirects,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_LOW_SPEED_LIMIT => 256,
            CURLOPT_LOW_SPEED_TIME  => 4,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; WebAuditBot/1.0)',
        ]);

        $raw        = curl_exec($ch);
        $code       = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $finalUrl   = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($raw === false) {
            return [[], 0, $url];
        }
        $headerStr = substr($raw, 0, $headerSize);
        return [$this->parseHeaders($headerStr), $code, $finalUrl];
    }

    // ── DOM builder ───────────────────────────────────────────────────────────

    private function buildDom(string $html): void
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
        libxml_clear_errors();
        $this->dom   = $dom;
        $this->xpath = new DOMXPath($dom);
    }

    // ── Header parser ─────────────────────────────────────────────────────────

    private function parseHeaders(string $headerStr): array
    {
        $headers = [];
        foreach (explode("\r\n", $headerStr) as $line) {
            if (str_contains($line, ':')) {
                [$key, $val] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($val);
            }
        }
        return $headers;
    }

    // ── Platform detection ────────────────────────────────────────────────────

    private function detectPlatform(): void
    {
        $html = strtolower($this->html ?? '');
        $headers = array_map('strtolower', $this->headers);

        if (str_contains($html, 'wp-content') || str_contains($html, 'wp-includes')) {
            $this->detectedPlatform = 'wordpress';
        } elseif (isset($headers['x-shopify-stage']) || str_contains($html, 'cdn.shopify.com') || str_contains($html, 'Shopify.theme')) {
            $this->detectedPlatform = 'shopify';
        } else {
            $this->detectedPlatform = 'generic';
        }
    }


    // ── Cache / hydrate helpers for core PHP step-by-step runner ──────────────

    public static function fromCache(string $url, ?array $cache): self
    {
        $instance = new self($url);
        if (!$cache) {
            $instance->fetchAll();
            return $instance;
        }
        $instance->html = $cache['html'] ?? '';
        $instance->headers = $cache['headers'] ?? [];
        $instance->statusCode = (int)($cache['status_code'] ?? 0);
        $instance->responseTime = (float)($cache['response_time'] ?? 0);
        $instance->finalUrl = $cache['final_url'] ?? $url;
        $instance->detectedPlatform = $cache['detected_platform'] ?? null;
        if ($instance->html) {
            $instance->buildDom($instance->html);
        }
        if (!$instance->detectedPlatform) {
            $instance->detectPlatform();
        }
        return $instance;
    }

    public function toCache(): array
    {
        return [
            'html' => $this->html ?? '',
            'headers' => $this->headers,
            'status_code' => $this->statusCode,
            'response_time' => $this->responseTime,
            'final_url' => $this->finalUrl,
            'detected_platform' => $this->detectedPlatform,
            'cached_at' => date('c'),
        ];
    }

    // ── SSL info ──────────────────────────────────────────────────────────────

    public function getSslInfo(): array
    {
        if ($this->sslInfo) return $this->sslInfo;

        $host    = parse_url($this->url, PHP_URL_HOST) ?? '';
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => true]]);

        $client = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);

        if (!$client) {
            $this->sslInfo = ['valid' => false, 'error' => $errstr ?: 'Could not connect'];
            return $this->sslInfo;
        }

        $params = stream_context_get_params($client);
        $cert   = openssl_x509_parse($params['options']['ssl']['peer_certificate'] ?? '');
        fclose($client);

        if (!$cert) {
            $this->sslInfo = ['valid' => false, 'error' => 'Could not parse certificate'];
            return $this->sslInfo;
        }

        $validTo  = $cert['validTo_time_t'] ?? 0;
        $daysLeft = $validTo ? (int) round(($validTo - time()) / 86400) : 0;

        $this->sslInfo = [
            'valid'    => $daysLeft > 0,
            'issuer'   => $cert['issuer']['O'] ?? 'Unknown',
            'subject'  => $cert['subject']['CN'] ?? 'Unknown',
            'valid_to' => date('Y-m-d', $validTo),
            'days_left' => $daysLeft,
        ];

        return $this->sslInfo;
    }

    // ── Public accessors ──────────────────────────────────────────────────────

    public function getUrl(): string                { return $this->url; }
    public function getHtml(): string               { return $this->html ?? ''; }
    public function getHeaders(): array             { return $this->headers; }
    public function getStatusCode(): int            { return $this->statusCode; }
    public function getResponseTime(): float        { return $this->responseTime; }
    public function getFinalUrl(): ?string          { return $this->finalUrl; }
    public function getDetectedPlatform(): ?string  { return $this->detectedPlatform; }

    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function getDom(): ?DOMDocument { return $this->dom; }
    public function getXpath(): ?DOMXPath  { return $this->xpath; }

    public function xpathQuery(string $query): array
    {
        if (!$this->xpath) return [];
        $nodes = $this->xpath->query($query);
        if (!$nodes || $nodes->length === 0) return [];

        $items = [];
        foreach ($nodes as $node) {
            $items[] = $node;
        }
        return $items;
    }

    public function getMeta(string $name): ?string
    {
        // try name=
        $nodes = $this->xpathQuery("//meta[@name='{$name}']/@content");
        if ($nodes) return $nodes[0]->nodeValue ?? null;

        // try property=
        $nodes = $this->xpathQuery("//meta[@property='{$name}']/@content");
        if ($nodes) return $nodes[0]->nodeValue ?? null;

        return null;
    }

    public function getTitle(): ?string
    {
        $nodes = $this->xpathQuery('//title');
        return $nodes ? trim($nodes[0]->textContent) : null;
    }

    public function isHttps(): bool
    {
        return str_starts_with($this->url, 'https://');
    }

    public function getBaseUrl(): string
    {
        $parsed = parse_url($this->url);
        return ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
    }
}
