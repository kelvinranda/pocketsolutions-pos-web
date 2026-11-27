<?php
/**
 * 2026-11-27 — Super Admin: clear ALL sales of one company (demo sales made during installation, before go-live).
 *
 * Scope: every sale whose branch is one of the company's branches (branchies.company_name). Branch names are only
 * unique inside a company, so every delete is limited to those branches or to company-owned rows; tables keyed by
 * invoice number alone (sale_payments, print_jobs, ...) only lose invoices that no other company's branch uses.
 *
 * Cleared, in one transaction:
 *   online_sales_ref, online_sales, sale_payments, print_jobs (receipts / picking slips),
 *   sale_refund_requests, sale_refund_request_lines, sale_refund_audit, sale_refund_recon_reviews, sale_cancel_audit,
 *   void_sales, receipt_reprints, desktop_sync_issues,
 *   stock_movements SALE + REFUND (so stock goes back to what it was before the sales),
 *   cash_movements SALE / REFUND (cash sale, change, cash refund) + their cash_movement_audit rows,
 *   customer_account_ledger SALE / REFUND entries + customer_account_payment_allocations to those invoices,
 *   loyalty_ledger SALE / REFUND entries,
 *   zimra_receipts for those sales and credit notes (local copy only: ZIMRA keeps what it was sent).
 * Reopened: quotations converted into one of those sales go back to OPEN.
 * Kept: till sessions, opening floats, cash in / out, reconciliations, Z closures; ZIMRA fiscal days, device counters
 *   and the invoice number sequence (numbers are never reused); desktop_sync_map / mobile_sale_map (so a till that
 *   resends an old sale is told it is already synced instead of creating it again); accounting export records.
 *
 * Refused while a ZIMRA fiscal day that holds one of these receipts is not CLOSED: its close counters are built from
 * the local receipts, so deleting them would make CloseDay fail.
 */
require_once __DIR__ . '/platform.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/branch_access.php';

const PS_SALE_CLEAR_OLD_DAYS = 7;
const PS_SALE_CLEAR_CHUNK = 500;

/** The phrase the Super Admin types to confirm. */
function psSaleClearPhrase(string $company): string
{
    return 'CLEAR SALES ' . $company;
}

/** Typed phrase matches "CLEAR SALES <company key>" (spaces collapsed, any case — the page's button check is the same). */
function psSaleClearPhraseMatches(string $company, string $typed): bool
{
    $norm = static fn (string $s): string => mb_strtoupper((string)preg_replace('/\s+/u', ' ', trim($s)), 'UTF-8');
    return trim($company) !== '' && $norm($typed) === $norm(psSaleClearPhrase($company));
}

/** @internal */
function psScTable(mysqli $conn, string $t): bool
{
    static $cache = [];
    if (!array_key_exists($t, $cache)) {
        $cache[$t] = psPlatformTableExists($conn, $t);
    }
    return $cache[$t];
}

/** @internal */
function psScColumn(mysqli $conn, string $t, string $c): bool
{
    if (!psScTable($conn, $t)) {
        return false;
    }
    $res = @mysqli_query($conn, 'SHOW COLUMNS FROM `' . $t . '` LIKE \'' . mysqli_real_escape_string($conn, $c) . '\'');
    $ok = $res && mysqli_num_rows($res) > 0;
    if ($res) {
        mysqli_free_result($res);
    }
    return $ok;
}

/** @internal 'a','b' list of escaped literals. */
function psScIn(mysqli $conn, array $vals): string
{
    return implode(',', array_map(static fn ($v) => "'" . mysqli_real_escape_string($conn, (string)$v) . "'", $vals));
}

/** @internal single-column values. */
function psScCol(mysqli $conn, string $sql): array
{
    $res = mysqli_query($conn, $sql);
    if (!$res) {
        throw new RuntimeException('Read failed: ' . mysqli_error($conn));
    }
    $out = [];
    while ($r = mysqli_fetch_row($res)) {
        if ($r[0] !== null && $r[0] !== '') {
            $out[] = (string)$r[0];
        }
    }
    mysqli_free_result($res);
    return $out;
}

/** @internal chunked SELECT values over an IN list ({IN} placeholder). */
function psScColChunked(mysqli $conn, string $sql, array $vals): array
{
    $out = [];
    foreach (array_chunk($vals, PS_SALE_CLEAR_CHUNK) as $chunk) {
        foreach (psScCol($conn, str_replace('{IN}', psScIn($conn, $chunk), $sql)) as $v) {
            $out[$v] = true;
        }
    }
    return array_map('strval', array_keys($out)); // numeric keys come back as ints
}

