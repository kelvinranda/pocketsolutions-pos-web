<?php
/**
 * 2026-12-04 — Restaurant / bar / hotel tabs (table service).
 *
 * A tab is a bill that stays open: items are added over time, interim bills are printed, payments (partial, split,
 * multi-currency, with tips) are taken, and when the balance is zero it is settled ONCE into an ordinary sale — one
 * invoice number, one set of stock movements, one ZIMRA fiscal receipt — through the existing sale writer
 * (psCompleteSale in submit_sale2.php). Until then nothing touches sales, stock or the invoice sequence.
 *
 * Offline-safe by design (desktop tills work offline and sync later):
 *  - Every action carries its own id (uuid) chosen by the device. An action already applied is not applied again,
 *    so a retried payment, a double click or a re-sent sync event changes nothing.
 *  - Adding items, voiding, printing and taking payments are append-only: two devices never overwrite each other.
 *  - Each tab has a HOLDER (the web, or the desktop till that opened it). Only the holder settles, transfers,
 *    merges or cancels it; another device can take it over while online.
 *
 * Money:
 *  - A tab has one currency (the till currency when it was opened); prices are snapshotted when items are added.
 *  - A payment is checked with the normal payment rules (psEvaluateTenders: rates, change only in cash, no
 *    overpaying by card). Cash goes into the receiving cashier's drawer at once: the bill part as CASH_SALE (reference
 *    TAB:<payment id>), a tip as CASH_IN (reason Tip). Settlement posts no cash again.
 *  - Tips are not sales: not on the sale lines or the fiscal receipt, no VAT, no stock. They are reported on their own.
 */

require_once __DIR__ . '/sale_payment.php';
require_once __DIR__ . '/currency.php';
require_once __DIR__ . '/cash_movement.php';
require_once __DIR__ . '/role_permissions.php';

const PS_TAB_OPEN = 'OPEN';
const PS_TAB_PART = 'PARTIALLY_PAID';
const PS_TAB_PAID = 'PAID';
const PS_TAB_CLOSED = 'CLOSED';
const PS_TAB_CANCELLED = 'CANCELLED';
const PS_TAB_HOLDER_WEB = 'WEB';

/* ================================================================== company switch */

function psTabsEnabled(mysqli $conn, ?string $company = null): bool
{
    $company = $company ?? trim((string)($_SESSION['the_company'] ?? ''));
    if ($company === '') {
        return false;
    }
    $t = mysqli_query($conn, "SHOW TABLES LIKE 'cash_control_settings'");
    if (!$t || mysqli_num_rows($t) === 0) {
        return false;
    }
    $st = mysqli_prepare($conn, "SELECT setting_value FROM cash_control_settings WHERE company_name = ? AND setting_key = 'restaurant_tabs' LIMIT 1");
    if (!$st) {
        return false;
    }
    mysqli_stmt_bind_param($st, 's', $company);
    mysqli_stmt_execute($st);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    mysqli_stmt_close($st);
    $on = $row !== null && (string)$row['setting_value'] === '1';
    if (session_status() === PHP_SESSION_ACTIVE && strcasecmp($company, trim((string)($_SESSION['the_company'] ?? ''))) === 0) {
        $_SESSION['ps_tabs_on'] = $on; // the menu shows "Tabs & Tables" only when on
        $_SESSION['ps_service_mode'] = $on ? psTabsReadServiceMode($conn, $company) : 'retail';
    }
    return $on;
}

/** Raw setting read (no tabs-enabled check — avoids recursion from psTabsEnabled). */
function psTabsReadServiceMode(mysqli $conn, string $company): string
{
    $st = mysqli_prepare($conn, "SELECT setting_value FROM cash_control_settings WHERE company_name = ? AND setting_key = 'pos_service_mode' LIMIT 1");
    if (!$st) {
        return 'mixed';
    }
    mysqli_stmt_bind_param($st, 's', $company);
    mysqli_stmt_execute($st);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    mysqli_stmt_close($st);
    $m = strtolower(trim((string)($row['setting_value'] ?? '')));
    return $m === 'restaurant' ? 'restaurant' : 'mixed';
}

