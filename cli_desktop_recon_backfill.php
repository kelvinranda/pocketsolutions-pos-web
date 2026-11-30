<?php
/**
 * 2026-11-30 — Backfill: Windows-till drawer counts as reconciliations.
 *
 * Until now a Windows till's close (includes/desktop_sync.php psDtPushSessionClose) saved the drawer count only on the
 * till session (sessions.expected_cash / actual_cash / variance, other currencies as text in closure_notes) and never
 * in cash_reconciliations, so the Reconciliations report and the short / over figures left those tills out.
 * New closes are now saved there too; this script adds the missing ones for sessions closed before.
 *
 *   php cli_desktop_recon_backfill.php              dry run on the configured database: lists what it would add
 *   php cli_desktop_recon_backfill.php --apply      adds them
 *   php cli_desktop_recon_backfill.php --db=NAME    another database on the same server (e.g. a copy, to test)
 *
 * Safe to run again: a session that already has a reconciliation in a currency is skipped (psDtRecordReconciliation).
 * Base-currency figures come from the session's own columns. Other currencies are read from the closing notes
 * ("ZWG: expected 120.00, counted 100.00, variance -20.00 (...)"); a line that cannot be read is listed, not guessed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = __DIR__;

if (getenv('PS_RECON_BACKFILL_CHILD') !== '1') {
    $db = '';
    $apply = false;
    foreach (array_slice($argv, 1) as $a) {
        if (strpos($a, '--db=') === 0) {
            $db = substr($a, 5);
        } elseif ($a === '--apply') {
            $apply = true;
        } else {
            fwrite(STDERR, "Unknown option: $a\n");
            exit(2);
        }
    }
    require $root . '/includes/ps_config_bootstrap.php';
    $cfg = psConfigResolve();
    if ($db !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $db)) {
        fwrite(STDERR, "Bad database name.\n");
        exit(2);
    }
    $env = getenv();
    $env['PS_DB_HOST'] = $cfg['servername'];
    $env['PS_DB_USER'] = $cfg['username'];
    $env['PS_DB_PASS'] = $cfg['password'];
    $env['PS_DB_NAME'] = $db !== '' ? $db : (string)$cfg['dbname'];
    $env['PS_RECON_BACKFILL_CHILD'] = '1';
    $env['PS_RECON_BACKFILL_APPLY'] = $apply ? '1' : '0';
    $p = proc_open([PHP_BINARY, __FILE__], [1 => STDOUT, 2 => STDERR], $pipes, $root, $env);
    exit(proc_close($p));
}

ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.cache_limiter', '');
session_start();
require $root . '/pockets_config.php';
require_once $root . '/includes/desktop_sync.php';
require_once $root . '/includes/cash_reconciliation.php';
require_once $root . '/includes/currency.php';

$apply = getenv('PS_RECON_BACKFILL_APPLY') === '1';
$conn = psDbConnect($servername, $username, $password, $dbname);
if (!$conn) {
    fwrite(STDERR, "Could not connect to $dbname.\n");
    exit(1);
}
mysqli_set_charset($conn, 'utf8mb4');
mysqli_report(MYSQLI_REPORT_OFF);
if (!psEnsureCashReconciliationModule($conn) || !psFxEnsureTransactionColumns($conn)) {
    fwrite(STDERR, "The reconciliation tables could not be checked.\n");
    exit(1);
}
echo "Database: $dbname — " . ($apply ? 'APPLYING' : 'dry run (nothing is written; add --apply to write)') . "\n\n";

$res = mysqli_query($conn, "SELECT s.id, s.branch, s.cashier_email, s.closed_by, s.closed_at, s.expected_cash, s.actual_cash, s.closure_notes
    FROM sessions s
    WHERE s.status = 'CLOSED' AND s.closure_notes LIKE 'Closed on desktop till %'
      AND s.expected_cash IS NOT NULL AND s.actual_cash IS NOT NULL
    ORDER BY s.id");
if ($res === false) {
    fwrite(STDERR, "Sessions could not be read.\n");
    exit(1);
}

$added = 0;
$skipped = 0;
$unread = [];
$short = [];
while ($s = mysqli_fetch_assoc($res)) {
    $sid = (int)$s['id'];
    $notes = (string)$s['closure_notes'];
    $tillCode = preg_match('/^Closed on desktop till ([^.\s]+)\./', $notes, $m) ? $m[1] : '';
    // The company (for its base currency) from the till that closed it.
    $company = '';
    $st = mysqli_prepare($conn, 'SELECT company_name FROM desktop_tills WHERE till_code = ? AND branch = ? ORDER BY id DESC LIMIT 1');
    mysqli_stmt_bind_param($st, 'ss', $tillCode, $s['branch']);
    mysqli_stmt_execute($st);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    mysqli_stmt_close($st);
    if ($row) {
        $company = (string)$row['company_name'];
    }
    $base = psFxBase($conn, $company);
    $at = (string)($s['closed_at'] ?: date('Y-m-d H:i:s'));
    $by = trim((string)($s['closed_by'] ?? '')) ?: (string)$s['cashier_email'];
    $label = 'Counted on Windows till ' . ($tillCode !== '' ? $tillCode : '?') . ' at close (added from the session, ' . date('Y-m-d') . ').';

    $rows = [['currency' => $base, 'expected' => number_format((float)$s['expected_cash'], 2, '.', ''),
        'counted' => number_format((float)$s['actual_cash'], 2, '.', '')]];
    if (($p = strpos($notes, '[Other currencies]')) !== false) {
        foreach (explode(';', substr($notes, $p + strlen('[Other currencies]'))) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^([A-Z]{3}): expected (-?\d+(?:\.\d+)?), counted (-?\d+(?:\.\d+)?), variance/', $part, $mm)) {
                $rows[] = ['currency' => $mm[1], 'expected' => $mm[2], 'counted' => $mm[3]];
            } else {
                $unread[] = "session #$sid: $part";
            }
        }
    }
    foreach ($rows as $r) {
        $exists = mysqli_query($conn, 'SELECT 1 FROM cash_reconciliations WHERE till_session_id = ' . $sid
            . ($r['currency'] === $base
                ? " AND (currency IS NULL OR currency = '' OR currency = '" . mysqli_real_escape_string($conn, $base) . "')"
                : " AND currency = '" . mysqli_real_escape_string($conn, $r['currency']) . "'") . ' LIMIT 1');
        if ($exists && mysqli_fetch_assoc($exists)) {
            $skipped++;
            continue;
        }
        $var = psCashReconciliationComputeVarianceStatus($r['counted'], $r['expected']);
        $line = sprintf('session #%d  %s  %s  %-9s %s  expected %s, counted %s, variance %s', $sid, $s['branch'], $at,
            $var['status'], $r['currency'], $r['expected'], $r['counted'], $var['variance']);
        echo $line . "\n";
        if ($var['status'] !== PS_CASH_RECON_STATUS_BALANCED) {
            $short[] = $line;
        }
        if ($apply) {
            mysqli_begin_transaction($conn);
            if (psDtRecordReconciliation($conn, $sid, (string)$s['branch'], $r['currency'], $base, $r['expected'], $r['counted'], $at, $by, $label)) {
                mysqli_commit($conn);
            } else {
                mysqli_rollback($conn);
                fwrite(STDERR, "  could not add session #$sid {$r['currency']}\n");
                continue;
            }
        }
        $added++;
    }
}

echo "\n" . ($apply ? 'Added' : 'Would add') . ": $added reconciliation(s), " . count($short) . " of them short or over.\n";
echo "Already there (skipped): $skipped\n";
if ($unread) {
    echo "Other-currency counts that could not be read (not added):\n  " . implode("\n  ", $unread) . "\n";
}
mysqli_close($conn);
