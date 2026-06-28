# WebAudit Pro — Core PHP Version

This is the **Core PHP conversion** of the Laravel website pre-launch / post-launch audit project.

It does not require Laravel, Composer, Artisan, migrations, or a queue worker.

## What changed from Laravel

- Laravel routes converted to normal PHP pages.
- Blade views converted to PHP/HTML pages.
- Laravel Models converted to Core PHP classes.
- Laravel Job/Queue converted to step-by-step AJAX execution.
- Database migrations converted to auto-created storage.
- The progress bar is real: every AJAX request runs the next scan category and updates progress.
- Default storage is JSON file storage for easy XAMPP/cPanel testing.
- Optional SQLite/MySQL structure is also available in `lib/Database.php`.

## Folder Structure

```text
golive-core/
├── bootstrap.php
├── config/
│   └── config.php
├── lib/
│   ├── helpers.php
│   ├── view.php
│   ├── FileStore.php
│   └── Database.php
├── classes/
│   ├── Scan.php
│   ├── ScanResult.php
│   ├── ScanRunner.php
│   ├── HttpFetchService.php
│   └── Checks/
│       ├── BaseCheckService.php
│       ├── AvailabilityService.php
│       ├── SslSecurityService.php
│       ├── SeoService.php
│       ├── PerformanceService.php
│       └── AllOtherServices.php
├── public/
│   ├── index.php
│   ├── start.php
│   ├── progress.php
│   ├── report.php
│   ├── history.php
│   ├── rerun.php
│   ├── delete.php
│   ├── api/
│   │   ├── status.php
│   │   └── run-step.php
│   └── assets/
│       └── app.css
└── storage/
```

## Requirements

- PHP 8.1+
- Recommended PHP extensions:
  - curl
  - openssl
  - dom
  - libxml
  - mbstring

The app has fallback for missing cURL, but cURL is strongly recommended for accurate scanning.

## How to run locally on XAMPP

1. Extract the folder inside `htdocs`.
2. Open:

```text
http://localhost/golive-core/public/
```

3. Enter a website URL and start scan.

## How to run with PHP built-in server

```bash
cd golive-core
php -S localhost:8000 -t public
```

Open:

```text
http://localhost:8000
```

## Storage

By default, the app uses JSON file storage:

```php
'driver' => 'files'
```

The data file is auto-created here:

```text
storage/data.json
```

This is easiest for local testing and small internal usage.

## Switching to SQLite or MySQL

Edit `config/config.php`:

```php
'driver' => 'sqlite'
```

or

```php
'driver' => 'mysql'
```

Then update the credentials in the same config file.

## Important Notes

Some checks cannot be fully automated only by entering a URL. Those checks are marked as **Manual Review** instead of giving a false pass/fail.

Examples:

- Actual form email delivery
- Payment gateway success
- Checkout order testing
- CRM lead receiving
- Admin panel access
- Client content approval
- Legal policy correctness

## Why this avoids timeout issues better than the Laravel version

The Laravel version used one long job/queue. On shared hosting or XAMPP this can hit `max_execution_time`.

This Core PHP version runs one checklist category per AJAX request:

1. Progress page loads.
2. JavaScript calls `api/run-step.php`.
3. One scan category runs.
4. Result is saved.
5. Progress updates.
6. JavaScript calls the next step.

This keeps each request smaller and makes the progress bar genuinely move category-by-category.

## Go-live deployment note

For public hosting, point the domain/subdomain document root to the `public/` folder.

If your hosting does not allow that, upload the contents of `public/` into your web root and update the `require ../bootstrap.php` paths accordingly.


## Excel Export

The PDF export button has been replaced with an Excel export option.

Open a completed report and click:

```text
Export Excel
```

The export downloads an `.xls` file that opens in Microsoft Excel, Google Sheets, and LibreOffice Calc.

The Excel report includes:

- Website URL
- Scan ID
- Scan date
- Overall score
- Status summary
- Category scores
- Detailed checklist results
- Priority
- Issue summary
- Details
- Recommendations
- Raw values

## Result Filters

The report page now includes status filters.

Available filters:

- Passed
- Failed
- Warning
- Manual Review
- Skipped

You can select one or multiple statuses and click **Apply Filter**.

The Excel export follows the same filter selected on the report page. For example, if you select only Failed and Manual Review, the Excel file will export only those results.

## Google APIs Setup Notes

For PageSpeed/Core Web Vitals, use the PageSpeed Insights API with a Google Cloud API key.

For Google Search Console data, use OAuth 2.0 credentials because Search Console data belongs to a verified Google user/property. A simple API key is not enough for private Search Console performance/indexing data.

