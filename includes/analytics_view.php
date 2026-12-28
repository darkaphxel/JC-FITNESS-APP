<?php
// ============================================================
// JC Fitness — shared Analytics page template
// Rendered by project_manager/analytics.php (all branches, Branch dropdown);
// built to be reused by the Brand Ambassador (branch-locked). The caller
// authenticates, then sets $AV and includes this file:
//
//   $AV = [
//     'tabs'          => ['revenue' => ['Revenue', 'fa-peso-sign'], ...],
//     'branch_locked' => bool,   // true: branch from 'branch_id' only, no dropdown
//     'branch_id'     => int,    // locked branch (ignored when unlocked)
//     'title'         => 'Analytics',
//     'scope_tag'     => '',     // e.g. "Your branch: Main Branch" (BA)
//     'page'          => 'analytics.php',   // this page's URL for navigation
//   ];
//
// Every number comes from includes/analytics_functions.php (an*), which is
// built on report_functions.php (rpt*) — same definitions as Reports.
// GET: tab, range, from, to (custom), compare, and — only when unlocked — branch_id.
// Read server-side: the page is loaded as an AJAX fragment by the shell.
// Exposes $df, $dt, $bid for anything the caller renders below it.
// ============================================================

require_once __DIR__ . '/analytics_functions.php';
require_once __DIR__ . '/ui.php';

// ── Filters (shared with the CSV export: anResolveFilters) ──────────────────
$AF        = anResolveFilters($AV, $_GET);
$AN_TABS   = $AF['tabs'];
$anTab     = $AF['tab'];
$anLocked  = $AF['locked'];
$anBranch  = $AF['branch'];
$bid       = $AF['bid'];
$anRange   = $AF['range'];
$df        = $AF['df'];
$dt        = $AF['dt'];
$anCmpKey  = $AF['cmpKey'];
$anCmp     = $AF['cmp'];
$anFilterLine = $AF['filterLine'];
$anBranches = $anLocked ? [] : rptBranches();
$anPage    = $AV['page'] ?? 'analytics.php';
$anExport  = $AV['export'] ?? 'analytics_export.php';

/** Query string for this page with the current filters (+ overrides). Never carries branch_id when locked. */
function anQs(array $over = []): string {
    global $anTab, $anBranch, $anRange, $anCmpKey, $anLocked;
    $q = ['tab' => $anTab, 'range' => $anRange['key'], 'compare' => $anCmpKey];
    if (!$anLocked) $q['branch_id'] = $anBranch;
    if ($anRange['key'] === 'custom') { $q['from'] = $anRange['from']; $q['to'] = $anRange['to']; }
    return http_build_query(array_merge($q, $over));
}
if (!function_exists('e')) { function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }

// ── KPI strip (every tab) + the active tab's data — same builders as the export ──
$KPIS = anKpiStrip($AF);
$T    = anTabData($AF);

$anMonthsList = $T['months'];
$lastMonth = end($anMonthsList);
$firstMonth = reset($anMonthsList);
$partialNote = [];
if ($firstMonth['from'] !== $firstMonth['ym'] . '-01') $partialNote[] = $firstMonth['label'] . ' from ' . date('M j', strtotime($firstMonth['from']));
if ($lastMonth['to'] !== date('Y-m-t', strtotime($lastMonth['to']))) $partialNote[] = $lastMonth['label'] . ' through ' . date('M j', strtotime($lastMonth['to']));
$partialNote = $partialNote ? 'Partial: ' . implode(' · ', $partialNote) : '';

$chartData = ['labels' => array_column($anMonthsList, 'label')];
$seriesOut = function (array $s) { $o = []; foreach ($s['series'] as $name) { $o[] = ['label' => $name, 'data' => array_values($s['data'][$name])]; } return $o; };

