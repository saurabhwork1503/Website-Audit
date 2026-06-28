<?php
require __DIR__ . '/../bootstrap.php';
$id = (int)($_GET['id'] ?? 0);
$scan = Scan::find($id);
if (!$scan) redirect_to('index.php?error=' . urlencode('Scan not found.'));
if (!in_array($scan['status'], ['completed', 'failed'], true)) redirect_to('progress.php?id=' . $id);

$allowedStatuses = ['passed', 'failed', 'warning', 'manual', 'skipped'];
$selectedStatuses = $_GET['status'] ?? [];
if (is_string($selectedStatuses)) {
    $selectedStatuses = array_filter(array_map('trim', explode(',', $selectedStatuses)));
}
$selectedStatuses = array_values(array_intersect($allowedStatuses, (array)$selectedStatuses));
$isFiltered = count($selectedStatuses) > 0;

$results = ScanResult::groupedByCategory($id);
$allResults = $results;
if ($isFiltered) {
    foreach ($results as $category => $items) {
        $results[$category] = array_values(array_filter($items, fn($r) => in_array($r['status'], $selectedStatuses, true)));
        if (!$results[$category]) unset($results[$category]);
    }
}

$statusCounts = Scan::statusCounts($id);
$categoryScores = [];
foreach (ScanRunner::CATEGORIES as $key => $label) $categoryScores[$key] = Scan::scoreForCategory($id, $key);

$queryBase = 'id=' . $id;
$statusQuery = $isFiltered ? '&' . http_build_query(['status' => $selectedStatuses]) : '';
$exportUrl = 'export-excel.php?' . $queryBase . $statusQuery;

