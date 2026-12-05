<?php
/**
 * 2026-12-05 — Tabs & Tips report: open tabs, settled tabs, tips by waiter / cashier / method.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require 'pockets_config.php';
require_once __DIR__ . '/includes/tab_reporting.php';
require_once __DIR__ . '/includes/branch_access.php';
require_once __DIR__ . '/includes/ps_layout.php';

$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    die('Connection failed.');
}
psReportingRequireAuthRedirect();

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$views = psTabReportingViews();
$view = strtolower(trim((string)($_GET['view'] ?? 'open')));
if (!isset($views[$view])) {
    $view = 'open';
}
$tipGroups = psTabReportingTipGroups();
$tipGroup = strtolower(trim((string)($_GET['tip_group'] ?? 'waiter')));
if (!isset($tipGroups[$tipGroup])) {
    $tipGroup = 'waiter';
}

$result = psTabReportingReport($conn, $_GET);
$error = empty($result['ok']) ? (string)($result['error'] ?? 'Report could not be loaded.') : '';
$filters = $result['filters'] ?? [
    'view' => $view,
    'tip_group' => $tipGroup,
    'from_date' => date('Y-m-d'),
    'to_date' => date('Y-m-d'),
    'branch' => '',
];
$rows = $result['rows'] ?? [];
$totals = $result['totals'] ?? [];
$isAdmin = psReportingIsAdmin();
$branchOptions = [];
if ($isAdmin) {
    $scope = psBranchReportScope($conn);
    $branchOptions = !empty($scope['ok']) ? ($scope['branches'] ?? []) : [];
}
$tabsOn = psTabsEnabled($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tabs &amp; Tips</title>
<?php ps_head(); ?>
</head>
<body class="ps-app">
<?php ps_open('Tabs & Tips'); ?>
    <h1>Tabs &amp; Tips</h1>
    <p class="hint">Open and settled restaurant / bar tabs, and tips collected. Interim bills are not sales; tips are separate from product revenue.
        <?php if ($tabsOn): ?><a href="tabs.php">← Tabs &amp; Tables</a><?php endif; ?>
        · <a href="sales_reports.php">Sales reports</a>
    </p>

    <?php if ($error !== ''): ?>
        <div class="error"><?php echo $h($error); ?></div>
    <?php endif; ?>

    <div class="ps-link-row" style="margin-bottom:12px">
        <?php foreach ($views as $k => $label): ?>
            <a class="ps-btn <?php echo $view === $k ? 'ps-btn-default' : 'ps-btn-outline'; ?>"
               href="?view=<?php echo $h($k); ?>&amp;from_date=<?php echo $h($filters['from_date']); ?>&amp;to_date=<?php echo $h($filters['to_date']); ?>&amp;branch=<?php echo $h($filters['branch']); ?>&amp;tip_group=<?php echo $h($tipGroup); ?>"><?php echo $h($label); ?></a>
        <?php endforeach; ?>
    </div>

    <form method="GET" action="" class="ps-card" style="padding:14px 16px;margin:0 0 16px;display:flex;gap:12px;align-items:end;flex-wrap:wrap">
        <input type="hidden" name="view" value="<?php echo $h($view); ?>">
        <?php if ($view !== 'open'): ?>
            <label>From <input class="ps-input" type="date" name="from_date" value="<?php echo $h($filters['from_date']); ?>"></label>
            <label>To <input class="ps-input" type="date" name="to_date" value="<?php echo $h($filters['to_date']); ?>"></label>
        <?php else: ?>
            <input type="hidden" name="from_date" value="<?php echo $h($filters['from_date']); ?>">
            <input type="hidden" name="to_date" value="<?php echo $h($filters['to_date']); ?>">
        <?php endif; ?>
        <?php if ($isAdmin && $branchOptions): ?>
            <label>Branch
                <select class="ps-input" name="branch">
                    <option value="">All branches</option>
                    <?php foreach ($branchOptions as $bn): ?>
                        <option value="<?php echo $h($bn); ?>"<?php echo ($filters['branch'] ?? '') === $bn ? ' selected' : ''; ?>><?php echo $h($bn); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <?php if ($view === 'tips'): ?>
            <label>Group
                <select class="ps-input" name="tip_group">
                    <?php foreach ($tipGroups as $k => $label): ?>
                        <option value="<?php echo $h($k); ?>"<?php echo $tipGroup === $k ? ' selected' : ''; ?>><?php echo $h($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php else: ?>
            <input type="hidden" name="tip_group" value="<?php echo $h($tipGroup); ?>">
        <?php endif; ?>
        <button type="submit" class="ps-btn ps-btn-default">Apply</button>
    </form>

    <?php if ($view === 'open'): ?>
        <div class="ps-kpi-row">
            <div class="ps-kpi"><span class="ps-kpi-label">Open tabs</span><span class="ps-kpi-value"><?php echo (int)($totals['count'] ?? 0); ?></span></div>
            <div class="ps-kpi"><span class="ps-kpi-label">Guests seated</span><span class="ps-kpi-value"><?php echo (int)($totals['guest_count'] ?? 0); ?></span></div>
            <div class="ps-kpi"><span class="ps-kpi-label">Outstanding</span><span class="ps-kpi-value"><?php echo $h(psMoneyFromCents((int)($totals['balance_cents'] ?? 0))); ?></span></div>
            <div class="ps-kpi"><span class="ps-kpi-label">Tips so far</span><span class="ps-kpi-value"><?php echo $h(psMoneyFromCents((int)($totals['tip_cents'] ?? 0))); ?></span></div>
        </div>
        <table class="ps-table">
            <thead><tr><th>Tab</th><th>Table</th><th class="num">Guests</th><th>Customer</th><th>Waiter</th><th>Status</th><th>Opened</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Tips</th><th class="num">Balance</th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="11">No open tabs.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?php echo $h($r['tab_no']); ?></td>
                    <td><?php echo $h($r['table']); ?></td>
                    <td class="num"><?php echo ((int)($r['guests'] ?? 0)) > 0 ? (int)$r['guests'] : '—'; ?></td>
                    <td><?php echo $h($r['customer']); ?></td>
                    <td><?php echo $h($r['waiter']); ?></td>
                    <td><?php echo $h($r['status']); ?></td>
                    <td><?php echo $h($r['opened_at']); ?></td>
                    <td class="num"><?php echo $h($r['total']); ?> <?php echo $h($r['currency']); ?></td>
                    <td class="num"><?php echo $h($r['paid']); ?></td>
                    <td class="num"><?php echo $h($r['tips']); ?></td>
                    <td class="num"><?php echo $h($r['balance']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php elseif ($view === 'settled'): ?>
        <div class="ps-kpi-row">
            <div class="ps-kpi"><span class="ps-kpi-label">Tabs</span><span class="ps-kpi-value"><?php echo (int)($totals['count'] ?? 0); ?></span></div>
            <div class="ps-kpi"><span class="ps-kpi-label">Settled bill total</span><span class="ps-kpi-value"><?php echo $h(psMoneyFromCents((int)($totals['bill_cents'] ?? 0))); ?></span></div>
            <div class="ps-kpi"><span class="ps-kpi-label">Tips collected</span><span class="ps-kpi-value"><?php echo $h(psMoneyFromCents((int)($totals['tip_cents'] ?? 0))); ?></span></div>
        </div>
        <table class="ps-table">
            <thead><tr><th>Tab</th><th>Table</th><th class="num">Guests</th><th>Customer</th><th>Waiter</th><th>Status</th><th>Closed</th><th>Invoice</th><th class="num">Bill</th><th class="num">Paid</th><th class="num">Tips</th><th>Note</th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="12">Nothing in this period.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?php echo $h($r['tab_no']); ?></td>
                    <td><?php echo $h($r['table']); ?></td>
                    <td class="num"><?php echo ((int)($r['guests'] ?? 0)) > 0 ? (int)$r['guests'] : '—'; ?></td>
                    <td><?php echo $h($r['customer']); ?></td>
                    <td><?php echo $h($r['waiter']); ?></td>
                    <td><?php echo $h($r['status']); ?></td>
                    <td><?php echo $h($r['closed_at']); ?></td>
                    <td><?php echo $h($r['invoice']); ?></td>
                    <td class="num"><?php echo $h($r['bill']); ?> <?php echo $h($r['currency']); ?></td>
                    <td class="num"><?php echo $h($r['paid']); ?></td>
                    <td class="num"><?php echo $h($r['tips']); ?></td>
                    <td><?php echo $h($r['note']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="ps-kpi-row">
            <div class="ps-kpi"><span class="ps-kpi-label">Tip payments</span><span class="ps-kpi-value"><?php echo (int)($totals['count'] ?? 0); ?></span></div>
            <div class="ps-kpi"><span class="ps-kpi-label">Total tips</span><span class="ps-kpi-value"><?php echo $h(psMoneyFromCents((int)($totals['tip_cents'] ?? 0))); ?></span><span class="ps-kpi-sub">separate from sales</span></div>
        </div>
        <table class="ps-table">
            <thead><tr><th><?php echo $h($tipGroups[$tipGroup]); ?></th><th class="num">Payments</th><th class="num">Tips</th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="3">No tips in this period.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?php echo $h($r['label']); ?></td>
                    <td class="num"><?php echo (int)$r['count']; ?></td>
                    <td class="num"><?php echo $h($r['tips']); ?> <?php echo $h($r['currency']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
<?php ps_close(); ?>
</body>
</html>
