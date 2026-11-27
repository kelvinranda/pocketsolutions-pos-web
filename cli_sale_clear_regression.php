<?php
/**
 * 2026-11-27 — Super Admin "Clear all sales" (includes/sale_clear.php) — CLI regression.
 *
 * Makes real sales and a real refund (psCompleteSale, psRequestRefund → approve → process) on one company's branch,
 * adds rows for another company that share an invoice number, then checks: the typed phrase, the second confirmation
 * for sales older than 7 days, the open-ZIMRA-day refusal, that every sale table is cleared for the company only,
 * that stock goes back to what it was before the sales, quotations reopen, sync maps stay, and the audit entries.
 *
 * WRITES test users, sales, refunds and (on the copy) links branches to companies. Run ONLY on a database COPY:
 *   php cli_sale_clear_regression.php --db=<copy_database_name>
 * It refuses the configured database and pocketso_android_pos.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = __DIR__;

if (getenv('PS_SALE_CLEAR_REG_CHILD') !== '1') {
    $db = '';
    foreach ($argv as $a) {
        if (strpos($a, '--db=') === 0) {
            $db = substr($a, 5);
        }
    }
    require $root . '/includes/ps_config_bootstrap.php';
    $cfg = psConfigResolve();
    if ($db === '' || !preg_match('/^[A-Za-z0-9_]+$/', $db) || strcasecmp($db, (string)$cfg['dbname']) === 0
        || strcasecmp($db, 'pocketso_android_pos') === 0) {
        fwrite(STDERR, "Refusing to run: pass --db=<name of a database COPY> (not the configured or live database).\n");
        exit(2);
    }
    $env = getenv();
    $env['PS_DB_HOST'] = $cfg['servername'];
    $env['PS_DB_USER'] = $cfg['username'];
    $env['PS_DB_PASS'] = $cfg['password'];
    $env['PS_DB_NAME'] = $db;
    $env['PS_SALE_CLEAR_REG_CHILD'] = '1';
    $env['PS_SALE_CLEAR_REG_PROD'] = (string)$cfg['dbname'];
    $p = proc_open([PHP_BINARY, __FILE__], [1 => STDOUT, 2 => STDERR], $pipes, $root, $env);
    exit(proc_close($p));
}

define('PS_SALE_LIBRARY', 1);
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "FATAL {$e['message']} at {$e['file']}:{$e['line']}\n");
    }
});
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.cache_limiter', '');
session_start();

require $root . '/pockets_config.php';
if (strcasecmp($dbname, (string)getenv('PS_SALE_CLEAR_REG_PROD')) === 0 || strcasecmp($dbname, (string)getenv('PS_DB_NAME')) !== 0
    || strcasecmp($dbname, 'pocketso_android_pos') === 0) {
    fwrite(STDERR, "Refusing to run: not connected to the named copy.\n");
    exit(2);
}
require_once $root . '/submit_sale2.php';
require_once $root . '/includes/sale_refund.php';
require_once $root . '/includes/sale_clear.php';

$conn = psDbConnect($servername, $username, $password, $dbname);
mysqli_set_charset($conn, 'utf8mb4');
mysqli_report(MYSQLI_REPORT_OFF);
echo "Database: $dbname\n";

$fail = 0;
function ok(bool $cond, string $msg): void
{
    global $fail;
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) {
        $fail++;
    }
}
function q1(mysqli $conn, string $sql)
{
    $r = mysqli_query($conn, $sql);
    if (!$r) {
        fwrite(STDERR, "SQL error: " . mysqli_error($conn) . "\n  $sql\n");
        return null;
    }
    $row = $r === true ? null : mysqli_fetch_row($r);
    return $row ? $row[0] : null;
}
function x(mysqli $conn, string $sql): bool
{
    $ok = (bool)mysqli_query($conn, $sql);
    if (!$ok) {
        fwrite(STDERR, "SQL error: " . mysqli_error($conn) . "\n  $sql\n");
    }
    return $ok;
}
function e(mysqli $conn, string $s): string
{
    return "'" . mysqli_real_escape_string($conn, $s) . "'";
}
function asUser(string $email, string $level, string $branch, string $company): void
{
    $_SESSION = ['logger' => $email, 'level' => $level, 'branch' => $branch, 'selected_branch' => $branch, 'the_company' => $company];
}
function sell(mysqli $conn, array $cart, string $method = 'CASH'): array
{
    $_SESSION['ps_sale_token'] = null;
    $token = psSaleTokenIssue();
    $total = 0;
    foreach ($cart as $c) {
        $total += (float)$c['price'] * (float)$c['quantity'];
    }
    return psCompleteSale($conn, ['cart' => json_encode($cart), 'amount_paid' => number_format($total, 2, '.', ''),
        'payment_method' => $method, 'payment_token' => $token]);
}

// ---------- the copy: branches linked to companies (as on the live database) ----------
$BR = 'Village';
$CO = (string)q1($conn, 'SELECT company_name FROM goods WHERE branch = ' . e($conn, $BR) . " AND status = 'ACTIVE' LIMIT 1");
ok($CO !== '', "company of $BR is $CO");
if (!psScColumn($conn, 'branchies', 'company_name')) {
    x($conn, "ALTER TABLE branchies ADD COLUMN company_name VARCHAR(250) NOT NULL DEFAULT ''");
}
// every branch belongs to the company that owns its products; branches with none go to a separate test company
x($conn, "UPDATE branchies b SET company_name = COALESCE((SELECT g.company_name FROM goods g WHERE g.branch = b.branch_name AND g.company_name <> '' LIMIT 1), 'CLR_REG_NOONE')");
$OTHER = 'POCKETS';
$OBR = 'Westlea sports bar';
ok(q1($conn, 'SELECT company_name FROM branchies WHERE branch_name = ' . e($conn, $OBR)) === $OTHER, "$OBR belongs to $OTHER");
psPlatformEnsureSchema($conn);
psSecurityEnsureAuditSchema($conn);
x($conn, "UPDATE zimra_devices SET enabled = 0 WHERE branch = " . e($conn, $BR)); // no live FDMS calls in this test

$TILL = 'sale_clear_reg_till@test.local';
$SUP = 'sale_clear_reg_sup@test.local';
foreach ([[$TILL, 'Till'], [$SUP, 'Supervisor']] as [$email, $level]) {
    if (!q1($conn, 'SELECT id FROM users WHERE email = ' . e($conn, $email))) {
        x($conn, "INSERT INTO users (firstname, lastname, email, password, level, branch, company_name, lock_status, status, date_created)
            VALUES ('Clear','Regression'," . e($conn, $email) . ',' . e($conn, password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)) . ','
            . e($conn, $level) . ',' . e($conn, $BR) . ',' . e($conn, $CO) . ",'free','Posted'," . e($conn, date('Y-m-d')) . ')');
    }
}
$products = [];
$r = mysqli_query($conn, "SELECT product_id, price FROM goods WHERE branch = " . e($conn, $BR) . " AND status = 'ACTIVE' AND price > 0 ORDER BY product_id LIMIT 2");
while ($r && ($row = mysqli_fetch_assoc($r))) {
    $products[] = $row;
}
ok(count($products) === 2, "two active products on $BR");
$p0 = (string)$products[0]['product_id'];
$p1 = (string)$products[1]['product_id'];

// Start from a company with no sales, so "every sale" is exactly what this test makes.
$pre = psSaleClearPreview($conn, $CO);
if ($pre['ok'] && ($pre['facts']['sales'] > 0 || $pre['refunds'] > 0)) {
    x($conn, "UPDATE zimra_fiscal_days SET status = 'CLOSED' WHERE id IN (SELECT fiscal_day_row_id FROM zimra_receipts WHERE branch = " . e($conn, $BR) . ')');
    asUser('superadmin_reg@test.local', 'SuperAdmin', '', PS_PLATFORM_COMPANY);
    $pc = psSaleClearRun($conn, $CO, ['phrase' => psSaleClearPhrase($CO), 'confirm_old' => '1', 'old_seen' => (int)$pre['facts']['old_count'], 'reason' => 'regression reset']);
    ok(!empty($pc['ok']), 'earlier sales of ' . $CO . ' cleared first (' . ($pc['error'] ?? $pc['sales'] . ' sales') . ')');
}
$stock0 = [$p0 => psSaleLedgerBalance($conn, $p0, $BR), $p1 => psSaleLedgerBalance($conn, $p1, $BR)];

$otherBefore = [
    'ref' => (int)q1($conn, 'SELECT COUNT(*) FROM online_sales_ref WHERE branch <> ' . e($conn, $BR)),
    'lines' => (int)q1($conn, 'SELECT COUNT(*) FROM online_sales WHERE branch <> ' . e($conn, $BR)),
    'stock' => (int)q1($conn, 'SELECT COUNT(*) FROM stock_movements WHERE branch <> ' . e($conn, $BR)),
    'cash' => (int)q1($conn, 'SELECT COUNT(*) FROM cash_movements WHERE branch <> ' . e($conn, $BR)),
    'refunds' => (int)q1($conn, 'SELECT COUNT(*) FROM sale_refund_requests WHERE branch <> ' . e($conn, $BR)),
    'pay' => (int)q1($conn, 'SELECT COUNT(*) FROM sale_payments'),
];

// ---------- real sales + refund on the company's branch ----------
asUser($TILL, 'Till', $BR, $CO);
x($conn, "UPDATE sessions SET status = 'CLOSED' WHERE cashier_email = " . e($conn, $TILL) . " AND status = 'OPEN'");
$_POST = ['opening_float' => '0'];
tillOpen($conn);
$_POST = [];
ok(getActiveTillSession($conn) !== null, 'till opened');
$s1 = sell($conn, [['product_id' => $p0, 'quantity' => '2', 'price' => $products[0]['price']], ['product_id' => $p1, 'quantity' => '1', 'price' => $products[1]['price']]]);
$s2 = sell($conn, [['product_id' => $p1, 'quantity' => '3', 'price' => $products[1]['price']]], 'CARD');
$s3 = sell($conn, [['product_id' => $p0, 'quantity' => '1', 'price' => $products[0]['price']]]);
ok(!empty($s1['success']) && !empty($s2['success']) && !empty($s3['success']), 'three sales completed: '
    . implode(', ', array_map(static fn ($s) => $s['invoice_number'] ?? ($s['error'] ?? '?'), [$s1, $s2, $s3])));
$inv1 = (string)$s1['invoice_number'];
$inv2 = (string)$s2['invoice_number'];
$inv3 = (string)$s3['invoice_number'];
$lineId = (int)q1($conn, 'SELECT id FROM online_sales WHERE invoice_number = ' . e($conn, $inv1) . ' ORDER BY id LIMIT 1');
$rq = psRequestRefund($conn, ['lines' => [['sale_line_id' => $lineId, 'quantity' => '1']], 'reason' => 'CUSTOMER_RETURN', 'reason_description' => 'Clear regression']);
asUser($SUP, 'Supervisor', $BR, $CO);
$ap = psApproveRefundRequest($conn, ['request_id' => (int)($rq['request_id'] ?? 0), 'approval_note' => 'Approved by supervisor for the regression']);
asUser($TILL, 'Till', $BR, $CO);
$pr = psProcessApprovedRefund($conn, ['request_id' => (int)($rq['request_id'] ?? 0)]);
ok(!empty($rq['ok']) && !empty($ap['ok']) && !empty($pr['ok']), 'refund requested, approved, processed: ' . ($rq['error'] ?? $ap['error'] ?? $pr['error'] ?? $rq['refund_number']));
$refNo = (string)($rq['refund_number'] ?? '');
ok((int)q1($conn, "SELECT COUNT(*) FROM stock_movements WHERE reference_type = 'REFUND' AND reference_id = " . e($conn, $refNo)) === 1, 'refund put stock back (REFUND movement)');
ok((int)q1($conn, "SELECT COUNT(*) FROM cash_movements WHERE reference_type = 'SALE' AND reference_id IN (" . e($conn, $inv1) . ',' . e($conn, $inv3) . ')') === 2, 'cash sales wrote cash movements');

// ---------- rows a sale writes that this path did not make here: ledgers, ZIMRA, quotation, sync map ----------
$cmA = (int)q1($conn, 'SELECT id FROM customer_master WHERE company_name = ' . e($conn, $CO) . ' LIMIT 1');
x($conn, "INSERT INTO customer_master (customer_code, first_name, last_name, business_name, phone, email, address, national_id, customer_type, status, notes, created_at, updated_at, created_by, updated_by, company_name)
    VALUES (CONCAT('CLRB', FLOOR(RAND()*1e9)), 'Other', 'Co', '', '', '', '', '', 'INDIVIDUAL', 'ACTIVE', '', NOW(), NOW(), 'reg', 'reg', " . e($conn, $OTHER) . ')');
$cmB = (int)mysqli_insert_id($conn);
$acct = [];
foreach (['A' => $cmA, 'B' => $cmB] as $k => $cm) {
    x($conn, "INSERT INTO customer_accounts (customer_master_id, account_number, status, credit_status, credit_limit, created_at, updated_at, created_by, updated_by)
        VALUES ($cm, CONCAT('CLR', '$k', FLOOR(RAND()*1e9)), 'ACTIVE', 'NORMAL', 1000, NOW(), NOW(), 'reg', 'reg')");
    $acct[$k] = (int)mysqli_insert_id($conn);
}
ok($cmA > 0 && $acct['A'] > 0 && $acct['B'] > 0, 'customer accounts for both companies');
// same invoice reference on both companies' ledgers (the ledger's unique key is per entry type): only A's goes
foreach (['A' => 'CREDIT_SALE', 'B' => 'ADJUSTMENT'] as $k => $type) {
    x($conn, "INSERT INTO customer_account_ledger (customer_account_id, entry_date, entry_type, debit, credit, reference_type, reference_id, description, created_at, created_by)
        VALUES ({$acct[$k]}, CURDATE(), '$type', 10, 0, 'SALE', " . e($conn, $inv2) . ", 'reg', NOW(), 'reg')");
}
x($conn, "INSERT INTO customer_account_ledger (customer_account_id, entry_date, entry_type, debit, credit, reference_type, reference_id, description, created_at, created_by)
    VALUES ({$acct['A']}, CURDATE(), 'REFUND', 0, 5, 'REFUND', " . e($conn, $refNo) . ", 'reg', NOW(), 'reg')");
foreach ([[$CO, $inv2], [$OTHER, $inv2]] as [$co, $inv]) {
    x($conn, "INSERT INTO loyalty_ledger (company_name, customer_master_id, entry_type, points, base_amount, base_currency, reference_type, reference_id, branch, reason, created_by, created_at)
        VALUES (" . e($conn, $co) . ", " . ($co === $CO ? $cmA : $cmB) . ", 'EARN', 5, 5, 'USD', 'SALE', " . e($conn, $inv) . ', ' . e($conn, $co === $CO ? $BR : $OBR) . ", 'reg', 'reg', NOW())");
}
// The other company's sale with the same invoice number as sale 2 (old data can share numbers): it must survive.
x($conn, "INSERT INTO online_sales_ref (invoice_number, totalz, method, cashier, customer, status, date_, branch, sold_at)
    VALUES (" . e($conn, $inv2) . ", '9.99', 'USD', 'other@test.local', 'walk-in', 'COMPLETED', CURDATE(), " . e($conn, $OBR) . ', NOW())');
$otherShared = (int)mysqli_insert_id($conn);
// ZIMRA: a fiscalised receipt for sale 3 in an OPEN fiscal day.
x($conn, "INSERT INTO zimra_fiscal_days (device_row_id, fiscal_day_no, status, open_state, opened_at, opened_by) VALUES (999999, 1, 'OPEN', 'CONFIRMED', NOW(), 'reg')");
$dayId = (int)mysqli_insert_id($conn);
x($conn, "INSERT INTO zimra_receipts (device_row_id, fiscal_day_row_id, source_type, source_ref, invoice_number, branch, receipt_type, receipt_currency,
    receipt_counter, receipt_global_no, invoice_no, receipt_date, receipt_total, receipt_hash, receipt_signature, request_json, qr_url, verification_code, created_by, status)
    VALUES (999999, $dayId, 'SALE', " . e($conn, $inv3) . ', ' . e($conn, $inv3) . ', ' . e($conn, $BR) . ", 'FiscalInvoice', 'USD', 1, "
    . (int)(q1($conn, 'SELECT COALESCE(MAX(receipt_global_no),0)+1 FROM zimra_receipts WHERE device_row_id = 999999')) . ', ' . e($conn, $inv3)
    . ", NOW(), 1, 'h', 's', '{}', 'https://x', '0000-0000-0000-0000', 'reg', 'SUBMITTED')");
x($conn, "INSERT INTO quotations (company_name, branch, quote_number, status, valid_until, total, created_by, created_at, updated_by, updated_at, converted_invoice, converted_at, converted_by)
    VALUES (" . e($conn, $CO) . ', ' . e($conn, $BR) . ", CONCAT('QCLR', FLOOR(RAND()*1e9)), 'CONVERTED', CURDATE(), 1, 'reg', NOW(), 'reg', NOW(), " . e($conn, $inv1) . ", NOW(), 'reg')");
$quoteId = (int)mysqli_insert_id($conn);
x($conn, "INSERT INTO mobile_sale_map (client_uuid, invoice_number, synced_at) VALUES (UUID(), " . e($conn, $inv1) . ', NOW())');
// Sale 1 is old.
x($conn, 'UPDATE online_sales_ref SET sold_at = DATE_SUB(NOW(), INTERVAL 20 DAY), date_ = DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 20 DAY), \'%Y-%m-%d\') WHERE invoice_number = '
    . e($conn, $inv1) . ' AND branch = ' . e($conn, $BR));

// ---------- preview ----------
$pv = psSaleClearPreview($conn, $CO);
ok($pv['ok'] && $pv['facts']['sales'] === 3 && $pv['refunds'] === 1, 'preview: 3 sales, 1 refund request (' . json_encode([$pv['facts']['sales'] ?? null, $pv['refunds'] ?? null]) . ')');
ok($pv['facts']['old_count'] === 1 && substr((string)$pv['facts']['old_oldest'], 0, 10) === date('Y-m-d', time() - 20 * 86400), 'preview: 1 sale older than 7 days, oldest ' . $pv['facts']['old_oldest']);
ok($pv['facts']['fiscal_web'] === 1 && count($pv['facts']['open_days']) === 1, 'preview: 1 fiscalised receipt, its fiscal day is open');
ok($pv['shared'] === [$inv2], 'preview: invoice ' . $inv2 . ' is shared with another company ' . json_encode($pv['shared']));
ok(($pv['tables']['stock_movements']['rows'] ?? 0) === 5 && ($pv['tables']['sale_payments']['rows'] ?? -1) === 2,
    'preview counts: 5 stock movements (4 sale lines + 1 refund: ' . ($pv['tables']['stock_movements']['rows'] ?? '?') . '), payments of the 2 unshared invoices (' . ($pv['tables']['sale_payments']['rows'] ?? '?') . ')');
ok((int)q1($conn, 'SELECT COUNT(*) FROM online_sales_ref WHERE branch = ' . e($conn, $BR)) === 3, 'preview changed nothing');

asUser('superadmin_reg@test.local', 'SuperAdmin', '', PS_PLATFORM_COMPANY);
// ---------- refusals ----------
$w = psSaleClearRun($conn, $CO, ['phrase' => 'CLEAR SALES SOMEONE ELSE', 'confirm_old' => '1', 'old_seen' => 1]);
ok(empty($w['ok']) && strpos($w['error'], 'Type exactly') === 0, 'wrong phrase refused');
$w = psSaleClearRun($conn, $CO, ['phrase' => 'clear sales  ' . strtolower($CO)]);
ok(empty($w['ok']) && strpos($w['error'], 'Close these ZIMRA fiscal days') === 0, 'open fiscal day refused: ' . $w['error']);
x($conn, "UPDATE zimra_fiscal_days SET status = 'CLOSED' WHERE id = $dayId");
$w = psSaleClearRun($conn, $CO, ['phrase' => psSaleClearPhrase($CO)]);
ok(empty($w['ok']) && !empty($w['need_old_confirm']) && $w['old_count'] === 1, 'sales older than 7 days: second confirmation asked');
$w = psSaleClearRun($conn, $CO, ['phrase' => psSaleClearPhrase($CO), 'confirm_old' => '1', 'old_seen' => 0]);
ok(empty($w['ok']) && !empty($w['need_old_confirm']), 'confirmation for a different number of old sales refused');
ok((int)q1($conn, 'SELECT COUNT(*) FROM online_sales_ref WHERE branch = ' . e($conn, $BR)) === 3
    && (int)q1($conn, "SELECT COUNT(*) FROM zimra_receipts WHERE source_type = 'SALE' AND source_ref = " . e($conn, $inv3)) === 1, 'refusals deleted nothing');
$auditBefore = (int)q1($conn, "SELECT COUNT(*) FROM security_audit WHERE action_code = 'SALES_CLEAR'");

// ---------- clear ----------
$cl = psSaleClearRun($conn, $CO, ['phrase' => psSaleClearPhrase($CO), 'confirm_old' => '1', 'old_seen' => 1, 'reason' => 'Regression']);
ok(!empty($cl['ok']) && $cl['sales'] === 3 && $cl['refunds'] === 1, 'cleared: ' . ($cl['error'] ?? json_encode(array_map(static fn ($t) => $t['rows'], $cl['tables'] ?? []))));

$inA = e($conn, $inv1) . ',' . e($conn, $inv3);
$left = [
    'online_sales_ref' => q1($conn, 'SELECT COUNT(*) FROM online_sales_ref WHERE branch = ' . e($conn, $BR)),
    'online_sales' => q1($conn, 'SELECT COUNT(*) FROM online_sales WHERE branch = ' . e($conn, $BR)),
    'sale_payments' => q1($conn, "SELECT COUNT(*) FROM sale_payments WHERE invoice_number IN ($inA)"),
    'print_jobs' => q1($conn, "SELECT COUNT(*) FROM print_jobs WHERE invoice_number IN ($inA)"),
    'stock_movements' => q1($conn, "SELECT COUNT(*) FROM stock_movements WHERE branch = " . e($conn, $BR) . " AND reference_type IN ('SALE','REFUND')"),
    'cash_movements' => q1($conn, "SELECT COUNT(*) FROM cash_movements WHERE branch = " . e($conn, $BR) . " AND reference_type IN ('SALE','REFUND')"),
    'sale_refund_requests' => q1($conn, 'SELECT COUNT(*) FROM sale_refund_requests WHERE branch = ' . e($conn, $BR)),
    'sale_refund_request_lines' => q1($conn, 'SELECT COUNT(*) FROM sale_refund_request_lines WHERE request_id = ' . (int)$rq['request_id']),
    'sale_refund_audit' => q1($conn, 'SELECT COUNT(*) FROM sale_refund_audit WHERE refund_number = ' . e($conn, $refNo)),
    'zimra_receipts' => q1($conn, "SELECT COUNT(*) FROM zimra_receipts WHERE branch = " . e($conn, $BR) . " AND source_ref IN ($inA)"),
    'customer_account_ledger' => q1($conn, 'SELECT COUNT(*) FROM customer_account_ledger WHERE customer_account_id = ' . $acct['A']),
    'loyalty_ledger' => q1($conn, 'SELECT COUNT(*) FROM loyalty_ledger WHERE company_name = ' . e($conn, $CO) . ' AND reference_id IN (' . $inA . ',' . e($conn, $inv2) . ',' . e($conn, $refNo) . ')'),
];
$bad = array_filter($left, static fn ($n) => (int)$n !== 0);
ok(!$bad, 'nothing left for ' . $CO . ($bad ? ': ' . json_encode($bad) : ' in ' . implode(', ', array_keys($left))));
ok(psSaleLedgerBalance($conn, $p0, $BR) == $stock0[$p0] && psSaleLedgerBalance($conn, $p1, $BR) == $stock0[$p1], 'stock is back to what it was before the sales');
ok(q1($conn, "SELECT status FROM quotations WHERE id = $quoteId") === 'OPEN', 'quotation converted into a cleared sale is OPEN again');
ok((int)q1($conn, 'SELECT COUNT(*) FROM mobile_sale_map WHERE invoice_number = ' . e($conn, $inv1)) === 1, 'sync map kept (a resent sale is not created again)');
ok((int)q1($conn, "SELECT COUNT(*) FROM zimra_fiscal_days WHERE id = $dayId") === 1, 'ZIMRA fiscal day kept');

// ---------- the other company is untouched ----------
ok((int)q1($conn, "SELECT COUNT(*) FROM online_sales_ref WHERE id = $otherShared") === 1, 'other company\'s sale with the same invoice number kept');
ok((int)q1($conn, 'SELECT COUNT(*) FROM sale_payments WHERE invoice_number = ' . e($conn, $inv2)) === 1, 'payments of the shared invoice number kept');
ok((int)q1($conn, 'SELECT COUNT(*) FROM customer_account_ledger WHERE customer_account_id = ' . $acct['B']) === 1
    && (int)q1($conn, 'SELECT COUNT(*) FROM loyalty_ledger WHERE company_name = ' . e($conn, $OTHER) . ' AND reference_id = ' . e($conn, $inv2)) === 1,
    'other company\'s account and loyalty entries with the same invoice number kept');
$otherAfter = [
    'ref' => (int)q1($conn, 'SELECT COUNT(*) FROM online_sales_ref WHERE branch <> ' . e($conn, $BR)) - 1,
    'lines' => (int)q1($conn, 'SELECT COUNT(*) FROM online_sales WHERE branch <> ' . e($conn, $BR)),
    'stock' => (int)q1($conn, 'SELECT COUNT(*) FROM stock_movements WHERE branch <> ' . e($conn, $BR)),
    'cash' => (int)q1($conn, 'SELECT COUNT(*) FROM cash_movements WHERE branch <> ' . e($conn, $BR)),
    'refunds' => (int)q1($conn, 'SELECT COUNT(*) FROM sale_refund_requests WHERE branch <> ' . e($conn, $BR)),
    'pay' => (int)q1($conn, 'SELECT COUNT(*) FROM sale_payments'),
];
$otherAfter['pay'] -= 1; // sale 2's payment (shared number) is the only one of the new ones left
ok($otherAfter === $otherBefore, 'other branches\' sales, lines, stock, cash, refunds, payments unchanged ' . json_encode([$otherBefore, $otherAfter]));

// ---------- audit ----------
ok((int)q1($conn, "SELECT COUNT(*) FROM security_audit WHERE action_code = 'SALES_CLEAR'") === $auditBefore + 1, 'security audit entry written');
$pa = json_decode((string)q1($conn, "SELECT detail_json FROM platform_audit WHERE action_code = 'SALES_CLEAR' AND company_name = " . e($conn, $CO) . ' ORDER BY id DESC LIMIT 1'), true);
ok(is_array($pa) && (int)($pa['counts']['online_sales_ref'] ?? 0) === 3 && (int)($pa['older_than_7_days'] ?? -1) === 1, 'company activity log entry with counts');
$again = psSaleClearRun($conn, $CO, ['phrase' => psSaleClearPhrase($CO)]);
ok(empty($again['ok']) && strpos($again['error'], 'no sales') !== false, 'second clear: nothing to clear');

// ---------- tidy ----------
x($conn, "DELETE FROM online_sales_ref WHERE id = $otherShared");
x($conn, 'DELETE FROM sale_payments WHERE invoice_number = ' . e($conn, $inv2));
x($conn, 'DELETE FROM customer_account_ledger WHERE customer_account_id IN (' . $acct['A'] . ',' . $acct['B'] . ')');
x($conn, 'DELETE FROM customer_accounts WHERE id IN (' . $acct['A'] . ',' . $acct['B'] . ')');
x($conn, 'DELETE FROM loyalty_ledger WHERE reference_id = ' . e($conn, $inv2));
x($conn, "DELETE FROM customer_master WHERE id = $cmB");
x($conn, "DELETE FROM quotations WHERE id = $quoteId");
x($conn, "DELETE FROM zimra_fiscal_days WHERE id = $dayId");
x($conn, "UPDATE sessions SET status = 'CLOSED' WHERE cashier_email = " . e($conn, $TILL) . " AND status = 'OPEN'");
echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
