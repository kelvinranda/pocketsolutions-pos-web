<?php
/**
 * 2026-12-07 — Restaurant tabs for the phone app (waiters ordering at the table).
 *
 * POST JSON { action, branch, ... } with the phone's sign-in token (Authorization: Bearer … or X-Auth-Token — the
 * mobile_tokens table the phone API writes; web, tills and phones share one database). Every change runs through the
 * same includes/tabs.php functions as the web and the tills, idempotent on the phone's own action_id. The phone acts
 * as the web holder ("WEB"). Voids, quantity changes and moves need the user's role permission, or a supervisor's
 * login and password sent with the request (approver_login / approver_password): the action is then done as them,
 * as on the Windows till. Finalising stays on the till / web.
 */
define('PS_SALE_LIBRARY', true);
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'POST';
require dirname(__DIR__, 2) . '/pockets_config.php';
require_once dirname(__DIR__, 2) . '/submit_sale2.php';
require_once dirname(__DIR__, 2) . '/includes/security.php';
require_once dirname(__DIR__, 2) . '/includes/role_permissions.php';
require_once dirname(__DIR__, 2) . '/includes/tabs.php';
require_once dirname(__DIR__, 2) . '/includes/till_session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = static function (array $r, int $code = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $out(['ok' => false, 'error' => 'Use POST.'], 405);
}
$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    $out(['ok' => false, 'error' => 'The server database is not available.'], 500);
}
mysqli_report(MYSQLI_REPORT_OFF);
mysqli_set_charset($conn, 'utf8mb4');

$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = $_POST;
}
$p = static fn(string $k, string $d = ''): string => trim((string)($body[$k] ?? $d));

// ---- who: the phone's sign-in token (same table as the phone API) → the user, fresh from users
$token = '';
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
    $token = $m[1];
}
if ($token === '') {
    $token = trim((string)($_SERVER['HTTP_X_AUTH_TOKEN'] ?? ''));
}
if ($token === '' || strlen($token) > 64) {
    $out(['ok' => false, 'error' => 'Please sign in again.', 'code' => 'auth'], 401);
}
$st = mysqli_prepare($conn, 'SELECT cashier, company FROM mobile_tokens WHERE token = ? AND expires_at > NOW() LIMIT 1');
$tok = null;
if ($st) {
    mysqli_stmt_bind_param($st, 's', $token);
    mysqli_stmt_execute($st);
    $tok = mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
    mysqli_stmt_close($st);
}
if (!$tok) {
    $out(['ok' => false, 'error' => 'Please sign in again.', 'code' => 'auth'], 401);
}
$look = psSecurityLookupUserByEmail($conn, (string)$tok['cashier']);
$user = !empty($look['ok']) ? $look['user'] : null;
if (!$user || psSecurityUserIsLocked($user)) {
    $out(['ok' => false, 'error' => 'This account is locked or removed.', 'code' => 'auth'], 401);
}
$company = trim((string)($user['company_name'] ?? $tok['company'] ?? ''));
$level = trim((string)($user['level'] ?? ''));
if ($company === '' || psSecurityIsKitchenLevel($level)) {
    $out(['ok' => false, 'error' => 'Your role cannot use tabs on the phone.'], 403);
}

// ---- where: the branch the phone is working in, one of this company's branches
$branch = $p('branch');
// Branches carry their company where the registry has that column (as psBranchRegisteredNames); older databases do not.
$hasCo = ($cc = mysqli_query($conn, "SHOW COLUMNS FROM branchies LIKE 'company_name'")) && mysqli_num_rows($cc) > 0;
$bs = mysqli_prepare($conn, $hasCo
    ? 'SELECT branch_name FROM branchies WHERE branch_name = ? AND company_name = ? LIMIT 1'
    : 'SELECT branch_name FROM branchies WHERE branch_name = ? LIMIT 1');