/** The company's branch keys (branchies.company_name). Null when the registry has no company column. */
function psSaleClearBranches(mysqli $conn, string $company): ?array
{
    if (!psScColumn($conn, 'branchies', 'company_name')) {
        return null;
    }
    $stmt = mysqli_prepare($conn, 'SELECT branch_name FROM branchies WHERE company_name = ?');
    mysqli_stmt_bind_param($stmt, 's', $company);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $out = [];
    while ($res && ($r = mysqli_fetch_row($res))) {
        $b = (string)$r[0];
        if (trim($b) !== '') {
            $out[$b] = true;
        }
    }
    mysqli_stmt_close($stmt);
    return array_map('strval', array_keys($out)); // numeric keys come back as ints
}

/**
 * The sets every step works on.
 * @internal
 * @return array{branches:array,inv:array,inv_x:array,shared:array,refs:array,reqs:array}
 */
function psScSets(mysqli $conn, array $branches, bool $lock): array
{
    $b = psScIn($conn, $branches);
    $forUpdate = $lock ? ' FOR UPDATE' : '';
    $inv = psScCol($conn, "SELECT invoice_number FROM online_sales_ref WHERE branch IN ($b)$forUpdate");
    if (psScTable($conn, 'online_sales')) {
        $inv = array_merge($inv, psScCol($conn, "SELECT DISTINCT invoice_number FROM online_sales WHERE branch IN ($b)$forUpdate"));
    }
    $inv = array_values(array_unique($inv));
    // Invoice numbers another company's branch also uses: never touched through invoice-only tables.
    $shared = $inv ? psScColChunked($conn, "SELECT DISTINCT invoice_number FROM online_sales_ref WHERE invoice_number IN ({IN}) AND branch NOT IN ($b)", $inv) : [];
    $invX = array_values(array_diff($inv, $shared));

    $reqs = [];
    $refs = [];
    if (psScTable($conn, 'sale_refund_requests')) {
        $reqs = psScCol($conn, "SELECT id FROM sale_refund_requests WHERE branch IN ($b)$forUpdate");
        if ($invX) {
            $reqs = array_merge($reqs, psScColChunked($conn, "SELECT id FROM sale_refund_requests WHERE invoice_number IN ({IN})", $invX));
        }
        $reqs = array_values(array_unique($reqs));
        if ($reqs) {
            $refs = psScColChunked($conn, "SELECT refund_number FROM sale_refund_requests WHERE id IN ({IN})", $reqs);
        }
    }
    if (psScTable($conn, 'sale_refund_audit') && $invX) {
        $refs = array_merge($refs, psScColChunked($conn, "SELECT DISTINCT refund_number FROM sale_refund_audit WHERE branch IN ($b) AND invoice_number IN ({IN})", $invX));
    }
    $refs = array_values(array_unique($refs));
    return ['branches' => $branches, 'inv' => $inv, 'inv_x' => $invX, 'shared' => $shared, 'refs' => $refs, 'reqs' => $reqs];
}

/**
 * The clearing steps: [key, label, table, where, chunk set or null, kind delete|reopen].
 * {B} = the company's branches, {IN} = one chunk of the set, {CO} = the company key.
 * @internal
 */
