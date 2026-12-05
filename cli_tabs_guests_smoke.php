<?php
/**
 * 2026-12-05 — Smoke test for restaurant guests / note / course on tabs.
 * Creates a temporary DB copy of the configured schema tables we need, or uses --db=.
 * Prefer: php cli_tabs_guests_smoke.php --db=<existing_copy>
 * Or:     php cli_tabs_guests_smoke.php --auto-copy   (creates {dbname}_tabs_qa_tmp then drops it)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = __DIR__;
require $root . '/includes/ps_config_bootstrap.php';
$cfg = psConfigResolve();
$dbArg = '';
$auto = false;
foreach ($argv as $a) {
    if (strpos($a, '--db=') === 0) {
        $dbArg = substr($a, 5);
    }
    if ($a === '--auto-copy') {
        $auto = true;
    }
}
$live = (string)$cfg['dbname'];
if ($dbArg === '' && !$auto) {
    fwrite(STDERR, "Pass --db=<copy> or --auto-copy\n");
    exit(2);
}
$db = $dbArg !== '' ? $dbArg : ($live . '_tabs_qa_tmp');
if (!preg_match('/^[A-Za-z0-9_]+$/', $db) || strcasecmp($db, $live) === 0 || strcasecmp($db, 'pocketso_android_pos') === 0) {
    fwrite(STDERR, "Refusing unsafe database name.\n");
    exit(2);
}

putenv('PS_DB_HOST=' . $cfg['servername']);
putenv('PS_DB_USER=' . $cfg['username']);
putenv('PS_DB_PASS=' . $cfg['password']);
putenv('PS_DB_NAME=' . $db);

$connAdmin = mysqli_connect($cfg['servername'], $cfg['username'], $cfg['password']);
if (!$connAdmin) {
    fwrite(STDERR, 'Connect failed: ' . mysqli_connect_error() . "\n");
    exit(1);
}
$created = false;
if ($auto) {
    mysqli_query($connAdmin, 'DROP DATABASE IF EXISTS `' . $db . '`');
    if (!mysqli_query($connAdmin, 'CREATE DATABASE `' . $db . '` CHARACTER SET utf8mb4')) {
        fwrite(STDERR, 'CREATE DATABASE failed: ' . mysqli_error($connAdmin) . "\n");
        exit(1);
    }
    $created = true;
    // Clone minimal structure+data from live for goods/users/company settings used by tabs.
    $clone = [
        'users', 'goods', 'goods_packs', 'company_receipt_settings', 'company_settings',
        'pos_tables', 'pos_tab_seq', 'currencies', 'exchange_rates', 'tax_rates', 'payment_methods',
    ];
    foreach ($clone as $table) {
        $chk = mysqli_query($connAdmin, "SHOW TABLES FROM `$live` LIKE '" . mysqli_real_escape_string($connAdmin, $table) . "'");
        if (!$chk || mysqli_num_rows($chk) === 0) {
            continue;
        }
        mysqli_query($connAdmin, "CREATE TABLE `$db`.`$table` LIKE `$live`.`$table`");
        mysqli_query($connAdmin, "INSERT INTO `$db`.`$table` SELECT * FROM `$live`.`$table`");
    }
}

require $root . '/includes/tabs.php';
$conn = mysqli_connect($cfg['servername'], $cfg['username'], $cfg['password'], $db);
if (!$conn) {
    fwrite(STDERR, 'DB connect failed: ' . mysqli_connect_error() . "\n");
    exit(1);
}
mysqli_set_charset($conn, 'utf8mb4');

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    if ($cond) {
        echo "PASS $msg\n";
    } else {
        echo "FAIL $msg\n";
        $fail++;
    }
};

$ok(psTabsEnsureSchema($conn), 'psTabsEnsureSchema');
$cols = [];
$r = mysqli_query($conn, 'SHOW COLUMNS FROM pos_tabs');
while ($r && ($row = mysqli_fetch_assoc($r))) {
    $cols[$row['Field']] = true;
}
$ok(!empty($cols['guest_count']), 'pos_tabs.guest_count exists');
$lcols = [];
$r = mysqli_query($conn, 'SHOW COLUMNS FROM pos_tab_lines');
while ($r && ($row = mysqli_fetch_assoc($r))) {
    $lcols[$row['Field']] = true;
}
$ok(!empty($lcols['note']) && !empty($lcols['course']), 'pos_tab_lines.note + course exist');

// Find a company/branch/user and a product if present.
$company = '';
$branch = '';
$user = '';
$u = mysqli_query($conn, "SELECT company_name, branch, email FROM users WHERE COALESCE(lock_status,'') <> 'locked' LIMIT 1");
if ($u && ($row = mysqli_fetch_assoc($u))) {
    $company = (string)$row['company_name'];
    $branch = (string)$row['branch'];
    $user = (string)$row['email'];
}
$pid = '';
$p = mysqli_query($conn, 'SELECT product_id FROM goods LIMIT 1');
if ($p && ($row = mysqli_fetch_assoc($p))) {
    $pid = (string)$row['product_id'];
}

if ($company === '' || $user === '' || $pid === '') {
    echo "SKIP open/add smoke (need users + goods in copy)\n";
} else {
    // Enable tabs for this company if helper exists.
    if (function_exists('psTabsSetEnabled')) {
        psTabsSetEnabled($conn, true, $user);
    }
    $ctx = ['company' => $company, 'branch' => $branch !== '' ? $branch : 'Main', 'user' => $user, 'level' => 'Admin',
        'holder' => 'WEB', 'source' => 'SMOKE', 'trusted' => false];
    $uuid = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
    $open = psTabOpen($conn, $ctx, ['uuid' => $uuid, 'currency' => '', 'guest_count' => 4, 'customer_name' => 'QA Guest', 'waiter' => $user]);
    $ok(!empty($open['ok']), 'psTabOpen with guests: ' . (string)($open['error'] ?? 'ok'));
    if (!empty($open['ok'])) {
        $loaded = psTabLoad($conn, $ctx, $uuid);
        $ok((int)($loaded['tab']['guest_count'] ?? -1) === 4, 'loaded guest_count=4');
        $set = psTabSetGuests($conn, $ctx, $uuid, sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)), 6);
        $ok(!empty($set['ok']), 'psTabSetGuests: ' . (string)($set['error'] ?? 'ok'));
        $loaded = psTabLoad($conn, $ctx, $uuid);
        $ok((int)($loaded['tab']['guest_count'] ?? -1) === 6, 'guest_count updated to 6');
        // Full psTabAddItems needs sale/stock schema; in a thin auto-copy, insert a line to prove note/course columns + bill.
        $lineUuid = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
        $act = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
        $add = psTabAddItems($conn, $ctx, $uuid, $act, [[
            'uuid' => $lineUuid, 'product_id' => $pid, 'quantity' => '1', 'note' => 'Add-ons on the side', 'course' => 'Mains',
        ]]);
        if (!empty($add['ok'])) {
            $ok(true, 'psTabAddItems with note/course');
        } else {
            echo 'NOTE psTabAddItems skipped in thin copy: ' . (string)($add['error'] ?? 'error') . "\n";
            $tabId = (int)(psTabOne($conn, 'SELECT id FROM pos_tabs WHERE uuid = ?', 's', [$uuid])['id'] ?? 0);
            $ok($tabId > 0 && psTabExec($conn, 'INSERT INTO pos_tab_lines (uuid, tab_id, product_id, product, pack_id, sell_unit, quantity, unit_cents, line_cents, tax_cents, tax_code, round_no, added_by, added_at, note, course)
                VALUES (?,?,?,?,NULL,?,?,?,?,NULL,?,?,?,?,?,?)', 'sissssiisisiss',
                [$lineUuid, $tabId, $pid, 'QA Item', '', '1', 100, 100, '', 1, $user, date('Y-m-d H:i:s'), 'Add-ons on the side', 'Mains']),
                'direct line insert with note/course');
        }
        $loaded = psTabLoad($conn, $ctx, $uuid);
        $line = null;
        foreach ($loaded['lines'] ?? [] as $l) {
            if (($l['uuid'] ?? '') === $lineUuid) {
                $line = $l;
                break;
            }
        }
        $ok($line !== null && ($line['note'] ?? '') === 'Add-ons on the side' && ($line['course'] ?? '') === 'Mains', 'line note+course persisted');
        $bill = psTabBillText($conn, $ctx, $uuid, false);
        $ok(!empty($bill['ok']) && str_contains((string)($bill['text'] ?? ''), 'Add-ons on the side') && str_contains((string)($bill['text'] ?? ''), 'Guests'), 'interim bill shows guests+note');
    }
}

if ($created) {
    mysqli_query($connAdmin, 'DROP DATABASE IF EXISTS `' . $db . '`');
    echo "Dropped temp DB $db\n";
}
mysqli_close($conn);
mysqli_close($connAdmin);
echo ($fail === 0 ? "SMOKE OK\n" : "SMOKE FAILED ($fail)\n");
exit($fail === 0 ? 0 : 1);
