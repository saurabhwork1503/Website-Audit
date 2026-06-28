<?php
require __DIR__ . '/../bootstrap.php';
$id = (int)($_GET['id'] ?? 0);
$scan = Scan::find($id);
if (!$scan) redirect_to('index.php?error=' . urlencode('Scan not found.'));
$newId = Scan::create([
    'url' => $scan['url'],
    'normalized_url' => $scan['normalized_url'],
    'audit_mode' => $scan['audit_mode'] ?? 'one_page',
    'status' => 'pending',
    'progress' => 0,
    'total_urls' => ($scan['audit_mode'] ?? 'one_page') === 'full_website' ? 0 : 1,
    'current_check' => ($scan['audit_mode'] ?? 'one_page') === 'full_website' ? 'Waiting to start full website discovery...' : 'Waiting to start page scan...',
    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
]);
redirect_to('progress.php?id=' . $newId);