/** Admin only. */
function psTabsSetEnabled(mysqli $conn, bool $on, string $by): array
{
    if (strtolower(trim((string)($_SESSION['level'] ?? ''))) !== 'admin') {
        return ['ok' => false, 'error' => 'Only an admin can change this setting.'];
    }
    $company = trim((string)($_SESSION['the_company'] ?? ''));
    if ($company === '' || !psEnsureCashControlSettingsTable($conn)) {
        return ['ok' => false, 'error' => 'The setting could not be saved.'];
    }
    $v = $on ? '1' : '0';
    $st = mysqli_prepare($conn, "INSERT INTO cash_control_settings (company_name, setting_key, setting_value, updated_by, updated_at)
        VALUES (?, 'restaurant_tabs', ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()");
    if (!$st) {
        return ['ok' => false, 'error' => 'The setting could not be saved.'];
    }
    mysqli_stmt_bind_param($st, 'sss', $company, $v, $by);
    $ok = mysqli_stmt_execute($st);
    mysqli_stmt_close($st);
    if ($ok && !$on) {
        // Tabs off: fall back to retail presentation.
        psTabsSetServiceMode($conn, 'retail', $by);
    } elseif ($ok && $on && psTabsServiceMode($conn, $company) === 'retail') {
        // First turn-on: mixed (quick sale + tabs) unless an admin already chose restaurant.
        psTabsSetServiceMode($conn, 'mixed', $by);
    }
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'The setting could not be saved.'];
}

/**
 * How the till presents itself when tabs are on: retail (tabs off), mixed (Sell home + tabs),
 * restaurant (floor / Tabs & Tables is home; quick sale stays as a side path).
 */
function psTabsServiceMode(mysqli $conn, ?string $company = null): string
{
    $company = $company ?? trim((string)($_SESSION['the_company'] ?? ''));
    if ($company === '' || !psTabsEnabled($conn, $company)) {
        return 'retail';
    }
    $t = mysqli_query($conn, "SHOW TABLES LIKE 'cash_control_settings'");
    if (!$t || mysqli_num_rows($t) === 0) {
        return 'mixed';
    }
    return psTabsReadServiceMode($conn, $company);
}

/** Admin only. Values: mixed | restaurant (retail is implied when tabs are off). */
function psTabsSetServiceMode(mysqli $conn, string $mode, string $by): array
{
    if (strtolower(trim((string)($_SESSION['level'] ?? ''))) !== 'admin') {
        return ['ok' => false, 'error' => 'Only an admin can change this setting.'];
    }
    $company = trim((string)($_SESSION['the_company'] ?? ''));
    $mode = strtolower(trim($mode));
    if (!in_array($mode, ['retail', 'mixed', 'restaurant'], true)) {
        return ['ok' => false, 'error' => 'Choose retail, mixed or restaurant.'];
    }
    if ($company === '' || !psEnsureCashControlSettingsTable($conn)) {
        return ['ok' => false, 'error' => 'The setting could not be saved.'];
    }
    if ($mode !== 'retail' && !psTabsEnabled($conn, $company)) {
        return ['ok' => false, 'error' => 'Turn restaurant / bar tabs on first.'];
    }
    $st = mysqli_prepare($conn, "INSERT INTO cash_control_settings (company_name, setting_key, setting_value, updated_by, updated_at)
        VALUES (?, 'pos_service_mode', ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()");
    if (!$st) {
        return ['ok' => false, 'error' => 'The setting could not be saved.'];
    }
    mysqli_stmt_bind_param($st, 'sss', $company, $mode, $by);
    $ok = mysqli_stmt_execute($st);
    mysqli_stmt_close($st);
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'The setting could not be saved.'];
}

function psEnsureCashControlSettingsTable(mysqli $conn): bool
{
    if (function_exists('psCashControlsEnsureSchema')) {
        return psCashControlsEnsureSchema($conn);
    }
    $t = mysqli_query($conn, "SHOW TABLES LIKE 'cash_control_settings'");
    return $t && mysqli_num_rows($t) > 0;
}

/* ================================================================== schema */

function psTabsEnsureSchema(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $sql = [
        "CREATE TABLE IF NOT EXISTS pos_tables (
            id INT AUTO_INCREMENT PRIMARY KEY,
            company_name VARCHAR(250) NOT NULL,
            branch VARCHAR(250) NOT NULL,
            table_no VARCHAR(20) NOT NULL,
            name VARCHAR(80) NOT NULL DEFAULT '',
            description VARCHAR(250) NOT NULL DEFAULT '',
            active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT NOT NULL DEFAULT 0,
            created_by VARCHAR(250) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_pos_tables (company_name, branch, table_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS pos_tab_seq (
            company_name VARCHAR(250) NOT NULL PRIMARY KEY,
            next_no INT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS pos_tabs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            uuid CHAR(36) NOT NULL,
            tab_no VARCHAR(20) NOT NULL,
            company_name VARCHAR(250) NOT NULL,
            branch VARCHAR(250) NOT NULL,
            table_id INT NULL,
            customer_master_id INT NULL,
            customer_name VARCHAR(250) NOT NULL DEFAULT '',
            waiter VARCHAR(250) NOT NULL DEFAULT '',
            currency VARCHAR(8) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'OPEN',
            holder VARCHAR(40) NOT NULL DEFAULT 'WEB',
            discount_cents BIGINT NOT NULL DEFAULT 0,
            discount_reason VARCHAR(250) NOT NULL DEFAULT '',
            notes VARCHAR(250) NOT NULL DEFAULT '',
            opened_by VARCHAR(250) NOT NULL DEFAULT '',
            opened_at DATETIME NOT NULL,
            closed_by VARCHAR(250) NULL,
            closed_at DATETIME NULL,
            cancel_reason VARCHAR(250) NULL,
            merged_into INT NULL,
            version INT NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_pos_tabs_uuid (uuid),
            KEY idx_pos_tabs_open (company_name, branch, status),
            KEY idx_pos_tabs_table (table_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS pos_tab_lines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            uuid CHAR(36) NOT NULL,
            tab_id INT NOT NULL,
            product_id VARCHAR(250) NOT NULL,
            product VARCHAR(250) NOT NULL,
            pack_id INT NULL,
            sell_unit VARCHAR(80) NOT NULL DEFAULT '',
            quantity VARCHAR(32) NOT NULL,
            unit_cents BIGINT NOT NULL,
            line_cents BIGINT NOT NULL,
            tax_cents BIGINT NULL,
            tax_code VARCHAR(32) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
            round_no INT NOT NULL DEFAULT 1,
            added_by VARCHAR(250) NOT NULL DEFAULT '',
            added_at DATETIME NOT NULL,
            void_reason VARCHAR(250) NULL,
            voided_by VARCHAR(250) NULL,
            voided_at DATETIME NULL,
            settlement_id INT NULL,
            UNIQUE KEY uq_pos_tab_lines_uuid (uuid),
            KEY idx_pos_tab_lines_tab (tab_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS pos_tab_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            uuid CHAR(36) NOT NULL,
            tab_id INT NOT NULL,
            slip_no VARCHAR(30) NOT NULL DEFAULT '',
            method VARCHAR(32) NOT NULL,
            currency VARCHAR(8) NOT NULL,
            amount_cents BIGINT NOT NULL,
            change_cents BIGINT NOT NULL DEFAULT 0,
            apply_cents BIGINT NOT NULL,
            tip_cents BIGINT NOT NULL DEFAULT 0,
            tip_waiter VARCHAR(250) NOT NULL DEFAULT '',
            tender_sale_cents BIGINT NOT NULL,
            rate VARCHAR(40) NOT NULL DEFAULT '1',
            rate_ids VARCHAR(60) NOT NULL DEFAULT '',
            reference VARCHAR(120) NOT NULL DEFAULT '',
            received_by VARCHAR(250) NOT NULL DEFAULT '',
            till_session_id INT NULL,
            source VARCHAR(40) NOT NULL DEFAULT 'WEB',
            received_at DATETIME NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'RECEIVED',
            reversed_by VARCHAR(250) NULL,
            reversed_at DATETIME NULL,
            reverse_reason VARCHAR(250) NULL,
            settlement_id INT NULL,
            UNIQUE KEY uq_pos_tab_payments_uuid (uuid),
            KEY idx_pos_tab_payments_tab (tab_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS pos_tab_settlements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tab_id INT NOT NULL,
            settle_uuid CHAR(36) NOT NULL,
            invoice_number VARCHAR(64) NOT NULL DEFAULT '',
            source VARCHAR(40) NOT NULL DEFAULT 'WEB',
            settled_by VARCHAR(250) NOT NULL DEFAULT '',
            settled_at DATETIME NOT NULL,
            total_cents BIGINT NOT NULL DEFAULT 0,
            tip_cents BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'DONE',
            UNIQUE KEY uq_pos_tab_settle (settle_uuid),
            KEY idx_pos_tab_settle_tab (tab_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS pos_tab_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            uuid CHAR(36) NOT NULL,
            tab_id INT NULL,
            action VARCHAR(32) NOT NULL,
            detail TEXT NULL,
            reason VARCHAR(250) NULL,
            result TEXT NULL,
            user_email VARCHAR(250) NOT NULL DEFAULT '',
            source VARCHAR(40) NOT NULL DEFAULT 'WEB',
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_pos_tab_events_uuid (uuid),
            KEY idx_pos_tab_events_tab (tab_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sql as $q) {
        if (!mysqli_query($conn, $q)) {
            error_log('tabs: schema failed: ' . mysqli_error($conn));
            return $ok = false;
        }
    }
    // 2026-12-05: the waiter a tip is for (tables made before this column existed).
    $c = mysqli_query($conn, "SHOW COLUMNS FROM pos_tab_payments LIKE 'tip_waiter'");
    if ($c && mysqli_num_rows($c) === 0
        && !mysqli_query($conn, "ALTER TABLE pos_tab_payments ADD COLUMN tip_waiter VARCHAR(250) NOT NULL DEFAULT '' AFTER tip_cents")) {
        error_log('tabs: schema failed: ' . mysqli_error($conn));
        return $ok = false;
    }
    // 2026-12-05: restaurant order chrome — guests on the tab; kitchen note + course on each line.
    $c = mysqli_query($conn, "SHOW COLUMNS FROM pos_tabs LIKE 'guest_count'");
    if ($c && mysqli_num_rows($c) === 0
        && !mysqli_query($conn, "ALTER TABLE pos_tabs ADD COLUMN guest_count INT NOT NULL DEFAULT 0 AFTER notes")) {
        error_log('tabs: schema failed: ' . mysqli_error($conn));
        return $ok = false;
    }
    $c = mysqli_query($conn, "SHOW COLUMNS FROM pos_tab_lines LIKE 'note'");
    if ($c && mysqli_num_rows($c) === 0
        && !mysqli_query($conn, "ALTER TABLE pos_tab_lines ADD COLUMN note VARCHAR(250) NOT NULL DEFAULT '' AFTER added_at")) {
        error_log('tabs: schema failed: ' . mysqli_error($conn));
        return $ok = false;
    }
    $c = mysqli_query($conn, "SHOW COLUMNS FROM pos_tab_lines LIKE 'course'");
    if ($c && mysqli_num_rows($c) === 0
        && !mysqli_query($conn, "ALTER TABLE pos_tab_lines ADD COLUMN course VARCHAR(80) NOT NULL DEFAULT '' AFTER note")) {
        error_log('tabs: schema failed: ' . mysqli_error($conn));
        return $ok = false;
    }
    // 2026-12-05: KDS — kitchen board status on each line.
    $c = mysqli_query($conn, "SHOW COLUMNS FROM pos_tab_lines LIKE 'kitchen_status'");
    if ($c && mysqli_num_rows($c) === 0
        && !mysqli_query($conn, "ALTER TABLE pos_tab_lines ADD COLUMN kitchen_status VARCHAR(20) NOT NULL DEFAULT '' AFTER course")) {
        error_log('tabs: schema failed: ' . mysqli_error($conn));
        return $ok = false;
    }
    // 2026-12-05 L2 — recipe BOM (ingredient qty per finished product); usage applied from till recipe_use.
    if (!mysqli_query($conn, "CREATE TABLE IF NOT EXISTS pos_recipe_components (
            product_id VARCHAR(64) NOT NULL,
            ingredient_id VARCHAR(64) NOT NULL,
            qty_milli BIGINT NOT NULL,
            PRIMARY KEY (product_id, ingredient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
        error_log('tabs: schema failed: ' . mysqli_error($conn));
        return $ok = false;
    }
    return $ok = true;
}

/**
 * Staff who can be named as the waiter on a tab or a tip: the company's unlocked users, this branch first.
 * Each: ['value' => login, 'label' => name (login)].
 */
function psTabWaiters(mysqli $conn, string $company, string $branch, string $me = ''): array
{
    $rows = psTabAll($conn, "SELECT email, firstname, lastname, branch FROM users WHERE company_name = ? AND COALESCE(lock_status, '') <> 'locked'
        ORDER BY (branch = ?) DESC, firstname, lastname, email", 'ss', [$company, $branch]);
    $out = [];
    foreach ($rows as $r) {
        $login = trim((string)$r['email']);
        if ($login === '' || isset($out[strtolower($login)])) {
            continue;
        }
        $name = trim((string)$r['firstname'] . ' ' . (string)$r['lastname']);
        $out[strtolower($login)] = ['value' => $login, 'label' => $name !== '' ? $name . ' (' . $login . ')' : $login];
    }
    if ($me !== '' && !isset($out[strtolower($me)])) {
        $out[strtolower($me)] = ['value' => $me, 'label' => $me];
    }
    return array_values($out);
}

/** A staff member's name for printing (first and last name), or the login when there is no name. */
function psTabStaffName(mysqli $conn, string $login): string
{
    static $cache = [];
    $k = strtolower(trim($login));
    if ($k === '') {
        return '';
    }
    if (!isset($cache[$k])) {
        $r = psTabOne($conn, 'SELECT firstname, lastname FROM users WHERE email = ? LIMIT 1', 's', [$login]);
        $n = $r ? trim((string)$r['firstname'] . ' ' . (string)$r['lastname']) : '';
        $cache[$k] = $n !== '' ? $n : $login;
    }
    return $cache[$k];
}

/* ================================================================== context and permissions */

/**
 * Who is acting: company, branch, user, level, holder (WEB or TILL:<id>), till session for cash, source.
 * For the web: the signed-in user, the working branch and their open till (cash payments need one).
 */
function psTabCtxWeb(mysqli $conn): array
{
    require_once __DIR__ . '/branch_access.php';
    require_once __DIR__ . '/till_session.php';
    $work = psBranchResolveWorking($conn);
    $session = function_exists('getActiveTillSession') ? getActiveTillSession($conn) : null;
    return [
        'company' => trim((string)($_SESSION['the_company'] ?? '')),
        'branch' => (string)($work['branch'] ?? ''),
        'user' => trim((string)($_SESSION['logger'] ?? '')),
        'level' => trim((string)($_SESSION['level'] ?? '')),
        'holder' => PS_TAB_HOLDER_WEB,
        'till_session_id' => $session ? (int)$session['id'] : 0,
        'source' => 'WEB',
    ];
}

/** Tab permission for the acting level (admin always). keys: tabs_manage, tabs_move, tabs_reopen. */
function psTabMay(array $ctx, string $key, ?mysqli $conn = null): bool
{
    if (strtolower($ctx['level'] ?? '') === 'admin') {
        return true;
    }
    return psRolePermAllowed((string)($ctx['level'] ?? ''), $key, (string)($ctx['company'] ?? ''), $conn);
}

/* ================================================================== helpers */

function psTabUuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}

function psTabValidUuid($v): bool
{
    return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($v)) === 1;
}

function psTabOne(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $st = mysqli_prepare($conn, $sql);
    if (!$st) {
        error_log('tabs: ' . mysqli_error($conn));
        return null;
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($st, $types, ...$params);
    }
    mysqli_stmt_execute($st);
    $r = mysqli_stmt_get_result($st);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    mysqli_stmt_close($st);
    return $row ?: null;
}

function psTabAll(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $st = mysqli_prepare($conn, $sql);
    if (!$st) {
        error_log('tabs: ' . mysqli_error($conn));
        return [];
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($st, $types, ...$params);
    }
    mysqli_stmt_execute($st);
    $r = mysqli_stmt_get_result($st);
    $rows = $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : [];
    mysqli_stmt_close($st);
    return $rows;
}

function psTabExec(mysqli $conn, string $sql, string $types = '', array $params = []): bool
{
    $st = mysqli_prepare($conn, $sql);
    if (!$st) {
        error_log('tabs: ' . mysqli_error($conn));
        return false;
    }
    if ($types !== '') {
        mysqli_stmt_bind_param($st, $types, ...$params);
    }
    $ok = mysqli_stmt_execute($st);
    if (!$ok) {
        error_log('tabs: ' . mysqli_stmt_error($st));
    }
    mysqli_stmt_close($st);
    return $ok;
}

/** An action already applied (same action id): its stored result, else null. */
function psTabSeen(mysqli $conn, string $uuid): ?array
{
    $row = psTabOne($conn, 'SELECT result FROM pos_tab_events WHERE uuid = ? LIMIT 1', 's', [$uuid]);
    if ($row === null) {
        return null;
    }
    $res = json_decode((string)$row['result'], true);
    return is_array($res) ? $res + ['duplicate' => true] : ['ok' => true, 'duplicate' => true];
}

function psTabEvent(mysqli $conn, array $ctx, string $uuid, ?int $tabId, string $action, array $detail, ?string $reason, array $result): bool
{
    $d = json_encode($detail, JSON_UNESCAPED_UNICODE);
    $r = json_encode($result, JSON_UNESCAPED_UNICODE);
    $now = date('Y-m-d H:i:s');
    return psTabExec($conn, 'INSERT INTO pos_tab_events (uuid, tab_id, action, detail, reason, result, user_email, source, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
        'sisssssss', [$uuid, $tabId, $action, $d, $reason, $r, (string)$ctx['user'], (string)$ctx['source'], $now]);
}

/** Lock and load a tab of the acting company (and branch, unless an admin works across branches). */
function psTabLock(mysqli $conn, array $ctx, string $tabUuid): ?array
{
    $tab = psTabOne($conn, 'SELECT * FROM pos_tabs WHERE uuid = ? AND company_name = ? FOR UPDATE', 'ss', [strtolower($tabUuid), (string)$ctx['company']]);
    if ($tab === null) {
        return null;
    }
    if (strtolower($ctx['level'] ?? '') !== 'admin' && strcasecmp((string)$tab['branch'], (string)$ctx['branch']) !== 0) {
        return null; // cashiers see their own branch's tabs only
    }
    return $tab;
}

function psTabFail(mysqli $conn, bool $inTx, string $error, array $extra = []): array
{
    if ($inTx) {
        mysqli_rollback($conn);
    }
    return ['ok' => false, 'error' => $error] + $extra;
}

function psTabOpenStatuses(): array
{
    return [PS_TAB_OPEN, PS_TAB_PART, PS_TAB_PAID];
}

/** Recompute and store the status from the unsettled lines and payments; bumps the version. */
function psTabRefreshStatus(mysqli $conn, int $tabId): bool
{
    $t = psTabOne($conn, 'SELECT status, discount_cents FROM pos_tabs WHERE id = ?', 'i', [$tabId]);
    if ($t === null) {
        return false;
    }
    if (!in_array($t['status'], psTabOpenStatuses(), true)) {
        return psTabExec($conn, 'UPDATE pos_tabs SET version = version + 1, updated_at = NOW() WHERE id = ?', 'i', [$tabId]);
    }
    $sum = psTabOne($conn, "SELECT
            (SELECT COALESCE(SUM(line_cents), 0) FROM pos_tab_lines WHERE tab_id = ? AND status = 'ACTIVE' AND settlement_id IS NULL) AS gross,
            (SELECT COALESCE(SUM(apply_cents), 0) FROM pos_tab_payments WHERE tab_id = ? AND status = 'RECEIVED' AND settlement_id IS NULL) AS paid", 'ii', [$tabId, $tabId]);
    $total = (int)$sum['gross'] - (int)$t['discount_cents'];
    $paid = (int)$sum['paid'];
    $st = $paid <= 0 ? PS_TAB_OPEN : ($paid >= $total && $total > 0 ? PS_TAB_PAID : PS_TAB_PART);
    return psTabExec($conn, 'UPDATE pos_tabs SET status = ?, version = version + 1, updated_at = NOW() WHERE id = ?', 'si', [$st, $tabId]);
}

/* ================================================================== tables */

function psTabTables(mysqli $conn, string $company, string $branch, bool $activeOnly = true): array
{
    if (!psTabsEnsureSchema($conn)) {
        return [];
    }
    $rows = psTabAll($conn, 'SELECT t.*, (SELECT x.uuid FROM pos_tabs x WHERE x.table_id = t.id AND x.status IN (\'OPEN\',\'PARTIALLY_PAID\',\'PAID\') LIMIT 1) AS open_tab
        FROM pos_tables t WHERE t.company_name = ? AND t.branch = ?' . ($activeOnly ? ' AND t.active = 1' : '') . ' ORDER BY t.sort_order, (t.table_no REGEXP \'^[0-9]\') DESC, t.table_no + 0, t.table_no',
        'ss', [$company, $branch]);
    foreach ($rows as &$r) {
        $r['state'] = $r['open_tab'] ? 'OCCUPIED' : 'AVAILABLE';
    }
    return $rows;
}

/** Add or edit a table (supervisor and above: "Transfer and merge tabs" covers table set-up). */
function psTabTableSave(mysqli $conn, array $ctx, array $in): array
{
    if (!psTabsEnsureSchema($conn)) {
        return ['ok' => false, 'error' => 'Tables could not be saved.'];
    }
    if (!psTabMay($ctx, 'tabs_move', $conn)) {
        return ['ok' => false, 'error' => 'You are not allowed to set up tables.'];
    }
    $no = trim((string)($in['table_no'] ?? ''));
    if ($no === '' || mb_strlen($no) > 20) {
        return ['ok' => false, 'error' => 'Enter a table number (up to 20 characters).'];
    }
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 80);
    $desc = mb_substr(trim((string)($in['description'] ?? '')), 0, 250);
    $active = !isset($in['active']) || !empty($in['active']) ? 1 : 0;
    $sort = (int)($in['sort_order'] ?? 0);
    $id = (int)($in['id'] ?? 0);
    if ($id > 0) {
        $t = psTabOne($conn, 'SELECT id FROM pos_tables WHERE id = ? AND company_name = ? AND branch = ?', 'iss', [$id, $ctx['company'], $ctx['branch']]);
        if ($t === null) {
            return ['ok' => false, 'error' => 'That table was not found.'];
        }
        if (!$active && psTabOne($conn, "SELECT id FROM pos_tabs WHERE table_id = ? AND status IN ('OPEN','PARTIALLY_PAID','PAID') LIMIT 1", 'i', [$id])) {
            return ['ok' => false, 'error' => 'That table has an open tab. Settle or move it first.'];
        }
        $ok = psTabExec($conn, 'UPDATE pos_tables SET table_no = ?, name = ?, description = ?, active = ?, sort_order = ? WHERE id = ?', 'sssiii', [$no, $name, $desc, $active, $sort, $id]);
    } else {
        $ok = psTabExec($conn, 'INSERT INTO pos_tables (company_name, branch, table_no, name, description, active, sort_order, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())',
            'sssssiis', [$ctx['company'], $ctx['branch'], $no, $name, $desc, $active, $sort, $ctx['user']]);
    }
    if (!$ok) {
        return ['ok' => false, 'error' => mysqli_errno($conn) === 1062 ? 'Table ' . $no . ' already exists on this branch.' : 'The table could not be saved.'];
    }
    return ['ok' => true];
}

/* ================================================================== pricing */

/** Price cart lines for a tab (its currency, now) with the sale-line builder. */
function psTabPriceLines(mysqli $conn, array $ctx, string $currency, array $items, array $overrides = [], int $discountCents = 0): array
{
    $company = (string)$ctx['company'];
    $fx = psFxSnapshot($conn, $company, $currency, date('Y-m-d H:i:s'));
    if (empty($fx['ok'])) {
        return ['ok' => false, 'error' => (string)($fx['error'] ?? 'No exchange rate for ' . $currency . '.')];
    }
    return psBuildSaleLines($conn, $items, (string)$ctx['branch'], $company, null, $overrides, $fx, $discountCents);
}

/** The unsettled active lines of a tab as a sale cart + their snapshot prices (index-keyed overrides). */
function psTabCart(array $lines, string $currency): array
{
    $cart = [];
    $over = [];
    foreach ($lines as $l) {
        if ($l['status'] !== 'ACTIVE' || $l['settlement_id'] !== null) {
            continue;
        }
        $over['#' . count($cart)] = ['unit_cents' => (int)$l['unit_cents'], 'currency' => $currency, 'max_milli' => PHP_INT_MAX];
        $item = ['product_id' => (string)$l['product_id'], 'quantity' => (string)$l['quantity']];
        if ((int)$l['pack_id'] > 0) {
            $item['pack_id'] = (int)$l['pack_id'];
        }
        $cart[] = $item;
    }
    return [$cart, $over];
}

/* ================================================================== reading */

/** Full tab with lines, payments, settlements and totals (exact, as the settlement will charge). */
function psTabLoad(mysqli $conn, array $ctx, string $tabUuid): array
{
    if (!psTabsEnsureSchema($conn)) {
        return ['ok' => false, 'error' => 'Tabs are not available.'];
    }
    $tab = psTabOne($conn, 'SELECT t.*, tb.table_no, tb.name AS table_name FROM pos_tabs t LEFT JOIN pos_tables tb ON tb.id = t.table_id WHERE t.uuid = ? AND t.company_name = ?',
        'ss', [strtolower($tabUuid), $ctx['company']]);
    if ($tab === null || (strtolower($ctx['level'] ?? '') !== 'admin' && strcasecmp((string)$tab['branch'], (string)$ctx['branch']) !== 0)) {
        return ['ok' => false, 'error' => 'That tab was not found.'];
    }
    $id = (int)$tab['id'];
    $lines = psTabAll($conn, 'SELECT * FROM pos_tab_lines WHERE tab_id = ? ORDER BY id', 'i', [$id]);
    $pays = psTabAll($conn, 'SELECT * FROM pos_tab_payments WHERE tab_id = ? ORDER BY id', 'i', [$id]);
    $settles = psTabAll($conn, 'SELECT * FROM pos_tab_settlements WHERE tab_id = ? ORDER BY id', 'i', [$id]);
    return ['ok' => true, 'tab' => $tab, 'lines' => $lines, 'payments' => $pays, 'settlements' => $settles,
        'totals' => psTabTotals($conn, $ctx, $tab, $lines, $pays)];
}

/** Totals of the unsettled part: gross, discount, tax (exact sale-line maths), total, paid, tips, balance. */
function psTabTotals(mysqli $conn, array $ctx, array $tab, array $lines, array $pays): array
{
    $cur = (string)$tab['currency'];
    [$cart, $over] = psTabCart($lines, $cur);
    $gross = 0;
    foreach ($lines as $l) {
        if ($l['status'] === 'ACTIVE' && $l['settlement_id'] === null) {
            $gross += (int)$l['line_cents'];
        }
    }
    $discount = min((int)$tab['discount_cents'], $gross);
    $tax = null;
    $total = $gross - $discount;
    if ($cart) {
        $priced = psTabPriceLines($conn, $ctx + ['branch' => $tab['branch']], $cur, $cart, $over, $discount);
        if (!empty($priced['ok'])) {
            $total = (int)$priced['total_cents'];
            $tax = isset($priced['tax_amount']) && $priced['tax_amount'] !== null ? (int)psDecimalCents((string)$priced['tax_amount']) : null;
        }
    }
    $paid = 0;
    $tips = 0;
    foreach ($pays as $p) {
        if ($p['status'] === 'RECEIVED' && $p['settlement_id'] === null) {
            $paid += (int)$p['apply_cents'];
            $tips += (int)$p['tip_cents'];
        }
    }
    return ['currency' => $cur, 'gross_cents' => $gross, 'discount_cents' => $discount, 'tax_cents' => $tax, 'total_cents' => $total,
        'paid_cents' => $paid, 'tip_cents' => $tips, 'balance_cents' => $total - $paid, 'items' => count($cart)];
}

/** Open tabs of the branch (board), newest first; optional search by tab no, table or customer. */
function psTabList(mysqli $conn, array $ctx, array $f = []): array
{
    if (!psTabsEnsureSchema($conn)) {
        return [];
    }
    $statuses = !empty($f['closed']) ? [PS_TAB_CLOSED, PS_TAB_CANCELLED] : psTabOpenStatuses();
    $in = implode(',', array_fill(0, count($statuses), '?'));
    $sql = "SELECT t.*, tb.table_no, tb.name AS table_name,
                (SELECT COALESCE(SUM(l.line_cents), 0) FROM pos_tab_lines l WHERE l.tab_id = t.id AND l.status = 'ACTIVE' AND l.settlement_id IS NULL) AS gross_cents,
                (SELECT COALESCE(SUM(p.apply_cents), 0) FROM pos_tab_payments p WHERE p.tab_id = t.id AND p.status = 'RECEIVED' AND p.settlement_id IS NULL) AS paid_cents,
                (SELECT COALESCE(SUM(p.tip_cents), 0) FROM pos_tab_payments p WHERE p.tab_id = t.id AND p.status = 'RECEIVED' AND p.settlement_id IS NULL) AS tip_cents
            FROM pos_tabs t LEFT JOIN pos_tables tb ON tb.id = t.table_id
            WHERE t.company_name = ? AND t.branch = ? AND t.status IN ($in)";
    $types = 'ss' . str_repeat('s', count($statuses));
    $params = array_merge([$ctx['company'], $ctx['branch']], $statuses);
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (t.tab_no LIKE ? OR tb.table_no = ? OR tb.name LIKE ? OR t.customer_name LIKE ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $types .= 'ssss';
        array_push($params, $like, $q, $like, $like);
    }
    $sql .= ' ORDER BY t.opened_at DESC LIMIT ' . (!empty($f['closed']) ? 200 : 500);
    $rows = psTabAll($conn, $sql, $types, $params);
    foreach ($rows as &$r) {
        $r['total_cents'] = max(0, (int)$r['gross_cents'] - (int)$r['discount_cents']);
        $r['balance_cents'] = $r['total_cents'] - (int)$r['paid_cents'];
    }
    return $rows;
}

/* ================================================================== actions */

/**
 * Open a tab. $in: uuid (action id = the tab's id), table_id (0 = walk-in), customer_master_id, customer_name,
 * waiter, currency, notes.
 */
function psTabOpen(mysqli $conn, array $ctx, array $in): array
{
    if (!psTabsEnsureSchema($conn)) {
        return ['ok' => false, 'error' => 'Tabs are not available.'];
    }
    $uuid = strtolower((string)($in['uuid'] ?? ''));
    if (!psTabValidUuid($uuid)) {
        return ['ok' => false, 'error' => 'The tab id is not valid.'];
    }
    if ($seen = psTabSeen($conn, $uuid)) {
        return $seen;
    }
    if ((string)$ctx['branch'] === '' || (string)$ctx['company'] === '') {
        return ['ok' => false, 'error' => 'Choose a working branch first.'];
    }
    $fx = psFxCheckTransactionCurrency($conn, (string)$ctx['company'], $in['currency'] ?? '');
    if (empty($fx['ok'])) {
        return ['ok' => false, 'error' => (string)$fx['error']];
    }
    $currency = (string)$fx['code'];
    $tableId = (int)($in['table_id'] ?? 0);
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tab could not be opened.'];
    }
    $trusted = !empty($ctx['trusted']);
    $tableConflict = '';
    if ($tableId > 0) {
        $t = psTabOne($conn, 'SELECT id, table_no FROM pos_tables WHERE id = ? AND company_name = ? AND branch = ? AND active = 1 FOR UPDATE', 'iss', [$tableId, $ctx['company'], $ctx['branch']]);
        if ($t === null) {
            if (!$trusted) {
                return psTabFail($conn, true, 'That table was not found.');
            }
            $tableConflict = 'The table was removed; the tab is a walk-in.';
            $tableId = 0;
        } elseif ($busy = psTabOne($conn, "SELECT tab_no FROM pos_tabs WHERE table_id = ? AND status IN ('OPEN','PARTIALLY_PAID','PAID') LIMIT 1", 'i', [$tableId])) {
            if (!$trusted) {
                return psTabFail($conn, true, 'Table ' . $t['table_no'] . ' already has tab ' . $busy['tab_no'] . '. Open that tab, or choose another table.', ['table_busy' => true]);
            }
            // Opened offline on a till while someone else took the table: keep the tab, as a walk-in.
            $tableConflict = 'Table ' . $t['table_no'] . ' already had tab ' . $busy['tab_no'] . '; this tab is a walk-in.';
            $tableId = 0;
        }
    }
    $tillNo = (string)($in['tab_no'] ?? '');
    if ($trusted && preg_match('/^[A-Za-z0-9]{1,10}-T\d{1,7}$/', $tillNo)) {
        $tabNo = $tillNo; // a till numbers its own tabs offline (T01-T0003)
    } else {
        // Tab number per company (never touches the invoice sequence).
        psTabExec($conn, 'INSERT IGNORE INTO pos_tab_seq (company_name, next_no) VALUES (?, 1)', 's', [$ctx['company']]);
        $seq = psTabOne($conn, 'SELECT next_no FROM pos_tab_seq WHERE company_name = ? FOR UPDATE', 's', [$ctx['company']]);
        $n = (int)($seq['next_no'] ?? 1);
        psTabExec($conn, 'UPDATE pos_tab_seq SET next_no = next_no + 1 WHERE company_name = ?', 's', [$ctx['company']]);
        $tabNo = 'TAB-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }
    $cust = (int)($in['customer_master_id'] ?? 0) ?: null;
    $custName = mb_substr(trim((string)($in['customer_name'] ?? '')), 0, 250);
    $waiter = mb_substr(trim((string)($in['waiter'] ?? $ctx['user'])), 0, 250);
    $notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 250);
    $guests = (int)($in['guest_count'] ?? 0);
    if ($guests < 0) {
        $guests = 0;
    }
    if ($guests > 999) {
        $guests = 999;
    }
    $now = $trusted && !empty($in['opened_at']) ? (string)$in['opened_at'] : date('Y-m-d H:i:s');
    $tid = $tableId > 0 ? $tableId : null;
    if (!psTabExec($conn, 'INSERT INTO pos_tabs (uuid, tab_no, company_name, branch, table_id, customer_master_id, customer_name, waiter, currency, status, holder, notes, guest_count, opened_by, opened_at, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,\'OPEN\',?,?,?,?,?,?)', 'ssssiissssissss',
        [$uuid, $tabNo, $ctx['company'], $ctx['branch'], $tid, $cust, $custName, $waiter, $currency, $ctx['holder'], $notes, $guests, $ctx['user'], $now, $now])) {
        return psTabFail($conn, true, 'The tab could not be opened.');
    }
    $tabId = (int)mysqli_insert_id($conn);
    $res = ['ok' => true, 'tab_uuid' => $uuid, 'tab_no' => $tabNo] + ($tableConflict !== '' ? ['table_conflict' => $tableConflict] : []);
    if (!psTabEvent($conn, $ctx, $uuid, $tabId, 'OPEN', ['table_id' => $tid, 'customer' => $custName, 'currency' => $currency, 'holder' => $ctx['holder']], null, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tab could not be opened.');
    }
    return $res;
}

/**
 * Set how many guests are on the tab (0 = unset). Idempotent by action uuid. Holder only when not a trusted till push.
 */
function psTabSetGuests(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, int $guestCount): array
{
    if (!psTabsEnsureSchema($conn) || !psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'Guests could not be updated.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if ($guestCount < 0) {
        $guestCount = 0;
    }
    if ($guestCount > 999) {
        $guestCount = 999;
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'Guests could not be updated.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.');
    }
    if (!in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'Tab ' . $tab['tab_no'] . ' is closed.');
    }
    if (empty($ctx['trusted']) && (string)$tab['holder'] !== (string)$ctx['holder']) {
        return psTabFail($conn, true, 'This tab is held elsewhere. Take it over first.');
    }
    psTabExec($conn, 'UPDATE pos_tabs SET guest_count = ?, updated_at = NOW(), version = version + 1 WHERE id = ?', 'ii', [$guestCount, (int)$tab['id']]);
    $res = ['ok' => true, 'guest_count' => $guestCount];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'SET_GUESTS', ['guest_count' => $guestCount], null, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'Guests could not be updated.');
    }
    return $res;
}

/**
 * Add items. $items: [{uuid, product_id, quantity, pack_id?, note?, course?}] — each line has its own id (append-only, offline-safe).
 * Prices are taken now and kept with the line. Stock: the branch must hold enough for this tab's new items plus what
 * every open tab already holds for the same products (nothing leaves stock until settlement).
 */
function psTabAddItems(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, array $items): array
{
    if (!psTabsEnsureSchema($conn) || !psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The items could not be added.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!$items) {
        return ['ok' => false, 'error' => 'Add at least one item.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The items could not be added.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.');
    }
    if (!in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'Tab ' . $tab['tab_no'] . ' is ' . strtolower($tab['status']) . '. Reopen it to add items.', ['closed' => true]);
    }
    $cart = [];
    foreach ($items as $it) {
        if (!psTabValidUuid($it['uuid'] ?? '')) {
            return psTabFail($conn, true, 'An item id is not valid.');
        }
        $c = ['product_id' => trim((string)($it['product_id'] ?? '')), 'quantity' => (string)($it['quantity'] ?? '')];
        if ((int)($it['pack_id'] ?? 0) > 0) {
            $c['pack_id'] = (int)$it['pack_id'];
        }
        $cart[] = $c;
    }
    $tillPrices = [];
    if (!empty($ctx['trusted'])) {
        // A till prices offline from its last sync: keep the price it charged (like a till sale).
        foreach ($items as $i => $it) {
            if (isset($it['unit_price']) && ($uc = psDecimalCents((string)$it['unit_price'])) !== null && $uc >= 0) {
                $tillPrices['#' . $i] = ['unit_cents' => $uc, 'currency' => (string)$tab['currency'], 'max_milli' => PHP_INT_MAX];
            }
        }
    }
    $priced = psTabPriceLines($conn, $ctx + ['branch' => $tab['branch']], (string)$tab['currency'], $cart, $tillPrices);
    if (empty($priced['ok'])) {
        return psTabFail($conn, true, (string)$priced['error']);
    }
    // Availability: new lines + everything open tabs hold for those products on this branch.
    $pids = array_values(array_unique(array_map(static fn($l) => (string)$l['product_id'], $priced['lines'])));
    $held = [];
    if ($pids) {
        $inP = implode(',', array_fill(0, count($pids), '?'));
        $openLines = psTabAll($conn, "SELECT l.product_id, l.quantity, l.pack_id FROM pos_tab_lines l JOIN pos_tabs t ON t.id = l.tab_id
            WHERE t.company_name = ? AND t.branch = ? AND t.status IN ('OPEN','PARTIALLY_PAID','PAID') AND l.status = 'ACTIVE' AND l.settlement_id IS NULL
              AND l.product_id IN ($inP)", 'ss' . str_repeat('s', count($pids)), array_merge([$ctx['company'], $tab['branch']], $pids));
        if ($openLines) {
            $openCart = array_map(static fn($l) => ['product_id' => $l['product_id'], 'quantity' => $l['quantity']] + ((int)$l['pack_id'] > 0 ? ['pack_id' => (int)$l['pack_id']] : []), $openLines);
            $openPriced = psTabPriceLines($conn, $ctx + ['branch' => $tab['branch']], (string)$tab['currency'], $openCart);
            if (!empty($openPriced['ok'])) {
                $held = $openPriced['lines'];
            }
        }
    }
    if (empty($ctx['trusted']) && function_exists('psGuardSaleStock')) {
        $guard = psGuardSaleStock($conn, array_merge($held, $priced['lines']), (string)$tab['branch']);
        if (empty($guard['ok'])) {
            return psTabFail($conn, true, (string)$guard['error'] . ($held ? ' (open tabs already hold some of it)' : ''), ['stock' => true]);
        }
    }
    $round = (int)(psTabOne($conn, 'SELECT COALESCE(MAX(round_no), 0) + 1 AS r FROM pos_tab_lines WHERE tab_id = ?', 'i', [(int)$tab['id']])['r'] ?? 1);
    $now = date('Y-m-d H:i:s');
    $added = 0;
    foreach ($priced['lines'] as $i => $pl) {
        $lineUuid = strtolower((string)$items[$i]['uuid']);
        if (psTabOne($conn, 'SELECT id FROM pos_tab_lines WHERE uuid = ?', 's', [$lineUuid])) {
            continue; // already added by an earlier send of the same item
        }
        $isPack = !empty($pl['sell_unit']);
        $qty = $isPack ? (string)$cart[$i]['quantity'] : (string)$pl['quantity'];
        $lineCents = isset($pl['pre_cents']) ? (int)$pl['pre_cents'] : (int)psDecimalCents((string)$pl['revenue']);
        $unitCents = $isPack ? (int)psDecimalCents((string)$pl['sell_price']) : (int)psDecimalCents((string)$pl['price']);
        $taxCents = isset($pl['tax_amount']) && $pl['tax_amount'] !== null ? (int)psDecimalCents((string)$pl['tax_amount']) : null;
        $packId = $isPack ? (int)$pl['pack_id'] : null;
        $unit = $isPack ? (string)$pl['sell_unit'] : '';
        $note = mb_substr(trim((string)($items[$i]['note'] ?? '')), 0, 250);
        $course = mb_substr(trim((string)($items[$i]['course'] ?? '')), 0, 80);
        $kitchen = strtoupper(mb_substr(trim((string)($items[$i]['kitchen_status'] ?? 'QUEUED')), 0, 20));
        if ($kitchen === '') {
            $kitchen = 'QUEUED';
        }
        if (!psTabExec($conn, 'INSERT INTO pos_tab_lines (uuid, tab_id, product_id, product, pack_id, sell_unit, quantity, unit_cents, line_cents, tax_cents, tax_code, round_no, added_by, added_at, note, course, kitchen_status)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', 'sississiiisisssss',
            [$lineUuid, (int)$tab['id'], (string)$pl['product_id'], (string)$pl['product'], $packId, $unit, $qty, $unitCents, $lineCents, $taxCents, (string)($pl['tax_code'] ?? ''), $round, $ctx['user'], $now, $note, $course, $kitchen])) {
            return psTabFail($conn, true, 'The items could not be added.');
        }
        $added++;
    }
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true, 'added' => $added, 'round' => $round];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'ADD_ITEMS', ['items' => $cart, 'round' => $round], null, $res) || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The items could not be added.');
    }
    return $res;
}

/** Void a line (permission "Manage tabs"; reason required). Settled lines cannot be voided (refund the sale). */
function psTabVoidLine(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $lineUuid, string $reason): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_manage', $conn)) {
        return ['ok' => false, 'error' => 'Voiding items needs a supervisor.', 'needs_approval' => true];
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 3) {
        return ['ok' => false, 'error' => 'Enter the reason for voiding the item.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The item could not be voided.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.');
    }
    $line = psTabOne($conn, 'SELECT * FROM pos_tab_lines WHERE uuid = ? AND tab_id = ? FOR UPDATE', 'si', [strtolower($lineUuid), (int)$tab['id']]);
    if ($line === null) {
        return psTabFail($conn, true, 'That item was not found on the tab.');
    }
    if ($line['settlement_id'] !== null) {
        return psTabFail($conn, true, 'That item was already settled. Refund it from the receipt instead.');
    }
    if ($line['status'] === 'ACTIVE') {
        psTabExec($conn, "UPDATE pos_tab_lines SET status = 'VOIDED', void_reason = ?, voided_by = ?, voided_at = NOW(), kitchen_status = 'VOID' WHERE id = ?", 'ssi', [mb_substr($reason, 0, 250), $ctx['user'], (int)$line['id']]);
        psTabRefreshStatus($conn, (int)$tab['id']);
    }
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'VOID_ITEM',
            ['line' => $line['uuid'], 'product' => $line['product'], 'quantity' => $line['quantity'], 'line_cents' => (int)$line['line_cents']], $reason, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The item could not be voided.');
    }
    return $res;
}

/**
 * 2026-12-05 KDS: advance a line QUEUED → FIRING → READY → SERVED (or set kitchen_status).
 * Any till staff with tabs on may bump; no special manage permission (kitchen speed).
 */
function psTabBumpKitchen(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $lineUuid, string $toStatus = ''): array
{
    if (!psTabsEnsureSchema($conn) || !psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    $order = ['QUEUED', 'FIRING', 'READY', 'SERVED'];
    $to = strtoupper(trim($toStatus));
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'Kitchen status could not be updated.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.', ['retry' => true]);
    }
    if (!in_array((string)$tab['status'], ['OPEN', 'PARTIALLY_PAID', 'PAID'], true)) {
        return psTabFail($conn, true, 'That tab is closed.');
    }
    $line = psTabOne($conn, 'SELECT * FROM pos_tab_lines WHERE uuid = ? AND tab_id = ? FOR UPDATE', 'si', [strtolower($lineUuid), (int)$tab['id']]);
    if ($line === null) {
        return psTabFail($conn, true, 'That kitchen item was not found.');
    }
    if ($line['status'] !== 'ACTIVE' || $line['settlement_id'] !== null) {
        return psTabFail($conn, true, 'That item is no longer on the kitchen board.');
    }
    $cur = strtoupper(trim((string)($line['kitchen_status'] ?? '')));
    if ($cur === '') {
        $cur = 'QUEUED';
    }
    if ($to === '') {
        $i = array_search($cur, $order, true);
        if ($i === false || $i >= count($order) - 1) {
            return psTabFail($conn, true, 'That item is already served.');
        }
        $to = $order[$i + 1];
    }
    if (!in_array($to, $order, true) && $to !== 'VOID') {
        return psTabFail($conn, true, 'Unknown kitchen status.');
    }
    psTabExec($conn, 'UPDATE pos_tab_lines SET kitchen_status = ? WHERE id = ?', 'si', [$to, (int)$line['id']]);
    $res = ['ok' => true, 'kitchen_status' => $to, 'line_uuid' => $line['uuid']];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'KITCHEN',
            ['line_uuid' => $line['uuid'], 'kitchen_status' => $to], null, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'Kitchen status could not be updated.');
    }
    return $res;
}