function psScSteps(mysqli $conn): array
{
    $acct = "customer_account_id IN (SELECT a.id FROM customer_accounts a JOIN customer_master m ON m.id = a.customer_master_id WHERE m.company_name = {CO})";
    $s = [];
    // children first
    $s[] = ['cash_movement_audit', 'Cash movement history', 'cash_movement_audit',
        "cash_movement_id IN (SELECT id FROM cash_movements WHERE branch IN ({B}) AND reference_type = 'SALE' AND SUBSTRING_INDEX(reference_id, '~', 1) IN ({IN}))", 'inv'];
    $s[] = ['cash_movement_audit', 'Cash movement history', 'cash_movement_audit',
        "cash_movement_id IN (SELECT id FROM cash_movements WHERE branch IN ({B}) AND reference_type IN ('REFUND','REFUND_LINE') AND reference_id IN ({IN}))", 'refs'];
    $s[] = ['cash_movements', 'Cash sale / change / cash refund entries', 'cash_movements',
        "branch IN ({B}) AND reference_type = 'SALE' AND SUBSTRING_INDEX(reference_id, '~', 1) IN ({IN})", 'inv'];
    $s[] = ['cash_movements', 'Cash sale / change / cash refund entries', 'cash_movements',
        "branch IN ({B}) AND reference_type IN ('REFUND','REFUND_LINE') AND reference_id IN ({IN})", 'refs'];
    $s[] = ['stock_movements', 'Stock movements (sales and refunds)', 'stock_movements',
        "branch IN ({B}) AND reference_type = 'SALE' AND movement_type = 'SALE' AND reference_id IN ({IN})", 'inv'];
    $s[] = ['stock_movements', 'Stock movements (sales and refunds)', 'stock_movements',
        "branch IN ({B}) AND reference_type = 'REFUND' AND movement_type = 'REFUND' AND reference_id IN ({IN})", 'refs'];
    $s[] = ['customer_account_payment_allocations', 'Account payment allocations to these sales', 'customer_account_payment_allocations',
        "$acct AND sale_invoice_number IN ({IN})", 'inv'];
    $s[] = ['customer_account_ledger', 'Customer account entries', 'customer_account_ledger',
        "$acct AND reference_type = 'SALE' AND reference_id IN ({IN})", 'inv'];
    $s[] = ['customer_account_ledger', 'Customer account entries', 'customer_account_ledger',
        "$acct AND reference_type = 'REFUND' AND reference_id IN ({IN})", 'refs'];
    $s[] = ['loyalty_ledger', 'Loyalty points entries', 'loyalty_ledger',
        "company_name = {CO} AND reference_type = 'SALE' AND reference_id IN ({IN})", 'inv'];
    $s[] = ['loyalty_ledger', 'Loyalty points entries', 'loyalty_ledger',
        "company_name = {CO} AND reference_type = 'REFUND' AND reference_id IN ({IN})", 'refs'];
    $s[] = ['zimra_receipts', 'ZIMRA fiscal receipts / credit notes (local copy)', 'zimra_receipts',
        "branch IN ({B}) AND source_type = 'REFUND' AND source_ref IN ({IN})", 'refs'];
    $s[] = ['zimra_receipts', 'ZIMRA fiscal receipts / credit notes (local copy)', 'zimra_receipts',
        "branch IN ({B}) AND source_type = 'SALE' AND source_ref IN ({IN})", 'inv'];
    $s[] = ['sale_refund_request_lines', 'Refund request lines', 'sale_refund_request_lines', "request_id IN ({IN})", 'reqs'];
    $s[] = ['sale_refund_requests', 'Refunds and refund requests', 'sale_refund_requests', "id IN ({IN})", 'reqs'];
    $s[] = ['sale_refund_audit', 'Refund history', 'sale_refund_audit', "branch IN ({B}) AND refund_number IN ({IN})", 'refs'];
    $s[] = ['sale_refund_audit', 'Refund history', 'sale_refund_audit', "branch IN ({B}) AND invoice_number IN ({IN})", 'inv'];
    $s[] = ['sale_refund_recon_reviews', 'Refund reconciliation reviews', 'sale_refund_recon_reviews', "branch IN ({B}) AND invoice_number IN ({IN})", 'inv'];
    $s[] = ['sale_refund_recon_reviews', 'Refund reconciliation reviews', 'sale_refund_recon_reviews', "branch IN ({B}) AND refund_number IN ({IN})", 'refs'];
    $s[] = ['sale_cancel_audit', 'Sale cancellation history', 'sale_cancel_audit', "branch IN ({B}) AND invoice_number IN ({IN})", 'inv'];
    $s[] = ['void_sales', 'Voided sales (old)', 'void_sales', "invoice_number IN ({IN})", 'inv_x'];
    $s[] = ['receipt_reprints', 'Receipt reprints', 'receipt_reprints', "company_name = {CO} AND invoice_number IN ({IN})", 'inv'];
    $s[] = ['desktop_sync_issues', 'Till sync warnings about these sales', 'desktop_sync_issues', "company_name = {CO} AND invoice_number IN ({IN})", 'inv'];
    $s[] = ['print_jobs', 'Receipt print jobs', 'print_jobs', "invoice_number IN ({IN})", 'inv_num'];
    $s[] = ['sale_payments', 'Payments', 'sale_payments', "invoice_number IN ({IN})", 'inv_x'];
    $s[] = ['online_sales', 'Sale lines', 'online_sales', "branch IN ({B})", null];
    $s[] = ['online_sales_ref', 'Sales', 'online_sales_ref', "branch IN ({B})", null];
    return $s;
}

