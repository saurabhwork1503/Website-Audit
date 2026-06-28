<?php


// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// PageAvailabilityLiteService - used for internal pages during full-site audit
// Keeps internal page checks fast and avoids repeating domain-level checks.
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class PageAvailabilityLiteService extends BaseCheckService {
    private const CAT = 'availability';
    public function run(): array {
        $results = [];
        $url = $this->fetcher->getUrl();
        $code = $this->fetcher->getStatusCode();
        $final = $this->fetcher->getFinalUrl() ?? $url;

        if ($code >= 200 && $code < 400) {
            $results[] = $this->pass(self::CAT, 'Page Accessible', "Page responded with HTTP {$code}", ['priority' => 'critical', 'raw_value' => (string)$code]);
        } elseif ($code === 0) {
            $results[] = $this->fail(self::CAT, 'Page Accessible', 'Page is unreachable. No response received.', ['priority' => 'critical', 'recommendation' => 'Check if the URL is blocked, redirected incorrectly, or timing out.']);
        } else {
            $results[] = $this->fail(self::CAT, 'Page Accessible', "Page returned HTTP {$code}", ['priority' => 'critical', 'raw_value' => (string)$code]);
        }

        $results[] = $this->pass(self::CAT, 'Final Resolved URL', "Final URL: {$final}", ['raw_value' => $final]);

        $rt = $this->fetcher->getResponseTime();
        if ($rt < 1200) {
            $results[] = $this->pass(self::CAT, 'Page Response Time', "Response time: {$rt}ms", ['raw_value' => "{$rt}ms"]);
        } elseif ($rt < 3000) {
            $results[] = $this->warn(self::CAT, 'Page Response Time', "Response time: {$rt}ms", ['raw_value' => "{$rt}ms", 'recommendation' => 'Review server response time and caching for this page.']);
        } else {
            $results[] = $this->fail(self::CAT, 'Page Response Time', "Response time: {$rt}ms is slow", ['priority' => 'high', 'raw_value' => "{$rt}ms", 'recommendation' => 'This page is taking too long to respond. Check database queries, cache, CDN, or page builder weight.']);
        }

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// PageSeoLiteService - used for internal pages during full-site audit
// Skips domain-level checks like sitemap, robots, favicon and 404.
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class PageSeoLiteService extends BaseCheckService {
    private const CAT = 'seo';
    public function run(): array {
        $results = [];

        $title = $this->fetcher->getTitle();
        if (!$title) {
            $results[] = $this->fail(self::CAT, 'Page Title', 'No <title> tag found.', ['priority' => 'critical', 'recommendation' => 'Add a unique, descriptive title tag.']);
        } elseif (strlen($title) < 20) {
            $results[] = $this->warn(self::CAT, 'Page Title', "Title is short: \"{$title}\" (" . strlen($title) . ' chars)', ['priority' => 'high', 'raw_value' => $title]);
        } elseif (strlen($title) > 70) {
            $results[] = $this->warn(self::CAT, 'Page Title', "Title may be too long: \"{$title}\" (" . strlen($title) . ' chars)', ['raw_value' => $title]);
        } else {
            $results[] = $this->pass(self::CAT, 'Page Title', "Title present (" . strlen($title) . ' chars)', ['raw_value' => $title]);
        }

        $desc = $this->fetcher->getMeta('description');
        if (!$desc) {
            $results[] = $this->fail(self::CAT, 'Meta Description', 'Meta description is missing.', ['priority' => 'high', 'recommendation' => 'Add a unique meta description for this page.']);
        } elseif (strlen($desc) < 70) {
            $results[] = $this->warn(self::CAT, 'Meta Description', 'Meta description is short (' . strlen($desc) . ' chars).', ['raw_value' => $desc]);
        } else {
            $results[] = $this->pass(self::CAT, 'Meta Description', 'Meta description present (' . strlen($desc) . ' chars).', ['raw_value' => $desc]);
        }

        $robots = $this->fetcher->getMeta('robots') ?? '';
        $xRobots = strtolower($this->fetcher->getHeader('x-robots-tag') ?? '');
        $blocked = str_contains(strtolower($robots), 'noindex') || str_contains($xRobots, 'noindex');
        $results[] = $blocked
            ? $this->fail(self::CAT, 'Indexability', 'noindex detected on this page.', ['priority' => 'critical', 'recommendation' => 'Remove noindex if this page should be indexed.'])
            : $this->pass(self::CAT, 'Indexability', 'No noindex directive detected.');

        $canonicals = $this->fetcher->xpathQuery('//link[@rel="canonical"]/@href');
        $canonical = $canonicals[0]->nodeValue ?? '';
        $results[] = $canonical
            ? $this->pass(self::CAT, 'Canonical Tag', "Canonical: {$canonical}", ['raw_value' => $canonical])
            : $this->warn(self::CAT, 'Canonical Tag', 'No canonical tag found.', ['recommendation' => 'Add canonical tags on important internal pages.']);

        $h1s = $this->fetcher->xpathQuery('//h1');
        if (!$h1s) {
            $results[] = $this->fail(self::CAT, 'H1 Tag', 'No H1 tag found.', ['priority' => 'high', 'recommendation' => 'Add one clear H1 on this page.']);
        } elseif (count($h1s) > 1) {
            $results[] = $this->warn(self::CAT, 'Multiple H1 Tags', count($h1s) . ' H1 tags found.', ['recommendation' => 'Use one primary H1 per page.']);
        } else {
            $results[] = $this->pass(self::CAT, 'H1 Tag', 'One H1 tag found.', ['raw_value' => trim($h1s[0]->textContent)]);
        }

        $imgs = $this->fetcher->xpathQuery('//img');
        $missingAlt = 0;
        foreach ($imgs as $img) {
            if (trim((string)$img->getAttribute('alt')) === '') $missingAlt++;
        }
        if (!$imgs) {
            $results[] = $this->pass(self::CAT, 'Image Alt Text', 'No images found on this page.');
        } elseif ($missingAlt > 0) {
            $results[] = $this->warn(self::CAT, 'Image Alt Text', "{$missingAlt} of " . count($imgs) . ' images missing alt text.', ['recommendation' => 'Add alt text to meaningful images.']);
        } else {
            $results[] = $this->pass(self::CAT, 'Image Alt Text', 'All images have alt text.');
        }

        $jsonLd = $this->fetcher->xpathQuery('//script[@type="application/ld+json"]');
        $results[] = $jsonLd
            ? $this->pass(self::CAT, 'Schema Markup / JSON-LD', count($jsonLd) . ' JSON-LD block(s) found.')
            : $this->warn(self::CAT, 'Schema Markup / JSON-LD', 'No structured data found on this page.', ['priority' => 'low']);

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// MobileService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class MobileService extends BaseCheckService {
    private const CAT = 'mobile';
    public function run(): array {
        $results = [];

        $viewport = $this->fetcher->getMeta('viewport');
        if (!$viewport) {
            $results[] = $this->fail(self::CAT, 'Viewport Meta Tag', 'Viewport meta tag is missing.', [
                'priority' => 'critical',
                'recommendation' => 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to <head>.',
            ]);
        } elseif (!str_contains($viewport, 'width=device-width')) {
            $results[] = $this->warn(self::CAT, 'Viewport Meta Tag', "Viewport tag found but may not be optimal: {$viewport}", [
                'raw_value' => $viewport,
                'recommendation' => 'Use width=device-width, initial-scale=1 for full mobile responsiveness.',
            ]);
        } else {
            $results[] = $this->pass(self::CAT, 'Viewport Meta Tag', "Viewport: {$viewport}", ['raw_value' => $viewport]);
        }

        // Check for responsive CSS indicators
        $html = $this->fetcher->getHtml();
        $hasMediaQuery = str_contains($html, '@media') || str_contains($html, 'max-width') || str_contains($html, 'min-width');
        $results[] = $hasMediaQuery
            ? $this->pass(self::CAT, 'Responsive CSS', 'CSS media queries detected, suggesting responsive design.')
            : $this->warn(self::CAT, 'Responsive CSS', 'No CSS media queries detected in HTML.', [
                'recommendation' => 'Ensure CSS includes media queries for different screen sizes.',
            ]);

        $results[] = $this->manual(self::CAT, 'Mobile-Friendly Test (Google)', 'Automated mobile-friendly testing requires Google API.', [
            'details' => 'Use Google Mobile-Friendly Test or PageSpeed Insights for authoritative mobile analysis.',
            'recommendation' => 'Test manually at https://search.google.com/test/mobile-friendly',
        ]);

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// FormsService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class FormsService extends BaseCheckService {
    private const CAT = 'forms';
    public function run(): array {
        $results = [];
        $forms   = $this->fetcher->xpathQuery('//form');
        $count   = count($forms);

        if ($count === 0) {
            $results[] = $this->warn(self::CAT, 'Forms Detected', 'No HTML forms found on the homepage.', [
                'recommendation' => 'Verify forms exist on inner pages. Consider adding a contact form to the homepage.',
            ]);
            return $results;
        }

        $results[] = $this->pass(self::CAT, 'Forms Detected', "{$count} form(s) found on the page.");

        $hasEmail    = !empty($this->fetcher->xpathQuery('//input[@type="email"]'));
        $hasPhone    = !empty($this->fetcher->xpathQuery('//input[@type="tel"]'));
        $hasSubmit   = !empty($this->fetcher->xpathQuery('//input[@type="submit"] | //button[@type="submit"] | //button[not(@type)]'));
        $hasRequired = !empty($this->fetcher->xpathQuery('//input[@required] | //textarea[@required]'));
        $hasCaptcha  = str_contains(strtolower($this->fetcher->getHtml()), 'recaptcha') || str_contains(strtolower($this->fetcher->getHtml()), 'cf-turnstile') || str_contains(strtolower($this->fetcher->getHtml()), 'hcaptcha');

        $results[] = $this->pass(self::CAT, 'Email Input Field', $hasEmail ? 'Email input field found.' : 'No email field detected (may not be required).', $hasEmail ? [] : ['status' => 'warning', 'recommendation' => 'Add an email field if collecting user contact info.']);
        $results[] = $hasPhone
            ? $this->pass(self::CAT, 'Phone Input Field', 'Phone input field found.')
            : $this->warn(self::CAT, 'Phone Input Field', 'No phone/tel field detected.');
        $results[] = $hasSubmit
            ? $this->pass(self::CAT, 'Submit Button', 'Submit button found.')
            : $this->fail(self::CAT, 'Submit Button', 'No submit button detected in form(s).', ['priority' => 'high', 'recommendation' => 'Ensure every form has a submit button.']);
        $results[] = $hasRequired
            ? $this->pass(self::CAT, 'Required Field Attributes', 'Required attributes found on form fields.')
            : $this->warn(self::CAT, 'Required Field Attributes', 'No required attributes found on form fields.', ['recommendation' => 'Add the required attribute to mandatory fields.']);
        $results[] = $hasCaptcha
            ? $this->pass(self::CAT, 'Spam Protection / CAPTCHA', 'CAPTCHA or spam protection detected.')
            : $this->warn(self::CAT, 'Spam Protection / CAPTCHA', 'No CAPTCHA detected on forms.', ['recommendation' => 'Add Google reCAPTCHA or similar to prevent spam submissions.']);
        $results[] = $this->manual(self::CAT, 'Form Submission & Email Delivery', 'Actual form submission must be tested manually.', [
            'details' => 'Submit a test entry and verify it arrives in the CRM/inbox.',
            'recommendation' => 'Test form end-to-end: submit → receive email/CRM entry.',
        ]);

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// ContactService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class ContactService extends BaseCheckService {
    private const CAT = 'contact';
    public function run(): array {
        $results = [];
        $text    = strip_tags($this->fetcher->getHtml());

        // Phone
        $hasPhone = preg_match('/(\+?\d[\d\s\-\(\)]{7,}\d)/', $text);
        $results[] = $hasPhone
            ? $this->pass(self::CAT, 'Phone Number', 'Phone number detected on page.')
            : $this->warn(self::CAT, 'Phone Number', 'No phone number detected on homepage.', ['recommendation' => 'Display contact phone number prominently on the homepage.']);

        // Email
        $hasEmail = preg_match('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', $text);
        $results[] = $hasEmail
            ? $this->pass(self::CAT, 'Email Address', 'Email address detected on page.')
            : $this->warn(self::CAT, 'Email Address', 'No email address detected on homepage.', ['recommendation' => 'Add a contact email address.']);

        // Address
        $hasAddress = preg_match('/(street|avenue|road|lane|blvd|floor|suite|office|plot|sector|nagar|colony|district)/i', $text) || preg_match('/\b\d{5,6}\b/', $text);
        $results[] = $hasAddress
            ? $this->pass(self::CAT, 'Address / Location', 'Physical address or location info detected.')
            : $this->warn(self::CAT, 'Address / Location', 'No address info detected.', ['recommendation' => 'Add a physical address or service area information.']);

        // Social media
        $html = strtolower($this->fetcher->getHtml());
        $socials = [];
        foreach (['facebook', 'instagram', 'twitter', 'x.com', 'linkedin', 'youtube', 'pinterest', 'tiktok'] as $s) {
            if (str_contains($html, $s)) $socials[] = $s;
        }
        $results[] = !empty($socials)
            ? $this->pass(self::CAT, 'Social Media Links', 'Social links detected: ' . implode(', ', $socials))
            : $this->warn(self::CAT, 'Social Media Links', 'No social media links found.', ['recommendation' => 'Add links to social media profiles.']);

        // WhatsApp
        $hasWa = str_contains($html, 'wa.me') || str_contains($html, 'whatsapp');
        $results[] = $hasWa
            ? $this->pass(self::CAT, 'WhatsApp Link', 'WhatsApp link or reference found.')
            : $this->warn(self::CAT, 'WhatsApp Link', 'No WhatsApp link detected.', ['recommendation' => 'Add a WhatsApp click-to-chat link if relevant to your audience.']);

        // Google Maps
        $hasMaps = str_contains($html, 'maps.google') || str_contains($html, 'google.com/maps') || str_contains($html, 'maps.googleapis');
        $results[] = $hasMaps
            ? $this->pass(self::CAT, 'Google Maps', 'Google Maps embed or link found.')
            : $this->warn(self::CAT, 'Google Maps', 'No Google Maps embed detected.', ['recommendation' => 'Embed a Google Map for physical business locations.']);

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// TrackingService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class TrackingService extends BaseCheckService {
    private const CAT = 'tracking';
    public function run(): array {
        $results = [];
        $html    = $this->fetcher->getHtml();
        $lower   = strtolower($html);

        $hasGA4  = str_contains($lower, 'gtag') && str_contains($lower, 'g-');
        $hasUA   = str_contains($lower, 'google-analytics.com/analytics.js') || str_contains($lower, "ua-");
        $hasGTM  = str_contains($lower, 'googletagmanager.com/gtm.js');
        $hasMeta = str_contains($lower, 'connect.facebook.net') || str_contains($lower, 'fbq(');
        $hasLI   = str_contains($lower, 'snap.licdn.com') || str_contains($lower, '_linkedin_partner');
        $hasAds  = str_contains($lower, 'google_conversion') || str_contains($lower, 'googleadservices');

        $results[] = ($hasGA4 || $hasUA)
            ? $this->pass(self::CAT, 'Google Analytics / GA4', $hasGA4 ? 'GA4 (gtag) detected.' : 'Universal Analytics detected.')
            : $this->warn(self::CAT, 'Google Analytics / GA4', 'Google Analytics not detected.', ['priority' => 'high', 'recommendation' => 'Install Google Analytics 4 (GA4) for traffic tracking.']);

        $results[] = $hasGTM
            ? $this->pass(self::CAT, 'Google Tag Manager', 'GTM snippet detected.')
            : $this->warn(self::CAT, 'Google Tag Manager', 'Google Tag Manager not detected.', ['recommendation' => 'Consider using GTM to manage all tracking tags.']);

        $results[] = $hasMeta
            ? $this->pass(self::CAT, 'Meta Pixel (Facebook)', 'Meta Pixel detected.')
            : $this->warn(self::CAT, 'Meta Pixel (Facebook)', 'Meta Pixel not detected.', ['recommendation' => 'Install Meta Pixel for Facebook/Instagram advertising tracking.']);

        $results[] = $hasLI
            ? $this->pass(self::CAT, 'LinkedIn Insight Tag', 'LinkedIn Insight Tag detected.')
            : $this->warn(self::CAT, 'LinkedIn Insight Tag', 'LinkedIn Insight Tag not detected.', ['recommendation' => 'Install if running LinkedIn ad campaigns.', 'priority' => 'low']);

        $results[] = $hasAds
            ? $this->pass(self::CAT, 'Google Ads Conversion Tag', 'Google Ads tag detected.')
            : $this->warn(self::CAT, 'Google Ads Conversion Tag', 'Google Ads conversion tag not detected.', ['recommendation' => 'Install if running Google Ads campaigns.', 'priority' => 'low']);

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// WordPressService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class WordPressService extends BaseCheckService {
    private const CAT = 'wordpress';
    public function run(): array {
        $results = [];
        $html    = strtolower($this->fetcher->getHtml());
        $base    = $this->fetcher->getBaseUrl();
        $isWP    = str_contains($html, 'wp-content') || str_contains($html, 'wp-includes');

        if (!$isWP) {
            $results[] = $this->pass(self::CAT, 'WordPress Detection', 'Site does not appear to be WordPress.', ['status' => 'skipped']);
            return $results;
        }

        $results[] = $this->pass(self::CAT, 'WordPress Detection', 'WordPress CMS detected.');

        // wp-login.php
        [, $loginCode,] = $this->fetcher->curlHead("{$base}/wp-login.php", false);
        $results[] = ($loginCode === 200)
            ? $this->warn(self::CAT, 'wp-login.php Accessible', 'wp-login.php is publicly accessible.', ['priority' => 'high', 'recommendation' => 'Protect wp-login.php with IP whitelist or plugin like WP Cerber.'])
            : $this->pass(self::CAT, 'wp-login.php Accessible', "wp-login.php returns HTTP {$loginCode} — access restricted.");

        // xmlrpc.php
        [, $xmlrpcCode,] = $this->fetcher->curlHead("{$base}/xmlrpc.php", false);
        $results[] = ($xmlrpcCode === 200)
            ? $this->warn(self::CAT, 'xmlrpc.php', 'xmlrpc.php is accessible. This can be a brute-force target.', ['priority' => 'high', 'recommendation' => 'Disable xmlrpc.php unless needed. Use security plugin to block it.'])
            : $this->pass(self::CAT, 'xmlrpc.php', 'xmlrpc.php is not publicly accessible.');

        // wp-json
        [, $apiCode,] = $this->fetcher->curlHead("{$base}/wp-json/wp/v2/users", false);
        $results[] = ($apiCode === 200)
            ? $this->warn(self::CAT, 'WP REST API User Enumeration', 'wp-json/wp/v2/users is accessible — usernames may be exposed.', ['priority' => 'medium', 'recommendation' => 'Disable user enumeration via REST API using a security plugin.'])
            : $this->pass(self::CAT, 'WP REST API User Enumeration', 'WP REST API user endpoint is not publicly accessible.');

        // Generator meta
        $generator = $this->fetcher->getMeta('generator');
        $results[] = ($generator && str_contains(strtolower($generator), 'wordpress'))
            ? $this->warn(self::CAT, 'WordPress Version Exposure', "Generator meta reveals: {$generator}", ['priority' => 'medium', 'recommendation' => 'Remove the WordPress version from the generator meta tag.'])
            : $this->pass(self::CAT, 'WordPress Version Exposure', 'WordPress version not exposed in generator meta.');

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// ShopifyService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class ShopifyService extends BaseCheckService {
    private const CAT = 'shopify';
    public function run(): array {
        $results = [];
        $html    = strtolower($this->fetcher->getHtml());
        $base    = $this->fetcher->getBaseUrl();
        $headers = $this->fetcher->getHeaders();

        $isShopify = str_contains($html, 'cdn.shopify.com') || str_contains($html, 'shopify.theme') || isset($headers['x-shopify-stage']);

        if (!$isShopify) {
            $results[] = $this->pass(self::CAT, 'Shopify Detection', 'Site does not appear to be Shopify.', ['status' => 'skipped']);
            return $results;
        }

        $results[] = $this->pass(self::CAT, 'Shopify Platform Detected', 'Shopify CMS confirmed.');

        // Cart page
        [, $cartCode,] = $this->fetcher->curlHead("{$base}/cart", false);
        $results[] = ($cartCode === 200)
            ? $this->pass(self::CAT, 'Cart Page', '/cart is accessible.')
            : $this->warn(self::CAT, 'Cart Page', "/cart returned HTTP {$cartCode}.", ['recommendation' => 'Verify the cart page is functional.']);

        // Collections
        [, $colCode,] = $this->fetcher->curlHead("{$base}/collections/all", false);
        $results[] = ($colCode === 200)
            ? $this->pass(self::CAT, 'Collections Page', '/collections/all is accessible.')
            : $this->warn(self::CAT, 'Collections Page', "/collections/all returned HTTP {$colCode}.");

        // Sitemap
        [, $smCode,] = $this->fetcher->curlHead("{$base}/sitemap.xml", false);
        $results[] = ($smCode === 200)
            ? $this->pass(self::CAT, 'Shopify Sitemap', 'sitemap.xml found.')
            : $this->fail(self::CAT, 'Shopify Sitemap', 'sitemap.xml not found.', ['recommendation' => 'Ensure sitemap is enabled in Shopify preferences.']);

        $results[] = $this->manual(self::CAT, 'Checkout Flow', 'Must be tested manually with a real or test order.', [
            'recommendation' => 'Place a test order through to the thank-you page.',
        ]);

        return $results;
    }
}

// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
// PostLaunchService
// ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
class PostLaunchService extends BaseCheckService {
    private const CAT = 'post_launch';
    public function run(): array {
        $results = [];
        $base    = $this->fetcher->getBaseUrl();
        $html    = $this->fetcher->getHtml();
        $lower   = strtolower($html);
        $code    = $this->fetcher->getStatusCode();

        // Live on domain
        $results[] = ($code >= 200 && $code < 400)
            ? $this->pass(self::CAT, 'Website Live on Final Domain', "Site is live — HTTP {$code}.", ['priority' => 'critical'])
            : $this->fail(self::CAT, 'Website Live on Final Domain', "Site returned HTTP {$code}.", ['priority' => 'critical']);

        // SSL
        $isHttps = str_starts_with($this->fetcher->getFinalUrl() ?? $this->fetcher->getUrl(), 'https://');
        $results[] = $isHttps
            ? $this->pass(self::CAT, 'SSL Working', 'HTTPS is active.', ['priority' => 'critical'])
            : $this->fail(self::CAT, 'SSL Working', 'SSL not active on final URL.', ['priority' => 'critical', 'recommendation' => 'Enable HTTPS before launch.']);

        // Noindex check
        $robots   = $this->fetcher->getMeta('robots') ?? '';
        $noindex  = str_contains(strtolower($robots), 'noindex');
        $xRobots  = strtolower($this->fetcher->getHeader('x-robots-tag') ?? '');
        $headerNoindex = str_contains($xRobots, 'noindex');
        $results[] = ($noindex || $headerNoindex)
            ? $this->fail(self::CAT, 'No Staging noindex Tags', 'noindex detected! Search engines will not index this site.', ['priority' => 'critical', 'recommendation' => 'Remove noindex tags before going live.'])
            : $this->pass(self::CAT, 'No Staging noindex Tags', 'No noindex tags found — site is indexable.', ['priority' => 'critical']);

        // Staging/test content
        $stagingWords = ['staging', 'coming soon', 'lorem ipsum', 'under construction', 'test site', 'demo site'];
        $hasStaging = false;
        foreach ($stagingWords as $w) {
            if (str_contains($lower, $w)) { $hasStaging = true; break; }
        }
        $results[] = $hasStaging
            ? $this->warn(self::CAT, 'No Test Content Visible', 'Staging or placeholder content may be present.', ['priority' => 'high', 'recommendation' => 'Remove all test/lorem ipsum content before launch.'])
            : $this->pass(self::CAT, 'No Test Content Visible', 'No obvious staging or placeholder content detected.');

        // Tracking
        $hasGA = str_contains($lower, 'gtag') || str_contains($lower, 'google-analytics');
        $results[] = $hasGA
            ? $this->pass(self::CAT, 'Tracking Codes Installed', 'Google Analytics tracking code detected.')
            : $this->warn(self::CAT, 'Tracking Codes Installed', 'No analytics tracking code detected.', ['priority' => 'high', 'recommendation' => 'Install GA4 or GTM before launch.']);

        // 404 page
        $fake = rtrim($base, '/') . '/this-does-not-exist-' . uniqid();
        [, $notFound,] = $this->fetcher->curlHead($fake, false);
        $results[] = ($notFound === 404)
            ? $this->pass(self::CAT, '404 Page Working', 'Server returns proper 404 for missing pages.')
            : $this->warn(self::CAT, '404 Page Working', "404 test returned HTTP {$notFound}.", ['recommendation' => 'Configure custom 404 error page.']);

        // Nav links (heuristic count)
        $navLinks = $this->fetcher->xpathQuery('//nav//a | //header//a');
        $results[] = count($navLinks) > 0
            ? $this->pass(self::CAT, 'Main Navigation Links', count($navLinks) . ' navigation link(s) detected.')
            : $this->warn(self::CAT, 'Main Navigation Links', 'No navigation links detected.', ['recommendation' => 'Ensure main navigation is functional.']);

        // Footer links
        $footerLinks = $this->fetcher->xpathQuery('//footer//a');
        $results[] = count($footerLinks) > 0
            ? $this->pass(self::CAT, 'Footer Links', count($footerLinks) . ' footer link(s) detected.')
            : $this->warn(self::CAT, 'Footer Links', 'No footer links detected.', ['recommendation' => 'Ensure footer contains useful navigation links.']);

        // Legal / policy page link detection anywhere in the page, including footer.
        $policyLinks = [];
        $policyKeywords = ['privacy', 'terms', 'condition', 'refund', 'return', 'shipping', 'cancellation', 'policy'];
        foreach ($this->fetcher->xpathQuery('//a[@href]') as $a) {
            $href = strtolower(trim((string)$a->getAttribute('href')));
            $text = strtolower(trim((string)$a->textContent));
            foreach ($policyKeywords as $kw) {
                if (str_contains($href, $kw) || str_contains($text, $kw)) {
                    $label = trim((string)$a->textContent) ?: (string)$a->getAttribute('href');
                    $policyLinks[$label] = true;
                    break;
                }
            }
        }
        $results[] = $policyLinks
            ? $this->pass(self::CAT, 'Legal / Policy Pages Linked', 'Policy-related page link(s) detected anywhere on the page: ' . implode(', ', array_slice(array_keys($policyLinks), 0, 5)), ['priority' => 'high'])
            : $this->warn(self::CAT, 'Legal / Policy Pages Linked', 'No privacy/terms/refund/shipping policy links detected on this page.', ['priority' => 'high', 'recommendation' => 'Add policy links in footer or another consistent navigation area.']);

        // Manual checks
        $manuals = [
            ['Payment Gateway', 'Test a complete transaction end-to-end.'],
            ['Checkout / Order Flow', 'Verify cart → checkout → confirmation works.'],
            ['CRM Lead Receiving', 'Submit form and confirm lead appears in CRM.'],
            ['Admin Panel Access', 'Verify admin panel is accessible with correct credentials.'],
            ['Content Client Approved', 'Get final content sign-off from client.'],
            ['Legal Content Accuracy', 'Open the linked policy pages and verify the actual legal content is updated and approved.'],
        ];
        foreach ($manuals as [$name, $rec]) {
            $results[] = $this->manual(self::CAT, $name, 'Manual verification required before launch.', ['recommendation' => $rec, 'priority' => 'high']);
        }

        return $results;
    }
}