/** Open kitchen tickets for the branch (active unsettled lines in QUEUED/FIRING/READY). */
function psTabKitchenBoard(mysqli $conn, array $ctx, string $courseFilter = ''): array
{
    if (!psTabsEnsureSchema($conn)) {
        return [];
    }
    $courseFilter = trim($courseFilter);
    $sql = "SELECT l.*, t.uuid AS tab_uuid, t.tab_no, t.table_id, t.customer_name, t.status AS tab_status,
                   COALESCE(tbl.table_no, '') AS table_no, COALESCE(tbl.name, '') AS table_name
            FROM pos_tab_lines l
            INNER JOIN pos_tabs t ON t.id = l.tab_id
            LEFT JOIN pos_tables tbl ON tbl.id = t.table_id
            WHERE t.company_name = ? AND t.branch = ? AND t.status IN ('OPEN','PARTIALLY_PAID','PAID')
              AND l.status = 'ACTIVE' AND l.settlement_id IS NULL
              AND (l.kitchen_status IN ('QUEUED','FIRING','READY') OR l.kitchen_status = '' OR l.kitchen_status IS NULL)
            ORDER BY FIELD(IF(l.kitchen_status='' OR l.kitchen_status IS NULL,'QUEUED',l.kitchen_status),'READY','FIRING','QUEUED'), l.added_at";
    $rows = psTabAll($conn, $sql, 'ss', [$ctx['company'], $ctx['branch']]);
    $out = [];
    foreach ($rows as $r) {
        $course = trim((string)($r['course'] ?? ''));
        if ($course === '') {
            $course = 'Other';
        }
        if ($courseFilter !== '' && strcasecmp($course, $courseFilter) !== 0) {
            continue;
        }
        $ks = strtoupper(trim((string)($r['kitchen_status'] ?? '')));
        if ($ks === '') {
            $ks = 'QUEUED';
        }
        $table = $r['table_id'] === null ? 'Walk-in' : trim(($r['table_no'] ?? '') . (trim((string)($r['table_name'] ?? '')) !== '' ? ' · ' . $r['table_name'] : ''));
        $out[] = [
            'line_uuid' => $r['uuid'], 'tab_uuid' => $r['tab_uuid'], 'tab_no' => $r['tab_no'], 'table' => $table,
            'product' => $r['product'], 'quantity' => $r['quantity'], 'sell_unit' => (string)$r['sell_unit'],
            'course' => $course, 'note' => (string)($r['note'] ?? ''), 'round' => (int)$r['round_no'],
            'kitchen_status' => $ks, 'added_at' => $r['added_at'], 'added_by' => $r['added_by'],
        ];
    }
    return $out;
}

