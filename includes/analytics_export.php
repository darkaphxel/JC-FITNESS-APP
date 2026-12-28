<?php
// ============================================================
// JC Fitness — shared Analytics export (one workbook per tab)
// Used by project_manager/analytics_export.php and
// brand_ambassador/analytics_export.php. The caller authenticates, sets $AV
// exactly like its analytics page (same tabs, same branch lock) and includes
// this file. Filters, KPIs and tab data come from the SAME builders the page
// uses (anResolveFilters / anKpiStrip / anTabData), so every number matches
// the screen. When $AV['branch_locked'] is true, branch_id in the request is
// never read.
//
// Default: an Excel workbook (includes/jc_report_xlsx.php, "Report sheet + lists") —
// a printable Summary with the KPI strip (+ change vs the comparison window), one
// numbered section per table with its chart beside it, highlights and definitions;
// a list sheet only where a table is too wide for the Summary (Trainers).
// ?format=csv keeps the plain CSV (KPIs + every section) for scripts and
// tests/analytics_branch_lock_test.php.
// GET: tab, range, from, to, compare (+ branch_id when unlocked), format
// ============================================================

require_once __DIR__ . '/analytics_functions.php';

$F    = anResolveFilters($AV, $_GET);
$KPIS = anKpiStrip($F);
$T    = anTabData($F);
$tabLabel = $F['tabs'][$F['tab']][0];

