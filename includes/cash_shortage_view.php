<?php
/**
 * 2026-11-26: the shortage summary shared by the Cash Reconciliation Report and the Till Closure Report —
 * total short / over / net per drawer currency, then the same per cashier. Built from each session's LAST count per
 * drawer (see psCashReportingVarianceByCashier). Amounts stay in their own currency (counts store no rate).
 */
require_once __DIR__ . '/cash_reporting.php';

/** One money amount in its currency, with the short / over tone. $tone: 'short' | 'over' | 'net' | ''. */
function psCashShortMoney(mysqli $conn, string $amount, string $currency, string $tone = ''): string
{
    $v = (float)$amount;
    $cls = '';
    if ($tone === 'short' && $v > 0) {
        $cls = 'ps-short';
    } elseif ($tone === 'over' && $v > 0) {
        $cls = 'ps-over';
    } elseif ($tone === 'net') {
        $cls = $v < 0 ? 'ps-short' : ($v > 0 ? 'ps-over' : '');
    }
    $txt = htmlspecialchars(psFxFormat($conn, $amount, $currency), ENT_QUOTES, 'UTF-8');
    return $cls !== '' ? '<span class="' . $cls . '">' . $txt . '</span>' : $txt;
}

/** Short and over cells for one count row (variance = counted − expected). */
function psCashShortOverCells(mysqli $conn, $variance, string $currency): string
{
    $v = (float)$variance;
    $short = number_format($v < 0 ? -$v : 0, 2, '.', '');
    $over = number_format($v > 0 ? $v : 0, 2, '.', '');
    return '<td class="num">' . ($v < 0 ? psCashShortMoney($conn, $short, $currency, 'short') : '<span class="ps-muted">—</span>') . '</td>'
        . '<td class="num">' . ($v > 0 ? psCashShortMoney($conn, $over, $currency, 'over') : '<span class="ps-muted">—</span>') . '</td>';
}

/**
 * The summary block: totals per currency, then per cashier.
 *
 * @param array{ok:bool,rows:list<array>,totals:array<string,array>} $vbc from psCashReportingVarianceByCashier
 * @param string $scope words for "what is counted", e.g. "the last count of each session in this range"
 */
function psCashShortageSummaryHtml(mysqli $conn, array $vbc, string $scope): string
{
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ob_start();
    ?>
    <section class="ps-card ps-shortage" aria-label="Shortages and overs">
        <div class="ps-card-header">
            <h2 class="ps-card-title">Cash short and over</h2>
            <p class="ps-card-desc">From <?php echo $h($scope); ?>. <strong class="ps-short">Short</strong> = less cash than expected,
                <strong class="ps-over">over</strong> = more. Each currency's drawer is counted on its own and never converted.</p>
        </div>
        <div class="ps-card-content">
            <?php if (empty($vbc['totals'])): ?>
                <p class="ps-muted">No cash counts in this selection.</p>
            <?php else: ?>
                <div class="ps-kpi-grid">
                    <?php foreach ($vbc['totals'] as $cur => $t): ?>
                        <div class="ps-kpi">
                            <div class="ps-kpi-label">Total short (<?php echo $h($cur); ?>)</div>
                            <div class="ps-kpi-value"><?php echo psCashShortMoney($conn, $t['short'], $cur, 'short'); ?></div>
                            <div class="ps-kpi-sub"><?php echo (int)$t['short_n']; ?> short of <?php echo (int)$t['counts']; ?> count<?php echo (int)$t['counts'] === 1 ? '' : 's'; ?></div>
                        </div>
                        <div class="ps-kpi">
                            <div class="ps-kpi-label">Total over (<?php echo $h($cur); ?>)</div>
                            <div class="ps-kpi-value"><?php echo psCashShortMoney($conn, $t['over'], $cur, 'over'); ?></div>
                            <div class="ps-kpi-sub"><?php echo (int)$t['over_n']; ?> over</div>
                        </div>
                        <div class="ps-kpi">
                            <div class="ps-kpi-label">Net (<?php echo $h($cur); ?>)</div>
                            <div class="ps-kpi-value"><?php echo psCashShortMoney($conn, $t['net'], $cur, 'net'); ?></div>
                            <div class="ps-kpi-sub">over minus short</div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php // 2026-11-30 (owner): the table lists only who is short or over; balanced drawers are left out.
                $off = array_values(array_filter($vbc['rows'], static fn (array $r): bool => (float)$r['short'] > 0 || (float)$r['over'] > 0)); ?>
                <?php if (!$off): ?>
                    <p class="ps-muted">No cashier is short or over in this selection: every count balanced.</p>
                <?php else: ?>
                <div class="ps-table-wrap">
                    <table class="ps-table">
                        <thead>
                            <tr><th>Cashier</th><th>Drawer</th><th class="num">Sessions</th><th class="num">Short</th><th class="num">Over</th><th class="num">Net</th><th class="num">Times short</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($off as $r): ?>
                            <tr>
                                <td><?php echo $h($r['cashier'] !== '' ? $r['cashier'] : '(unknown)'); ?></td>
                                <td><?php echo $h($r['currency']); ?></td>
                                <td class="num"><?php echo (int)$r['sessions']; ?></td>
                                <td class="num"><?php echo (float)$r['short'] > 0 ? psCashShortMoney($conn, $r['short'], $r['currency'], 'short') : '<span class="ps-muted">—</span>'; ?></td>
                                <td class="num"><?php echo (float)$r['over'] > 0 ? psCashShortMoney($conn, $r['over'], $r['currency'], 'over') : '<span class="ps-muted">—</span>'; ?></td>
                                <td class="num"><?php echo psCashShortMoney($conn, $r['net'], $r['currency'], 'net'); ?></td>
                                <td class="num"><?php echo (int)$r['short_n']; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php
    return (string)ob_get_clean();
}

/** The "Session" picker for a GET filter form. */
function psCashSessionSelectHtml(array $choices, int $selected, string $name = 'till_session_id'): string
{
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $out = '<select name="' . $h($name) . '" aria-label="Session"><option value="0">All sessions</option>';
    $found = false;
    foreach ($choices as $c) {
        $sel = (int)$c['id'] === $selected;
        $found = $found || $sel;
        $out .= '<option value="' . (int)$c['id'] . '"' . ($sel ? ' selected' : '') . '>' . $h($c['label']) . '</option>';
    }
    if ($selected > 0 && !$found) {
        $out .= '<option value="' . $selected . '" selected>#' . $selected . '</option>';
    }
    return $out . '</select>';
}