/**
 * Change a line's quantity (e.g. meat weighed again: 1.2 kg → 0.8 kg). The old line is voided with the reason and a new
 * line goes on at the price it was ordered at (same round), so the history shows both. "Manage tabs", like a void.
 * $newLineUuid: the new line's own id (offline tills choose it). Quantity 0 = just void.
 */
function psTabChangeQty(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $lineUuid, string $newLineUuid, string $quantity, string $reason): array
{
    if (!psTabValidUuid($actionUuid) || !psTabValidUuid($newLineUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_manage', $conn)) {
        return ['ok' => false, 'error' => 'Changing a quantity needs a supervisor.', 'needs_approval' => true];
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 3) {
        return ['ok' => false, 'error' => 'Enter the reason for changing the quantity.'];
    }
    $quantity = trim($quantity);
    if (!preg_match('/^\d+(\.\d{1,3})?$/', $quantity)) {
        return ['ok' => false, 'error' => 'Enter the new quantity, e.g. 0.8 (0 removes the item).'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The quantity could not be changed.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.');
    }
    if (!in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'Tab ' . $tab['tab_no'] . ' is ' . strtolower($tab['status']) . '.');
    }
    $line = psTabOne($conn, 'SELECT * FROM pos_tab_lines WHERE uuid = ? AND tab_id = ? FOR UPDATE', 'si', [strtolower($lineUuid), (int)$tab['id']]);
    if ($line === null) {
        return psTabFail($conn, true, 'That item was not found on the tab.');
    }
    if ($line['settlement_id'] !== null) {
        return psTabFail($conn, true, 'That item was already settled. Refund it from the receipt instead.');
    }
    if ($line['status'] !== 'ACTIVE') {
        return psTabFail($conn, true, 'That item was already voided.');
    }
    $from = (string)$line['quantity'];
    $res = ['ok' => true, 'new_line' => null];
    if ((float)$quantity > 0) {
        $item = ['product_id' => (string)$line['product_id'], 'quantity' => $quantity] + ((int)$line['pack_id'] > 0 ? ['pack_id' => (int)$line['pack_id']] : []);
        // The price it was ordered at, whatever the price is now.
        $priced = psTabPriceLines($conn, $ctx + ['branch' => $tab['branch']], (string)$tab['currency'], [$item],
            ['#0' => ['unit_cents' => (int)$line['unit_cents'], 'currency' => (string)$tab['currency'], 'max_milli' => PHP_INT_MAX]]);
        if (empty($priced['ok'])) {
            return psTabFail($conn, true, (string)$priced['error']);
        }
        $pl = $priced['lines'][0];
        $lineCents = isset($pl['pre_cents']) ? (int)$pl['pre_cents'] : (int)psDecimalCents((string)$pl['revenue']);
        $taxCents = isset($pl['tax_amount']) && $pl['tax_amount'] !== null ? (int)psDecimalCents((string)$pl['tax_amount']) : null;
        if (!psTabExec($conn, 'INSERT INTO pos_tab_lines (uuid, tab_id, product_id, product, pack_id, sell_unit, quantity, unit_cents, line_cents, tax_cents, tax_code, round_no, added_by, added_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())', 'sississiiisis',
            [strtolower($newLineUuid), (int)$tab['id'], (string)$line['product_id'], (string)$line['product'], (int)$line['pack_id'] > 0 ? (int)$line['pack_id'] : null,
             (string)$line['sell_unit'], $quantity, (int)$line['unit_cents'], $lineCents, $taxCents, (string)($pl['tax_code'] ?? ''), (int)$line['round_no'], $ctx['user']])) {
            return psTabFail($conn, true, 'The quantity could not be changed.');
        }
        $res['new_line'] = strtolower($newLineUuid);
    }
    $why = 'Changed to ' . $quantity . ': ' . $reason;
    psTabExec($conn, "UPDATE pos_tab_lines SET status = 'VOIDED', void_reason = ?, voided_by = ?, voided_at = NOW() WHERE id = ?", 'ssi', [mb_substr($why, 0, 250), $ctx['user'], (int)$line['id']]);
    psTabRefreshStatus($conn, (int)$tab['id']);
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'CHANGE_QTY',
            ['line' => $line['uuid'], 'new_line' => $res['new_line'], 'product' => $line['product'], 'from' => $from, 'to' => $quantity, 'line_cents' => (int)$line['line_cents']], $reason, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The quantity could not be changed.');
    }
    return $res;
}

