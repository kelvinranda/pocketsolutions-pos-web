<?php
/**
 * 2026-11-28 — Import Customers (like Import Items): template → upload CSV / Excel → preview → confirm.
 * Logic in includes/customer_import.php. Customers are per company; balances and credit limits are not imported.
 */
require_once 'pockets_config.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/customer_import.php';

ini_set('display_errors', '0');
$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    die('Connection failed.');
}

psSecurityEnforceWebSession($conn, ['redirect' => true, 'login' => 'login.php']);
psEnsureCustomerMasterSchema($conn);
psEnsureCustomerAuditSchema($conn);

$signedIn = isset($_SESSION['logger']) && trim((string)$_SESSION['logger']) !== '';
$company = psCustomerCompany($conn);
$error = '';
$preview = null;   // plan from the uploaded file
$result = null;    // outcome after confirming
$fileInfo = null;  // ignored columns etc.

// ---------- template / current customers download ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['download']) && $signedIn && $company !== '') {
    $withCustomers = $_GET['download'] === 'customers';
    $book = psCustImportSpreadsheet($conn, $withCustomers);
    $name = $withCustomers ? 'customers_' . date('Y-m-d') . '.xlsx' : 'customers_import_template.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx')->save('php://output');
    mysqli_close($conn);
    exit;
}

$sessKey = 'ps_customer_import';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!psCsrfValidate()) {
        $error = 'Invalid security token. Reload and try again.';
    } elseif (!$signedIn) {
        $error = 'You must be signed in to import customers.';
    } elseif ($company === '') {
        $error = 'Select a company before importing customers.';
    } elseif (isset($_POST['preview'])) {
        unset($_SESSION[$sessKey]);
        $f = $_FILES['customer_file'] ?? null;
        if (!$f || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'Choose a CSV or Excel file to upload.';
        } elseif ((int)$f['size'] > 10 * 1024 * 1024) {
            $error = 'The file is larger than 10 MB.';
        } else {
            $read = psCustImportReadFile((string)$f['tmp_name'], (string)$f['name']);
            $parsed = $read['ok'] ? psCustImportRecords($read['rows']) : $read;
            if (!$parsed['ok']) {
                $error = (string)$parsed['error'];
            } elseif ($parsed['records'] === []) {
                $error = 'The file has headings but no customer rows.';
            } else {
                $preview = psCustImportPlan($conn, $parsed['records']);
                $fileInfo = ['name' => (string)$f['name'], 'ignored' => $parsed['ignored'], 'money' => $parsed['money_ignored']];
                $token = bin2hex(random_bytes(12));
                $_SESSION[$sessKey] = ['token' => $token, 'company' => $company, 'user' => (string)$_SESSION['logger'],
                    'records' => $parsed['records'], 'file' => $fileInfo, 'at' => time()];
            }
        }
    } elseif (isset($_POST['confirm'])) {
        $s = $_SESSION[$sessKey] ?? null;
        if (!is_array($s) || !hash_equals((string)($s['token'] ?? ''), (string)($_POST['import_token'] ?? ''))
            || (string)$s['company'] !== $company || (string)$s['user'] !== (string)$_SESSION['logger']) {
            $error = 'This preview has expired. Upload the file again.';
        } else {
            unset($_SESSION[$sessKey]);
            $result = psCustImportApply($conn, (array)$s['records']);
            if (!$result['ok']) {
                $error = (string)$result['error'];
                $result = null;
            }
        }
    } elseif (isset($_POST['cancel'])) {
        unset($_SESSION[$sessKey]);
    }
}
mysqli_close($conn);