render_header('Scan Report');
?>
<section style="padding:34px 0">
    <div class="actions" style="margin-bottom:18px">
        <a class="btn btn-outline" href="index.php">← New Scan</a>
        <a class="btn btn-outline" href="history.php">History</a>
        <a class="btn btn-outline" href="rerun.php?id=<?= $id ?>">Re-run Scan</a>
        <a class="btn btn-primary" href="<?= e($exportUrl) ?>">Export Excel</a>
    </div>

    <div class="card">
        <div class="grid grid-3">
            <div>
                <div class="muted small">Website URL</div>
                <div class="mono" style="word-break:break-all"><?= e($scan['normalized_url']) ?></div>
                <div class="muted small">Mode: <?= e(($scan['audit_mode'] ?? 'one_page') === 'full_website' ? 'Full Website' : 'Only One Page') ?></div>
            </div>
            <div>
                <div class="muted small">Overall Score</div>
                <div class="stat"><?= e($scan['overall_score'] ?? 0) ?>%</div>
            </div>
            <div>
                <div class="muted small">Scan Date</div>
                <div><?= e($scan['created_at']) ?></div>
                <div class="muted small">Status: <?= e($scan['status']) ?></div>
                <div class="muted small">Pages Audited: <?= (int)($scan['completed_urls'] ?? 1) ?> / <?= (int)($scan['total_urls'] ?? 1) ?></div>
            </div>
        </div>
    </div>

    <div class="grid status-grid" style="margin-top:18px">
        <div class="card"><div class="stat"><?= (int)($statusCounts['passed'] ?? 0) ?></div><div class="muted">Passed</div></div>
        <div class="card"><div class="stat"><?= (int)($statusCounts['warning'] ?? 0) ?></div><div class="muted">Warnings</div></div>
        <div class="card"><div class="stat"><?= (int)($statusCounts['failed'] ?? 0) ?></div><div class="muted">Failed</div></div>
        <div class="card"><div class="stat"><?= (int)($statusCounts['manual'] ?? 0) ?></div><div class="muted">Manual Review</div></div>
        <div class="card"><div class="stat"><?= (int)($statusCounts['skipped'] ?? 0) ?></div><div class="muted">Skipped</div></div>
    </div>

    <div class="card" style="margin-top:18px">
        <div class="filter-head">
            <div>
                <div class="card-title">Filter Results</div>
                <div class="muted small">Choose which checks should be displayed in the report. Excel export will follow the same selected filter.</div>
            </div>
            <?php if ($isFiltered): ?>
                <a class="btn btn-outline" href="report.php?id=<?= $id ?>">Clear Filter</a>
            <?php endif; ?>
        </div>
        <form method="get" class="filter-form">
            <input type="hidden" name="id" value="<?= $id ?>">
            <?php foreach ($allowedStatuses as $status): ?>
                <label class="filter-chip <?= in_array($status, $selectedStatuses, true) ? 'active' : '' ?>">
                    <input type="checkbox" name="status[]" value="<?= e($status) ?>" <?= in_array($status, $selectedStatuses, true) ? 'checked' : '' ?>>
                    <span><?= e(status_icon($status) . ' ' . ucwords(str_replace('_', ' ', $status))) ?></span>
                </label>
            <?php endforeach; ?>
            <button class="btn btn-primary" type="submit">Apply Filter</button>
            <a class="btn btn-outline" href="report.php?id=<?= $id ?>&status[]=passed&status[]=failed&status[]=manual">Passed + Failed + Manual</a>
            <a class="btn btn-outline" href="report.php?id=<?= $id ?>&status[]=failed">Only Failed</a>
            <a class="btn btn-outline" href="report.php?id=<?= $id ?>&status[]=manual">Only Manual</a>
        </form>
    </div>

    <div class="card" style="margin-top:18px">
        <div class="card-title">Category Scores</div>
        <?php foreach (ScanRunner::CATEGORIES as $key => $label): ?>
            <div class="cat-row">
                <div class="small"><?= e($label) ?></div>
                <div class="cat-bar"><div class="cat-fill" style="width:<?= (int)$categoryScores[$key] ?>%"></div></div>
                <div class="small muted"><?= (int)$categoryScores[$key] ?>%</div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($scan['status'] === 'failed'): ?>
        <div class="error"><strong>Scan failed:</strong> <?= e($scan['error_message']) ?></div>
    <?php endif; ?>

    <div style="margin-top:18px">
        <?php if (!$results): ?>
            <div class="card">
                <div class="card-title">No checks found for the selected filter.</div>
                <div class="muted">Clear the filter or select another status to view results.</div>
            </div>
        <?php endif; ?>

        <?php foreach (ScanRunner::CATEGORIES as $key => $label): ?>
            <?php $items = $results[$key] ?? []; if (!$items) continue; ?>
            <details class="accordion" open>
                <summary>
                    <span><?= e($label) ?></span>
                    <span class="muted small"><?= count($items) ?> visible checks<?= $isFiltered ? ' after filter' : '' ?> | Score <?= (int)$categoryScores[$key] ?>%</span>
                </summary>
                <?php foreach ($items as $r): ?>
                    <div class="result-item" data-status="<?= e($r['status']) ?>">
                        <div class="result-head">
                            <div>
                                <strong><?= e($r['check_name']) ?></strong><br>
                                <?php if (!empty($r['page_url'])): ?><span class="muted small mono"><?= e($r['page_url']) ?></span><br><?php endif; ?>
                                <span class="muted small"><?= e($r['summary']) ?></span>
                            </div>
                            <div class="actions">
                                <span class="badge <?= status_badge_class($r['status']) ?>"><?= e(status_icon($r['status']) . ' ' . $r['status']) ?></span>
                                <span class="badge <?= priority_badge_class($r['priority']) ?>"><?= e($r['priority']) ?></span>
                            </div>
                        </div>
                        <?php if ($r['details'] || $r['recommendation'] || $r['raw_value']): ?>
                            <div class="read-more" onclick="this.nextElementSibling.classList.toggle('open')">Read More</div>
                            <div class="details">
                                <?php if ($r['details']): ?><p><strong>Details:</strong><br><?= nl2br(e($r['details'])) ?></p><?php endif; ?>
                                <?php if ($r['recommendation']): ?><p><strong>Recommendation:</strong><br><?= nl2br(e($r['recommendation'])) ?></p><?php endif; ?>
                                <?php if ($r['raw_value']): ?><p><strong>Raw Value:</strong><br><span class="mono"><?= nl2br(e($r['raw_value'])) ?></span></p><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </details>
        <?php endforeach; ?>
    </div>
</section>
<?php render_footer(); ?>