/** Set the tab discount (amount in the tab currency; "Manage tabs"; reason). Holder only. */
function psTabSetDiscount(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $amount, string $reason): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_manage', $conn)) {
        return ['ok' => false, 'error' => 'A discount needs a supervisor.', 'needs_approval' => true];
    }
    $cents = psDecimalCents($amount === '' ? '0' : $amount);
    if ($cents === null || $cents < 0) {
        return ['ok' => false, 'error' => 'Enter the discount as an amount, e.g. 5.00.'];
    }
    if ($cents > 0 && mb_strlen(trim($reason)) < 3) {
        return ['ok' => false, 'error' => 'Enter the reason for the discount.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The discount could not be saved.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null || !in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'That tab is not open.');
    }
    $gross = (int)(psTabOne($conn, "SELECT COALESCE(SUM(line_cents), 0) AS g FROM pos_tab_lines WHERE tab_id = ? AND status = 'ACTIVE' AND settlement_id IS NULL", 'i', [(int)$tab['id']])['g'] ?? 0);
    $paid = (int)(psTabOne($conn, "SELECT COALESCE(SUM(apply_cents), 0) AS p FROM pos_tab_payments WHERE tab_id = ? AND status = 'RECEIVED' AND settlement_id IS NULL", 'i', [(int)$tab['id']])['p'] ?? 0);
    if ($cents > $gross) {
        return psTabFail($conn, true, 'The discount is more than the bill.');
    }
    if ($gross - $cents < $paid) {
        return psTabFail($conn, true, 'Payments already received are more than the bill would be after this discount.');
    }
    psTabExec($conn, 'UPDATE pos_tabs SET discount_cents = ?, discount_reason = ? WHERE id = ?', 'isi', [$cents, mb_substr(trim($reason), 0, 250), (int)$tab['id']]);
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'DISCOUNT', ['from' => (int)$tab['discount_cents'], 'to' => $cents], $reason, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The discount could not be saved.');
    }
    return $res;
}

/**
 * Take a payment. $in: uuid (payment id), method, currency (of the money given), amount (given), apply (towards the
 * bill, tab currency; default the whole balance), tip (tab currency; default 0), tip_percent (alternative to tip),
 * reference. Same rules as a sale's payment (rates, change only in cash, no overpaying by card); only cash moves the
 * drawer — bill part as a cash sale, tip as cash in.
 */
function psTabReceivePayment(mysqli $conn, array $ctx, string $tabUuid, array $in): array
{
    $uuid = strtolower((string)($in['uuid'] ?? ''));
    if (!psTabsEnsureSchema($conn) || !psTabValidUuid($uuid)) {
        return ['ok' => false, 'error' => 'The payment id is not valid.'];
    }
    if ($seen = psTabSeen($conn, $uuid)) {
        return $seen;
    }
    $method = strtoupper(trim((string)($in['method'] ?? '')));
    if (!isset(psPaymentMethods()[$method]) || $method === 'CREDIT') {
        return ['ok' => false, 'error' => 'Choose how the customer is paying (cash, card, EcoCash, bank transfer or other).'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The payment could not be saved.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.');
    }
    if (!in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'Tab ' . $tab['tab_no'] . ' is ' . strtolower($tab['status']) . '.');
    }
    $tabCur = (string)$tab['currency'];
    $lines = psTabAll($conn, 'SELECT * FROM pos_tab_lines WHERE tab_id = ?', 'i', [(int)$tab['id']]);
    $pays = psTabAll($conn, 'SELECT * FROM pos_tab_payments WHERE tab_id = ?', 'i', [(int)$tab['id']]);
    $tot = psTabTotals($conn, $ctx, $tab, $lines, $pays);
    $balance = (int)$tot['balance_cents'];
    $apply = isset($in['apply']) && trim((string)$in['apply']) !== '' ? psDecimalCents((string)$in['apply']) : $balance;
    if ($apply === null || $apply < 0) {
        return psTabFail($conn, true, 'Enter the amount towards the bill.');
    }
    if ($apply > $balance && empty($ctx['trusted'])) {
        return psTabFail($conn, true, 'That is more than the balance of ' . psFxFormat($conn, psMoneyFromCents($balance), $tabCur) . '. Enter the extra as a tip, or give change in cash.');
    }
    $tip = 0;
    if (isset($in['tip_percent']) && trim((string)$in['tip_percent']) !== '') {
        $pct = (float)$in['tip_percent'];
        if ($pct < 0 || $pct > 100) {
            return psTabFail($conn, true, 'Enter a tip percentage between 0 and 100.');
        }
        $tip = (int)round($tot['total_cents'] * $pct / 100);
    } elseif (isset($in['tip']) && trim((string)$in['tip']) !== '') {
        $tip = psDecimalCents((string)$in['tip']);
        if ($tip === null || $tip < 0) {
            return psTabFail($conn, true, 'Enter the tip as an amount, e.g. 2.00.');
        }
    }
    if ($apply + $tip <= 0) {
        return psTabFail($conn, true, 'Enter an amount.');
    }
    // The waiter the tip is for: as chosen, else the tab's waiter, else whoever opened it.
    $tipWaiter = '';
    if ($tip > 0) {
        $tipWaiter = mb_substr(trim((string)($in['tip_waiter'] ?? '')), 0, 250);
        if ($tipWaiter === '') {
            $tipWaiter = trim((string)$tab['waiter']) !== '' ? (string)$tab['waiter'] : (string)$tab['opened_by'];
        }
    }
    $tCur = psFxNormalizeCode((string)($in['currency'] ?? '')) ?: $tabCur;
    require_once __DIR__ . '/cash_controls.php';
    if ($tCur !== $tabCur && !psCompanySplitCurrency($conn, (string)$ctx['company'])) {
        return psTabFail($conn, true, 'Paying in another currency is turned off for this company. Take the payment in ' . $tabCur . '.');
    }
    $given = trim((string)($in['amount'] ?? ''));
    $now = date('Y-m-d H:i:s');
    if ($given === '') {
        // Not given: exactly the amount due (converted, rounded up, for another currency).
        $given = psMoneyFromCents(psTabNeededInCurrency($conn, (string)$ctx['company'], $tabCur, $tCur, $apply + $tip, $now));
    }
    $eval = psEvaluateTenders($conn, (string)$ctx['company'], $tabCur, $apply + $tip,
        [['method' => $method, 'currency' => $tCur, 'amount' => $given, 'reference' => mb_substr(trim((string)($in['reference'] ?? '')), 0, 120)]], $tCur, $now);
    if (empty($eval['ok'])) {
        return psTabFail($conn, true, (string)$eval['error']);
    }
    $t0 = $eval['tenders'][0];
    $changeCents = (int)($eval['change']['amount_cents'] ?? 0); // in the payment currency (change given in it)
    $amountCents = (int)$t0['amount_cents'];
    $netCents = $amountCents - $changeCents;                     // kept, in the payment currency
    // Cash: into the receiving cashier's drawer now.
    $sessionId = (int)($ctx['till_session_id'] ?? 0);
    if ($method === 'CASH') {
        if ($sessionId < 1) {
            return psTabFail($conn, true, 'Open your till before taking cash.');
        }
        $tipCur = $tip > 0 ? (int)round($netCents * $tip / ($apply + $tip)) : 0;
        $billCur = $netCents - $tipCur;
        $fxT = psFxSnapshot($conn, (string)$ctx['company'], $tCur, $now);
        foreach ([[PS_CASH_MOV_CASH_SALE, $billCur, 'TAB', 'Tab payment', 'Tab ' . $tab['tab_no'] . ' payment'], [PS_CASH_MOV_CASH_IN, $tipCur, 'TAB_TIP', 'Tip', 'Tip on tab ' . $tab['tab_no'] . ' for ' . $tipWaiter]] as [$type, $cents, $refType, $reason, $desc]) {
            if ($cents <= 0) {
                continue;
            }
            $r = psCashMovementInsert($conn, ['fx' => $fxT, 'till_session_id' => $sessionId, 'branch' => (string)$tab['branch'], 'movement_at' => $now,
                'movement_type' => $type, 'amount' => psMoneyFromCents($cents), 'reference_type' => $refType, 'reference_id' => $uuid,
                'reason' => $reason, 'description' => $desc, 'created_by' => (string)$ctx['user']]);
            if (empty($r['ok'])) {
                return psTabFail($conn, true, (string)($r['error'] ?? 'The cash could not be recorded.'));
            }
        }
    }
    $count = (int)(psTabOne($conn, 'SELECT COUNT(*) AS n FROM pos_tab_payments WHERE tab_id = ?', 'i', [(int)$tab['id']])['n'] ?? 0) + 1;
    $slip = $tab['tab_no'] . '-P' . $count;
    $sid = $sessionId > 0 ? $sessionId : null;
    if (!psTabExec($conn, 'INSERT INTO pos_tab_payments (uuid, tab_id, slip_no, method, currency, amount_cents, change_cents, apply_cents, tip_cents, tip_waiter, tender_sale_cents, rate, rate_ids, reference, received_by, till_session_id, source, received_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', 'sisssiiiisissssiss',
        [$uuid, (int)$tab['id'], $slip, $method, $tCur, $amountCents, $changeCents, $apply, $tip, $tipWaiter, (int)$t0['sale_cents'] - (int)($eval['change']['sale_cents'] ?? 0),
         (string)$t0['rate'], (string)$t0['rate_ids'], (string)$t0['reference'], (string)$ctx['user'], $sid, (string)$ctx['source'], $now])) {
        return psTabFail($conn, true, 'The payment could not be saved.');
    }
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true, 'slip_no' => $slip, 'balance_cents' => $balance - $apply, 'change' => $changeCents > 0 ? ['currency' => $tCur, 'amount' => psMoneyFromCents($changeCents)] : null];
    if (!psTabEvent($conn, $ctx, $uuid, (int)$tab['id'], 'PAYMENT', ['method' => $method, 'currency' => $tCur, 'amount_cents' => $amountCents, 'apply_cents' => $apply, 'tip_cents' => $tip, 'tip_waiter' => $tipWaiter, 'change_cents' => $changeCents], null, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The payment could not be saved.');
    }
    return $res;
}