if (($_GET['format'] ?? '') === 'csv') {
    $out = [];
    $out[] = ['JC Fitness — ' . ($AV['title'] ?? 'Analytics') . ' — ' . $tabLabel];
    $out[] = ['Filters', $F['filterLine']];
    $out[] = ['Generated', date('Y-m-d H:i')];
    $out[] = [];
    $out[] = ['KPIs'];
    $out[] = ['Metric', 'Value', $F['cmp'] ? 'Comparison (' . $F['cmp']['label'] . ')' : 'Comparison', 'Change'];
    foreach ($KPIS as [$label, , , , $delta, , $raw, $prevRaw]) {
        $r = fn($v) => $v === null ? '' : (is_float($v) ? round($v, 2) : $v);
        $out[] = [$label, $r($raw), $F['cmp'] ? $r($prevRaw) : '', $delta['text'] ?? ''];
    }
    /** Appends a titled section: header row + data rows. */
    $section = function (string $title, array $header, array $rows) use (&$out) {
        $out[] = [];
        $out[] = [$title];
        $out[] = $header;
        foreach ($rows as $row) $out[] = $row;
    };
    $monthLabel = array_column($T['months'], 'label', 'ym');
    $pivot = function (string $title, string $first, array $s) use ($section, $monthLabel) {
        $rows = [];
        foreach ($monthLabel as $ym => $label) {
            $row = [$label];
            foreach ($s['series'] as $name) $row[] = round($s['data'][$name][$ym], 2);
            $rows[] = $row;
        }
        $section($title, array_merge([$first], $s['series']), $rows);
    };
    switch ($F['tab']) {
        case 'revenue':
            $rows = []; $i = 0;
            foreach ($T['rev'] as $ym => $v) {
                $cmpYm = isset($T['revCmp']) ? (array_keys($T['revCmp'])[$i] ?? null) : null;
                $rows[] = [$monthLabel[$ym], round($v, 2),
                           $cmpYm ? $T['revCmpMonths'][$i]['label'] : '', $cmpYm ? round($T['revCmp'][$cmpYm], 2) : '',
                           $T['activeEnd'][$ym], $T['arpm'][$ym] ?? ''];
                $i++;
            }
            $rows[] = ['Total', round($T['revTotal'], 2), '', isset($T['revCmp']) ? round(array_sum($T['revCmp']), 2) : '', '', ''];
            $section('Monthly Revenue', ['Month', 'Revenue', 'Comparison month', 'Comparison revenue', 'Active at month end', 'Avg revenue per active member'], $rows);
            $pivot('Revenue by Plan', 'Month', $T['plan']);
            $pivot('Revenue by Payment Method', 'Month', $T['method']);
            $pivot('Special Offer Sales (plans ticked "Special offer")', 'Month', $T['offers']);
            $est = $T['estimate'];
            $rows = [];
            foreach ($est['months'] as $ym => $v) $rows[] = [date('M Y', strtotime($ym . '-01')), round($v, 2)];
            $rows[] = ['Estimate — ' . $est['target_label'], round($est['estimate'], 2)];
            $section('Next-Month Estimate (linear trend, last 6 full months; independent of Range)', ['Month', 'Revenue'], $rows);
            break;
        case 'members':
            $rows = [];
            foreach ($T['growth'] as $ym => $g) $rows[] = [$monthLabel[$ym], $g['new'], $g['expired'], $g['net']];
            $section('Net Growth', ['Month', 'New', 'Ended', 'Net'], $rows);
            $pivot('Registration Channel (new members)', 'Month', $T['acq']);
            $section('Plan Mix (active members at ' . $F['dt'] . ')', ['Plan', 'Active members'],
                     array_map(fn($r) => [$r['plan_name'], (int)$r['members']], $T['planMix']));
            break;
        case 'attendance':
            $h = $T['heatmap'];
            $rows = [];
            foreach ($h['grid'] as $hour => $cells) $rows[] = array_merge([date('g A', mktime($hour, 0))], $cells);
            $section('Check-ins by Day & Hour (total ' . $h['total'] . ')', array_merge(['Hour'], $h['days']), $rows);
            $e = $T['engagement'];
            $section('Engagement', ['Metric', 'Value'], [
                ['Active members at range end', $e['active']],
                ['Visits by active members in range', $e['visits']],
                ['Visits per active member', $e['avg'] === null ? '' : round($e['avg'], 2)],
                ['Active members with no visits', $e['zero']],
                ['Share with no visits (%)', $e['zero_pct'] === null ? '' : round($e['zero_pct'], 1)],
            ]);
            $section('Visits per Active Member', ['Visits in range', 'Active members'],
                     array_map(fn($k, $v) => [$k, $v], array_keys($e['buckets']), $e['buckets']));
            break;
        case 'trainers':
            $c = $T['coverage'];
            $section('Coverage Gap (current)', ['Members with personal training but no trainer', 'Top goals'],
                     [[$c['count'], implode('; ', array_map(fn($g, $n) => "$g ($n)", array_keys($c['top_goals']), $c['top_goals']))]]);
            $rows = [];
            foreach ($T['trainers'] as $r) {
                $rows[] = [$r['trainer_name'], $r['branch_name'], (int)$r['is_active'] ? 'Active' : 'Inactive', (int)$r['assigned_members'], (int)$r['total'],
                           (int)$r['completed'], (int)$r['no_show'], (int)$r['cancelled'],
                           $r['completion_rate'] === null ? '' : round($r['completion_rate'], 1),
                           $r['avg_rating'] === null ? '' : round((float)$r['avg_rating'], 2), (int)$r['ratings'], $r['negative']];
            }
            $section('Trainers', ['Trainer', 'Branch', 'Status', 'Assigned members', 'Sessions', 'Completed', 'No-show', 'Cancelled', 'Completion %', 'Avg rating', 'Ratings', 'Negative feedback'], $rows);
            break;
        case 'branches':
            $b = $T['branches'];
            $rows = array_map(fn($r) => [$r['branch'], $r['active'], $r['new'], $r['checkins'], round($r['revenue'], 2)], $b['rows']);
            $t = $b['total'];
            $rows[] = ['All branches', $t['active'], $t['new'], $t['checkins'], round($t['revenue'], 2)];
            $section('Branch Comparison (all branches)', ['Branch', 'Active members', 'New signups', 'Check-ins', 'Revenue'], $rows);
            break;
    }
    $name = 'jc-analytics-' . $F['tab'] . '-' . ($F['bid'] ? 'branch' . $F['bid'] : 'all') . '-' . $F['df'] . '_' . $F['dt'] . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows ₱ and — correctly
    foreach ($out as $row) fputcsv($fh, $row);
    fclose($fh);
    return;
}

// ═════════════════════════════════════════════════════════════════════════════
// Excel workbook — the "Report sheet + lists" layout (includes/jc_report_xlsx.php):
// a printable Summary (KPI cards with the change vs the comparison window, then
// one numbered section per table with its chart beside it, highlights and the
// definitions) + a list sheet where a table is too wide for the Summary.
// ═════════════════════════════════════════════════════════════════════════════
require_once __DIR__ . '/jc_report_xlsx.php';