if ($anTab === 'revenue') {
    $chartData['rev'] = array_values($T['rev']);
    if ($anCmp) {
        $chartData['revCmp']       = array_values($T['revCmp']);
        $chartData['revCmpLabels'] = array_column($T['revCmpMonths'], 'label');
    }
    $chartData['plan']       = $seriesOut($T['plan']);
    $chartData['method']     = $seriesOut($T['method']);
    $chartData['offers']     = $seriesOut($T['offers']);
    $chartData['arpm']       = array_values($T['arpm']);
    $chartData['arpmActive'] = array_values($T['activeEnd']);
    $estimate = $T['estimate'];
    $revTotal = $T['revTotal'];
} elseif ($anTab === 'members') {
    $chartData['growth'] = [
        'new'     => array_column(array_values($T['growth']), 'new'),
        'expired' => array_column(array_values($T['growth']), 'expired'),
        'net'     => array_column(array_values($T['growth']), 'net'),
    ];
    $chartData['acq'] = $seriesOut($T['acq']);
    $chartData['planMix'] = array_map(function ($r) { return ['label' => $r['plan_name'], 'value' => (int)$r['members']]; }, $T['planMix']);
} elseif ($anTab === 'attendance') {
    $eng = $T['engagement'];
    $heat = $T['heatmap'];
    $chartData['engBuckets'] = ['labels' => array_map(function ($k) { return $k . ' visits'; }, array_keys($eng['buckets'])), 'data' => array_values($eng['buckets'])];
} elseif ($anTab === 'branches') {
    $chartData['branches'] = ['labels'  => array_column($T['branches']['rows'], 'branch'),
                              'revenue' => array_column($T['branches']['rows'], 'revenue'),
                              'active'  => array_column($T['branches']['rows'], 'active')];
}
$AN_DOT = ['is-brand', 'is-info', 'is-success', 'is-warning', 'is-accent', 'is-muted'];
$anHead = function (string $title, string $sub = '', string $help = '') {
    return '<div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">' . jcE($title)
         . ($help !== '' ? ' <i class="fa-solid fa-circle-info jc-help-icon" aria-hidden="true" data-jc-tip="' . jcE($help) . '"></i><span class="jc-sr-only">' . jcE($help) . '</span>' : '') . '</h3>'
         . ($sub !== '' ? '<p class="jc-card-sub">' . $sub . '</p>' : '') . '</div></div>';
};
// Filter bar: period pills + branch (PM) + compare — each option is a ready URL (data-jc-nav-select)
$anCustomHidden = ['tab' => $anTab, 'range' => 'custom', 'compare' => $anCmpKey];
if (!$anLocked) $anCustomHidden['branch_id'] = $anBranch;
$anBranchSel = '';
if (!$anLocked) {
    $anBranchSel = '<label class="jc-sr-only" for="anBranch">Branch</label><select id="anBranch" class="jc-select" data-jc-nav-select>'
        . '<option value="' . jcE($anPage . '?' . anQs(['branch_id' => 0])) . '">All branches</option>';
    foreach ($anBranches as $b) $anBranchSel .= '<option value="' . jcE($anPage . '?' . anQs(['branch_id' => (int)$b['branch_id']])) . '"' . ((int)$b['branch_id'] === $anBranch ? ' selected' : '') . '>' . jcE($b['branch_name']) . '</option>';
    $anBranchSel .= '</select>';
}
$anCmpSel = '<label class="jc-sr-only" for="anCompare">Compare to</label><select id="anCompare" class="jc-select" data-jc-nav-select>';
foreach (anCompareOptions() as $k => $label) $anCmpSel .= '<option value="' . jcE($anPage . '?' . anQs(['compare' => $k])) . '"' . ($k === $anCmpKey ? ' selected' : '') . '>' . jcE($k === 'none' ? 'No comparison' : 'Compare: ' . $label) . '</option>';
$anCmpSel .= '</select>';
$AN_KPI_ICON = ['fa-peso-sign', 'fa-users', 'fa-chart-line', 'fa-right-to-bracket', 'fa-circle-check'];
$AN_KPI_VARIANT = ['success', 'info', 'neutral', 'neutral', 'neutral'];
?>

<div class="rpt-shared an-root jc-page rp-page" id="anRoot" data-jc-live="analytics" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head rp-screen-head">
        <div>
            <h2 class="jc-page-title"><?= jcE($AV['title']) ?></h2>
            <p class="jc-page-sub" id="anFilterLine" data-jc-part="sub"><?= jcE($anFilterLine) ?></p>
<?php if (!empty($AV['scope_tag'])): ?>
            <span class="jc-badge jc-badge--neutral jc-badge--nodot rp-scope-tag" title="Everything in these analytics is limited to your branch."><?= jcE($AV['scope_tag']) ?></span>