/** Amount of $cur needed to cover $saleCents of the tab currency (rounded up to the currency's cents). */
function psTabNeededInCurrency(mysqli $conn, string $company, string $tabCur, string $cur, int $saleCents, string $at): int
{
    if ($cur === $tabCur) {
        return $saleCents;
    }
    $r = psFxRate($conn, $company, $tabCur, $cur, $at);
    if (empty($r['ok'])) {
        return $saleCents;
    }
    // ceil so the converted payment covers the amount due
    [$num, $den] = $r['frac'];
    return (int)ceil($saleCents * (float)$num / (float)$den);
}

/** Reverse a payment before settlement ("Manage tabs"; reason). Cash goes back out of the reverser's drawer. */
function psTabReversePayment(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $paymentUuid, string $reason): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_manage', $conn)) {
        return ['ok' => false, 'error' => 'Reversing a payment needs a supervisor.', 'needs_approval' => true];
    }
    if (mb_strlen(trim($reason)) < 3) {
        return ['ok' => false, 'error' => 'Enter the reason for reversing the payment.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The payment could not be reversed.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab was not found.');
    }
    $p = psTabOne($conn, 'SELECT * FROM pos_tab_payments WHERE uuid = ? AND tab_id = ? FOR UPDATE', 'si', [strtolower($paymentUuid), (int)$tab['id']]);
    if ($p === null) {
        return psTabFail($conn, true, 'That payment was not found on the tab.');
    }
    if ($p['settlement_id'] !== null) {
        return psTabFail($conn, true, 'That payment is part of a settled sale. Refund the sale instead.');
    }
    if ($p['status'] === 'RECEIVED') {
        if ($p['method'] === 'CASH') {
            $sessionId = (int)($ctx['till_session_id'] ?? 0);
            if ($sessionId < 1) {
                return psTabFail($conn, true, 'Open your till to pay the cash back.');
            }
            $net = (int)$p['amount_cents'] - (int)$p['change_cents'];
            $r = psCashMovementInsert($conn, ['fx' => psFxSnapshot($conn, (string)$ctx['company'], (string)$p['currency'], date('Y-m-d H:i:s')),
                'till_session_id' => $sessionId, 'branch' => (string)$tab['branch'], 'movement_type' => PS_CASH_MOV_CASH_OUT,
                'amount' => psMoneyFromCents($net), 'reference_type' => 'TAB_REV', 'reference_id' => (string)$p['uuid'],
                'reason' => 'Tab payment reversed', 'description' => 'Reversed ' . $p['slip_no'] . ': ' . mb_substr(trim($reason), 0, 120), 'created_by' => (string)$ctx['user']]);
            if (empty($r['ok'])) {
                return psTabFail($conn, true, (string)($r['error'] ?? 'The cash could not be recorded.'));
            }
        }
        psTabExec($conn, "UPDATE pos_tab_payments SET status = 'REVERSED', reversed_by = ?, reversed_at = NOW(), reverse_reason = ? WHERE id = ?", 'ssi', [$ctx['user'], mb_substr(trim($reason), 0, 250), (int)$p['id']]);
        psTabRefreshStatus($conn, (int)$tab['id']);
    }
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'REVERSE_PAYMENT', ['payment' => $p['uuid'], 'slip' => $p['slip_no'], 'apply_cents' => (int)$p['apply_cents'], 'tip_cents' => (int)$p['tip_cents']], $reason, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The payment could not be reversed.');
    }
    return $res;
}

/** Holder-only actions: the tab's holder, or an admin (who can take a tab over). */
function psTabIsHolder(array $ctx, array $tab): bool
{
    return strcasecmp((string)$tab['holder'], (string)$ctx['holder']) === 0;
}

/** Move the tab to another table (or walk-in: table 0). "Transfer and merge tabs". Holder only. */
function psTabTransfer(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, int $tableId): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_move', $conn)) {
        return ['ok' => false, 'error' => 'Moving a tab needs a supervisor.', 'needs_approval' => true];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tab could not be moved.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null || !in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'That tab is not open.');
    }
    if (!psTabIsHolder($ctx, $tab)) {
        return psTabFail($conn, true, 'This tab is held by ' . psTabHolderLabel($tab['holder']) . '. Take it over first.', ['not_holder' => true]);
    }
    if ($tableId > 0) {
        $t = psTabOne($conn, 'SELECT id, table_no FROM pos_tables WHERE id = ? AND company_name = ? AND branch = ? AND active = 1 FOR UPDATE', 'iss', [$tableId, $ctx['company'], $tab['branch']]);
        if ($t === null) {
            return psTabFail($conn, true, 'That table was not found.');
        }
        if ($busy = psTabOne($conn, "SELECT tab_no FROM pos_tabs WHERE table_id = ? AND id <> ? AND status IN ('OPEN','PARTIALLY_PAID','PAID') LIMIT 1", 'ii', [$tableId, (int)$tab['id']])) {
            return psTabFail($conn, true, 'Table ' . $t['table_no'] . ' already has tab ' . $busy['tab_no'] . '. Merge the tabs instead.');
        }
    }
    $tid = $tableId > 0 ? $tableId : null;
    psTabExec($conn, 'UPDATE pos_tabs SET table_id = ? WHERE id = ?', 'ii', [$tid, (int)$tab['id']]);
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'TRANSFER', ['from_table' => $tab['table_id'], 'to_table' => $tid], null, $res) || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tab could not be moved.');
    }
    return $res;
}

/** Merge tab $fromUuid into $intoUuid: lines and unsettled payments move; the first tab closes as merged. */
function psTabMerge(mysqli $conn, array $ctx, string $intoUuid, string $actionUuid, string $fromUuid): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_move', $conn)) {
        return ['ok' => false, 'error' => 'Merging tabs needs a supervisor.', 'needs_approval' => true];
    }
    if (strcasecmp($intoUuid, $fromUuid) === 0) {
        return ['ok' => false, 'error' => 'Choose two different tabs.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tabs could not be merged.'];
    }
    // Lock in a fixed order (by uuid) so two merges cannot deadlock.
    [$a, $b] = strcmp($intoUuid, $fromUuid) < 0 ? [$intoUuid, $fromUuid] : [$fromUuid, $intoUuid];
    $ta = psTabLock($conn, $ctx, $a);
    $tb = psTabLock($conn, $ctx, $b);
    $into = strcasecmp($a, $intoUuid) === 0 ? $ta : $tb;
    $from = strcasecmp($a, $intoUuid) === 0 ? $tb : $ta;
    if ($into === null || $from === null || !in_array($into['status'], psTabOpenStatuses(), true) || !in_array($from['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'Both tabs must be open.');
    }
    if (!psTabIsHolder($ctx, $into) || !psTabIsHolder($ctx, $from)) {
        return psTabFail($conn, true, 'Both tabs must be held here. Take them over first.', ['not_holder' => true]);
    }
    if ($into['currency'] !== $from['currency']) {
        return psTabFail($conn, true, 'The tabs are in different currencies (' . $into['currency'] . ' and ' . $from['currency'] . ').');
    }
    psTabExec($conn, 'UPDATE pos_tab_lines SET tab_id = ? WHERE tab_id = ? AND settlement_id IS NULL', 'ii', [(int)$into['id'], (int)$from['id']]);
    psTabExec($conn, 'UPDATE pos_tab_payments SET tab_id = ? WHERE tab_id = ? AND settlement_id IS NULL', 'ii', [(int)$into['id'], (int)$from['id']]);
    psTabExec($conn, 'UPDATE pos_tabs SET discount_cents = discount_cents + ? WHERE id = ?', 'ii', [(int)$from['discount_cents'], (int)$into['id']]);
    psTabExec($conn, "UPDATE pos_tabs SET status = 'CANCELLED', merged_into = ?, cancel_reason = ?, closed_by = ?, closed_at = NOW(), table_id = NULL, discount_cents = 0 WHERE id = ?",
        'issi', [(int)$into['id'], 'Merged into ' . $into['tab_no'], $ctx['user'], (int)$from['id']]);
    psTabRefreshStatus($conn, (int)$into['id']);
    psTabRefreshStatus($conn, (int)$from['id']);
    $res = ['ok' => true, 'tab_uuid' => $into['uuid']];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$into['id'], 'MERGE', ['from' => $from['tab_no'], 'into' => $into['tab_no']], null, $res) || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tabs could not be merged.');
    }
    return $res;
}

/** Cancel an open tab ("Manage tabs"; reason). Only with no payments left (reverse them first). Holder only. */
function psTabCancel(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $reason): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_manage', $conn)) {
        return ['ok' => false, 'error' => 'Cancelling a tab needs a supervisor.', 'needs_approval' => true];
    }
    if (mb_strlen(trim($reason)) < 3) {
        return ['ok' => false, 'error' => 'Enter the reason for cancelling the tab.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tab could not be cancelled.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null || !in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'That tab is not open.');
    }
    if (!psTabIsHolder($ctx, $tab)) {
        return psTabFail($conn, true, 'This tab is held by ' . psTabHolderLabel($tab['holder']) . '. Take it over first.', ['not_holder' => true]);
    }
    if (psTabOne($conn, "SELECT id FROM pos_tab_payments WHERE tab_id = ? AND status = 'RECEIVED' AND settlement_id IS NULL LIMIT 1", 'i', [(int)$tab['id']])) {
        return psTabFail($conn, true, 'This tab has payments. Reverse them before cancelling, or settle the tab.');
    }
    psTabExec($conn, "UPDATE pos_tabs SET status = 'CANCELLED', cancel_reason = ?, closed_by = ?, closed_at = NOW(), table_id = NULL WHERE id = ?", 'ssi', [mb_substr(trim($reason), 0, 250), $ctx['user'], (int)$tab['id']]);
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'CANCEL', ['table_id' => $tab['table_id']], $reason, $res) || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tab could not be cancelled.');
    }
    return $res;
}

/** Reopen a closed tab ("Reopen closed tabs"; reason). Its sale stays as it is; new items settle as a second sale. */
function psTabReopen(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $reason): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!psTabMay($ctx, 'tabs_reopen', $conn)) {
        return ['ok' => false, 'error' => 'Reopening a tab needs a manager.', 'needs_approval' => true];
    }
    if (mb_strlen(trim($reason)) < 3) {
        return ['ok' => false, 'error' => 'Enter the reason for reopening the tab.'];
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tab could not be reopened.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null || $tab['status'] !== PS_TAB_CLOSED) {
        return psTabFail($conn, true, 'Only a closed (settled) tab can be reopened.');
    }
    if ($tab['table_id'] !== null && psTabOne($conn, "SELECT id FROM pos_tabs WHERE table_id = ? AND id <> ? AND status IN ('OPEN','PARTIALLY_PAID','PAID') LIMIT 1", 'ii', [(int)$tab['table_id'], (int)$tab['id']])) {
        psTabExec($conn, 'UPDATE pos_tabs SET table_id = NULL WHERE id = ?', 'i', [(int)$tab['id']]); // the table is in use again: reopen as walk-in
    }
    psTabExec($conn, "UPDATE pos_tabs SET status = 'OPEN', holder = ?, closed_by = NULL, closed_at = NULL WHERE id = ?", 'si', [$ctx['holder'], (int)$tab['id']]);
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'REOPEN', [], $reason, $res) || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tab could not be reopened.');
    }
    return $res;
}

