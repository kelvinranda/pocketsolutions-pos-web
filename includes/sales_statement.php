<?php
/**
 * 2026-11-26 — Sales statement on the Receipts page (all_receipts.php): filter sales by period (with quick ranges such as
 * Last 3 / 6 / 12 months), branch, payment method, currency and status; summary totals per currency; sales by month;
 * a paged list; and the same selection exported as PDF, Excel or CSV — e.g. for a bank asking for sales records.
 *
 * Rules (same as the rest of the POS reporting):
 *  - Branch access: admins pick any authorised branch (or all of them); everyone else sees their working branch only.
 *  - Only for people with the "See sales" permission (psOperatorIsScoped() === false). Till users keep their own receipts.
 *  - Currencies are never added together. Each currency has its own totals; the one combined figure is the base-currency
 *    equivalent at the rate stored with each sale, labelled as such (a sale without a stored rate is left out and counted).
 *  - "All sales" = every sale that is not cancelled: completed sales plus older sales recorded before payment tracking
 *    (status blank, no payment row) — those are real sales and leaving them out would understate older periods.
 *  - Refunds are reported separately (processed refunds, by the date they were processed); sale totals are not reduced.
 *  - Everything is filtered and summed in SQL on the server; the browser only gets one page of rows.
 */

require_once __DIR__ . '/reporting.php';
require_once __DIR__ . '/sale_payment.php';
require_once __DIR__ . '/currency.php';

const PS_SST_PAGE_SIZE = 50;
const PS_SST_PDF_MAX_ROWS = 20000;
const PS_SST_XLSX_MAX_ROWS = 60000;

/** Quick ranges: key => label. */
function psSalesStatementPresets(): array
{
    return [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_week' => 'This week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'last_3_months' => 'Last 3 months',
        'last_6_months' => 'Last 6 months',
        'last_12_months' => 'Last 12 months',
        'custom' => 'Custom dates',
    ];
}

/**
 * Dates of a quick range (inclusive, Africa/Harare). "Last N months" = the N full calendar months before this one
 * (e.g. on 26 Nov: Last 3 months = 1 Aug – 31 Oct), which is what a bank means by "the last 3 months of sales".
 *
 * @return array{0:string,1:string}|null
 */
function psSalesStatementPresetRange(string $key, ?string $today = null): ?array
{
    psReportingEnsureTimezone();
    $t = $today ?? date('Y-m-d');
    $ts = strtotime($t);
    switch ($key) {
        case 'today':
            return [$t, $t];
        case 'yesterday':
            $y = date('Y-m-d', strtotime('-1 day', $ts));
            return [$y, $y];
        case 'this_week':
            return [date('Y-m-d', strtotime('-' . ((int)date('N', $ts) - 1) . ' days', $ts)), $t];
        case 'this_month':
            return [date('Y-m-01', $ts), $t];
        case 'last_month':
            $first = date('Y-m-01', strtotime(date('Y-m-01', $ts) . ' -1 month'));
            return [$first, date('Y-m-t', strtotime($first))];
        case 'last_3_months':
        case 'last_6_months':
        case 'last_12_months':
            $n = (int)preg_replace('/\D/', '', $key);
            $startThisMonth = date('Y-m-01', $ts);
            return [date('Y-m-01', strtotime($startThisMonth . ' -' . $n . ' months')), date('Y-m-d', strtotime($startThisMonth . ' -1 day'))];
    }
    return null;
}

/** Status choices: key => label. */
function psSalesStatementStatuses(): array
{
    return [
        'all' => 'All sales (not cancelled)',
        'completed' => 'Completed with payment record',
        'legacy' => 'Older sales (before payment tracking)',
        'refunded' => 'Refunded or partly refunded',
        'cancelled' => 'Cancelled',
    ];
}

/** Payment method choices: key => label ('' = any). */
function psSalesStatementMethods(): array
{
    return ['' => 'All payment methods'] + psPaymentMethods() + ['SPLIT' => 'Split payment (more than one method)', 'NONE' => 'Not recorded (older sales)'];
}

function psSalesStatementHasRefunds(mysqli $conn): bool
{
    static $has = null;
    if ($has === null) {
        $r = @mysqli_query($conn, "SHOW TABLES LIKE 'sale_refund_requests'");
        $has = $r && mysqli_num_rows($r) > 0;
    }
    return $has;
}

/**
 * Validate and resolve the filters (GET). Unknown values fall back to safe defaults; bad dates are an error.
 *
 * @return array{ok:bool,filters?:array<string,mixed>,error?:string}
 */
