<?php
/**
 * 2026-12-04 — Restaurant / bar tabs: the Open Tabs board (tables + walk-in tabs) and the tab panel
 * (items by round, totals, payments with tips, interim bill, transfer / merge / void / discount / cancel / reopen,
 * finalise & close). All changes go through tabs_api.php; each action carries its own id, so a retry never
 * repeats it. Items are picked on the normal POS screen ("Add items" opens it for this tab).
 */
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require 'pockets_config.php';
require_once __DIR__ . '/includes/branch_access.php';
require_once __DIR__ . '/includes/tabs.php';
require_once __DIR__ . '/includes/ps_layout.php';

psBranchRequireAuthRedirect();
$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    die('Connection failed.');
}
$scope = psBranchRequireAuthorisedWorking($conn);
if (empty($scope['ok'])) {
    die(htmlspecialchars((string)($scope['error'] ?? 'That branch is not available.'), ENT_QUOTES, 'UTF-8'));
}
psTabsEnsureSchema($conn);
$company = trim((string)($_SESSION['the_company'] ?? ''));
$on = psTabsEnabled($conn, $company);
$ctx = psTabCtxWeb($conn);
require_once __DIR__ . '/includes/cash_controls.php';
$currencies = array_keys(psFxCompanyCurrencies($conn, $company));
$base = psFxBase($conn, $company);
if (!in_array($base, $currencies, true)) {
    array_unshift($currencies, $base);
}
$splitCur = psCompanySplitCurrency($conn, $company);
$methods = array_filter(psPaymentMethods(), static fn($k) => $k !== 'CREDIT', ARRAY_FILTER_USE_KEY);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$serviceMode = $on ? psTabsServiceMode($conn, $company) : 'retail';
$isFloor = $serviceMode === 'restaurant';
$cfg = [
    'csrf' => psCsrfToken(),
    'base' => $base,
    'currencies' => $splitCur ? $currencies : [$base],
    'methods' => $methods,
    'tips' => [5, 10, 15],
    'hasTill' => $ctx['till_session_id'] > 0,
    'openTab' => (string)($_GET['tab'] ?? ''),
    'mayMove' => psTabMay($ctx, 'tabs_move', $conn),
    'me' => (string)$ctx['user'],
    'waiters' => psTabWaiters($conn, $company, (string)$ctx['branch'], (string)$ctx['user']),
    'service_mode' => $serviceMode,
    'is_floor' => $isFloor,
    'isWaiter' => strcasecmp(trim((string)($_SESSION['level'] ?? '')), 'waiter') === 0, // 2026-12-07: no Finalise
];
$pageTitle = $isFloor ? 'Restaurant POS' : 'Tabs & Tables';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $h($pageTitle); ?></title>
<?php ps_head(); ?>
</head>
<body class="ps-app<?php echo $isFloor ? ' tb-floor' : ''; ?>">
<?php ps_open($pageTitle); ?>
    <h1><?php echo $h($pageTitle); ?></h1>
    <p class="ps-page-lead">Branch: <?php echo $h($scope['branch']); ?>.
        <?php if ($isFloor): ?>
            The floor is home — tap a table to seat guests or open a seated table. Walk-ins are listed below.
        <?php else: ?>
            Open a tab on a table (or a walk-in), add items over time, print the bill, take payments, then finalise.
        <?php endif; ?>
    </p>
<?php if (!$on): ?>
    <div class="ps-alert">Tabs are turned off for this company. An admin turns them on under <a href="all_receipts.php">Receipts</a> → Receipt settings.</div>
