<?php
require __DIR__ . '/../bootstrap.php';

$id = (int)($_GET['id'] ?? 0);
$scan = Scan::find($id);
if (!$scan) {
    http_response_code(404);
    echo 'Scan not found.';
    exit;
}

$allowedStatuses = ['passed', 'failed', 'warning', 'manual', 'skipped'];
$selectedStatuses = $_GET['status'] ?? [];
if (is_string($selectedStatuses)) {
    $selectedStatuses = array_filter(array_map('trim', explode(',', $selectedStatuses)));
}
$selectedStatuses = array_values(array_intersect($allowedStatuses, (array)$selectedStatuses));
$isFiltered = count($selectedStatuses) > 0;

$results = ScanResult::groupedByCategory($id);
$statusCounts = Scan::statusCounts($id);
$categoryScores = [];
foreach (ScanRunner::CATEGORIES as $key => $label) {
    $categoryScores[$key] = Scan::scoreForCategory($id, $key);
}

$filenameHost = parse_url($scan['normalized_url'], PHP_URL_HOST) ?: 'website';
$filenameHost = preg_replace('/[^a-zA-Z0-9\-]+/', '-', $filenameHost);
$filename = 'website-audit-' . $filenameHost . '-scan-' . $id . '.xls';

header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel compatibility.
?>
<!doctype html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Arial, sans-serif; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #999; padding: 8px; vertical-align: top; }
        th { background: #1f2937; color: #ffffff; font-weight: bold; }
        .title { font-size: 20px; font-weight: bold; background: #111827; color: #ffffff; }
        .section { background: #e5e7eb; font-weight: bold; }
        .passed { background: #dcfce7; }
        .failed { background: #fee2e2; }
        .warning { background: #fef3c7; }
        .manual { background: #dbeafe; }
        .skipped { background: #f3f4f6; }
    </style>
</head>
<body>
<table>
    <tr><td colspan="9" class="title">Website Audit Report</td></tr>
    <tr><td><strong>Website URL</strong></td><td colspan="8"><?= e($scan['normalized_url']) ?></td></tr>
    <tr>
        <td><strong>Scan ID</strong></td><td><?= (int)$id ?></td>
        <td><strong>Scan Date</strong></td><td><?= e($scan['created_at']) ?></td>
        <td><strong>Status</strong></td><td><?= e($scan['status']) ?></td>
        <td><strong>Overall Score</strong></td><td colspan="2"><?= e($scan['overall_score'] ?? 0) ?>%</td>
    </tr>
    <tr>
        <td><strong>Audit Mode</strong></td><td colspan="3"><?= e(($scan['audit_mode'] ?? 'one_page') === 'full_website' ? 'Full Website' : 'Only One Page') ?></td>
        <td><strong>Pages Audited</strong></td><td colspan="4"><?= (int)($scan['completed_urls'] ?? 1) ?> / <?= (int)($scan['total_urls'] ?? 1) ?></td>
    </tr>
    <tr><td><strong>Filter Applied</strong></td><td colspan="8"><?= $isFiltered ? e(implode(', ', $selectedStatuses)) : 'All statuses' ?></td></tr>
    <tr><td colspan="9"></td></tr>

    <tr><td colspan="9" class="section">Status Summary</td></tr>
    <tr>
        <th>Passed</th><th>Warning</th><th>Failed</th><th>Manual Review</th><th>Skipped</th><th colspan="4">Notes</th>
    </tr>
    <tr>
        <td><?= (int)($statusCounts['passed'] ?? 0) ?></td>
        <td><?= (int)($statusCounts['warning'] ?? 0) ?></td>
        <td><?= (int)($statusCounts['failed'] ?? 0) ?></td>
        <td><?= (int)($statusCounts['manual'] ?? 0) ?></td>
        <td><?= (int)($statusCounts['skipped'] ?? 0) ?></td>
        <td colspan="4">Manual Review means the item cannot be verified safely only by URL scanning.</td>
    </tr>
    <tr><td colspan="9"></td></tr>

    <tr><td colspan="9" class="section">Category Scores</td></tr>
    <tr><th>Category</th><th>Score</th><th colspan="7">Category Key</th></tr>
    <?php foreach (ScanRunner::CATEGORIES as $key => $label): ?>
        <tr><td><?= e($label) ?></td><td><?= (int)$categoryScores[$key] ?>%</td><td colspan="7"><?= e($key) ?></td></tr>
    <?php endforeach; ?>
    <tr><td colspan="9"></td></tr>

    <tr><td colspan="9" class="section">Detailed Results</td></tr>
    <tr>
        <th>Page URL</th>
        <th>Category</th>
        <th>Check Name</th>
        <th>Status</th>
        <th>Priority</th>
        <th>Summary</th>
        <th>Details</th>
        <th>Recommendation</th>
        <th>Raw Value</th>
    </tr>
    <?php foreach (ScanRunner::CATEGORIES as $key => $label): ?>
        <?php foreach (($results[$key] ?? []) as $r): ?>
            <?php if ($isFiltered && !in_array($r['status'], $selectedStatuses, true)) continue; ?>
            <tr class="<?= e($r['status']) ?>">
                <td><?= e($r['page_url'] ?? '') ?></td>
                <td><?= e($label) ?></td>
                <td><?= e($r['check_name']) ?></td>
                <td><?= e(ucwords($r['status'])) ?></td>
                <td><?= e(ucwords($r['priority'])) ?></td>
                <td><?= e($r['summary']) ?></td>
                <td><?= nl2br(e($r['details'])) ?></td>
                <td><?= nl2br(e($r['recommendation'])) ?></td>
                <td><?= nl2br(e($r['raw_value'])) ?></td>
            </tr>
        <?php endforeach; ?>
    <?php endforeach; ?>
</table>
</body>
</html>