/** @internal run a COUNT or DELETE for one step; returns rows. */
function psScRunStep(mysqli $conn, array $step, array $sets, string $company, bool $delete): int
{
    [, , $table, $where, $chunkKey] = $step;
    if (!psScTable($conn, $table)) {
        return 0;
    }
    if ($table === 'customer_account_payment_allocations' || $table === 'customer_account_ledger') {
        if (!psScTable($conn, 'customer_accounts') || !psScColumn($conn, 'customer_master', 'company_name')) {
            return 0;
        }
    }
    $where = str_replace(['{B}', '{CO}'], [psScIn($conn, $sets['branches']), "'" . mysqli_real_escape_string($conn, $company) . "'"], $where);
    $vals = null;
    if ($chunkKey === 'inv_num') {
        $vals = array_values(array_filter($sets['inv_x'], static fn ($v) => preg_match('/^\d{1,18}$/', (string)$v)));
    } elseif ($chunkKey !== null) {
        $vals = $sets[$chunkKey];
    }
    $chunks = $vals === null ? [null] : array_chunk($vals, PS_SALE_CLEAR_CHUNK);
    $n = 0;
    foreach ($chunks as $chunk) {
        $w = $chunk === null ? $where : str_replace('{IN}', psScIn($conn, $chunk), $where);
        $sql = $delete ? "DELETE FROM `$table` WHERE $w" : "SELECT COUNT(*) FROM `$table` WHERE $w";
        $res = mysqli_query($conn, $sql);
        if (!$res) {
            throw new RuntimeException($table . ': ' . mysqli_error($conn));
        }
        if ($delete) {
            $n += max(0, mysqli_affected_rows($conn));
        } else {
            $n += (int)mysqli_fetch_row($res)[0];
            mysqli_free_result($res);
        }
    }
    return $n;
}

/** @internal quotations converted into these sales (count or reopen). */
function psScQuotes(mysqli $conn, array $sets, string $company, bool $reopen): int
{
    if (!psScTable($conn, 'quotations') || !$sets['inv']) {
        return 0;
    }
    $co = "'" . mysqli_real_escape_string($conn, $company) . "'";
    $n = 0;
    foreach (array_chunk($sets['inv'], PS_SALE_CLEAR_CHUNK) as $chunk) {
        $w = "company_name = $co AND status = 'CONVERTED' AND converted_invoice IN (" . psScIn($conn, $chunk) . ')';
        if ($reopen) {
            if (!mysqli_query($conn, "UPDATE quotations SET status = 'OPEN', converted_invoice = NULL, converted_at = NULL, converted_by = NULL WHERE $w")) {
                throw new RuntimeException('quotations: ' . mysqli_error($conn));
            }
            $n += max(0, mysqli_affected_rows($conn));
        } else {
            $n += (int)(psScCol($conn, "SELECT COUNT(*) FROM quotations WHERE $w")[0] ?? 0);
        }
    }
    return $n;
}

