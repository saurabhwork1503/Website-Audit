<?php
require __DIR__ . '/../bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect_to('index.php');
$url = trim($_POST['url'] ?? '');
if (!validate_url_input($url)) {
    redirect_to('index.php?error=' . urlencode('Please enter a valid website URL.'));
}
$normalized = normalize_url($url);
$auditMode = $_POST['audit_mode'] ?? 'one_page';
$auditMode = $auditMode === 'full_website' ? 'full_website' : 'one_page';

$id = Scan::create([
    'url' => $url,
    'normalized_url' => $normalized,
    'audit_mode' => $auditMode,
    'status' => 'pending',
    'progress' => 0,
    'total_urls' => $auditMode === 'full_website' ? 0 : 1,
    'current_check' => $auditMode === 'full_website' ? 'Waiting to start full website discovery...' : 'Waiting to start page scan...',
    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
]);
redirect_to('progress.php?id=' . $id);