<?php endif; ?>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" href="<?= jcE($anExport . '?' . anQs()) ?>" id="anExportBtn" data-jc-part="export" title="Download this tab as an Excel workbook — KPIs with the comparison, charts, and every table behind them. Same filters as on screen."><i class="fa-solid fa-file-excel" aria-hidden="true"></i>Export to Excel</a>
        </div>
    </div>

    <!-- Period, branch and comparison — apply to the KPI strip and every tab -->
    <div class="jc-toolbar-row" id="anFilters" data-jc-part="filters">
        <?= jcPeriodPills(anRangeOptions(), $anRange['key'], function ($k) use ($anPage) { return $anPage . '?' . anQs(['range' => $k, 'from' => null, 'to' => null]); },
            ['from' => $df, 'to' => $dt, 'action' => $anPage, 'hidden' => $anCustomHidden]) ?>
        <div class="jc-toolbar-group"><?= $anBranchSel ?><?= $anCmpSel ?></div>
    </div>

    <!-- KPI strip (every tab) -->
    <div class="jc-stat-grid jc-stat-grid--5" data-jc-part="kpis">
        <?php foreach ($KPIS as $i => [$label, $icon, $value, $prevValue, $delta, $help]):
            if ($anCmp) {
                $foot = $delta
                    ? '<span class="jc-delta jc-delta--' . jcE($delta['dir'] === 'flat' ? 'flat' : $delta['dir']) . '">' . ($delta['dir'] !== 'flat' ? '<i class="fa-solid fa-arrow-' . ($delta['dir'] === 'up' ? 'up' : 'down') . '" aria-hidden="true"></i>' : '') . jcE($delta['text']) . '</span>'
                    : '<span class="jc-delta jc-delta--flat" title="No data in the comparison period to compare against">No comparison</span>';
                // the comparison window is in the filter line above; the tile keeps just the number
                $foot .= '<span title="' . jcE($anCmp['label']) . '">vs ' . jcE($prevValue) . '</span>';
            } else {
                $foot = '<span>' . jcE($anRange['label']) . '</span>';
            }
            echo jcStat(['icon' => $AN_KPI_ICON[$i] ?? $icon, 'label' => $label, 'value' => jcE($value), 'variant' => $AN_KPI_VARIANT[$i] ?? 'neutral', 'subHtml' => $foot, 'attrs' => 'title="' . jcE($help) . '"']);
        endforeach; ?>
    </div>

    <!-- Tabs -->
    <nav class="jc-tabbar" aria-label="Analytics sections" data-jc-part="tabs">
        <?php foreach ($AN_TABS as $k => [$label, $icon]): ?>
        <?php if ($k === $anTab): ?><span class="jc-tabbar-item is-active" aria-current="page"><?= jcE($label) ?></span>
        <?php else: ?><a class="jc-tabbar-item" href="<?= jcE($anPage . '?' . anQs(['tab' => $k])) ?>" data-jc-nav><?= jcE($label) ?></a><?php endif; ?>
        <?php endforeach; ?>
    </nav>

    <div class="rp-body" data-jc-part="body" data-an-tab="<?= jcE($anTab) ?>">

    <?php if ($anRange['invalid']): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>The custom dates weren't valid, so the page is showing Last 6 Months instead.</div></div>
    <?php endif; ?>