/** Take over a tab held by another till or the web (online only, so the holder is never in doubt). */
function psTabTakeOver(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid): array
{
    if (!psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The action id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tab could not be taken over.'];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null || !in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'That tab is not open.');
    }
    psTabExec($conn, 'UPDATE pos_tabs SET holder = ? WHERE id = ?', 'si', [$ctx['holder'], (int)$tab['id']]);
    psTabRefreshStatus($conn, (int)$tab['id']);
    $res = ['ok' => true];
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'TAKE_OVER', ['from' => $tab['holder'], 'to' => $ctx['holder']], null, $res) || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tab could not be taken over.');
    }
    return $res;
}

function psTabHolderLabel(string $holder): string
{
    if ($holder === PS_TAB_HOLDER_WEB) {
        return 'the web till';
    }
    return preg_match('/^TILL:(\d+)$/', $holder, $m) ? 'desktop till #' . $m[1] : $holder;
}

/* ================================================================== settlement (web) */

/**
 * Settle the tab: when the balance is zero, ONE sale is made from the unsettled lines (their snapshot prices, the
 * tab discount) with the tab's payments as its payments — via psCompleteSale, so invoice number, stock, tax, ZIMRA,
 * receipt and picking slip are exactly as any sale. Cash is not posted again. Idempotent on $settleUuid.
 */
function psTabSettle(mysqli $conn, array $ctx, string $tabUuid, string $settleUuid, array $opts = []): array
{
    $settleUuid = strtolower($settleUuid);
    if (!psTabsEnsureSchema($conn) || !psTabValidUuid($settleUuid)) {
        return ['ok' => false, 'error' => 'The settlement id is not valid.'];
    }
    $done = psTabOne($conn, 'SELECT invoice_number FROM pos_tab_settlements WHERE settle_uuid = ?', 's', [$settleUuid]);
    if ($done !== null) {
        return ['ok' => true, 'duplicate' => true, 'invoice_number' => (string)$done['invoice_number']];
    }
    $loaded = psTabLoad($conn, $ctx, $tabUuid);
    if (empty($loaded['ok'])) {
        return $loaded;
    }
    $tab = $loaded['tab'];
    if (!in_array($tab['status'], psTabOpenStatuses(), true)) {
        return ['ok' => false, 'error' => 'Tab ' . $tab['tab_no'] . ' is ' . strtolower($tab['status']) . '.'];
    }
    if (!psTabIsHolder($ctx, $tab)) {
        return ['ok' => false, 'error' => 'This tab is held by ' . psTabHolderLabel($tab['holder']) . '. Take it over to settle it here.', 'not_holder' => true];
    }
    $tot = $loaded['totals'];
    if ((int)$tot['balance_cents'] !== 0) {
        return ['ok' => false, 'error' => 'The balance is ' . psFxFormat($conn, psMoneyFromCents((int)$tot['balance_cents']), (string)$tab['currency']) . '. Take the rest of the payment first.'];
    }
    $lineIds = [];
    $payIds = [];
    foreach ($loaded['lines'] as $l) {
        if ($l['status'] === 'ACTIVE' && $l['settlement_id'] === null) {
            $lineIds[] = (int)$l['id'];
        }
    }
    $pays = [];
    foreach ($loaded['payments'] as $p) {
        if ($p['status'] === 'RECEIVED' && $p['settlement_id'] === null) {
            $payIds[] = (int)$p['id'];
            $pays[] = $p;
        }
    }
    $fingerprint = sha1(implode(',', $lineIds) . '|' . implode(',', $payIds) . '|' . (int)$tab['discount_cents']);
    $now = date('Y-m-d H:i:s');
    if (!$lineIds) {
        // Nothing to sell (all voided): close without a sale; refund-free only when nothing was paid.
        if ($payIds) {
            return ['ok' => false, 'error' => 'There are payments but nothing to sell. Reverse the payments, then cancel the tab.'];
        }
        return psTabCancel($conn, $ctx, $tabUuid, $settleUuid, 'Closed with no items');
    }
    [$cart, $over] = psTabCart($loaded['lines'], (string)$tab['currency']);
    // The tab's payments as the sale's tenders (bill part only — tips stay off the sale).
    $tenders = [];
    $paidSale = 0;
    foreach ($pays as $p) {
        $apply = (int)$p['apply_cents'];
        if ($apply <= 0) {
            continue;
        }
        $saleShare = (int)$p['apply_cents'] + (int)$p['tip_cents'];
        $amountCur = (int)$p['amount_cents'] - (int)$p['change_cents'];
        $billCur = $saleShare > 0 ? (int)round($amountCur * $apply / $saleShare) : $amountCur;
        $tenders[] = ['method' => (string)$p['method'], 'method_label' => psPaymentMethodLabel((string)$p['method']), 'currency' => (string)$p['currency'],
            'amount_cents' => $billCur, 'sale_cents' => $apply, 'rate' => (string)$p['rate'], 'rate_ids' => (string)$p['rate_ids'], 'reference' => (string)$p['reference']];
        $paidSale += $apply;
    }
    $tenderEval = ['ok' => true, 'is_credit' => false, 'is_split' => count($tenders) > 1, 'total_cents' => (int)$tot['total_cents'],
        'tenders' => $tenders, 'change' => null, 'paid_sale_cents' => $paidSale];
    $tips = (int)$tot['tip_cents'];
    $tableTxt = $tab['table_no'] ? 'Table ' . $tab['table_no'] . ($tab['table_name'] ? ' (' . $tab['table_name'] . ')' : '') : 'Walk-in';
    $money = static fn(int $c) => psFxFormat($conn, psMoneyFromCents($c), (string)$tab['currency']);
    // Tips on the receipt, one line per waiter (they are not part of the sale).
    $tipBy = [];
    foreach ($pays as $p) {
        if ((int)$p['tip_cents'] > 0) {
            $w = psTabStaffName($conn, (string)(($p['tip_waiter'] ?? '') !== '' ? $p['tip_waiter'] : ($tab['waiter'] !== '' ? $tab['waiter'] : $tab['opened_by'])));
            $tipBy[$w] = ($tipBy[$w] ?? 0) + (int)$p['tip_cents'];
        }
    }
    $tipTail = '';
    foreach ($tipBy as $w => $c) {
        $tipTail .= 'Tip for ' . $w . ': ' . $money($c) . "\n";
    }
    $tabCtx = [
        'settle_uuid' => $settleUuid,
        'price_overrides' => $over,
        'discount_cents' => (int)$tot['discount_cents'],
        'tender_eval' => $tenderEval,
        'receipt_head' => 'Tab     : ' . $tab['tab_no'] . ' · ' . $tableTxt . "\n" . ($tab['waiter'] !== '' ? 'Waiter  : ' . psTabStaffName($conn, (string)$tab['waiter']) . "\n" : '')
            . ($tab['customer_name'] !== '' ? 'Guest   : ' . $tab['customer_name'] . "\n" : ''),
        'receipt_tail' => $tips > 0 ? $tipTail . 'Total paid incl. tip: ' . $money((int)$tot['total_cents'] + $tips) . "\n" : '',
        'finalize' => static function (mysqli $conn, string $invoice) use ($ctx, $tab, $settleUuid, $fingerprint, $lineIds, $payIds, $tot, $tips): bool {
            // Same transaction as the sale: the tab must still be exactly what was priced.
            $t = psTabOne($conn, 'SELECT * FROM pos_tabs WHERE id = ? FOR UPDATE', 'i', [(int)$tab['id']]);
            if ($t === null || !in_array($t['status'], psTabOpenStatuses(), true)) {
                return false;
            }
            $l = array_map('intval', array_column(psTabAll($conn, "SELECT id FROM pos_tab_lines WHERE tab_id = ? AND status = 'ACTIVE' AND settlement_id IS NULL ORDER BY id", 'i', [(int)$tab['id']]), 'id'));
            $p = array_map('intval', array_column(psTabAll($conn, "SELECT id FROM pos_tab_payments WHERE tab_id = ? AND status = 'RECEIVED' AND settlement_id IS NULL ORDER BY id", 'i', [(int)$tab['id']]), 'id'));
            if (sha1(implode(',', $l) . '|' . implode(',', $p) . '|' . (int)$t['discount_cents']) !== $fingerprint) {
                return false;
            }
            if (!psTabExec($conn, 'INSERT INTO pos_tab_settlements (tab_id, settle_uuid, invoice_number, source, settled_by, settled_at, total_cents, tip_cents) VALUES (?,?,?,?,?,NOW(),?,?)',
                'issssii', [(int)$tab['id'], $settleUuid, $invoice, (string)$ctx['source'], (string)$ctx['user'], (int)$tot['total_cents'], $tips])) {
                return false;
            }
            $sid = (int)mysqli_insert_id($conn);
            $inL = implode(',', $lineIds);
            $inP = $payIds ? implode(',', $payIds) : '0';
            return mysqli_query($conn, "UPDATE pos_tab_lines SET settlement_id = $sid WHERE id IN ($inL)")
                && mysqli_query($conn, "UPDATE pos_tab_payments SET settlement_id = $sid WHERE id IN ($inP)")
                && psTabExec($conn, "UPDATE pos_tabs SET status = 'CLOSED', closed_by = ?, closed_at = NOW(), table_id = table_id, discount_cents = 0, discount_reason = '', version = version + 1, updated_at = NOW() WHERE id = ?",
                    'si', [(string)$ctx['user'], (int)$tab['id']])
                && psTabEvent($conn, $ctx, $settleUuid, (int)$tab['id'], 'SETTLE', ['invoice' => $invoice, 'total_cents' => (int)$tot['total_cents'], 'tip_cents' => $tips], null,
                    ['ok' => true, 'invoice_number' => $invoice]);
        },
    ];
    $post = [
        'cart' => $cart,
        'currency' => (string)$tab['currency'],
        'customer_master_id' => (string)($tab['customer_master_id'] ?? ''),
        'customer_name' => (string)$tab['customer_name'],
        'dine_option' => (string)($opts['dine_option'] ?? ($tab['table_id'] ? 'SIT_IN' : 'TAKE_AWAY')),
        'till_session_id' => (string)($ctx['till_session_id'] ?? ''),
    ];
    if (!function_exists('psCompleteSale')) {
        if (!defined('PS_SALE_LIBRARY')) {
            define('PS_SALE_LIBRARY', 1);
        }
        require_once dirname(__DIR__) . '/submit_sale2.php';
    }
    $sale = psCompleteSale($conn, $post, $tabCtx);
    if (empty($sale['success'])) {
        // A second click / retry that lost the race: the settlement may have been made meanwhile.
        $done = psTabOne($conn, 'SELECT invoice_number FROM pos_tab_settlements WHERE settle_uuid = ?', 's', [$settleUuid]);
        if ($done !== null) {
            return ['ok' => true, 'duplicate' => true, 'invoice_number' => (string)$done['invoice_number']];
        }
        return ['ok' => false, 'error' => (string)($sale['error'] ?? 'The tab could not be settled.')];
    }
    return ['ok' => true, 'invoice_number' => (string)$sale['invoice_number'], 'message' => (string)($sale['message'] ?? ''), 'tip_cents' => $tips];
}

/* ================================================================== bills */

/** Interim / customer bill text (not a receipt). Records the print. */
function psTabBillText(mysqli $conn, array $ctx, string $tabUuid, bool $record = true): array
{
    $loaded = psTabLoad($conn, $ctx, $tabUuid);
    if (empty($loaded['ok'])) {
        return $loaded;
    }
    $tab = $loaded['tab'];
    $tot = $loaded['totals'];
    $cur = (string)$tab['currency'];
    $m = static fn(int $c) => psFxFormat($conn, psMoneyFromCents($c), $cur);
    $w = 32;
    $line = str_repeat('-', $w) . "\n";
    $lr = static function (string $a, string $b) use ($w): string {
        $space = max(1, $w - mb_strlen($a) - mb_strlen($b));
        return $a . str_repeat(' ', $space) . $b . "\n";
    };
    $company = strtoupper((string)$ctx['company']);
    $t = str_pad($company, $w, ' ', STR_PAD_BOTH) . "\n";
    $t .= str_pad('*** INTERIM BILL ***', $w, ' ', STR_PAD_BOTH) . "\n";
    $t .= str_pad('NOT A RECEIPT', $w, ' ', STR_PAD_BOTH) . "\n" . $line;
    $t .= 'Tab     : ' . $tab['tab_no'] . "\n";
    $t .= 'Table   : ' . ($tab['table_no'] ? $tab['table_no'] . ($tab['table_name'] ? ' (' . $tab['table_name'] . ')' : '') : 'Walk-in') . "\n";
    if ((int)($tab['guest_count'] ?? 0) > 0) {
        $t .= 'Guests  : ' . (int)$tab['guest_count'] . "\n";
    }
    if ($tab['customer_name'] !== '') {
        $t .= 'Customer: ' . $tab['customer_name'] . "\n";
    }
    $t .= 'Waiter  : ' . psTabStaffName($conn, (string)($tab['waiter'] !== '' ? $tab['waiter'] : $tab['opened_by'])) . "\n";
    $t .= 'Date    : ' . date('Y-m-d H:i') . "\n" . $line;
    $billLines = [];
    foreach ($loaded['lines'] as $l) {
        if ($l['status'] !== 'ACTIVE' || $l['settlement_id'] !== null) {
            continue;
        }
        $billLines[] = $l;
    }
    usort($billLines, static function ($a, $b) {
        $ca = trim((string)($a['course'] ?? ''));
        $cb = trim((string)($b['course'] ?? ''));
        if ($ca === '') {
            $ca = "\xFF";
        }
        if ($cb === '') {
            $cb = "\xFF";
        }
        $c = strcasecmp($ca, $cb);
        return $c !== 0 ? $c : ((int)$a['id'] <=> (int)$b['id']);
    });
    $courseHead = null;
    foreach ($billLines as $l) {
        $course = trim((string)($l['course'] ?? ''));
        if ($course === '') {
            $course = 'Other';
        }
        if ($courseHead !== $course) {
            $courseHead = $course;
            $t .= $course . "\n";
        }
        $t .= $l['product'] . "\n";
        if (trim((string)($l['note'] ?? '')) !== '') {
            $t .= '  * ' . trim((string)$l['note']) . "\n";
        }
        $t .= $lr('  ' . $l['quantity'] . ($l['sell_unit'] !== '' ? ' ' . $l['sell_unit'] : '') . ' x ' . $m((int)$l['unit_cents']), $m((int)$l['line_cents']));
    }
    $t .= $line;
    $t .= $lr('Subtotal', $m((int)$tot['gross_cents']));
    if ((int)$tot['discount_cents'] > 0) {
        $t .= $lr('Discount', '-' . $m((int)$tot['discount_cents']));
    }
    if ($tot['tax_cents'] !== null && (int)$tot['tax_cents'] !== 0) {
        $t .= $lr('VAT incl.', $m((int)$tot['tax_cents']));
    }
    $t .= $lr('TOTAL', $m((int)$tot['total_cents']));
    if ((int)$tot['paid_cents'] > 0) {
        $t .= $lr('Paid', $m((int)$tot['paid_cents']));
    }
    if ((int)$tot['tip_cents'] > 0) {
        $t .= $lr('Tips', $m((int)$tot['tip_cents']));
    }
    $t .= $lr('BALANCE DUE', $m((int)$tot['balance_cents']));
    $t .= $line . str_pad('Thank you', $w, ' ', STR_PAD_BOTH) . "\n\n";
    if ($record) {
        psTabEvent($conn, $ctx, psTabUuid(), (int)$tab['id'], 'PRINT_BILL', ['total_cents' => (int)$tot['total_cents'], 'balance_cents' => (int)$tot['balance_cents']], null, ['ok' => true]);
    }
    return ['ok' => true, 'text' => $t, 'tab' => $tab, 'totals' => $tot];
}