function psSalesStatementFilters(mysqli $conn, array $raw): array
{
    psReportingEnsureTimezone();
    $preset = (string)($raw['period'] ?? '');
    if (!isset(psSalesStatementPresets()[$preset])) {
        // 2026-11-28 (owner): opens on Today — a whole month of receipts made the page slow to open on busy tills.
        $preset = (trim((string)($raw['from_date'] ?? '')) !== '' || trim((string)($raw['to_date'] ?? '')) !== '') ? 'custom' : 'today';
    }
    if ($preset === 'custom') {
        $from = trim((string)($raw['from_date'] ?? ''));
        $to = trim((string)($raw['to_date'] ?? ''));
        if ($from === '' || $to === '') {
            return ['ok' => false, 'error' => 'Choose both a start date and an end date.'];
        }
    } else {
        [$from, $to] = psSalesStatementPresetRange($preset);
    }
    // Branch: the working branch by default (as the receipts list always was); admins may pick another or "__all__".
    $postedBranch = trim((string)($raw['branch'] ?? ''));
    if ($postedBranch === '__all__') {
        $postedBranch = 'all';
    } elseif ($postedBranch === '') {
        $work = psBranchResolveWorking($conn);
        $postedBranch = (string)($work['branch'] ?? '');
    }
    $norm = psReportingNormalizeFilters($conn, [
        'from_date' => $from, 'to_date' => $to, 'branch' => $postedBranch,
        'page' => $raw['page'] ?? 1, 'page_size' => PS_SST_PAGE_SIZE,
    ]);
    if (empty($norm['ok'])) {
        return ['ok' => false, 'error' => (string)($norm['error'] ?? 'The filters are not valid.')];
    }
    $f = $norm['filters'];
    $company = psFxSessionCompany();
    $method = strtoupper(trim((string)($raw['method'] ?? '')));
    if (!isset(psSalesStatementMethods()[$method])) {
        $method = '';
    }
    $currencies = array_keys(psFxCompanyCurrencies($conn, $company));
    $base = psFxBase($conn, $company);
    if (!in_array($base, $currencies, true)) {
        array_unshift($currencies, $base);
    }
    $currency = psFxNormalizeCode((string)($raw['currency'] ?? ''));
    if ($currency !== '' && !in_array($currency, $currencies, true)) {
        $currency = '';
    }
    $q = trim((string)($raw['q'] ?? ''));
    if (mb_strlen($q) > 80) {
        $q = mb_substr($q, 0, 80);
    }
    $status = strtolower(trim((string)($raw['status'] ?? 'all')));
    if (!isset(psSalesStatementStatuses()[$status])) {
        $status = 'all';
    }
    return ['ok' => true, 'filters' => $f + [
        'period' => $preset,
        'method' => $method,
        'currency' => $currency,
        'sst_status' => $status,
        'q' => $q,
        'base' => $base,
        'currencies' => $currencies,
        'company' => $company,
    ]];
}

/** The GET parameters that reproduce a selection (for links, paging and exports). */
function psSalesStatementQuery(array $f, array $extra = []): array
{
    $q = ['period' => $f['period']];
    if ($f['period'] === 'custom') {
        $q['from_date'] = (string)$f['from_date'];
        $q['to_date'] = (string)$f['to_date'];
    }
    if (!empty($f['all_branches'])) {
        $q['branch'] = '__all__';
    } elseif (psReportingIsAdmin()) {
        $q['branch'] = (string)$f['branch'];
    }
    foreach (['method', 'currency', 'q'] as $k) {
        if ((string)$f[$k] !== '') {
            $q[$k] = (string)$f[$k];
        }
    }
    if ($f['sst_status'] !== 'all') {
        $q['status'] = $f['sst_status'];
    }
    return $q + $extra;
}

/** Sale currency of header r (legacy NULL = the base). */
function psSalesStatementCurSql(mysqli $conn): string
{
    return psReportingSaleCurrencySql($conn, 'r');
}

/** WHERE (on online_sales_ref r) for the selection. @return array{0:string,1:string,2:list<mixed>} */
function psSalesStatementWhere(mysqli $conn, array $f, bool $withDates = true): array
{
    $where = 'WHERE 1=1';
    $types = '';
    $params = [];
    [$where, $types, $params] = psReportingAppendBranchFilter($where, $types, $params, $f['branches'] ?? [], !empty($f['all_branches']), 'r.branch');
    if ($withDates) {
        [$where, $types, $params] = psReportingAppendSaleDateFilter($where, $types, $params, $f['from_date'] ?? null, $f['to_date'] ?? null, 'r');
    }
    $refundExists = psSalesStatementHasRefunds($conn)
        ? "EXISTS (SELECT 1 FROM sale_refund_requests rq WHERE rq.invoice_number = r.invoice_number AND UPPER(rq.status) = 'PROCESSED')"
        : '1=0';
    switch ($f['sst_status']) {
        case 'completed':
            $where .= ' AND ' . psReportingSaleCompletedSql('r');
            break;
        case 'legacy':
            $where .= ' AND ' . psReportingSaleLegacyRecordedSql('r');
            break;
        case 'refunded':
            $where .= ' AND ' . psReportingSaleNotCancelledSql('r') . ' AND ' . $refundExists;
            break;
        case 'cancelled':
            $where .= " AND UPPER(TRIM(COALESCE(r.status, ''))) = 'CANCELLED'";
            break;
        default:
            $where .= ' AND ' . psReportingSaleNotCancelledSql('r');
    }
    $m = (string)$f['method'];
    if ($m === 'SPLIT') {
        $where .= ' AND (SELECT COUNT(DISTINCT UPPER(TRIM(mp.method))) FROM sale_payments mp WHERE mp.invoice_number = r.invoice_number AND mp.is_change = 0) > 1';
    } elseif ($m === 'NONE') {
        $where .= ' AND NOT EXISTS (SELECT 1 FROM sale_payments mp WHERE mp.invoice_number = r.invoice_number)';
    } elseif ($m !== '') {
        $where .= ' AND EXISTS (SELECT 1 FROM sale_payments mp WHERE mp.invoice_number = r.invoice_number AND mp.is_change = 0 AND UPPER(TRIM(mp.method)) = ?)';
        $types .= 's';
        $params[] = $m;
    }
    if ((string)$f['currency'] !== '') {
        $where .= ' AND ' . psSalesStatementCurSql($conn) . ' = ?';
        $types .= 's';
        $params[] = (string)$f['currency'];
    }
    // Receipt number (exact) or customer name (contains).
    if ((string)($f['q'] ?? '') !== '') {
        $where .= ' AND (r.invoice_number = ? OR r.till_invoice_number = ? OR r.customer LIKE ?)';
        $types .= 'sss';
        $params[] = (string)$f['q'];
        $params[] = (string)$f['q'];
        $params[] = '%' . addcslashes((string)$f['q'], '%_\\') . '%';
    }
    return [$where, $types, $params];
}