<?php if ($anTab === 'revenue'): /* ═══════════════════════ REVENUE ═══════════════════════ */ ?>

    <section class="jc-card">
        <?= $anHead('Monthly revenue', jcE(anMoney($revTotal)) . ' in range' . ($anCmp ? ' · dashed: ' . jcE(anCompareOptions()[$anCmpKey]) . ' (' . jcE($anCmp['label']) . ')' : '') . ($partialNote ? ' · ' . jcE($partialNote) : '')) ?>
        <div class="jc-chart-body"><div class="jc-chart-box an-chart-tall"><canvas id="anRevChart" role="img" aria-label="Monthly completed revenue line chart"></canvas></div></div>
    </section>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $anHead('Revenue by plan', 'Monthly · Completed') ?>
            <div class="jc-chart-body"><div class="jc-chart-box an-chart-tall"><canvas id="anPlanChart" role="img" aria-label="Monthly revenue by plan, stacked bars"></canvas></div></div>
        </section>
        <section class="jc-card">
            <?= $anHead('Revenue by payment method', 'Monthly · Completed') ?>
            <div class="jc-chart-body"><div class="jc-chart-box an-chart-tall"><canvas id="anMethodChart" role="img" aria-label="Monthly revenue by payment method, stacked bars"></canvas></div></div>
        </section>
    </div>

    <?php $of = $T['offers']; $ofSold = array_sum($of['sold']); ?>
    <section class="jc-card" id="anOffers">
        <?= $anHead('Special offer sales',
                $of['series'] ? 'Monthly · Completed · ' . jcE(anMoney($of['revenue'])) . ' from ' . number_format($ofSold) . ' sold'
                              . ($revTotal > 0 ? ' = ' . jcE(number_format(100 * $of['revenue'] / $revTotal, 1)) . '% of revenue' : '')
                              : 'Plans ticked as special offers in Settings › Payment plans',
                'Only plans ticked "Special offer" in Settings › Payment plans, whatever they are called. Special offers are sold to new sign-ups only. The same offers are listed with their status on Reports › Revenue.') ?>
        <?php if (!$of['ticked']): ?>
        <?= jcEmpty('No special offers yet', 'Tick “Special offer” on a plan in Settings › Payment plans to follow its sales here.', 'fa-tags') ?>
        <?php elseif (!$of['series']): ?>
        <?= jcEmpty('No special offer sales in this range', 'Try a longer range, or check which offers are running in Settings › Payment plans.', 'fa-tags') ?>
        <?php else: ?>
        <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="anOfferChart" role="img" aria-label="Monthly revenue per special offer, stacked bars"></canvas></div></div>
        <div class="an-offer-legend">
            <?php foreach ($of['series'] as $i => $name): ?>
            <span><b><?= jcE($name) ?></b> <?= number_format($of['sold'][$name]) ?> sold · <?= jcE(anMoney(array_sum($of['data'][$name]))) ?><?= $i === 0 && count($of['series']) > 1 ? ' · <i class="fa-solid fa-trophy" aria-hidden="true"></i> best seller' : '' ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $anHead('Avg revenue per active member', 'Monthly', 'Each month\'s completed revenue ÷ members active at that month\'s end (the same active rule as the KPI; the last month uses the range end).') ?>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="anArpmChart" role="img" aria-label="Average revenue per active member by month"></canvas></div></div>
        </section>
        <section class="jc-card">
            <?= $anHead('Next-month estimate', jcE(rptBranchName($bid)), 'Method: a least-squares straight line fitted to completed revenue for the last 6 full months (' . $estimate['basis_label'] . '), ' . rptBranchName($bid) . ', extended to ' . $estimate['target_label'] . '. The current, unfinished month is left out. Independent of the Range filter. A simple trend estimate, not a forecast of bookings.') ?>
            <div class="jc-card-body">
                <span class="jc-badge jc-badge--warning jc-badge--nodot">Estimate</span>
                <div class="jc-stat-value an-estimate"><?= jcE(anMoney($estimate['estimate'])) ?></div>
                <p class="jc-help"><?= jcE($estimate['target_label']) ?> · trend <?= $estimate['slope'] >= 0 ? '+' : '−' ?><?= jcE(anMoney(abs($estimate['slope']))) ?>/month over <?= jcE($estimate['basis_label']) ?></p>
            </div>
            <div class="jc-table-wrap">
                <table class="jc-table rp-table">
                    <thead><tr><th>Basis month</th><th class="jc-num">Revenue</th></tr></thead>
                    <tbody>
                    <?php foreach ($estimate['months'] as $ym => $v): ?>
                        <tr><td><?= jcE(date('M Y', strtotime($ym . '-01'))) ?></td><td class="jc-num"><?= jcE(anMoney($v)) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

<?php elseif ($anTab === 'members'): /* ═══════════════════════ MEMBERS ═══════════════════════ */ ?>

    <section class="jc-card">
        <?= $anHead('Net growth', 'Monthly' . ($partialNote ? ' · ' . jcE($partialNote) : ''), 'New = members who joined in the month (not Pending). Ended = memberships whose end date fell in the month (not Pending/Terminated). Net = new − ended. Same definitions as Reports\' Membership tab.') ?>
        <div class="jc-chart-body"><div class="jc-chart-box an-chart-tall"><canvas id="anGrowthChart" role="img" aria-label="New versus ended memberships per month with net growth line"></canvas></div></div>
    </section>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $anHead('Registration channel', 'New members · monthly', 'Where the member was registered: online sign-up, at the front desk (walk-in) or by a Club Admin. How members first heard about the gym is on Reports › Acquisition.') ?>
            <div class="jc-chart-body"><div class="jc-chart-box an-chart-tall"><canvas id="anAcqChart" role="img" aria-label="New members per month by registration channel, stacked bars"></canvas></div></div>
        </section>
        <section class="jc-card">
            <?= $anHead('Plan mix', 'Active members at ' . jcE(date('M j, Y', strtotime($dt)))) ?>
            <div class="jc-chart-body"><div class="jc-chart-box an-chart-tall"><canvas id="anPlanMixChart" role="img" aria-label="Active members by plan at range end, doughnut"></canvas></div></div>
        </section>
    </div>