[$df, $dt, $bid, $cmp] = [$F['df'], $F['dt'], $F['bid'], $F['cmp']];
$R = new JcReportXlsx($tabLabel . ' Analytics', $F['filterLine'], ['by' => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))]);
$C  = JcReportXlsx::C;
$MA = JcReportXlsx::MONEY_AXIS;
$ML = JcReportXlsx::MONEY_LABEL;
$ser = [JcReportXlsx::class, 'ser'];
$cat = [JcReportXlsx::class, 'cat'];
$frac   = fn($part, $whole) => $whole > 0 ? $part / $whole : null;
$peso   = fn($v) => '₱' . number_format((float)$v, 0);
$pctTxt = fn($f) => $f === null ? '—' : number_format(100 * $f, 1) . '%';
$plural = fn(int $n, string $one, ?string $many = null) => number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
$small  = fn(array $values) => array_keys(array_filter(array_values($values), fn($v) => array_sum($values) > 0 && $v / array_sum($values) < 0.04));
$dec    = fn($s) => html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
$months = $T['months'];
$mLabels = array_column($months, 'label', 'ym');
$rangeTxt = $F['range']['label'];
$allBranches = !$bid;
/** Stacked series over the pivot's columns 1..n (a palette colour each). */
$stack = fn($sh, $t, $n) => array_map(fn($k) => $ser($sh, $t, $k + 1, ['color' => JcXlsx::PALETTE[$k % 8]]), range(0, max(0, $n - 1)));

// KPI cards: the same five tiles as the page, with the change vs the comparison window
$KPI_FMT  = ['money0', 'int', 'signed', 'dec', 'pct'];
$KPI_TONE = ['success', 'info', 'neutral', 'neutral', 'neutral'];
$cards = [];
foreach ($KPIS as $i => [$label, , $display, $prevDisplay, $delta, $help, $raw]) {
    $fmt = $KPI_FMT[$i] ?? 'dec';
    $cards[] = ['label' => $label, 'value' => $raw === null ? null : ($fmt === 'pct' ? $raw / 100 : $raw), 'fmt' => $fmt, 'tone' => $KPI_TONE[$i] ?? 'neutral',
                'delta' => $cmp ? ($delta ? ['text' => $delta['text'], 'dir' => $delta['dir']] : ['text' => 'No comparison data', 'dir' => 'flat']) : null,
                'note' => $cmp ? 'vs ' . $prevDisplay . ' · ' . $cmp['label'] : $rangeTxt];
}
$R->summary($cards);

/** A month × series pivot (+ Total) as a section; the stacked chart sits beside it, or under it when it is wide. */
$pivotSection = function (string $title, string $note, array $s, string $fmt, string $axis) use ($R, $mLabels, $cat, $stack) {
    $n = count($s['series']);
    $cols = [['label' => 'Month', 'total' => 'label']];
    foreach ($s['series'] as $name) $cols[] = ['label' => $name, 'fmt' => $fmt, 'total' => 'sum'];
    $cols[] = ['label' => 'Total', 'fmt' => $fmt, 'total' => 'sum', 'bold' => fn() => true];
    $rows = [];
    foreach ($mLabels as $ym => $label) {
        $row = [$label]; $sum = 0;
        foreach ($s['series'] as $name) { $v = (float)$s['data'][$name][$ym]; $row[] = $v; $sum += $v; }
        $row[] = $sum;
        $rows[] = $row;
    }
    return $R->section($title, $note, $cols, $rows,
        $n ? fn($sh, $t) => ['type' => 'col', 'stacked' => true, 'cat' => $cat($sh, $t), 'valFmt' => $axis, 'series' => $stack($sh, $t, $n)] : null,
        ['empty' => 'Nothing in this range', 'chartRows' => 15]);
};

$hl = [];
$sheetsLine = 'Summary';

