<?php
/**
 * Phase 9.6 — Receipt list gated to authorised registered working branch.
 * 2026-10-24 — Till and Supervisor: their own 5 most recent receipts (limit applied in SQL).
 * Till reprints need a supervisor's approval (includes/receipt_reprint.php).
 * 2026-11-26 — With "See sales": a sales report — period (quick ranges incl. last 3 / 6 / 12 months), branch, payment
 * method, currency and status filters; totals per currency; paged list; PDF / Excel / CSV (includes/sales_statement.php).
 */
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require 'pockets_config.php';
require_once __DIR__ . '/includes/branch_access.php';
require_once __DIR__ . '/includes/sale_payment.php';
require_once __DIR__ . '/includes/customer_master.php';
require_once __DIR__ . '/includes/cash_controls.php';
require_once __DIR__ . '/includes/operator_scope.php';
require_once __DIR__ . '/includes/receipt_reprint.php';
require_once __DIR__ . '/includes/picking_slip.php';
require_once __DIR__ . '/includes/order_number.php';
require_once __DIR__ . '/includes/company_logo.php';

psBranchRequireAuthRedirect();

$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    die('Connection failed.');
}

psEnsureSaleIntegritySchema($conn);

$scope = psBranchRequireAuthorisedWorking($conn);
if (empty($scope['ok'])) {
    die(htmlspecialchars((string)($scope['error'] ?? 'That branch is not available.'), ENT_QUOTES, 'UTF-8'));
}
$workingBranch = (string)$scope['branch'];

// 2026-10-24: company switch — print a storeroom picking slip with every sale (admin).
$settingError = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['picking_slip_mode'])) {
    if (!psCsrfValidate()) {
        $settingError = 'Invalid security token. Reload and try again.';
    } else {
        $r = psPickingSlipSetEnabled($conn, $_POST['picking_slip_mode'] === '1', (string)($_SESSION['logger'] ?? ''));
        if (!empty($r['ok'])) {
            header('Location: all_receipts.php?slip_setting=1');
            exit;
        }
        $settingError = (string)$r['error'];
    }
    $_POST = [];
}
// 2026-10-31: the company's logo on the A4 invoice (admin upload / remove).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['invoice_logo_action'])) {
    if (!psCsrfValidate()) {
        $settingError = 'Invalid security token. Reload and try again.';
    } else {
        $remove = $_POST['invoice_logo_action'] === 'remove';
        $up = $_FILES['invoice_logo'] ?? null;
        if (!$remove && (!$up || (int)($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$up['tmp_name']))) {
            $settingError = 'Choose a PNG or JPEG image first (up to 500 KB).';
        } else {
            $r = psCompanyLogoSet($conn, $remove ? null : (string)$up['tmp_name'], (string)($_SESSION['logger'] ?? ''));
            if (!empty($r['ok'])) {
                header('Location: all_receipts.php?slip_setting=1');
                exit;
            }
            $settingError = (string)$r['error'];
        }
    }
    $_POST = [];
}
// 2026-11-13: company switch — Sit in / Take away on every sale (admin).
require_once __DIR__ . '/includes/dine_option.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['dine_option_mode'])) {
    if (!psCsrfValidate()) {
        $settingError = 'Invalid security token. Reload and try again.';
    } else {
        $r = psDineOptionSetEnabled($conn, $_POST['dine_option_mode'] === '1', (string)($_SESSION['logger'] ?? ''));
        if (!empty($r['ok'])) {
            header('Location: all_receipts.php?slip_setting=1');
            exit;
        }
        $settingError = (string)$r['error'];
    }
    $_POST = [];
}
// 2026-12-05: company switch — restaurant / bar tabs and tables (admin).
require_once __DIR__ . '/includes/tabs.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['restaurant_tabs_mode'])) {
    if (!psCsrfValidate()) {
        $settingError = 'Invalid security token. Reload and try again.';
    } else {
        $r = psTabsSetEnabled($conn, $_POST['restaurant_tabs_mode'] === '1', (string)($_SESSION['logger'] ?? ''));
        if (!empty($r['ok'])) {
            header('Location: all_receipts.php?slip_setting=1');
            exit;
        }
        $settingError = (string)$r['error'];
    }
    $_POST = [];
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['pos_service_mode'])) {
    if (!psCsrfValidate()) {
        $settingError = 'Invalid security token. Reload and try again.';
    } else {
        $r = psTabsSetServiceMode($conn, (string)$_POST['pos_service_mode'], (string)($_SESSION['logger'] ?? ''));
        if (!empty($r['ok'])) {
            header('Location: all_receipts.php?slip_setting=1');
            exit;
        }
        $settingError = (string)$r['error'];
    }
    $_POST = [];
}
// 2026-10-31: company switch — restaurant order numbers (admin).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['order_numbers_mode'])) {
    if (!psCsrfValidate()) {
        $settingError = 'Invalid security token. Reload and try again.';
    } else {
        $r = psOrderNumbersSetEnabled($conn, $_POST['order_numbers_mode'] === '1', (string)($_SESSION['logger'] ?? ''));
        if (!empty($r['ok'])) {
            header('Location: all_receipts.php?slip_setting=1');
            exit;
        }
        $settingError = (string)$r['error'];
    }
    $_POST = [];
}

