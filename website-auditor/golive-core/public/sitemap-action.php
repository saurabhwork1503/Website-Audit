<?php
require __DIR__ . '/../bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect_to('index.php');
$id = (int)($_POST['id'] ?? 0);
$scan = Scan::find($id);
if (!$scan) redirect_to('index.php?error=' . urlencode('Scan not found.'));

$action = $_POST['action'] ?? 'manual_sitemap';
$cache = json_decode((string)($scan['discovery_cache'] ?? ''), true);
$cache = is_array($cache) ? $cache : [];

if ($action === 'manual_sitemap') {
    $sitemapUrl = trim($_POST['sitemap_url'] ?? '');
    if (!validate_url_input($sitemapUrl)) {
        redirect_to('progress.php?id=' . $id . '&error=' . urlencode('Please enter a valid sitemap URL.'));
    }
    $sitemapUrl = normalize_url($sitemapUrl);
    $cache['manual_sitemap_url'] = $sitemapUrl;
    $cache['sitemap_candidates'][] = $sitemapUrl;
    $cache['valid_sitemaps'][] = $sitemapUrl;
    $cache['messages'][] = 'Manual sitemap submitted: ' . $sitemapUrl;
    Scan::update($id, [
        'status' => 'discovering',
        'discovery_step_index' => 2,
        'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'progress' => max(35, (int)($scan['progress'] ?? 0)),
        'estimated_seconds' => 35,
        'current_check' => 'Manual sitemap received. Parsing sitemap URLs...',
    ]);
    redirect_to('progress.php?id=' . $id);
}

if ($action === 'crawl_homepage') {
    $cache['messages'][] = 'Sitemap not used. Homepage internal link crawling selected.';
    Scan::update($id, [
        'status' => 'discovering',
        'discovery_step_index' => 10,
        'discovery_cache' => json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'progress' => 45,
        'estimated_seconds' => 45,
        'current_check' => 'Crawling internal links from homepage...',
    ]);
    redirect_to('progress.php?id=' . $id);
}

if ($action === 'cancel') {
    Scan::update($id, [
        'status' => 'cancelled',
        'progress' => 100,
        'estimated_seconds' => 0,
        'current_check' => 'Scan cancelled.',
        'completed_at' => now_sql(),
    ]);
    redirect_to('progress.php?id=' . $id);
}

redirect_to('progress.php?id=' . $id);