<?php elseif ($anTab === 'attendance'): /* ═══════════════════════ ATTENDANCE ═══════════════════════ */ ?>

    <section class="jc-card">
        <?= $anHead('Check-ins by day & hour', number_format($heat['total']) . ' check-ins · ' . jcE($anRange['label']), 'Unique member-days with a Granted entry at this branch\'s gates, placed at the hour of the day\'s first entry. Darker = more check-ins.') ?>
        <div class="jc-card-body">
            <?php if ($heat['total'] > 0): ?>
            <div class="jc-heat" role="table" aria-label="Check-ins by weekday and hour">
                <div class="jc-heat-row jc-heat-head" role="row"><span role="columnheader"></span><?php foreach ($heat['days'] as $d): ?><span role="columnheader"><?= jcE($d) ?></span><?php endforeach; ?></div>
                <?php foreach ($heat['grid'] as $h => $cells): ?>
                <div class="jc-heat-row" role="row">
                    <span class="jc-heat-hour" role="rowheader"><?= jcE(date('g A', mktime($h, 0))) ?></span>
                    <?php foreach ($cells as $wd => $n):
                        $lvl = $n > 0 ? max(1, (int)ceil(4 * $n / max(1, $heat['max']))) : 0; ?>
                    <span class="jc-heat-cell is-l<?= $lvl ?>" role="cell" title="<?= jcE($heat['days'][$wd] . ' ' . date('g A', mktime($h, 0)) . ': ' . $n . ' check-in' . ($n === 1 ? '' : 's')) ?>"><?= $n ?: '' ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="jc-heat-legend"><span>Fewer</span><i class="is-l0"></i><i class="is-l1"></i><i class="is-l2"></i><i class="is-l3"></i><i class="is-l4"></i><span>More</span></div>
            <?php else: ?>
            <?= jcEmpty('No check-ins in this range', '', 'fa-right-to-bracket') ?>
            <?php endif; ?>
        </div>
    </section>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $anHead('Engagement', number_format($eng['active']) . ' active at ' . jcE(date('M j, Y', strtotime($dt))), 'Members active at the range end (the shared active rule), and how many days each visited during the range (Granted entry at any gate).') ?>
            <div class="jc-card-body">
                <div class="jc-stat-grid jc-stat-grid--2">
                    <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Visits per active member', 'value' => $eng['avg'] === null ? '—' : number_format($eng['avg'], 2), 'variant' => 'info', 'sub' => 'In the range']) ?>
                    <?= jcStat(['icon' => 'fa-user', 'label' => 'No visits', 'value' => $eng['zero_pct'] === null ? '—' : number_format($eng['zero_pct'], 0) . '%', 'variant' => 'neutral', 'sub' => number_format($eng['zero']) . ' active members with no visits']) ?>
                </div>
            </div>
        </section>
        <section class="jc-card">
            <?= $anHead('Visits per active member', 'Members by visit count') ?>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="anEngChart" role="img" aria-label="Active members grouped by number of visits in the range"></canvas></div></div>
        </section>
    </div>

