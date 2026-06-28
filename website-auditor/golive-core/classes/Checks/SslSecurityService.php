<?php


class SslSecurityService extends BaseCheckService
{
    private const CAT = 'ssl_security';

    public function run(): array
    {
        $results  = [];
        $base     = $this->fetcher->getBaseUrl();
        $headers  = $this->fetcher->getHeaders();

        // ── SSL Certificate ───────────────────────────────────────────────────

        if ($this->fetcher->isHttps()) {
            $ssl = $this->fetcher->getSslInfo();

            if ($ssl['valid'] ?? false) {
                $days = $ssl['days_left'] ?? 0;
                if ($days > 30) {
                    $results[] = $this->pass(self::CAT, 'SSL Certificate Valid', "Certificate valid, expires {$ssl['valid_to']} ({$days} days remaining).", [
                        'priority'  => 'critical',
                        'raw_value' => "Issuer: {$ssl['issuer']}, Expires: {$ssl['valid_to']}",
                    ]);
                } else {
                    $results[] = $this->warn(self::CAT, 'SSL Certificate Valid', "Certificate expires soon: {$ssl['valid_to']} ({$days} days).", [
                        'priority'       => 'critical',
                        'recommendation' => 'Renew the SSL certificate before it expires.',
                    ]);
                }
            } else {
                $results[] = $this->fail(self::CAT, 'SSL Certificate Valid', 'SSL certificate is invalid or could not be verified.', [
                    'priority'       => 'critical',
                    'details'        => $ssl['error'] ?? '',
                    'recommendation' => 'Install a valid SSL certificate from a trusted CA (e.g., Let\'s Encrypt).',
                ]);
            }
        } else {
            $results[] = $this->fail(self::CAT, 'SSL Certificate Valid', 'Website is not using HTTPS — SSL certificate cannot be checked.', [
                'priority'       => 'critical',
                'recommendation' => 'Enable HTTPS with a valid SSL certificate.',
            ]);
        }

        // ── Security Headers ──────────────────────────────────────────────────

        $secHeaders = [
            ['header' => 'strict-transport-security', 'name' => 'Strict-Transport-Security (HSTS)',     'priority' => 'high'],
            ['header' => 'content-security-policy',   'name' => 'Content-Security-Policy (CSP)',        'priority' => 'high'],
            ['header' => 'x-frame-options',           'name' => 'X-Frame-Options',                     'priority' => 'medium'],
            ['header' => 'x-content-type-options',    'name' => 'X-Content-Type-Options',              'priority' => 'medium'],
            ['header' => 'referrer-policy',           'name' => 'Referrer-Policy',                     'priority' => 'low'],
            ['header' => 'permissions-policy',        'name' => 'Permissions-Policy',                  'priority' => 'low'],
        ];

        foreach ($secHeaders as $sh) {
            $val = $headers[$sh['header']] ?? null;
            if ($val) {
                $results[] = $this->pass(self::CAT, $sh['name'], "Header present: {$val}", [
                    'priority'  => $sh['priority'],
                    'raw_value' => $val,
                ]);
            } else {
                $results[] = $this->fail(self::CAT, $sh['name'], "Security header {$sh['name']} is missing.", [
                    'priority'       => $sh['priority'],
                    'details'        => "The {$sh['name']} HTTP header is not set. This can leave the site open to attacks.",
                    'recommendation' => "Add the {$sh['name']} header in your server configuration or middleware.",
                ]);
            }
        }

        // ── Directory Listing ─────────────────────────────────────────────────

        $dirUrl = rtrim($base, '/') . '/images/';
        [, $dirCode,] = $this->fetcher->curlHead($dirUrl, false);
        [$dirBody,,] = $this->fetcher->curlGet($dirUrl, false, 10);
        $dirListing = $dirCode === 200 && (str_contains($dirBody, 'Index of') || str_contains($dirBody, 'Directory listing'));
        $results[] = $dirListing
            ? $this->fail(self::CAT, 'Directory Listing Disabled', 'Directory listing appears to be enabled on /images/.', [
                'priority'       => 'high',
                'recommendation' => 'Disable directory listing in your web server config (Apache: Options -Indexes, Nginx: autoindex off).',
            ])
            : $this->pass(self::CAT, 'Directory Listing Disabled', 'Directory listing appears to be disabled.');

        // ── Sensitive File Exposure ───────────────────────────────────────────

        $sensitiveFiles = [
            '.env'          => ['priority' => 'critical', 'desc' => 'Contains environment variables and secrets'],
            'wp-config.php' => ['priority' => 'critical', 'desc' => 'WordPress database credentials'],
            'config.php'    => ['priority' => 'high',     'desc' => 'Application configuration file'],
            'backup.zip'    => ['priority' => 'high',     'desc' => 'Site backup archive'],
            'database.sql'  => ['priority' => 'critical', 'desc' => 'Raw database export'],
            'phpinfo.php'   => ['priority' => 'high',     'desc' => 'PHP configuration disclosure'],
            'composer.json' => ['priority' => 'medium',   'desc' => 'Dependency list'],
            'package.json'  => ['priority' => 'low',      'desc' => 'NPM package list'],
        ];

        foreach ($sensitiveFiles as $file => $meta) {
            $fileUrl = rtrim($base, '/') . '/' . $file;
            [, $fileCode,] = $this->fetcher->curlHead($fileUrl, false);

            if ($fileCode === 200) {
                $results[] = $this->fail(self::CAT, "Sensitive File: {$file}", "{$file} is publicly accessible!", [
                    'priority'       => $meta['priority'],
                    'details'        => "{$file} ({$meta['desc']}) is publicly accessible at {$fileUrl}.",
                    'recommendation' => "Block access to {$file} via server rules or move it outside the web root.",
                    'raw_value'      => "HTTP {$fileCode} at {$fileUrl}",
                ]);
            } elseif ($fileCode === 0) {
                $results[] = $this->warn(self::CAT, "Sensitive File: {$file}", "Could not verify {$file} accessibility.", [
                    'priority'  => $meta['priority'],
                    'raw_value' => "No response",
                ]);
            } else {
                $results[] = $this->pass(self::CAT, "Sensitive File: {$file}", "{$file} returns HTTP {$fileCode} — not publicly accessible.", [
                    'raw_value' => "HTTP {$fileCode}",
                ]);
            }
        }

        return $results;
    }
}