switch ($F['tab']) {
case 'revenue':
    $cmpVals = isset($T['revCmp']) ? array_values($T['revCmp']) : [];
    $rows = []; $i = 0;
    foreach ($T['rev'] as $ym => $v) {   // the comparison column only when there is a comparison window
        $rows[] = $cmp ? [$mLabels[$ym], (float)$v, isset($cmpVals[$i]) ? (float)$cmpVals[$i] : null, (int)$T['activeEnd'][$ym], $T['arpm'][$ym]]
                       : [$mLabels[$ym], (float)$v, (int)$T['activeEnd'][$ym], $T['arpm'][$ym]];
        $i++;
    }
    $R->section('Monthly revenue', 'Completed payments per month (member\'s branch). Per active member = the month\'s revenue ÷ members active at the month\'s end.'
        . ($cmp ? ' Comparison = the same position in ' . $cmp['label'] . ' (the dashed line).' : ''),
        array_values(array_filter([['label' => 'Month', 'total' => 'label'], ['label' => 'Revenue', 'fmt' => 'money0', 'total' => 'sum'],
                                   $cmp ? ['label' => 'Comparison', 'fmt' => 'money0', 'muted' => 1, 'total' => 'sum'] : null,
                                   ['label' => 'Active at month end', 'fmt' => 'int'], ['label' => 'Per active member', 'fmt' => 'money0']])),
        $rows,
        fn($sh, $t) => ['type' => 'line', 'cat' => $cat($sh, $t), 'valFmt' => $MA,
                        'series' => array_merge([$ser($sh, $t, 1, ['color' => $C['brand']])], $cmp ? [$ser($sh, $t, 2, ['color' => 'ADB5BD', 'dash' => 1])] : [])],
        ['empty' => 'No completed payments in this range']);
    $pivotSection('Revenue by plan, per month', 'Completed payments per month, largest plan first.', $T['plan'], 'money0', $MA);
    $pivotSection('Revenue by payment method, per month', 'Completed payments per month.', $T['method'], 'money0', $MA);
    if ($T['offers']['series']) $pivotSection('Special offer sales, per month', 'Plans ticked "Special offer" in Settings › Payment plans.', $T['offers'], 'money0', $MA);
    $est = $T['estimate'];
    $erows = [];
    foreach ($est['months'] as $ym => $v) $erows[] = [date('M Y', strtotime($ym . '-01')), (float)$v];
    $erows[] = ['Estimate — ' . $est['target_label'], (float)$est['estimate']];
    $R->section('Next-month estimate', 'A straight line through completed revenue for the last 6 full months (' . $est['basis_label'] . '), extended to ' . $est['target_label']
        . '. The unfinished month is left out and the range doesn\'t change it — a simple trend, not a forecast.',
        [['label' => 'Month'], ['label' => 'Revenue', 'fmt' => 'money0', 'bold' => fn($row) => str_starts_with($row[0], 'Estimate')]], $erows,
        fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => $MA, 'gap' => 45,
                        'series' => [$ser($sh, $t, 1, ['labels' => 1, 'labelFmt' => $ML, 'pointColors' => array_merge(array_fill(0, count($est['months']), 'CED4DA'), [$C['warning']])])]],
        ['rowFill' => fn($row) => str_starts_with($row[0], 'Estimate') ? 'FEF3C7' : null, 'chartRows' => 12]);

    $best = $T['rev'] ? array_search(max($T['rev']), $T['rev'], true) : null;
    $hl[] = $peso($T['revTotal']) . ' collected in ' . $rangeTxt . ($cmp && $KPIS[0][4] ? ' — ' . $KPIS[0][4]['text'] . ' vs ' . $KPIS[0][3] . ' in ' . $cmp['label'] : '') . '.';
    if ($best !== null && max($T['rev']) > 0) $hl[] = 'Best month: ' . $mLabels[$best] . ' (' . $peso($T['rev'][$best]) . ').';
    if ($T['plan']['series']) { $top = $T['plan']['series'][0]; $hl[] = 'Top plan over the range: ' . $top . ' (' . $peso(array_sum($T['plan']['data'][$top])) . ', ' . $pctTxt($frac(array_sum($T['plan']['data'][$top]), $T['revTotal'])) . ').'; }
    if ($T['offers']['series']) { $top = $T['offers']['series'][0]; $hl[] = 'Special offers brought in ' . $peso($T['offers']['revenue']) . ' (' . $pctTxt($frac($T['offers']['revenue'], $T['revTotal'])) . ' of revenue). Best seller: ' . $top . ' — ' . number_format($T['offers']['sold'][$top]) . ' sold.'; }
    $hl[] = 'Next-month estimate: ' . $peso($est['estimate']) . ' for ' . $est['target_label'] . ' (trend ' . ($est['slope'] >= 0 ? '+' : '−') . $peso(abs($est['slope'])) . ' per month over ' . $est['basis_label'] . ').';
    break;

