<?php
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require 'pockets_config.php';
require 'vendor/autoload.php';
require_once __DIR__ . '/includes/branch_access.php';
require_once __DIR__ . '/includes/ps_layout.php';

$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    die('Connection failed.');
}

psBranchRequireAuthRedirect();
$zScope = psBranchRequireAuthorisedWorking($conn);
if (empty($zScope['ok'])) {
    die(htmlspecialchars((string)($zScope['error'] ?? 'That branch is not available.'), ENT_QUOTES, 'UTF-8'));
}
$zBranch = mysqli_real_escape_string($conn, (string)$zScope['branch']);

// Multi-currency: totals per currency first, then the consolidated base total (each sale at its stored rate).
require_once __DIR__ . '/includes/fx_report.php';
$fx = psFxrContext($conn, $_GET);
$zBaseCur = $fx['base'];
$total_sales = 0;
$sales_data = [];
$start_date = $end_date = '';
// Dates come from the filter form (POST) or from the currency-view links (GET).
$zIn = isset($_POST['start_date']) ? $_POST : $_GET;
$zWhere = "branch = ? AND COALESCE(status, '') <> 'CANCELLED'";
$zTypes = 's';
$zParams = [(string)$zScope['branch']];

// 2026-11-26: Z report for one till session (a shift, open to close) as well as for dates.
require_once __DIR__ . '/includes/cash_reporting.php';
require_once __DIR__ . '/includes/cash_shortage_view.php';
require_once __DIR__ . '/includes/sales_reporting.php';
$zBySession = (string)($zIn['by'] ?? '') === 'session';
$zSessionId = $zBySession ? max(0, (int)($zIn['till_session_id'] ?? 0)) : 0;
$zSession = null;
$zSessionError = '';
$zSessionChoices = psCashReportingSessionChoices($conn, ['branch' => (string)$zScope['branch'], 'all_branches' => false], 150);
if ($zSessionId > 0) {
    $st = mysqli_prepare($conn, 'SELECT s.id, s.branch, s.cashier_email, s.status, s.opened_at, s.closed_at, s.opening_float, s.closed_by,
            r.name AS register_name FROM sessions s LEFT JOIN registers r ON r.id = s.register_id WHERE s.id = ? AND s.branch = ? LIMIT 1');
    if ($st) {
        $zBr = (string)$zScope['branch'];
        mysqli_stmt_bind_param($st, 'is', $zSessionId, $zBr);
        mysqli_stmt_execute($st);
        $zSession = mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
        mysqli_stmt_close($st);
    }
    if ($zSession === null) {
        $zSessionError = 'That session is not on this branch.';
        $zSessionId = 0;
    }
}
$zSessionCash = [];
$zMethods = null;
if ($zBySession && $zSession !== null) {
    $zWhere .= ' AND till_session_id = ?';
    $zTypes .= 'i';
    $zParams[] = $zSessionId;
    $zSessionCash = psCashReportingSessionCashCounts($conn, $zSessionId);
    $zMethods = psSalesReportingPaymentMethods($conn, ['branches' => [(string)$zScope['branch']], 'all_branches' => false,
        'till_session_id' => $zSessionId, 'fx' => $fx]);
} elseif ($zBySession) {
    $zWhere .= ' AND 1=0'; // session mode with no session chosen yet: nothing until one is picked
} elseif (!empty($zIn['start_date']) && !empty($zIn['end_date'])) {
    $start_date = (string)$zIn['start_date'];
    $end_date = (string)$zIn['end_date'];
    $zWhere .= ' AND date_ BETWEEN ? AND ?';
    $zTypes .= 'ss';
    $zParams[] = $start_date;
    $zParams[] = $end_date;
} else {
    $zWhere .= ' AND date_ = ?';
    $zTypes .= 's';
    $zParams[] = date('Y-m-d');
}
$zWhere .= psFxrCurFilterSql($conn, $fx, 'currency');
$zg = psFxrGrouped($conn, $fx,
    'SELECT cashier AS k0, ' . psFxrAggSelectSql($conn, $fx, 'currency', 'CAST(totalz AS DECIMAL(14,2))', 'base_total', 'fx_rate') . '
     FROM online_sales_ref WHERE ' . $zWhere . ' GROUP BY cashier, currency',
    $zTypes, $zParams, 1);
if (empty($zg['ok'])) {
    error_log('z_report: sales query failed');
    $zg = ['groups' => [], 'total' => ['mix' => []]];
}
foreach ($zg['groups'] as $grp) {
    $sales_data[] = ['cashier' => (string)$grp['keys'][0], 'total_sales' => psFxrMoney(psFxrBase($grp['mix'])), 'fx' => $grp['mix']];
}
$zTotalMix = $zg['total']['mix'];
$total_sales = psFxrMoney(psFxrBase($zTotalMix));

$h = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$chartLabels = array_column($sales_data, 'cashier');
$chartSales = array_map(static function ($v) {
    return round((float)$v, 2);
}, array_column($sales_data, 'total_sales'));
$branchLabel = trim((string)($_SESSION['selected_branch'] ?? $_SESSION['branch'] ?? $zScope['branch'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Z Report</title>
    <script src="assets/lib/chart-4.4.1.umd.js"></script>
    <?php ps_head(); ?>
</head>
<body class="ps-app">
<?php ps_open('Z Report'); ?>

<h1>Z Report</h1>
<p class="ps-page-lead">Cashier sales totals for the working branch<?php echo $branchLabel !== '' ? ' (' . $h($branchLabel) . ')' : ''; ?>.</p>

<div class="ps-link-row" aria-label="Related pages">
    <a class="ps-btn ps-btn-outline ps-btn-sm" href="admin_dashboard.php">Dashboard</a>
    <a class="ps-btn ps-btn-outline ps-btn-sm" href="cashier_sales.php">Cashier Sales</a>
    <button class="ps-btn ps-btn-outline ps-btn-sm" type="button" onclick="window.print()">Print</button>
    <?php if (!$zBySession): ?><a class="ps-btn ps-btn-outline ps-btn-sm" href="generate_pdf.php?start_date=<?php echo urlencode($start_date); ?>&amp;end_date=<?php echo urlencode($end_date); ?><?php echo $fx['cur'] !== '' ? '&amp;fx_cur=' . urlencode($fx['cur']) : ''; ?>">Generate PDF</a><?php endif; ?>
</div>

<div class="ps-card">
    <div class="ps-card-header">
        <h2 class="ps-card-title">Filters</h2>
        <p class="ps-card-desc">Run the Z report for a date range (today when blank), or for one till session — a shift from open to close.</p>
    </div>
    <div class="ps-card-content">
        <div class="ps-zmode" role="radiogroup" aria-label="Report by">
            <label><input type="radio" name="zmode" value="dates" <?php echo $zBySession ? '' : 'checked'; ?> onchange="psZMode(this.value)"> By dates</label>
            <label><input type="radio" name="zmode" value="session" <?php echo $zBySession ? 'checked' : ''; ?> onchange="psZMode(this.value)"> By session</label>
        </div>
        <?php if ($zSessionError !== ''): ?><div class="ps-alert ps-alert-destructive"><?php echo $h($zSessionError); ?></div><?php endif; ?>
        <form method="GET" class="ps-form-inline filter-form" id="zSessionForm"<?php echo $zBySession ? '' : ' style="display:none !important"'; ?>>
            <input type="hidden" name="by" value="session">
            <label>
                <span class="ps-label">Session</span>
                <select class="ps-input" name="till_session_id" required>
                    <option value="">Choose a session…</option>
                    <?php foreach ($zSessionChoices as $zc): ?>
                        <option value="<?php echo (int)$zc['id']; ?>"<?php echo (int)$zc['id'] === $zSessionId ? ' selected' : ''; ?>><?php echo $h($zc['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="ps-btn ps-btn-default" type="submit">Show</button>
        </form>
        <form method="POST" class="ps-form-inline filter-form" id="zDatesForm"<?php echo $zBySession ? ' style="display:none !important"' : ''; ?>>
            <label>
                <span class="ps-label">Start date</span>
                <input class="ps-input" type="date" name="start_date" value="<?php echo $h($start_date); ?>" required>
            </label>
            <label>
                <span class="ps-label">End date</span>
                <input class="ps-input" type="date" name="end_date" value="<?php echo $h($end_date); ?>" required>
            </label>
            <button class="ps-btn ps-btn-default" type="submit">Filter</button>
        </form>
        <script>
        function psZMode(v) {
            // Inline + important: the theme's form layout rules would otherwise keep a hidden form visible.
            var show = function (id, on) {
                var el = document.getElementById(id);
                if (on) { el.style.removeProperty('display'); } else { el.style.setProperty('display', 'none', 'important'); }
            };
            show('zSessionForm', v === 'session');
            show('zDatesForm', v !== 'session');
        }
        </script>
    </div>
</div>

<?php if ($zBySession && $zSession !== null): ?>
<div class="ps-card">
    <div class="ps-card-header">
        <h2 class="ps-card-title">Session #<?php echo (int)$zSession['id']; ?></h2>
        <p class="ps-card-desc"><?php echo (string)$zSession['status'] === 'OPEN' ? 'Still open — figures so far.' : 'Closed.'; ?>
            <a href="cash_session_view.php?id=<?php echo (int)$zSession['id']; ?>">Session details</a></p>
    </div>
    <div class="ps-card-content">
        <dl class="ps-zsession-head">
            <div><dt>Cashier</dt><dd><?php echo $h($zSession['cashier_email']); ?></dd></div>
            <div><dt>Till</dt><dd><?php echo $h($zSession['register_name'] ?: '—'); ?></dd></div>
            <div><dt>Opened</dt><dd><?php echo $h(substr((string)$zSession['opened_at'], 0, 16)); ?></dd></div>
            <div><dt>Closed</dt><dd><?php echo $zSession['closed_at'] ? $h(substr((string)$zSession['closed_at'], 0, 16)) . ($zSession['closed_by'] ? ' · ' . $h($zSession['closed_by']) : '') : 'Still open'; ?></dd></div>
            <div><dt>Opening float</dt><dd><?php echo $h(psFxFormat($conn, (string)$zSession['opening_float'], $zBaseCur)); ?></dd></div>
        </dl>
    </div>
</div>
<?php endif; ?>

<?php echo $zBySession ? '' : psFxrToolbar($fx, array_filter(['start_date' => $start_date, 'end_date' => $end_date])); ?>
<div class="ps-kpi-grid" aria-label="Totals">
    <div class="ps-kpi">
        <div class="ps-kpi-label">Total sales<?php echo $fx['view'] === PS_FXR_BREAKDOWN ? ' (by currency)' : ' (in ' . $h($zBaseCur) . ')'; ?></div>
        <div class="ps-kpi-value"><?php echo psFxrAmount($conn, $fx, $zTotalMix); ?></div>
        <?php if ($zBySession): ?>
            <div class="ps-kpi-sub"><?php echo $zSession !== null ? 'Session #' . (int)$zSession['id'] : 'Choose a session'; ?></div>
        <?php elseif ($start_date && $end_date): ?>
            <div class="ps-kpi-sub"><?php echo $h($start_date); ?> → <?php echo $h($end_date); ?></div>
        <?php else: ?>
            <div class="ps-kpi-sub">Today</div>
        <?php endif; ?>
    </div>
    <div class="ps-kpi">
        <div class="ps-kpi-label">Cashiers</div>
        <div class="ps-kpi-value"><?php echo (int)count($sales_data); ?></div>
        <div class="ps-kpi-sub"><?php echo $zBySession ? 'With sales in this session' : 'With sales in range'; ?></div>
    </div>
</div>

<div class="ps-card">
    <div class="ps-card-header">
        <h2 class="ps-card-title">Sales by cashier</h2>
        <p class="ps-card-desc"><?php echo $zBySession ? 'Sales made in this session.' : 'Click a cashier to open their detailed sales.'; ?></p>
    </div>
    <div class="ps-card-content ps-card-flush">
        <div class="ps-table-wrap">
            <table class="ps-table">
                <thead>
                    <tr>
                        <th>Cashier</th>
                        <th class="num">Total sales</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($sales_data)): ?>
                    <tr>
                        <td colspan="2" class="ps-muted"><?php echo $zBySession ? ($zSession !== null ? 'No sales in this session.' : 'Choose a session above.') : 'No sales records found for the selected date range.'; ?></td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($sales_data as $data): ?>
                        <tr>
                            <td>
                                <?php if ($zBySession): ?>
                                    <?php echo $h($data['cashier']); ?>
                                <?php else: ?>
                                <a href="cashier_sales.php?cashier=<?php echo urlencode($data['cashier']); ?>&amp;start_date=<?php echo urlencode($start_date); ?>&amp;end_date=<?php echo urlencode($end_date); ?>">
                                    <?php echo $h($data['cashier']); ?>
                                </a>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?php echo psFxrAmount($conn, $fx, $data['fx']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($zBySession && $zSession !== null): ?>
<div class="ps-card">
    <div class="ps-card-header">
        <h2 class="ps-card-title">Sales by payment method</h2>
        <p class="ps-card-desc">Net of change, in each sale's currency. A sale paid two ways counts under both.</p>
    </div>
    <div class="ps-card-content ps-card-flush">
        <div class="ps-table-wrap">
            <table class="ps-table">
                <thead><tr><th>Method</th><th class="num">Sales</th><th class="num">Amount</th></tr></thead>
                <tbody>
                <?php if (empty($zMethods['ok']) || empty($zMethods['rows'])): ?>
                    <tr><td colspan="3" class="ps-muted">No payments recorded in this session.</td></tr>
                <?php else: foreach ($zMethods['rows'] as $m): ?>
                    <tr>
                        <td><?php echo $h(psPaymentMethodLabel((string)$m['method'])); ?></td>
                        <td class="num"><?php echo (int)$m['txn_count']; ?></td>
                        <td class="num"><?php echo psFxrAmount($conn, $fx, $m['fx_paid']); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="ps-card">
    <div class="ps-card-header">
        <h2 class="ps-card-title">Cash in the drawer</h2>
        <p class="ps-card-desc">The session's last cash count per drawer currency. <strong class="ps-short">Short</strong> = less cash than expected, <strong class="ps-over">over</strong> = more.</p>
    </div>
    <div class="ps-card-content ps-card-flush">
        <div class="ps-table-wrap">
            <table class="ps-table">
                <thead><tr><th>Drawer</th><th class="num">Expected</th><th class="num">Counted</th><th class="num">Short</th><th class="num">Over</th><th>Counted at</th></tr></thead>
                <tbody>
                <?php if (!$zSessionCash): ?>
                    <tr><td colspan="6" class="ps-muted"><?php echo (string)$zSession['status'] === 'OPEN' ? 'Not counted yet — the cash is counted when the till is closed.' : 'No cash count recorded for this session.'; ?></td></tr>
                <?php else: foreach ($zSessionCash as $cc): ?>
                    <tr>
                        <td><?php echo $h($cc['currency']); ?></td>
                        <td class="num"><?php echo $h(psFxFormat($conn, $cc['expected'], $cc['currency'])); ?></td>
                        <td class="num"><?php echo $h(psFxFormat($conn, $cc['counted'], $cc['currency'])); ?></td>
                        <?php echo psCashShortOverCells($conn, $cc['variance'], $cc['currency']); ?>
                        <td><?php echo $h(substr($cc['counted_at'], 0, 16)); ?><?php echo $cc['counted_by'] !== '' ? ' · ' . $h($cc['counted_by']) : ''; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?php echo psFxrSummary($conn, $fx, $zTotalMix); ?>
<div class="ps-card ps-chart-card">
    <div class="ps-card-header">
        <h2 class="ps-card-title">Total Sales per Cashier</h2>
        <p class="ps-card-desc">Consolidated in <?php echo $h($zBaseCur); ?> (each sale at its stored rate).</p>
    </div>
    <div class="ps-card-content">
        <?php if (empty($sales_data)): ?>
            <div class="ps-chart-empty">No chart data for this range.</div>
        <?php else: ?>
            <div class="ps-chart-wrap">
                <canvas id="salesChart" aria-label="Total sales per cashier chart" role="img"></canvas>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($sales_data)): ?>
<script>
(function () {
    function cssVar(name, fallback) {
        var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
        return v || fallback;
    }
    function themeColors() {
        var accent = cssVar('--ps-blue', '#3b82f6');
        var text = cssVar('--ps-text', '#e8eaed');
        var muted = cssVar('--ps-muted', '#9aa3b2');
        var line = cssVar('--ps-line', 'rgba(148,163,184,0.35)');
        var card = cssVar('--ps-card', '#1b1e25');
        return {
            accent: accent,
            fill: accent,
            text: text,
            muted: muted,
            line: line,
            tooltipBg: card,
            tooltipBorder: line
        };
    }
    function hexToRgba(hex, alpha) {
        var m = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(hex);
        if (!m) return 'rgba(59,130,246,' + alpha + ')';
        return 'rgba(' + parseInt(m[1], 16) + ',' + parseInt(m[2], 16) + ',' + parseInt(m[3], 16) + ',' + alpha + ')';
    }

    var labels = <?php echo json_encode($chartLabels, JSON_UNESCAPED_UNICODE); ?>;
    var sales = <?php echo json_encode($chartSales); ?>;
    var canvas = document.getElementById('salesChart');
    if (!canvas || typeof Chart === 'undefined') return;

    var chart;

    function build() {
        var c = themeColors();
        var cfg = {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Total sales ($)',
                    data: sales,
                    backgroundColor: hexToRgba(c.accent, 0.55),
                    hoverBackgroundColor: hexToRgba(c.accent, 0.85),
                    borderColor: c.accent,
                    borderWidth: 1.5,
                    borderRadius: 8,
                    borderSkipped: false,
                    maxBarThickness: 56
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 450, easing: 'easeOutQuart' },
                plugins: {
                    legend: { display: false },
                    title: { display: false },
                    tooltip: {
                        backgroundColor: c.tooltipBg,
                        titleColor: c.text,
                        bodyColor: c.text,
                        borderColor: c.tooltipBorder,
                        borderWidth: 1,
                        padding: 12,
                        displayColors: false,
                        callbacks: {
                            label: function (ctx) {
                                var n = Number(ctx.parsed.y || 0);
                                return '$' + n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false, drawBorder: false },
                        ticks: {
                            color: c.muted,
                            maxRotation: 45,
                            minRotation: 0,
                            autoSkip: true,
                            font: { size: 12, weight: '500' }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: c.line, drawBorder: false },
                        ticks: {
                            color: c.muted,
                            font: { size: 12 },
                            callback: function (v) {
                                return Number(v).toLocaleString();
                            }
                        }
                    }
                }
            }
        };
        if (chart) {
            chart.destroy();
        }
        chart = new Chart(canvas.getContext('2d'), cfg);
    }

    build();

    var obs = new MutationObserver(function () { build(); });
    obs.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
})();
</script>
<?php endif; ?>
<?php ps_close(); mysqli_close($conn); ?>
</body>
</html>
