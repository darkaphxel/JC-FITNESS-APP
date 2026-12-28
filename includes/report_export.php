<?php
// ============================================================
// JC Fitness — shared Reports Excel export (one workbook per tab)
// Used by project_manager/reports_export.php and
// brand_ambassador/reports_export.php. Same filters and the same shared
// functions as the on-screen report (includes/report_view.php), so every
// number matches the screen.
//
// Every workbook has the "Report sheet + lists" layout (includes/jc_report_xlsx.php):
//   Summary   KPI cards · numbered sections, each table with its chart beside it ·
//             Highlights · How these numbers are counted — prints like a report
//   Lists     every row behind it (all payments, new members…): frozen header,
//             filter arrows, print titles
// One branch (a Brand Ambassador, or a PM who picked a branch): no Branch columns.
//
// The caller authenticates, then sets $RX and includes this file:
//   $RX = [
//     'tabs'          => ['revenue' => 'Revenue', ...],
//     'branch_locked' => bool,   // true: 'branch_id' only; GET branch_id ignored
//     'branch_id'     => int,
//   ];
// GET: tab, period, from, to, branch_id (unlocked only)
// Pure PHP (JcXlsx) — this XAMPP has ext-zip disabled.
// ============================================================

require_once __DIR__ . '/jc_report_xlsx.php';
require_once __DIR__ . '/analytics_functions.php';   // anEngagement() — same "active" + visit rules as Reports

// ── Filters (identical resolution to the on-screen report) ───────────────────
$TABS      = $RX['tabs'];
$tab       = array_key_exists($_GET['tab'] ?? '', $TABS) ? $_GET['tab'] : array_key_first($TABS);
$branch_id = !empty($RX['branch_locked']) ? (int)$RX['branch_id'] : rptResolveBranch($_GET['branch_id'] ?? 0);
$bid       = $branch_id ?: null;
$period    = rptResolvePeriod($_GET['period'] ?? 'this_month', $_GET['from'] ?? null, $_GET['to'] ?? null);
$df = $period['from'];
$dt = $period['to'];
$filterLine = rptFilterLine($bid, $df, $dt);

$R = new JcReportXlsx($TABS[$tab] . ' Report', $filterLine, ['by' => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))]);
$C  = JcReportXlsx::C;
$MA = JcReportXlsx::MONEY_AXIS;
$ML = JcReportXlsx::MONEY_LABEL;
$ser = [JcReportXlsx::class, 'ser'];
$cat = [JcReportXlsx::class, 'cat'];
$frac   = fn($part, $whole) => $whole > 0 ? $part / $whole : null;
$peso   = fn($v) => '₱' . number_format((float)$v, 2);
$pctTxt = fn($f) => $f === null ? '—' : number_format(100 * $f, 1) . '%';
$plural = fn(int $n, string $one, ?string $many = null) => number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
$dec    = fn($s) => html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
/** Doughnut label indexes to hide (slices under 4% would print on top of each other). */
$small  = fn(array $values) => array_keys(array_filter(array_values($values), fn($v) => array_sum($values) > 0 && $v / array_sum($values) < 0.04));
$channel = fn($v) => ['online' => 'Online', 'walk-in' => 'Walk-in', 'ambassador' => 'Club Admin'][strtolower((string)$v)] ?? ($v ? ucfirst((string)$v) : 'Unknown');
$sameRule = 'Numbers match the Reports page for the same period and branch.';
$allBranches = !$bid;   // a Branch column / a by-branch section only when the report covers every branch
/** A list's columns without the Branch column when the report is about one branch ($cols keyed by name). */
$cols = fn(array $c) => array_values($allBranches ? $c : array_diff_key($c, ['branch' => 1]));
$rowsFor = fn(array $rows) => array_map(fn($r) => array_values($allBranches ? $r : array_diff_key($r, ['branch' => 1])), $rows);

