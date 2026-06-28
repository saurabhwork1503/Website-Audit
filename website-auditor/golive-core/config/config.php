<?php

declare(strict_types=1);

return [
    // Default is SQLite so it runs on XAMPP/cPanel without Composer or Laravel.
    // For MySQL, change driver to mysql and update credentials.
    'db' => [
        'driver' => 'files', // files, sqlite or mysql
        'files_path' => __DIR__ . '/../storage/data.json',
        'sqlite_path' => __DIR__ . '/../storage/database.sqlite',
        'mysql' => [
            'host' => 'localhost',
            'database' => 'website_auditor',
            'username' => 'root',
            'password' => '',
            'charset' => 'utf8mb4',
        ],
    ],
    'app' => [
        'name' => 'WebAudit Pro',
        'timezone' => 'Asia/Kolkata',
    ],

    // Full website audit crawler settings. No API key is required for sitemap parsing or internal crawling.
    'crawler' => [
        'enabled' => true,
        'max_pages' => 100,
        'max_depth' => 3,
        'max_sitemaps' => 50,
        'crawl_delay_ms' => 100,
        'timeout' => 6,
        'pages_per_crawl_step' => 1,
        // Internal pages use a faster checklist to prevent full-site scans from becoming too slow.
        // Homepage still gets the full checklist.
        'internal_page_checks' => ['availability', 'seo', 'mobile'],
        'use_sitemap_first' => true,
        'fallback_to_internal_crawl' => true,
    ],

    // Optional API configuration. Keep these values server-side only.
    'google' => [
        // PageSpeed Insights API key. Used for Lighthouse/Core Web Vitals checks when integrated.
        'pagespeed_api_key' => '',

        // Search Console requires OAuth 2.0, not just an API key.
        'search_console' => [
            'client_id' => '',
            'client_secret' => '',
            'redirect_uri' => '',
        ],
    ],
];