$bRow = null;
if ($bs) {
    if ($hasCo) {
        mysqli_stmt_bind_param($bs, 'ss', $branch, $company);
    } else {
        mysqli_stmt_bind_param($bs, 's', $branch);
    }
    if (@mysqli_stmt_execute($bs)) {
        $bRow = mysqli_fetch_assoc(mysqli_stmt_get_result($bs)) ?: null;
    }
    mysqli_stmt_close($bs);
}
if ($branch === '' || !$bRow) {
    $out(['ok' => false, 'error' => 'Choose one of your company\'s branches first.']);
}
$branch = (string)$bRow['branch_name'];

// Cash goes into this user's open till session at this branch (a phone till synced to the web, or the web till).
$sessionId = 0;
$act0 = tillFetchActive($conn, ['id' => (int)($user['id'] ?? 0), 'email' => (string)$user['email']], false);
if (!empty($act0['row']) && strcasecmp(trim((string)($act0['row']['branch'] ?? $branch)), $branch) === 0) {
    $sessionId = (int)$act0['row']['id'];
}
$_SESSION = ['the_company' => $company, 'logger' => (string)$user['email'], 'level' => $level]; // permission helpers read these
$ctx = ['company' => $company, 'branch' => $branch, 'user' => (string)$user['email'], 'level' => $level,
    'holder' => PS_TAB_HOLDER_WEB, 'till_session_id' => $sessionId, 'source' => 'PHONE'];

if (!psTabsEnsureSchema($conn)) {
    $out(['ok' => false, 'error' => 'Tabs are not available.'], 500);
}
$a = $p('action');
if (!psTabsEnabled($conn, $company)) {
    $out(['ok' => false, 'enabled' => false, 'error' => 'Tabs are turned off for this company. An admin turns them on on the web (Receipts → Receipt settings).']);
}
$tab = strtolower($p('tab'));
$act = strtolower($p('action_id'));

/** An action that needs a permission this user lacks is done as the supervisor who signed in for it. */
$asApprover = static function (string $key) use ($conn, $ctx, $p, $company, $out): array {
    if (psTabMay($ctx, $key, $conn)) {
        return $ctx;
    }
    $login = $p('approver_login');
    $pass = (string)($GLOBALS['body']['approver_password'] ?? '');
    if ($login === '' || $pass === '') {
        $out(['ok' => false, 'needs_approver' => true, 'error' => $key === 'tabs_reopen' ? 'A manager must approve this.' : 'A supervisor must approve this.']);
    }
    $l = psSecurityLookupUserByEmail($conn, $login);
    $u = !empty($l['ok']) ? $l['user'] : null;
    $okPw = $u ? psSecurityVerifyPassword((string)($u['password'] ?? ''), $pass) : ['ok' => false];
    if (!$u || empty($okPw['ok']) || psSecurityUserIsLocked($u) || strcasecmp(trim((string)$u['company_name']), $company) !== 0) {
        $out(['ok' => false, 'needs_approver' => true, 'error' => 'The approver sign-in is not right.']);
    }
    $actx = $ctx;
    $actx['user'] = (string)$u['email'];
    $actx['level'] = trim((string)$u['level']);
    if (!psTabMay($actx, $key, $conn)) {
        $out(['ok' => false, 'needs_approver' => true, 'error' => 'That person may not approve this.']);
    }
    return $actx;
};