if ($tab === 'revenue') {
    $rev  = rptRevenueSummary($df, $dt, $bid);
    $plan = rptRevenueByPlan($df, $dt, $bid);
    $meth = rptRevenueByMethod($df, $dt, $bid);
    $br   = $bid ? [] : rptRevenueByBranch($df, $dt, null);
    $tx   = rptTransactions($df, $dt, $bid);
    $total = (float)$rev['total_collected'];

    $R->summary([
        ['label' => 'Total collected', 'value' => $total, 'fmt' => 'money0', 'note' => 'Completed payments in the period', 'tone' => 'success'],
        ['label' => 'Payments', 'value' => (int)$rev['transactions'], 'fmt' => 'int', 'note' => 'Completed payments', 'tone' => 'info'],
        ['label' => 'Average payment', 'value' => (float)$rev['average'], 'fmt' => 'money0', 'note' => 'Total collected ÷ payments', 'tone' => 'neutral'],
        ['label' => 'Waiting to verify', 'value' => (float)$rev['pending_amount'], 'fmt' => 'money0', 'note' => $plural((int)$rev['pending_count'], 'payment') . ' not verified yet', 'tone' => $rev['pending_count'] ? 'warning' : 'neutral'],
    ]);

    $share = ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $total > 0 ? 1 : null];
    $hasFeeLine = in_array(-2, array_map('intval', array_column($plan, 'plan_id')), true);
    $R->section('Revenue by plan', 'Completed payments dated in the period, by what they paid for. Share = of total collected.'
        . ($hasFeeLine ? ' One-time sign-up fees are their own line; those payments also count on their plan\'s line.' : ''),
        [['label' => 'Plan', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => $hasFeeLine ? (int)$rev['transactions'] : 'sum'],
         ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'], $share],
        array_map(fn($r) => [$r['plan_name'], (int)$r['transactions'], (float)$r['total'], $frac((float)$r['total'], $total)], $plan),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 2, ['hideSmall' => $small(array_column($plan, 'total'))])]],
        ['empty' => 'No completed payments in this period']);

    $R->section('Revenue by payment method', 'Completed payments dated in the period.',
        [['label' => 'Method', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'], $share],
        array_map(fn($r) => [$r['payment_method'] ?: 'Unknown', (int)$r['transactions'], (float)$r['total'], $frac((float)$r['total'], $total)], $meth),
        fn($sh, $t) => ['type' => 'bar', 'cat' => $cat($sh, $t), 'valFmt' => $MA, 'series' => [$ser($sh, $t, 2, ['labels' => 1, 'labelFmt' => $ML, 'color' => $C['brand']])]],
        ['empty' => 'No completed payments in this period']);

    if ($br) {
        $R->section('Revenue by branch', "Completed payments dated in the period, by the member's branch (a venue rental by where it was paid).",
            [['label' => 'Branch', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'], $share],
            array_map(fn($r) => [$r['branch_name'], (int)$r['transactions'], (float)$r['total'], $frac((float)$r['total'], $total)], $br),
            fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => $MA, 'gap' => 90, 'series' => [$ser($sh, $t, 2, ['labels' => 1, 'labelFmt' => $ML, 'color' => $C['info']])]],
            ['empty' => 'No completed payments in this period']);
    }

    // Every payment in the period by status (the Payments list, summarised)
    $byStatus = [];
    foreach ($tx as $p) {
        $s = $p['payment_status'] ?: 'Unknown';
        $byStatus[$s] = ($byStatus[$s] ?? ['n' => 0, 'amt' => 0.0]);
        $byStatus[$s]['n']++;
        $byStatus[$s]['amt'] += (float)$p['amount'];
    }
    $order = array_flip(['Completed', 'Pending', 'Failed', 'Refunded']);
    uksort($byStatus, fn($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9) ?: strcmp($a, $b));
    $statusColor = ['Completed' => $C['success'], 'Pending' => $C['warning'], 'Failed' => $C['brand'], 'Refunded' => $C['faint']];
    $R->section('Payments by status', 'Every payment dated in the period, any status. Only Completed payments count as revenue. Share = of the payments.',
        [['label' => 'Status', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'],
         ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['info'], 'barMax' => 1, 'total' => $tx ? 1 : null]],
        array_map(fn($s, $v) => [$s, $v['n'], $v['amt'], $frac($v['n'], count($tx))], array_keys($byStatus), $byStatus),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 1, ['pointColors' => array_map(fn($s) => $statusColor[$s] ?? $C['muted'], array_keys($byStatus)),
                                                                                                    'hideSmall' => $small(array_column($byStatus, 'n'))])]],
        ['empty' => 'No payments in this period']);

    // PT packages sold: by package (chart) and by trainer (same rows as the Reports card)
    $pt = rptPtSales($df, $dt, $bid);
    if ($pt['ready']) {
        $R->section('Personal training sold', 'Completed PT package payments dated in the period — already inside Total collected (the "PT packages" line above). Trainer = the coach the member trains with on that package.',
            [['label' => 'Package', 'total' => 'label'], ['label' => 'Sold', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Revenue', 'fmt' => 'money0', 'total' => 'sum']],
            array_map(fn($k) => [$dec($k['package_name'] ?: ($k['sessions_total'] . ' sessions')), (int)$k['sold'], (float)$k['total']], $pt['packages']),
            fn($sh, $t) => ['type' => 'bar', 'cat' => $cat($sh, $t), 'valFmt' => $MA, 'series' => [$ser($sh, $t, 2, ['labels' => 1, 'labelFmt' => $ML, 'color' => $C['accent']])]],
            ['empty' => 'No PT packages sold in this period',
             'then' => [['title' => 'By trainer', 'empty' => 'No PT packages sold in this period',
                         'cols' => [['label' => 'Trainer', 'total' => 'label'], ['label' => 'Packages', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Sessions sold', 'fmt' => 'int', 'total' => 'sum'],
                                    ['label' => 'Sessions used', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Revenue', 'fmt' => 'money0', 'total' => 'sum']],
                         'rows' => array_map(fn($t) => [$dec($t['trainer_name']), (int)$t['packages'], (int)$t['sessions'], (int)$t['used'], (float)$t['total']], $pt['trainers'])]]]);
    }

    // Special offers: plans ticked "Special offer" in Settings › Payment plans (same rows as the Reports card)
    $off      = rptSpecialOffers($df, $dt, $bid);
    $offTotal = (float)array_sum(array_column($off['rows'], 'total'));
    if ($off['ticked'] || $off['rows']) {
        $offState = fn($o) => $o['state'] === 'paused' ? 'Paused' : ($o['state'] === 'ended' ? 'Ended ' . date('M j, Y', strtotime($o['ends']))
                            : ($o['ends'] ? 'Until ' . date('M j, Y', strtotime($o['ends'])) : 'Running'));
        $R->section('Special offers', 'Plans ticked "Special offer" (new sign-ups only). Sold = completed payments dated in the period; Waiting = not verified yet.',
            [['label' => 'Offer', 'total' => 'label'], ['label' => 'Price', 'fmt' => 'money0'], ['label' => 'Status'], ['label' => 'Sold', 'fmt' => 'int', 'total' => 'sum'],
             ['label' => 'Waiting', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Revenue', 'fmt' => 'money0', 'total' => 'sum']],
            array_map(fn($o) => [$o['name'], $o['price'], $offState($o), $o['signups'], $o['pending'], $o['total']], $off['rows']),
            null, ['empty' => 'No special offer was on sale or sold in this period']);
    }

    // Discounts and extra charges staff added — summed by discount (the list's names) + a sheet with every one
    $adjRows = rptAdjustments($df, $dt, $bid);
    $adjReady = rptPayColSql('adjustment_amount') !== '0';
    if ($adjReady) {
        $groups = [];
        foreach ($adjRows as $a) {
            $amt = (float)$a['adjustment_amount'];
            $key = $amt > 0 ? 'Extra charges' : (trim($dec($a['adjustment_reason'])) ?: 'Discount');
            $groups[$key] = ($groups[$key] ?? ['n' => 0, 'amt' => 0.0, 'plus' => $amt > 0]);
            $groups[$key]['n']++;
            $groups[$key]['amt'] += $amt;
        }
        uasort($groups, fn($a, $b) => $a['plus'] <=> $b['plus'] ?: $a['amt'] <=> $b['amt']);   // biggest discount first, extra charges last
        if (count($groups) > 12) {   // typed reasons can make a long tail: keep the 11 biggest, sum the rest
            $keep = array_slice($groups, 0, 11, true); $rest = array_slice($groups, 11, null, true);
            $keep['Other reasons'] = ['n' => array_sum(array_column($rest, 'n')), 'amt' => array_sum(array_column($rest, 'amt')), 'plus' => false];
            $groups = $keep;
        }
        $R->section('Discounts and extra charges', 'Payments dated in the period (Completed or waiting) with a discount (−) or an extra charge (+) added by staff. Listed discounts read "Name (%)"; who added each one is on the Discounts sheet.',
            [['label' => 'Discount or charge', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'],
             ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum', 'color' => fn($row) => $row[2] < 0 ? '15803D' : 'B45309']],
            array_map(fn($k, $g) => [$k, $g['n'], round($g['amt'], 2)], array_keys($groups), $groups),
            null, ['empty' => 'No discounts or extra charges in this period']);
    }

    // ── Lists ──
    $R->listSheet('Payments', 'All payments in the period', 'Every payment dated in the period (any status), newest first — use the filter arrows in the header row. Price = before one-time fees and any discount / extra charge; Paid = what was paid.',
        $cols(['date' => ['label' => 'Date', 'fmt' => 'date', 'w' => 13], 'receipt' => ['label' => 'Receipt #', 'w' => 20], 'member' => ['label' => 'Member', 'w' => 26],
               'branch' => ['label' => 'Branch', 'w' => 24], 'for' => ['label' => 'For', 'w' => 24], 'method' => ['label' => 'Method', 'w' => 15],
               'status' => ['label' => 'Status', 'w' => 12, 'color' => fn($row) => ['Completed' => '15803D', 'Pending' => 'B45309', 'Failed' => 'B91C1C', 'Refunded' => '6B7280'][$row[$allBranches ? 6 : 5]] ?? null],
               'price' => ['label' => 'Price', 'fmt' => 'money', 'w' => 14], 'fees' => ['label' => 'One-time fees', 'fmt' => 'money', 'w' => 14],
               'adj' => ['label' => 'Discount / extra', 'fmt' => 'money', 'w' => 15], 'reason' => ['label' => 'Reason', 'w' => 30],
               'paid' => ['label' => 'Paid', 'fmt' => 'money', 'w' => 15, 'total' => 'sum'], 'by' => ['label' => 'Adjusted by', 'w' => 20]]),
        $rowsFor(array_map(function ($r) use ($dec) {
            $fee = (float)($r['fee_amount'] ?? 0); $adj = (float)($r['adjustment_amount'] ?? 0); $amt = (float)$r['amount'];
            return ['date' => substr((string)$r['payment_date'], 0, 10), 'receipt' => $r['receipt_number'], 'member' => $dec($r['member_name']), 'branch' => $r['branch_name'],
                    'for' => $r['plan_name'], 'method' => $r['payment_method'], 'status' => $r['payment_status'], 'price' => round($amt - $fee - $adj, 2),
                    'fees' => $fee ?: null, 'adj' => $adj ?: null, 'reason' => $r['adjustment_reason'] !== null && $r['adjustment_reason'] !== '' ? $dec($r['adjustment_reason']) : null,
                    'paid' => $amt, 'by' => $r['adjusted_by_name'] ?? null];
        }, $tx)),
        ['empty' => 'No payments in this period', 'totalLabel' => 'Total']);
    if ($adjReady && $adjRows) {
        $R->listSheet('Discounts', 'Discounts and extra charges', 'Every payment dated in the period with a discount (−) or an extra charge (+), Completed or waiting, with who added it and why. Completed ones are already inside Total collected.',
            $cols(['date' => ['label' => 'Date', 'fmt' => 'date', 'w' => 13], 'receipt' => ['label' => 'Receipt #', 'w' => 20], 'member' => ['label' => 'Member', 'w' => 26],
                   'branch' => ['label' => 'Branch', 'w' => 22], 'for' => ['label' => 'For', 'w' => 22], 'adj' => ['label' => 'Discount / extra', 'fmt' => 'money', 'w' => 15, 'total' => 'sum',
                   'color' => fn($row) => $row[$allBranches ? 5 : 4] < 0 ? '15803D' : 'B45309'], 'reason' => ['label' => 'Reason', 'w' => 36, 'wrap' => 1],
                   'paid' => ['label' => 'Paid', 'fmt' => 'money', 'w' => 14, 'total' => 'sum'], 'by' => ['label' => 'Added by', 'w' => 22], 'status' => ['label' => 'Status', 'w' => 12]]),
            $rowsFor(array_map(fn($a) => ['date' => substr((string)$a['payment_date'], 0, 10), 'receipt' => $a['receipt_number'], 'member' => $dec($a['member_name']), 'branch' => $a['branch_name'],
                                          'for' => $a['plan_name'], 'adj' => (float)$a['adjustment_amount'], 'reason' => $dec($a['adjustment_reason']), 'paid' => (float)$a['amount'],
                                          'by' => $a['adjusted_by_name'] ?: '—', 'status' => $a['payment_status']], $adjRows)),
            ['empty' => 'No discounts or extra charges in this period']);
    }

    $hl = [];
    if ($plan) $hl[] = $plan[0]['plan_name'] . ' brought in the most: ' . $peso($plan[0]['total']) . ' (' . $pctTxt($frac((float)$plan[0]['total'], $total)) . ' of the ' . $peso($total) . ' collected).';
    if ($meth) {
        $byCount = $meth; usort($byCount, fn($a, $b) => (int)$b['transactions'] <=> (int)$a['transactions']);
        $hl[] = ($byCount[0]['payment_method'] ?: 'Unknown') . ' was the most-used payment method: ' . $plural((int)$byCount[0]['transactions'], 'payment') . ' worth ' . $peso($byCount[0]['total']) . '.';
    }
    if ($br) $hl[] = implode('; ', array_map(fn($r) => $r['branch_name'] . ' collected ' . $peso($r['total']) . ' (' . $pctTxt($frac((float)$r['total'], $total)) . ')', array_slice($br, 0, 3))) . '.';
    if (!empty($pt['ready']) && $pt['summary']['sold']) $hl[] = $plural((int)$pt['summary']['sold'], 'PT package') . ' sold (' . $plural((int)$pt['summary']['sessions'], 'session') . ') for ' . $peso($pt['summary']['total']) . '.';
    if ($offTotal > 0) {
        $top = $off['rows'][0];
        $hl[] = 'Special offers brought in ' . $peso($offTotal) . ' (' . $pctTxt($frac($offTotal, $total)) . ' of collected). Best seller: ' . $top['name'] . ' — ' . $plural((int)$top['signups'], 'sale') . ', ' . $peso($top['total']) . '.';
    }
    if ($rev['discount_count'] || $rev['extra_count']) {
        $hl[] = 'Staff gave ' . $peso($rev['discounts']) . ' in discounts on ' . $plural((int)$rev['discount_count'], 'payment') . ' and added '
              . $peso($rev['extra_charges']) . ' in extra charges on ' . $plural((int)$rev['extra_count'], 'payment') . '.';
    }
    if ($rev['fees'] > 0) $hl[] = $peso($rev['fees']) . ' of the total was one-time sign-up fees (joining fee and access card).';
    $hl[] = $rev['pending_count'] > 0 ? $peso($rev['pending_amount']) . ' is still waiting across ' . $plural((int)$rev['pending_count'], 'payment') . ' not verified yet.' : 'No payments are waiting for verification.';
    if (!$tx) $hl = ['No payments were dated in this period.'];
    $R->notes($hl, [
        "Revenue = Completed payments dated in the period, counted under the member's branch. Waiting, failed and refunded payments are not revenue.",
        'Discounts and extra charges are inside each payment\'s amount (what the member paid); one-time sign-up fees are their own line under Revenue by plan.',
        'Sheets: Summary · Payments (every payment in the period, any status — ' . $plural(count($tx), 'row') . ')' . ($adjReady && $adjRows ? ' · Discounts (' . $plural(count($adjRows), 'row') . ')' : '') . '. ' . $sameRule,
    ]);

} elseif ($tab === 'membership') {
    $mem = rptMembershipSummary($df, $dt, $bid);
    $pd  = rptPlanDistribution($df, $dt, $bid);
    $new = rptNewMembers($df, $dt, $bid);
    $exp = rptExpiredMembers($df, $dt, $bid);
    $pdTotal = array_sum(array_column($pd, 'members'));

    $R->summary([
        ['label' => 'New members', 'value' => (int)$mem['new_members'], 'fmt' => 'int', 'note' => 'Joined in the period', 'tone' => 'success'],
        ['label' => 'Expired', 'value' => (int)$mem['expired'], 'fmt' => 'int', 'note' => 'Membership end date in the period', 'tone' => 'neutral'],
        ['label' => 'Active at period end', 'value' => (int)$mem['active_at_end'], 'fmt' => 'int', 'note' => 'Active on ' . date('M j, Y', strtotime($dt)), 'tone' => 'info'],
        ['label' => 'Repeat plan payments', 'value' => (int)$mem['renewals'], 'fmt' => 'int', 'note' => 'From members with an earlier plan payment', 'tone' => 'neutral'],
    ]);

    $R->section('Plan mix', 'Members active on ' . date('M j, Y', strtotime($dt)) . ' (the period end), by plan.',
        [['label' => 'Plan', 'total' => 'label'], ['label' => 'Members', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $pdTotal ? 1 : null]],
        array_map(fn($r) => [$r['plan_name'], (int)$r['members'], $frac((int)$r['members'], $pdTotal)], $pd),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 1, ['hideSmall' => $small(array_column($pd, 'members'))])]],
        ['empty' => 'No members were active at the period end']);

    // New vs expired by plan / branch and new members by registration channel — summaries of the two lists
    $byPlan = []; $byBranch = []; $byChannel = [];
    foreach ($new as $r) {
        $byPlan[$r['plan_name']]['new'] = ($byPlan[$r['plan_name']]['new'] ?? 0) + 1;
        $byBranch[$r['branch_name']]['new'] = ($byBranch[$r['branch_name']]['new'] ?? 0) + 1;
        $ch = $channel($r['registered_from']);
        $byChannel[$ch] = ($byChannel[$ch] ?? 0) + 1;
    }
    foreach ($exp as $r) {
        $byPlan[$r['plan_name']]['exp'] = ($byPlan[$r['plan_name']]['exp'] ?? 0) + 1;
        $byBranch[$r['branch_name']]['exp'] = ($byBranch[$r['branch_name']]['exp'] ?? 0) + 1;
    }
    $pivotRows = function (array $m) {
        $rows = [];
        foreach ($m as $k => $v) $rows[] = [$k, $v['new'] ?? 0, $v['exp'] ?? 0, ($v['new'] ?? 0) - ($v['exp'] ?? 0)];
        usort($rows, fn($a, $b) => ($b[1] + $b[2]) <=> ($a[1] + $a[2]) ?: strcmp($a[0], $b[0]));
        return $rows;
    };
    arsort($byChannel);
    $cols3 = fn($first) => [['label' => $first, 'total' => 'label'], ['label' => 'New', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Expired', 'fmt' => 'int', 'total' => 'sum'],
                            ['label' => 'Net', 'fmt' => 'signed', 'total' => 'sum', 'color' => fn($row) => $row[3] < 0 ? 'B91C1C' : ($row[3] > 0 ? '15803D' : null)]];
    $nvx = fn($type) => fn($sh, $t) => ['type' => $type, 'cat' => $cat($sh, $t), 'valFmt' => '#,##0',
        'series' => [$ser($sh, $t, 1, ['color' => $C['success'], 'labels' => 1, 'labelFmt' => '#,##0']), $ser($sh, $t, 2, ['color' => $C['faint'], 'labels' => 1, 'labelFmt' => '#,##0'])]];
    $R->section('New and expired members by plan', "New = joined in the period (not Pending). Expired = membership end date in the period. The member's current plan.",
        $cols3('Plan'), $pivotRows($byPlan), $nvx('bar'), ['empty' => 'No members joined or expired in this period']);
    $R->section('How new members registered', 'Where each new member was registered: online sign-up, walk-in at the front desk, or by a Club Admin. How they heard about the gym is in the Acquisition report.',
        [['label' => 'Registered via', 'total' => 'label'], ['label' => 'New members', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['info'], 'barMax' => 1, 'total' => $new ? 1 : null]],
        array_map(fn($k, $v) => [$k, $v, $frac($v, count($new))], array_keys($byChannel), $byChannel),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 1, ['pointColors' => [$C['info'], $C['success'], $C['warning'], $C['accent'], $C['muted']], 'hideSmall' => $small($byChannel)])]],
        ['empty' => 'Nobody joined in this period']);
    if ($allBranches) {
        $R->section('New and expired members by branch', "The member's branch.", $cols3('Branch'), $pivotRows($byBranch), $nvx('col'), ['empty' => 'No members joined or expired in this period']);
    }

    $R->listSheet('New Members', 'New members', 'Members who joined in the period, newest first. Unapproved Pending sign-ups are excluded.',
        $cols(['name' => ['label' => 'Name', 'w' => 26], 'code' => ['label' => 'Member code', 'w' => 16], 'branch' => ['label' => 'Branch', 'w' => 24], 'plan' => ['label' => 'Plan', 'w' => 26],
               'join' => ['label' => 'Join date', 'fmt' => 'date', 'w' => 13], 'via' => ['label' => 'Registered via', 'w' => 17]]),
        $rowsFor(array_map(fn($r) => ['name' => $dec($r['member_name']), 'code' => $r['member_code'], 'branch' => $r['branch_name'], 'plan' => $r['plan_name'],
                                      'join' => $r['join_date'], 'via' => $channel($r['registered_from'])], $new)),
        ['empty' => 'Nobody joined in this period']);
    $R->listSheet('Expired', 'Expired during the period', 'Memberships whose end date falls in the period (Pending and Terminated excluded), earliest first.',
        $cols(['name' => ['label' => 'Name', 'w' => 26], 'code' => ['label' => 'Member code', 'w' => 16], 'branch' => ['label' => 'Branch', 'w' => 24], 'plan' => ['label' => 'Plan', 'w' => 26],
               'end' => ['label' => 'End date', 'fmt' => 'date', 'w' => 13]]),
        $rowsFor(array_map(fn($r) => ['name' => $dec($r['member_name']), 'code' => $r['member_code'], 'branch' => $r['branch_name'], 'plan' => $r['plan_name'], 'end' => $r['end_date']], $exp)),
        ['empty' => 'No membership ended in this period']);

    $netAll = (int)$mem['new_members'] - (int)$mem['expired'];
    $hl = [];
    $hl[] = $plural((int)$mem['new_members'], 'member') . ' joined and ' . $plural((int)$mem['expired'], 'membership') . ' expired in the period — ' . ($netAll >= 0 ? 'a net gain of ' : 'a net loss of ') . number_format(abs($netAll)) . '.';
    if ($pd) $hl[] = $pd[0]['plan_name'] . ' is the most common plan among the ' . number_format($pdTotal) . ' members active at the period end (' . $pctTxt($frac((int)$pd[0]['members'], $pdTotal)) . ').';
    if ($byChannel) $hl[] = array_key_first($byChannel) . ' was the top registration channel: ' . $plural(reset($byChannel), 'new member') . ' (' . $pctTxt($frac(reset($byChannel), count($new))) . ').';
    if ((int)$mem['renewals'] > 0) $hl[] = $plural((int)$mem['renewals'], 'repeat plan payment') . ' came from members who had paid for a plan before.';
    $R->notes($hl, [
        'New members = joined in the period, excluding unapproved Pending sign-ups. Expired = membership end date in the period (Pending and Terminated excluded).',
        'Active at period end = start on or before ' . date('M j, Y', strtotime($dt)) . ' and end on or after it, status Active or Expired (Pending, Inactive and Terminated excluded).',
        'Repeat plan payments = Completed plan payments in the period from members who already had an earlier Completed plan payment. Nothing marks a payment as a renewal, so this is derived and can only under-count.',
        'Sheets: Summary · New Members (' . number_format(count($new)) . ') · Expired (' . number_format(count($exp)) . '). ' . $sameRule,
    ]);

} elseif ($tab === 'acquisition') {
    $acq  = rptAcquisition($df, $dt, $bid);
    $none = $acq['by_source'][JC_ACQUISITION_NONE];
    $list = rptNewMembers($df, $dt, $bid);
    $top  = $acq['top'];

    $R->summary([
        ['label' => 'New members', 'value' => (int)$acq['total'], 'fmt' => 'int', 'note' => 'Joined in the period', 'tone' => 'success'],
        ['label' => 'Top source', 'value' => $top ?? '—', 'note' => $top ? $plural($acq['by_source'][$top], 'member') . ' · ' . $pctTxt($frac($acq['by_source'][$top], $acq['recorded'])) . ' of answers' : 'No answers in this period', 'tone' => 'info'],
        ['label' => 'Social media', 'value' => (int)$acq['social'], 'fmt' => 'int', 'note' => 'Facebook, TikTok, Instagram' . ($acq['recorded'] ? ' · ' . $pctTxt($frac($acq['social'], $acq['recorded'])) . ' of answers' : ''), 'tone' => 'accent'],
        ['label' => 'Answered', 'value' => $acq['total'] ? $acq['recorded'] / $acq['total'] : null, 'fmt' => 'pct', 'note' => number_format($acq['recorded']) . ' of ' . number_format($acq['total']) . ' · ' . number_format($none) . ' not recorded', 'tone' => 'neutral'],
    ]);

    $nRanked = count($acq['ranked']);
    $rows = array_map(fn($s) => [$s, $acq['by_source'][$s], $frac($acq['by_source'][$s], $acq['recorded'])], $acq['ranked']);
    if ($none > 0) $rows[] = [JC_ACQUISITION_NONE, $none, null];
    $R->section('How new members found us', 'Answers to "How did you find us?" from members who joined in the period. Share = of members who answered; Not recorded = no answer on file (joined before the question was required).',
        [['label' => 'Source', 'total' => 'label'], ['label' => 'Members', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $acq['recorded'] ? 1 : null]],
        $rows,
        $acq['recorded'] > 0 ? fn($sh, $t) => ['type' => 'bar', 'cat' => [$sh, $t['first'], $t['col'], $t['first'] + $nRanked - 1], 'valFmt' => '#,##0',
                                               'series' => [['name' => 'Members', 'ref' => [$sh, $t['first'], $t['col'] + 1, $t['first'] + $nRanked - 1], 'color' => $C['brand'], 'labels' => 1, 'labelFmt' => '#,##0']]] : null,
        ['empty' => 'Nobody joined in this period']);

    // Month / branch × answer pivots (every answer is a column, like the screen) — the chart under the table
    $pivotCols = function (string $first) use ($acq) {
        $cols = [['label' => $first, 'total' => 'label']];
        foreach ($acq['sources'] as $s) $cols[] = ['label' => $s, 'fmt' => 'int', 'total' => 'sum', 'muted' => $s === JC_ACQUISITION_NONE];
        $cols[] = ['label' => 'Total', 'fmt' => 'int', 'total' => 'sum', 'bold' => fn() => true];
        return $cols;
    };
    $pivotRows = fn(array $lines) => array_map(fn($l) => array_merge([$l[0]], array_map(fn($s) => $l[1][$s], $acq['sources']), [$l[2]]), $lines);
    $answered = array_values(array_filter($acq['sources'], fn($s) => $s !== JC_ACQUISITION_NONE && $acq['by_source'][$s] > 0));
    $stackSeries = function ($sh, $t) use ($acq, $answered, $ser) {
        $out = [];
        foreach ($answered as $k => $s) $out[] = $ser($sh, $t, array_search($s, $acq['sources'], true) + 1, ['color' => JcXlsx::PALETTE[$k % 8]]);
        return $out;
    };
    $R->section('Answers by join month', 'Join date month. Every answer is a column; the chart leaves out Not recorded.',
        $pivotCols('Month'), $pivotRows(array_map(fn($ym, $r) => [$acq['months'][$ym], $r['counts'], $r['total']], array_keys($acq['by_month']), $acq['by_month'])),
        $answered ? fn($sh, $t) => ['type' => 'col', 'stacked' => true, 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'series' => $stackSeries($sh, $t)] : null,
        ['wide' => true, 'chartRows' => 15]);
    if ($allBranches) {
        $R->section('Answers by branch', "The member's branch.",
            $pivotCols('Branch'), $pivotRows(array_map(fn($r) => [$r['branch_name'], $r['counts'], $r['total']], $acq['by_branch'])),
            $answered ? fn($sh, $t) => ['type' => 'bar', 'stacked' => true, 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'series' => $stackSeries($sh, $t)] : null,
            ['wide' => true, 'chartRows' => 15]);
    }
    $R->section('"Other" — what members wrote', 'The free-text answers of members who picked Other, most common first.',
        [['label' => 'Answer'], ['label' => 'Members', 'fmt' => 'int']], array_map(fn($r) => [$r['answer'], (int)$r['members']], $acq['other_answers']),
        null, ['empty' => 'Nobody picked Other in this period']);

    $R->listSheet('New Members', 'New members and how they found us', 'Everyone who joined in the period, newest first — use the filter arrows to narrow by answer' . ($allBranches ? ' or branch' : '') . '.',
        $cols(['name' => ['label' => 'Name', 'w' => 26], 'code' => ['label' => 'Member code', 'w' => 16], 'branch' => ['label' => 'Branch', 'w' => 24], 'plan' => ['label' => 'Plan', 'w' => 24],
               'join' => ['label' => 'Join date', 'fmt' => 'date', 'w' => 13], 'via' => ['label' => 'Registered via', 'w' => 17], 'how' => ['label' => 'How they found us', 'w' => 18],
               'other' => ['label' => 'Other (their words)', 'w' => 36, 'muted' => 1]]),
        $rowsFor(array_map(function ($r) use ($channel, $dec) {
            $b = jcAcquisitionBucket($r['referral_source']);
            return ['name' => $dec($r['member_name']), 'code' => $r['member_code'], 'branch' => $r['branch_name'], 'plan' => $r['plan_name'], 'join' => $r['join_date'],
                    'via' => $channel($r['registered_from']), 'how' => $b, 'other' => $b === JC_ACQUISITION_OTHER ? (string)$r['referral_source_other'] : ''];
        }, $list)),
        ['empty' => 'Nobody joined in this period']);

    $hl = [];
    if ($top) $hl[] = $top . ' is the top answer: ' . $plural($acq['by_source'][$top], 'member') . ' (' . $pctTxt($frac($acq['by_source'][$top], $acq['recorded'])) . ' of those who answered).';
    if ($acq['recorded']) $hl[] = $acq['social'] > 0
        ? 'Social media (Facebook, TikTok, Instagram) accounts for ' . $plural((int)$acq['social'], 'member') . ' — ' . $pctTxt($frac($acq['social'], $acq['recorded'])) . ' of answers.'
        : 'Nobody who answered picked social media (Facebook, TikTok or Instagram).';
    if ($acq['total']) $hl[] = number_format($acq['recorded']) . ' of ' . number_format($acq['total']) . ' new members (' . $pctTxt($frac($acq['recorded'], $acq['total'])) . ') have an answer on file; ' . number_format($none) . ' joined before the question was required.';
    if ($acq['other_answers']) $hl[] = 'Most common "Other" answer: "' . $acq['other_answers'][0]['answer'] . '" (' . $plural((int)$acq['other_answers'][0]['members'], 'member') . ').';
    if (!$acq['total']) $hl = ['Nobody joined in this period.'];
    $R->notes($hl, [
        'Population = the Membership report\'s New Members (joined in the period, not Pending), by the member\'s branch — the totals match it exactly.',
        'Share = of members who answered. Not recorded = no answer on file. Social media = Facebook + TikTok + Instagram.',
        'Sheets: Summary · New Members (' . number_format(count($list)) . '). ' . $sameRule,
    ]);

} elseif ($tab === 'attendance') {
    $att  = rptAttendanceSummary($df, $dt, $bid);
    $dow  = rptCheckinsByDow($df, $dt, $bid);
    $hour = rptCheckinsByHour($df, $dt, $bid);
    $nov  = rptActiveNoVisits($df, $dt, $bid);
    $eng  = anEngagement($df, $dt, $bid);
    [$lo, $hi] = rptCheckinHourRange();
    $peakLabel = $att['peak_hour'] === null ? '—' : date('g A', mktime($att['peak_hour'], 0));

    $R->summary([
        ['label' => 'Check-ins', 'value' => (int)$att['checkins'], 'fmt' => 'int', 'note' => 'Member-days with a granted entry', 'tone' => 'info'],
        ['label' => 'Members who came', 'value' => (int)$att['unique_members'], 'fmt' => 'int', 'note' => 'Checked in at least once', 'tone' => 'success'],
        ['label' => 'Visits per active member', 'value' => $att['avg_visits'], 'fmt' => 'dec', 'note' => 'Check-ins ÷ ' . number_format($att['active_members']) . ' active at period end', 'tone' => 'neutral'],
        ['label' => 'Peak hour', 'value' => $peakLabel, 'note' => $att['peak_hour'] === null ? 'No check-ins' : number_format($att['peak_hour_n']) . ' check-ins started this hour', 'tone' => 'brand'],
    ]);

    $sumDow = array_sum(array_column($dow, 'n'));
    $peak = fn(array $vals) => array_map(fn($v) => $v === max($vals ?: [0]) && $v > 0 ? $C['brand'] : 'CED4DA', $vals);
    $R->section('Check-ins by day of week', 'Unique member-days with a Granted entry at the gate, Monday to Sunday. The busiest day is red.',
        [['label' => 'Day', 'total' => 'label'], ['label' => 'Check-ins', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $sumDow ? 1 : null]],
        array_map(fn($r) => [$r['dow'], (int)$r['n'], $frac((int)$r['n'], $sumDow)], $dow),
        $sumDow ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45, 'series' => [$ser($sh, $t, 1, ['pointColors' => $peak(array_column($dow, 'n')), 'labels' => 1, 'labelFmt' => '#,##0'])]] : null);
    $R->section('Check-ins by hour', 'The hour of each member-day\'s first entry (' . date('g A', mktime($lo, 0)) . '–' . date('g A', mktime($hi, 0)) . ' = hours with any recorded check-in). The peak hour is red.',
        [['label' => 'Hour', 'total' => 'label'], ['label' => 'Check-ins', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $sumDow ? 1 : null]],
        array_map(fn($r) => [$r['label'], (int)$r['n'], $frac((int)$r['n'], $sumDow)], $hour),
        $sumDow ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 35, 'series' => [$ser($sh, $t, 1, ['pointColors' => $peak(array_column($hour, 'n'))])]] : null);
    $R->section('How often active members came in', 'Members active at the period end, grouped by how many days they checked in during the period (any gate).',
        [['label' => 'Visits in the period', 'total' => 'label'], ['label' => 'Active members', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['info'], 'barMax' => 1, 'total' => $eng['active'] ? 1 : null]],
        array_map(fn($k, $v) => [$k === '0' ? 'No visits' : $k . ' visits', $v, $frac($v, $eng['active'])], array_keys($eng['buckets']), $eng['buckets']),
        $eng['active'] ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45,
                                          'series' => [$ser($sh, $t, 1, ['pointColors' => array_map(fn($k) => $k === '0' ? 'CED4DA' : $C['info'], array_keys($eng['buckets'])), 'labels' => 1, 'labelFmt' => '#,##0'])]] : null);

    $R->listSheet('No Visits', 'Active members with no visits', 'Members active at the period end with no Granted entry at any gate during the period, with their last visit before the period end.',
        $cols(['name' => ['label' => 'Name', 'w' => 26], 'code' => ['label' => 'Member code', 'w' => 16], 'branch' => ['label' => 'Branch', 'w' => 24], 'plan' => ['label' => 'Plan', 'w' => 26],
               'last' => ['label' => 'Last visit', 'fmt' => 'date', 'w' => 14]]),
        $rowsFor(array_map(fn($r) => ['name' => $dec($r['member_name']), 'code' => $r['member_code'], 'branch' => $r['branch_name'], 'plan' => $r['plan_name'], 'last' => $r['last_visit'] ?: 'Never'], $nov)),
        ['empty' => $att['active_members'] ? 'Every active member visited' : 'No members active at the period end']);

    $hl = [];
    if ($sumDow) {
        $best = array_reduce($dow, fn($a, $r) => $a === null || $r['n'] > $a['n'] ? $r : $a);
        $low  = array_reduce($dow, fn($a, $r) => $a === null || $r['n'] < $a['n'] ? $r : $a);
        $hl[] = 'Busiest day: ' . $best['dow'] . ' (' . $plural((int)$best['n'], 'check-in') . '); quietest: ' . $low['dow'] . ' (' . number_format($low['n']) . ').';
        $hl[] = 'Peak hour: ' . $peakLabel . ' — ' . $plural((int)$att['peak_hour_n'], 'check-in') . ' started in that hour.';
        $hl[] = $plural((int)$att['unique_members'], 'member') . ' checked in at least once, for ' . $plural((int)$att['checkins'], 'check-in') . ' in total.';
    }
    if ($att['active_members']) $hl[] = $plural(count($nov), 'active member') . ' (' . $pctTxt($frac(count($nov), $att['active_members'])) . ' of ' . number_format($att['active_members']) . ') did not visit at all in the period.';
    if (!$hl) $hl = ['No check-ins were recorded in this period.'];
    $R->notes($hl, [
        'Check-in = one member-day with a Granted entry at the gate (denied taps excluded), counted under the gate\'s branch. Active members = the shared active rule at the period end, member\'s branch.',
        'Sheets: Summary · No Visits (' . number_format(count($nov)) . '). ' . $sameRule,
    ]);

} else {
    $ses = rptSessionSummary($df, $dt, $bid);
    $tr  = rptTrainerTable($df, $dt, $bid);
    $rate = fn($v) => $v === null ? null : $v / 100;

    $R->summary([
        ['label' => 'Sessions', 'value' => (int)$ses['total'], 'fmt' => 'int', 'note' => number_format($ses['resolved']) . ' resolved · ' . number_format($ses['unresolved']) . ' upcoming / unresolved', 'tone' => 'info'],
        ['label' => 'Completion rate', 'value' => $rate($ses['completion_rate']), 'fmt' => 'pct', 'note' => $plural((int)$ses['completed'], 'session') . ' completed', 'tone' => 'success'],
        ['label' => 'No-show rate', 'value' => $rate($ses['no_show_rate']), 'fmt' => 'pct', 'note' => $plural((int)$ses['no_show'], 'no-show'), 'tone' => 'neutral'],
        ['label' => 'Cancellation rate', 'value' => $rate($ses['cancel_rate']), 'fmt' => 'pct', 'note' => number_format($ses['cancelled']) . ' cancelled', 'tone' => 'neutral'],
    ]);

    $outcomes = [['Completed', (int)$ses['completed']], ['No-show', (int)$ses['no_show']], ['Cancelled', (int)$ses['cancelled']], ['Upcoming / unresolved', (int)$ses['unresolved']]];
    $R->section('Session outcomes', "Sessions dated in the period, by the trainer's branch.",
        [['label' => 'Outcome', 'total' => 'label'], ['label' => 'Sessions', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['info'], 'barMax' => 1, 'total' => $ses['total'] ? 1 : null]],
        array_map(fn($o) => [$o[0], $o[1], $frac($o[1], (int)$ses['total'])], $outcomes),
        $ses['total'] ? fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 1, ['pointColors' => [$C['success'], $C['brand'], $C['faint'], $C['info']],
                                                                                                                 'hideSmall' => $small(array_column($outcomes, 1))])]] : null);
    $R->section('Sessions by trainer', 'Completion = completed ÷ resolved (completed + no-show + cancelled). Avg rating = ratings given in the period.',
        [['label' => 'Trainer', 'total' => 'label'], ['label' => 'Completed', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'No-show', 'fmt' => 'int', 'total' => 'sum'],
         ['label' => 'Cancelled', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Completion', 'fmt' => 'pct', 'bar' => $C['success'], 'barMax' => 1, 'total' => $rate($ses['completion_rate'])],
         ['label' => 'Avg rating', 'fmt' => 'rating']],
        array_map(function ($r) use ($dec) {
            $res = (int)$r['completed'] + (int)$r['no_show'] + (int)$r['cancelled'];
            return [$dec($r['trainer_name']) . ((int)$r['is_active'] ? '' : ' (inactive)'), (int)$r['completed'], (int)$r['no_show'], (int)$r['cancelled'],
                    $res > 0 ? $r['completed'] / $res : null, $r['avg_rating'] === null ? null : (float)$r['avg_rating']];
        }, $tr),
        $tr && $ses['total'] ? fn($sh, $t) => ['type' => 'bar', 'stacked' => true, 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45,
                                               'series' => [$ser($sh, $t, 1, ['color' => $C['success']]), $ser($sh, $t, 2, ['color' => $C['brand']]), $ser($sh, $t, 3, ['color' => $C['faint']])]] : null,
        ['empty' => 'No trainers in this branch']);

    $R->listSheet('Trainers', 'Per-trainer summary', "Trainer's branch. Assigned = members assigned to the trainer who are active at the period end. Completion = completed ÷ resolved. Avg rating = ratings given in the period.",
        $cols(['trainer' => ['label' => 'Trainer', 'w' => 26, 'total' => 'label'], 'branch' => ['label' => 'Branch', 'w' => 24], 'assigned' => ['label' => 'Assigned members', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'],
               'scheduled' => ['label' => 'Scheduled', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'], 'completed' => ['label' => 'Completed', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'],
               'noshow' => ['label' => 'No-show', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'], 'cancelled' => ['label' => 'Cancelled', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'],
               'resched' => ['label' => 'Rescheduled', 'fmt' => 'int', 'w' => 12, 'total' => 'sum'], 'total' => ['label' => 'Total', 'fmt' => 'int', 'w' => 9, 'total' => 'sum'],
               'completion' => ['label' => 'Completion', 'fmt' => 'pct', 'w' => 12, 'bar' => $C['success'], 'barMax' => 1, 'total' => $rate($ses['completion_rate'])],
               'rating' => ['label' => 'Avg rating', 'fmt' => 'rating', 'w' => 11], 'ratings' => ['label' => 'Ratings', 'fmt' => 'int', 'w' => 9, 'total' => 'sum']]),
        $rowsFor(array_map(function ($r) use ($dec) {
            $res = (int)$r['completed'] + (int)$r['no_show'] + (int)$r['cancelled'];
            return ['trainer' => $dec($r['trainer_name']) . ((int)$r['is_active'] ? '' : ' (inactive)'), 'branch' => $r['branch_name'], 'assigned' => (int)$r['assigned_members'],
                    'scheduled' => (int)$r['scheduled'], 'completed' => (int)$r['completed'], 'noshow' => (int)$r['no_show'], 'cancelled' => (int)$r['cancelled'],
                    'resched' => (int)$r['rescheduled'], 'total' => (int)$r['total'], 'completion' => $res > 0 ? $r['completed'] / $res : null,
                    'rating' => $r['avg_rating'] === null ? null : (float)$r['avg_rating'], 'ratings' => (int)$r['ratings']];
        }, $tr)),
        ['empty' => 'No trainers in this branch', 'filter' => count($tr) > 1]);

    $hl = [];
    if ($ses['total']) {
        $hl[] = $plural((int)$ses['total'], 'session') . ' in the period: ' . number_format($ses['completed']) . ' completed, ' . number_format($ses['no_show']) . ' no-shows, ' . number_format($ses['cancelled']) . ' cancelled, ' . number_format($ses['unresolved']) . ' upcoming or unresolved.';
        $busiest = $tr; usort($busiest, fn($a, $b) => (int)$b['total'] <=> (int)$a['total']);
        if ($busiest && $busiest[0]['total'] > 0) $hl[] = 'Busiest trainer: ' . $dec($busiest[0]['trainer_name']) . ' with ' . $plural((int)$busiest[0]['total'], 'session') . '.';
        $withRate = array_values(array_filter($tr, fn($r) => ((int)$r['completed'] + (int)$r['no_show'] + (int)$r['cancelled']) >= 5));
        if ($withRate) {
            usort($withRate, fn($a, $b) => ($b['completed'] / ($b['completed'] + $b['no_show'] + $b['cancelled'])) <=> ($a['completed'] / ($a['completed'] + $a['no_show'] + $a['cancelled'])));
            $w = $withRate[0];
            $hl[] = 'Highest completion rate: ' . $dec($w['trainer_name']) . ' (' . $pctTxt($w['completed'] / ($w['completed'] + $w['no_show'] + $w['cancelled'])) . ').';
        }
    } else {
        $hl[] = 'No sessions were dated in this period.';
    }
    $R->notes($hl, [
        "Sessions and ratings count under the trainer's branch. Rates are over resolved sessions only (completed + no-show + cancelled); scheduled, confirmed and rescheduled sessions are upcoming / unresolved.",
        'Average rating = session ratings given in the period (moderation-hidden ratings excluded), not the all-time score.',
        'Sheets: Summary · Trainers (' . number_format(count($tr)) . '). ' . $sameRule,
    ]);
}

$safe = function ($s) { return preg_replace('/[^A-Za-z0-9]+/', '', $s) ?: 'Report'; };
$filename = 'JC_Fitness_' . $safe($TABS[$tab]) . '_Report_' . $safe(rptBranchName($bid)) . '_' . $df . '_to_' . $dt . '.xlsx';

// CLI validation hook: write the workbook straight to a file (no stdout/redirection)
// and skip the audit entry, so test runs don't pollute the real audit log.
if (PHP_SAPI === 'cli' && ($savePath = getenv('RPT_XLSX_SAVE'))) {
    $R->saveAs($savePath);
    return;
}

try { logActivity('EXPORT_REPORT', 'reports', $branch_id); } catch (Exception $e) { /* audit must never break the export */ }
$R->download($filename);
exit;
