<?php
/**
 * 2026-12-05 — Tabs & Tips reporting (open / settled tabs, tips by waiter / cashier / method).
 * Interim bills are not sales; tips are separate from product revenue.
 */
require_once __DIR__ . '/tabs.php';
require_once __DIR__ . '/reporting.php';

function psTabReportingViews(): array
{
    return ['open' => 'Open tabs', 'settled' => 'Settled tabs', 'tips' => 'Tips'];
}

function psTabReportingTipGroups(): array
{
    return ['waiter' => 'By waiter', 'cashier' => 'By cashier', 'method' => 'By method'];
}

/** @return array{ok:bool,error?:string,filters?:array,rows?:array,totals?:array} */
function psTabReportingReport(mysqli $conn, array $raw): array
{
    if (!psTabsEnsureSchema($conn)) {
        return ['ok' => false, 'error' => 'Tabs are not available.'];
    }
    $company = trim((string)($_SESSION['the_company'] ?? ''));
    if ($company === '') {
        return ['ok' => false, 'error' => 'Sign in first.'];
    }
    $view = strtolower(trim((string)($raw['view'] ?? 'open')));
    if (!isset(psTabReportingViews()[$view])) {
        $view = 'open';
    }
    $tipGroup = strtolower(trim((string)($raw['tip_group'] ?? 'waiter')));
    if (!isset(psTabReportingTipGroups()[$tipGroup])) {
        $tipGroup = 'waiter';
    }
    $dates = psReportingResolveDateRange($raw['from_date'] ?? '', $raw['to_date'] ?? '');
    $branch = '';
    if (psReportingIsAdmin()) {
        $branch = trim((string)($raw['branch'] ?? ''));
    } else {
        $branch = trim((string)($_SESSION['branch'] ?? $_SESSION['the_branch'] ?? ''));
    }
    $filters = [
        'view' => $view,
        'tip_group' => $tipGroup,
        'from_date' => $dates['from'],
        'to_date' => $dates['to'],
        'branch' => $branch,
    ];
    $where = 't.company_name = ?';
    $types = 's';
    $params = [$company];
    if ($branch !== '') {
        $where .= ' AND t.branch = ?';
        $types .= 's';
        $params[] = $branch;
    }

    if ($view === 'open') {
        $where .= " AND t.status IN ('OPEN','PARTIALLY_PAID','PAID')";
        $sql = "SELECT t.uuid, t.tab_no, t.status, t.currency, t.customer_name, t.waiter, t.opened_at, t.table_id,
                       COALESCE(t.guest_count, 0) AS guest_count,
                       COALESCE(tbl.table_no, '') AS table_no, COALESCE(tbl.name, '') AS table_name,
                       (SELECT COALESCE(SUM(l.line_cents),0) FROM pos_tab_lines l WHERE l.tab_id = t.id AND l.status = 'ACTIVE' AND l.settlement_id IS NULL) AS gross_cents,
                       t.discount_cents,
                       (SELECT COALESCE(SUM(p.apply_cents),0) FROM pos_tab_payments p WHERE p.tab_id = t.id AND p.status = 'RECEIVED' AND p.settlement_id IS NULL) AS paid_cents,
                       (SELECT COALESCE(SUM(p.tip_cents),0) FROM pos_tab_payments p WHERE p.tab_id = t.id AND p.status = 'RECEIVED' AND p.settlement_id IS NULL) AS tip_cents
                FROM pos_tabs t
                LEFT JOIN pos_tables tbl ON tbl.id = t.table_id
                WHERE $where
                ORDER BY t.opened_at DESC LIMIT 500";
        $rows = psTabReportingQuery($conn, $sql, $types, $params);
        $out = [];
        $bal = 0;
        $tips = 0;
        $guests = 0;
        foreach ($rows as $r) {
            $total = max(0, (int)$r['gross_cents'] - (int)$r['discount_cents']);
            $paid = (int)$r['paid_cents'];
            $tip = (int)$r['tip_cents'];
            $balance = $total - $paid;
            $bal += $balance;
            $tips += $tip;
            $g = (int)$r['guest_count'];
            $guests += $g;
            $table = $r['table_id'] === null ? 'Walk-in' : trim(($r['table_no'] ?? '') . (trim((string)$r['table_name']) !== '' ? ' · ' . $r['table_name'] : ''));
            $out[] = [
                'tab_no' => $r['tab_no'], 'table' => $table, 'guests' => $g, 'customer' => $r['customer_name'], 'waiter' => $r['waiter'],
                'status' => $r['status'], 'opened_at' => $r['opened_at'], 'currency' => $r['currency'],
                'total' => psMoneyFromCents($total), 'paid' => psMoneyFromCents($paid), 'tips' => psMoneyFromCents($tip),
                'balance' => psMoneyFromCents($balance),
            ];
        }
        return ['ok' => true, 'filters' => $filters, 'rows' => $out, 'totals' => ['count' => count($out), 'balance_cents' => $bal, 'tip_cents' => $tips, 'guest_count' => $guests]];
    }

    if ($view === 'settled') {
        $where .= " AND t.status IN ('CLOSED','CANCELLED') AND DATE(COALESCE(t.closed_at, t.opened_at)) BETWEEN ? AND ?";
        $types .= 'ss';
        $params[] = $dates['from'];
        $params[] = $dates['to'];
        $sql = "SELECT t.uuid, t.tab_no, t.status, t.currency, t.customer_name, t.waiter, t.opened_at, t.closed_at, t.cancel_reason,
                       COALESCE(t.guest_count, 0) AS guest_count,
                       t.table_id, COALESCE(tbl.table_no, '') AS table_no, COALESCE(tbl.name, '') AS table_name,
                       (SELECT COALESCE(SUM(s.total_cents),0) FROM pos_tab_settlements s WHERE s.tab_id = t.id) AS bill_cents,
                       (SELECT COALESCE(SUM(p.apply_cents),0) FROM pos_tab_payments p WHERE p.tab_id = t.id AND p.status = 'RECEIVED') AS paid_cents,
                       (SELECT COALESCE(SUM(p.tip_cents),0) FROM pos_tab_payments p WHERE p.tab_id = t.id AND p.status = 'RECEIVED') AS tip_cents,
                       (SELECT s.invoice_number FROM pos_tab_settlements s WHERE s.tab_id = t.id ORDER BY s.id DESC LIMIT 1) AS invoice_number
                FROM pos_tabs t
                LEFT JOIN pos_tables tbl ON tbl.id = t.table_id
                WHERE $where
                ORDER BY t.closed_at DESC LIMIT 500";
        $rows = psTabReportingQuery($conn, $sql, $types, $params);
        $out = [];
        $bill = 0;
        $tips = 0;
        foreach ($rows as $r) {
            $billCents = (int)$r['bill_cents'];
            $tip = (int)$r['tip_cents'];
            if ($r['status'] === 'CLOSED') {
                $bill += $billCents;
            }
            $tips += $tip;
            $table = $r['table_id'] === null ? 'Walk-in' : trim(($r['table_no'] ?? '') . (trim((string)$r['table_name']) !== '' ? ' · ' . $r['table_name'] : ''));
            $out[] = [
                'tab_no' => $r['tab_no'], 'table' => $table, 'guests' => (int)$r['guest_count'], 'customer' => $r['customer_name'], 'waiter' => $r['waiter'],
                'status' => $r['status'], 'closed_at' => $r['closed_at'] ?? $r['opened_at'], 'currency' => $r['currency'],
                'invoice' => (string)($r['invoice_number'] ?? ''), 'bill' => psMoneyFromCents($billCents),
                'paid' => psMoneyFromCents((int)$r['paid_cents']), 'tips' => psMoneyFromCents($tip),
                'note' => (string)($r['cancel_reason'] ?? ''),
            ];
        }
        return ['ok' => true, 'filters' => $filters, 'rows' => $out, 'totals' => ['count' => count($out), 'bill_cents' => $bill, 'tip_cents' => $tips]];
    }

    // Tips
    $wherePay = "t.company_name = ? AND p.status = 'RECEIVED' AND p.tip_cents > 0 AND DATE(p.received_at) BETWEEN ? AND ?";
    $typesPay = 'sss';
    $paramsPay = [$company, $dates['from'], $dates['to']];
    if ($branch !== '') {
        $wherePay .= ' AND t.branch = ?';
        $typesPay .= 's';
        $paramsPay[] = $branch;
    }
    $labelExpr = match ($tipGroup) {
        'cashier' => 'p.received_by',
        'method' => "CONCAT(p.method, ' · ', p.currency)",
        default => "COALESCE(NULLIF(p.tip_waiter, ''), t.waiter, p.received_by)",
    };
    $sql = "SELECT $labelExpr AS label, p.currency, COUNT(*) AS n, SUM(p.tip_cents) AS tip_cents
            FROM pos_tab_payments p
            INNER JOIN pos_tabs t ON t.id = p.tab_id
            WHERE $wherePay
            GROUP BY label, p.currency
            ORDER BY tip_cents DESC LIMIT 500";
    $rows = psTabReportingQuery($conn, $sql, $typesPay, $paramsPay);
    $out = [];
    $tips = 0;
    $n = 0;
    foreach ($rows as $r) {
        $tip = (int)$r['tip_cents'];
        $tips += $tip;
        $n += (int)$r['n'];
        $out[] = ['label' => $r['label'], 'count' => (int)$r['n'], 'currency' => $r['currency'], 'tips' => psMoneyFromCents($tip)];
    }
    return ['ok' => true, 'filters' => $filters, 'rows' => $out, 'totals' => ['count' => $n, 'tip_cents' => $tips]];
}

/** @return list<array<string,mixed>> */
function psTabReportingQuery(mysqli $conn, string $sql, string $types, array $params): array
{
    $st = mysqli_prepare($conn, $sql);
    if (!$st) {
        return [];
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($st, $types, ...$params);
    }
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($st);
    return $rows;
}