/** @internal facts shown before clearing (ages, fiscalisation, blockers). */
function psScFacts(mysqli $conn, array $sets): array
{
    $b = psScIn($conn, $sets['branches']);
    $at = "COALESCE(sold_at, STR_TO_DATE(date_, '%Y-%m-%d'), STR_TO_DATE(date_, '%d-%m-%Y'))";
    $cut = date('Y-m-d H:i:s', time() - PS_SALE_CLEAR_OLD_DAYS * 86400);
    $f = ['sales' => 0, 'oldest' => null, 'newest' => null, 'old_count' => 0, 'old_oldest' => null,
        'fiscal_web' => 0, 'fiscal_till' => 0, 'open_days' => [], 'accounting_exported' => 0];
    $res = mysqli_query($conn, "SELECT COUNT(*) n, MIN($at) oldest, MAX($at) newest, SUM($at < '$cut') old_n FROM online_sales_ref WHERE branch IN ($b)");
    if ($res && ($r = mysqli_fetch_assoc($res))) {
        $f['sales'] = (int)$r['n'];
        $f['oldest'] = $r['oldest'];
        $f['newest'] = $r['newest'];
        $f['old_count'] = (int)$r['old_n'];
        $f['old_oldest'] = $f['old_count'] > 0 ? $r['oldest'] : null;
    }
    if (psScColumn($conn, 'online_sales_ref', 'till_fiscal_global_no')) {
        $f['fiscal_till'] = (int)(psScCol($conn, "SELECT COUNT(*) FROM online_sales_ref WHERE branch IN ($b) AND till_fiscal_global_no IS NOT NULL")[0] ?? 0);
    }
    if (psScTable($conn, 'zimra_receipts')) {
        $days = [];
        foreach ([['SALE', 'inv'], ['REFUND', 'refs']] as [$type, $key]) {
            foreach (array_chunk($sets[$key], PS_SALE_CLEAR_CHUNK) as $chunk) {
                $in = psScIn($conn, $chunk);
                $f['fiscal_web'] += (int)(psScCol($conn, "SELECT COUNT(*) FROM zimra_receipts WHERE branch IN ($b) AND source_type = '$type' AND source_ref IN ($in)")[0] ?? 0);
                if (psScTable($conn, 'zimra_fiscal_days')) {
                    $q = mysqli_query($conn, "SELECT d.id, d.fiscal_day_no, d.status, r.branch FROM zimra_receipts r
                        JOIN zimra_fiscal_days d ON d.id = r.fiscal_day_row_id
                        WHERE r.branch IN ($b) AND r.source_type = '$type' AND r.source_ref IN ($in) AND d.status <> 'CLOSED'
                        GROUP BY d.id, d.fiscal_day_no, d.status, r.branch");
                    while ($q && ($r = mysqli_fetch_assoc($q))) {
                        $days[(int)$r['id']] = ['day' => (int)$r['fiscal_day_no'], 'status' => (string)$r['status'], 'branch' => (string)$r['branch']];
                    }
                }
            }
        }
        $f['open_days'] = array_values($days);
    }
    if (psScTable($conn, 'accounting_exported_sources') && $sets['inv_x']) {
        foreach (array_chunk($sets['inv_x'], PS_SALE_CLEAR_CHUNK) as $chunk) {
            $f['accounting_exported'] += (int)(psScCol($conn, "SELECT COUNT(*) FROM accounting_exported_sources WHERE source_type = 'SALE' AND source_id IN (" . psScIn($conn, $chunk) . ')')[0] ?? 0);
        }
    }
    return $f;
}

/** @internal per-table totals (count or delete). */
function psScTally(mysqli $conn, array $sets, string $company, bool $delete): array
{
    $tally = [];
    foreach (psScSteps($conn) as $step) {
        $n = psScRunStep($conn, $step, $sets, $company, $delete);
        $tally[$step[0]] = ['label' => $step[1], 'rows' => ($tally[$step[0]]['rows'] ?? 0) + $n];
    }
    $tally['quotations'] = ['label' => 'Quotations reopened', 'rows' => psScQuotes($conn, $sets, $company, $delete)];
    return $tally;
}

/**
 * What a clear would do, without changing anything.
 * @return array{ok:bool,error?:string,phrase?:string,branches?:array,facts?:array,tables?:array,refunds?:int,shared?:array}
 */
function psSaleClearPreview(mysqli $conn, string $company): array
{
    $company = trim($company);
    if ($company === '' || $company === PS_PLATFORM_COMPANY) {
        return ['ok' => false, 'error' => 'Choose a company.'];
    }
    $branches = psSaleClearBranches($conn, $company);
    if ($branches === null) {
        return ['ok' => false, 'error' => 'Branches are not linked to companies in this database (branchies.company_name), so sales cannot be cleared safely for one company.'];
    }
    if (!$branches) {
        return ['ok' => true, 'phrase' => psSaleClearPhrase($company), 'branches' => [], 'facts' => ['sales' => 0, 'old_count' => 0, 'fiscal_web' => 0, 'fiscal_till' => 0, 'open_days' => [], 'accounting_exported' => 0, 'oldest' => null, 'newest' => null, 'old_oldest' => null], 'tables' => [], 'refunds' => 0, 'shared' => []];
    }
    try {
        $sets = psScSets($conn, $branches, false);
        return ['ok' => true, 'phrase' => psSaleClearPhrase($company), 'branches' => $branches, 'facts' => psScFacts($conn, $sets),
            'tables' => psScTally($conn, $sets, $company, false), 'refunds' => count($sets['reqs']), 'shared' => $sets['shared']];
    } catch (Throwable $e) {
        error_log('sale clear preview: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The sales could not be counted.'];
    }
}

/**
 * Clear every sale of the company. $in: phrase (typed), confirm_old ('1' when the older-than-7-days warning was
 * confirmed), old_seen (the older-sale count the Super Admin was shown), reason, actor.
 * @return array{ok:bool,error?:string,need_old_confirm?:bool,old_count?:int,old_oldest?:?string,tables?:array,sales?:int}
 */
function psSaleClearRun(mysqli $conn, string $company, array $in): array
{
    $company = trim($company);
    if ($company === '' || $company === PS_PLATFORM_COMPANY) {
        return ['ok' => false, 'error' => 'Choose a company.'];
    }
    if (!psSaleClearPhraseMatches($company, (string)($in['phrase'] ?? ''))) {
        return ['ok' => false, 'error' => 'Type exactly: ' . psSaleClearPhrase($company)];
    }
    $branches = psSaleClearBranches($conn, $company);
    if ($branches === null) {
        return ['ok' => false, 'error' => 'Branches are not linked to companies in this database, so sales cannot be cleared safely for one company.'];
    }
    if (!$branches) {
        return ['ok' => false, 'error' => 'This company has no branches, so it has no sales to clear.'];
    }
    // Schema helpers may create tables (an implicit commit), so they run before the transaction.
    psSecurityEnsureAuditSchema($conn);
    psPlatformEnsureSchema($conn);
    $reason = substr(trim((string)($in['reason'] ?? '')), 0, 400);

    mysqli_report(MYSQLI_REPORT_OFF);
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The sales could not be cleared. Try again.'];
    }
    try {
        $sets = psScSets($conn, $branches, true);
        $facts = psScFacts($conn, $sets);
        if ($facts['sales'] < 1 && !$sets['inv'] && !$sets['reqs']) {
            mysqli_rollback($conn);
            return ['ok' => false, 'error' => 'This company has no sales to clear.'];
        }
        if ($facts['open_days']) {
            mysqli_rollback($conn);
            $d = array_map(static fn ($x) => 'day ' . $x['day'] . ' (' . psBranchLabel($x['branch']) . ', ' . $x['status'] . ')', $facts['open_days']);
            return ['ok' => false, 'error' => 'Close these ZIMRA fiscal days first: ' . implode(', ', $d)
                . '. Their close counters come from the receipts that would be deleted, so ZIMRA would refuse to close them.'];
        }
        if ($facts['old_count'] > 0) {
            $seen = (int)($in['old_seen'] ?? -1);
            if ((string)($in['confirm_old'] ?? '') !== '1' || $seen !== $facts['old_count']) {
                mysqli_rollback($conn);
                return ['ok' => false, 'need_old_confirm' => true, 'old_count' => $facts['old_count'], 'old_oldest' => $facts['old_oldest'],
                    'error' => $facts['old_count'] . ' sale(s) are older than ' . PS_SALE_CLEAR_OLD_DAYS . ' days (oldest ' . substr((string)$facts['old_oldest'], 0, 10) . '). Confirm again that you are sure.'];
            }
        }
        $tables = psScTally($conn, $sets, $company, true);
        $counts = array_map(static fn ($t) => $t['rows'], $tables);
        $detail = ['counts' => $counts, 'branches' => $branches, 'sales' => $facts['sales'], 'refund_requests' => count($sets['reqs']),
            'older_than_7_days' => $facts['old_count'], 'oldest' => $facts['oldest'], 'newest' => $facts['newest'],
            'fiscalised_web' => $facts['fiscal_web'], 'fiscalised_till' => $facts['fiscal_till'],
            'shared_invoices_kept' => count($sets['shared']), 'stock' => 'restored (SALE/REFUND movements deleted)'];
        $summary = 'All sales cleared for ' . $company . ': ' . $facts['sales'] . ' sale(s), ' . count($sets['reqs']) . ' refund request(s)'
            . ($reason !== '' ? ' — ' . $reason : '');
        $okA = psSecurityAudit($conn, 'SALES_CLEAR', ['summary' => $summary, 'target_type' => 'company', 'target_id' => $company,
            'after' => $detail, 'company' => $company, 'actor' => (string)($in['actor'] ?? '')]);
        $okB = psPlatformAudit($conn, 'SALES_CLEAR', $company, $reason !== '' ? $reason : 'Demo sales cleared before go-live', $detail);
        if (!$okA || !$okB) {
            throw new RuntimeException('audit');
        }
        if (!mysqli_commit($conn)) {
            throw new RuntimeException('commit');
        }
        return ['ok' => true, 'tables' => $tables, 'sales' => $facts['sales'], 'refunds' => count($sets['reqs']),
            'fiscalised' => $facts['fiscal_web'] + $facts['fiscal_till']];
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        error_log('sale clear: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The sales could not be cleared, nothing was deleted. (' . $e->getMessage() . ')'];
    }
}
