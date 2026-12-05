<?php
/**
 * 2026-12-05 — Restaurant tabs from a Windows till (offline-first sync) — CLI regression.
 *
 * Pushes tab events the way a till does (includes/desktop_sync.php psDtProcessEvent): open (with the till's own tab
 * number), add items at the till's prices, pay with a tip, push twice (nothing doubles), settle with the till's own
 * fiscal sale (no second cash posting), a web take-over before a till settles (goes to Sync Differences), a table
 * taken while the till was offline, and what the till downloads (seed).
 *
 * WRITES users, tills, tabs, sales and cash movements. Run ONLY on a database COPY:
 *   php cli_tabs_till_regression.php --db=<copy_database_name>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = __DIR__;
if (getenv('PS_TABS_TILL_CHILD') !== '1') {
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
    $env['PS_TABS_TILL_CHILD'] = '1';
    $env['PS_TABS_TILL_PROD'] = (string)$cfg['dbname'];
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
if (strcasecmp($dbname, (string)getenv('PS_TABS_TILL_PROD')) === 0 || strcasecmp($dbname, (string)getenv('PS_DB_NAME')) !== 0 || strcasecmp($dbname, 'pocketso_android_pos') === 0) {
    fwrite(STDERR, "Refusing to run: not connected to the named copy.\n");
    exit(2);
}
require_once $root . '/submit_sale2.php';
require_once $root . '/includes/tabs.php';
require_once $root . '/includes/security.php';
require_once $root . '/includes/stock_movement.php';
require_once $root . '/includes/desktop_sync.php';
$conn = mysqli_connect($servername, $username, $password, $dbname);
mysqli_set_charset($conn, 'utf8mb4');
mysqli_report(MYSQLI_REPORT_OFF);
mysqli_query($conn, "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
mysqli_query($conn, 'UPDATE zimra_devices SET enabled = 0');
psDtEnsureSchema($conn);
psTabsEnsureSchema($conn);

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
foreach (['tt_till@test.local' => 'Till', 'tt_admin@test.local' => 'admin'] as $email => $lvl) {
    mysqli_query($conn, "DELETE FROM users WHERE email = '$email'");
    $h = password_hash('x' . bin2hex(random_bytes(6)), PASSWORD_DEFAULT);
    mysqli_query($conn, "INSERT INTO users (firstname, lastname, email, password, level, branch, company_name, lock_status, status, date_created)
        VALUES ('Till', '$lvl', '$email', '$h', '$lvl', '$BR', '$cEsc', 'free', 'Posted', CURDATE())");
}
$_SESSION = ['logger' => 'tt_admin@test.local', 'level' => 'admin', 'branch' => $BR, 'selected_branch' => $BR, 'the_company' => $company, 'ps_last_activity' => time()];
psTabsSetEnabled($conn, true, 'tt_admin@test.local');
$adminCtx = psTabCtxWeb($conn);
psTabTableSave($conn, $adminCtx, ['table_no' => 'D1']);
psTabTableSave($conn, $adminCtx, ['table_no' => 'D2']);
$tbl = [];
foreach (psTabTables($conn, $company, $BR) as $t) {
    $tbl[$t['table_no']] = (int)$t['id'];
}
$ok(isset($tbl['D1'], $tbl['D2']), 'tables D1 and D2');

$tc = psDtTillCreate($conn, $company, $BR, 'Tabs test till', 'tt_admin@test.local');
$till = psDtTillById($conn, (int)($tc['id'] ?? 0), $company);
$ok($till !== null, 'a desktop till');
$prefix = (string)$till['invoice_prefix'];
$code = (string)$till['till_code'];
$push = fn(array $ev) => psDtProcessEvent($conn, $till, $ev);
$now = date('Y-m-d H:i:s');

$prod = $one("SELECT product_id, product, price FROM goods WHERE branch = '$BR' AND status = 'ACTIVE' AND CAST(price AS DECIMAL(12,2)) > 0
    AND (sell_by_measure IS NULL OR sell_by_measure = 0) AND product_id NOT IN (SELECT product_id FROM product_packs) ORDER BY product_id LIMIT 1")
    ?? $one("SELECT product_id, product, price FROM goods WHERE branch = '$BR' AND status = 'ACTIVE' AND CAST(price AS DECIMAL(12,2)) > 0 ORDER BY product_id LIMIT 1");
$pid = (string)$prod['product_id'];
$tillPrice = '3.25'; // what the till charged (its last sync), whatever the server price is now

// Session first: a payment waits for it.
$sess = $U();
$tabA = $U();
$r = $push(['type' => 'tab_open', 'client_uuid' => $tabA, 'tab_no' => $code . '-T0001', 'table_id' => $tbl['D1'], 'customer_name' => 'Till guest',
    'waiter' => 'tt_till@test.local', 'currency' => psFxBase($conn, $company), 'opened_at' => $now, 'by' => 'tt_till@test.local']);
$ok($r['status'] === 'ok', 'till opens a tab offline (synced) ' . ($r['error'] ?? ''));
$ok(($one("SELECT tab_no, holder FROM pos_tabs WHERE uuid = '$tabA'") ?? []) === ['tab_no' => $code . '-T0001', 'holder' => 'TILL:' . (int)$till['id']], 'the till\'s own tab number and holder are kept');
$ok($push(['type' => 'tab_open', 'client_uuid' => $tabA, 'by' => 'tt_till@test.local'])['status'] === 'duplicate', 'the same open pushed again = duplicate');

$l1 = $U();
$l2 = $U();
$add = $U();
$r = $push(['type' => 'tab_add', 'client_uuid' => $add, 'tab_uuid' => $tabA, 'by' => 'tt_till@test.local',
    'items' => [['uuid' => $l1, 'product_id' => $pid, 'quantity' => '2', 'unit_price' => $tillPrice], ['uuid' => $l2, 'product_id' => $pid, 'quantity' => '1', 'unit_price' => $tillPrice]]]);
$ok($r['status'] === 'ok', 'items added from the till ' . ($r['error'] ?? ''));
$ok((int)$one("SELECT SUM(line_cents) s FROM pos_tab_lines WHERE tab_id = (SELECT id FROM pos_tabs WHERE uuid = '$tabA')")['s'] === 975, 'the till\'s price is kept (3 x 3.25 = 9.75)');
$ok($push(['type' => 'tab_add', 'client_uuid' => $add, 'tab_uuid' => $tabA, 'items' => [], 'by' => 'tt_till@test.local'])['status'] === 'duplicate'
    && (int)$one("SELECT COUNT(*) n FROM pos_tab_lines WHERE tab_id = (SELECT id FROM pos_tabs WHERE uuid = '$tabA')")['n'] === 2, 'pushing the add again adds nothing');

$pay = $U();
$payEv = ['type' => 'tab_pay', 'client_uuid' => $pay, 'tab_uuid' => $tabA, 'session_uuid' => $sess, 'method' => 'CASH', 'currency' => psFxBase($conn, $company),
    'amount' => '11.00', 'apply' => '9.75', 'tip' => '1.00', 'tip_waiter' => 'tt_till@test.local', 'reference' => '', 'by' => 'tt_till@test.local'];
$ok($push($payEv)['status'] === 'retry', 'a payment waits for its till session');
$r = $push(['type' => 'session_open', 'client_uuid' => $sess, 'cashier_email' => 'tt_till@test.local', 'opening_float' => '0.00', 'opened_at' => $now]);
$ok($r['status'] === 'ok', 'session synced');
$sid = (int)$r['server_ref'];
$r = $push($payEv);
$ok($r['status'] === 'ok', 'cash payment with a tip synced ' . ($r['error'] ?? ''));
$cash = fn(string $type, string $ref) => (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = $sid AND movement_type = '$type' AND reference_type = '$ref'")['s'];
$ok(abs($cash('CASH_SALE', 'TAB') - 9.75) < 0.001 && abs($cash('CASH_IN', 'TAB_TIP') - 1.00) < 0.001, 'server drawer: 9.75 tab payment + 1.00 tip (change 0.25 kept out)');
$ok($push($payEv)['status'] === 'duplicate' && abs($cash('CASH_SALE', 'TAB') - 9.75) < 0.001, 'pushing the payment again posts nothing more');
$ok($one("SELECT tip_waiter FROM pos_tab_payments WHERE uuid = '$pay'")['tip_waiter'] === 'tt_till@test.local', 'the tip is for the waiter the till chose');

// The till's own fiscal sale for the tab, then the settle event.
$saleUuid = $U();
$settle = $U();
$settleEv = ['type' => 'tab_settle', 'client_uuid' => $settle, 'tab_uuid' => $tabA, 'sale_uuid' => $saleUuid, 'line_uuids' => [$l1, $l2], 'payment_uuids' => [$pay],
    'total' => '9.75', 'tips' => '1.00', 'by' => 'tt_till@test.local'];
$ok($push($settleEv)['status'] === 'retry', 'the settle waits for its sale');
$sales0 = (int)$one('SELECT COUNT(*) n FROM online_sales_ref')['n'];
$r = $push(['type' => 'sale', 'client_uuid' => $saleUuid, 'session_uuid' => $sess, 'till_invoice_number' => $prefix . '-000901', 'tab_uuid' => $tabA,
    'cashier_email' => 'tt_till@test.local', 'customer_name' => 'Cash Customer', 'sold_at' => $now, 'currency' => psFxBase($conn, $company), 'total' => '9.75', 'base_total' => '9.75',
    'lines' => [['product_id' => $pid, 'product' => $prod['product'], 'quantity' => '3', 'unit_price' => $tillPrice, 'revenue' => '9.75']],
    'payment' => ['method' => 'CASH', 'amount_paid' => '9.75', 'change' => '0.00', 'reference' => '']]);
$ok($r['status'] === 'ok' && !empty($r['invoice_number']), 'the till\'s tab sale synced: invoice ' . ($r['invoice_number'] ?? $r['error'] ?? ''));
$inv = (string)($r['invoice_number'] ?? '');
$ok((int)$one('SELECT COUNT(*) n FROM online_sales_ref')['n'] === $sales0 + 1, 'exactly one sale');
$ok(abs($cash('CASH_SALE', 'TAB') - 9.75) < 0.001 && (float)$one("SELECT COALESCE(SUM(amount),0) s FROM cash_movements WHERE till_session_id = $sid AND movement_type = 'CASH_SALE' AND reference_type <> 'TAB'")['s'] == 0,
    'the tab sale posts no cash again (it came in with the payment)');
$r = $push($settleEv);
$ok($r['status'] === 'ok', 'tab settled from the till ' . ($r['error'] ?? ''));
$ok($one("SELECT status FROM pos_tabs WHERE uuid = '$tabA'")['status'] === 'CLOSED' && $one("SELECT invoice_number FROM pos_tab_settlements WHERE settle_uuid = '$settle'")['invoice_number'] === $inv,
    'tab closed and linked to the sale');
$ok(psTabTables($conn, $company, $BR) && array_values(array_filter(psTabTables($conn, $company, $BR), fn($t) => $t['table_no'] === 'D1'))[0]['state'] === 'AVAILABLE', 'table D1 is free again');

// Web takes a till's tab over while the till is offline; the till's later settle goes to Sync Differences.
$tabB = $U();
$push(['type' => 'tab_open', 'client_uuid' => $tabB, 'tab_no' => $code . '-T0002', 'table_id' => $tbl['D2'], 'currency' => psFxBase($conn, $company), 'opened_at' => $now, 'by' => 'tt_till@test.local']);
$lb = $U();
$push(['type' => 'tab_add', 'client_uuid' => $U(), 'tab_uuid' => $tabB, 'items' => [['uuid' => $lb, 'product_id' => $pid, 'quantity' => '1', 'unit_price' => $tillPrice]], 'by' => 'tt_till@test.local']);
$ok(!empty(psTabTakeOver($conn, $adminCtx, $tabB, $U())['ok']), 'the web takes tab B over');
$saleB = $U();
$push(['type' => 'sale', 'client_uuid' => $saleB, 'session_uuid' => $sess, 'till_invoice_number' => $prefix . '-000902', 'tab_uuid' => $tabB,
    'cashier_email' => 'tt_till@test.local', 'customer_name' => 'Cash Customer', 'sold_at' => $now, 'currency' => psFxBase($conn, $company), 'total' => '3.25', 'base_total' => '3.25',
    'lines' => [['product_id' => $pid, 'product' => $prod['product'], 'quantity' => '1', 'unit_price' => $tillPrice, 'revenue' => '3.25']],
    'payment' => ['method' => 'CARD', 'amount_paid' => '3.25', 'change' => '0.00', 'reference' => 'X']]);
$r = $push(['type' => 'tab_settle', 'client_uuid' => $U(), 'tab_uuid' => $tabB, 'sale_uuid' => $saleB, 'line_uuids' => [$lb], 'payment_uuids' => [], 'total' => '3.25', 'tips' => '0', 'by' => 'tt_till@test.local']);
$ok($r['status'] === 'rejected' && str_contains((string)$r['error'], 'taken over'), 'settle after a web take-over is rejected for a person to check');
$ok((int)$one("SELECT COUNT(*) n FROM desktop_sync_issues WHERE till_id = " . (int)$till['id'] . " AND kind = 'REJECTED' AND detail LIKE 'Tab:%'")['n'] >= 1, 'it shows in Sync Differences');

// A table taken on the web while the till was offline: the till's tab becomes a walk-in (kept, reported).
$webTab = psTabOpen($conn, $adminCtx, ['uuid' => $U(), 'table_id' => $tbl['D1'], 'currency' => psFxBase($conn, $company)]);
$tabC = $U();
$r = $push(['type' => 'tab_open', 'client_uuid' => $tabC, 'tab_no' => $code . '-T0003', 'table_id' => $tbl['D1'], 'currency' => psFxBase($conn, $company), 'opened_at' => $now, 'by' => 'tt_till@test.local']);
$ok(!empty($webTab['ok']) && $r['status'] === 'ok' && $one("SELECT table_id FROM pos_tabs WHERE uuid = '$tabC'")['table_id'] === null, 'a table taken meanwhile: the till\'s tab is kept as a walk-in');
$ok((int)$one("SELECT COUNT(*) n FROM desktop_sync_issues WHERE till_id = " . (int)$till['id'] . " AND kind = 'TAB'")['n'] >= 1, 'and it is reported');

// Till rules still apply: a till user cannot void.
$r = $push(['type' => 'tab_void', 'client_uuid' => $U(), 'tab_uuid' => $tabC, 'line_uuid' => $lb, 'reason' => 'x', 'by' => 'tt_till@test.local']);
$ok($r['status'] === 'rejected', 'a till user\'s void is refused on the server too');

// A till tab sale with a discount spread over its lines and two payments kept as taken (sale_amount).
$tabD = $U();
$push(['type' => 'tab_open', 'client_uuid' => $tabD, 'tab_no' => $code . '-T0004', 'currency' => psFxBase($conn, $company), 'opened_at' => $now, 'by' => 'tt_till@test.local']);
$d1 = $U();
$d2 = $U();
$push(['type' => 'tab_add', 'client_uuid' => $U(), 'tab_uuid' => $tabD, 'by' => 'tt_till@test.local',
    'items' => [['uuid' => $d1, 'product_id' => $pid, 'quantity' => '1', 'unit_price' => '3.00'], ['uuid' => $d2, 'product_id' => $pid, 'quantity' => '1', 'unit_price' => '3.00']]]);
$ok($push(['type' => 'tab_discount', 'client_uuid' => $U(), 'tab_uuid' => $tabD, 'amount' => '1.00', 'reason' => 'regular', 'by' => 'tt_admin@test.local'])['status'] === 'ok', 'discount by an admin from the till');
$pd1 = $U();
$pd2 = $U();
$push(['type' => 'tab_pay', 'client_uuid' => $pd1, 'tab_uuid' => $tabD, 'method' => 'CARD', 'currency' => psFxBase($conn, $company), 'amount' => '2.00', 'apply' => '2.00', 'tip' => '0', 'reference' => 'A', 'by' => 'tt_till@test.local']);
$r = $push(['type' => 'tab_pay', 'client_uuid' => $pd2, 'tab_uuid' => $tabD, 'method' => 'ECOCASH', 'currency' => psFxBase($conn, $company), 'amount' => '3.00', 'apply' => '3.00', 'tip' => '0', 'reference' => 'B', 'by' => 'tt_till@test.local']);
$ok($r['status'] === 'ok', 'card payments need no till session ' . ($r['error'] ?? ''));
$saleD = $U();
$r = $push(['type' => 'sale', 'client_uuid' => $saleD, 'session_uuid' => $sess, 'till_invoice_number' => $prefix . '-000903', 'tab_uuid' => $tabD,
    'cashier_email' => 'tt_till@test.local', 'customer_name' => 'Cash Customer', 'sold_at' => $now, 'currency' => psFxBase($conn, $company), 'total' => '5.00', 'base_total' => '5.00',
    'lines' => [['product_id' => $pid, 'product' => $prod['product'], 'quantity' => '1', 'unit_price' => '3.00', 'revenue' => '2.50', 'discount' => '0.50'],
                ['product_id' => $pid, 'product' => $prod['product'], 'quantity' => '1', 'unit_price' => '3.00', 'revenue' => '2.50', 'discount' => '0.50']],
    'payment' => ['method' => 'SPLIT', 'amount_paid' => '5.00', 'change' => '0.00', 'reference' => ''],
    'payments' => [['method' => 'CARD', 'currency' => psFxBase($conn, $company), 'amount' => '2.00', 'sale_amount' => '2.00', 'reference' => 'A'],
                   ['method' => 'ECOCASH', 'currency' => psFxBase($conn, $company), 'amount' => '3.00', 'sale_amount' => '3.00', 'reference' => 'B']],
    'change_currency' => psFxBase($conn, $company), 'change_amount' => '0.00']);
$ok($r['status'] === 'ok', 'discounted, two-payment tab sale accepted ' . ($r['error'] ?? ''));
$invD = mysqli_real_escape_string($conn, (string)($r['invoice_number'] ?? ''));
$ok((float)$one("SELECT COALESCE(SUM(discount_amount),0) d FROM online_sales WHERE invoice_number = '$invD'")['d'] == 1.0, 'line discounts stored (1.00)');
$ok((int)$one("SELECT COUNT(*) n FROM sale_payments WHERE invoice_number = '$invD' AND is_change = 0")['n'] === 2, 'both payments on the sale');
$r = $push(['type' => 'sale', 'client_uuid' => $U(), 'session_uuid' => $sess, 'till_invoice_number' => $prefix . '-000904',
    'cashier_email' => 'tt_till@test.local', 'customer_name' => 'Cash Customer', 'sold_at' => $now, 'currency' => psFxBase($conn, $company), 'total' => '2.50', 'base_total' => '2.50',
    'lines' => [['product_id' => $pid, 'product' => $prod['product'], 'quantity' => '1', 'unit_price' => '3.00', 'revenue' => '2.50', 'discount' => '0.50']],
    'payment' => ['method' => 'CASH', 'amount_paid' => '2.50', 'change' => '0.00', 'reference' => '']]);
$ok($r['status'] === 'rejected', 'a line discount on an ordinary till sale is refused');
$r = $push(['type' => 'tab_settle', 'client_uuid' => $U(), 'tab_uuid' => $tabD, 'sale_uuid' => $saleD, 'line_uuids' => [$d1, $d2], 'payment_uuids' => [$pd1, $pd2], 'total' => '5.00', 'tips' => '0', 'by' => 'tt_till@test.local']);
$ok($r['status'] === 'ok' && $one("SELECT status FROM pos_tabs WHERE uuid = '$tabD'")['status'] === 'CLOSED', 'tab D settled');

// A till changes a quantity (supervisor approval on the till): old line struck out, new at the till's price.
$tabE = $U();
$push(['type' => 'tab_open', 'client_uuid' => $tabE, 'tab_no' => $code . '-T0005', 'currency' => psFxBase($conn, $company), 'opened_at' => $now, 'by' => 'tt_till@test.local']);
$e1 = $U();
$push(['type' => 'tab_add', 'client_uuid' => $U(), 'tab_uuid' => $tabE, 'by' => 'tt_till@test.local', 'items' => [['uuid' => $e1, 'product_id' => $pid, 'quantity' => '2', 'unit_price' => '4.25']]]);
$e2 = $U();
$qe = $U();
$qEv = ['type' => 'tab_qty', 'client_uuid' => $qe, 'tab_uuid' => $tabE, 'line_uuid' => $e1, 'new_line_uuid' => $e2, 'quantity' => '1', 'reason' => 'weighed again', 'by' => 'tt_admin@test.local'];
$ok($push(['type' => 'tab_qty'] + ['by' => 'tt_till@test.local'] + $qEv)['status'] === 'rejected', 'a till user quantity change is refused on the server');
$qEv['client_uuid'] = $U();
$r = $push($qEv);
$ok($r['status'] === 'ok', 'supervisor change from the till ' . ($r['error'] ?? ''));
$ok($one("SELECT status FROM pos_tab_lines WHERE uuid = '$e1'")['status'] === 'VOIDED' && (int)$one("SELECT unit_cents FROM pos_tab_lines WHERE uuid = '$e2'")['unit_cents'] === 425, 'old line voided, new one at the till price 4.25');
$ok($push($qEv)['status'] === 'duplicate', 'sent again = duplicate');

// What the till downloads.
$seed = psDtSeed($conn, $till);
$ok(!empty($seed['tabs']['enabled']) && $seed['tabs']['holder'] === 'TILL:' . (int)$till['id'] && count($seed['tabs']['tables']) >= 2, 'seed: tabs on, holder, tables');
$uu = array_column($seed['tabs']['open'], 'uuid');
$ok(in_array($tabB, $uu, true) && in_array($tabC, $uu, true) && !in_array($tabA, $uu, true), 'seed: open tabs only (closed tab A is not sent)');
$b = array_values(array_filter($seed['tabs']['open'], fn($t) => $t['uuid'] === $tabB))[0];
$ok($b['holder'] === PS_TAB_HOLDER_WEB && count($b['lines']) === 1 && $b['lines'][0]['unit_price'] === '3.25', 'seed: tab B shows the web as holder, with its line and price');
$ok(count($seed['tabs']['waiters']) >= 1, 'seed: waiters');

echo "\n" . ($fail === 0 ? "ALL $n PASS" : "$fail of $n FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