/** Run a prepared SELECT, all rows. */
function psSalesStatementQueryAll(mysqli $conn, string $sql, string $types, array $params): ?array
{
    $st = mysqli_prepare($conn, $sql);
    if (!$st) {
        error_log('sales_statement: prepare failed: ' . mysqli_error($conn));
        return null;
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($st, $types, ...$params);
    }
    if (!mysqli_stmt_execute($st)) {
        mysqli_stmt_close($st);
        return null;
    }
    $res = mysqli_stmt_get_result($st);
    $rows = $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    mysqli_stmt_close($st);
    return $rows;
}

function psSalesStatementMoney($v): string
{
    return number_format(round((float)$v, 2), 2, '.', '');
}

/**
 * Totals per currency (+ the base equivalent at stored rates), refunds in the period, and sales by month.
 *
 * @return array{ok:bool,by_currency?:array<string,array>,txn_count?:int,legacy_count?:int,base?:array,months?:list<array>,error?:string}
 */
function psSalesStatementSummary(mysqli $conn, array $f): array
{
    [$where, $types, $params] = psSalesStatementWhere($conn, $f);
    $cur = psSalesStatementCurSql($conn);
    $baseEsc = mysqli_real_escape_string($conn, (string)$f['base']);
    $total = 'CAST(r.totalz AS DECIMAL(14,2))';
    $legacy = psReportingSaleLegacyRecordedSql('r');
    $rows = psSalesStatementQueryAll($conn, "SELECT $cur AS cur, COUNT(*) AS n, SUM($total) AS total,
            SUM(COALESCE(r.tax_amount, 0)) AS tax, SUM(CASE WHEN r.tax_amount IS NOT NULL THEN 1 ELSE 0 END) AS tax_n,
            SUM(CASE WHEN $legacy THEN 1 ELSE 0 END) AS legacy_n,
            SUM(CASE WHEN $cur = '$baseEsc' THEN $total ELSE r.base_total END) AS base_total,
            SUM(CASE WHEN $cur <> '$baseEsc' AND r.base_total IS NULL THEN 1 ELSE 0 END) AS base_missing
        FROM online_sales_ref r $where GROUP BY cur", $types, $params);
    if ($rows === null) {
        return ['ok' => false, 'error' => 'The sales summary could not be loaded.'];
    }
    $by = [];
    $n = 0;
    $legacyN = 0;
    $baseSum = 0.0;
    $baseMissing = 0;
    foreach ($rows as $r) {
        $c = (string)$r['cur'];
        $by[$c] = ['currency' => $c, 'txn_count' => (int)$r['n'], 'total' => psSalesStatementMoney($r['total']), 'tax' => psSalesStatementMoney($r['tax']),
            'tax_known' => (int)$r['tax_n'], 'items' => '0', 'discount' => '0.00', 'refund_count' => 0, 'refunds' => '0.00',
            'avg' => (int)$r['n'] > 0 ? psSalesStatementMoney((float)$r['total'] / (int)$r['n']) : '0.00'];
        $n += (int)$r['n'];
        $legacyN += (int)$r['legacy_n'];
        $baseSum += (float)$r['base_total'];
        $baseMissing += (int)$r['base_missing'];
    }
    // Items sold and line discounts (one pass over the lines of the selected sales).
    $lines = psSalesStatementQueryAll($conn, "SELECT $cur AS cur, SUM(CAST(s.quantity AS DECIMAL(16,3))) AS items, SUM(COALESCE(s.discount_amount, 0)) AS disc
        FROM online_sales s INNER JOIN online_sales_ref r ON r.invoice_number = s.invoice_number $where GROUP BY cur", $types, $params) ?? [];
    foreach ($lines as $l) {
        $c = (string)$l['cur'];
        if (isset($by[$c])) {
            $by[$c]['items'] = rtrim(rtrim(number_format((float)$l['items'], 3, '.', ''), '0'), '.');
            $by[$c]['discount'] = psSalesStatementMoney($l['disc']);
        }
    }
    // Refunds processed in the period, of sales matching every other filter (branch, payment method, currency, status,
    // search) whenever they were sold — dated by when the refund was processed.
    if (psSalesStatementHasRefunds($conn) && $f['sst_status'] !== 'cancelled') {
        [$sw, $t, $p] = psSalesStatementWhere($conn, $f, false);
        $w = 'WHERE UPPER(rq.status) = \'PROCESSED\' AND ' . substr($sw, strlen('WHERE '));
        if ($f['from_date']) {
            $w .= ' AND rq.processed_at >= ?';
            $t .= 's';
            $p[] = $f['from_date'] . ' 00:00:00';
        }
        if ($f['to_date']) {
            $w .= ' AND rq.processed_at <= ?';
            $t .= 's';
            $p[] = $f['to_date'] . ' 23:59:59';
        }
        $rcur = "COALESCE(NULLIF(rq.currency, ''), $cur)";
        $ref = psSalesStatementQueryAll($conn, "SELECT $rcur AS cur, COUNT(*) AS n, SUM(COALESCE(rq.processed_amount, 0)) AS amt
            FROM sale_refund_requests rq INNER JOIN online_sales_ref r ON r.invoice_number = rq.invoice_number $w GROUP BY cur", $t, $p) ?? [];
        foreach ($ref as $x) {
            $c = (string)$x['cur'];
            if (!isset($by[$c])) {
                $by[$c] = ['currency' => $c, 'txn_count' => 0, 'total' => '0.00', 'tax' => '0.00', 'tax_known' => 0, 'items' => '0', 'discount' => '0.00', 'avg' => '0.00'];
            }
            $by[$c]['refund_count'] = (int)$x['n'];
            $by[$c]['refunds'] = psSalesStatementMoney($x['amt']);
        }
    }
    $baseCode = (string)$f['base'];
    uksort($by, static fn($a, $b) => ($a === $baseCode ? -1 : ($b === $baseCode ? 1 : strcmp($a, $b))));
    foreach ($by as $c => $v) {
        $by[$c]['net'] = psSalesStatementMoney((float)$v['total'] - (float)($v['refunds'] ?? 0));
        $by[$c] += ['refund_count' => 0, 'refunds' => '0.00'];
    }
    // Sales by month.
    $dateExpr = psReportingSaleDateSql('r');
    $months = psSalesStatementQueryAll($conn, "SELECT DATE_FORMAT($dateExpr, '%Y-%m') AS ym, $cur AS cur, COUNT(*) AS n, SUM($total) AS total
        FROM online_sales_ref r $where GROUP BY ym, cur ORDER BY ym, cur", $types, $params) ?? [];
    return [
        'ok' => true,
        'by_currency' => $by,
        'txn_count' => $n,
        'legacy_count' => $legacyN,
        'base' => ['currency' => $baseCode, 'total' => psSalesStatementMoney($baseSum), 'missing' => $baseMissing,
            'multi' => count(array_filter($by, static fn($v) => (int)$v['txn_count'] > 0)) > 1],
        'months' => array_map(static fn($m) => ['month' => (string)$m['ym'], 'label' => date('M Y', strtotime($m['ym'] . '-01')),
            'currency' => (string)$m['cur'], 'txn_count' => (int)$m['n'], 'total' => psSalesStatementMoney($m['total'])], $months),
    ];
}

/**
 * Rows of the selection, newest first: a page (offset/limit) or a chunk for an export.
 * Adds per sale: items, discount, payment method(s), refunded amount, display status.
 *
 * @return list<array<string,mixed>>|null
 */
function psSalesStatementRows(mysqli $conn, array $f, int $limit, int $offset): ?array
{
    [$where, $types, $params] = psSalesStatementWhere($conn, $f);
    $cur = psSalesStatementCurSql($conn);
    $dateExpr = psReportingSaleDateSql('r');
    $rows = psSalesStatementQueryAll($conn, "SELECT r.*, $cur AS sale_cur FROM online_sales_ref r $where
        ORDER BY $dateExpr DESC, r.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $types, $params);
    if ($rows === null) {
        return null;
    }
    if (!$rows) {
        return [];
    }
    $invs = array_values(array_unique(array_map(static fn($r) => (string)$r['invoice_number'], $rows)));
    $in = implode(',', array_fill(0, count($invs), '?'));
    $ts = str_repeat('s', count($invs));
    $lineAgg = [];
    foreach (psSalesStatementQueryAll($conn, "SELECT invoice_number, SUM(CAST(quantity AS DECIMAL(16,3))) AS items, SUM(COALESCE(discount_amount, 0)) AS disc
        FROM online_sales WHERE invoice_number IN ($in) GROUP BY invoice_number", $ts, $invs) ?? [] as $l) {
        $lineAgg[(string)$l['invoice_number']] = $l;
    }
    $pay = [];
    foreach (psSalesStatementQueryAll($conn, "SELECT invoice_number, UPPER(TRIM(method)) AS m FROM sale_payments
        WHERE invoice_number IN ($in) AND is_change = 0 GROUP BY invoice_number, UPPER(TRIM(method))", $ts, $invs) ?? [] as $p) {
        $pay[(string)$p['invoice_number']][] = (string)$p['m'];
    }
    $refunded = [];
    if (psSalesStatementHasRefunds($conn)) {
        foreach (psSalesStatementQueryAll($conn, "SELECT invoice_number, SUM(COALESCE(processed_amount, 0)) AS amt FROM sale_refund_requests
            WHERE invoice_number IN ($in) AND UPPER(status) = 'PROCESSED' GROUP BY invoice_number", $ts, $invs) ?? [] as $x) {
            $refunded[(string)$x['invoice_number']] = (float)$x['amt'];
        }
    }
    // Customer names from the customer master where linked (display name only — no phone / email).
    $masterIds = array_values(array_filter(array_map(static fn($r) => (int)($r['customer_master_id'] ?? 0), $rows)));
    $masters = [];
    if ($masterIds && function_exists('psCustomersByIds')) {
        $masters = psCustomersByIds($conn, $masterIds);
    }
    $out = [];
    foreach ($rows as $r) {
        $inv = (string)$r['invoice_number'];
        $total = (float)$r['totalz'];
        $taxKnown = $r['tax_amount'] !== null && $r['tax_amount'] !== '';
        $tax = $taxKnown ? (float)$r['tax_amount'] : null;
        $methods = $pay[$inv] ?? [];
        $methodLabel = !$methods ? 'Not recorded'
            : (count($methods) > 1 ? 'Split: ' . implode(' + ', array_map('psPaymentMethodLabel', $methods)) : psPaymentMethodLabel($methods[0]));
        $st = strtoupper(trim((string)($r['status'] ?? '')));
        $ref = $refunded[$inv] ?? 0.0;
        if ($st === 'CANCELLED') {
            $statusLabel = 'Cancelled';
        } elseif ($ref > 0) {
            $statusLabel = $ref + 0.005 >= $total ? 'Refunded' : 'Partly refunded';
        } else {
            $statusLabel = 'Completed';
        }
        $mid = (int)($r['customer_master_id'] ?? 0);
        $customer = $mid > 0 && isset($masters[$mid]) && function_exists('psCustomerDisplayName') ? psCustomerDisplayName($masters[$mid]) : (string)($r['customer'] ?? '');
        $items = (float)($lineAgg[$inv]['items'] ?? 0);
        $out[] = $r + [
            'sale_date' => $r['sold_at'] ? substr((string)$r['sold_at'], 0, 16) : (string)$r['date_'],
            'customer_display' => $customer,
            'items' => rtrim(rtrim(number_format($items, 3, '.', ''), '0'), '.'),
            'discount' => psSalesStatementMoney($lineAgg[$inv]['disc'] ?? 0),
            'tax_value' => $tax,
            'subtotal' => psSalesStatementMoney($taxKnown && $r['taxable_amount'] !== null ? (float)$r['taxable_amount'] : $total),
            'total_value' => psSalesStatementMoney($total),
            'method_label' => $methodLabel,
            'refunded' => psSalesStatementMoney($ref),
            'status_label' => $statusLabel,
        ];
    }
    return $out;
}

/** Business header: name, address / contact, TIN / VAT (same as quotations). */
function psSalesStatementLetterhead(mysqli $conn, array $f): array
{
    require_once __DIR__ . '/quotation.php';
    $branch = !empty($f['all_branches']) ? (string)($_SESSION['selected_branch'] ?? $_SESSION['branch'] ?? '') : (string)$f['branch'];
    $lh = function_exists('psQuoteLetterhead') ? psQuoteLetterhead($conn, (string)$f['company'], $branch) : ['name' => (string)$f['company'], 'lines' => []];
    return ['name' => (string)($lh['name'] ?? $f['company']), 'lines' => array_values(array_filter(array_map('strval', $lh['lines'] ?? [])))];
}

/** Plain-language description of the selection (for the exports). @return list<array{0:string,1:string}> */
function psSalesStatementFilterLines(array $f): array
{
    return array_merge(psSalesStatementFilterLinesBase($f), (string)($f['q'] ?? '') !== '' ? [['Receipt / customer search', (string)$f['q']]] : []);
}

function psSalesStatementFilterLinesBase(array $f): array
{
    $branchLabel = !empty($f['all_branches']) ? 'All branches' : (string)$f['branch'];
    if (function_exists('psBranchLabelText')) {
        $branchLabel = psBranchLabelText($branchLabel);
    }
    return [
        ['Period', date('j M Y', strtotime((string)$f['from_date'])) . ' to ' . date('j M Y', strtotime((string)$f['to_date']))
            . ($f['period'] !== 'custom' ? ' (' . psSalesStatementPresets()[$f['period']] . ')' : '')],
        ['Branch', $branchLabel],
        ['Payment method', psSalesStatementMethods()[$f['method']] ?? 'All payment methods'],
        ['Currency', $f['currency'] !== '' ? $f['currency'] : 'All currencies (each shown separately)'],
        ['Sales included', psSalesStatementStatuses()[$f['sst_status']]],
    ];
}

function psSalesStatementFilename(array $f, string $ext): string
{
    $co = preg_replace('/[^A-Za-z0-9]+/', '_', (string)$f['company']) ?: 'sales';
    return trim($co, '_') . '_sales_' . $f['from_date'] . '_to_' . $f['to_date'] . '.' . $ext;
}

/** Iterate every row of the selection in chunks (exports). */
function psSalesStatementEach(mysqli $conn, array $f, callable $fn, int $max = PHP_INT_MAX): int
{
    $done = 0;
    $chunk = 1000;
    for ($offset = 0; $done < $max; $offset += $chunk) {
        $rows = psSalesStatementRows($conn, $f, min($chunk, $max - $done), $offset);
        if (!$rows) {
            break;
        }
        foreach ($rows as $r) {
            $fn($r);
            $done++;
        }
        if (count($rows) < $chunk) {
            break;
        }
    }
    return $done;
}

/** Column headings of the detailed list (exports). */
function psSalesStatementColumns(): array
{
    return ['Receipt', 'Date & time', 'Branch', 'Customer', 'Items', 'Payment method', 'Currency', 'Subtotal', 'Discount', 'Tax', 'Total', 'Refunded', 'Status'];
}

/** One detailed row for the exports (numbers as numbers). */
function psSalesStatementExportRow(array $r): array
{
    $branch = (string)$r['branch'];
    if (function_exists('psBranchLabelText')) {
        $branch = psBranchLabelText($branch);
    }
    return [
        (string)$r['invoice_number'], (string)$r['sale_date'], $branch, (string)$r['customer_display'], (float)$r['items'], (string)$r['method_label'],
        (string)$r['sale_cur'], (float)$r['subtotal'], (float)$r['discount'], $r['tax_value'] === null ? '' : (float)$r['tax_value'],
        (float)$r['total_value'], (float)$r['refunded'], (string)$r['status_label'],
    ];
}

/** Send the selection as csv / xlsx / pdf and exit. */
function psSalesStatementExport(mysqli $conn, array $f, string $format): void
{
    @set_time_limit(300);
    @ini_set('memory_limit', '1024M');
    $sum = psSalesStatementSummary($conn, $f);
    if (empty($sum['ok'])) {
        http_response_code(500);
        exit('The report could not be prepared.');
    }
    $lh = psSalesStatementLetterhead($conn, $f);
    $by = trim((string)($_SESSION['logger'] ?? ''));
    $stamp = date('j M Y H:i');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . psSalesStatementFilename($f, 'csv') . '"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM: Excel opens accents and ZiG correctly
        fputcsv($out, psSalesStatementColumns());
        psSalesStatementEach($conn, $f, static function (array $r) use ($out) {
            $row = psSalesStatementExportRow($r);
            foreach ([4, 7, 8, 9, 10, 11] as $i) {
                if ($row[$i] !== '') {
                    $row[$i] = $i === 4 ? (string)$row[$i] : number_format((float)$row[$i], 2, '.', '');
                }
            }
            fputcsv($out, array_map(static fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $row));
        });
        fclose($out);
        exit;
    }
    if ($format === 'xlsx') {
        psSalesStatementXlsx($conn, $f, $sum, $lh, $by, $stamp);
        exit;
    }
    psSalesStatementPdf($conn, $f, $sum, $lh, $by, $stamp);
    exit;
}

function psSalesStatementXlsx(mysqli $conn, array $f, array $sum, array $lh, string $by, string $stamp): void
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $book->getProperties()->setTitle('Sales report')->setCreator($lh['name']);
    $money = '#,##0.00';
    // ---- Summary sheet
    $s = $book->getActiveSheet();
    $s->setTitle('Summary');
    $r = 1;
    $s->setCellValue([1, $r], $lh['name']);
    $s->getStyle([1, $r])->getFont()->setBold(true)->setSize(15);
    foreach ($lh['lines'] as $line) {
        $s->setCellValue([1, ++$r], $line);
    }
    $r += 2;
    $s->setCellValue([1, $r], 'SALES REPORT');
    $s->getStyle([1, $r])->getFont()->setBold(true)->setSize(13);
    $r++;
    foreach (psSalesStatementFilterLines($f) as [$k, $v]) {
        $s->setCellValue([1, $r], $k);
        $s->setCellValue([2, $r], $v);
        $s->getStyle([1, $r])->getFont()->setBold(true);
        $r++;
    }
    $s->setCellValue([1, $r], 'Generated');
    $s->setCellValue([2, $r], $stamp . ($by !== '' ? ' by ' . $by : ''));
    $s->getStyle([1, $r])->getFont()->setBold(true);
    $r += 2;
    $head = ['Currency', 'Transactions', 'Total sales', 'Average sale', 'Items sold', 'Discounts', 'Tax', 'Refunds', 'Sales less refunds'];
    foreach ($head as $i => $c) {
        $s->setCellValue([$i + 1, $r], $c);
    }
    $s->getStyle([1, $r, count($head), $r])->getFont()->setBold(true);
    $s->getStyle([1, $r, count($head), $r])->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('E8EEF2');
    $r++;
    foreach ($sum['by_currency'] as $c) {
        $vals = [$c['currency'], (int)$c['txn_count'], (float)$c['total'], (float)$c['avg'], (float)$c['items'], (float)$c['discount'], (float)$c['tax'], (float)$c['refunds'], (float)$c['net']];
        foreach ($vals as $i => $v) {
            $s->setCellValue([$i + 1, $r], $v);
        }
        foreach ([3, 4, 6, 7, 8, 9] as $col) {
            $s->getStyle([$col, $r])->getNumberFormat()->setFormatCode($money);
        }
        $r++;
    }
    if (!$sum['by_currency']) {
        $s->setCellValue([1, $r++], 'No sales in this selection.');
    }
    if (!empty($sum['base']['multi'])) {
        $r++;
        $s->setCellValue([1, $r], 'All currencies in ' . $sum['base']['currency'] . ' (each sale at the rate stored with it)');
        $s->setCellValue([3, $r], (float)$sum['base']['total']);
        $s->getStyle([3, $r])->getNumberFormat()->setFormatCode($money);
        $s->getStyle([1, $r, 3, $r])->getFont()->setBold(true);
        if ((int)$sum['base']['missing'] > 0) {
            $s->setCellValue([1, ++$r], (int)$sum['base']['missing'] . ' sale(s) without a stored rate are not in this figure.');
        }
    }
    if ((int)$sum['legacy_count'] > 0 && $f['sst_status'] === 'all') {
        $s->setCellValue([1, $r += 2], 'Includes ' . (int)$sum['legacy_count'] . ' older sale(s) recorded before payment methods were tracked.');
    }
    $r += 2;
    $s->setCellValue([1, $r], 'Sales by month');
    $s->getStyle([1, $r])->getFont()->setBold(true)->setSize(12);
    $r++;
    foreach (['Month', 'Currency', 'Transactions', 'Total sales'] as $i => $c) {
        $s->setCellValue([$i + 1, $r], $c);
    }
    $s->getStyle([1, $r, 4, $r])->getFont()->setBold(true);
    $r++;
    foreach ($sum['months'] as $m) {
        $s->setCellValue([1, $r], $m['label']);
        $s->setCellValue([2, $r], $m['currency']);
        $s->setCellValue([3, $r], $m['txn_count']);
        $s->setCellValue([4, $r], (float)$m['total']);
        $s->getStyle([4, $r])->getNumberFormat()->setFormatCode($money);
        $r++;
    }
    foreach (range(1, 9) as $col) {
        $s->getColumnDimensionByColumn($col)->setAutoSize(true);
    }
    // ---- Transactions sheet
    $t = $book->createSheet();
    $t->setTitle('Transactions');
    $cols = psSalesStatementColumns();
    foreach ($cols as $i => $c) {
        $t->setCellValue([$i + 1, 1], $c);
    }
    $t->getStyle([1, 1, count($cols), 1])->getFont()->setBold(true);
    $t->getStyle([1, 1, count($cols), 1])->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('E8EEF2');
    $t->freezePane('A2');
    $row = 2;
    $n = psSalesStatementEach($conn, $f, static function (array $r) use ($t, &$row) {
        $v = psSalesStatementExportRow($r);
        $t->setCellValueExplicit([1, $row], $v[0], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $ts = strtotime($v[1]);
        if ($ts) {
            $t->setCellValue([2, $row], \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($ts));
        } else {
            $t->setCellValue([2, $row], $v[1]);
        }
        for ($i = 2; $i < count($v); $i++) {
            if (is_string($v[$i])) {
                $t->setCellValueExplicit([$i + 1, $row], $v[$i], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            } else {
                $t->setCellValue([$i + 1, $row], $v[$i]);
            }
        }
        $row++;
    }, PS_SST_XLSX_MAX_ROWS);
    if ($row > 2) {
        $t->getStyle('B2:B' . ($row - 1))->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');
        $t->getStyle('E2:E' . ($row - 1))->getNumberFormat()->setFormatCode('#,##0.###');
        $t->getStyle('H2:L' . ($row - 1))->getNumberFormat()->setFormatCode($money);
        $t->setAutoFilter('A1:M' . ($row - 1));
    }
    if ($n >= PS_SST_XLSX_MAX_ROWS) {
        $t->setCellValue([1, $row + 1], 'Only the newest ' . PS_SST_XLSX_MAX_ROWS . ' sales are listed — choose a shorter period, or use the CSV export for every sale.');
    }
    foreach (range(1, count($cols)) as $col) {
        $t->getColumnDimensionByColumn($col)->setAutoSize(true);
    }
    $book->setActiveSheetIndex(0);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . psSalesStatementFilename($f, 'xlsx') . '"');
    header('Cache-Control: no-store');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
}

function psSalesStatementPdf(mysqli $conn, array $f, array $sum, array $lh, string $by, string $stamp): void
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $m = static fn($v, $cur) => $e(psFxFormat($conn, (string)$v, (string)$cur));
    $mpdf = new \Mpdf\Mpdf(['format' => 'A4-L', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 12, 'margin_bottom' => 14,
        'tempDir' => sys_get_temp_dir(), 'simpleTables' => true, 'packTableData' => true]);
    $mpdf->SetTitle('Sales report ' . $f['from_date'] . ' to ' . $f['to_date']);
    $mpdf->SetAuthor($lh['name']);
    $mpdf->SetFooter($lh['name'] . ' · Sales report ' . $f['from_date'] . ' to ' . $f['to_date'] . '||Page {PAGENO} of {nbpg}');
    $css = '<style>body{font-family:dejavusans,sans-serif;font-size:8.5pt;color:#1a1f24}
        .co{font-size:16pt;font-weight:bold;margin:0}.lh{color:#4a5560;margin:2px 0}
        h1{font-size:13pt;margin:12px 0 4px;letter-spacing:.5px}h2{font-size:10.5pt;margin:14px 0 5px}
        table{border-collapse:collapse;width:100%}th{background:#e8eef2;text-align:left;font-size:7.8pt;padding:4px 5px;border-bottom:1px solid #9aa6b0}
        td{padding:3px 5px;border-bottom:0.4px solid #d4dadf;vertical-align:top}.num{text-align:right}.muted{color:#5c6670}
        .meta td{border:none;padding:1px 8px 1px 0}.tot td{font-weight:bold;border-top:1px solid #9aa6b0}</style>';
    $html = $css . '<div class="co">' . $e($lh['name']) . '</div>';
    foreach ($lh['lines'] as $line) {
        $html .= '<div class="lh">' . $e($line) . '</div>';
    }
    $html .= '<h1>SALES REPORT</h1><table class="meta">';
    foreach (psSalesStatementFilterLines($f) as [$k, $v]) {
        $html .= '<tr><td><b>' . $e($k) . '</b></td><td>' . $e($v) . '</td></tr>';
    }
    $html .= '<tr><td><b>Generated</b></td><td>' . $e($stamp . ($by !== '' ? ' by ' . $by : '')) . '</td></tr></table>';
    // Summary per currency
    $html .= '<h2>Summary</h2><table><thead><tr><th>Currency</th><th class="num">Transactions</th><th class="num">Total sales</th><th class="num">Average sale</th>'
        . '<th class="num">Items sold</th><th class="num">Discounts</th><th class="num">Tax</th><th class="num">Refunds</th><th class="num">Sales less refunds</th></tr></thead><tbody>';
    foreach ($sum['by_currency'] as $c) {
        $cu = $c['currency'];
        $html .= '<tr><td>' . $e($cu) . '</td><td class="num">' . (int)$c['txn_count'] . '</td><td class="num"><b>' . $m($c['total'], $cu) . '</b></td><td class="num">' . $m($c['avg'], $cu)
            . '</td><td class="num">' . $e($c['items']) . '</td><td class="num">' . $m($c['discount'], $cu) . '</td><td class="num">' . $m($c['tax'], $cu)
            . '</td><td class="num">' . $m($c['refunds'], $cu) . ($c['refund_count'] ? ' (' . (int)$c['refund_count'] . ')' : '') . '</td><td class="num">' . $m($c['net'], $cu) . '</td></tr>';
    }
    if (!$sum['by_currency']) {
        $html .= '<tr><td colspan="9" class="muted">No sales in this selection.</td></tr>';
    }
    $html .= '</tbody></table>';
    $notes = ['Each currency is totalled on its own; amounts in different currencies are never added together.'];
    if (!empty($sum['base']['multi'])) {
        $notes[] = 'All currencies expressed in ' . $sum['base']['currency'] . ' at the exchange rate stored with each sale: ' . $m($sum['base']['total'], $sum['base']['currency'])
            . ((int)$sum['base']['missing'] > 0 ? ' (' . (int)$sum['base']['missing'] . ' sale(s) without a stored rate not included)' : '') . '.';
    }
    if ((int)$sum['legacy_count'] > 0 && $f['sst_status'] === 'all') {
        $notes[] = 'Includes ' . (int)$sum['legacy_count'] . ' older sale(s) recorded before payment methods were tracked (payment method shown as "Not recorded").';
    }
    $notes[] = 'Refunds are those processed in the period. Cancelled receipts are not included unless the report is filtered to them.';
    $html .= '<div class="muted" style="margin-top:4px">' . implode('<br>', array_map($e, $notes)) . '</div>';
    // By month
    $html .= '<h2>Sales by month</h2><table style="width:60%"><thead><tr><th>Month</th><th>Currency</th><th class="num">Transactions</th><th class="num">Total sales</th></tr></thead><tbody>';
    foreach ($sum['months'] as $mo) {
        $html .= '<tr><td>' . $e($mo['label']) . '</td><td>' . $e($mo['currency']) . '</td><td class="num">' . (int)$mo['txn_count'] . '</td><td class="num">' . $m($mo['total'], $mo['currency']) . '</td></tr>';
    }
    if (!$sum['months']) {
        $html .= '<tr><td colspan="4" class="muted">No sales.</td></tr>';
    }
    $html .= '</tbody></table>';
    $mpdf->WriteHTML(function_exists('psBranchLabelHtml') ? psBranchLabelHtml($html) : $html);
    // Detailed transactions, written in chunks so long periods stay within memory.
    $mpdf->AddPage();
    $head = '<table><thead><tr><th>Receipt</th><th>Date &amp; time</th><th>Branch</th><th>Customer</th><th class="num">Items</th><th>Payment</th>'
        . '<th>Cur.</th><th class="num">Subtotal</th><th class="num">Discount</th><th class="num">Tax</th><th class="num">Total</th><th>Status</th></tr></thead><tbody>';
    $mpdf->WriteHTML($css . '<h2 style="margin-top:0">Sales transactions</h2>');
    $buf = '';
    $count = 0;
    $flush = static function () use (&$buf, $mpdf, $head) {
        if ($buf !== '') {
            $html = $head . $buf . '</tbody></table>';
            $mpdf->WriteHTML(function_exists('psBranchLabelHtml') ? psBranchLabelHtml($html) : $html, \Mpdf\HTMLParserMode::HTML_BODY);
            $buf = '';
        }
    };
    $n = psSalesStatementEach($conn, $f, static function (array $r) use (&$buf, &$count, $flush, $e, $m) {
        $cu = (string)$r['sale_cur'];
        $buf .= '<tr><td>' . $e($r['invoice_number']) . '</td><td>' . $e($r['sale_date']) . '</td><td>' . $e($r['branch']) . '</td><td>' . $e($r['customer_display'])
            . '</td><td class="num">' . $e($r['items']) . '</td><td>' . $e($r['method_label']) . '</td><td>' . $e($cu) . '</td><td class="num">' . $m($r['subtotal'], $cu)
            . '</td><td class="num">' . $m($r['discount'], $cu) . '</td><td class="num">' . ($r['tax_value'] === null ? '—' : $m($r['tax_value'], $cu))
            . '</td><td class="num"><b>' . $m($r['total_value'], $cu) . '</b></td><td>' . $e($r['status_label']) . ((float)$r['refunded'] > 0 && $r['status_label'] === 'Partly refunded' ? ' (' . $m($r['refunded'], $cu) . ')' : '') . '</td></tr>';
        if (++$count % 400 === 0) {
            $flush();
        }
    }, PS_SST_PDF_MAX_ROWS);
    $flush();
    if ($n === 0) {
        $mpdf->WriteHTML('<p class="muted">No sales in this selection.</p>', \Mpdf\HTMLParserMode::HTML_BODY);
    } elseif ($n >= PS_SST_PDF_MAX_ROWS) {
        $mpdf->WriteHTML('<p class="muted">Only the newest ' . PS_SST_PDF_MAX_ROWS . ' sales are listed here; the summary above covers every sale. Use the Excel or CSV export for the full list.</p>', \Mpdf\HTMLParserMode::HTML_BODY);
    }
    $mpdf->Output(psSalesStatementFilename($f, 'pdf'), \Mpdf\Output\Destination::DOWNLOAD);
}