<?php else: ?>
    <?php if (!$cfg['hasTill']): ?>
        <div class="ps-alert ps-alert-warning">Your till is not open: you can open tabs and add items, but taking cash and finalising need an open till. <a href="ajax_pos.php">Open the till on the Web POS</a></div>
    <?php endif; ?>
    <div class="tb-bar">
        <input class="ps-input" type="search" id="tbSearch" placeholder="Search tab, table or customer" aria-label="Search tabs">
        <button class="ps-btn ps-btn-default" type="button" id="tbWalkIn">+ Walk-in tab</button>
        <label class="tb-closed"><input type="checkbox" id="tbClosed"> Show closed tabs</label>
        <?php if ($cfg['mayMove']): ?><button class="ps-btn ps-btn-outline" type="button" id="tbTablesBtn">Set up tables</button><?php endif; ?>
    </div>
    <p class="pay-error" id="tbError" role="alert" hidden></p>
    <!-- 2026-12-06 (Behance-style): floor plan with chairs and a status legend, then the orders as cards -->
    <section aria-label="Floor" class="tb-section">
        <div class="tb-floor-head">
            <h2 class="tb-h2" id="tbFloorTitle"><?php echo $isFloor ? 'Floor' : 'Tables'; ?></h2>
            <div class="tb-legend" id="tbLegend"></div>
            <p class="ps-muted tb-floor-sum" id="tbFloorSummary" hidden></p>
        </div>
        <div class="tb-floorplan"><div class="tb-tables" id="tbTables"></div></div>
    </section>
    <section aria-label="Tabs" class="tb-section">
        <div class="tb-floor-head">
            <h2 class="tb-h2" id="tbTabsTitle">Orders</h2>
            <div class="tb-chips" id="tbFilters" role="group" aria-label="Filter orders"></div>
        </div>
        <div class="tb-tabs" id="tbTabs"></div>
    </section>

    <dialog class="ps-dialog tb-panel" id="tbPanel" aria-labelledby="tbPanelTitle">
        <div class="tb-panel-head">
            <div><h2 id="tbPanelTitle">Tab</h2><div class="ps-muted" id="tbPanelSub"></div></div>
            <button class="ps-btn ps-btn-ghost" type="button" data-close aria-label="Close">✕</button>
        </div>
        <p class="pay-error" id="tbPanelError" role="alert" hidden></p>
        <div class="tb-panel-body">
            <div>
                <div class="tb-actions" id="tbActions"></div>
                <div id="tbLines"></div>
            </div>
            <aside>
                <dl class="tb-totals" id="tbTotals"></dl>
                <h3 class="tb-h3">Payments</h3>
                <div id="tbPays"></div>
                <form class="tb-pay" id="tbPayForm" autocomplete="off">
                    <h3 class="tb-h3">Receive payment</h3>
                    <div class="tb-row">
                        <label>Method<select class="ps-input" name="method"><?php foreach ($methods as $k => $l): ?><option value="<?php echo $h($k); ?>"><?php echo $h($l); ?></option><?php endforeach; ?></select></label>
                        <label>Currency<select class="ps-input" name="currency"><?php foreach ($cfg['currencies'] as $c): ?><option><?php echo $h($c); ?></option><?php endforeach; ?></select></label>
                    </div>
                    <!-- 2026-12-06: big amount, quick cash and a number pad (types the cash given; card: towards the bill) -->
                    <div class="tb-amount" aria-live="polite"><span class="tb-amount-label" id="tbAmountLabel">Cash given</span><span class="tb-amount-value" id="tbAmountValue">Exact</span></div>
                    <div class="tb-quick" id="tbQuick"></div>
                    <div class="tb-keypad" id="tbKeypad" role="group" aria-label="Number pad">
                        <?php foreach (['1','2','3','4','5','6','7','8','9','.','0'] as $k): ?><button type="button" class="tb-key" data-key="<?php echo $k; ?>"><?php echo $k; ?></button><?php endforeach; ?>
                        <button type="button" class="tb-key tb-key-del" data-key="back" aria-label="Delete">Del</button>
                    </div>
                    <label><span>Towards the bill (<span data-tabcur></span>)</span><input class="ps-input" name="apply" inputmode="decimal" placeholder="Whole balance"></label>
                    <div class="tb-tip">
                        <span class="ps-label">Tip</span>
                        <button type="button" class="ps-btn ps-btn-outline ps-btn-sm" data-tip="0">None</button>
                        <?php foreach ($cfg['tips'] as $t): ?><button type="button" class="ps-btn ps-btn-outline ps-btn-sm" data-tip="<?php echo (int)$t; ?>"><?php echo (int)$t; ?>%</button><?php endforeach; ?>
                        <input class="ps-input" name="tip" inputmode="decimal" placeholder="Custom tip" aria-label="Custom tip amount">
                        <input type="hidden" name="tip_percent">
                    </div>
                    <label data-tip-for hidden><span>Tip for (waiter)</span><select class="ps-input" name="tip_waiter"></select></label>
                    <label data-cash-only>Cash given (for change)<input class="ps-input" name="amount" inputmode="decimal" placeholder="Exact"></label>
                    <label data-ref>Reference<input class="ps-input" name="reference" maxlength="120"></label>
                    <button class="ps-btn ps-btn-default tb-paynow" type="submit">Pay now</button>
                </form>
            </aside>
        </div>
    </dialog>

    <dialog class="ps-dialog" id="tbAsk" aria-labelledby="tbAskTitle">
        <form method="dialog" id="tbAskForm">
            <h2 id="tbAskTitle"></h2>
            <p class="ps-muted" id="tbAskText"></p>
            <div id="tbAskFields"></div>
            <div class="tb-row" style="margin-top:12px">
                <button class="ps-btn ps-btn-default" value="ok" type="submit">OK</button>
                <button class="ps-btn ps-btn-outline" value="cancel" type="button" data-close>Cancel</button>
            </div>
        </form>
    </dialog>

    <dialog class="ps-dialog" id="tbTablesDlg" aria-labelledby="tbTablesTitle">
        <h2 id="tbTablesTitle">Tables</h2>
        <p class="ps-muted">Number (e.g. 1, A2, Patio 3), an optional name, and whether it is in use.</p>
        <div id="tbTableList"></div>
        <form class="tb-row" id="tbTableForm" autocomplete="off">
            <input class="ps-input" name="table_no" placeholder="Number" maxlength="20" required style="max-width:110px">
            <input class="ps-input" name="name" placeholder="Name (optional)" maxlength="80">
            <button class="ps-btn ps-btn-default" type="submit">Add table</button>
        </form>
        <div class="tb-row" style="margin-top:12px"><button class="ps-btn ps-btn-outline" type="button" data-close>Done</button></div>
    </dialog>