<?php elseif ($anTab === 'trainers'): /* ═══════════════════════ TRAINERS ═══════════════════════ */ ?>

    <?php $cov = $T['coverage']; ?>
    <div class="jc-alert jc-alert--<?= $cov['count'] > 0 ? 'warning' : 'success' ?>">
        <i class="fa-solid <?= $cov['count'] > 0 ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>" aria-hidden="true"></i>
        <div><?php if ($cov['count'] > 0): ?><strong><?= number_format($cov['count']) ?></strong> member<?= $cov['count'] === 1 ? '' : 's' ?> with personal training but no assigned trainer right now<?php if ($cov['top_goals']): ?> — most wanted: <?= jcE(implode(', ', array_map(function ($g, $n) { return ucwords(str_replace('_', ' ', (string)$g)) . " ($n)"; }, array_keys($cov['top_goals']), $cov['top_goals']))) ?><?php endif; ?>. Current state, not limited to the range.<?php else: ?>No coverage gap — every active member with personal training has a trainer.<?php endif; ?></div>
    </div>

    <section class="jc-card jc-table-card">
        <div class="jc-table-toolbar">
            <div class="jc-table-heading"><h3 class="jc-table-title">Trainers <i class="fa-solid fa-circle-info jc-help-icon" aria-hidden="true" data-jc-tip="Assigned = members assigned to the trainer who are active at the range end. Sessions = sessions dated in the range. Completion = Completed ÷ resolved. Negative = ratings in the range with rating ≤ 2 or Negative sentiment (hidden excluded). Trainer's branch."></i></h3>
                <span class="jc-table-count" data-jc-count data-noun="trainer"><?= number_format(count($T['trainers'])) ?> trainers</span><span class="jc-table-count"><?= jcE($anRange['label']) ?></span></div>
            <div class="jc-table-tools"><label class="jc-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-jc-search placeholder="Search trainers…" aria-label="Search trainers" autocomplete="off"><button type="button" class="jc-search-clear" aria-label="Clear search" hidden><i class="fa-solid fa-xmark"></i></button></label></div>
        </div>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="anTrainerTable" data-empty-title="No trainers for this branch" data-empty-icon="fa-dumbbell">
                <thead><tr><th>Trainer</th><?php if (!$bid): ?><th data-priority="mid">Branch</th><?php endif; ?><th class="jc-num" data-priority="mid">Assigned members</th><th class="jc-num">Sessions</th><th class="jc-num" data-priority="mid">Completed</th><th class="jc-num">Completion</th><th class="jc-num">Avg rating</th><th class="jc-num">Negative</th></tr></thead>
                <tbody>
                <?php foreach ($T['trainers'] as $r): ?>
                    <tr>
                        <td class="jc-nowrap"><?= jcE($r['trainer_name']) ?><?= (int)$r['is_active'] ? '' : ' <span class="jc-badge jc-badge--neutral jc-badge--nodot">Inactive</span>' ?></td>
                        <?php if (!$bid): ?><td data-priority="mid" class="jc-muted jc-nowrap"><?= jcE($r['branch_name']) ?></td><?php endif; ?>
                        <td class="jc-num" data-priority="mid"><?= number_format($r['assigned_members']) ?></td>
                        <td class="jc-num"><?= number_format($r['total']) ?></td>
                        <td class="jc-num" data-priority="mid"><?= number_format($r['completed']) ?></td>
                        <td class="jc-num" data-sort="<?= $r['completion_rate'] === null ? -1 : $r['completion_rate'] ?>"><?= $r['completion_rate'] === null ? '—' : number_format($r['completion_rate'], 1) . '%' ?></td>
                        <td class="jc-num" data-sort="<?= $r['avg_rating'] === null ? -1 : $r['avg_rating'] ?>"><?= $r['avg_rating'] === null ? '—' : number_format($r['avg_rating'], 2) ?></td>
                        <td class="jc-num" data-sort="<?= (int)$r['negative'] ?>"><?= $r['negative'] > 0 ? '<span class="jc-badge jc-badge--danger jc-badge--nodot">' . number_format($r['negative']) . '</span>' : '0' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($T['trainers']): ?>
                <tfoot><tr><td>Total</td><?php if (!$bid): ?><td data-priority="mid"></td><?php endif; ?>
                    <td class="jc-num" data-priority="mid"><?= number_format(array_sum(array_column($T['trainers'], 'assigned_members'))) ?></td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($T['trainers'], 'total'))) ?></td>
                    <td class="jc-num" data-priority="mid"><?= number_format(array_sum(array_column($T['trainers'], 'completed'))) ?></td>
                    <td></td><td></td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($T['trainers'], 'negative'))) ?></td></tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

