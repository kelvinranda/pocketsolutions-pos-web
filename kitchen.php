<?php
/**
 * 2026-12-05 — Kitchen Display (KDS): tickets from Send, bump Queued → Firing → Ready → Served.
 * Behance-aligned composition; PocketSolutions tokens.
 */
define('PS_SALE_LIBRARY', true);
require 'session_check.php';
require 'pockets_config.php';
require_once __DIR__ . '/submit_sale2.php';
require_once __DIR__ . '/includes/tabs.php';
require_once __DIR__ . '/includes/ps_layout.php';

$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    die('Database unavailable.');
}
mysqli_set_charset($conn, 'utf8mb4');
psTabsEnsureSchema($conn);
$on = psTabsEnabled($conn, (string)($_SESSION['the_company'] ?? ''));
$ctx = $on ? psTabCtxWeb($conn) : null;
$pageTitle = 'Kitchen';
$cfg = [
    'on' => $on,
    'csrf' => psCsrfToken(),
    'course' => trim((string)($_GET['course'] ?? '')),
];
ps_layout_start($pageTitle);
?>
<style>
body.ps-app .kd-bar { display:flex; flex-wrap:wrap; gap:10px; align-items:center; margin:12px 0; }
body.ps-app .kd-sum { color:var(--ps-muted); font-size:13px; }
body.ps-app .kd-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:12px; }
html[data-theme] body.ps-app .kd-card { display:flex; flex-direction:column; align-items:flex-start; gap:4px; padding:14px; border-radius:14px;
  border:1.5px solid var(--ps-line); background:var(--ps-card); text-align:left; min-height:148px; box-sizing:border-box; }
html[data-theme] body.ps-app .kd-card.is-firing { border-color:#d4a017; background:rgba(245,180,0,.10); }
html[data-theme] body.ps-app .kd-card.is-ready { border-color:var(--ps-green,#2fce74); background:rgba(47,206,116,.12); }
body.ps-app .kd-table { font-size:22px; font-weight:700; line-height:1.15; }
body.ps-app .kd-prod { font-size:15px; font-weight:600; }
body.ps-app .kd-meta { font-size:12px; color:var(--ps-muted); }
body.ps-app .kd-card .ps-btn { margin-top:auto; width:100%; }
</style>
<?php if (!$on): ?>
    <div class="ps-alert">Tabs are turned off. An admin enables them under Receipts → Receipt settings.</div>
<?php else: ?>
    <p class="ps-lead">Orders sent from Restaurant POS appear here. Bump Queued → Firing → Ready → Served.</p>
    <div class="kd-bar">
        <button type="button" class="ps-btn ps-btn-outline" id="kdRefresh">Refresh</button>
        <span class="kd-sum" id="kdSum"></span>
        <?php if (strcasecmp(trim((string)($_SESSION['level'] ?? '')), 'kitchen') !== 0): /* 2026-12-06: Kitchen role stays on the board */ ?>
            <a class="ps-btn ps-btn-outline" href="tabs.php"><?php echo (($_SESSION['ps_service_mode'] ?? '') === 'restaurant') ? 'Restaurant POS' : 'Tabs &amp; Tables'; ?></a>
        <?php endif; ?>
    </div>
    <div class="kd-bar" id="kdCourses"></div>
    <p class="pay-error" id="kdError" role="alert" hidden></p>
    <div class="kd-grid" id="kdGrid"></div>
<script>
const KD = <?php echo json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
(function () {
    let course = KD.course || '';
    const uid = () => (crypto.randomUUID ? crypto.randomUUID() : ('xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
        const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
    })));
    async function post(body) {
        const fd = new FormData();
        Object.keys(body).forEach(k => fd.append(k, body[k]));
        fd.append('csrf_token', KD.csrf);
        const r = await fetch('tabs_api.php', { method: 'POST', body: fd, credentials: 'same-origin' });
        return r.json();
    }
    function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function label(ks) {
        return ({ QUEUED: 'Queued', FIRING: 'Firing', READY: 'Ready', SERVED: 'Served' })[ks] || ks || 'Queued';
    }
    function bumpLabel(ks) {
        return ({ QUEUED: 'Start', FIRING: 'Ready', READY: 'Served' })[ks] || 'Bump';
    }
    function tone(ks) { return ks === 'READY' ? 'ready' : ks === 'FIRING' ? 'firing' : 'queued'; }
    async function load() {
        const err = document.getElementById('kdError');
        err.hidden = true;
        const r = await post({ action: 'kitchen_board', course: course });
        if (!r.ok) { err.textContent = r.error || 'Could not load kitchen.'; err.hidden = false; return; }
        const tickets = r.tickets || [];
        let q = 0, f = 0, rd = 0;
        tickets.forEach(t => {
            const ks = t.kitchen_status || 'QUEUED';
            if (ks === 'READY') rd++; else if (ks === 'FIRING') f++; else q++;
        });
        document.getElementById('kdSum').textContent = q + ' queued · ' + f + ' firing · ' + rd + ' ready';
        const courses = [...new Set(tickets.map(t => t.course || 'Other'))].sort((a, b) => a.localeCompare(b));
        const bar = document.getElementById('kdCourses');
        bar.innerHTML = '<button type="button" class="ps-btn ps-btn-outline ps-btn-sm" data-course="">All courses</button>'
            + courses.map(c => '<button type="button" class="ps-btn ps-btn-outline ps-btn-sm" data-course="' + esc(c) + '">' + esc(c) + '</button>').join('');
        bar.querySelectorAll('[data-course]').forEach(btn => btn.addEventListener('click', () => { course = btn.getAttribute('data-course') || ''; load(); }));
        const grid = document.getElementById('kdGrid');
        if (!tickets.length) {
            grid.innerHTML = '<p class="ps-muted">No kitchen tickets. Send items from Restaurant POS.</p>';
            return;
        }
        grid.innerHTML = tickets.map(t => {
            const ks = t.kitchen_status || 'QUEUED';
            const can = ks !== 'SERVED' && ks !== 'VOID';
            return '<div class="kd-card is-' + tone(ks) + '">'
                + '<div class="kd-table">' + esc(t.table) + '</div>'
                + '<div class="kd-meta">' + esc(t.tab_no) + '</div>'
                + '<div class="kd-meta">' + esc(t.course) + '</div>'
                + '<div class="kd-prod">' + esc(t.product) + '</div>'
                + '<div class="kd-meta">' + esc(t.quantity) + (t.sell_unit ? ' ' + esc(t.sell_unit) : '') + ' · R' + esc(t.round) + ' · ' + esc(label(ks)) + '</div>'
                + (t.note ? '<div class="kd-meta">* ' + esc(t.note) + '</div>' : '')
                + (can ? '<button type="button" class="ps-btn ps-btn-default" data-bump="' + esc(t.line_uuid) + '" data-tab="' + esc(t.tab_uuid) + '">' + esc(bumpLabel(ks)) + '</button>' : '')
                + '</div>';
        }).join('');
        grid.querySelectorAll('[data-bump]').forEach(btn => btn.addEventListener('click', async () => {
            const res = await post({ action: 'bump_kitchen', tab: btn.getAttribute('data-tab'), line: btn.getAttribute('data-bump'), action_id: uid() });
            if (!res.ok) { err.textContent = res.error || 'Bump failed.'; err.hidden = false; return; }
            load();
        }));
    }
    document.getElementById('kdRefresh').addEventListener('click', load);
    load();
    setInterval(load, 20000);
})();
</script>
<?php endif; ?>
<?php ps_layout_end(); ?>