/** Payment slip text for one payment (not fiscal). */
function psTabSlipText(mysqli $conn, array $ctx, string $tabUuid, string $paymentUuid): array
{
    $loaded = psTabLoad($conn, $ctx, $tabUuid);
    if (empty($loaded['ok'])) {
        return $loaded;
    }
    $tab = $loaded['tab'];
    $p = null;
    foreach ($loaded['payments'] as $x) {
        if (strcasecmp($x['uuid'], $paymentUuid) === 0) {
            $p = $x;
        }
    }
    if ($p === null) {
        return ['ok' => false, 'error' => 'That payment was not found.'];
    }
    $tc = (string)$tab['currency'];
    $m = static fn(int $c, string $cur) => psFxFormat($conn, psMoneyFromCents($c), $cur);
    $t = strtoupper((string)$ctx['company']) . "\nPAYMENT SLIP — NOT A RECEIPT\n" . str_repeat('-', 32) . "\n";
    $t .= 'Slip    : ' . $p['slip_no'] . "\nTab     : " . $tab['tab_no'] . "\nDate    : " . $p['received_at'] . "\n";
    $t .= 'Method  : ' . psPaymentMethodLabel($p['method']) . ($p['reference'] !== '' ? ' (' . $p['reference'] . ')' : '') . "\n";
    $t .= 'Given   : ' . $m((int)$p['amount_cents'], (string)$p['currency']) . "\n";
    if ((int)$p['change_cents'] > 0) {
        $t .= 'Change  : ' . $m((int)$p['change_cents'], (string)$p['currency']) . "\n";
    }
    $t .= 'To bill : ' . $m((int)$p['apply_cents'], $tc) . "\n";
    if ((int)$p['tip_cents'] > 0) {
        $t .= 'Tip     : ' . $m((int)$p['tip_cents'], $tc) . "\n";
        if ((string)($p['tip_waiter'] ?? '') !== '') {
            $t .= 'Tip for : ' . psTabStaffName($conn, (string)$p['tip_waiter']) . "\n";
        }
    }
    $t .= 'Balance : ' . $m((int)$loaded['totals']['balance_cents'], $tc) . "\n" . ($p['status'] === 'REVERSED' ? "*** REVERSED ***\n" : '') . "\n";
    return ['ok' => true, 'text' => $t];
}

/* ================================================================== desktop tills (offline) */

/**
 * A till settled the tab offline with its own fiscal sale (already synced: $invoice). Mark exactly the lines and
 * payments the till sold as settled and close the tab. Lines / payments the till never saw (added on the web
 * meanwhile) stay on the tab, which then stays open for them. Idempotent on $actionUuid. Holder only.
 * Returns retry => true when a line or payment the till sold has not reached the server yet.
 */
function psTabSettleFromTill(mysqli $conn, array $ctx, string $tabUuid, string $actionUuid, string $invoice, array $lineUuids, array $payUuids, int $totalCents, int $tipCents): array
{
    if (!psTabsEnsureSchema($conn) || !psTabValidUuid($actionUuid)) {
        return ['ok' => false, 'error' => 'The settlement id is not valid.'];
    }
    if ($seen = psTabSeen($conn, strtolower($actionUuid))) {
        return $seen;
    }
    if (!mysqli_begin_transaction($conn)) {
        return ['ok' => false, 'error' => 'The tab could not be settled.', 'retry' => true];
    }
    $tab = psTabLock($conn, $ctx, $tabUuid);
    if ($tab === null) {
        return psTabFail($conn, true, 'That tab is not on the server yet.', ['retry' => true]);
    }
    if (!in_array($tab['status'], psTabOpenStatuses(), true)) {
        return psTabFail($conn, true, 'Tab ' . $tab['tab_no'] . ' was already ' . strtolower($tab['status']) . ' on the server when the till settled it as sale ' . $invoice . '.');
    }
    if (!psTabIsHolder($ctx, $tab)) {
        return psTabFail($conn, true, 'Tab ' . $tab['tab_no'] . ' was taken over by ' . psTabHolderLabel((string)$tab['holder']) . ' before the till settled it as sale ' . $invoice . '.', ['not_holder' => true]);
    }
    $ids = static function (string $table, array $uuids) use ($conn, $tab): ?array {
        $uuids = array_values(array_unique(array_map('strtolower', array_filter($uuids, 'psTabValidUuid'))));
        if (!$uuids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($uuids), '?'));
        $rows = psTabAll($conn, "SELECT id FROM $table WHERE tab_id = ? AND settlement_id IS NULL AND uuid IN ($in)", 'i' . str_repeat('s', count($uuids)), array_merge([(int)$tab['id']], $uuids));
        return count($rows) === count($uuids) ? array_map('intval', array_column($rows, 'id')) : null;
    };
    $lineIds = $ids('pos_tab_lines', $lineUuids);
    $payIds = $ids('pos_tab_payments', $payUuids);
    if ($lineIds === null || $payIds === null || !$lineIds) {
        return psTabFail($conn, true, 'Waiting for the tab\'s items and payments to sync.', ['retry' => true]);
    }
    if (!psTabExec($conn, 'INSERT INTO pos_tab_settlements (tab_id, settle_uuid, invoice_number, source, settled_by, settled_at, total_cents, tip_cents) VALUES (?,?,?,?,?,NOW(),?,?)',
        'issssii', [(int)$tab['id'], strtolower($actionUuid), $invoice, (string)$ctx['source'], (string)$ctx['user'], $totalCents, $tipCents])) {
        return psTabFail($conn, true, 'The tab could not be settled.', ['retry' => true]);
    }
    $sid = (int)mysqli_insert_id($conn);
    mysqli_query($conn, "UPDATE pos_tab_lines SET settlement_id = $sid WHERE id IN (" . implode(',', $lineIds) . ')');
    if ($payIds) {
        mysqli_query($conn, "UPDATE pos_tab_payments SET settlement_id = $sid WHERE id IN (" . implode(',', $payIds) . ')');
    }
    $left = psTabOne($conn, "SELECT COUNT(*) AS n FROM pos_tab_lines WHERE tab_id = ? AND status = 'ACTIVE' AND settlement_id IS NULL", 'i', [(int)$tab['id']]);
    $res = ['ok' => true, 'invoice_number' => $invoice];
    if ((int)($left['n'] ?? 0) === 0) {
        psTabExec($conn, "UPDATE pos_tabs SET status = 'CLOSED', closed_by = ?, closed_at = NOW(), discount_cents = 0, discount_reason = '', version = version + 1, updated_at = NOW() WHERE id = ?",
            'si', [(string)$ctx['user'], (int)$tab['id']]);
    } else {
        // Items added elsewhere while the till was offline: they stay open on the tab.
        psTabExec($conn, "UPDATE pos_tabs SET discount_cents = 0, discount_reason = '' WHERE id = ?", 'i', [(int)$tab['id']]);
        psTabRefreshStatus($conn, (int)$tab['id']);
        $res['left_open'] = (int)$left['n'];
    }
    if (!psTabEvent($conn, $ctx, strtolower($actionUuid), (int)$tab['id'], 'SETTLE', ['invoice' => $invoice, 'total_cents' => $totalCents, 'tip_cents' => $tipCents, 'source' => $ctx['source']], null, $res)
        || !mysqli_commit($conn)) {
        return psTabFail($conn, true, 'The tab could not be settled.', ['retry' => true]);
    }
    return $res;
}

/** What a till downloads: the switch, the branch's tables, staff for waiters, and the open tabs with their lines and payments. */
function psTabTillSeed(mysqli $conn, string $company, string $branch): array
{
    $on = psTabsEnabled($conn, $company);
    if (!$on || !psTabsEnsureSchema($conn)) {
        return ['enabled' => $on, 'service_mode' => 'retail', 'tables' => [], 'waiters' => [], 'open' => []];
    }
    $ctx = ['company' => $company, 'branch' => $branch, 'level' => '', 'user' => '', 'holder' => '', 'source' => 'SEED'];
    $tabs = [];
    foreach (psTabList($conn, $ctx) as $t) {
        $id = (int)$t['id'];
        $tabs[] = [
            'uuid' => $t['uuid'], 'tab_no' => $t['tab_no'], 'status' => $t['status'], 'currency' => $t['currency'], 'holder' => $t['holder'],
            'table_id' => $t['table_id'] !== null ? (int)$t['table_id'] : 0, 'customer_name' => $t['customer_name'], 'waiter' => $t['waiter'],
            'opened_by' => $t['opened_by'], 'opened_at' => $t['opened_at'], 'discount' => psMoneyFromCents((int)$t['discount_cents']),
            'discount_reason' => (string)$t['discount_reason'], 'guest_count' => (int)($t['guest_count'] ?? 0), 'version' => (int)$t['version'],
            'lines' => array_map(static fn($l) => ['uuid' => $l['uuid'], 'product_id' => (string)$l['product_id'], 'product' => $l['product'],
                'pack_id' => (int)$l['pack_id'], 'sell_unit' => (string)$l['sell_unit'], 'quantity' => (string)$l['quantity'],
                'unit_price' => psMoneyFromCents((int)$l['unit_cents']), 'line_total' => psMoneyFromCents((int)$l['line_cents']), 'status' => $l['status'],
                'void_reason' => (string)$l['void_reason'], 'round' => (int)$l['round_no'], 'added_by' => $l['added_by'], 'added_at' => $l['added_at'],
                'note' => (string)($l['note'] ?? ''), 'course' => (string)($l['course'] ?? ''),
                'kitchen_status' => (string)($l['kitchen_status'] ?? '')],
                psTabAll($conn, 'SELECT * FROM pos_tab_lines WHERE tab_id = ? AND settlement_id IS NULL ORDER BY id', 'i', [$id])),
            'payments' => array_map(static fn($p) => ['uuid' => $p['uuid'], 'slip_no' => $p['slip_no'], 'method' => $p['method'], 'currency' => $p['currency'],
                'amount' => psMoneyFromCents((int)$p['amount_cents']), 'change' => psMoneyFromCents((int)$p['change_cents']),
                'apply' => psMoneyFromCents((int)$p['apply_cents']), 'tip' => psMoneyFromCents((int)$p['tip_cents']), 'tip_waiter' => (string)$p['tip_waiter'],
                'reference' => (string)$p['reference'], 'received_by' => $p['received_by'], 'received_at' => $p['received_at'], 'status' => $p['status']],
                psTabAll($conn, 'SELECT * FROM pos_tab_payments WHERE tab_id = ? AND settlement_id IS NULL ORDER BY id', 'i', [$id])),
        ];
    }
    return [
        'enabled' => true,
        'service_mode' => psTabsServiceMode($conn, $company), // mixed | restaurant (desktop board-first when restaurant)
        'tables' => array_map(static fn($t) => ['id' => (int)$t['id'], 'no' => (string)$t['table_no'], 'name' => (string)$t['name'], 'sort' => (int)$t['sort_order']],
            psTabTables($conn, $company, $branch)),
        'waiters' => psTabWaiters($conn, $company, $branch),
        'open' => $tabs,
    ];
}