<?php endif; ?>
<script>
const TB = <?php echo json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
(function () {
    if (!document.getElementById('tbTables')) return;
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const uid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16); }));
    let current = null;            // the open tab (as the API returns it)
    const pending = {};            // action ids kept until the server confirms, so a retry reuses them
    let board = { tables: [], tabs: [] };

    async function api(action, data, key) {
        const body = new URLSearchParams({ action, ...(data || {}), csrf_token: TB.csrf });
        if (key) {
            pending[key] = pending[key] || uid();
            body.set('action_id', pending[key]);
        }
        let r;
        try {
            const res = await fetch('tabs_api.php', { method: 'POST', body, credentials: 'same-origin' });
            r = await res.json();
        } catch (e) {
            return { ok: false, error: 'No connection. Try again — the same action will not be repeated.', offline: true };
        }
        if (key && (r.ok || !r.offline)) delete pending[key];
        return r;
    }
    function showErr(el, msg) { const e = $(el); e.textContent = msg || ''; e.hidden = !msg; }

    async function loadBoard() {
        const r = await api('board', { q: $('tbSearch').value.trim(), closed: $('tbClosed').checked ? '1' : '0' });
        if (!r.ok) { showErr('tbError', r.error); return; }
        showErr('tbError', '');
        board = r;
        const busy = r.tables.filter((t) => t.state === 'OCCUPIED').length;
        const free = r.tables.length - busy;
        const sum = $('tbFloorSummary');
        if (sum) {
            if (!r.tables.length) { sum.hidden = true; sum.textContent = ''; }
            else {
                sum.hidden = false;
                sum.textContent = busy === 0 ? (free + ' tables free') : (busy + ' seated · ' + free + ' free');
            }
        }
        const elapsed = (openedAt) => {
            if (!openedAt) return '';
            const at = new Date(String(openedAt).replace(' ', 'T'));
            if (isNaN(at.getTime())) return '';
            let mins = Math.floor((Date.now() - at.getTime()) / 60000);
            if (mins < 0) mins = 0;
            if (mins < 1) return '<1 min';
            if (mins < 60) return mins + ' min';
            return Math.floor(mins / 60) + 'h ' + String(mins % 60).padStart(2, '0') + ' min';
        };
        const isOpen = (x) => ['OPEN', 'PARTIALLY_PAID', 'PAID'].includes(x.status);
        const tableTab = (t) => r.tabs.find((x) => x.table_id === t.id && isOpen(x));
        // Legend: how many tables are in each state (2026-12-06).
        const counts = { free: 0, open: 0, partial: 0, paid: 0 };
        r.tables.forEach((t) => { counts[toneOf(tableTab(t))]++; });
        $('tbLegend').innerHTML = r.tables.length ? [['free', 'Available'], ['open', 'Seated'], ['partial', 'Partly paid'], ['paid', 'Ready to close']]
            .map(([k, l]) => '<span class="tb-leg is-' + k + '"><i></i>' + esc(l) + ' <b>' + counts[k] + '</b></span>').join('') : '';
        // Floor plan: each table drawn with chairs above and below (a bigger party gets a longer table).
        $('tbTables').innerHTML = r.tables.length ? r.tables.map((t) => {
            const tab = tableTab(t);
            const tone = toneOf(tab);
            const seats = Math.max(2, Math.min(12, tab && Number(tab.guest_count || 0) > 0 ? Number(tab.guest_count) : 4));
            const side = Math.ceil(seats / 2);
            const chairs = (n) => '<span class="tb-chairs" aria-hidden="true">' + '<i></i>'.repeat(n) + '</span>';
            const meta = [];
            if (tab && Number(tab.guest_count || 0) > 0) meta.push(tab.guest_count + ' guests');
            if (tab) { const d = elapsed(tab.opened_at); if (d) meta.push(d); }
            const name = (t.name || '').trim();
            const showName = name && name.toLowerCase() !== String(t.no || '').toLowerCase();
            return '<button type="button" class="tb-table is-' + tone + (tab ? ' is-busy' : '') + '" style="--side:' + side + '" data-table="' + t.id + '"' + (tab ? ' data-tab="' + esc(tab.uuid) + '"' : '')
                + ' aria-label="Table ' + esc(t.no) + ', ' + esc(chipOf(tab)) + '">'
                + chairs(side)
                + '<span class="tb-desk"><span class="tb-badge">' + esc(t.no) + '</span>' + (showName ? '<span class="tb-table-name">' + esc(name) + '</span>' : '') + '</span>'
                + chairs(seats - side)
                + '<span class="tb-table-meta">' + esc(tab ? (meta.length ? meta.join(' · ') : tab.tab_no) : 'Tap to seat') + '</span>'
                + '<span class="tb-table-state">' + (tab ? esc(tab.balance_text) + ' due' : '') + '</span></button>';
        }).join('') : '<p class="ps-muted">No tables yet.' + (TB.mayMove ? ' Use “Set up tables”.' : '') + '</p>';
        renderOrders();
    }
    const toneOf = (tab) => !tab ? 'free' : (tab.status === 'PAID' ? 'paid' : (tab.status === 'PARTIALLY_PAID' ? 'partial' : 'open'));
    const chipOf = (tab) => !tab ? 'Available' : (tab.status === 'PAID' ? 'Ready to close' : (tab.status === 'PARTIALLY_PAID' ? 'Partly paid' : 'In progress'));
    let cardFilter = '';
    const shortTime = (at) => {
        const d = new Date(String(at || '').replace(' ', 'T'));
        if (isNaN(d.getTime())) return at || '';
        return d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) + ' · ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    };
    // Orders board (2026-12-06): open tabs as cards — badge, guest, tab, opened, waiter, total, status pill; closed tabs stay a table.
    function renderOrders() {
        const r = board;
        const q = $('tbSearch').value.trim();
        const closed = $('tbClosed').checked;
        $('tbTabsTitle').textContent = closed ? 'Closed and cancelled' : (q ? 'Matching orders' : 'Orders');
        const open = r.tabs.filter((t) => ['OPEN', 'PARTIALLY_PAID', 'PAID'].includes(t.status));
        $('tbFilters').hidden = closed;
        $('tbFilters').innerHTML = [['', 'All', open.length], ['open', 'In progress', open.filter((t) => toneOf(t) === 'open').length],
            ['partial', 'Partly paid', open.filter((t) => toneOf(t) === 'partial').length], ['paid', 'Ready to close', open.filter((t) => toneOf(t) === 'paid').length]]
            .map(([k, l, n]) => '<button type="button" class="tb-chip' + (cardFilter === k ? ' is-on' : '') + '" data-filter="' + k + '">' + esc(l) + ' <b>' + n + '</b></button>').join('');
        if (closed) {
            $('tbTabs').innerHTML = r.tabs.length ? '<div class="ps-table-wrap"><table class="ps-table"><thead><tr><th>Tab</th><th>Table</th><th>Customer</th><th>Waiter</th><th>Status</th><th class="num">Total</th><th class="num">Paid</th></tr></thead><tbody>'
                + r.tabs.map((t) => '<tr class="tb-click" data-tab="' + esc(t.uuid) + '"><td><strong>' + esc(t.tab_no) + '</strong></td><td>' + esc(t.table) + '</td><td>' + esc(t.customer) + '</td><td>' + esc(waiterName(t.waiter)) + '</td><td>' + esc(statusText(t.status, t.merged)) + '</td><td class="num">' + esc(t.total_text) + '</td><td class="num">' + esc(t.paid_text) + '</td></tr>').join('')
                + '</tbody></table></div>' : '<p class="ps-muted">No tabs.</p>';
            return;
        }
        const list = open.filter((t) => !cardFilter || toneOf(t) === cardFilter);
        $('tbTabs').innerHTML = list.length ? '<div class="tb-cards">' + list.map((t) => {
            const tone = toneOf(t);
            const badge = t.table_id ? String(t.table).split('·')[0].trim() : 'WI';
            return '<button type="button" class="tb-card is-' + tone + '" data-tab="' + esc(t.uuid) + '">'
                + '<span class="tb-card-top"><span class="tb-badge">' + esc(badge.length > 4 ? badge.slice(0, 4) : badge) + '</span>'
                + '<span class="tb-card-who"><strong>' + esc(t.customer || 'Guest') + '</strong><small>#' + esc(t.tab_no) + ' · ' + esc(t.table_id ? 'Dine in' : 'Walk-in') + '</small></span>'
                + '<span class="tb-pill is-' + tone + '">' + esc(chipOf(t)) + '</span></span>'
                + '<span class="tb-card-meta"><span>' + esc(shortTime(t.opened_at)) + '</span><span>' + (Number(t.guest_count || 0) > 0 ? esc(t.guest_count + ' guests') : '') + '</span></span>'
                + '<span class="tb-card-meta"><span>Waiter ' + esc(waiterName(t.waiter)) + '</span><span>' + (t.holder_label && !/web/i.test(t.holder_label) ? 'Held by ' + esc(t.holder_label) : '') + '</span></span>'
                + '<span class="tb-card-foot"><span>Total <b>' + esc(t.total_text) + '</b></span><span>Due <b>' + esc(t.balance_text) + '</b></span></span>'
                + '</button>';
        }).join('') + '</div>' : '<p class="ps-muted">' + (open.length ? 'No orders with this status.' : 'No open orders. Tap a table to seat guests, or start a walk-in tab.') + '</p>';
    }
    function statusText(s, merged) { return merged ? 'Merged' : (({ OPEN: 'Open', PARTIALLY_PAID: 'Partly paid', PAID: 'Paid — ready to close', CLOSED: 'Closed', CANCELLED: 'Cancelled' })[s] || s); }

    async function openTabPanel(uuid) {
        const r = await api('load', { tab: uuid });
        if (!r.ok) { showErr('tbError', r.error); return; }
        if (!current || current.uuid !== r.tab.uuid) clearPayForm();
        current = r.tab;
        render();
        if (!$('tbPanel').open) $('tbPanel').showModal();
        history.replaceState(null, '', 'tabs.php?tab=' + encodeURIComponent(uuid));
    }
    const waiterName = (login) => { const w = (TB.waiters || []).find((x) => x.value.toLowerCase() === String(login || '').toLowerCase()); return w ? w.label.replace(/ \([^)]*\)$/, '') : (login || ''); };
    const waiterOptions = () => (TB.waiters || []).map((w) => [w.value, w.label]);
    function render() {
        const t = current;
        const open = ['OPEN', 'PARTIALLY_PAID', 'PAID'].includes(t.status);
        $('tbPanelTitle').textContent = t.tab_no + ' · ' + t.table;
        $('tbPanelSub').textContent = (t.merged ? t.cancel_reason : statusText(t.status))
            + (Number(t.guest_count || 0) > 0 ? ' · ' + t.guest_count + ' guests' : '')
            + (t.customer ? ' · ' + t.customer : '') + ' · waiter ' + waiterName(t.waiter || t.opened_by) + ' · opened ' + t.opened_at
            + (t.may.holder ? '' : ' · held by ' + t.holder_label);
        document.querySelectorAll('[data-tabcur]').forEach((e) => { e.textContent = t.currency; });
        const A = [];
        if (open) {
            A.push(['Add items', 'add', 'ps-btn-default']);
            A.push(['Print bill', 'bill', 'ps-btn-outline']);
            if (t.may.holder) {
                if (!TB.isWaiter) A.push(['Finalise & close', 'settle', t.totals.balance_cents === 0 && t.totals.items > 0 ? 'ps-btn-default' : 'ps-btn-outline']);
                if (t.may.move) A.push(['Move table', 'transfer', 'ps-btn-outline'], ['Merge tab', 'merge', 'ps-btn-outline']);
                if (t.may.manage) A.push(['Discount', 'discount', 'ps-btn-outline'], ['Cancel tab', 'cancel', 'ps-btn-ghost']);
            } else {
                A.push(['Take over this tab', 'takeover', 'ps-btn-outline']);
            }
        } else if (t.status === 'CLOSED') {
            if (t.may.reopen) A.push(['Reopen', 'reopen', 'ps-btn-outline']);
            t.settlements.forEach((s) => A.push(['Receipt ' + s.invoice, 'receipt:' + s.invoice, 'ps-btn-outline']));
        }
        // 2026-12-07: a waiter sees who finalises once the tab is paid.
        $('tbActions').dataset.waiterHint = (TB.isWaiter && open && t.totals.balance_cents === 0 && t.totals.items > 0) ? '1' : '';
        $('tbActions').innerHTML = A.map(([label, act, cls]) => '<button type="button" class="ps-btn ' + cls + ' ps-btn-sm" data-act="' + esc(act) + '">' + esc(label) + '</button>').join(' ')
            + ($('tbActions').dataset.waiterHint ? '<span class="ps-alert ps-alert-success" style="display:inline-block;margin:0;padding:6px 10px">Paid in full. Ask a cashier or supervisor to finalise.</span>' : '');
        const rounds = {};
        t.lines.forEach((l) => { (rounds[l.round] = rounds[l.round] || []).push(l); });
        $('tbLines').innerHTML = Object.keys(rounds).length ? Object.keys(rounds).map((r) => '<h3 class="tb-h3">Round ' + esc(r) + '</h3><table class="ps-table"><tbody>'
            + rounds[r].map((l) => '<tr class="' + (l.status !== 'ACTIVE' ? 'tb-void' : '') + '"><td>' + esc(l.product) + (l.status !== 'ACTIVE' ? ' <small>(voided: ' + esc(l.void_reason || '') + ')</small>' : '') + (l.settled ? ' <small>(settled)</small>' : '')
                + '<br><small class="ps-muted">' + (l.course ? esc(l.course) + ' · ' : '') + esc(l.quantity) + (l.unit ? ' ' + esc(l.unit) : '') + ' × ' + esc(l.unit_text) + ' · ' + esc(l.added_by)
                + (l.note ? ' · ' + esc(l.note) : '') + '</small></td><td class="num">' + esc(l.line_text) + '</td>'
                + '<td class="num nowrap">' + (open && l.status === 'ACTIVE' && !l.settled && t.may.manage
                    ? '<button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-qty="' + esc(l.uuid) + '" data-cur="' + esc(l.quantity) + '">Change qty</button> '
                      + '<button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-void="' + esc(l.uuid) + '">Void</button>' : '') + '</td></tr>').join('')
            + '</tbody></table>').join('') : '<p class="ps-muted">No items yet — use “Add items”.</p>';
        const T = t.totals;
        $('tbTotals').innerHTML = '<dt>Subtotal</dt><dd>' + esc(T.gross_text) + '</dd>'
            + (T.discount_cents > 0 ? '<dt>Discount</dt><dd>−' + esc(T.discount_text) + '</dd>' : '')
            + (T.tax_text ? '<dt>VAT incl.</dt><dd>' + esc(T.tax_text) + '</dd>' : '')
            + '<dt class="tb-strong">Total</dt><dd class="tb-strong">' + esc(T.total_text) + '</dd>'
            + '<dt>Paid</dt><dd>' + esc(T.paid_text) + '</dd>'
            + (T.tip_cents > 0 ? '<dt>Tips</dt><dd>' + esc(T.tip_text) + '</dd>' : '')
            + '<dt class="tb-strong">Balance</dt><dd class="tb-strong">' + esc(T.balance_text) + '</dd>';
        $('tbPays').innerHTML = t.payments.length ? '<ul class="tb-pays">' + t.payments.map((p) => '<li class="' + (p.status !== 'RECEIVED' ? 'tb-void' : '') + '"><strong>' + esc(p.slip) + '</strong> ' + esc(p.method) + ' ' + esc(p.given_text)
            + ' → ' + esc(p.apply_text) + (p.tip_text ? ' + tip ' + esc(p.tip_text) + (p.tip_waiter ? ' for <strong>' + esc(waiterName(p.tip_waiter)) + '</strong>' : '') : '') + (p.status !== 'RECEIVED' ? ' (reversed)' : '') + '<br><small class="ps-muted">' + esc(p.by) + ' · ' + esc(p.at) + '</small> '
            + '<button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-slip="' + esc(p.uuid) + '">Slip</button>'
            + (open && p.status === 'RECEIVED' && !p.settled && t.may.manage ? '<button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-reverse="' + esc(p.uuid) + '">Reverse</button>' : '') + '</li>').join('') + '</ul>' : '<p class="ps-muted">No payments yet.</p>';
        $('tbPayForm').hidden = !open || T.total_cents === 0;
        const tw = $('tbPayForm').tip_waiter;
        const opts = waiterOptions();
        const who = t.waiter || t.opened_by;
        if (!opts.some(([v]) => v.toLowerCase() === String(who).toLowerCase())) opts.unshift([who, who]);
        tw.innerHTML = opts.map(([v, l]) => '<option value="' + esc(v) + '"' + (v.toLowerCase() === String(who).toLowerCase() ? ' selected' : '') + '>' + esc(l) + '</option>').join('');
        syncPayForm();
    }
    function clearPayForm() {
        const f = $('tbPayForm');
        f.reset();
        f.tip_percent.value = ''; // a hidden input keeps its value through reset()
        f.querySelectorAll('[data-tip]').forEach((x) => x.classList.remove('is-on'));
    }
    function syncPayForm() {
        const f = $('tbPayForm');
        const cash = f.method.value === 'CASH';
        f.querySelector('[data-cash-only]').hidden = !cash;
        f.querySelector('[data-ref]').hidden = cash;
        f.querySelector('[data-tip-for]').hidden = !(f.tip_percent.value !== '' || f.tip.value.trim() !== '');
        syncAmount();
    }
    // 2026-12-06 payment pad: the big amount shows what the pad types — the cash given (cash) or the part towards the bill (card etc.).
    const padTarget = () => { const f = $('tbPayForm'); return f.method.value === 'CASH' ? f.amount : f.apply; };
    function syncAmount() {
        const f = $('tbPayForm');
        if (!current) return;
        const cash = f.method.value === 'CASH';
        const v = padTarget().value.trim();
        $('tbAmountLabel').textContent = cash ? 'Cash given' : 'Towards the bill';
        $('tbAmountValue').textContent = v !== '' ? v : (cash ? 'Exact' : current.totals.balance_text);
        const bal = Number(current.totals.balance_cents || 0) / 100;
        const same = String(f.currency.value || current.currency).toUpperCase() === String(current.currency).toUpperCase();
        const notes = [];
        if (cash && same && bal > 0) {
            [1, 5, 10, 20, 50, 100].forEach((step) => {
                const n = Math.ceil(bal / step - 1e-9) * step;
                if (n > 0 && !notes.includes(n)) notes.push(n);
            });
        }
        $('tbQuick').innerHTML = notes.slice(0, 4).map((n) => '<button type="button" class="tb-quick-btn" data-quick="' + n.toFixed(2) + '">' + esc(n.toFixed(2)) + '</button>').join('');
        $('tbQuick').hidden = notes.length === 0;
    }
    function padKey(k) {
        const el = padTarget();
        let v = el.value;
        if (k === 'back') v = v.slice(0, -1);
        else if (k === '.') { if (!v.includes('.')) v = (v === '' ? '0' : v) + '.'; }
        else if (/^\d$/.test(k)) {
            const dot = v.indexOf('.');
            if (dot >= 0 && v.length - dot > 2) return; // two decimals at most
            v = (v === '0' ? '' : v) + k;
        }
        el.value = v;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        syncAmount();
    }
    function printText(title, text) {
        const w = window.open('', '_blank', 'width=420,height=640');
        if (!w) { showErr('tbPanelError', 'Allow pop-ups to print.'); return; }
        w.document.write('<!doctype html><title>' + esc(title) + '</title><pre style="font:13px/1.35 Consolas,monospace;margin:12px">' + esc(text) + '</pre><script>window.onload=function(){window.print();}<\/script>');
        w.document.close();
    }
    function ask(title, text, fields) {
        return new Promise((resolve) => {
            $('tbAskTitle').textContent = title;
            $('tbAskText').textContent = text || '';
            $('tbAskFields').innerHTML = (fields || []).map((f) => f.options
                ? '<label class="ps-label">' + esc(f.label) + '<select class="ps-input" name="' + esc(f.name) + '">' + f.options.map(([v, l]) => '<option value="' + esc(v) + '"' + (f.value != null && String(f.value) === String(v) ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select></label>'
                : '<label class="ps-label">' + esc(f.label) + '<input class="ps-input" name="' + esc(f.name) + '" ' + (f.required ? 'required' : '') + ' value="' + esc(f.value || '') + '"></label>').join('');
            const d = $('tbAsk');
            const done = (ok) => {
                d.close();
                if (!ok) { resolve(null); return; }
                const out = {};
                $('tbAskFields').querySelectorAll('input,select').forEach((i) => { out[i.name] = i.value.trim(); });
                resolve(out);
            };
            $('tbAskForm').onsubmit = (e) => { e.preventDefault(); done(true); };
            d.querySelector('[data-close]').onclick = () => done(false);
            d.showModal();
        });
    }
    async function act(name, data, key) {
        showErr('tbPanelError', '');
        const r = await api(name, { tab: current.uuid, ...(data || {}) }, key);
        if (!r.ok) { showErr('tbPanelError', r.error); return r; }
        if (r.tab) { current = r.tab; render(); }
        loadBoard();
        return r;
    }
    $('tbActions').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-act]');
        if (!b) return;
        const a = b.dataset.act;
        if (a === 'add') { location.href = 'ajax_pos.php?tab=' + encodeURIComponent(current.uuid); return; }
        if (a === 'bill') { const r = await api('bill', { tab: current.uuid }); r.ok ? printText(current.tab_no + ' bill', r.text) : showErr('tbPanelError', r.error); return; }
        if (a.startsWith('receipt:')) { window.open('receipt_print.php?invoice_number=' + encodeURIComponent(a.slice(8)), '_blank'); return; }
        if (a === 'settle') {
            if (!TB.hasTill) { showErr('tbPanelError', 'Open your till before finalising.'); return; }
            if (!confirm('Finalise ' + current.tab_no + '? This completes the sale and sends the receipt to the printer, like any sale.')) return;
            b.disabled = true;
            const r = await act('settle', {}, 'settle:' + current.uuid);
            b.disabled = false;
            if (r.ok) alert(String(r.message || ('Sale ' + r.invoice_number + ' completed.')).replace(/^✅\s*/u, ''));
            return;
        }
        if (a === 'takeover') { if (confirm('Take this tab over to this till?')) act('takeover', {}, 'take:' + current.uuid); return; }
        if (a === 'transfer') {
            const free = board.tables.filter((t) => t.state === 'AVAILABLE' || t.id === current.table_id);
            const v = await ask('Move ' + current.tab_no, 'Choose the new table.', [{ name: 'table_id', label: 'Table', options: [['0', 'Walk-in (no table)'], ...free.map((t) => [String(t.id), t.no + (t.name ? ' · ' + t.name : '')])] }]);
            if (v) act('transfer', v, 'move:' + current.uuid + ':' + v.table_id);
            return;
        }
        if (a === 'merge') {
            const others = board.tabs.filter((t) => t.uuid !== current.uuid && ['OPEN', 'PARTIALLY_PAID', 'PAID'].includes(t.status));
            if (!others.length) { showErr('tbPanelError', 'There is no other open tab to merge.'); return; }
            const v = await ask('Merge into ' + current.tab_no, 'The other tab\'s items and payments move here; it closes as merged.', [{ name: 'from', label: 'Tab to merge in', options: others.map((t) => [t.uuid, t.tab_no + ' · ' + t.table + ' · ' + t.balance_text]) }]);
            if (v) act('merge', v, 'merge:' + current.uuid + ':' + v.from);
            return;
        }
        if (a === 'discount') {
            const v = await ask('Discount on ' + current.tab_no, 'Amount in ' + current.currency + ' (0 removes it).', [{ name: 'amount', label: 'Amount', required: true }, { name: 'reason', label: 'Reason', required: true }]);
            if (v) act('discount', v, 'disc:' + current.uuid + ':' + v.amount);
            return;
        }
        if (a === 'cancel' || a === 'reopen') {
            const v = await ask((a === 'cancel' ? 'Cancel ' : 'Reopen ') + current.tab_no, a === 'cancel' ? 'Only a tab with no payments can be cancelled.' : 'Its sale stays as it is; anything new is settled as another sale.', [{ name: 'reason', label: 'Reason', required: true }]);
            if (v) act(a, v, a + ':' + current.uuid);
        }
    });
    $('tbLines').addEventListener('click', async (e) => {
        const q = e.target.closest('[data-qty]');
        if (q) {
            const v = await ask('Change quantity', 'The item is struck out and added again with the new quantity, at the price it was ordered at. 0 removes it.',
                [{ name: 'quantity', label: 'New quantity', required: true, value: q.dataset.cur }, { name: 'reason', label: 'Reason', required: true }]);
            if (v) act('qty', { line: q.dataset.qty, new_line: uid(), quantity: v.quantity, reason: v.reason }, 'qty:' + q.dataset.qty);
            return;
        }
        const b = e.target.closest('[data-void]');
        if (!b) return;
        const v = await ask('Void item', 'The item stays on the history, struck out.', [{ name: 'reason', label: 'Reason', required: true }]);
        if (v) act('void', { line: b.dataset.void, reason: v.reason }, 'void:' + b.dataset.void);
    });
    $('tbPays').addEventListener('click', async (e) => {
        const s = e.target.closest('[data-slip]');
        if (s) { const r = await api('slip', { tab: current.uuid, payment: s.dataset.slip }); r.ok ? printText('Payment slip', r.text) : showErr('tbPanelError', r.error); return; }
        const b = e.target.closest('[data-reverse]');
        if (!b) return;
        const v = await ask('Reverse payment', 'Cash is paid back out of your drawer.', [{ name: 'reason', label: 'Reason', required: true }]);
        if (v) act('reverse', { payment: b.dataset.reverse, reason: v.reason }, 'rev:' + b.dataset.reverse);
    });
    const payForm = $('tbPayForm');
    payForm.method.addEventListener('change', syncPayForm);
    payForm.currency.addEventListener('change', syncAmount);
    payForm.amount.addEventListener('input', syncAmount);
    payForm.apply.addEventListener('input', syncAmount);
    $('tbKeypad').addEventListener('click', (e) => { const b = e.target.closest('[data-key]'); if (b) padKey(b.dataset.key); });
    $('tbQuick').addEventListener('click', (e) => { const b = e.target.closest('[data-quick]'); if (!b) return; payForm.amount.value = b.dataset.quick; syncAmount(); });
    payForm.addEventListener('click', (e) => {
        const b = e.target.closest('[data-tip]');
        if (!b) return;
        payForm.tip_percent.value = b.dataset.tip === '0' ? '' : b.dataset.tip;
        payForm.tip.value = '';
        payForm.querySelectorAll('[data-tip]').forEach((x) => x.classList.toggle('is-on', x === b));
        syncPayForm();
    });
    payForm.tip.addEventListener('input', () => { payForm.tip_percent.value = ''; payForm.querySelectorAll('[data-tip]').forEach((x) => x.classList.remove('is-on')); syncPayForm(); });
    payForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const d = Object.fromEntries(new FormData(payForm).entries());
        if (d.method !== 'CASH') d.amount = '';
        if (d.tip_percent === '' && (d.tip || '').trim() === '') delete d.tip_waiter;
        const key = 'pay:' + current.uuid + ':' + JSON.stringify(d);
        const btn = payForm.querySelector('[type=submit]');
        btn.disabled = true;
        const r = await act('pay', d, key);
        btn.disabled = false;
        if (r.ok) {
            clearPayForm();
            render();
            if (r.change) alert('Change: ' + r.change.currency + ' ' + r.change.amount);
        }
    });
    document.querySelectorAll('dialog [data-close]').forEach((b) => b.addEventListener('click', () => b.closest('dialog').close()));
    $('tbPanel').addEventListener('close', () => { history.replaceState(null, '', 'tabs.php'); });

    async function newTab(tableId) {
        const tbl = board.tables.find((t) => t.id === tableId);
        const v = await ask(tbl ? 'Open a tab on table ' + tbl.no + (tbl.name ? ' · ' + tbl.name : '') : 'New walk-in tab', 'Customer name and guests are optional. Tips on this tab go to the waiter unless you choose someone else when paying.',
            [{ name: 'customer_name', label: 'Customer' }, { name: 'guest_count', label: 'Guests', value: '0' }, { name: 'waiter', label: 'Waiter', options: waiterOptions(), value: TB.me }, { name: 'currency', label: 'Currency', options: TB.currencies.map((c) => [c, c]) }]);
        if (!v) return;
        const r = await api('open', { table_id: String(tableId || 0), customer_name: v.customer_name, guest_count: String(v.guest_count || '0'), waiter: v.waiter, currency: v.currency }, 'open:' + (tableId || 'walk') + ':' + v.customer_name);
        if (!r.ok) { showErr('tbError', r.error); return; }
        await loadBoard();
        openTabPanel(r.tab_uuid);
    }
    $('tbTables').addEventListener('click', (e) => {
        const b = e.target.closest('[data-table]');
        if (!b) return;
        b.dataset.tab ? openTabPanel(b.dataset.tab) : newTab(Number(b.dataset.table));
    });
    $('tbTabs').addEventListener('click', (e) => { const r = e.target.closest('[data-tab]'); if (r) openTabPanel(r.dataset.tab); });
    $('tbFilters').addEventListener('click', (e) => { const b = e.target.closest('[data-filter]'); if (!b) return; cardFilter = b.dataset.filter; renderOrders(); });
    $('tbWalkIn').addEventListener('click', () => newTab(0));
    let st;
    $('tbSearch').addEventListener('input', () => { clearTimeout(st); st = setTimeout(loadBoard, 250); });
    $('tbClosed').addEventListener('change', loadBoard);
    if ($('tbTablesBtn')) {
        const renderTables = () => {
            $('tbTableList').innerHTML = board.tables.length ? '<ul class="tb-pays">' + board.tables.map((t) => '<li>' + esc(t.no) + (t.name ? ' · ' + esc(t.name) : '') + ' <small class="ps-muted">' + esc(t.state) + '</small></li>').join('') + '</ul>' : '<p class="ps-muted">No tables yet.</p>';
        };
        $('tbTablesBtn').addEventListener('click', () => { renderTables(); $('tbTablesDlg').showModal(); });
        $('tbTableForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const f = e.target;
            const r = await api('table_save', { table_no: f.table_no.value.trim(), name: f.name.value.trim() });
            if (!r.ok) { alert(r.error); return; }
            f.reset();
            await loadBoard();
            renderTables();
        });
    }
    loadBoard().then(() => { if (TB.openTab) openTabPanel(TB.openTab); });
    setInterval(() => { if (!document.hidden && !$('tbPanel').open) loadBoard(); }, 20000);
})();
</script>
<?php ps_close(); mysqli_close($conn); ?>
</body>
</html>