case 'members':
    $R->section('Net member growth', 'New = joined in the month (not Pending). Ended = memberships whose end date fell in the month (not Pending / Terminated). Net = new − ended (the line).',
        [['label' => 'Month', 'total' => 'label'], ['label' => 'New', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Ended', 'fmt' => 'int', 'total' => 'sum'],
         ['label' => 'Net', 'fmt' => 'signed', 'total' => 'sum', 'color' => fn($row) => $row[3] < 0 ? 'B91C1C' : ($row[3] > 0 ? '15803D' : null)]],
        array_map(fn($ym, $g) => [$mLabels[$ym], (int)$g['new'], (int)$g['expired'], (int)$g['net']], array_keys($T['growth']), $T['growth']),
        fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'series' => [
            $ser($sh, $t, 1, ['color' => $C['success']]), $ser($sh, $t, 2, ['color' => 'CED4DA']), $ser($sh, $t, 3, ['type' => 'line', 'color' => $C['brand'], 'labels' => 1, 'labelFmt' => '+#,##0;-#,##0;0'])]]);
    $pivotSection('How new members registered, per month', 'Online sign-up, at the front desk (walk-in) or by a Club Admin. How members heard about the gym is in Reports › Acquisition.',
        $T['acq'], 'int', '#,##0');
    $mixTotal = array_sum(array_column($T['planMix'], 'members'));
    $R->section('Plan mix', 'Members active at ' . date('M j, Y', strtotime($dt)) . ' (the range end), by plan.',
        [['label' => 'Plan', 'total' => 'label'], ['label' => 'Active members', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $mixTotal ? 1 : null]],
        array_map(fn($r) => [$r['plan_name'], (int)$r['members'], $frac((int)$r['members'], $mixTotal)], $T['planMix']),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 1, ['hideSmall' => $small(array_column($T['planMix'], 'members'))])]],
        ['empty' => 'No active members at the range end']);

    $newT = array_sum(array_column($T['growth'], 'new')); $endT = array_sum(array_column($T['growth'], 'expired'));
    $hl[] = $plural($newT, 'member') . ' joined and ' . $plural($endT, 'membership') . ' ended in ' . $rangeTxt . ' — net ' . ($newT - $endT >= 0 ? '+' : '−') . number_format(abs($newT - $endT)) . '.';
    $bestNew = null; foreach ($T['growth'] as $ym => $g) if ($bestNew === null || $g['new'] > $T['growth'][$bestNew]['new']) $bestNew = $ym;
    if ($bestNew && $T['growth'][$bestNew]['new'] > 0) $hl[] = 'Most sign-ups: ' . $mLabels[$bestNew] . ' (' . $plural((int)$T['growth'][$bestNew]['new'], 'new member') . ').';
    if ($T['acq']['series']) { $top = $T['acq']['series'][0]; $hl[] = 'Top registration channel: ' . $top . ' (' . $plural((int)array_sum($T['acq']['data'][$top]), 'new member') . ', ' . $pctTxt($frac(array_sum($T['acq']['data'][$top]), $newT)) . ').'; }
    if ($T['planMix']) $hl[] = $T['planMix'][0]['plan_name'] . ' is the most common plan among the ' . number_format($mixTotal) . ' members active at the range end (' . $pctTxt($frac((int)$T['planMix'][0]['members'], $mixTotal)) . ').';
    break;