## Update: One Page vs Full Website Audit

This version supports two audit modes from the homepage:

1. **Only this page**  
   Keeps the original behaviour. The tool audits only the URL entered by the user.

2. **Full website audit**  
   The tool first runs a URL discovery phase and then audits the discovered page list.

### Full Website Discovery Flow

When Full Website Audit is selected, the system will:

1. Check `robots.txt` for sitemap declarations.
2. Check common sitemap locations:
   - `/sitemap.xml`
   - `/sitemap_index.xml`
   - `/sitemap-index.xml`
   - `/page-sitemap.xml`
   - `/post-sitemap.xml`
   - `/product-sitemap.xml`
   - `/collections/sitemap.xml`
3. Parse sitemap index files and nested sitemap files.
4. Extract valid same-domain page URLs.
5. Remove duplicate URLs and non-page assets such as images, PDFs, CSS, JS, ZIP files, videos, fonts, etc.
6. Prepare the audit queue.
7. Audit every discovered URL category by category.

If no sitemap is found automatically, the progress page pauses and asks the user to choose:

- Enter sitemap URL manually
- Continue with homepage internal link crawling
- Cancel scan

### Progress Bar Logic

The progress bar now has two stages for Full Website Audit:

- **Discovery Stage**: sitemap detection, sitemap parsing, URL filtering, queue preparation.
- **Audit Stage**: page-wise checks across discovered URLs.

Full website audit progress is calculated using:

```text
completed checks / total checks × progress range
```

The ETA is calculated from the remaining checks. It is an estimate and will vary based on server speed, target website speed, and number of discovered URLs.

### Crawler Safety Settings

Edit `config/config.php`:

```php
'crawler' => [
    'enabled' => true,
    'max_pages' => 100,
    'max_depth' => 3,
    'max_sitemaps' => 50,
    'crawl_delay_ms' => 250,
    'timeout' => 15,
    'use_sitemap_first' => true,
    'fallback_to_internal_crawl' => true,
],
```

Do not set `max_pages` too high on shared hosting or XAMPP. Large Shopify/WordPress websites can easily contain thousands of URLs, which may slow the scanner or overload the server.

### API Requirement

No API key is required for:

- sitemap detection
- sitemap parsing
- homepage crawling
- whole website URL discovery
- normal page-level audit checks

API keys are only needed for Google-specific data such as:

- PageSpeed Insights
- Core Web Vitals from Google
- Search Console indexing data
- URL Inspection API

## Update Notes - Full Website Audit Stability Fix

This version includes fixes for the issues found during full website testing:

1. **File storage race-condition fix**
   - `lib/FileStore.php` now uses shared/exclusive file locks with retry logic.
   - This prevents XAMPP/Windows `file_get_contents(): Permission denied` notices while AJAX status and scanner requests are reading/writing `storage/data.json` at the same time.

2. **Current page display fix**
   - The progress page now shows the actual page currently being scanned instead of always showing the homepage.

3. **Faster internal page audit**
   - Homepage gets the full checklist.
   - Internal pages use a lighter checklist by default: Availability, SEO, Mobile.
   - Contact/enquiry/career/RFQ pages also get Forms and Contact checks.
   - You can change this in `config/config.php`:

```php
'crawler' => [
    'internal_page_checks' => ['availability', 'seo', 'mobile'],
]
```

4. **Policy page detection improved**
   - Legal/policy links are now detected from anywhere on the page, including footer links.
   - Privacy, Terms, Refund, Return, Shipping, Cancellation and Policy links are counted.

5. **Better scanner error output**
   - The progress page now shows a clearer scanner error message if the AJAX response fails.

### Important XAMPP note
If you still see storage permission issues, delete `storage/data.json` once and reload the project. The system will recreate it automatically. Also make sure the `storage` folder is writable by Apache/PHP.

## Update: Sitemap + Homepage Crawl Stability Fix

This build includes additional fixes for full website discovery:

- Yoast/WordPress sitemap parsing now handles `urlset` and `sitemapindex` more safely.
- `www` and non-`www` URLs are treated as the same website during sitemap filtering.
- Homepage internal crawling is now split across multiple AJAX requests instead of crawling all pages in one PHP request.
- This prevents `Maximum execution time exceeded` errors during homepage crawl.
- HTTP fetch timeout is reduced in `config/config.php` to keep each request short.
- Discovery progress now updates while internal pages are being crawled.

If you still see stale errors after replacing files, delete:

```text
storage/data.json
```

The app will recreate it automatically.