$tillOnly = psOperatorIsScoped();
$receipts_data = [];
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// 2026-11-26: people who may see sales get the sales report (filters, totals, paged list, PDF / Excel / CSV).
// Till users keep their own most recent receipts, as before.
$sst = null;
$sstError = '';
$sstSum = null;
$sstPage = 1;
$sstPages = 1;
if (!$tillOnly) {
    require_once __DIR__ . '/includes/sales_statement.php';
    $sstRes = psSalesStatementFilters($conn, $_GET);
    if (!empty($sstRes['ok'])) {
        $sst = $sstRes['filters'];
        $exportFormat = (string)($_GET['export'] ?? '');
        if (in_array($exportFormat, ['csv', 'xlsx', 'pdf'], true)) {
            psSalesStatementExport($conn, $sst, $exportFormat); // sends the file and exits
        }
        $sstSum = psSalesStatementSummary($conn, $sst);
        if (empty($sstSum['ok'])) {
            $sstError = (string)($sstSum['error'] ?? 'The report could not be loaded.');
            $sstSum = null;
        } else {
            $sstPages = max(1, (int)ceil((int)$sstSum['txn_count'] / PS_SST_PAGE_SIZE));
            $sstPage = min(max(1, (int)($sst['page'] ?? 1)), $sstPages);
            $receipts_data = psSalesStatementRows($conn, $sst, PS_SST_PAGE_SIZE, ($sstPage - 1) * PS_SST_PAGE_SIZE) ?? [];
        }
    } else {
        $sstError = (string)($sstRes['error'] ?? 'The filters are not valid.');
    }
} else {
    $search = trim((string)($_POST['search'] ?? ''));
    $date_search = trim((string)($_POST['date_search'] ?? ''));
    $rawRows = psOperatorReceiptHistory($conn, $workingBranch, ['customer' => $search, 'date' => $date_search], 10);
    $masterIds = [];
    foreach ($rawRows as $row) {
        $masterId = isset($row['customer_master_id']) ? (int)$row['customer_master_id'] : 0;
        if ($masterId > 0) {
            $masterIds[] = $masterId;
        }
    }
    $masters = $masterIds !== [] ? psCustomersByIds($conn, $masterIds) : [];
    foreach ($rawRows as $row) {
        $masterId = isset($row['customer_master_id']) ? (int)$row['customer_master_id'] : 0;
        if ($masterId > 0 && isset($masters[$masterId])) {
            $row['customer'] = psCustomerDisplayName($masters[$masterId]);
        }
        $receipts_data[] = $row;
    }
}
$pickingOn = psPickingSlipEnabled($conn);
$orderOn = psOrderNumbersEnabled($conn);
$invoiceLogo = psCompanyLogoGet($conn, psCashControlsCompany());
$showOrderCol = $orderOn;
foreach ($receipts_data as $r0) {
    if (trim((string)($r0['order_no'] ?? '')) !== '') {
        $showOrderCol = true;
        break;
    }
}
$dineOn = psDineOptionEnabled($conn);
$tabsOn = psTabsEnabled($conn);
$serviceMode = psTabsServiceMode($conn);
$showDineCol = $dineOn;
foreach ($receipts_data as $r0) {
    if (trim((string)($r0['dine_option'] ?? '')) !== '') {
        $showDineCol = true;
        break;
    }
}

