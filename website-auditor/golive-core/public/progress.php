<?php
require __DIR__ . '/../bootstrap.php';
$id = (int)($_GET['id'] ?? 0);
$scan = Scan::find($id);
if (!$scan) redirect_to('index.php?error=' . urlencode('Scan not found.'));
$error = $_GET['error'] ?? null;
render_header('Scan Progress');
?>
<section style="padding:34px 0">
    <div class="actions" style="margin-bottom:18px">
        <a class="btn btn-outline" href="index.php">← New Scan</a>
        <a class="btn btn-outline" href="history.php">History</a>
    </div>
    <?php if ($error): ?><div class="error"><?= e($error) ?></div><?php endif; ?>

    <div class="grid grid-2">
        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:20px;margin-bottom:12px">
                <div><span class="pulse" id="pulse"></span> <strong id="statusLabel">Starting scan...</strong></div>
                <div class="stat" id="progressPct">0%</div>
            </div>
            <div class="progress-track"><div class="progress-fill" id="progressFill"></div></div>
            <div class="progress-meta">
                <span id="currentCheck">Initialising...</span>
                <span>ETA: <strong id="eta">calculating...</strong></span>
            </div>
            <p class="muted small mono">Scanning: <span id="currentUrl"><?= e($scan['current_url'] ?? $scan['normalized_url']) ?></span></p>
            <div class="scan-stats" id="scanStats" style="display:none">
                <div><strong id="auditModeLabel">—</strong><span class="muted small">Audit Mode</span></div>
                <div><strong id="urlCount">0/0</strong><span class="muted small">Pages</span></div>
                <div><strong id="checkCount">0/0</strong><span class="muted small">Checks</span></div>
            </div>
            <div id="finalActions" class="actions" style="display:none;margin-top:18px">
                <a class="btn btn-primary" href="report.php?id=<?= $id ?>">View Report</a>
                <a class="btn btn-outline" href="rerun.php?id=<?= $id ?>">Re-run</a>
            </div>
        </div>
        <div class="card">
            <div class="card-title">Live Category Progress</div>
            <div id="categoryProgress">
                <?php foreach (ScanRunner::CATEGORIES as $key => $label): ?>
                    <div class="cat-row" data-cat="<?= e($key) ?>">
                        <div class="muted small"><?= e($label) ?></div>
                        <div class="cat-bar"><div class="cat-fill" style="width:0%"></div></div>
                        <div class="small muted count">0 checks</div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="card" id="sitemapPanel" style="display:none;margin-top:18px">
        <div class="card-title">Sitemap Required</div>
        <p class="muted">The system could not find a sitemap automatically. You can enter the sitemap URL manually, or continue by crawling internal links from the homepage.</p>
        <form class="input-row" method="post" action="sitemap-action.php">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="action" value="manual_sitemap">
            <input class="input" name="sitemap_url" placeholder="https://example.com/sitemap.xml" maxlength="2048">
            <button class="btn btn-primary" type="submit">Use Sitemap</button>
        </form>
        <div class="actions" style="margin-top:12px">
            <form method="post" action="sitemap-action.php">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="action" value="crawl_homepage">
                <button class="btn btn-outline" type="submit">Continue with Homepage Crawl</button>
            </form>
            <form method="post" action="sitemap-action.php">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="action" value="cancel">
                <button class="btn btn-danger" type="submit">Cancel Scan</button>
            </form>
        </div>
        <p class="muted small">Homepage crawling is useful when a sitemap is missing, but it may not discover every page. Sitemap is more accurate whenever available.</p>
    </div>

    <div class="card" style="margin-top:18px">
        <div class="card-title">Discovery / Checklist Items Completed</div>
        <div id="discoveryMessages" class="muted small" style="margin-bottom:12px"></div>
        <div id="liveResults" class="checks-live muted">Results will appear here as each category finishes.</div>
    </div>
