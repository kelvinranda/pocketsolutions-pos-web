<?php
/**
 * 2026-12-04 — Restaurant / bar tabs: the web's JSON endpoint (POST + CSRF). Every change carries the device's own
 * action id, so a retry or double click changes nothing (includes/tabs.php). Permissions are checked there, per action.
 */
define('PS_SALE_LIBRARY', true);
require 'session_check.php';
require 'pockets_config.php';
require_once __DIR__ . '/submit_sale2.php';
require_once __DIR__ . '/includes/tabs.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$out = static function (array $r, int $code = 200): void {
    http_response_code($code);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
};
$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    $out(['ok' => false, 'error' => 'The server database is not available.'], 500);
}
mysqli_report(MYSQLI_REPORT_OFF);
mysqli_set_charset($conn, 'utf8mb4');
if (trim((string)($_SESSION['logger'] ?? '')) === '') {
    $out(['ok' => false, 'error' => 'Please sign in again.'], 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !psCsrfValidate()) {
    $out(['ok' => false, 'error' => 'Invalid security token. Reload and try again.'], 400);
}
if (function_exists('psPlatformIsActing') && (psPlatformIsActing() || psPlatformSessionIsSuperAdmin())) {
    $out(['ok' => false, 'error' => 'Tabs are for the company\'s own staff.'], 403);
}
if (!psTabsEnsureSchema($conn)) {
    $out(['ok' => false, 'error' => 'Tabs are not available.'], 500);
}
$ctx = psTabCtxWeb($conn);
if ($ctx['branch'] === '') {
    $out(['ok' => false, 'error' => 'Choose a working branch first.']);
}
$a = (string)($_POST['action'] ?? '');
// 2026-12-06: the Kitchen role reads the board and bumps items — nothing else (no orders, money or tables).
if (strcasecmp(trim((string)($_SESSION['level'] ?? '')), 'kitchen') === 0 && !in_array($a, ['kitchen_board', 'bump_kitchen'], true)) {
    $out(['ok' => false, 'error' => 'The Kitchen role can only use the Kitchen board.'], 403);
}
// 2026-12-07: waiters take payments and tips but do not finalise, reopen or set up tables.
if (strcasecmp(trim((string)($_SESSION['level'] ?? '')), 'waiter') === 0 && in_array($a, ['settle', 'reopen', 'set_enabled', 'table_save'], true)) {
    $out(['ok' => false, 'error' => 'A cashier or supervisor does this.'], 403);
}
if ($a !== 'set_enabled' && !psTabsEnabled($conn, $ctx['company'])) {
    $out(['ok' => false, 'error' => 'Tabs are turned off for this company (Receipts page, Receipt settings).']);
}
$p = static fn(string $k, string $d = ''): string => trim((string)($_POST[$k] ?? $d));
$tab = $p('tab');
$act = strtolower($p('action_id'));

/** A tab as the screens need it (money as cents + formatted text). */
$view = static function (array $loaded) use ($conn): array {
    $t = $loaded['tab'];
    $cur = (string)$t['currency'];
    $m = static fn($c) => psFxFormat($conn, psMoneyFromCents((int)$c), $cur);
    $tot = $loaded['totals'];
    return [
        'uuid' => $t['uuid'], 'tab_no' => $t['tab_no'], 'status' => $t['status'], 'currency' => $cur, 'holder' => $t['holder'],
        'holder_label' => psTabHolderLabel((string)$t['holder']), 'table_id' => $t['table_id'] !== null ? (int)$t['table_id'] : 0,
        'table' => $t['table_no'] ? ($t['table_no'] . ($t['table_name'] ? ' · ' . $t['table_name'] : '')) : 'Walk-in',
        'customer' => $t['customer_name'], 'waiter' => $t['waiter'], 'opened_at' => $t['opened_at'], 'opened_by' => $t['opened_by'],
        'guest_count' => (int)($t['guest_count'] ?? 0),
        'discount_reason' => $t['discount_reason'], 'merged' => !empty($t['merged_into']), 'cancel_reason' => (string)($t['cancel_reason'] ?? ''),
        'lines' => array_map(static fn($l) => ['uuid' => $l['uuid'], 'product' => $l['product'], 'quantity' => $l['quantity'], 'unit' => $l['sell_unit'],
            'unit_text' => $m($l['unit_cents']), 'line_text' => $m($l['line_cents']), 'status' => $l['status'], 'round' => (int)$l['round_no'],
            'settled' => $l['settlement_id'] !== null, 'added_by' => $l['added_by'], 'added_at' => $l['added_at'], 'void_reason' => $l['void_reason'],
            'note' => (string)($l['note'] ?? ''), 'course' => (string)($l['course'] ?? ''),
            'kitchen_status' => (($ks = strtoupper(trim((string)($l['kitchen_status'] ?? '')))) !== '' ? $ks : ($l['status'] === 'ACTIVE' && $l['settlement_id'] === null ? 'QUEUED' : ''))], $loaded['lines']),
        'payments' => array_map(static fn($x) => ['uuid' => $x['uuid'], 'slip' => $x['slip_no'], 'method' => psPaymentMethodLabel($x['method']),
            'currency' => $x['currency'], 'given_text' => psFxFormat($conn, psMoneyFromCents((int)$x['amount_cents']), (string)$x['currency']),
            'apply_text' => $m($x['apply_cents']), 'tip_text' => (int)$x['tip_cents'] > 0 ? $m($x['tip_cents']) : '', 'tip_waiter' => (string)($x['tip_waiter'] ?? ''), 'status' => $x['status'],
            'settled' => $x['settlement_id'] !== null, 'by' => $x['received_by'], 'at' => $x['received_at'], 'reference' => $x['reference']], $loaded['payments']),
        'settlements' => array_map(static fn($s) => ['invoice' => $s['invoice_number'], 'at' => $s['settled_at'], 'by' => $s['settled_by']], $loaded['settlements']),
        'totals' => $tot + ['gross_text' => $m($tot['gross_cents']), 'discount_text' => $m($tot['discount_cents']),
            'tax_text' => $tot['tax_cents'] !== null ? $m($tot['tax_cents']) : '', 'total_text' => $m($tot['total_cents']), 'paid_text' => $m($tot['paid_cents']),
            'tip_text' => $m($tot['tip_cents']), 'balance_text' => $m($tot['balance_cents'])],
        'may' => ['manage' => psTabMay(psTabCtxWeb($conn), 'tabs_manage', $conn), 'move' => psTabMay(psTabCtxWeb($conn), 'tabs_move', $conn),
            'reopen' => psTabMay(psTabCtxWeb($conn), 'tabs_reopen', $conn), 'holder' => strcasecmp((string)$t['holder'], PS_TAB_HOLDER_WEB) === 0],
    ];
};
$withTab = static function (array $r) use ($conn, $ctx, $tab, $view, $out): void {
    if (!empty($r['ok'])) {
        $u = (string)($r['tab_uuid'] ?? $tab);
        $loaded = psTabLoad($conn, $ctx, $u);
        if (!empty($loaded['ok'])) {
            $r['tab'] = $view($loaded);
        }
    }
    $out($r);
};

switch ($a) {
    case 'set_enabled':
        $out(psTabsSetEnabled($conn, $p('on') === '1', $ctx['user']));
        // no break
    case 'board':
        $list = psTabList($conn, $ctx, ['q' => $p('q'), 'closed' => $p('closed') === '1']);
        $out(['ok' => true,
            'tables' => array_map(static fn($t) => ['id' => (int)$t['id'], 'no' => $t['table_no'], 'name' => $t['name'], 'description' => $t['description'],
                'state' => $t['state'], 'tab' => $t['open_tab']], psTabTables($conn, $ctx['company'], $ctx['branch'])),
            'tabs' => array_map(static fn($t) => ['uuid' => $t['uuid'], 'tab_no' => $t['tab_no'], 'status' => $t['status'], 'merged' => !empty($t['merged_into']), 'currency' => $t['currency'],
                'table' => $t['table_no'] ? $t['table_no'] . ($t['table_name'] ? ' · ' . $t['table_name'] : '') : 'Walk-in', 'table_id' => (int)$t['table_id'],
                'customer' => $t['customer_name'], 'waiter' => $t['waiter'], 'opened_at' => $t['opened_at'], 'guest_count' => (int)($t['guest_count'] ?? 0),
                'holder_label' => psTabHolderLabel((string)$t['holder']),
                'total_text' => psFxFormat($conn, psMoneyFromCents((int)$t['total_cents']), (string)$t['currency']),
                'paid_text' => psFxFormat($conn, psMoneyFromCents((int)$t['paid_cents']), (string)$t['currency']),
                'balance_text' => psFxFormat($conn, psMoneyFromCents((int)$t['balance_cents']), (string)$t['currency']),
                'balance_cents' => (int)$t['balance_cents']], $list),
            'may' => ['move' => psTabMay($ctx, 'tabs_move', $conn)],
        ]);
        // no break
    case 'load':
        $loaded = psTabLoad($conn, $ctx, $tab);
        $out(empty($loaded['ok']) ? $loaded : ['ok' => true, 'tab' => $view($loaded)]);
        // no break
    case 'open':
        $withTab(psTabOpen($conn, $ctx, ['uuid' => $act, 'table_id' => (int)$p('table_id', '0'), 'customer_name' => $p('customer_name'),
            'customer_master_id' => (int)$p('customer_master_id', '0'), 'waiter' => $p('waiter', $ctx['user']), 'currency' => $p('currency'), 'notes' => $p('notes'),
            'guest_count' => (int)$p('guest_count', '0')]));
        // no break
    case 'set_guests':
        $withTab(psTabSetGuests($conn, $ctx, $tab, $act, (int)$p('guest_count', '0')));
        // no break
    case 'kitchen_board':
        $out(['ok' => true, 'tickets' => psTabKitchenBoard($conn, $ctx, $p('course'))]);
        // no break
    case 'bump_kitchen':
        $out(psTabBumpKitchen($conn, $ctx, $tab, $act, $p('line'), $p('kitchen_status')));
        // no break
    case 'add':
        $items = json_decode((string)($_POST['items'] ?? ''), true);
        $withTab(psTabAddItems($conn, $ctx, $tab, $act, is_array($items) ? $items : []));
        // no break
    case 'void':
        $withTab(psTabVoidLine($conn, $ctx, $tab, $act, $p('line'), $p('reason')));
        // no break
    case 'qty':
        $withTab(psTabChangeQty($conn, $ctx, $tab, $act, $p('line'), $p('new_line') !== '' ? $p('new_line') : psTabUuid(), $p('quantity'), $p('reason')));
        // no break
    case 'discount':
        $withTab(psTabSetDiscount($conn, $ctx, $tab, $act, $p('amount'), $p('reason')));
        // no break
    case 'pay':
        $withTab(psTabReceivePayment($conn, $ctx, $tab, ['uuid' => $act, 'method' => $p('method'), 'currency' => $p('currency'), 'amount' => $p('amount'),
            'apply' => $p('apply'), 'tip' => $p('tip'), 'tip_percent' => $p('tip_percent'), 'tip_waiter' => $p('tip_waiter'), 'reference' => $p('reference')]));
        // no break
    case 'reverse':
        $withTab(psTabReversePayment($conn, $ctx, $tab, $act, $p('payment'), $p('reason')));
        // no break
    case 'transfer':
        $withTab(psTabTransfer($conn, $ctx, $tab, $act, (int)$p('table_id', '0')));
        // no break
    case 'merge':
        $withTab(psTabMerge($conn, $ctx, $tab, $act, $p('from')));
        // no break
    case 'cancel':
        $withTab(psTabCancel($conn, $ctx, $tab, $act, $p('reason')));
        // no break
    case 'reopen':
        $withTab(psTabReopen($conn, $ctx, $tab, $act, $p('reason')));
        // no break
    case 'takeover':
        $withTab(psTabTakeOver($conn, $ctx, $tab, $act));
        // no break
    case 'settle':
        // The receipt is queued for the printer inside the sale, as for any sale; later copies use the reprint flow.
        $withTab(psTabSettle($conn, $ctx, $tab, $act, ['dine_option' => $p('dine_option')]));
        // no break
    case 'bill':
        $out(psTabBillText($conn, $ctx, $tab));
        // no break
    case 'slip':
        $out(psTabSlipText($conn, $ctx, $tab, $p('payment')));
        // no break
    case 'table_save':
        $out(psTabTableSave($conn, $ctx, ['id' => (int)$p('id', '0'), 'table_no' => $p('table_no'), 'name' => $p('name'), 'description' => $p('description'),
            'active' => $p('active', '1') === '1', 'sort_order' => (int)$p('sort_order', '0')]));
        // no break
    default:
        $out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
