<?php
/**
 * 2026-11-28 — Customers import (includes/customer_import.php, import_customers.php) — CLI regression.
 *
 * Builds the template, reads it back, imports a CSV with good and bad rows, re-imports it to check that rows update
 * (by Customer Code and by Phone) instead of duplicating, checks blank cells keep values, that an Excel number phone
 * is warned about, that another company never sees or matches these customers, that balance / credit columns are
 * ignored and no customer account is touched, and that the audit trail says IMPORT.
 *
 * WRITES test customers. Run ONLY on a database COPY:
 *   php cli_customer_import_regression.php --db=<copy_database_name>
 * It refuses the configured database and pocketso_android_pos.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = __DIR__;

if (getenv('PS_CUST_IMPORT_REG_CHILD') !== '1') {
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
    $env['PS_CUST_IMPORT_REG_CHILD'] = '1';
    $env['PS_CUST_IMPORT_REG_PROD'] = (string)$cfg['dbname'];
    // Excel files need the zip extension. When it was loaded on the command line (php -d extension=zip …), pass it on.
    $cmd = [PHP_BINARY];
    if (extension_loaded('zip') && trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r "echo extension_loaded(\'zip\') ? 1 : 0;"')) !== '1') {
        $cmd[] = '-d';
        $cmd[] = 'extension=zip';
    }
    $cmd[] = __FILE__;
    $p = proc_open($cmd, [1 => STDOUT, 2 => STDERR], $pipes, $root, $env);
    exit(proc_close($p));
}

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
if (strcasecmp($dbname, (string)getenv('PS_CUST_IMPORT_REG_PROD')) === 0 || strcasecmp($dbname, (string)getenv('PS_DB_NAME')) !== 0
    || strcasecmp($dbname, 'pocketso_android_pos') === 0) {
    fwrite(STDERR, "Refusing to run: not connected to the named copy.\n");
    exit(2);
}
require_once $root . '/includes/security.php';
require_once $root . '/includes/customer_import.php';

$conn = psDbConnect($servername, $username, $password, $dbname);
mysqli_set_charset($conn, 'utf8mb4');
mysqli_report(MYSQLI_REPORT_OFF);
echo "Database: $dbname\n";
psEnsureCustomerMasterSchema($conn);
psEnsureCustomerAuditSchema($conn);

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
function e(mysqli $conn, string $s): string
{
    return "'" . mysqli_real_escape_string($conn, $s) . "'";
}
function asUser(string $email, string $company): void
{
    $_SESSION = ['logger' => $email, 'level' => 'admin', 'the_company' => $company];
}
function csvFile(array $lines): string
{
    $f = tempnam(sys_get_temp_dir(), 'ci');
    file_put_contents($f, implode("\r\n", $lines) . "\r\n");
    return $f;
}
function planFile(mysqli $conn, string $path, string $name): array
{
    $read = psCustImportReadFile($path, $name);
    if (!$read['ok']) {
        return ['ok' => false, 'error' => $read['error']];
    }
    $parsed = psCustImportRecords($read['rows']);
    if (!$parsed['ok']) {
        return $parsed;
    }
    return ['ok' => true, 'parsed' => $parsed, 'plan' => psCustImportPlan($conn, $parsed['records'])];
}
function byRow(array $plan, int $row): array
{
    foreach ($plan['rows'] as $p) {
        if ($p['row'] === $row) {
            return $p;
        }
    }
    return ['action' => 'missing', 'problems' => [], 'warnings' => [], 'changes' => []];
}

$tag = 'CIREG' . date('His');
$coA = $tag . ' Company A';
$coB = $tag . ' Company B';
$userA = strtolower($tag) . '.a@example.test';
$userB = strtolower($tag) . '.b@example.test';
$acctsBefore = (int)q1($conn, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'customer_accounts'")
    ? (int)q1($conn, 'SELECT COUNT(*) FROM customer_accounts') : 0;
$ledgerExists = (int)q1($conn, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'customer_account_ledger'") > 0;
$ledgerBefore = $ledgerExists ? (int)q1($conn, 'SELECT COUNT(*) FROM customer_account_ledger') : 0;

// ---------- 1. template ----------
asUser($userA, $coA);
$tpl = tempnam(sys_get_temp_dir(), 'ci') . '.xlsx';
\PhpOffice\PhpSpreadsheet\IOFactory::createWriter(psCustImportSpreadsheet($conn, false), 'Xlsx')->save($tpl);
$r = planFile($conn, $tpl, 'customers_import_template.xlsx');
ok($r['ok'] && count($r['parsed']['records']) === 2, 'template reads back with its two example rows');
ok($r['ok'] && $r['plan']['counts']['new'] === 2, 'template example rows preview as New');
ok($r['ok'] && byRow($r['plan'], 2)['data']['phone'] === '0771234567', 'template phone keeps its leading 0 (text cells)');

// ---------- 2. first import (CSV) ----------
$p1 = '0771' . substr($tag, -6);
$p2 = '+263242' . substr($tag, -6);
$csv1 = csvFile([
    'Customer Code,Customer Type,First Name,Last Name,Business Name,Phone,Email,National ID,Address,Notes,Credit Limit,Opening Balance,Favourite Colour',
    ",Individual,Rudo,Chari,,$p1,rudo.$tag@example.test,,1 First St,,500,120.50,blue",
    ",Business,,,$tag Traders,$p2,,,,Wholesale,1000,0,",
    ",Individual,NoLast,,,0779000001,,,,,,,",                         // row 4: missing last name
    ",Individual,Bad,Email,,0779000002,not-an-email,,,,,,",           // row 5: bad email
    ",Individual,Dupe,Phone,,$p1,,,,,,,",                             // row 6: same phone as row 2
    ",Alien,Odd,Type,,0779000003,,,,,,,",                             // row 7: bad type
    "CUS-999999,Individual,Ghost,Code,,0779000004,,,,,,,",            // row 8: unknown code
    ",,Tapiwa,Ncube,,(077) 900-0005,,,,,,,",                          // row 9: blank type -> individual
]);
$r = planFile($conn, $csv1, 'first.csv');
ok($r['ok'], 'first CSV parses');
$plan = $r['plan'];
ok($plan['counts']['new'] === 3 && $plan['counts']['error'] === 5, 'first preview: 3 new, 5 problems (got '
    . json_encode($plan['counts']) . ')');
ok(in_array('Credit Limit', $r['parsed']['money_ignored'], true) && in_array('Opening Balance', $r['parsed']['money_ignored'], true),
    'Credit Limit and Opening Balance are listed as not imported');
ok(in_array('Favourite Colour', $r['parsed']['ignored'], true), 'unknown column listed as ignored');
ok(stripos(implode(' ', byRow($plan, 4)['problems']), 'last name') !== false, 'row 4 problem: last name required');
ok(stripos(implode(' ', byRow($plan, 5)['problems']), 'email') !== false, 'row 5 problem: email');
ok(stripos(implode(' ', byRow($plan, 6)['problems']), 'row 2') !== false, 'row 6 problem: phone already on row 2');
ok(byRow($plan, 7)['action'] === 'error', 'row 7 problem: bad customer type');
ok(stripos(implode(' ', byRow($plan, 8)['problems']), 'not one of this company') !== false, 'row 8 problem: unknown code');
ok(byRow($plan, 9)['action'] === 'new' && byRow($plan, 9)['data']['customer_type'] === PS_CUSTOMER_TYPE_INDIVIDUAL, 'row 9 blank type -> individual');

$res = psCustImportApply($conn, $r['parsed']['records']);
ok($res['ok'] && $res['created'] === 3 && $res['skipped'] === 5 && $res['failed'] === [], 'first import: 3 created, 5 skipped');
ok((int)q1($conn, 'SELECT COUNT(*) FROM customer_master WHERE company_name = ' . e($conn, $coA)) === 3, 'company A has 3 customers');
$codeRudo = (string)q1($conn, 'SELECT customer_code FROM customer_master WHERE company_name = ' . e($conn, $coA) . ' AND phone = ' . e($conn, $p1));
ok(preg_match('/^CUS-\d+$/', $codeRudo) === 1, 'new customer got a CUS- code');
ok((int)q1($conn, "SELECT COUNT(*) FROM customer_audit a JOIN customer_master m ON m.id = a.customer_id WHERE m.company_name = "
    . e($conn, $coA) . " AND a.action = 'CREATE' AND a.source = 'IMPORT'") > 0, 'creates audited with source IMPORT');
ok((int)q1($conn, "SELECT COUNT(*) FROM security_audit WHERE action_code = 'CUSTOMER_IMPORT' AND actor = " . e($conn, $userA)) >= 1
    || (int)q1($conn, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'security_audit'") === 0,
    'import summary written to the security audit log');

// ---------- 3. re-import: updates, not duplicates ----------
$csv2 = csvFile([
    'Customer Code,First Name,Last Name,Business Name,Phone,Email,Address',
    "$codeRudo,Rudo,Chari-Moyo,,,,2 Second St",          // by code; blank phone/email keep values
    ",,,$tag Traders,$p2,,",                             // by phone; nothing changes
    ",Tapiwa,Ncube,,0779000005,tapiwa.$tag@example.test,",   // by phone (digits match "(077) 900-0005"); adds email
    ",New,Person,,0779000006,,",                         // new
]);
$r = planFile($conn, $csv2, 'second.csv');
$plan = $r['plan'];
ok($plan['counts']['update'] === 2 && $plan['counts']['same'] === 1 && $plan['counts']['new'] === 1,
    're-import preview: 2 update, 1 no change, 1 new (got ' . json_encode($plan['counts']) . ')');
$row2 = byRow($plan, 2);
ok($row2['code'] === $codeRudo && in_array('last_name', $row2['changes'], true) && in_array('address', $row2['changes'], true)
    && !in_array('phone', $row2['changes'], true) && !in_array('email', $row2['changes'], true), 'row by code: blank cells keep phone and email');
$res = psCustImportApply($conn, $r['parsed']['records']);
ok($res['created'] === 1 && $res['updated'] === 2 && $res['same'] === 1 && $res['failed'] === [], 're-import: 1 created, 2 updated, 1 unchanged');
ok((int)q1($conn, 'SELECT COUNT(*) FROM customer_master WHERE company_name = ' . e($conn, $coA)) === 4, 'company A now has 4 customers (no duplicates)');
ok((string)q1($conn, 'SELECT email FROM customer_master WHERE customer_code = ' . e($conn, $codeRudo)) === "rudo.$tag@example.test", 'email kept on update');
ok((string)q1($conn, 'SELECT last_name FROM customer_master WHERE customer_code = ' . e($conn, $codeRudo)) === 'Chari-Moyo', 'last name updated');
ok((int)q1($conn, "SELECT COUNT(*) FROM customer_audit WHERE customer_code = " . e($conn, $codeRudo) . " AND action = 'UPDATE' AND source = 'IMPORT'") >= 2,
    'update audited per field with source IMPORT');

// importing the same file again changes nothing
$r = planFile($conn, $csv2, 'second.csv');
ok($r['plan']['counts']['same'] === 4, 'same file again: all 4 rows No change (got ' . json_encode($r['plan']['counts']) . ')');

// ---------- 4. Excel number phone warning ----------
$book = psCustImportSpreadsheet($conn, false);
$sh = $book->getActiveSheet();
$sh->removeRow(3);
$sh->setCellValue('F2', 771999888);  // a number, as Excel would keep it
$sh->setCellValue('G2', '');
$sh->setCellValue('H2', '');
$x = tempnam(sys_get_temp_dir(), 'ci') . '.xlsx';
\PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx')->save($x);
$r = planFile($conn, $x, 'numbers.xlsx');
ok($r['ok'] && stripos(implode(' ', byRow($r['plan'], 2)['warnings']), 'number') !== false, 'Excel number phone is warned about');

// ---------- 5. download my customers ----------
$dl = tempnam(sys_get_temp_dir(), 'ci') . '.xlsx';
\PhpOffice\PhpSpreadsheet\IOFactory::createWriter(psCustImportSpreadsheet($conn, true), 'Xlsx')->save($dl);
$r = planFile($conn, $dl, 'mine.xlsx');
ok($r['ok'] && count($r['parsed']['records']) === 4 && $r['plan']['counts']['same'] === 4, 'downloaded customers re-import as 4 No change');

// ---------- 6. company scope ----------
asUser($userB, $coB);
$csv3 = csvFile([
    'Customer Code,First Name,Last Name,Phone',
    ",Other,Company,$p1",
    "$codeRudo,Steal,Code,0779111111",
]);
$r = planFile($conn, $csv3, 'b.csv');
ok(byRow($r['plan'], 2)['action'] === 'new', 'company B: company A phone is a new customer for B');
ok(byRow($r['plan'], 3)['action'] === 'error', 'company B cannot update company A customer by code');
$res = psCustImportApply($conn, $r['parsed']['records']);
ok($res['created'] === 1 && (int)q1($conn, 'SELECT COUNT(*) FROM customer_master WHERE company_name = ' . e($conn, $coA)) === 4,
    'company B import leaves company A untouched');
$dlB = tempnam(sys_get_temp_dir(), 'ci') . '.xlsx';
\PhpOffice\PhpSpreadsheet\IOFactory::createWriter(psCustImportSpreadsheet($conn, true), 'Xlsx')->save($dlB);
$r = planFile($conn, $dlB, 'b.xlsx');
ok($r['ok'] && count($r['parsed']['records']) === 1, 'company B download has only its own customer');

// ---------- 7. no company / signed out ----------
asUser($userB, '');
$res = psCustImportApply($conn, [['row' => 2, 'present' => [], 'first_name' => 'X', 'last_name' => 'Y']]);
ok(!$res['ok'], 'no company selected: import refused');
$_SESSION = [];
$res = psCustImportApply($conn, [['row' => 2, 'present' => [], 'first_name' => 'X', 'last_name' => 'Y']]);
ok(!$res['ok'], 'signed out: import refused');

// ---------- 8. balances untouched ----------
$acctsAfter = $acctsBefore ? (int)q1($conn, 'SELECT COUNT(*) FROM customer_accounts') : 0;
ok($acctsAfter === $acctsBefore, 'no customer accounts created');
ok(!$ledgerExists || (int)q1($conn, 'SELECT COUNT(*) FROM customer_account_ledger') === $ledgerBefore, 'no account ledger entries');

foreach ([$tpl, $csv1, $csv2, $csv3, $x, $dl, $dlB] as $f) {
    @unlink($f);
}
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