<?php elseif ($anTab === 'branches'): /* ═══════════════════════ BRANCHES (PM) ═══════════════════════ */ ?>

    <?php $br = $T['branches']; ?>
    <section class="jc-card">
        <?= $anHead('Branch comparison', 'All branches · ' . jcE($anRange['label']), 'Active = active at the range end (shared rule, member\'s branch). New signups and revenue = member\'s branch. Check-ins = unique member-days at the branch\'s gates. Compares every branch; the Branch filter only narrows the KPI strip.') ?>
        <div class="jc-table-wrap">
            <table class="jc-table rp-table">
                <thead><tr><th>Branch</th><th class="jc-num">Active members</th><th class="jc-num">New signups</th><th class="jc-num" data-priority="low">Check-ins</th><th class="jc-num">Revenue</th><th class="jc-num" data-priority="low">Revenue share</th></tr></thead>
                <tbody>
                <?php foreach ($br['rows'] as $r): $share = $br['total']['revenue'] > 0 ? 100 * $r['revenue'] / $br['total']['revenue'] : null; ?>
                    <tr<?= $bid && (int)$r['branch_id'] === $bid ? ' class="is-selected"' : '' ?>>
                        <td class="jc-nowrap"><?= jcE($r['branch']) ?></td>
                        <td class="jc-num"><?= number_format($r['active']) ?></td>
                        <td class="jc-num"><?= number_format($r['new']) ?></td>
                        <td class="jc-num" data-priority="low"><?= number_format($r['checkins']) ?></td>
                        <td class="jc-num"><?= jcE(anMoney($r['revenue'])) ?></td>
                        <td class="jc-num" data-priority="low"><?= $share === null ? '<span class="jc-text-muted">—</span>'
                            : '<span class="rp-share"><span class="rp-share-bar" aria-hidden="true"><i style="width:' . number_format($share, 1, '.', '') . '%"></i></span><span class="rp-share-num">' . number_format($share, 1) . '%</span></span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><td>All branches</td><td class="jc-num"><?= number_format($br['total']['active']) ?></td><td class="jc-num"><?= number_format($br['total']['new']) ?></td><td class="jc-num" data-priority="low"><?= number_format($br['total']['checkins']) ?></td><td class="jc-num"><?= jcE(anMoney($br['total']['revenue'])) ?></td><td class="jc-num" data-priority="low">100%</td></tr></tfoot>
            </table>
        </div>
    </section>
    <section class="jc-card">
        <?= $anHead('Revenue & active members by branch', jcE($anRange['label'])) ?>
        <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="anBranchChart" role="img" aria-label="Revenue and active members by branch"></canvas></div></div>
    </section>

<?php elseif ($anTab === 'satisfaction'): /* ═══════════════════════ SATISFACTION (BA) ═══════════════════════ */ ?>
    <?php
    // Shared feedback & sentiment layout (same as PM Feedback Intelligence), branch-locked for BA.
    $FV = ['df' => $df, 'dt' => $dt, 'bid' => $bid, 'periodLabel' => rptDateRangeLabel($df, $dt), 'periodBar' => '',
           'prev' => $anCmp ? ['from' => $anCmp['from'], 'to' => $anCmp['to'], 'label' => $anCmp['label']] : null];
    include __DIR__ . '/feedback_view.php';
    ?>

<?php endif; ?>

    <div hidden data-an-charts data-json="<?= jcE(json_encode($chartData)) ?>"></div>
    </div><!-- /.rp-body -->

</div><!-- /.an-root -->

