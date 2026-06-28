<?php
require __DIR__ . '/../bootstrap.php';
$recentScans = Scan::latest(5);
$error = $_GET['error'] ?? null;
render_header('New Website Scan');
?>
<section class="hero">
    <h1>Automated website pre-launch & post-launch checker.</h1>
    <p>Enter any website URL and the system will check availability, SSL, security headers, SEO, performance, forms, tracking, WordPress, Shopify and post-go-live essentials.</p>
    <?php if ($error): ?><div class="error"><?= e($error) ?></div><?php endif; ?>
    <form class="card" method="post" action="start.php">
        <div class="card-title">Start New Audit</div>
        <div class="input-row">
            <input class="input" name="url" placeholder="https://example.com" required maxlength="2048">
            <button class="btn btn-primary" type="submit">Start Scan →</button>
        </div>
        <div class="audit-mode-grid">
            <label class="audit-mode-card">
                <input type="radio" name="audit_mode" value="one_page" checked>
                <span>
                    <strong>Only this page</strong>
                    <small>Fast scan. Audits only the URL entered above.</small>
                </span>
            </label>
            <label class="audit-mode-card">
                <input type="radio" name="audit_mode" value="full_website">
                <span>
                    <strong>Full website audit</strong>
                    <small>Finds sitemap, prepares page list, then audits multiple pages.</small>
                </span>
            </label>
        </div>
        <p class="muted small">The scanner does not submit forms, place orders, brute force, or change anything on the target website. Full website audit is limited to <?= (int)app_config('crawler.max_pages', 100) ?> pages by default for server safety.</p>
    </form>
</section>
<section class="grid grid-3">
    <div class="card"><div class="stat">100+</div><div class="muted">Automated + manual-review checks</div></div>
    <div class="card"><div class="stat">11</div><div class="muted">Audit categories</div></div>
    <div class="card"><div class="stat">0</div><div class="muted">Laravel dependency</div></div>
</section>
<?php if ($recentScans): ?>
<section style="margin-top:28px" class="card">
    <div class="card-title">Recent Scans</div>
    <table class="table">
        <thead><tr><th>URL</th><th>Mode</th><th>Status</th><th>Score</th><th>Date</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($recentScans as $scan): ?>
            <tr>
                <td class="mono"><?= e($scan['normalized_url']) ?></td>
                <td><?= e(($scan['audit_mode'] ?? 'one_page') === 'full_website' ? 'Full Website' : 'One Page') ?></td>
                <td><span class="badge <?= status_badge_class($scan['status']) ?>"><?= e($scan['status']) ?></span></td>
                <td><?= $scan['overall_score'] !== null ? e($scan['overall_score']) . '%' : '—' ?></td>
                <td class="muted"><?= e($scan['created_at']) ?></td>
                <td><a class="btn btn-outline" href="<?= $scan['status'] === 'completed' ? 'report.php?id=' . (int)$scan['id'] : 'progress.php?id=' . (int)$scan['id'] ?>">Open</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<?php endif; ?>
<?php render_footer(); ?>