case 'attendance':
    $h = $T['heatmap'];
    $e = $T['engagement'];
    $cols = [['label' => 'Hour', 'total' => 'label']];
    foreach ($h['days'] as $d) $cols[] = ['label' => $d, 'fmt' => 'int', 'total' => 'sum'];
    $cols[] = ['label' => 'Total', 'fmt' => 'int', 'total' => 'sum', 'bold' => fn() => true];
    $rows = [];
    foreach ($h['grid'] as $hour => $cells) $rows[] = array_merge([date('g A', mktime($hour, 0))], array_map('intval', $cells), [array_sum($cells)]);
    $th = $R->section('Check-ins by day and hour', 'Unique member-days with a Granted entry at the branch\'s gates, at the hour of the day\'s first entry. Darker red = busier.',
        $cols, $rows, null, ['empty' => 'No check-ins in this range']);
    if ($th['n'] && $h['total']) $th['sheet']->colorScale($th['first'], $th['col'] + 1, $th['last'], $th['col'] + 7, ['FFFFFF', 'F8B4BB', 'DC3545']);
    $dayTotals = array_fill(0, 7, 0);
    foreach ($h['grid'] as $cells) foreach ($cells as $i => $n) $dayTotals[$i] += $n;
    $peak = fn(array $vals) => array_map(fn($v) => $v === max($vals ?: [0]) && $v > 0 ? $C['brand'] : 'CED4DA', $vals);
    $R->section('Check-ins by weekday', 'Totals of the day × hour grid. The busiest day is red.',
        [['label' => 'Day', 'total' => 'label'], ['label' => 'Check-ins', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $h['total'] ? 1 : null]],
        array_map(fn($d, $n) => [$d, $n, $frac($n, $h['total'])], $h['days'], $dayTotals),
        $h['total'] ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45, 'series' => [$ser($sh, $t, 1, ['pointColors' => $peak($dayTotals), 'labels' => 1, 'labelFmt' => '#,##0'])]] : null);
    $engRows = [['Active members at range end', (int)$e['active'], 'int'], ['Visits by active members', (int)$e['visits'], 'int'],
                ['Visits per active member', $e['avg'], 'dec'], ['Active members with no visits', (int)$e['zero'], 'int'],
                ['Share with no visits', $e['zero_pct'] === null ? null : $e['zero_pct'] / 100, 'pct']];
    $R->section('How often active members came in', 'Members active at the range end (the shared active rule, member\'s branch) and how many days each visited during the range.',
        [['label' => 'Visits in the range', 'total' => 'label'], ['label' => 'Active members', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['info'], 'barMax' => 1, 'total' => $e['active'] ? 1 : null]],
        array_map(fn($k, $v) => [$k === '0' ? 'No visits' : $k . ' visits', $v, $frac($v, $e['active'])], array_keys($e['buckets']), $e['buckets']),
        $e['active'] ? fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45,
                                       'series' => [$ser($sh, $t, 1, ['pointColors' => array_map(fn($k) => $k === '0' ? 'CED4DA' : $C['info'], array_keys($e['buckets'])), 'labels' => 1, 'labelFmt' => '#,##0'])]] : null,
        ['then' => [['title' => 'In numbers', 'cols' => [['label' => 'Measure'], ['label' => 'Value', 'fmt' => 'dec']],
                     'rows' => array_map(fn($r) => [$r[0], $r[1]], $engRows),
                     'cellFmt' => fn($row, $i) => $i === 1 ? (array_column($engRows, 2, 0)[$row[0]] ?? null) : null]]]);

    if ($h['total']) {
        $bestCell = [0, 0, -1];
        foreach ($h['grid'] as $hour => $cells) foreach ($cells as $d => $n) if ($n > $bestCell[2]) $bestCell = [$hour, $d, $n];
        $hl[] = number_format($h['total']) . ' check-ins in ' . $rangeTxt . '. Busiest slot: ' . $h['days'][$bestCell[1]] . ' ' . date('g A', mktime($bestCell[0], 0)) . ' (' . $plural($bestCell[2], 'check-in') . ').';
        $bd = array_search(max($dayTotals), $dayTotals, true);
        $hl[] = 'Busiest weekday: ' . $h['days'][$bd] . ' (' . $pctTxt($frac($dayTotals[$bd], $h['total'])) . ' of check-ins).';
    }
    if ($e['active']) $hl[] = 'Active members averaged ' . number_format((float)$e['avg'], 1) . ' visits in the range; ' . $plural((int)$e['zero'], 'member') . ' (' . number_format((float)$e['zero_pct'], 0) . '%) did not come in at all.';
    break;