$h = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$fieldLabels = ['customer_type' => 'Type', 'first_name' => 'First name', 'last_name' => 'Last name', 'business_name' => 'Business name',
    'phone' => 'Phone', 'email' => 'Email', 'national_id' => 'National ID', 'address' => 'Address', 'notes' => 'Notes'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import Customers</title>
<?php require_once __DIR__ . '/includes/ps_layout.php'; ps_head(); ?>
<style>
    .ci-steps { display:flex; gap:8px; flex-wrap:wrap; margin:10px 0 16px; }
    .ci-form { padding:16px; margin:12px 0; display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap; }
    .ci-form > div { min-width:260px; }
    .ci-problems { margin:0; padding-left:18px; }
    .ci-counts { display:flex; gap:8px; flex-wrap:wrap; margin:10px 0; }
    .ci-muted { opacity:.75; font-size:.9em; }
</style>
</head>
<body class="ps-app">
<?php ps_open(); ?>
    <h1>Import Customers</h1>
    <p class="ps-page-lead">
        Add or update many customers from a spreadsheet. A row with a <strong>Customer Code</strong> updates that customer;
        a row without one is matched by <strong>Phone</strong>, otherwise it becomes a new customer with its own code.
        On an update, blank cells keep what the customer already has. You see every row before anything is saved.
    </p>

    <div class="ci-steps ps-link-row">
        <a class="ps-btn ps-btn-outline ps-btn-sm" href="import_customers.php?download=template">Download template</a>
        <a class="ps-btn ps-btn-outline ps-btn-sm" href="import_customers.php?download=customers">Download my customers (to edit and re-import)</a>
        <a class="ps-btn ps-btn-ghost ps-btn-sm" href="customers_list.php">Back to Customers</a>
    </div>

    <?php if ($error !== ''): ?>
        <div class="ps-alert ps-alert-destructive error"><?php echo $h($error); ?></div>
    <?php endif; ?>

    <?php if (!$signedIn): ?>
        <div class="ps-alert ps-alert-destructive error">You must be signed in to import customers.</div>
    <?php elseif ($company === ''): ?>
        <div class="ps-alert ps-alert-destructive error">Select a company before importing customers.</div>
    <?php elseif ($result !== null): ?>
        <?php $bad = count($result['failed']) + (int)$result['skipped']; ?>
        <div class="ps-alert <?php echo $bad ? 'ps-alert-warn' : 'ps-alert-success'; ?>">
            Import <?php echo $bad ? 'finished with some rows not saved' : 'complete'; ?>:
            <?php echo (int)$result['created']; ?> new, <?php echo (int)$result['updated']; ?> updated,
            <?php echo (int)$result['same']; ?> unchanged<?php
            if ((int)$result['skipped']) { echo ', ' . (int)$result['skipped'] . ' skipped (problems)'; }
            if ($result['failed']) { echo ', ' . count($result['failed']) . ' failed'; } ?>.
        </div>
        <?php if ($result['failed']): ?>
            <div class="ps-table-wrap"><table class="ps-table">
                <thead><tr><th>Row</th><th>Not saved because</th></tr></thead>
                <tbody>
                <?php foreach ($result['failed'] as $f): ?>
                    <tr><td><?php echo (int)$f['row']; ?></td><td><?php echo $h($f['error']); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <p><a class="ps-btn ps-btn-default ps-btn-sm" href="customers_list.php">Open Customers</a>
           <a class="ps-btn ps-btn-outline ps-btn-sm" href="import_customers.php">Import another file</a></p>
    <?php elseif ($preview !== null): ?>
        <?php $c = $preview['counts']; $toSave = $c['new'] + $c['update']; ?>
        <h2>Preview: <?php echo $h($fileInfo['name']); ?></h2>
        <div class="ci-counts">
            <span class="ps-badge ps-badge-success"><?php echo (int)$c['new']; ?> new</span>
            <span class="ps-badge ps-badge-info"><?php echo (int)$c['update']; ?> update</span>
            <span class="ps-badge"><?php echo (int)$c['same']; ?> no change</span>
            <span class="ps-badge ps-badge-destructive"><?php echo (int)$c['error']; ?> with problems</span>
        </div>
        <?php if ($fileInfo['money']): ?>
            <div class="ps-alert ps-alert-warn">Not imported: <?php echo $h(implode(', ', $fileInfo['money'])); ?>.
                Balances and credit limits are kept on <a href="customer_accounts_list.php">Customer Accounts</a>
                (open an account for the customer and enter its opening balance and limit there).</div>
        <?php endif; ?>
        <?php if ($fileInfo['ignored']): ?>
            <div class="ps-alert ps-alert-warn">Columns not recognised and ignored: <?php echo $h(implode(', ', $fileInfo['ignored'])); ?>.</div>
        <?php endif; ?>
        <?php if ($c['error']): ?>
            <div class="ps-alert ps-alert-warn">Rows with problems are skipped. Fix them in the file and upload it again, or import the good rows now.</div>
        <?php endif; ?>

        <form method="post" action="import_customers.php" class="ci-steps">
            <?php echo psCsrfField(); ?>
            <input type="hidden" name="import_token" value="<?php echo $h($_SESSION[$sessKey]['token'] ?? ''); ?>">
            <?php if ($toSave > 0): ?>
                <button type="submit" name="confirm" value="1" class="ps-btn ps-btn-default">Import <?php echo (int)$toSave; ?> customer<?php echo $toSave === 1 ? '' : 's'; ?></button>
            <?php endif; ?>
            <button type="submit" name="cancel" value="1" class="ps-btn ps-btn-outline">Cancel</button>
        </form>

        <div class="ps-table-wrap"><table class="ps-table">
            <thead><tr><th>Row</th><th>Result</th><th>Customer</th><th>Code</th><th>Phone</th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach ($preview['rows'] as $p): ?>
                <?php
                $badge = ['new' => ['ps-badge-success', 'New'], 'update' => ['ps-badge-info', 'Update'],
                    'same' => ['', 'No change'], 'error' => ['ps-badge-destructive', 'Problem']][$p['action']];
                ?>
                <tr>
                    <td><?php echo (int)$p['row']; ?></td>
                    <td><span class="ps-badge <?php echo $badge[0]; ?>"><?php echo $badge[1]; ?></span></td>
                    <td><?php echo $h($p['name']); ?></td>
                    <td><?php echo $p['code'] !== '' ? $h($p['code']) : '<span class="ci-muted">new code</span>'; ?></td>
                    <td><?php echo $h($p['data']['phone'] ?? ''); ?></td>
                    <td>
                        <?php if ($p['problems']): ?>
                            <ul class="ci-problems"><?php foreach ($p['problems'] as $m): ?><li><?php echo $h($m); ?></li><?php endforeach; ?></ul>
                        <?php elseif ($p['action'] === 'update'): ?>
                            Changes: <?php echo $h(implode(', ', array_map(static function ($f) use ($fieldLabels) { return $fieldLabels[$f] ?? $f; }, $p['changes']))); ?>
                        <?php endif; ?>
                        <?php foreach ($p['warnings'] as $w): ?><div class="ci-muted"><?php echo $h($w); ?></div><?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?>
        <form method="post" action="import_customers.php" enctype="multipart/form-data" class="ps-card ci-form">
            <?php echo psCsrfField(); ?>
            <div>
                <label class="ps-label" for="customer_file">CSV or Excel file (.csv, .xlsx, .xls)</label>
                <input class="ps-input" type="file" id="customer_file" name="customer_file" accept=".csv,.xlsx,.xls,text/csv" required>
            </div>
            <button type="submit" name="preview" value="1" class="ps-btn ps-btn-default">Upload and preview</button>
        </form>
        <div class="ps-card" style="padding:14px 16px">
            <strong>Columns</strong> (use the headings from the template; only First/Last Name or Business Name is required):
            Customer Code, Customer Type (Individual or Business), First Name, Last Name, Business Name, Phone, Email, National ID, Address, Notes.
            <div class="hint" style="margin-top:6px">
                Individuals need a first and last name; businesses need a business name. Phone, email and national ID must not belong to another customer.
                Status is not changed by the import (new customers are Active). Balances, credit limits and accounts are not imported —
                set them on <a href="customer_accounts_list.php">Customer Accounts</a>. In Excel, keep the Phone column formatted as Text so a leading 0 or + is not lost.
            </div>
        </div>
    <?php endif; ?>
<?php ps_close(); ?>
</body>
</html>