/** A tab as the phone shows it: texts to display and cents for sums. */
$view = static function (array $loaded) use ($conn, $ctx): array {
    $t = $loaded['tab'];
    $cur = (string)$t['currency'];
    $m = static fn($c) => psFxFormat($conn, psMoneyFromCents((int)$c), $cur);
    $tot = $loaded['totals'];
    return [
        'uuid' => $t['uuid'], 'tab_no' => $t['tab_no'], 'status' => $t['status'], 'currency' => $cur,
        'table_id' => $t['table_id'] !== null ? (int)$t['table_id'] : 0,
        'table' => $t['table_no'] ? ($t['table_no'] . ($t['table_name'] && strcasecmp((string)$t['table_name'], (string)$t['table_no']) !== 0 ? ' · ' . $t['table_name'] : '')) : 'Walk-in',
        'customer' => (string)$t['customer_name'], 'waiter' => (string)$t['waiter'], 'opened_at' => (string)$t['opened_at'],
        'guest_count' => (int)($t['guest_count'] ?? 0), 'held_here' => strcasecmp((string)$t['holder'], PS_TAB_HOLDER_WEB) === 0,
        'holder_label' => psTabHolderLabel((string)$t['holder']),
        'lines' => array_map(static fn($l) => ['uuid' => $l['uuid'], 'product' => $l['product'], 'quantity' => $l['quantity'], 'unit' => (string)$l['sell_unit'],
            'line_text' => $m($l['line_cents']), 'status' => $l['status'], 'round' => (int)$l['round_no'], 'note' => (string)($l['note'] ?? ''),
            'settled' => $l['settlement_id'] !== null, 'void_reason' => (string)($l['void_reason'] ?? ''),
            'kitchen_status' => strtoupper(trim((string)($l['kitchen_status'] ?? ''))) ?: 'QUEUED'], $loaded['lines']),
        'payments' => array_map(static fn($x) => ['uuid' => $x['uuid'], 'slip' => $x['slip_no'], 'method' => psPaymentMethodLabel($x['method']),
            'given_text' => psFxFormat($conn, psMoneyFromCents((int)$x['amount_cents']), (string)$x['currency']), 'apply_text' => $m($x['apply_cents']),
            'tip_text' => (int)$x['tip_cents'] > 0 ? $m($x['tip_cents']) : '', 'tip_waiter' => (string)($x['tip_waiter'] ?? ''), 'status' => $x['status']], $loaded['payments']),
        'totals' => ['items' => (int)$tot['items'], 'total_cents' => (int)$tot['total_cents'], 'balance_cents' => (int)$tot['balance_cents'],
            'gross_text' => $m($tot['gross_cents']), 'discount_text' => (int)$tot['discount_cents'] > 0 ? $m($tot['discount_cents']) : '',
            'total_text' => $m($tot['total_cents']), 'paid_text' => $m($tot['paid_cents']), 'tip_text' => (int)$tot['tip_cents'] > 0 ? $m($tot['tip_cents']) : '',
            'balance_text' => $m($tot['balance_cents'])],
        'may' => ['manage' => psTabMay($ctx, 'tabs_manage', $conn), 'move' => psTabMay($ctx, 'tabs_move', $conn), 'cash' => $ctx['till_session_id'] > 0],
    ];
};
$withTab = static function (array $r) use ($conn, $ctx, $tab, $view, $out): void {
    if (!empty($r['ok'])) {
        $loaded = psTabLoad($conn, $ctx, (string)($r['tab_uuid'] ?? $tab));
        if (!empty($loaded['ok'])) {
            $r['tab'] = $view($loaded);
        }
    }
    $out($r);
};