case 'trainers':
    $cov = $T['coverage'];
    $R->section('Sessions by trainer', 'Sessions dated in the range, by the trainer\'s branch. Completion = completed ÷ resolved. Every column is on the Trainers sheet.',
        [['label' => 'Trainer', 'total' => 'label'], ['label' => 'Completed', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'No-show', 'fmt' => 'int', 'total' => 'sum'],
         ['label' => 'Cancelled', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Completion', 'fmt' => 'pct', 'bar' => $C['success'], 'barMax' => 1], ['label' => 'Avg rating', 'fmt' => 'rating']],
        array_map(fn($r) => [$dec($r['trainer_name']), (int)$r['completed'], (int)$r['no_show'], (int)$r['cancelled'],
                             $r['completion_rate'] === null ? null : $r['completion_rate'] / 100, $r['avg_rating'] === null ? null : (float)$r['avg_rating']], $T['trainers']),
        $T['trainers'] ? fn($sh, $t) => ['type' => 'bar', 'stacked' => true, 'cat' => $cat($sh, $t), 'valFmt' => '#,##0', 'gap' => 45,
                                         'series' => [$ser($sh, $t, 1, ['color' => $C['success']]), $ser($sh, $t, 2, ['color' => $C['brand']]), $ser($sh, $t, 3, ['color' => 'CED4DA'])]] : null,
        ['empty' => 'No trainers for this branch']);
    $R->section('Trainer coverage gap', 'Active members with personal training (PT sessions left, or an older plan with a trainer) but no assigned trainer right now — the current state, not limited to the range.',
        [['label' => 'Most wanted goal', 'total' => 'label'], ['label' => 'Members', 'fmt' => 'int', 'total' => 'sum']],
        array_map(fn($g, $n) => [ucwords(str_replace('_', ' ', (string)$g)), (int)$n], array_keys($cov['top_goals']), $cov['top_goals']),
        null, ['empty' => $cov['count'] ? number_format($cov['count']) . ' members, no goals on file' : 'No coverage gap — every active member with personal training has a trainer']);
    $R->listSheet('Trainers', 'Trainers', 'Assigned = members assigned to the trainer who are active at the range end. Sessions = dated in the range. Completion = completed ÷ resolved. Negative = ratings in the range with rating ≤ 2 or Negative sentiment (hidden excluded).',
        array_values(array_filter([
            ['label' => 'Trainer', 'w' => 26, 'total' => 'label'], $allBranches ? ['label' => 'Branch', 'w' => 24] : null, ['label' => 'Status', 'w' => 10, 'muted' => 1],
            ['label' => 'Assigned members', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'], ['label' => 'Sessions', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'],
            ['label' => 'Completed', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'], ['label' => 'No-show', 'fmt' => 'int', 'w' => 10, 'total' => 'sum'],
            ['label' => 'Cancelled', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'], ['label' => 'Completion', 'fmt' => 'pct', 'w' => 12, 'bar' => $C['success'], 'barMax' => 1],
            ['label' => 'Avg rating', 'fmt' => 'rating', 'w' => 11], ['label' => 'Ratings', 'fmt' => 'int', 'w' => 9, 'total' => 'sum'],
            ['label' => 'Negative feedback', 'fmt' => 'int', 'w' => 11, 'total' => 'sum'],
        ])),
        array_map(fn($r) => array_values(array_filter([
            $dec($r['trainer_name']), $allBranches ? $r['branch_name'] : '__skip__', (int)$r['is_active'] ? 'Active' : 'Inactive', (int)$r['assigned_members'], (int)$r['total'],
            (int)$r['completed'], (int)$r['no_show'], (int)$r['cancelled'], $r['completion_rate'] === null ? null : $r['completion_rate'] / 100,
            $r['avg_rating'] === null ? null : (float)$r['avg_rating'], (int)$r['ratings'], (int)$r['negative'],
        ], fn($v) => $v !== '__skip__')), $T['trainers']),
        ['empty' => 'No trainers for this branch']);
    $sheetsLine = 'Summary · Trainers (' . number_format(count($T['trainers'])) . ')';

    $hl[] = $cov['count'] > 0
        ? $plural((int)$cov['count'], 'member') . ' with personal training but no assigned trainer right now' . ($cov['top_goals'] ? ' — most wanted: ' . implode(', ', array_map(fn($g, $k) => ucwords(str_replace('_', ' ', (string)$g)) . " ($k)", array_keys($cov['top_goals']), $cov['top_goals'])) : '') . '.'
        : 'No coverage gap — every active member with personal training has a trainer.';
    $busy = $T['trainers']; usort($busy, fn($a, $b) => (int)$b['total'] <=> (int)$a['total']);
    if ($busy && $busy[0]['total'] > 0) $hl[] = 'Busiest trainer: ' . $dec($busy[0]['trainer_name']) . ' (' . $plural((int)$busy[0]['total'], 'session') . ').';
    $neg = array_values(array_filter($T['trainers'], fn($r) => $r['negative'] > 0));
    if ($neg) { usort($neg, fn($a, $b) => $b['negative'] <=> $a['negative']); $hl[] = 'Most negative feedback: ' . $dec($neg[0]['trainer_name']) . ' (' . $plural((int)$neg[0]['negative'], 'rating') . ' of 2★ or less / negative).'; }
    break;

case 'branches':
    $b = $T['branches'];
    $tt = $b['total'];
    $R->section('Branch comparison', 'Active = active at the range end (member\'s branch). New sign-ups and revenue = member\'s branch. Check-ins = unique member-days at the branch\'s gates. Every branch, whatever the Branch filter.',
        [['label' => 'Branch', 'total' => 'All branches'], ['label' => 'Active members', 'fmt' => 'int', 'total' => (int)$tt['active']], ['label' => 'New sign-ups', 'fmt' => 'int', 'total' => (int)$tt['new']],
         ['label' => 'Check-ins', 'fmt' => 'int', 'total' => (int)$tt['checkins']], ['label' => 'Revenue', 'fmt' => 'money0', 'total' => (float)$tt['revenue']],
         ['label' => 'Revenue share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $tt['revenue'] > 0 ? 1 : null]],
        array_map(fn($r) => [$r['branch'], (int)$r['active'], (int)$r['new'], (int)$r['checkins'], (float)$r['revenue'], $frac((float)$r['revenue'], (float)$tt['revenue'])], $b['rows']),
        fn($sh, $t) => ['type' => 'col', 'cat' => $cat($sh, $t), 'valFmt' => $MA, 'gap' => 90, 'series' => [$ser($sh, $t, 4, ['color' => $C['brand'], 'labels' => 1, 'labelFmt' => $ML])]]);
    $lead = fn(string $k) => array_reduce($b['rows'], fn($a, $r) => $a === null || $r[$k] > $a[$k] ? $r : $a);
    if ($b['rows']) {
        $r = $lead('revenue'); $hl[] = $r['branch'] . ' leads revenue: ' . $peso($r['revenue']) . ' (' . $pctTxt($frac($r['revenue'], $tt['revenue'])) . ' of ' . $peso($tt['revenue']) . ').';
        $r = $lead('active');  $hl[] = 'Most active members at the range end: ' . $r['branch'] . ' (' . number_format($r['active']) . ').';
        $r = $lead('checkins'); $hl[] = 'Most check-ins: ' . $r['branch'] . ' (' . number_format($r['checkins']) . ').';
    }
    break;
}

$partial = [];
$fm = reset($months); $lm = end($months);
if ($fm && $fm['from'] !== $fm['ym'] . '-01') $partial[] = $fm['label'] . ' from ' . date('M j', strtotime($fm['from']));
if ($lm && $lm['to'] !== date('Y-m-t', strtotime($lm['to']))) $partial[] = $lm['label'] . ' through ' . date('M j', strtotime($lm['to']));
$R->notes($hl, array_merge(
    array_map(fn($k) => $k[0] . ': ' . $k[5], $KPIS),
    [$partial ? 'Partial months: ' . implode(' · ', $partial) . '.' : '',
     'Sheets: ' . $sheetsLine . '. Numbers match the Analytics page for the same range, branch and comparison.']
));

$safe = fn($s) => preg_replace('/[^A-Za-z0-9]+/', '', $s) ?: 'Analytics';
$filename = 'JC_Fitness_' . $safe($tabLabel) . '_Analytics_' . $safe(rptBranchName($bid)) . '_' . $df . '_to_' . $dt . '.xlsx';

// CLI validation hook (no output headers)
if (PHP_SAPI === 'cli' && ($savePath = getenv('AN_XLSX_SAVE'))) {
    $R->saveAs($savePath);
    return;
}
$R->download($filename);
exit;