// Each receipt in its own currency (a lookup list, not a total): By-currency display, legacy receipts flagged.
require_once __DIR__ . '/includes/fx_report.php';
$fxR = ['view' => PS_FXR_BREAKDOWN] + psFxrContext($conn, []);
$needsApproval = psReprintNeedsApproval();
$isAdmin = psCashControlsLevel() === 'admin';
$money = static fn($v, $cur): string => htmlspecialchars(psFxFormat($conn, (string)$v, (string)$cur), ENT_QUOTES, 'UTF-8');

/** Reprint buttons for one receipt (unchanged behaviour). */
$reprintCell = static function (array $row) use ($conn, $pickingOn, $h): string {
    $inv = (string)($row['invoice_number'] ?? '');
    $invEsc = $h($inv);
    $rowStatus = strtoupper(trim((string)($row['status'] ?? '')));
    $completed = $rowStatus !== 'CANCELLED' && $rowStatus !== '';
    if (!$completed) {
        return '';
    }
    $printUrl = $h('receipt_print.php?invoice_number=' . rawurlencode($inv));
    $pdfUrl = $h('my_receipt.php?invoice_number=' . rawurlencode($inv));
    $slipUrl = $h('picking_slip_print.php?invoice_number=' . rawurlencode($inv));
    $out = '<button type="button" class="ps-btn ps-btn-outline ps-btn-sm" data-reprint data-label="Receipt" data-invoice="' . $invEsc . '" data-doc="RECEIPT" data-url="' . $printUrl . '">Receipt</button> '
        . '<button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-reprint data-label="Receipt PDF" data-invoice="' . $invEsc . '" data-doc="RECEIPT_PDF" data-url="' . $pdfUrl . '">PDF</button>';
    if ($pickingOn && !psPickingSlipOriginalPrinted($conn, $inv)) {
        $out .= ' <a class="ps-btn ps-btn-ghost ps-btn-sm" href="' . $slipUrl . '" target="_blank" rel="noopener" title="The picking slip has not printed yet">Print picking slip</a>';
    } elseif ($pickingOn) {
        $out .= ' <button type="button" class="ps-btn ps-btn-ghost ps-btn-sm" data-reprint data-label="Picking slip" data-invoice="' . $invEsc . '" data-doc="PICKING_SLIP" data-url="' . $slipUrl . '">Picking slip</button>';
    }
    return $out;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipts</title>
<?php require_once __DIR__ . '/includes/ps_layout.php'; ps_head(); ?>
</head>
<body class="ps-app" data-needs-approval="<?php echo $needsApproval ? '1' : '0'; ?>">
<?php ps_open(); ?>
    <h1><?php echo $tillOnly ? 'Receipts' : 'Receipts &amp; sales report'; ?></h1>
    <p>Branch: <?php echo $h($workingBranch); ?></p>
    <?php if ($tillOnly): ?>
        <p class="ps-field-hint">Your <?php echo (int)PS_OPERATOR_TILL_RECEIPT_LIMIT; ?> most recent receipts<?php echo psReprintNeedsApproval() ? '. Reprinting needs a supervisor.' : '.'; ?></p>
    <?php endif; ?>
    <?php if ($settingError !== ''): ?>
        <div class="ps-alert ps-alert-destructive"><?php echo $h($settingError); ?></div>
    <?php elseif (!empty($_GET['slip_setting'])): ?>
        <div class="ps-alert ps-alert-success">Setting saved.</div>
    <?php endif; ?>
    <?php if ($isAdmin): ?>
    <details class="ps-card ps-receipt-settings"<?php echo (!empty($_GET['slip_setting']) || $settingError !== '') ? ' open' : ''; ?>>
    <summary><strong>Receipt settings</strong> <span class="ps-muted">— picking slip, order numbers, Sit in / Take away, restaurant tabs, invoice logo</span></summary>
    <form method="post" action="all_receipts.php" class="ps-card" style="padding:14px 16px;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <?php echo psCsrfField(); ?>
        <div style="flex:1;min-width:260px">
            <strong>Print a storeroom picking slip with every sale:</strong> <?php echo $pickingOn ? 'On (receipt + picking slip)' : 'Off (receipt only)'; ?>
            <div class="ps-field-hint">The slip lists the items and quantities to collect, with the sale reference — no prices, and it is not a receipt.
                Nothing extra is posted: it is the same sale and invoice number. Web sales queue both documents for the print agent
                (one printer, or a separate storeroom printer polling <code>get_receipt.php?doc=PICKING_SLIP</code>).
                Windows tills print both documents on the receipt printer, or a separate storeroom printer chosen in Till Settings.</div>
        </div>
        <input type="hidden" name="picking_slip_mode" value="<?php echo $pickingOn ? '0' : '1'; ?>">
        <button type="submit" class="ps-btn <?php echo $pickingOn ? 'ps-btn-outline' : 'ps-btn-default'; ?>"><?php echo $pickingOn ? 'Turn off' : 'Turn on'; ?></button>
    </form>
    <form method="post" action="all_receipts.php" class="ps-card" style="padding:14px 16px;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <?php echo psCsrfField(); ?>
        <div style="flex:1;min-width:260px">
            <strong>Restaurant order numbers:</strong> <?php echo $orderOn ? 'On' : 'Off'; ?>
            <div class="ps-field-hint">Every sale gets a short order number to call out, printed big on the receipt and the picking slip and shown when the sale is done.
                It starts at 001 each time a till is opened, and each till has its own: Windows tills use their till code (T01-001), web tills W01-001, phones M01-001.
                The invoice and ZIMRA numbers do not change.</div>
        </div>
        <input type="hidden" name="order_numbers_mode" value="<?php echo $orderOn ? '0' : '1'; ?>">
        <button type="submit" class="ps-btn <?php echo $orderOn ? 'ps-btn-outline' : 'ps-btn-default'; ?>"><?php echo $orderOn ? 'Turn off' : 'Turn on'; ?></button>
    </form>
    <form method="post" action="all_receipts.php" class="ps-card" style="padding:14px 16px;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <?php echo psCsrfField(); ?>
        <div style="flex:1;min-width:260px">
            <strong>Sit in / Take away:</strong> <?php echo $dineOn ? 'On' : 'Off'; ?>
            <div class="ps-field-hint">For restaurants: the cashier must choose Sit in or Take away on the pay screen of every till (web, Windows and phone).
                It is printed big on the receipt and the picking slip, shown on this list and totalled in the sales reports.</div>
        </div>
        <input type="hidden" name="dine_option_mode" value="<?php echo $dineOn ? '0' : '1'; ?>">
        <button type="submit" class="ps-btn <?php echo $dineOn ? 'ps-btn-outline' : 'ps-btn-default'; ?>"><?php echo $dineOn ? 'Turn off' : 'Turn on'; ?></button>
    </form>
    <form method="post" action="all_receipts.php" class="ps-card" style="padding:14px 16px;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <?php echo psCsrfField(); ?>
        <div style="flex:1;min-width:260px">
            <strong>Restaurant / bar tabs and tables:</strong> <?php echo $tabsOn ? 'On' : 'Off'; ?>
            <div class="ps-field-hint">Adds <em>Tabs &amp; Tables</em> to the Sell menu: open a tab on a table or for a walk-in, add items over time, print a bill,
                take part payments and tips, then finalise it into one sale and one receipt. Stock is taken when the tab is finalised.
                Quick sales on the till work as before.</div>
        </div>
        <input type="hidden" name="restaurant_tabs_mode" value="<?php echo $tabsOn ? '0' : '1'; ?>">
        <button type="submit" class="ps-btn <?php echo $tabsOn ? 'ps-btn-outline' : 'ps-btn-default'; ?>"><?php echo $tabsOn ? 'Turn off' : 'Turn on'; ?></button>
    </form>
    <?php if ($tabsOn): ?>
    <form method="post" action="all_receipts.php" class="ps-card" style="padding:14px 16px;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <?php echo psCsrfField(); ?>
        <div style="flex:1;min-width:260px">
            <strong>Till presentation:</strong>
            <div class="ps-field-hint"><em>Mixed</em> keeps the POS as home with Tabs &amp; Tables in the menu.
                <em>Restaurant</em> makes the floor (tables) home after open till — best for restaurant-only clients; quick sale stays available.</div>
        </div>
        <select class="ps-input" name="pos_service_mode" style="min-width:160px">
            <option value="mixed"<?php echo $serviceMode === 'mixed' ? ' selected' : ''; ?>>Mixed (retail + tabs)</option>
            <option value="restaurant"<?php echo $serviceMode === 'restaurant' ? ' selected' : ''; ?>>Restaurant (floor first)</option>
        </select>
        <button type="submit" class="ps-btn ps-btn-default">Save</button>
    </form>
    <?php endif; ?>
    <form method="post" action="all_receipts.php" enctype="multipart/form-data" class="ps-card" style="padding:14px 16px;margin:12px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <?php echo psCsrfField(); ?>
        <div style="flex:1;min-width:260px">
            <strong>Logo on the A4 invoice:</strong> <?php echo $invoiceLogo ? 'Uploaded' : 'None'; ?>
            <div class="ps-field-hint">Shown at the top left of the A4 invoice (the receipt PDF). PNG or JPEG up to 500 KB; a wide logo on a white background looks best.</div>
            <?php if ($invoiceLogo): ?>
                <img src="<?php echo $h($invoiceLogo); ?>" alt="Current invoice logo" style="max-height:56px;max-width:200px;margin-top:8px;background:#fff;padding:4px;border-radius:6px">
            <?php endif; ?>
        </div>
        <input class="ps-input" type="file" name="invoice_logo" accept="image/png,image/jpeg" style="max-width:260px">
        <button type="submit" name="invoice_logo_action" value="upload" class="ps-btn ps-btn-default"><?php echo $invoiceLogo ? 'Replace logo' : 'Upload logo'; ?></button>
        <?php if ($invoiceLogo): ?>
            <button type="submit" name="invoice_logo_action" value="remove" class="ps-btn ps-btn-outline" formnovalidate>Remove</button>
        <?php endif; ?>
    </form>
    </details>
    <?php endif; ?>

<?php if ($tillOnly): ?>
    <form method="POST" action="">
        <?php echo psCsrfField(); ?>
        <label for="search">Customer</label>
        <input type="text" id="search" name="search" value="<?php echo $h($search); ?>">
        <label for="date_search">Date</label>
        <input type="text" id="date_search" name="date_search" value="<?php echo $h($date_search); ?>">
        <button type="submit">Search</button>
    </form>

    <div class="ps-table-wrap">
    <table>
        <thead>
            <tr>
                <?php if ($showOrderCol): ?><th>Order</th><?php endif; ?>
                <?php if ($showDineCol): ?><th>Sit in / Take away</th><?php endif; ?>
                <th>Invoice</th><th>Customer</th><th>Total</th><th>Date</th><th>Cashier</th><th>Method</th><th>Status</th><th>Reprint</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($receipts_data): ?>
                <?php foreach ($receipts_data as $row): ?>
                    <tr>
                        <?php if ($showOrderCol): ?><td class="nowrap"><strong><?php echo $h($row['order_no'] ?? ''); ?></strong></td><?php endif; ?>
                        <?php if ($showDineCol): ?><td class="nowrap"><?php echo $h(psDineOptionLabel($row['dine_option'] ?? null)); ?></td><?php endif; ?>
                        <td><?php echo $h($row['invoice_number'] ?? ''); ?></td>
                        <td><?php echo $h($row['customer'] ?? ''); ?></td>
                        <td class="num"><?php echo psFxrOne($conn, $fxR, $row['currency'] ?? null, $row['totalz'] ?? '0', $row['base_total'] ?? null, ['rate' => (string)($row['fx_rate'] ?? '')]); ?></td>
                        <td><?php echo $h($row['date_'] ?? ''); ?></td>
                        <td><?php echo $h($row['cashier'] ?? ''); ?></td>
                        <td><?php echo $h($row['method'] ?? ''); ?></td>
                        <td><?php echo $h($row['status'] ?? ''); ?></td>
                        <td class="nowrap"><?php echo $reprintCell($row); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="<?php echo 8 + ($showOrderCol ? 1 : 0) + ($showDineCol ? 1 : 0); ?>">No receipts found.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
<?php else: ?>
    <?php
    $presets = psSalesStatementPresets();
    $presetDates = [];
    foreach (array_keys($presets) as $pk) {
        if ($pk !== 'custom' && ($pr = psSalesStatementPresetRange($pk))) {
            $presetDates[$pk] = $pr;
        }
    }
    $branchOptions = $isAdmin && function_exists('psBranchAuthorisedRegisteredNames') ? psBranchAuthorisedRegisteredNames($conn) : [];
    $currencyOptions = $sst['currencies'] ?? [];
    $cur = static fn(string $k) => (string)($sst[$k] ?? '');
    ?>
    <section class="ps-card ps-sst-filters" aria-label="Sales report filters">
        <form method="get" action="all_receipts.php" class="filter-form" id="sstForm">
            <div>
                <label for="sst_period">Period</label>
                <select id="sst_period" name="period">
                    <?php foreach ($presets as $pk => $pl): ?>
                        <option value="<?php echo $h($pk); ?>"<?php echo ($sst['period'] ?? 'today') === $pk ? ' selected' : ''; ?>
                            <?php if (isset($presetDates[$pk])): ?> data-from="<?php echo $h($presetDates[$pk][0]); ?>" data-to="<?php echo $h($presetDates[$pk][1]); ?>"<?php endif; ?>><?php echo $h($pl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="sst_from">Start date</label>
                <input type="date" id="sst_from" name="from_date" value="<?php echo $h($sst['from_date'] ?? ($_GET['from_date'] ?? '')); ?>">
            </div>
            <div>
                <label for="sst_to">End date</label>
                <input type="date" id="sst_to" name="to_date" value="<?php echo $h($sst['to_date'] ?? ($_GET['to_date'] ?? '')); ?>">
            </div>
            <?php if ($isAdmin && $branchOptions): ?>
            <div>
                <label for="sst_branch">Branch</label>
                <select id="sst_branch" name="branch">
                    <option value="__all__"<?php echo !empty($sst['all_branches']) ? ' selected' : ''; ?>>All branches</option>
                    <?php foreach ($branchOptions as $bn): ?>
                        <option value="<?php echo $h($bn); ?>"<?php echo empty($sst['all_branches']) && $cur('branch') === $bn ? ' selected' : ''; ?>><?php echo $h(function_exists('psBranchLabelText') ? psBranchLabelText($bn) : $bn); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label for="sst_method">Payment method</label>
                <select id="sst_method" name="method">
                    <?php foreach (psSalesStatementMethods() as $mk => $ml): ?>
                        <option value="<?php echo $h($mk); ?>"<?php echo $cur('method') === (string)$mk ? ' selected' : ''; ?>><?php echo $h($ml); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (count($currencyOptions) > 1): ?>
            <div>
                <label for="sst_currency">Currency</label>
                <select id="sst_currency" name="currency">
                    <option value="">All currencies</option>
                    <?php foreach ($currencyOptions as $cc): ?>
                        <option value="<?php echo $h($cc); ?>"<?php echo $cur('currency') === $cc ? ' selected' : ''; ?>><?php echo $h($cc); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label for="sst_status">Sales</label>
                <select id="sst_status" name="status">
                    <?php foreach (psSalesStatementStatuses() as $sk => $sl): ?>
                        <option value="<?php echo $h($sk); ?>"<?php echo ($sst['sst_status'] ?? 'all') === $sk ? ' selected' : ''; ?>><?php echo $h($sl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="sst_q">Receipt or customer</label>
                <input type="search" id="sst_q" name="q" value="<?php echo $h($sst['q'] ?? ($_GET['q'] ?? '')); ?>" placeholder="Receipt no. or name">
            </div>
            <div class="ps-sst-actions">
                <button type="submit" class="ps-btn ps-btn-default">Generate report</button>
                <a class="ps-btn ps-btn-outline" href="all_receipts.php">Reset filters</a>
            </div>
        </form>
    </section>

    <?php if ($sstError !== ''): ?>
        <div class="ps-alert ps-alert-destructive"><?php echo $h($sstError); ?></div>
    <?php elseif ($sst !== null && $sstSum !== null): ?>
        <?php $q = psSalesStatementQuery($sst); ?>
        <div class="ps-sst-head">
            <p class="ps-sst-period"><strong><?php echo $h(date('j M Y', strtotime($sst['from_date'])) . ' – ' . date('j M Y', strtotime($sst['to_date']))); ?></strong>
                <span class="ps-muted">· <?php echo !empty($sst['all_branches']) ? 'All branches' : $h(function_exists('psBranchLabelText') ? psBranchLabelText($sst['branch']) : $sst['branch']); ?></span></p>
            <div class="ps-sst-export" aria-label="Download this report">
                <span class="ps-muted">Download:</span>
                <a class="ps-btn ps-btn-outline ps-btn-sm" href="?<?php echo $h(http_build_query($q + ['export' => 'pdf'])); ?>">PDF</a>
                <a class="ps-btn ps-btn-outline ps-btn-sm" href="?<?php echo $h(http_build_query($q + ['export' => 'xlsx'])); ?>">Excel</a>
                <a class="ps-btn ps-btn-outline ps-btn-sm" href="?<?php echo $h(http_build_query($q + ['export' => 'csv'])); ?>">CSV</a>
            </div>
        </div>

        <?php if (!$sstSum['by_currency']): ?>
            <div class="ps-card" style="padding:16px">No sales for these filters.</div>
        <?php endif; ?>
        <?php foreach ($sstSum['by_currency'] as $c): $cu = $c['currency']; ?>
            <div class="ps-kpi-grid ps-sst-kpis" aria-label="Totals in <?php echo $h($cu); ?>">
                <div class="ps-kpi"><div class="ps-kpi-label">Total sales (<?php echo $h($cu); ?>)</div><div class="ps-kpi-value"><?php echo $money($c['total'], $cu); ?></div>
                    <div class="ps-kpi-sub">Sales less refunds: <?php echo $money($c['net'], $cu); ?></div></div>
                <div class="ps-kpi"><div class="ps-kpi-label">Transactions</div><div class="ps-kpi-value"><?php echo (int)$c['txn_count']; ?></div></div>
                <div class="ps-kpi"><div class="ps-kpi-label">Items sold</div><div class="ps-kpi-value"><?php echo $h($c['items']); ?></div></div>
                <div class="ps-kpi"><div class="ps-kpi-label">Average sale</div><div class="ps-kpi-value"><?php echo $money($c['avg'], $cu); ?></div></div>
                <div class="ps-kpi"><div class="ps-kpi-label">Refunds</div><div class="ps-kpi-value"><?php echo $money($c['refunds'], $cu); ?></div>
                    <div class="ps-kpi-sub"><?php echo (int)$c['refund_count']; ?> processed in the period</div></div>
                <div class="ps-kpi"><div class="ps-kpi-label">Tax</div><div class="ps-kpi-value"><?php echo $money($c['tax'], $cu); ?></div>
                    <div class="ps-kpi-sub">Discounts: <?php echo $money($c['discount'], $cu); ?></div></div>
            </div>
        <?php endforeach; ?>
        <?php if (!empty($sstSum['base']['multi'])): ?>
            <p class="ps-field-hint">Each currency is totalled on its own. All currencies together, in <?php echo $h($sstSum['base']['currency']); ?> at the rate stored with each sale:
                <strong><?php echo $money($sstSum['base']['total'], $sstSum['base']['currency']); ?></strong><?php echo (int)$sstSum['base']['missing'] > 0 ? ' (' . (int)$sstSum['base']['missing'] . ' sale(s) without a stored rate left out)' : ''; ?>.</p>
        <?php endif; ?>
        <?php if ((int)$sstSum['legacy_count'] > 0 && $sst['sst_status'] === 'all'): ?>
            <p class="ps-field-hint">Includes <?php echo (int)$sstSum['legacy_count']; ?> older sale(s) recorded before payment methods were tracked — shown as “Not recorded”.</p>
        <?php endif; ?>

        <?php if (count($sstSum['months']) > 1): ?>
        <details class="ps-card ps-sst-months">
            <summary><strong>Sales by month</strong></summary>
            <div class="ps-table-wrap">
                <table class="ps-table">
                    <thead><tr><th>Month</th><th>Currency</th><th class="num">Transactions</th><th class="num">Total sales</th></tr></thead>
                    <tbody>
                    <?php foreach ($sstSum['months'] as $mo): ?>
                        <tr><td><?php echo $h($mo['label']); ?></td><td><?php echo $h($mo['currency']); ?></td><td class="num"><?php echo (int)$mo['txn_count']; ?></td><td class="num"><?php echo $money($mo['total'], $mo['currency']); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <div class="ps-table-wrap">
        <table class="ps-table ps-sst-table">
            <thead>
                <tr>
                    <?php if ($showOrderCol): ?><th>Order</th><?php endif; ?>
                    <?php if ($showDineCol): ?><th>Sit in / Take away</th><?php endif; ?>
                    <th>Receipt</th><th>Date &amp; time</th><th>Customer</th><th class="num">Items</th><th>Payment</th><th>Currency</th>
                    <th class="num">Subtotal</th><th class="num">Discount</th><th class="num">Tax</th><th class="num">Total</th><th>Status</th><th>Reprint</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($receipts_data): ?>
                <?php foreach ($receipts_data as $row): $cu = (string)$row['sale_cur']; ?>
                    <tr>
                        <?php if ($showOrderCol): ?><td class="nowrap"><strong><?php echo $h($row['order_no'] ?? ''); ?></strong></td><?php endif; ?>
                        <?php if ($showDineCol): ?><td class="nowrap"><?php echo $h(psDineOptionLabel($row['dine_option'] ?? null)); ?></td><?php endif; ?>
                        <td class="nowrap"><?php echo $h($row['invoice_number']); ?><?php echo !empty($sst['all_branches']) ? '<br><small class="ps-muted">' . $h(function_exists('psBranchLabelText') ? psBranchLabelText($row['branch']) : $row['branch']) . '</small>' : ''; ?></td>
                        <td class="nowrap"><?php echo $h($row['sale_date']); ?></td>
                        <td><?php echo $h($row['customer_display']); ?></td>
                        <td class="num"><?php echo $h($row['items']); ?></td>
                        <td><?php echo $h($row['method_label']); ?></td>
                        <td><?php echo $h($cu); ?></td>
                        <td class="num"><?php echo $money($row['subtotal'], $cu); ?></td>
                        <td class="num"><?php echo (float)$row['discount'] > 0 ? $money($row['discount'], $cu) : '<span class="ps-muted">—</span>'; ?></td>
                        <td class="num"><?php echo $row['tax_value'] === null ? '<span class="ps-muted" title="Tax not recorded on this sale">—</span>' : $money($row['tax_value'], $cu); ?></td>
                        <td class="num"><strong><?php echo $money($row['total_value'], $cu); ?></strong></td>
                        <td><span class="ps-sst-status ps-sst-<?php echo $h(strtolower(str_replace(' ', '-', $row['status_label']))); ?>"><?php echo $h($row['status_label']); ?></span><?php
                            echo $row['status_label'] === 'Partly refunded' ? '<br><small class="ps-muted">' . $money($row['refunded'], $cu) . ' back</small>' : ''; ?></td>
                        <td class="nowrap"><?php echo $reprintCell($row); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="<?php echo 12 + ($showOrderCol ? 1 : 0) + ($showDineCol ? 1 : 0); ?>">No sales for these filters.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if ($sstPages > 1): ?>
            <nav class="ps-sst-pages" aria-label="Pages">
                <?php if ($sstPage > 1): ?><a class="ps-btn ps-btn-outline ps-btn-sm" href="?<?php echo $h(http_build_query($q + ['page' => $sstPage - 1])); ?>">← Newer</a><?php endif; ?>
                <span>Page <?php echo $sstPage; ?> of <?php echo $sstPages; ?> · <?php echo (int)$sstSum['txn_count']; ?> sales</span>
                <?php if ($sstPage < $sstPages): ?><a class="ps-btn ps-btn-outline ps-btn-sm" href="?<?php echo $h(http_build_query($q + ['page' => $sstPage + 1])); ?>">Older →</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
    <script>
    (function () {
        var form = document.getElementById('sstForm');
        if (!form) return;
        var period = document.getElementById('sst_period'), from = document.getElementById('sst_from'), to = document.getElementById('sst_to');
        // A quick range fills in its dates; typing a date switches the period to Custom.
        period.addEventListener('change', function () {
            var o = period.options[period.selectedIndex];
            if (o.dataset.from) { from.value = o.dataset.from; to.value = o.dataset.to; }
        });
        [from, to].forEach(function (el) { el.addEventListener('change', function () { period.value = 'custom'; }); });
        // Dates are only sent for Custom (the server works out every quick range itself).
        form.addEventListener('submit', function () {
            var custom = period.value === 'custom';
            from.disabled = !custom; to.disabled = !custom;
            setTimeout(function () { from.disabled = false; to.disabled = false; }, 0);
        });
    })();
    </script>
<?php endif; ?>
<?php echo psReprintDialogHtml(); ?>
<?php ps_close(); mysqli_close($conn); ?>
</body>
</html>
