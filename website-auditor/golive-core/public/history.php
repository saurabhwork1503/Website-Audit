<?php
require __DIR__ . '/../bootstrap.php';
$scans = Scan::all(100);
render_header('Scan History');
?>
<section style="padding:34px 0">
    <div class="actions" style="margin-bottom:18px"><a class="btn btn-outline" href="index.php">← New Scan</a></div>
    <div class="card">
        <div class="card-title">Scan History</div>
        <?php if (!$scans): ?>
            <p class="muted">No scans yet.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>URL</th><th>Mode</th><th>Status</th><th>Score</th><th>Started</th><th>Completed</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($scans as $scan): ?>
                    <tr>
                        <td class="mono" style="word-break:break-all"><?= e($scan['normalized_url']) ?></td>
                        <td><?= e(($scan['audit_mode'] ?? 'one_page') === 'full_website' ? 'Full Website' : 'One Page') ?></td>
                        <td><span class="badge <?= status_badge_class($scan['status']) ?>"><?= e($scan['status']) ?></span></td>
                        <td><?= $scan['overall_score'] !== null ? e($scan['overall_score']) . '%' : '—' ?></td>
                        <td class="muted small"><?= e($scan['started_at'] ?: $scan['created_at']) ?></td>
                        <td class="muted small"><?= e($scan['completed_at'] ?: '—') ?></td>
                        <td>
                            <div class="actions">
                                <a class="btn btn-outline" href="<?= $scan['status'] === 'completed' ? 'report.php?id=' . (int)$scan['id'] : 'progress.php?id=' . (int)$scan['id'] ?>">Open</a>
                                <a class="btn btn-outline" href="rerun.php?id=<?= (int)$scan['id'] ?>">Re-run</a>
                                <a class="btn btn-danger" href="delete.php?id=<?= (int)$scan['id'] ?>" onclick="return confirm('Delete this scan?')">Delete</a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
<?php render_footer(); ?>
