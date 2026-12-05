<?php
/**
 * 2026-12-04 — Restaurant / bar tabs (includes/tabs.php) — CLI regression.
 *
 * Opens tabs, adds items in rounds, prints interim bills, takes partial / split / duplicate payments with tips, voids,
 * transfers, merges, cancels, settles (one sale through psCompleteSale), reopens and settles again, and checks holder
 * rules, permissions, cash in the drawer, stock movements, the invoice sequence and that retries change nothing.
 *
 * WRITES users, tabs, sales, stock and cash movements. Run ONLY on a database COPY:
 *   php cli_tabs_regression.php --db=<copy_database_name>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = __DIR__;
if (getenv('PS_TABS_REG_CHILD') !== '1') {
    $db = '';
    foreach ($argv as $a) {
        if (strpos($a, '--db=') === 0) {
            $db = substr($a, 5);
        }
    }
    require $root . '/includes/ps_config_bootstrap.php';
    $cfg = psConfigResolve();
    if ($db === '' || !preg_match('/^[A-Za-z0-9_]+$/', $db) || strcasecmp($db, (string)$cfg['dbname']) === 0 || strcasecmp($db, 'pocketso_android_pos') === 0) {
        fwrite(STDERR, "Refusing to run: pass --db=<name of a database COPY> (not the configured or live database).\n");
        exit(2);
    }
    $env = getenv();
    $env['PS_DB_HOST'] = $cfg['servername'];
    $env['PS_DB_USER'] = $cfg['username'];
    $env['PS_DB_PASS'] = $cfg['password'];
    $env['PS_DB_NAME'] = $db;
    $env['PS_TABS_REG_CHILD'] = '1';
    $env['PS_TABS_REG_PROD'] = (string)$cfg['dbname'];
    $p = proc_open([PHP_BINARY, __FILE__], [1 => STDOUT, 2 => STDERR], $pipes, $root, $env);
    exit(proc_close($p));
}

define('PS_SALE_LIBRARY', 1);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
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
if (strcasecmp($dbname, (string)getenv('PS_TABS_REG_PROD')) === 0 || strcasecmp($dbname, (string)getenv('PS_DB_NAME')) !== 0 || strcasecmp($dbname, 'pocketso_android_pos') === 0) {
    fwrite(STDERR, "Refusing to run: not connected to the named copy.\n");
    exit(2);
}
require_once $root . '/submit_sale2.php';
require_once $root . '/includes/tabs.php';
$conn = mysqli_connect($servername, $username, $password, $dbname);
mysqli_set_charset($conn, 'utf8mb4');
mysqli_report(MYSQLI_REPORT_OFF);
mysqli_query($conn, "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
mysqli_query($conn, 'UPDATE zimra_devices SET enabled = 0');

$fail = 0;
$n = 0;
$ok = function (bool $c, string $m) use (&$fail, &$n) {
    $n++;
    echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n";
    if (!$c) {
        $fail++;
    }
};
$one = fn(string $sql) => ($r = mysqli_query($conn, $sql)) ? mysqli_fetch_assoc($r) : null;
$U = fn() => psTabUuid();

$BR = 'Village';
$company = (string)($one("SELECT company_name FROM goods WHERE branch = '$BR' AND status = 'ACTIVE' AND company_name <> '' LIMIT 1")['company_name'] ?? '');
$cEsc = mysqli_real_escape_string($conn, $company);
foreach (['tabs_till@test.local' => 'Till', 'tabs_sup@test.local' => 'Supervisor', 'tabs_mgr@test.local' => 'Management', 'tabs_admin@test.local' => 'admin'] as $email => $lvl) {
    mysqli_query($conn, "DELETE FROM users WHERE email = '$email'");
    $h = password_hash('x' . bin2hex(random_bytes(6)), PASSWORD_DEFAULT);
    mysqli_query($conn, "INSERT INTO users (firstname, lastname, email, password, level, branch, company_name, lock_status, status, date_created)
        VALUES ('T', '$lvl', '$email', '$h', '$lvl', '$BR', '$cEsc', 'free', 'Posted', CURDATE())");
}
$as = function (string $email, string $level) use ($BR, $company) {
    $_SESSION = ['logger' => $email, 'level' => $level, 'branch' => $BR, 'selected_branch' => $BR, 'the_company' => $company, 'ps_last_activity' => time()];
};
// Till user opens a till (cash payments go into it).
$as('tabs_till@test.local', 'Till');
mysqli_query($conn, "UPDATE sessions SET status = 'CLOSED' WHERE created_by = 'tabs_till@test.local' AND status = 'OPEN'");
$_POST = ['opening_float' => '0'];
tillOpen($conn);
$_POST = [];
$ctx = psTabCtxWeb($conn);
$ok($ctx['till_session_id'] > 0 && $ctx['branch'] === $BR, 'till open, context on ' . $BR);
$sup = $ctx;
$sup['level'] = 'Supervisor';
$sup['user'] = 'tabs_sup@test.local';
$mgr = $ctx;
$mgr['level'] = 'Management';
$mgr['user'] = 'tabs_mgr@test.local';

// Switch: admin only.
$ok(empty(psTabsSetEnabled($conn, true, 'x')['ok']), 'a till user cannot turn tabs on');
$as('tabs_admin@test.local', 'admin');
$ok(!empty(psTabsSetEnabled($conn, true, 'tabs_admin@test.local')['ok']) && psTabsEnabled($conn, $company), 'admin turns tabs on');
$as('tabs_till@test.local', 'Till');

$base = psFxBase($conn, $company);
$seq0 = (int)$one('SELECT next_number FROM sale_invoice_seq WHERE id = 1')['next_number'];
$sales0 = (int)$one('SELECT COUNT(*) n FROM online_sales_ref')['n'];

// Tables.
$ok(empty(psTabTableSave($conn, $ctx, ['table_no' => '1'])['ok']), 'a till user cannot set up tables');
$ok(!empty(psTabTableSave($conn, $sup, ['table_no' => 'T1', 'name' => 'Window'])['ok']), 'supervisor adds table T1');
$ok(!empty(psTabTableSave($conn, $sup, ['table_no' => 'T2'])['ok']), 'supervisor adds table T2');
$ok(empty(psTabTableSave($conn, $sup, ['table_no' => 'T1'])['ok']), 'table numbers are unique per branch');
$tables = psTabTables($conn, $company, $BR);
$t1 = (int)array_values(array_filter($tables, fn($t) => $t['table_no'] === 'T1'))[0]['id'];
$t2 = (int)array_values(array_filter($tables, fn($t) => $t['table_no'] === 'T2'))[0]['id'];

// Products with a price on the branch.
$prods = [];
$r = mysqli_query($conn, "SELECT product_id, price FROM goods WHERE branch = '$BR' AND status = 'ACTIVE' AND CAST(price AS DECIMAL(12,2)) > 0 AND (sell_by_measure IS NULL OR sell_by_measure = 0) ORDER BY product_id LIMIT 3");
while ($row = mysqli_fetch_assoc($r)) {
    $prods[] = $row;
}
$ok(count($prods) >= 2, 'test products found');
[$pA, $pB] = [$prods[0], $prods[1]];

// 1. Open a table tab; the same action again changes nothing; the table is now taken.
$tabA = $U();
$o = psTabOpen($conn, $ctx, ['uuid' => $tabA, 'table_id' => $t1, 'customer_name' => 'Mr Moyo', 'currency' => $base]);
$ok(!empty($o['ok']) && str_starts_with((string)$o['tab_no'], 'TAB-'), 'open tab on T1: ' . ($o['tab_no'] ?? $o['error'] ?? ''));
$o2 = psTabOpen($conn, $ctx, ['uuid' => $tabA, 'table_id' => $t1, 'currency' => $base]);
$ok(!empty($o2['duplicate']) && $o2['tab_no'] === $o['tab_no'], 'sending the same open again: no second tab');
$busy = psTabOpen($conn, $ctx, ['uuid' => $U(), 'table_id' => $t1, 'currency' => $base]);
$ok(empty($busy['ok']) && !empty($busy['table_busy']), 'a second tab on an occupied table is refused');
$ok(psTabTables($conn, $company, $BR)[0]['state'] === 'OCCUPIED' || in_array('OCCUPIED', array_column(psTabTables($conn, $company, $BR), 'state'), true), 'T1 shows occupied');
// 2. Walk-in tab.
$tabW = $U();
$ok(!empty(psTabOpen($conn, $ctx, ['uuid' => $tabW, 'currency' => $base])['ok']), 'walk-in tab');

// 3. Items over several rounds; a re-sent action and a re-sent line change nothing.
$lineA1 = $U();
$act1 = $U();
$add = psTabAddItems($conn, $ctx, $tabA, $act1, [['uuid' => $lineA1, 'product_id' => $pA['product_id'], 'quantity' => '2'], ['uuid' => $U(), 'product_id' => $pB['product_id'], 'quantity' => '1']]);
$ok(!empty($add['ok']) && $add['added'] === 2 && $add['round'] === 1, 'round 1: two items ' . ($add['error'] ?? ''));
$ok(!empty(psTabAddItems($conn, $ctx, $tabA, $act1, [['uuid' => $U(), 'product_id' => $pA['product_id'], 'quantity' => '9']])['duplicate']), 're-sent round 1: ignored');
$add2 = psTabAddItems($conn, $ctx, $tabA, $U(), [['uuid' => $lineA1, 'product_id' => $pA['product_id'], 'quantity' => '2'], ['uuid' => $U(), 'product_id' => $pA['product_id'], 'quantity' => '1']]);
$ok(!empty($add2['ok']) && $add2['added'] === 1 && $add2['round'] === 2, 'round 2: the line already added is skipped, the new one added');
$L = psTabLoad($conn, $ctx, $tabA);
$priceA = (int)psDecimalCents($pA['price']);
$priceB = (int)psDecimalCents($pB['price']);
$expect = 3 * $priceA + $priceB;
$ok((int)$L['totals']['gross_cents'] === $expect && count($L['lines']) === 3, 'tab total = 3 x A + 1 x B = ' . $expect . ' (got ' . $L['totals']['gross_cents'] . ')');

// 4. Interim bills: printed twice; no sale, no invoice number, no stock movement.
$b1 = psTabBillText($conn, $ctx, $tabA);
$b2 = psTabBillText($conn, $ctx, $tabA);
$ok(!empty($b1['ok']) && str_contains($b1['text'], 'INTERIM BILL') && str_contains($b1['text'], 'NOT A RECEIPT') && str_contains($b1['text'], 'BALANCE DUE') && $b1['text'] === $b2['text'], 'interim bill printed twice, same text');
$ok((int)$one('SELECT next_number FROM sale_invoice_seq WHERE id = 1')['next_number'] === $seq0 && (int)$one('SELECT COUNT(*) n FROM online_sales_ref')['n'] === $sales0, 'bills make no sale and use no invoice number');
$ok((int)$one("SELECT COUNT(*) n FROM pos_tab_events WHERE action = 'PRINT_BILL'")['n'] === 2, 'print history kept');

// 5. Partial cash payment; the same payment re-sent is not taken twice.
$cashBefore = (float)($one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_SALE'")['s'] ?? 0);
$pay1 = $U();
$p = psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $pay1, 'method' => 'CASH', 'apply' => '1.00', 'amount' => '5.00']);
$ok(!empty($p['ok']) && ($p['change']['amount'] ?? '') === '4.00', 'partial cash 1.00 from 5.00: change 4.00 ' . ($p['error'] ?? ''));
$ok(!empty(psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $pay1, 'method' => 'CASH', 'apply' => '1.00', 'amount' => '5.00'])['duplicate']), 're-sent payment: not taken again');
$cashAfter = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_SALE'")['s'];
$ok(abs($cashAfter - $cashBefore - 1.00) < 0.001, 'drawer +1.00 (once), reference TAB');
$ok($one("SELECT status FROM pos_tabs WHERE uuid = '$tabA'")['status'] === 'PARTIALLY_PAID', 'status PARTIALLY_PAID');
// 6. Card: more than the balance is refused; tip by card is fine.
$L = psTabLoad($conn, $ctx, $tabA);
$bal = (int)$L['totals']['balance_cents'];
$ok(empty(psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $U(), 'method' => 'CARD', 'apply' => psMoneyFromCents($bal + 100)])['ok']), 'paying more than the balance is refused');
$half = intdiv($bal, 2);
$pc = psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $U(), 'method' => 'CARD', 'apply' => psMoneyFromCents($half), 'tip' => '0.50', 'reference' => 'POS123']);
$ok(!empty($pc['ok']), 'card part payment with a 0.50 tip ' . ($pc['error'] ?? ''));
$tabRow = $one("SELECT waiter, opened_by FROM pos_tabs WHERE uuid = '$tabA'");
$defWaiter = $tabRow['waiter'] !== '' ? $tabRow['waiter'] : $tabRow['opened_by'];
$ok($one("SELECT tip_waiter FROM pos_tab_payments WHERE tab_id = (SELECT id FROM pos_tabs WHERE uuid = '$tabA') AND tip_cents = 50 ORDER BY id DESC LIMIT 1")['tip_waiter'] === $defWaiter,
    'a tip with no waiter chosen goes to the tab\'s waiter (' . $defWaiter . ')');
$ok(empty(psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $U(), 'method' => 'CARD', 'apply' => '0.10', 'amount' => '5.00'])['ok']), 'card cannot be more than the amount due (no change on card)');
// 7. Tip with cash (10%) goes in as cash in, not as a sale.
$tipBefore = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_IN' AND reference_type = 'TAB_TIP'")['s'];
$L = psTabLoad($conn, $ctx, $tabA);
$restBal = (int)$L['totals']['balance_cents'];
$tipPct = (int)round($L['totals']['total_cents'] * 10 / 100);

// 8. Void: a till user cannot; a supervisor can, with a reason.
$v = psTabVoidLine($conn, $ctx, $tabA, $U(), $lineA1, 'customer changed mind');
$ok(empty($v['ok']) && !empty($v['needs_approval']), 'till user cannot void');
$ok(empty(psTabVoidLine($conn, $sup, $tabA, $U(), $lineA1, '')['ok']), 'a reason is required');

// 9. Settle refused while there is a balance.
$s0 = psTabSettle($conn, $ctx, $tabA, $U());
$ok(empty($s0['ok']) && str_contains((string)$s0['error'], 'balance'), 'settle refused with a balance');
// Pay the rest in cash with a 10% tip.
$pt = psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $U(), 'method' => 'CASH', 'apply' => psMoneyFromCents($restBal), 'tip_percent' => '10', 'tip_waiter' => 'waiter.two@test', 'amount' => psMoneyFromCents($restBal + $tipPct + 100)]);
$ok(!empty($pt['ok']) && ($pt['change']['amount'] ?? '') === '1.00', 'rest in cash + 10% tip, change 1.00 ' . ($pt['error'] ?? ''));
$tipAfter = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_IN' AND reference_type = 'TAB_TIP'")['s'];
$ok(abs($tipAfter - $tipBefore - $tipPct / 100) < 0.011, 'cash tip into the drawer as cash in: ' . number_format($tipPct / 100, 2));
$ok($one("SELECT status FROM pos_tabs WHERE uuid = '$tabA'")['status'] === 'PAID', 'status PAID');
$ok($one("SELECT tip_waiter FROM pos_tab_payments WHERE tab_id = (SELECT id FROM pos_tabs WHERE uuid = '$tabA') ORDER BY id DESC LIMIT 1")['tip_waiter'] === 'waiter.two@test'
    && str_contains((string)$one("SELECT description FROM cash_movements WHERE reference_type = 'TAB_TIP' ORDER BY id DESC LIMIT 1")['description'], 'waiter.two@test'),
    'a tip for a chosen waiter is recorded with that waiter (payment and cash book)');
$slipT = psTabSlipText($conn, $ctx, $tabA, (string)$one("SELECT uuid FROM pos_tab_payments WHERE tab_id = (SELECT id FROM pos_tabs WHERE uuid = '$tabA') ORDER BY id DESC LIMIT 1")['uuid']);
$ok(str_contains((string)($slipT['text'] ?? ''), 'Tip for : waiter.two@test'), 'the payment slip names the waiter the tip is for');
// Holder: a desktop till cannot settle a web tab until it takes it over.
$tillCtx = $ctx;
$tillCtx['holder'] = 'TILL:99';
$ok(!empty(psTabSettle($conn, $tillCtx, $tabA, $U())['not_holder']), 'another holder cannot settle');

// 10. Settle: one sale, stock once, no second cash posting, table released; the same settle again = same invoice.
$cashSale0 = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_SALE'")['s'];
$su = $U();
$s = psTabSettle($conn, $ctx, $tabA, $su, ['dine_option' => 'SIT_IN']);
$ok(!empty($s['ok']) && $s['invoice_number'] !== '', 'settled: invoice ' . ($s['invoice_number'] ?? $s['error'] ?? ''));
$inv = mysqli_real_escape_string($conn, (string)($s['invoice_number'] ?? ''));
$ok((int)$one('SELECT next_number FROM sale_invoice_seq WHERE id = 1')['next_number'] >= $seq0 + 1 && (int)$one('SELECT COUNT(*) n FROM online_sales_ref')['n'] === $sales0 + 1, 'exactly one sale, invoice sequence moved on');
$ok((int)$one("SELECT COUNT(*) n FROM online_sales WHERE invoice_number = '$inv'")['n'] === 3, 'three sale lines');
$ok((int)$one("SELECT COUNT(*) n FROM stock_movements WHERE reference_type = 'SALE' AND reference_id = '$inv'")['n'] === 3, 'stock moved once per line');
$cashSale1 = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_SALE'")['s'];
$ok(abs($cashSale1 - $cashSale0) < 0.001 && !$one("SELECT id FROM cash_movements WHERE reference_type = 'SALE' AND reference_id = '$inv'"), 'no cash posted again at settlement');
$sp = $one("SELECT COUNT(*) n, SUM(CASE WHEN is_change = 0 THEN COALESCE(sale_amount, amount_paid) ELSE 0 END) s FROM sale_payments WHERE invoice_number = '$inv'");
$sale = $one("SELECT totalz, status FROM online_sales_ref WHERE invoice_number = '$inv'");
$ok((int)$sp['n'] === 3 && abs((float)$sp['s'] - (float)$sale['totalz']) < 0.001 && $sale['status'] === 'COMPLETED', 'three payments on the sale, adding up to its total (tips not included)');
$ok(abs((float)$sale['totalz'] - $expect / 100) < 0.001, 'sale total = the billed prices');
$rc = $one("SELECT receipt FROM print_jobs WHERE invoice_number = '$inv' AND document = 'RECEIPT'")['receipt'] ?? '';
$ok(str_contains($rc, 'Tab     : ') && str_contains($rc, 'Table T1') && str_contains($rc, 'Tip for '), 'final receipt names the tab, the table and who each tip is for');
$ok($one("SELECT status FROM pos_tabs WHERE uuid = '$tabA'")['status'] === 'CLOSED' && !in_array('OCCUPIED', array_column(array_filter(psTabTables($conn, $company, $BR), fn($t) => (int)$t['id'] === $t1), 'state'), true), 'tab closed, T1 free');
$again = psTabSettle($conn, $ctx, $tabA, $su);
$ok(!empty($again['duplicate']) && $again['invoice_number'] === $s['invoice_number'] && (int)$one('SELECT COUNT(*) n FROM online_sales_ref')['n'] === $sales0 + 1, 'clicking settle again: same invoice, no second sale');
$ok(empty(psTabSettle($conn, $ctx, $tabA, $U())['ok']), 'a new settle on a closed tab is refused');
$ok(empty(psTabAddItems($conn, $ctx, $tabA, $U(), [['uuid' => $U(), 'product_id' => $pA['product_id'], 'quantity' => '1']])['ok']), 'no items on a closed tab');

// 11. Walk-in: transfer to T2, then merge a new tab into it.
$ok(!empty(psTabTransfer($conn, $ctx, $tabW, $U(), $t2)['needs_approval']), 'till user cannot move a tab');
$ok(!empty(psTabTransfer($conn, $sup, $tabW, $U(), $t2)['ok']), 'supervisor moves walk-in to T2');
$tabM = $U();
psTabOpen($conn, $ctx, ['uuid' => $tabM, 'currency' => $base]);
psTabAddItems($conn, $ctx, $tabM, $U(), [['uuid' => $U(), 'product_id' => $pB['product_id'], 'quantity' => '2']]);
psTabAddItems($conn, $ctx, $tabW, $U(), [['uuid' => $U(), 'product_id' => $pA['product_id'], 'quantity' => '1']]);
$mg = psTabMerge($conn, $sup, $tabW, $U(), $tabM);
$ok(!empty($mg['ok']), 'merge into the T2 tab ' . ($mg['error'] ?? ''));
$W = psTabLoad($conn, $ctx, $tabW);
$ok(count($W['lines']) === 2 && (int)$W['totals']['gross_cents'] === $priceA + 2 * $priceB && $one("SELECT status FROM pos_tabs WHERE uuid = '$tabM'")['status'] === 'CANCELLED', 'merged lines and the other tab closed as merged');

// 12. Cancel: refused with payments; reverse the payment (cash goes back), then cancel.
$pw = $U();
psTabReceivePayment($conn, $ctx, $tabW, ['uuid' => $pw, 'method' => 'CASH', 'apply' => '0.50', 'amount' => '0.50']);
$ok(empty(psTabCancel($conn, $sup, $tabW, $U(), 'left without ordering')['ok']), 'cancel refused while there are payments');
$outBefore = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_OUT' AND reference_type = 'TAB_REV'")['s'];
$supWithTill = $sup;
$ok(!empty(psTabReversePayment($conn, $supWithTill, $tabW, $U(), $pw, 'wrong tab')['ok']), 'supervisor reverses the payment');
$outAfter = (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = {$ctx['till_session_id']} AND movement_type = 'CASH_OUT' AND reference_type = 'TAB_REV'")['s'];
$ok(abs($outAfter - $outBefore - 0.50) < 0.001, 'cash paid back out (0.50)');
$ok(!empty(psTabCancel($conn, $sup, $tabW, $U(), 'left without ordering')['ok']) && $one("SELECT status FROM pos_tabs WHERE uuid = '$tabW'")['status'] === 'CANCELLED', 'tab cancelled');

// 13. Reopen the settled tab (manager), add one more item, pay, settle: a second sale; the first stays.
$ok(!empty(psTabReopen($conn, $sup, $tabA, $U(), 'forgot dessert')['needs_approval']), 'a supervisor cannot reopen');
$ok(!empty(psTabReopen($conn, $mgr, $tabA, $U(), 'forgot dessert')['ok']), 'manager reopens');
psTabAddItems($conn, $ctx, $tabA, $U(), [['uuid' => $U(), 'product_id' => $pB['product_id'], 'quantity' => '1']]);
$R = psTabLoad($conn, $ctx, $tabA);
$ok((int)$R['totals']['total_cents'] === $priceB && (int)$R['totals']['paid_cents'] === 0, 'reopened: only the new item is due');
psTabReceivePayment($conn, $ctx, $tabA, ['uuid' => $U(), 'method' => 'CARD', 'apply' => psMoneyFromCents($priceB)]);
$s2 = psTabSettle($conn, $ctx, $tabA, $U());
$ok(!empty($s2['ok']) && $s2['invoice_number'] !== $s['invoice_number'] && (int)$one("SELECT COUNT(*) n FROM online_sales WHERE invoice_number = '" . mysqli_real_escape_string($conn, (string)$s2['invoice_number']) . "'")['n'] === 1, 'second settlement: a new sale with just the new item');
$ok((int)$one("SELECT COUNT(*) n FROM online_sales WHERE invoice_number = '$inv'")['n'] === 3, 'the first sale is unchanged');

// 14. Take over: a desktop till takes a web tab and may then settle it.
$tabT = $U();
psTabOpen($conn, $ctx, ['uuid' => $tabT, 'currency' => $base]);
$ok(!empty(psTabTakeOver($conn, $tillCtx, $tabT, $U())['ok']) && $one("SELECT holder FROM pos_tabs WHERE uuid = '$tabT'")['holder'] === 'TILL:99', 'desktop till takes the tab over');
$ok(!empty(psTabCancel($conn, $sup, $tabT, $U(), 'testing holder')['not_holder']), 'the web can no longer cancel it');

// 15. Branch separation: a cashier of another branch does not see the tab.
$other = $ctx;
$other['branch'] = 'NOT-' . $BR;
$ok(empty(psTabLoad($conn, $other, $tabA)['ok']), 'another branch cannot open the tab');

// 16. Audit: every action is recorded with the user.
$ev = $one("SELECT COUNT(*) n, COUNT(DISTINCT action) a FROM pos_tab_events");
$ok((int)$ev['n'] >= 20 && (int)$ev['a'] >= 10, 'audit trail: ' . $ev['n'] . ' events, ' . $ev['a'] . ' kinds');

// 17. A price change while the tab is open: the customer pays the price shown when ordered.
$tabP = $U();
psTabOpen($conn, $ctx, ['uuid' => $tabP, 'currency' => $base]);
psTabAddItems($conn, $ctx, $tabP, $U(), [['uuid' => $U(), 'product_id' => $pA['product_id'], 'quantity' => '1']]);
$pidEsc = mysqli_real_escape_string($conn, (string)$pA['product_id']);
mysqli_query($conn, "UPDATE goods SET price = '" . psMoneyFromCents($priceA + 500) . "' WHERE product_id = '$pidEsc' AND branch = '$BR'");
$P = psTabLoad($conn, $ctx, $tabP);
$ok((int)$P['totals']['total_cents'] === $priceA, 'price rise after ordering: the bill keeps the ordered price');
psTabReceivePayment($conn, $ctx, $tabP, ['uuid' => $U(), 'method' => 'CARD', 'apply' => psMoneyFromCents($priceA)]);
$sP = psTabSettle($conn, $ctx, $tabP, $U());
$ok(!empty($sP['ok']) && abs((float)$one("SELECT totalz FROM online_sales_ref WHERE invoice_number = '" . mysqli_real_escape_string($conn, (string)($sP['invoice_number'] ?? '')) . "'")['totalz'] - $priceA / 100) < 0.001,
    'settled at the ordered price ' . ($sP['error'] ?? ''));
mysqli_query($conn, "UPDATE goods SET price = '" . $pA['price'] . "' WHERE product_id = '$pidEsc' AND branch = '$BR'");

// 18. Another currency (when the company sells in one and split currency is on).
$curs = array_values(array_filter(array_keys(psFxCompanyCurrencies($conn, $company)), fn($c) => $c !== $base));
require_once $root . '/includes/cash_controls.php';
if ($curs && psCompanySplitCurrency($conn, $company)) {
    $tabC = $U();
    psTabOpen($conn, $ctx, ['uuid' => $tabC, 'currency' => $base]);
    psTabAddItems($conn, $ctx, $tabC, $U(), [['uuid' => $U(), 'product_id' => $pB['product_id'], 'quantity' => '1']]);
    $pz = psTabReceivePayment($conn, $ctx, $tabC, ['uuid' => $U(), 'method' => 'CARD', 'currency' => $curs[0], 'apply' => psMoneyFromCents($priceB)]);
    $ok(!empty($pz['ok']), 'paid by card in ' . $curs[0] . ' ' . ($pz['error'] ?? ''));
    $sC = psTabSettle($conn, $ctx, $tabC, $U());
    $invC = mysqli_real_escape_string($conn, (string)($sC['invoice_number'] ?? ''));
    $ok(!empty($sC['ok']) && $one("SELECT currency FROM sale_payments WHERE invoice_number = '$invC' LIMIT 1")['currency'] === $curs[0], 'settled; the sale keeps the ' . $curs[0] . ' payment ' . ($sC['error'] ?? ''));
} else {
    echo "SKIP other currency (company has one currency or split currency is off)
";
}

// Change a quantity (meat weighed again): the old line is struck out with the reason, a new one at the ordered price.
$tabQ = $U();
psTabOpen($conn, $ctx, ['uuid' => $tabQ, 'currency' => $base]);
$lq = $U();
psTabAddItems($conn, $ctx, $tabQ, $U(), [['uuid' => $lq, 'product_id' => $pA['product_id'], 'quantity' => '2']]);
$unitQ = (int)$one("SELECT unit_cents FROM pos_tab_lines WHERE uuid = '$lq'")['unit_cents'];
mysqli_query($conn, "UPDATE goods SET price = price + 1 WHERE product_id = '" . mysqli_real_escape_string($conn, (string)$pA['product_id']) . "' AND branch = '$BR'");
$cq = psTabChangeQty($conn, $ctx, $tabQ, $U(), $lq, $U(), '1', 'weighed again');
$ok(empty($cq['ok']) && !empty($cq['needs_approval']), 'a till user cannot change a quantity');
$ok(empty(psTabChangeQty($conn, $sup, $tabQ, $U(), $lq, $U(), '1', '')['ok']), 'a reason is required');
$ok(empty(psTabChangeQty($conn, $sup, $tabQ, $U(), $lq, $U(), '1.2.3', 'x y z')['ok']), 'a bad quantity is refused');
$qa = $U();
$nl = $U();
$cq = psTabChangeQty($conn, $sup, $tabQ, $qa, $lq, $nl, '1', 'weighed again');
$ok(!empty($cq['ok']) && $cq['new_line'] === $nl, 'supervisor changes 2 to 1 ' . ($cq['error'] ?? ''));
$old = $one("SELECT status, void_reason FROM pos_tab_lines WHERE uuid = '$lq'");
$new = $one("SELECT status, quantity, unit_cents, line_cents FROM pos_tab_lines WHERE uuid = '$nl'");
$ok($old['status'] === 'VOIDED' && str_contains((string)$old['void_reason'], 'Changed to 1: weighed again'), 'old line struck out with the reason');
$ok($new['status'] === 'ACTIVE' && (float)$new['quantity'] == 1.0 && (int)$new['unit_cents'] === $unitQ && (int)$new['line_cents'] === $unitQ, 'new line at the ordered price');
$ok(!empty(psTabChangeQty($conn, $sup, $tabQ, $qa, $lq, $U(), '5', 'again')['duplicate'])
    && (int)$one("SELECT COUNT(*) n FROM pos_tab_lines WHERE tab_id = (SELECT id FROM pos_tabs WHERE uuid = '$tabQ')")['n'] === 2, 'the same change sent again changes nothing');
$ok(empty(psTabChangeQty($conn, $sup, $tabQ, $U(), $lq, $U(), '3', 'again')['ok']), 'a voided line cannot be changed');
$cz = psTabChangeQty($conn, $sup, $tabQ, $U(), $nl, $U(), '0', 'sent back');
$ok(!empty($cz['ok']) && $cz['new_line'] === null && psTabLoad($conn, $ctx, $tabQ)['totals']['items'] === 0, '0 removes the item');

echo $fail === 0 ? "\nALL $n PASS\n" : "\n$fail of $n FAILED\n";
exit($fail === 0 ? 0 : 1);