</section>
<script>
const scanId = <?= $id ?>;
let finished = false;
let running = false;
let waitingForSitemap = false;
function etaText(seconds){
    seconds = Number(seconds || 0);
    if(seconds <= 0) return '0 sec';
    if(seconds < 60) return seconds + ' sec';
    return Math.floor(seconds/60) + 'm ' + (seconds%60) + 's';
}
function badge(status){ return `<span class="badge badge-${status}">${status}</span>`; }
function modeLabel(mode){ return mode === 'full_website' ? 'Full Website' : 'One Page'; }
function updateStatus(data){
    if(!data.ok) return;
    document.getElementById('progressPct').textContent = data.progress + '%';
    document.getElementById('progressFill').style.width = data.progress + '%';
    document.getElementById('currentCheck').textContent = data.current_check || (data.status === 'completed' ? 'Scan completed.' : 'Preparing next check...');
    document.getElementById('currentUrl').textContent = data.current_url || '—';
    document.getElementById('eta').textContent = etaText(data.estimated_secs);

    const statusText = data.status === 'completed' ? 'Scan completed' :
        data.status === 'failed' ? 'Scan failed' :
        data.status === 'needs_sitemap' ? 'Waiting for sitemap input' :
        data.status === 'discovering' ? 'Discovering website URLs' :
        data.status === 'cancelled' ? 'Scan cancelled' : 'Scan running';
    document.getElementById('statusLabel').textContent = statusText;

    const stats = document.getElementById('scanStats');
    stats.style.display = 'grid';
    document.getElementById('auditModeLabel').textContent = modeLabel(data.audit_mode);
    document.getElementById('urlCount').textContent = `${Number(data.completed_urls || 0)}/${Number(data.total_urls || data.discovered_urls_count || 0)}`;
    document.getElementById('checkCount').textContent = `${Number(data.completed_checks || 0)}/${Number(data.total_checks || 0)}`;

    Object.keys(data.category_counts || {}).forEach(cat => {
        const row = document.querySelector(`[data-cat="${cat}"]`);
        if(!row) return;
        const counts = data.category_counts[cat] || {};
        const total = Object.values(counts).reduce((a,b)=>a+Number(b),0);
        row.querySelector('.cat-fill').style.width = total > 0 ? '100%' : '0%';
        row.querySelector('.count').textContent = total + ' checks';
    });

    const discoveryMessages = data.discovery_messages || [];
    if(discoveryMessages.length){
        document.getElementById('discoveryMessages').innerHTML = discoveryMessages.slice(-6).map(m => `<div>• ${escapeHtml(m)}</div>`).join('');
    }

    if(data.recent_results && data.recent_results.length){
        document.getElementById('liveResults').innerHTML = data.recent_results.map(r => `
            <div class="check-row"><div>${badge(r.status)}</div><div><strong>${escapeHtml(r.check_name)}</strong>${r.page_url ? `<br><span class="muted small mono">${escapeHtml(r.page_url)}</span>` : ''}<br><span class="muted small">${escapeHtml(r.summary || '')}</span></div></div>
        `).join('');
    }

    if(data.status === 'needs_sitemap'){
        waitingForSitemap = true;
        document.getElementById('pulse').style.display = 'none';
        document.getElementById('sitemapPanel').style.display = 'block';
        return;
    } else {
        document.getElementById('sitemapPanel').style.display = 'none';
    }

    if(data.status === 'completed'){
        finished = true;
        document.getElementById('pulse').style.display = 'none';
        document.getElementById('finalActions').style.display = 'flex';
        setTimeout(()=>{ window.location.href = data.redirect || ('report.php?id=' + scanId); }, 900);
    }
    if(data.status === 'failed' || data.status === 'cancelled'){
        finished = true;
        document.getElementById('pulse').style.display = 'none';
        if(data.error_message){
            document.getElementById('currentCheck').textContent = 'Scan failed: ' + data.error_message;
        }
        document.getElementById('finalActions').style.display = data.status === 'failed' ? 'flex' : 'none';
    }
}
function escapeHtml(str){ return String(str).replace(/[&<>'"]/g, t => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[t])); }
async function safeJsonResponse(res){
    const text = await res.text();
    try { return JSON.parse(text); }
    catch(e){ throw new Error(text.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim().slice(0, 220) || 'Invalid scanner response'); }
}
async function getStatus(){
    const res = await fetch('api/status.php?id=' + scanId + '&_=' + Date.now());
    updateStatus(await safeJsonResponse(res));
}
async function runStep(){
    if(finished || running || waitingForSitemap) return;
    running = true;
    try{
        const res = await fetch('api/run-step.php?id=' + scanId + '&_=' + Date.now());
        const stepData = await safeJsonResponse(res);
        if(stepData && stepData.status === 'failed'){
            document.getElementById('currentCheck').textContent = 'Scan failed: ' + (stepData.message || 'Unknown error');
        }
        await getStatus();
        if(!finished && !waitingForSitemap) setTimeout(runStep, 650);
    }catch(e){
        document.getElementById('currentCheck').textContent = 'Temporary scanner error. Retrying... ' + (e.message || '');
        setTimeout(runStep, 2200);
    }finally{
        running = false;
    }
}
getStatus();
runStep();
</script>
<?php render_footer(); ?>