switch ($a) {
    case 'board':
        $list = psTabList($conn, $ctx, ['q' => $p('q'), 'closed' => false]);
        require_once dirname(__DIR__, 2) . '/includes/cash_controls.php';
        $currencies = array_keys(psFxCompanyCurrencies($conn, $company));
        $out(['ok' => true, 'enabled' => true, 'me' => $ctx['user'], 'level' => $level,
            'is_waiter' => psSecurityIsWaiterLevel($level), 'cash' => $sessionId > 0,
            'base' => psFxBase($conn, $company), 'currencies' => psCompanySplitCurrency($conn, $company) ? $currencies : [psFxBase($conn, $company)],
            'waiters' => psTabWaiters($conn, $company, $branch, $ctx['user']),
            'tables' => array_map(static fn($t) => ['id' => (int)$t['id'], 'no' => (string)$t['table_no'], 'name' => (string)$t['name'], 'state' => (string)$t['state']],
                psTabTables($conn, $company, $branch)),
            'tabs' => array_map(static fn($t) => ['uuid' => $t['uuid'], 'tab_no' => $t['tab_no'], 'status' => $t['status'], 'currency' => $t['currency'],
                'table' => $t['table_no'] ? (string)$t['table_no'] . ($t['table_name'] && strcasecmp((string)$t['table_name'], (string)$t['table_no']) !== 0 ? ' · ' . $t['table_name'] : '') : 'Walk-in',
                'table_id' => (int)$t['table_id'], 'customer' => (string)$t['customer_name'], 'waiter' => (string)$t['waiter'], 'opened_at' => (string)$t['opened_at'],
                'guest_count' => (int)($t['guest_count'] ?? 0),
                'total_text' => psFxFormat($conn, psMoneyFromCents((int)$t['total_cents']), (string)$t['currency']),
                'balance_text' => psFxFormat($conn, psMoneyFromCents((int)$t['balance_cents']), (string)$t['currency']),
                'balance_cents' => (int)$t['balance_cents']], $list),
        ]);
        // no break
    case 'load':
        $loaded = psTabLoad($conn, $ctx, $tab);
        $out(empty($loaded['ok']) ? $loaded : ['ok' => true, 'tab' => $view($loaded)]);
        // no break
    case 'open':
        $withTab(psTabOpen($conn, $ctx, ['uuid' => $act, 'table_id' => (int)$p('table_id', '0'), 'customer_name' => $p('customer_name'),
            'waiter' => $p('waiter', $ctx['user']), 'currency' => $p('currency'), 'guest_count' => (int)$p('guest_count', '0')]));
        // no break
    case 'set_guests':
        $withTab(psTabSetGuests($conn, $ctx, $tab, $act, (int)$p('guest_count', '0')));
        // no break
    case 'add':
        $items = $body['items'] ?? [];
        $withTab(psTabAddItems($conn, $ctx, $tab, $act, is_array($items) ? $items : []));
        // no break
    case 'void':
        $withTab(psTabVoidLine($conn, $asApprover('tabs_manage'), $tab, $act, $p('line'), $p('reason')));
        // no break
    case 'qty':
        $withTab(psTabChangeQty($conn, $asApprover('tabs_manage'), $tab, $act, $p('line'), $p('new_line') !== '' ? strtolower($p('new_line')) : psTabUuid(), $p('quantity'), $p('reason')));
        // no break
    case 'transfer':
        $withTab(psTabTransfer($conn, $asApprover('tabs_move'), $tab, $act, (int)$p('table_id', '0')));
        // no break
    case 'pay':
        $withTab(psTabReceivePayment($conn, $ctx, $tab, ['uuid' => $act, 'method' => $p('method'), 'currency' => $p('currency'), 'amount' => $p('amount'),
            'apply' => $p('apply'), 'tip' => $p('tip'), 'tip_percent' => $p('tip_percent'), 'tip_waiter' => $p('tip_waiter'), 'reference' => $p('reference')]));
        // no break
    case 'takeover':
        $withTab(psTabTakeOver($conn, $ctx, $tab, $act));
        // no break
    case 'bill':
        $out(psTabBillText($conn, $ctx, $tab));
        // no break
    case 'slip':
        $out(psTabSlipText($conn, $ctx, $tab, $p('payment')));
        // no break
    case 'kitchen_board':
        $out(['ok' => true, 'tickets' => psTabKitchenBoard($conn, $ctx, $p('course'))]);
        // no break
    case 'bump_kitchen':
        $out(psTabBumpKitchen($conn, $ctx, $tab, $act, $p('line'), $p('kitchen_status')));
        // no break
    default:
        $out(['ok' => false, 'error' => 'That is not available on the phone.'], 400);
}