<script>
(function () {
    // Deep links from other pages still call anGo(qs)
    var PAGE = <?= json_encode($anPage) ?>;
    window.anGo = function (qs) {
        var url = PAGE + '?' + qs;
        if (typeof window.loadContent === 'function') window.loadContent(url, <?= json_encode($AV['title']) ?>);
        else window.location.href = url;
    };
    var root = document.getElementById('anRoot');
    if (!root) return;

    // Live page (data-jc-live): a filter / tab change swaps the parts; charts redraw from the body's data element
    var DATA = {};
    function readData() { var el = root.querySelector('[data-an-charts]'); DATA = el ? JSON.parse(el.getAttribute('data-json') || '{}') : {}; }
    function stackedCfg(series, format) {
        return { type: 'bar', format: format, emptyText: 'Nothing in this range',
            data: { labels: DATA.labels, datasets: (series || []).map(function (s) { return { label: s.label, data: s.data, borderRadius: 0 }; }) },
            options: { scales: { x: { stacked: true }, y: { stacked: true } },
                       plugins: { tooltip: { callbacks: { footer: function (items) {
                           var t = items.reduce(function (a, i) { return a + (i.parsed.y || 0); }, 0);
                           return 'Total: ' + (format === 'money' ? jcFormat.money(t) : t.toLocaleString('en-US'));
                       } } } } } };
    }
    function draw() {
        readData();
        if (typeof Chart === 'undefined') return;
        if (DATA.rev) {
            var series = [{ label: 'Revenue', data: DATA.rev }];
            if (DATA.revCmp) series.push({ label: 'Comparison', data: DATA.labels.map(function (_, i) { return DATA.revCmp[i] !== undefined ? DATA.revCmp[i] : null; }), compare: true });
            jcChart('anRevChart', { type: 'line', labels: DATA.labels, series: series, format: 'money', emptyText: 'No completed payments in this range',
                options: { plugins: { tooltip: { callbacks: { label: function (c) {
                    if (c.datasetIndex === 1) return 'Comparison (' + ((DATA.revCmpLabels || [])[c.dataIndex] || '—') + '): ' + jcFormat.money(c.parsed.y);
                    return 'Revenue: ' + jcFormat.money(c.parsed.y);
                } } } } } });
        }
        if (DATA.plan) jcChart('anPlanChart', stackedCfg(DATA.plan, 'money'));
        if (DATA.method) jcChart('anMethodChart', stackedCfg(DATA.method, 'money'));
        if (DATA.offers && document.getElementById('anOfferChart')) jcChart('anOfferChart', stackedCfg(DATA.offers, 'money'));
        if (DATA.acq) jcChart('anAcqChart', stackedCfg(DATA.acq, 'number'));
        if (DATA.arpm) jcChart('anArpmChart', { type: 'line', labels: DATA.labels, series: [{ label: 'Per active member', data: DATA.arpm, color: 'info' }], format: 'money',
            options: { spanGaps: false, plugins: { tooltip: { callbacks: { afterLabel: function (c) { return 'Active at month end: ' + DATA.arpmActive[c.dataIndex]; } } } } } });
        if (DATA.growth) jcChart('anGrowthChart', { type: 'line', format: 'number',
            data: { labels: DATA.labels, datasets: [
                { type: 'bar', label: 'New', data: DATA.growth.new, jcColor: 'success', order: 2 },
                { type: 'bar', label: 'Ended', data: DATA.growth.expired, jcColor: 'faint', order: 2 },
                { type: 'line', label: 'Net', data: DATA.growth.net, jcColor: 'brand', order: 1 }
            ] },
            options: { scales: { x: { offset: true }, y: { beginAtZero: false } } } });
        if (DATA.planMix) jcChart('anPlanMixChart', { type: 'doughnut', labels: DATA.planMix.map(function (d) { return d.label; }),
            series: [{ label: 'Members', data: DATA.planMix.map(function (d) { return d.value; }) }], format: 'number', centerLabel: 'Active', emptyText: 'No active members at the range end' });
        if (DATA.engBuckets) jcChart('anEngChart', { type: 'bar', labels: DATA.engBuckets.labels,
            series: [{ label: 'Members', data: DATA.engBuckets.data, colors: DATA.engBuckets.data.map(function (_, i) { return i === 0 ? 'faint' : 'brand'; }) }], emptyText: 'No active members at the range end' });
        if (DATA.branches) jcChart('anBranchChart', { type: 'bar', format: 'money',
            data: { labels: DATA.branches.labels, datasets: [
                { label: 'Revenue', data: DATA.branches.revenue, jcColor: 'brand', yAxisID: 'y' },
                { label: 'Active members', data: DATA.branches.active, jcColor: 'info', yAxisID: 'y1', jcFormat: 'number' }
            ] },
            options: { scales: { y1: { position: 'right', beginAtZero: true, border: { display: false }, grid: { display: false }, ticks: { precision: 0, maxTicksLimit: 5 } } },
                       plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + (c.datasetIndex === 0 ? jcFormat.money(c.parsed.y) : c.parsed.y.toLocaleString('en-US')); } } } } } });
    }
    // Chart.js loads on first need — also when a live switch brings the first chart onto the page
    function ensureChart(cb) {
        if (typeof Chart !== 'undefined') { cb(); return; }
        if (!root.querySelector('canvas')) return;
        var s = document.querySelector('script[data-jc-chartjs]');
        if (!s) { s = document.createElement('script'); s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js'; s.setAttribute('data-jc-chartjs', ''); document.head.appendChild(s); }
        s.addEventListener('load', cb);
    }
    root.addEventListener('jc:live', function () {
        // A swapped-in tab can carry its own inline script (BA Satisfaction = includes/feedback_view.php);
        // parsed-and-imported scripts never run, so run them like a normal page load would.
        root.querySelectorAll('[data-jc-part="body"] script').forEach(function (old) {
            var s = document.createElement('script');
            s.text = old.textContent;
            old.parentNode.replaceChild(s, old);
        });
        ensureChart(draw);
    });
    ensureChart(draw);
})();
</script>
