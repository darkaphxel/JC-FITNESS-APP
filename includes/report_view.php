<?php
// ============================================================
// JC Fitness — shared Reports page template
// Rendered by project_manager/reports.php (all branches, Branch dropdown)
// and brand_ambassador/reports.php (branch-locked, + Feedback tab).
// The caller authenticates, then sets $RV and includes this file:
//
//   $RV = [
//     'tabs'          => ['revenue' => ['Revenue', 'fa-peso-sign'], ...],
//     'branch_locked' => bool,   // true: branch comes from 'branch_id' only;
//                                //   no dropdown, GET branch_id ignored
//     'branch_id'     => int,    // locked branch (ignored when unlocked)
//     'title'         => 'Reports',
//     'scope_tag'     => '',     // e.g. "Your branch: Main Branch" (BA)
//   ];
//
// Every widget reads includes/report_functions.php (rpt*), with the branch
// and period resolved here. GET: tab, period, from, to, page, fb (feedback
// list filter: 'negative'), and — only when unlocked — branch_id.
// Tabs: revenue, membership, acquisition ("How did you find us?"),
// attendance, trainers, feedback (BA).
//
// The page is live (data-jc-live, assets/js/jc-ui.js): a period / branch /
// tab / page change fetches this view again and swaps only the data-jc-part
// sections — no reload. Charts redraw from the [data-rp-charts] JSON on
// every swap. Individual payments live on Payments (not repeated here);
// Export to Excel still carries every payment of the period.
// ============================================================

require_once __DIR__ . '/ui.php';

// ── Filters ──────────────────────────────────────────────────────────────────
$RPT_TABS  = $RV['tabs'];
$tab       = array_key_exists($_GET['tab'] ?? '', $RPT_TABS) ? $_GET['tab'] : array_key_first($RPT_TABS);
$locked    = !empty($RV['branch_locked']);
$branch_id = $locked ? (int)$RV['branch_id'] : rptResolveBranch($_GET['branch_id'] ?? 0);
$bid       = $branch_id ?: null;
$period    = rptResolvePeriod($_GET['period'] ?? 'this_month', $_GET['from'] ?? null, $_GET['to'] ?? null);
$df        = $period['from'];
$dt        = $period['to'];
$filterLine = rptFilterLine($bid, $df, $dt);
$branches  = $locked ? [] : rptBranches();
$fbNegative = $tab === 'feedback' && ($_GET['fb'] ?? '') === 'negative';

/** Query string for this page with the current filters (+ overrides). Never carries branch_id when locked. */
function rptQs(array $over = []): string {
    global $tab, $branch_id, $period, $locked, $fbNegative;
    $q = $locked ? ['tab' => $tab, 'period' => $period['key']] : ['tab' => $tab, 'branch_id' => $branch_id, 'period' => $period['key']];
    if ($period['key'] === 'custom') { $q['from'] = $period['from']; $q['to'] = $period['to']; }
    if ($fbNegative) { $q['fb'] = 'negative'; }
    return http_build_query(array_merge($q, $over));
}
function rptMoney($v): string { return '₱' . number_format((float)$v, 2); }
function rptPct($v): string { return $v === null ? '—' : number_format($v, 1) . '%'; }
function rptDate($ymd): string { return $ymd ? date('M j, Y', strtotime($ymd)) : '—'; }
if (!function_exists('e')) { function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }

// ── Data for the active tab only ─────────────────────────────────────────────
$PAGE_SIZE = 25;
$chartData = [];
if ($tab === 'revenue') {
    $rev      = rptRevenueSummary($df, $dt, $bid);
    $byPlan   = rptRevenueByPlan($df, $dt, $bid);
    $byMethod = rptRevenueByMethod($df, $dt, $bid);
    $byBranch = $bid ? [] : rptRevenueByBranch($df, $dt, null);
    $byStatus = $bid ? rptPaymentsByStatus($df, $dt, $bid) : [];
    $offers   = rptSpecialOffers($df, $dt, $bid);   // plans ticked "Special offer" in Settings › Payment plans
    $adjList  = rptAdjustments($df, $dt, $bid);     // discounts / extra charges staff added, with who and why
    $adjReady = rptPayColSql('adjustment_amount') !== '0';
    $ptSales  = rptPtSales($df, $dt, $bid);         // PT packages sold: by package and by trainer
    $chartData['plan'] = array_map(function ($r) { return ['label' => $r['plan_name'], 'value' => (float)$r['total']]; }, $byPlan);
} elseif ($tab === 'membership') {
    $mem      = rptMembershipSummary($df, $dt, $bid);
    $planDist = rptPlanDistribution($df, $dt, $bid);
    $chartData['planDist'] = array_map(function ($r) { return ['label' => $r['plan_name'], 'value' => (int)$r['members']]; }, $planDist);
    $newList  = rptNewMembers($df, $dt, $bid);
    $expList  = rptExpiredMembers($df, $dt, $bid);
} elseif ($tab === 'acquisition') {
    $acq      = rptAcquisition($df, $dt, $bid);
    $acqList  = rptNewMembers($df, $dt, $bid);
    // Chart = the answers only (Not recorded stays in the table, so old members can't dwarf the real answers)
    $chartData['source'] = array_map(function ($s) use ($acq) { return ['label' => $s, 'value' => $acq['by_source'][$s]]; }, $acq['ranked']);
} elseif ($tab === 'attendance') {
    $att      = rptAttendanceSummary($df, $dt, $bid);
    $byDow    = rptCheckinsByDow($df, $dt, $bid);
    $byHour   = rptCheckinsByHour($df, $dt, $bid);
    $hourRange = rptCheckinHourRange();
    $noVisits = rptActiveNoVisits($df, $dt, $bid);
    $chartData['dow']  = $byDow;
    $chartData['hour'] = $byHour;
} elseif ($tab === 'feedback') {
    $fb       = rptFeedbackSummary($df, $dt, $bid);
    $fbTrainers = rptTrainerFeedbackTable($df, $dt, $bid);
    $ml       = rptMlInsights($df, $dt, $bid);
    $fbTotal  = rptFeedbackCount($df, $dt, $bid, $fbNegative);
    $fbPages  = max(1, (int)ceil($fbTotal / $PAGE_SIZE));
    $fbPage   = min($fbPages, max(1, (int)($_GET['page'] ?? 1)));
    $fbRows   = rptFeedbackList($df, $dt, $bid, $fbNegative, $PAGE_SIZE, ($fbPage - 1) * $PAGE_SIZE);
    $chartData['category'] = [];
    foreach ($fb['category_averages'] as $cat => $avg) {
        if ($avg !== null) $chartData['category'][] = ['label' => fiThemeLabel($cat), 'value' => (float)$avg];
    }
} else {
    $ses      = rptSessionSummary($df, $dt, $bid);
    $trainers = rptTrainerTable($df, $dt, $bid);
    $chartData['sessions'] = [
        'labels'    => array_column($trainers, 'trainer_name'),
        'completed' => array_map('intval', array_column($trainers, 'completed')),
        'no_show'   => array_map('intval', array_column($trainers, 'no_show')),
        'cancelled' => array_map('intval', array_column($trainers, 'cancelled')),
        'upcoming'  => array_map(function ($r) { return (int)$r['total'] - (int)$r['completed'] - (int)$r['no_show'] - (int)$r['cancelled']; }, $trainers),
    ];
}

$exportUrl = 'reports_export.php?' . rptQs();
$RPT_DOT = ['is-brand', 'is-info', 'is-success', 'is-warning', 'is-accent', 'is-muted']; // jcChart palette order
/** "Showing … of …" footer + pager for the server-paged feedback list (links keep every filter). */
$rptPager = function (int $total, int $page, int $pages) use ($PAGE_SIZE) {
    if ($pages <= 1) return '';
    $link = function (int $pg, string $label, string $cls, string $aria = '') use ($pages) {
        if ($pg < 1 || $pg > $pages) return '<span class="jc-pg ' . $cls . ' is-disabled" aria-hidden="true">' . $label . '</span>';
        return '<a class="jc-pg ' . $cls . '" href="' . jcE('reports.php?' . rptQs(['page' => $pg])) . '" data-jc-nav' . ($aria ? ' aria-label="' . $aria . '"' : '') . '>' . $label . '</a>';
    };
    $h = $link($page - 1, '<i class="fa-solid fa-chevron-left"></i>', 'jc-pg-prev', 'Previous page');
    foreach (jcPageList($page, $pages) as $pg) {
        if ($pg === '…') { $h .= '<span class="jc-pg-gap">…</span>'; continue; }
        $h .= $pg === $page ? '<span class="jc-pg jc-pg-num is-current" aria-current="page">' . $pg . '</span>' : $link($pg, (string)$pg, 'jc-pg-num', 'Page ' . $pg);
    }
    $h .= '<span class="jc-pager-compact">Page ' . $page . ' of ' . $pages . '</span>' . $link($page + 1, '<i class="fa-solid fa-chevron-right"></i>', 'jc-pg-next', 'Next page');
    $from = ($page - 1) * $PAGE_SIZE + 1; $to = min($total, $page * $PAGE_SIZE);
    return '<div class="rp-print-note">Printed: rows ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . ' (the page shown on screen). Use Export to Excel for every row.</div>'
         . '<div class="jc-table-footer rp-no-print"><div class="jc-table-info">Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . ' · Export has every row</div>'
         . '<div class="jc-table-nav"><nav class="jc-pager" aria-label="Pagination">' . $h . '</nav></div></div>';
};
/** Card header */
$rptHead = function (string $title, string $sub = '', string $actions = '') {
    return '<div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">' . jcE($title) . '</h3>'
         . ($sub !== '' ? '<p class="jc-card-sub">' . $sub . '</p>' : '') . '</div>' . ($actions !== '' ? '<div class="jc-card-actions">' . $actions . '</div>' : '') . '</div>';
};
/** Toolbar for the long client-side lists (search + count; pagination in the footer) */
$rptListBar = function (string $title, int $count, string $noun, string $sub = '', string $tools = '') {
    return '<div class="jc-table-toolbar"><div class="jc-table-heading">' . ($title !== '' ? '<h3 class="jc-table-title">' . jcE($title) . '</h3>' : '')
         . '<span class="jc-table-count" data-jc-count data-noun="' . jcE($noun) . '">' . number_format($count) . ' ' . jcE($count === 1 ? $noun : $noun . 's') . '</span>'
         . ($sub !== '' ? '<span class="jc-table-count">' . $sub . '</span>' : '') . '</div>'
         . '<div class="jc-table-tools rp-no-print">' . $tools . '<label class="jc-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-jc-search placeholder="Search…" aria-label="Search ' . jcE(strtolower($title !== '' ? $title : $noun . 's')) . '" autocomplete="off"><button type="button" class="jc-search-clear" aria-label="Clear search" hidden><i class="fa-solid fa-xmark"></i></button></label></div></div>';
};
/** Share column: a thin bar + the percentage (null → —). */
$rptShare = function ($pct, string $tone = 'is-brand') {
    if ($pct === null) return '<span class="jc-text-muted">—</span>';
    $w = max(0, min(100, (float)$pct));
    return '<span class="rp-share"><span class="rp-share-bar" aria-hidden="true"><i class="' . $tone . '" style="width:' . number_format($w, 1, '.', '') . '%"></i></span><span class="rp-share-num">' . rptPct($pct) . '</span></span>';
};
/** Small breakdown as a ranked bar list (fits a half-width card at any width):
 *  $items [[nameHtml, amount, count, pct, toneClass]], then a total line pinned to the card bottom. */
$rptBars = function (array $items, string $noun, float $totalAmt, int $totalCount) {
    $nouns = function (int $n) use ($noun) { return number_format($n) . ' ' . jcE($n === 1 ? $noun : $noun . 's'); };
    $h = '<div class="rp-bars">';
    foreach ($items as [$name, $amt, $n, $pct, $tone]) {
        $w = $pct === null ? 0 : max(0, min(100, (float)$pct));
        $h .= '<div class="rp-bar-row"><div class="rp-bar-top"><span class="rp-bar-name">' . $name . '</span><span class="rp-bar-val">' . jcE(rptMoney($amt)) . '</span></div>'
            . '<div class="rp-bar-track" aria-hidden="true"><i class="' . $tone . '" style="width:' . number_format($w, 1, '.', '') . '%"></i></div>'
            . '<div class="rp-bar-meta"><span>' . $nouns((int)$n) . '</span><span>' . rptPct($pct) . '</span></div></div>';
    }
    return $h . '</div><div class="rp-bars-total"><span>Total · ' . $nouns($totalCount) . '</span><span>' . jcE(rptMoney($totalAmt)) . '</span></div>';
};
/** In-card switch (pills) between panels of one card: [[panelId, label, count], …] */
$rptSwitch = function (string $label, array $items) {
    $h = '<div class="jc-pills rp-switch rp-no-print" role="tablist" aria-label="' . jcE($label) . '">';
    foreach ($items as $i => [$id, $text, $n]) {
        $h .= '<button type="button" class="jc-pill" role="tab" id="' . jcE($id) . 'Tab" aria-controls="' . jcE($id) . '" aria-selected="' . ($i === 0 ? 'true' : 'false') . '" data-rp-show="' . jcE($id) . '">'
            . jcE($text) . ($n !== null ? ' <span class="jc-tabbar-count">' . number_format($n) . '</span>' : '') . '</button>';
    }
    return $h . '</div>';
};

// Period pills + branch select (PM only). Both keep the other filters; changing either resets the page.
$rptPeriodHref = function ($k) { return 'reports.php?' . rptQs(['period' => $k, 'from' => null, 'to' => null, 'page' => null]); };
$rptCustomHidden = array_filter(['tab' => $tab, 'branch_id' => $locked ? null : ($branch_id ?: null), 'period' => 'custom', 'fb' => $fbNegative ? 'negative' : null]);
$rptBranchSel = '';
if (!$locked) {
    $rptBranchSel = '<label class="jc-sr-only" for="rptBranch">Branch</label><select id="rptBranch" class="jc-select" data-jc-nav-select>'
        . '<option value="' . jcE('reports.php?' . rptQs(['branch_id' => 0, 'page' => null])) . '">All branches</option>';
    foreach ($branches as $b) {
        $rptBranchSel .= '<option value="' . jcE('reports.php?' . rptQs(['branch_id' => (int)$b['branch_id'], 'page' => null])) . '"' . ((int)$b['branch_id'] === $branch_id ? ' selected' : '') . '>' . jcE($b['branch_name']) . '</option>';
    }
    $rptBranchSel .= '</select>';
}
// Payments page for this period (PM's Payments takes the same dates + branch; BA's lists its own branch)
$rptPaymentsUrl = $locked ? 'payments.php' : 'payments.php?' . http_build_query(array_filter(['range' => 'custom', 'date_from' => $df, 'date_to' => $dt, 'branch_id' => $branch_id ?: null]));
?>

<div class="rpt-shared jc-page rp-page" id="rptRoot" data-jc-live="reports" data-jc-url="<?= jcE(jcUrl()) ?>">

    <!-- Print-only header -->
    <div class="rp-print-header" data-jc-part="print">
        <div>
            <div class="rp-print-brand">JC FITNESS</div>
            <div class="rp-print-title"><?= jcE($RPT_TABS[$tab][0]) ?> Report — <?= jcE($filterLine) ?></div>
        </div>
        <div class="rp-print-meta">Generated <?= jcE(date('M j, Y g:i A')) ?></div>
    </div>

    <!-- Title + filter line + actions -->
    <div class="jc-page-head rp-screen-head">
        <div>
            <h2 class="jc-page-title"><?= jcE($RV['title']) ?></h2>
            <p class="jc-page-sub" id="rptFilterLine" data-jc-part="sub"><?= jcE($filterLine) ?></p>
<?php if (!empty($RV['scope_tag'])): ?>
            <span class="jc-badge jc-badge--neutral jc-badge--nodot rp-scope-tag" title="Everything in these reports is limited to your branch."><?= jcE($RV['scope_tag']) ?></span>
<?php endif; ?>
        </div>
        <div class="jc-page-actions rp-no-print">
            <a class="jc-btn jc-btn--secondary" href="<?= jcE($exportUrl) ?>" id="rptExportBtn" data-jc-part="export" title="Download this report as an Excel workbook — overview with charts, one sheet per breakdown, and every row of the lists. Same filters as on screen."><i class="fa-solid fa-file-excel" aria-hidden="true"></i>Export to Excel</a>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="window.print()"><i class="fa-solid fa-print" aria-hidden="true"></i>Print</button>
        </div>
    </div>

    <!-- Filters + sections — the period and branch apply to every section on every tab -->
    <div class="rp-controls rp-no-print">
        <div class="jc-toolbar-row" id="rptFilters" data-jc-part="filters">
            <?= jcPeriodPills(rptPeriodOptions(), $period['key'], $rptPeriodHref,
                    ['from' => $df, 'to' => $dt, 'param_from' => 'from', 'param_to' => 'to', 'action' => 'reports.php', 'hidden' => $rptCustomHidden]) ?>
            <?php if ($rptBranchSel !== ''): ?><div class="jc-toolbar-group"><?= $rptBranchSel ?></div><?php endif; ?>
        </div>
        <nav class="jc-tabbar" aria-label="Report sections" data-jc-part="tabs">
            <?php foreach ($RPT_TABS as $k => [$label, $icon]): ?>
            <?php if ($k === $tab): ?><span class="jc-tabbar-item is-active" aria-current="page"><?= jcE($label) ?></span>
            <?php else: ?><a class="jc-tabbar-item" href="<?= jcE('reports.php?' . rptQs(['tab' => $k, 'page' => null, 'fb' => null])) ?>" data-jc-nav><?= jcE($label) ?></a><?php endif; ?>
            <?php endforeach; ?>
        </nav>
    </div>

    <div class="rp-body" data-jc-part="body" data-rp-tab="<?= jcE($tab) ?>">

    <?php if ($period['invalid']): ?>
    <div class="jc-alert jc-alert--warning rp-no-print"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>The custom dates weren't valid, so the report is showing This Month instead.</div></div>
    <?php endif; ?>

    <?php if (!empty($period['capped']) && $period['key'] !== 'custom'): ?>
    <p class="rp-footnote rp-no-print"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><?= jcE(rptPeriodOptions()[$period['key']] ?? 'This period') ?> runs to <?= jcE(date('M j, Y', strtotime($period['nominal_to']))) ?>, so the report shows data up to today.</span></p>
    <?php endif; ?>

<?php if ($tab === 'revenue'): /* ═══════════════════════ REVENUE ═══════════════════════ */
    $collected = (float)$rev['total_collected']; ?>

    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-peso-sign', 'label' => 'Total collected', 'value' => jcE(rptMoney($collected)), 'variant' => 'success', 'sub' => 'Completed payments']) ?>
        <?= jcStat(['icon' => 'fa-receipt', 'label' => 'Transactions', 'value' => number_format($rev['transactions']), 'variant' => 'info', 'sub' => 'Completed payments']) ?>
        <?= jcStat(['icon' => 'fa-scale-balanced', 'label' => 'Average per transaction', 'value' => jcE(rptMoney($rev['average'])), 'variant' => 'neutral', 'sub' => 'Total ÷ transactions']) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Pending amount', 'value' => jcE(rptMoney($rev['pending_amount'])), 'variant' => $rev['pending_count'] > 0 ? 'warning' : 'neutral', 'sub' => number_format($rev['pending_count']) . ' awaiting verification']) ?>
    </div>

    <section class="jc-card">
        <?= $rptHead('Revenue by plan', 'Completed payments' . ($collected > 0 ? ' · share of ' . jcE(rptMoney($collected)) . ' collected' : '')) ?>
        <?php if ($byPlan): ?>
        <div class="rp-split">
            <div class="rp-split-chart"><div class="jc-chart-body"><div class="jc-chart-box"><canvas id="rptPlanChart" role="img" aria-label="Completed revenue by plan, doughnut chart"></canvas></div></div></div>
            <div class="jc-table-wrap rp-split-table">
                <table class="jc-table rp-table">
                    <thead><tr><th>Plan</th><th class="jc-num" data-priority="low">Transactions</th><th class="jc-num">Amount</th><th class="jc-num">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($byPlan as $i => $r): ?>
                        <tr>
                            <td><span class="jc-dot <?= $RPT_DOT[$i % 6] ?>"></span> <?= jcE($r['plan_name']) ?></td>
                            <td class="jc-num" data-priority="low"><?= number_format($r['transactions']) ?></td>
                            <td class="jc-num jc-nowrap"><?= rptMoney($r['total']) ?></td>
                            <td class="jc-num"><?= $rptShare($collected > 0 ? 100 * $r['total'] / $collected : null, $RPT_DOT[$i % 6]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php /* transactions: the completed-payment count (the fees line repeats payments already on their plan's line) */ ?>
                    <tfoot><tr><td>Total</td><td class="jc-num" data-priority="low"><?= number_format($rev['transactions']) ?></td><td class="jc-num jc-nowrap"><?= rptMoney(array_sum(array_column($byPlan, 'total'))) ?></td><td class="jc-num">100%</td></tr></tfoot>
                </table>
            </div>
        </div>
        <?php else: ?>
        <?= jcEmpty('No completed payments', 'Nothing was collected in this period.', 'fa-chart-pie') ?>
        <?php endif; ?>
    </section>

    <?php if ($adjReady): /* Discounts / extra charges staff added to payments (voucher, late renewal…), with who and why.
             Completed ones are already inside Total collected (the amount is what was paid); Pending ones aren't revenue yet. */
        $adjPending = count(array_filter($adjList, fn($a) => $a['payment_status'] !== 'Completed')); ?>
    <section class="jc-card is-long" id="rptAdjustments">
        <?= $rptHead('Discounts & extra charges', 'Added by staff to payments in this period, with the reason · already included in the amounts above',
                     '') ?>
        <div class="rp-offer-sum">
            <div><span>Discounts given</span><b><?= jcE(rptMoney($rev['discounts'])) ?></b><small><?= number_format($rev['discount_count']) ?> completed payment<?= $rev['discount_count'] === 1 ? '' : 's' ?></small></div>
            <div><span>Extra charges</span><b><?= jcE(rptMoney($rev['extra_charges'])) ?></b><small><?= number_format($rev['extra_count']) ?> completed payment<?= $rev['extra_count'] === 1 ? '' : 's' ?> · e.g. late renewal</small></div>
            <div><span>One-time sign-up fees</span><b><?= jcE(rptMoney($rev['fees'])) ?></b><small>Joining fee &amp; access card · its own line under Revenue by plan</small></div>
        </div>
        <?php if ($adjList): ?>
        <div class="jc-table-card">
            <?= $rptListBar('', count($adjList), 'adjusted payment', $adjPending ? number_format($adjPending) . ' still pending' : '') ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="rptAdjTable" data-empty-title="No adjustments" data-empty-icon="fa-tags">
                    <thead><tr><th>Date</th><th>Member</th><th data-priority="mid">Plan</th><th class="jc-num">Adjustment</th><th>Reason</th><th data-priority="mid">By</th><?php if (!$bid): ?><th data-priority="low">Branch</th><?php endif; ?><th data-priority="low">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($adjList as $a): $amt = (float)$a['adjustment_amount']; ?>
                        <tr>
                            <td class="jc-nowrap" data-sort="<?= jcE($a['payment_date']) ?>"><?= jcE(rptDate($a['payment_date'])) ?></td>
                            <td><div class="jc-cell-text"><div><?= jcE(html_entity_decode((string)$a['member_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?></div><div class="jc-cell-sub"><?= jcE($a['receipt_number']) ?> · paid <?= jcE(rptMoney($a['amount'])) ?></div></div></td>
                            <td data-priority="mid" class="jc-muted"><?= jcE($a['plan_name']) ?></td>
                            <td class="jc-num jc-nowrap" data-sort="<?= $amt ?>"><span class="<?= $amt < 0 ? 'rp-adj-minus' : 'rp-adj-plus' ?>"><?= $amt < 0 ? '−' . jcE(rptMoney(-$amt)) : '+' . jcE(rptMoney($amt)) ?></span></td>
                            <td><?= jcE(html_entity_decode((string)$a['adjustment_reason'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?></td>
                            <td data-priority="mid" class="jc-nowrap"><?= jcE($a['adjusted_by_name'] ?: '—') ?></td>
                            <?php if (!$bid): ?><td data-priority="low" class="jc-muted jc-nowrap"><?= jcE($a['branch_name']) ?></td><?php endif; ?>
                            <td data-priority="low"><?= jcStatusBadge($a['payment_status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php else: ?>
        <?= jcEmpty('No discounts or extra charges', 'No payment in this period has an adjustment.', 'fa-tags') ?>
        <?php endif; ?>
    </section>
    <style>.rp-adj-minus { color: var(--jc-success, #15803d); } .rp-adj-plus { color: var(--jc-warning-text, #b45309); }</style>
    <?php endif; ?>

    <?php if ($ptSales['ready']): /* PT packages sold (Settings › Payment plans › PT packages): which packages, and whose
             trainer the members train with. Already inside Total collected as the "PT packages" line. */
        $pts = $ptSales['summary']; ?>
    <section class="jc-card" id="rptPt">
        <?= $rptHead('Personal training', 'PT packages sold in this period · already included in the amounts above') ?>
        <?php if ($pts['sold'] === 0 && $pts['pending'] === 0): ?>
        <?= jcEmpty('No PT packages sold', 'PT packages sold at the front desk or bought online show up here.', 'fa-dumbbell') ?>
        <?php else: ?>
        <div class="rp-offer-sum">
            <div><span>PT revenue</span><b><?= jcE(rptMoney($pts['total'])) ?></b><small><?= $collected > 0 ? jcE(rptPct(100 * $pts['total'] / $collected)) . ' of ' . jcE(rptMoney($collected)) . ' collected' : 'Nothing collected yet' ?></small></div>
            <div><span>Packages sold</span><b><?= number_format($pts['sold']) ?></b><small><?= $pts['pending'] ? number_format($pts['pending']) . ' more waiting for verification' : 'Completed payments' ?></small></div>
            <div><span>Sessions sold</span><b><?= number_format($pts['sessions']) ?></b><small><?= number_format($pts['used']) ?> used so far</small></div>
        </div>
        <?php if ($ptSales['packages'] || $ptSales['trainers']): ?>
        <div class="jc-grid-2 rp-row">
            <div class="jc-table-wrap">
                <table class="jc-table rp-table">
                    <thead><tr><th>Package</th><th class="jc-num">Sold</th><th class="jc-num">Revenue</th></tr></thead>
                    <tbody>
                    <?php foreach ($ptSales['packages'] as $k): ?>
                        <tr><td><?= jcE($k['sessions_total'] . ' session' . ((int)$k['sessions_total'] === 1 ? '' : 's')) ?></td>
                            <td class="jc-num"><?= number_format($k['sold']) ?></td><td class="jc-num jc-nowrap"><?= rptMoney($k['total']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="jc-table-wrap">
                <table class="jc-table rp-table">
                    <thead><tr><th>Trainer</th><th class="jc-num" data-priority="low">Packages</th><th class="jc-num">Sessions used</th><th class="jc-num">Revenue</th></tr></thead>
                    <tbody>
                    <?php foreach ($ptSales['trainers'] as $tr): ?>
                        <tr><td><?= jcE(html_entity_decode((string)$tr['trainer_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?></td>
                            <td class="jc-num" data-priority="low"><?= number_format($tr['packages']) ?></td>
                            <td class="jc-num jc-nowrap"><?= number_format($tr['used']) ?> / <?= number_format($tr['sessions']) ?></td>
                            <td class="jc-num jc-nowrap"><?= rptMoney($tr['total']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php /* Special offers — only plans ticked "Special offer" in Settings › Payment plans, whatever their name.
             Which offer sold best: sold (completed payments), revenue, share of all offer revenue. */
    $ofRows  = $offers['rows'];
    $ofTotal = (float)array_sum(array_column($ofRows, 'total'));
    $ofSold  = (int)array_sum(array_column($ofRows, 'signups'));
    $ofWait  = (int)array_sum(array_column($ofRows, 'pending'));
    $ofManage = $locked ? '' : '<a class="jc-btn jc-btn--secondary jc-btn--sm rp-no-print" href="settings.php?tab=payments" data-rp-go="Settings"><i class="fa-solid fa-tags" aria-hidden="true"></i>Manage offers</a>';
    $ofState = function (array $o) {
        if ($o['state'] === 'paused') return '<span class="jc-badge jc-badge--neutral jc-badge--nodot">Paused</span>';
        if ($o['state'] === 'ended')  return '<span class="jc-badge jc-badge--neutral jc-badge--nodot">Ended ' . jcE(date('M j', strtotime($o['ends']))) . '</span>';
        return '<span class="jc-badge jc-badge--success">' . ($o['ends'] ? 'Until ' . jcE(date('M j', strtotime($o['ends']))) : 'Running') . '</span>';
    }; ?>
    <section class="jc-card rp-offers" id="rptOffers">
        <?= $rptHead('Special offers', $ofRows
                ? 'Plans ticked as special offers · ' . jcE(rptMoney($ofTotal)) . ($collected > 0 ? ' = ' . jcE(rptPct(100 * $ofTotal / $collected)) . ' of collected' : '')
                : 'Plans ticked as special offers in Settings › Payment plans', $ofManage) ?>
        <?php if (!$offers['ticked']): ?>
        <?= jcEmpty('No special offers yet', $locked ? 'When the Project Manager ticks a plan as a special offer, its sales show up here.'
                                                    : 'Tick “Special offer” on a plan in Settings › Payment plans and its sales show up here.', 'fa-tags') ?>
        <?php elseif (!$ofRows): ?>
        <?= jcEmpty('No special offers in this period', 'None of the special offers was on sale or sold anything in this period.', 'fa-tags') ?>
        <?php else: $ofTop = $ofRows[0]['total'] > 0 ? $ofRows[0] : null; ?>
        <div class="rp-offer-sum">
            <div><span>Revenue from offers</span><b><?= jcE(rptMoney($ofTotal)) ?></b><small><?= $collected > 0 ? jcE(rptPct(100 * $ofTotal / $collected)) . ' of ' . jcE(rptMoney($collected)) . ' collected' : 'Nothing collected yet' ?></small></div>
            <div><span>Sold</span><b><?= number_format($ofSold) ?></b><small><?= $ofWait ? number_format($ofWait) . ' more waiting for verification' : 'Completed payments' ?></small></div>
            <div><span>Best seller</span><b class="rp-offer-top"><?= $ofTop ? '<i class="fa-solid fa-trophy" aria-hidden="true"></i>' . jcE($ofTop['name']) : '—' ?></b><small><?= $ofTop ? number_format($ofTop['signups']) . ' sold · ' . jcE(rptMoney($ofTop['total'])) : 'No sales in this period' ?></small></div>
        </div>
        <div class="jc-table-wrap">
            <table class="jc-table rp-table">
                <thead><tr><th>Offer</th><th data-priority="low">Status</th><th class="jc-num">Sold</th><th class="jc-num" data-priority="low">Waiting</th><th class="jc-num">Revenue</th><th class="jc-num">Share of offers</th></tr></thead>
                <tbody>
                <?php foreach ($ofRows as $i => $o): ?>
                    <tr>
                        <td><div class="jc-cell-text"><div class="jc-cell-name"><span class="jc-dot <?= $RPT_DOT[$i % 6] ?>"></span> <?= jcE($o['name']) ?></div>
                            <div class="jc-cell-sub"><?= jcE(rptMoney($o['price'])) ?> · <?= $o['months'] ?> month<?= $o['months'] === 1 ? '' : 's' ?></div></div></td>
                        <td data-priority="low"><?= $ofState($o) ?></td>
                        <td class="jc-num"><?= number_format($o['signups']) ?></td>
                        <td class="jc-num" data-priority="low"><?= $o['pending'] ? number_format($o['pending']) : '<span class="jc-text-muted">—</span>' ?></td>
                        <td class="jc-num jc-nowrap"><?= rptMoney($o['total']) ?></td>
                        <td class="jc-num"><?= $rptShare($ofTotal > 0 ? 100 * $o['total'] / $ofTotal : null, $RPT_DOT[$i % 6]) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if (count($ofRows) > 1): ?>
                <tfoot><tr><td>Total</td><td data-priority="low"></td><td class="jc-num"><?= number_format($ofSold) ?></td><td class="jc-num" data-priority="low"><?= $ofWait ? number_format($ofWait) : '—' ?></td><td class="jc-num jc-nowrap"><?= rptMoney($ofTotal) ?></td><td class="jc-num">100%</td></tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $rptHead('By payment method', 'Completed payments · share of collected') ?>
            <?php if ($byMethod): ?>
            <?= $rptBars(array_map(function ($r) use ($collected) {
                    return [jcE($r['payment_method'] ?: 'Unknown'), (float)$r['total'], (int)$r['transactions'], $collected > 0 ? 100 * $r['total'] / $collected : null, 'is-brand'];
                }, $byMethod), 'transaction', (float)array_sum(array_column($byMethod, 'total')), (int)array_sum(array_column($byMethod, 'transactions'))) ?>
            <?php else: ?>
            <?= jcEmpty('No completed payments', '', 'fa-credit-card') ?>
            <?php endif; ?>
        </section>

        <?php if (!$bid): ?>
        <section class="jc-card">
            <?= $rptHead('By branch', 'Member\'s branch · share of collected') ?>
            <?php if ($byBranch): ?>
            <?= $rptBars(array_map(function ($r) use ($collected) {
                    return [jcE($r['branch_name']), (float)$r['total'], (int)$r['transactions'], $collected > 0 ? 100 * $r['total'] / $collected : null, 'is-info'];
                }, $byBranch), 'transaction', (float)array_sum(array_column($byBranch, 'total')), (int)array_sum(array_column($byBranch, 'transactions'))) ?>
            <?php else: ?>
            <?= jcEmpty('No completed payments', '', 'fa-building') ?>
            <?php endif; ?>
        </section>
        <?php else: $allPay = (int)array_sum(array_column($byStatus, 'payments')); $statusTone = ['Completed' => 'is-success', 'Pending' => 'is-warning', 'Failed' => 'is-brand']; ?>
        <section class="jc-card">
            <?= $rptHead('By status', 'Every payment dated in the period · share of payments') ?>
            <?php if ($byStatus): ?>
            <?= $rptBars(array_map(function ($r) use ($allPay, $statusTone) {
                    return [jcStatusBadge($r['payment_status']), (float)$r['total'], (int)$r['payments'], $allPay > 0 ? 100 * $r['payments'] / $allPay : null, $statusTone[$r['payment_status']] ?? 'is-muted'];
                }, $byStatus), 'payment', (float)array_sum(array_column($byStatus, 'total')), $allPay) ?>
            <?php else: ?>
            <?= jcEmpty('No payments in this period', '', 'fa-credit-card') ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>

    <p class="rp-footnote rp-no-print"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>Individual payments are listed on <a href="<?= jcE($rptPaymentsUrl) ?>" data-rp-go="Payments">Payments</a>. Export to Excel includes every payment in this period.</span></p>

<?php elseif ($tab === 'membership'): /* ═══════════════════ MEMBERSHIP ═══════════════════ */
    $renewTip = 'Counts completed plan payments made in this period by members who already had an earlier completed plan payment. Nothing in the system flags a payment as a renewal, so this is derived — and can only under-count (for members whose payment history starts after they joined).'; ?>

    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-user-plus', 'label' => 'New members', 'value' => number_format($mem['new_members']), 'variant' => 'success', 'sub' => 'Joined in period']) ?>
        <?= jcStat(['icon' => 'fa-hourglass-half', 'label' => 'Expired during period', 'value' => number_format($mem['expired']), 'variant' => 'neutral', 'sub' => 'End date within period']) ?>
        <?= jcStat(['icon' => 'fa-users', 'label' => 'Active at period end', 'value' => number_format($mem['active_at_end']), 'variant' => 'info',
                    'sub' => 'Active on ' . rptDate($dt),
                    'attrs' => 'title="' . jcE('Start date on or before ' . rptDate($dt) . ' and end date on or after it; status Active or Expired (Expired isn\'t maintained), excluding Pending, Inactive and Terminated') . '"']) ?>
        <?= jcStat(['icon' => 'fa-rotate', 'label' => 'Repeat plan payments', 'value' => number_format($mem['renewals']), 'variant' => 'neutral',
                    'sub' => 'From returning members', 'attrs' => 'title="' . jcE($renewTip) . '"']) ?>
    </div>

    <section class="jc-card">
        <?= $rptHead('Plan distribution', 'Members active on ' . jcE(rptDate($dt))) ?>
        <?php if ($planDist): $pdTotal = array_sum(array_column($planDist, 'members')); ?>
        <div class="rp-split">
            <div class="rp-split-chart"><div class="jc-chart-body"><div class="jc-chart-box"><canvas id="rptPlanDistChart" role="img" aria-label="Active members by plan, doughnut chart"></canvas></div></div></div>
            <div class="jc-table-wrap rp-split-table">
                <table class="jc-table rp-table">
                    <thead><tr><th>Plan</th><th class="jc-num">Members</th><th class="jc-num">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($planDist as $i => $r): ?>
                        <tr>
                            <td><span class="jc-dot <?= $RPT_DOT[$i % 6] ?>"></span> <?= jcE($r['plan_name']) ?></td>
                            <td class="jc-num"><?= number_format($r['members']) ?></td>
                            <td class="jc-num"><?= $rptShare($pdTotal > 0 ? 100 * $r['members'] / $pdTotal : null, $RPT_DOT[$i % 6]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><td>Total</td><td class="jc-num"><?= number_format($pdTotal) ?></td><td class="jc-num">100%</td></tr></tfoot>
                </table>
            </div>
        </div>
        <?php else: ?>
        <?= jcEmpty('No active members', 'No members were active on ' . rptDate($dt) . '.', 'fa-id-card') ?>
        <?php endif; ?>
    </section>

    <?php /* each panel is its own .jc-table-card: jc-ui.js binds a client table to the search box + count of its nearest .jc-table-card */ ?>
    <section class="jc-card is-long" data-rp-switch>
        <?= $rptHead('Members in this period', 'Who joined, and whose membership ended', $rptSwitch('Member list', [['rptPanelNew', 'New', count($newList)], ['rptPanelExp', 'Expired', count($expList)]])) ?>
        <div class="jc-table-card" id="rptPanelNew" role="tabpanel" aria-labelledby="rptPanelNewTab" data-rp-panel>
            <?= $rptListBar('', count($newList), 'new member', 'joined in the period') ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="rptNewTable" data-empty-title="No new members" data-empty-text="Nobody joined in this period." data-empty-icon="fa-user-plus">
                    <thead><tr><th>Name</th><th data-priority="low">Branch</th><th data-priority="mid">Plan</th><th>Joined</th><th data-priority="mid">Registered via</th></tr></thead>
                    <tbody>
                    <?php foreach ($newList as $r): ?>
                        <tr>
                            <td><?= jcE($r['member_name']) ?></td>
                            <td data-priority="low" class="jc-muted jc-nowrap"><?= jcE($r['branch_name']) ?></td>
                            <td data-priority="mid" class="jc-muted"><?= jcE($r['plan_name']) ?></td>
                            <td class="jc-nowrap" data-sort="<?= jcE($r['join_date']) ?>"><?= jcE(rptDate($r['join_date'])) ?></td>
                            <td data-priority="mid" class="jc-muted"><?= jcE(['online' => 'Online', 'walk-in' => 'Walk-in', 'ambassador' => 'Club Admin'][strtolower((string)$r['registered_from'])] ?? ucfirst((string)$r['registered_from'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="jc-table-card" id="rptPanelExp" role="tabpanel" aria-labelledby="rptPanelExpTab" data-rp-panel hidden>
            <?= $rptListBar('', count($expList), 'expired membership', 'end date in the period') ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="rptExpTable" data-empty-title="No memberships ended" data-empty-text="No membership ended in this period." data-empty-icon="fa-hourglass-half">
                    <thead><tr><th>Name</th><th data-priority="low">Branch</th><th data-priority="mid">Plan</th><th>End date</th></tr></thead>
                    <tbody>
                    <?php foreach ($expList as $r): ?>
                        <tr>
                            <td><?= jcE($r['member_name']) ?></td>
                            <td data-priority="low" class="jc-muted jc-nowrap"><?= jcE($r['branch_name']) ?></td>
                            <td data-priority="mid" class="jc-muted"><?= jcE($r['plan_name']) ?></td>
                            <td class="jc-nowrap" data-sort="<?= jcE($r['end_date']) ?>"><?= jcE(rptDate($r['end_date'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

<?php elseif ($tab === 'acquisition'): /* ═══════════════════ ACQUISITION ═══════════════════ */
    $acqNone  = $acq['by_source'][JC_ACQUISITION_NONE];
    $acqShare = function (int $n) use ($acq) { return $acq['recorded'] > 0 ? 100 * $n / $acq['recorded'] : null; };
    $acqCell  = function (int $n) { return $n > 0 ? number_format($n) : '<span class="jc-text-muted">0</span>'; };
    $acqNote  = 'Share = of members who answered. Not recorded = no answer on file (members who joined before the question was required).';
    /** Month or branch × answer pivot (rows: [label, counts, total]). */
    $acqPivot = function (string $first, array $rows) use ($acq, $acqCell) {
        $h = '<div class="jc-table-wrap"><table class="jc-table rp-table rp-pivot"><thead><tr><th>' . jcE($first) . '</th>';
        foreach ($acq['sources'] as $s) { $h .= '<th class="jc-num">' . jcE($s) . '</th>'; }
        $h .= '<th class="jc-num">Total</th></tr></thead><tbody>';
        foreach ($rows as [$label, $counts, $total]) {
            $h .= '<tr><td class="jc-nowrap">' . jcE($label) . '</td>';
            foreach ($acq['sources'] as $s) { $h .= '<td class="jc-num">' . $acqCell($counts[$s]) . '</td>'; }
            $h .= '<td class="jc-num"><strong>' . number_format($total) . '</strong></td></tr>';
        }
        $h .= '</tbody><tfoot><tr><td>Total</td>';
        foreach ($acq['sources'] as $s) { $h .= '<td class="jc-num">' . number_format($acq['by_source'][$s]) . '</td>'; }
        return $h . '<td class="jc-num">' . number_format($acq['total']) . '</td></tr></tfoot></table></div>';
    }; ?>

    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-user-plus', 'label' => 'New members', 'value' => number_format($acq['total']), 'variant' => 'success', 'sub' => 'Joined in period']) ?>
        <?= jcStat(['icon' => 'fa-trophy', 'label' => 'Top source', 'value' => $acq['top'] ? jcE($acq['top']) : '—', 'variant' => 'info',
                    'sub' => $acq['top'] ? number_format($acq['by_source'][$acq['top']]) . ' members · ' . rptPct($acqShare($acq['by_source'][$acq['top']])) . ' of answers' : 'No answers in this period']) ?>
        <?= jcStat(['icon' => 'fa-hashtag', 'label' => 'Social media', 'value' => number_format($acq['social']), 'variant' => 'neutral',
                    'sub' => ($acq['recorded'] > 0 ? rptPct($acqShare($acq['social'])) . ' of answers · ' : '') . 'FB, TikTok, IG']) ?>
        <?= jcStat(['icon' => 'fa-clipboard-check', 'label' => 'Answered', 'value' => rptPct($acq['total'] > 0 ? 100 * $acq['recorded'] / $acq['total'] : null), 'variant' => 'neutral',
                    'sub' => number_format($acq['recorded']) . ' of ' . number_format($acq['total']) . ' · ' . number_format($acqNone) . ' not recorded',
                    'attrs' => 'title="' . jcE($acqNote) . '"']) ?>
    </div>

    <section class="jc-card">
        <?= $rptHead('How new members found us', 'Answers to "How did you find us?" · members who joined in the period') ?>
        <?php if ($acq['total'] > 0): ?>
        <div class="rp-split rp-split--wide">
            <div class="rp-split-chart"><div class="jc-chart-body"><div class="jc-chart-box rp-chart-md"><canvas id="rptSourceChart" role="img" aria-label="New members by how they found us, bar chart"></canvas></div></div></div>
            <div class="jc-table-wrap rp-split-table">
                <table class="jc-table rp-table">
                    <thead><tr><th>Source</th><th class="jc-num">Members</th><th class="jc-num">Share of answers</th></tr></thead>
                    <tbody>
                    <?php foreach ($acq['ranked'] as $s): $n = $acq['by_source'][$s]; ?>
                        <tr>
                            <td><?= jcE($s) ?>
                                <?php if ($s === JC_ACQUISITION_OTHER && $acq['other_answers']): $oa = $acq['other_answers']; ?>
                                <div class="jc-help"><?= jcE(implode(' · ', array_map(function ($a) { return $a['answer'] . ' (' . $a['members'] . ')'; }, array_slice($oa, 0, 3)))) ?><?= count($oa) > 3 ? ' · +' . (count($oa) - 3) . ' more in the export' : '' ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="jc-num"><?= $acqCell($n) ?></td>
                            <td class="jc-num"><?= $rptShare($acqShare($n)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($acqNone > 0): ?>
                        <tr><td class="jc-muted"><?= jcE(JC_ACQUISITION_NONE) ?></td><td class="jc-num jc-muted"><?= number_format($acqNone) ?></td><td class="jc-num jc-muted">—</td></tr>
                    <?php endif; ?>
                    </tbody>
                    <tfoot><tr><td>Total</td><td class="jc-num"><?= number_format($acq['total']) ?></td><td></td></tr></tfoot>
                </table>
            </div>
        </div>
        <p class="jc-help rp-card-note"><?= jcE($acqNote) ?></p>
        <?php else: ?>
        <?= jcEmpty('No new members', 'Nobody joined in this period.', 'fa-bullhorn') ?>
        <?php endif; ?>
    </section>

    <?php if ($acq['total'] > 0): ?>
    <section class="jc-card jc-table-card" data-rp-switch>
        <?php $monthRows = array_map(function ($ym, $r) use ($acq) { return [$acq['months'][$ym], $r['counts'], $r['total']]; }, array_keys($acq['by_month']), $acq['by_month']); ?>
        <?php if (!$bid): ?>
        <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Answers by month and branch</h3><p class="jc-card-sub">New members by answer · join month, or the member's branch</p></div>
            <div class="jc-card-actions"><?= $rptSwitch('Break down by', [['rptPivotMonth', 'By month', null], ['rptPivotBranch', 'By branch', null]]) ?></div></div>
        <div id="rptPivotMonth" role="tabpanel" aria-labelledby="rptPivotMonthTab" data-rp-panel><?= $acqPivot('Month', $monthRows) ?></div>
        <div id="rptPivotBranch" role="tabpanel" aria-labelledby="rptPivotBranchTab" data-rp-panel hidden><?= $acqPivot('Branch', array_map(function ($r) { return [$r['branch_name'], $r['counts'], $r['total']]; }, $acq['by_branch'])) ?></div>
        <?php else: ?>
        <?= $rptHead('Answers by month', 'New members per month (join date) by answer') ?>
        <?= $acqPivot('Month', $monthRows) ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="jc-card jc-table-card is-long">
        <?php
        $srcFilter = '<select class="jc-select" data-jc-filter="source" aria-label="How they found us"><option value="">All answers</option>';
        foreach ($acq['sources'] as $s) { $srcFilter .= '<option value="' . jcE($s) . '">' . jcE($s) . '</option>'; }
        $srcFilter .= '</select>';
        ?>
        <?= $rptListBar('New members and how they found us', count($acqList), 'member', '', $srcFilter) ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="rptAcqTable" data-empty-title="No new members" data-empty-text="Nobody matches — or nobody joined in this period." data-empty-icon="fa-user-plus">
                <thead><tr><th>Name</th><th data-priority="low">Branch</th><th>Joined</th><th data-priority="mid">Registered via</th><th>How they found us</th></tr></thead>
                <tbody>
                <?php foreach ($acqList as $r): $bucket = jcAcquisitionBucket($r['referral_source']); ?>
                    <tr data-source="<?= jcE($bucket) ?>">
                        <td><?= jcE($r['member_name']) ?></td>
                        <td data-priority="low" class="jc-muted jc-nowrap"><?= jcE($r['branch_name']) ?></td>
                        <td class="jc-nowrap" data-sort="<?= jcE($r['join_date']) ?>"><?= jcE(rptDate($r['join_date'])) ?></td>
                        <td data-priority="mid" class="jc-muted"><?= jcE(['online' => 'Online', 'walk-in' => 'Walk-in', 'ambassador' => 'Club Admin'][strtolower((string)$r['registered_from'])] ?? ucfirst((string)$r['registered_from'])) ?></td>
                        <td<?= $bucket === JC_ACQUISITION_NONE ? ' class="jc-muted"' : '' ?>><?= jcE(jcAcquisitionLabel($r['referral_source'], $r['referral_source_other'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php elseif ($tab === 'attendance'): /* ═══════════════════ ATTENDANCE ═══════════════════ */ ?>

    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Total check-ins', 'value' => number_format($att['checkins']), 'variant' => 'info', 'sub' => 'Member-days with a granted entry']) ?>
        <?= jcStat(['icon' => 'fa-users', 'label' => 'Unique members', 'value' => number_format($att['unique_members']), 'variant' => 'success', 'sub' => 'Checked in at least once']) ?>
        <?= jcStat(['icon' => 'fa-chart-line', 'label' => 'Avg visits per active member', 'value' => $att['avg_visits'] === null ? '—' : number_format($att['avg_visits'], 2), 'variant' => 'neutral', 'sub' => 'Check-ins ÷ ' . number_format($att['active_members']) . ' active at period end']) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Peak hour', 'value' => $att['peak_hour'] === null ? '—' : jcE(date('g A', mktime($att['peak_hour'], 0))), 'variant' => 'neutral', 'sub' => $att['peak_hour'] === null ? 'No check-ins' : number_format($att['peak_hour_n']) . ' check-ins started this hour']) ?>
    </div>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $rptHead('Check-ins by day of week', 'Mon – Sun · busiest day highlighted') ?>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="rptDowChart" role="img" aria-label="Check-ins by day of week, bar chart"></canvas></div></div>
        </section>
        <section class="jc-card">
            <?= $rptHead('Check-ins by hour', jcE(date('g A', mktime($hourRange[0], 0))) . ' – ' . jcE(date('g A', mktime($hourRange[1], 0))) . ' · hour of first entry') ?>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="rptHourChart" role="img" aria-label="Check-ins by hour, bar chart"></canvas></div></div>
        </section>
    </div>

    <section class="jc-card jc-table-card is-long">
        <?= $rptListBar('Active members with no visits', count($noVisits), 'member', 'of ' . number_format($att['active_members']) . ' active at period end') ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="rptNoVisitTable" data-empty-icon="fa-circle-check"
                   data-empty-title="<?= $att['active_members'] > 0 ? 'Every active member visited' : 'No members active at period end' ?>" data-empty-text="<?= $att['active_members'] > 0 ? 'Each active member checked in at least once.' : '' ?>">
                <thead><tr><th>Name</th><th data-priority="low">Branch</th><th data-priority="mid">Plan</th><th>Last visit</th></tr></thead>
                <tbody>
                <?php foreach ($noVisits as $r): ?>
                    <tr>
                        <td><?= jcE($r['member_name']) ?></td>
                        <td data-priority="low" class="jc-muted jc-nowrap"><?= jcE($r['branch_name']) ?></td>
                        <td data-priority="mid" class="jc-muted"><?= jcE($r['plan_name']) ?></td>
                        <td class="jc-nowrap" data-sort="<?= jcE($r['last_visit'] ?? '') ?>"><?= $r['last_visit'] ? jcE(rptDate($r['last_visit'])) : '<span class="jc-badge jc-badge--neutral jc-badge--nodot">Never</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php elseif ($tab === 'feedback'): /* ═══════════════════ FEEDBACK (BA) ═══════════════════ */ ?>

    <div class="jc-stat-grid jc-stat-grid--5">
        <?= jcStat(['icon' => 'fa-star', 'label' => 'Avg gym rating', 'value' => $fb['avg_gym_rating'] === null ? '—' : number_format((float)$fb['avg_gym_rating'], 2) . ' <small>/ 5</small>', 'variant' => 'warning', 'sub' => number_format($fb['gym_responses']) . ' gym response' . ($fb['gym_responses'] === 1 ? '' : 's')]) ?>
        <?= jcStat(['icon' => 'fa-dumbbell', 'label' => 'Avg session rating', 'value' => $fb['avg_session_rating'] === null ? '—' : number_format((float)$fb['avg_session_rating'], 2) . ' <small>/ 5</small>', 'variant' => 'warning', 'sub' => number_format($fb['trainer_responses']) . ' trainer rating' . ($fb['trainer_responses'] === 1 ? '' : 's')]) ?>
        <?= jcStat(['icon' => 'fa-comment-dots', 'label' => 'Responses', 'value' => number_format($fb['responses']), 'variant' => 'info', 'sub' => 'Gym + trainer, hidden excluded']) ?>
        <?= jcStat(['icon' => 'fa-face-smile', 'label' => 'Positive', 'value' => rptPct($fb['sentiment_pct']['Positive']), 'variant' => 'success', 'sub' => 'of ' . number_format($fb['scored']) . ' scored responses']) ?>
        <?= jcStat(['icon' => 'fa-face-frown', 'label' => 'Negative', 'value' => rptPct($fb['sentiment_pct']['Negative']), 'variant' => 'brand', 'sub' => 'of ' . number_format($fb['scored']) . ' scored responses']) ?>
    </div>

    <div class="jc-grid-2 rp-row">
        <section class="jc-card">
            <?= $rptHead('Sentiment split', 'Over scored responses only · all feedback, then by source') ?>
            <div class="jc-card-body">
                <?php if ($fb['responses'] === 0): ?>
                <?= jcEmpty('No feedback in this period', '', 'fa-comment-dots') ?>
                <?php elseif ($fb['scored'] === 0): ?>
                <?= jcEmpty('Sentiment scoring pending', '', 'fa-hourglass-half') ?>
                <?php else:
                    $SENT = ['Positive' => 'is-success', 'Neutral' => 'is-neutral', 'Negative' => 'is-brand'];
                    $sentRows = [['All feedback', $fb['sentiment_pct'], $fb['sentiment_counts'], (int)$fb['scored']]];
                    foreach ([['Gym', $ml['gym']], ['Trainer sessions', $ml['trainer']]] as [$lbl, $agg]) {
                        $sentRows[] = [$lbl, $agg['sentiment_pct'], $agg['sentiment_counts'], (int)array_sum($agg['sentiment_counts'])];
                    } ?>
                <div class="rp-sent">
                    <?php foreach ($sentRows as $i => [$lbl, $pct, $cnt, $n]): ?>
                    <div class="rp-sent-row<?= $i === 0 ? ' is-total' : '' ?>">
                        <div class="rp-sent-head"><span class="rp-sent-label"><?= jcE($lbl) ?></span>
                            <span class="rp-sent-meta"><?= $n > 0 ? '<b>' . rptPct($pct['Positive']) . '</b> positive · <b>' . rptPct($pct['Negative']) . '</b> negative · ' . number_format($n) . ' scored' : 'No scored feedback' ?></span></div>
                        <?php if ($n > 0): ?>
                        <div class="jc-hbar" role="img" aria-label="<?= jcE($lbl . ': Positive ' . $pct['Positive'] . '%, Neutral ' . $pct['Neutral'] . '%, Negative ' . $pct['Negative'] . '%') ?>">
                            <?php foreach ($SENT as $k => $c): if ((int)$cnt[$k] > 0): ?>
                            <span class="<?= $c ?>" style="width:<?= (float)$pct[$k] ?>%" title="<?= jcE($k . ': ' . number_format($cnt[$k]) . ' (' . rptPct($pct[$k]) . ')') ?>"></span>
                            <?php endif; endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <div class="jc-legend jc-legend--static rp-legend">
                        <?php foreach ($SENT as $k => $c): ?>
                        <span class="jc-legend-item"><span class="jc-dot <?= $c ?>"></span><?= $k ?> <b><?= rptPct($fb['sentiment_pct'][$k]) ?></b> <span class="jc-text-muted">(<?= number_format($fb['sentiment_counts'][$k]) ?>)</span></span>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($fb['scored'] < $fb['responses']): ?>
                    <p class="jc-help"><?= number_format($fb['responses'] - $fb['scored']) ?> response(s) not scored yet</p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <section class="jc-card">
            <?= $rptHead('Gym sentiment by category', 'Average category rating (1–5)') ?>
            <?php if ($chartData['category']): ?>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="rptCategoryChart" role="img" aria-label="Average gym rating by category, bar chart"></canvas></div></div>
            <?php else: ?>
            <?= jcEmpty('No gym feedback in this period', '', 'fa-comment-dots') ?>
            <?php endif; ?>
        </section>
    </div>

    <section class="jc-card jc-table-card">
        <?= $rptListBar('Per-trainer feedback', count($fbTrainers), 'trainer', 'Session ratings given in the period · % over scored ratings') ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="rptFbTrainerTable" data-empty-title="No trainers in this branch" data-empty-icon="fa-dumbbell">
                <thead><tr><th>Trainer</th><th class="jc-num">Ratings</th><th class="jc-num">Avg rating</th><th class="jc-num">Positive</th><th class="jc-num">Negative</th></tr></thead>
                <tbody>
                <?php foreach ($fbTrainers as $r): $sc = (int)$r['scored']; ?>
                    <tr>
                        <td><?= jcE($r['trainer_name']) ?><?= (int)$r['is_active'] ? '' : ' <span class="jc-badge jc-badge--neutral jc-badge--nodot">Inactive</span>' ?></td>
                        <td class="jc-num"><?= number_format($r['ratings']) ?></td>
                        <td class="jc-num"><?= $r['avg_rating'] === null ? '<span class="jc-text-muted">—</span>' : number_format((float)$r['avg_rating'], 2) ?></td>
                        <td class="jc-num"><?= rptPct($sc > 0 ? 100 * $r['pos'] / $sc : null) ?></td>
                        <td class="jc-num"><?= rptPct($sc > 0 ? 100 * $r['neg'] / $sc : null) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($fbTrainers): ?>
                <tfoot><tr><td>Total</td><td class="jc-num"><?= number_format(array_sum(array_column($fbTrainers, 'ratings'))) ?></td><td class="jc-num"><?= $fb['avg_session_rating'] === null ? '—' : number_format((float)$fb['avg_session_rating'], 2) ?></td><td></td><td></td></tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

    <section class="jc-card">
        <?= $rptHead('Feedback insights', 'Sentiment &amp; mood · compared with ' . jcE(rptDateRangeLabel($ml['previous_period'][0], $ml['previous_period'][1]))) ?>
        <div class="jc-table-wrap">
            <table class="jc-table rp-table">
                <thead><tr><th>Feedback</th><th class="jc-num">Responses</th><th class="jc-num">Avg rating</th><th class="jc-num">Positive</th><th class="jc-num">Negative</th></tr></thead>
                <tbody>
                <?php foreach ([['Gym', $ml['gym']], ['Trainer sessions', $ml['trainer']]] as [$lbl, $agg]): ?>
                    <tr>
                        <td><?= jcE($lbl) ?></td>
                        <td class="jc-num"><?= number_format($agg['volume']) ?></td>
                        <td class="jc-num"><?= $agg['avg_rating'] === null ? '—' : number_format((float)$agg['avg_rating'], 2) ?></td>
                        <td class="jc-num"><?= rptPct($agg['sentiment_pct']['Positive']) ?></td>
                        <td class="jc-num"><?= rptPct($agg['sentiment_pct']['Negative']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="jc-card-body jc-stack rp-prose">
            <p><strong>Gym:</strong> <?= jcE($ml['gym_text']) ?></p>
            <p><strong>Trainers:</strong> <?= jcE($ml['trainer_text']) ?></p>
            <p><strong>Most common mood:</strong>
                <?php if ($ml['mood']): ?>
                "<?= jcE($ml['mood']['label']) ?>" — about <?= (int)$ml['mood']['share'] ?>% of the <?= number_format($ml['mood']['detected']) ?> response(s) where a mood could be detected. The mood detector reads English only, so treat this as a hint.
                <?php else: ?>
                not enough English-language feedback this period to detect a dominant mood.
                <?php endif; ?>
            </p>
            <?php if ($ml['actions']): ?>
            <div><strong>Suggested actions:</strong>
                <ul class="jc-list"><?php foreach ($ml['actions'] as $a): ?><li><?= jcE($a) ?></li><?php endforeach; ?></ul>
            </div>
            <?php endif; ?>
            <?php if ($ml['pending'] > 0): ?>
            <p class="jc-help"><?= number_format($ml['pending']) ?> response(s) in this period are still being scored — percentages may shift slightly.</p>
            <?php endif; ?>
        </div>
        <?php if ($ml['themes']): ?>
        <div class="jc-table-wrap">
            <table class="jc-table rp-table">
                <thead><tr><th>What members keep mentioning</th><th>Area</th><th class="jc-num">Times mentioned</th><th class="jc-num">Members</th><th data-priority="low">Where</th></tr></thead>
                <tbody>
                <?php foreach ($ml['themes'] as $t): ?>
                    <tr>
                        <td><span class="jc-badge jc-badge--<?= $t['type'] === 'Praised' ? 'success' : 'danger' ?>"><?= jcE($t['type']) ?></span></td>
                        <td><?= jcE($t['label']) ?></td>
                        <td class="jc-num"><?= number_format($t['count']) ?></td>
                        <td class="jc-num"><?= number_format($t['members']) ?></td>
                        <td data-priority="low" class="jc-muted"><?= jcE($t['where']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="jc-card jc-table-card is-long">
        <div class="jc-table-toolbar">
            <div class="jc-table-heading"><h3 class="jc-table-title">Feedback</h3>
                <span class="jc-table-count" id="rptFeedbackCount"><?= number_format($fbTotal) ?> <?= $fbNegative ? 'negative ' : '' ?>response<?= $fbTotal === 1 ? '' : 's' ?> in period</span></div>
            <div class="jc-table-tools rp-no-print">
                <nav class="jc-pills" aria-label="Show">
                    <a class="jc-pill" href="<?= jcE('reports.php?' . rptQs(['fb' => null, 'page' => null])) ?>" data-jc-nav aria-pressed="<?= $fbNegative ? 'false' : 'true' ?>">All</a>
                    <a class="jc-pill" href="<?= jcE('reports.php?' . rptQs(['fb' => 'negative', 'page' => null])) ?>" data-jc-nav aria-pressed="<?= $fbNegative ? 'true' : 'false' ?>">Negative only</a>
                </nav>
            </div>
        </div>
        <div class="jc-table-wrap">
            <table class="jc-table" id="rptFeedbackTable">
                <thead><tr><th>Date</th><th>Source</th><th data-priority="low">Trainer</th><th class="jc-num">Rating</th><th>Sentiment</th><th>Comment</th></tr></thead>
                <tbody>
                <?php if (!$fbRows): echo jcEmptyRow(6, $fbNegative ? 'No negative feedback in this period' : 'No feedback in this period', '', 'fa-comment-dots');
                else: foreach ($fbRows as $r): $sl = $r['sentiment_label']; ?>
                    <tr>
                        <td class="jc-nowrap"><?= jcE(rptDate(substr($r['submitted_at'], 0, 10))) ?></td>
                        <td class="jc-nowrap"><?= $r['source'] === 'gym' ? 'Gym' : 'Trainer' ?></td>
                        <td data-priority="low" class="jc-muted jc-nowrap"><?= $r['trainer_name'] ? jcE($r['trainer_name']) : '—' ?></td>
                        <td class="jc-num jc-nowrap"><?= jcStars((int)$r['rating'], 5, false) ?></td>
                        <td><?= $sl ? jcStatusBadge($sl) : '<span class="jc-text-muted">Pending</span>' ?></td>
                        <td class="rp-comment"><?= trim((string)$r['feedback']) !== '' ? jcE($r['feedback']) : '<span class="jc-text-muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= $rptPager($fbTotal, $fbPage, $fbPages) ?>
    </section>

<?php else: /* ═══════════════════ TRAINERS & SESSIONS ═══════════════════ */ ?>

    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-calendar-check', 'label' => 'Total sessions', 'value' => number_format($ses['total']), 'variant' => 'info', 'sub' => number_format($ses['resolved']) . ' resolved · ' . number_format($ses['unresolved']) . ' upcoming']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Completion rate', 'value' => rptPct($ses['completion_rate']), 'variant' => 'success', 'sub' => number_format($ses['completed']) . ' completed']) ?>
        <?= jcStat(['icon' => 'fa-user-xmark', 'label' => 'No-show rate', 'value' => rptPct($ses['no_show_rate']), 'variant' => 'neutral', 'sub' => number_format($ses['no_show']) . ' no-shows']) ?>
        <?= jcStat(['icon' => 'fa-ban', 'label' => 'Cancellation rate', 'value' => rptPct($ses['cancel_rate']), 'variant' => 'neutral', 'sub' => number_format($ses['cancelled']) . ' cancelled']) ?>
    </div>

    <?php if ($trainers && $ses['total'] > 0): ?>
    <section class="jc-card">
        <?= $rptHead('Sessions by trainer', 'Outcome of each trainer\'s sessions dated in the period') ?>
        <div class="jc-chart-body"><div class="jc-chart-box" style="height:<?= max(220, 48 + 30 * count($trainers)) ?>px"><canvas id="rptSessionsChart" role="img" aria-label="Sessions by trainer and outcome, stacked bar chart"></canvas></div></div>
    </section>
    <?php endif; ?>

    <section class="jc-card jc-table-card is-long">
        <?= $rptListBar('Per-trainer summary', count($trainers), 'trainer') ?>
        <div class="jc-table-wrap">
            <table class="jc-table" data-jc-table id="rptTrainerTable" data-empty-title="No trainers in this branch" data-empty-icon="fa-dumbbell">
                <thead><tr>
                    <th>Trainer</th><th class="jc-num" data-priority="mid" title="Assigned members who are active at the period end">Assigned</th>
                    <th class="jc-num" title="Scheduled or confirmed sessions dated in the period that aren't resolved yet">Scheduled</th><th class="jc-num">Completed</th><th class="jc-num" data-priority="low">No-show</th><th class="jc-num" data-priority="low">Cancelled</th>
                    <th class="jc-num" title="Completed ÷ resolved (completed + no-show + cancelled)">Completion</th><th class="jc-num" title="Average of the session ratings given in the period (number of ratings)">Avg rating</th>
                </tr></thead>
                <tbody>
                <?php foreach ($trainers as $r): $resolved = (int)$r['completed'] + (int)$r['no_show'] + (int)$r['cancelled']; ?>
                    <tr>
                        <td><div class="jc-cell-text"><div class="jc-cell-name jc-nowrap"><?= jcE($r['trainer_name']) ?><?= (int)$r['is_active'] ? '' : ' <span class="jc-badge jc-badge--neutral jc-badge--nodot">Inactive</span>' ?></div>
                            <?php if (!$bid): ?><div class="jc-cell-sub jc-nowrap"><?= jcE($r['branch_name']) ?></div><?php endif; ?></div></td>
                        <td class="jc-num" data-priority="mid"><?= number_format($r['assigned_members']) ?></td>
                        <td class="jc-num"><?= number_format($r['scheduled']) ?></td>
                        <td class="jc-num"><?= number_format($r['completed']) ?></td>
                        <td class="jc-num" data-priority="low"><?= number_format($r['no_show']) ?></td>
                        <td class="jc-num" data-priority="low"><?= number_format($r['cancelled']) ?></td>
                        <td class="jc-num" data-sort="<?= $resolved > 0 ? 100 * $r['completed'] / $resolved : -1 ?>"><?= rptPct($resolved > 0 ? 100 * $r['completed'] / $resolved : null) ?></td>
                        <td class="jc-num jc-nowrap" data-sort="<?= $r['avg_rating'] === null ? -1 : (float)$r['avg_rating'] ?>"><?= $r['avg_rating'] === null ? '<span class="jc-text-muted">—</span>' : number_format((float)$r['avg_rating'], 2) . ' <span class="jc-text-muted">(' . number_format($r['ratings']) . ')</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($trainers): ?>
                <tfoot><tr>
                    <td>Total</td>
                    <td class="jc-num" data-priority="mid"><?= number_format(array_sum(array_column($trainers, 'assigned_members'))) ?></td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($trainers, 'scheduled'))) ?></td>
                    <td class="jc-num"><?= number_format(array_sum(array_column($trainers, 'completed'))) ?></td>
                    <td class="jc-num" data-priority="low"><?= number_format(array_sum(array_column($trainers, 'no_show'))) ?></td>
                    <td class="jc-num" data-priority="low"><?= number_format(array_sum(array_column($trainers, 'cancelled'))) ?></td>
                    <td class="jc-num"><?= rptPct($ses['completion_rate']) ?></td>
                    <td></td>
                </tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
        <p class="jc-help rp-card-note rp-card-note--foot">Completion = completed ÷ resolved (completed + no-show + cancelled) · Avg rating = session ratings given in the period, with how many in brackets<?= $bid ? '' : ' · trainer\'s branch under each name' ?>.</p>
    </section>

<?php endif; ?>

    <div hidden data-rp-charts data-json="<?= jcE(json_encode($chartData)) ?>"></div>
    </div><!-- /.rp-body -->

</div><!-- /.rpt-shared -->

<script>
(function () {
    // Deep links from other pages still call rptGo(qs)
    window.rptGo = function (qs) {
        var url = 'reports.php?' + qs;
        if (typeof window.loadContent === 'function') window.loadContent(url, 'Reports');
        else window.location.href = url;
    };
    var root = document.getElementById('rptRoot');
    if (!root) return;

    // Charts read the body's data element, so they redraw after every live swap (period / branch / tab)
    function draw() {
        var el = root.querySelector('[data-rp-charts]'); if (!el || typeof Chart === 'undefined') return;
        var DATA = JSON.parse(el.getAttribute('data-json') || '{}');
        if (DATA.plan && document.getElementById('rptPlanChart')) jcChart('rptPlanChart', { type: 'doughnut', labels: DATA.plan.map(function (d) { return d.label; }),
            series: [{ label: 'Revenue', data: DATA.plan.map(function (d) { return d.value; }) }], format: 'money', centerLabel: 'Collected' });
        if (DATA.planDist && document.getElementById('rptPlanDistChart')) jcChart('rptPlanDistChart', { type: 'doughnut', labels: DATA.planDist.map(function (d) { return d.label; }),
            series: [{ label: 'Members', data: DATA.planDist.map(function (d) { return d.value; }) }], format: 'number', centerLabel: 'Members' });
        // One series, one colour: the bars are named on the axis, so colour carries no identity
        if (DATA.source && document.getElementById('rptSourceChart')) jcChart('rptSourceChart', { type: 'hbar', labels: DATA.source.map(function (d) { return d.label; }),
            series: [{ label: 'New members', data: DATA.source.map(function (d) { return d.value; }), color: 'brand' }],
            format: 'number', emptyText: 'No answers in this period', options: { scales: { x: { ticks: { precision: 0 } } } } });
        // Check-in bars: the peak bar in brand, the rest muted
        function peakColors(values) { var max = Math.max.apply(null, values.concat([0])); return values.map(function (v) { return v === max && max > 0 ? 'brand' : 'faint'; }); }
        if (DATA.dow && document.getElementById('rptDowChart')) { var dv = DATA.dow.map(function (d) { return d.n; });
            jcChart('rptDowChart', { type: 'bar', labels: DATA.dow.map(function (d) { return d.dow; }), series: [{ label: 'Check-ins', data: dv, colors: peakColors(dv) }], emptyText: 'No check-ins in this period' }); }
        if (DATA.hour && document.getElementById('rptHourChart')) { var hv = DATA.hour.map(function (d) { return d.n; });
            jcChart('rptHourChart', { type: 'bar', labels: DATA.hour.map(function (d) { return d.label; }), series: [{ label: 'Check-ins', data: hv, colors: peakColors(hv) }], emptyText: 'No check-ins in this period' }); }
        if (DATA.category && DATA.category.length && document.getElementById('rptCategoryChart')) jcChart('rptCategoryChart', { type: 'hbar', labels: DATA.category.map(function (d) { return d.label; }),
            series: [{ label: 'Average rating', data: DATA.category.map(function (d) { return d.value; }),
                       colors: DATA.category.map(function (d) { return d.value >= 4 ? 'success' : (d.value <= 3 ? 'brand' : 'warning'); }) }],
            format: 'rating', options: { scales: { x: { min: 0, max: 5, ticks: { stepSize: 1, maxTicksLimit: 6 } } } } });
        if (DATA.sessions && document.getElementById('rptSessionsChart')) {
            var S = DATA.sessions;
            jcChart('rptSessionsChart', { type: 'hbar', format: 'number', emptyText: 'No sessions in this period',
                data: { labels: S.labels, datasets: [
                    { label: 'Completed', data: S.completed, jcColor: 'success', borderRadius: 0 },
                    { label: 'No-show', data: S.no_show, jcColor: 'brand', borderRadius: 0 },
                    { label: 'Cancelled', data: S.cancelled, jcColor: 'faint', borderRadius: 0 },
                    { label: 'Upcoming / unresolved', data: S.upcoming, jcColor: 'info', borderRadius: 0 }
                ] },
                options: { scales: { x: { stacked: true, ticks: { precision: 0 } }, y: { stacked: true } },
                           plugins: { tooltip: { callbacks: { footer: function (items) {
                               return 'Total: ' + items.reduce(function (a, i) { return a + (i.parsed.x || 0); }, 0).toLocaleString('en-US');
                           } } } } } });
        }
    }
    // Chart.js loads on first need — also when a live switch brings the first chart onto the page
    function ensureChart(cb) {
        if (typeof Chart !== 'undefined') { cb(); return; }
        if (!root.querySelector('canvas')) return;
        var s = document.querySelector('script[data-jc-chartjs]');
        if (!s) { s = document.createElement('script'); s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js'; s.setAttribute('data-jc-chartjs', ''); document.head.appendChild(s); }
        s.addEventListener('load', cb);
    }
    root.addEventListener('jc:live', function () { ensureChart(draw); });
    ensureChart(draw);

    // In-card switches (New / Expired, By month / By branch) and the Payments link — bound once, delegated
    if (!window._rptSwitchBound) {
        window._rptSwitchBound = true;
        document.addEventListener('click', function (e) {
            var b = e.target.closest && e.target.closest('[data-rp-show]');
            if (b) {
                var card = b.closest('[data-rp-switch]'); if (!card) return;
                card.querySelectorAll('[data-rp-show]').forEach(function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
                card.querySelectorAll('[data-rp-panel]').forEach(function (p) { p.hidden = p.id !== b.getAttribute('data-rp-show'); });
                return;
            }
            var a = e.target.closest && e.target.closest('a[data-rp-go]');
            if (a && typeof window.loadContent === 'function' && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
                e.preventDefault();
                window.loadContent(a.getAttribute('href'), a.getAttribute('data-rp-go'));
            }
        });
    }

    // Print: charts and colours always print light (a dark screen must not print dark),
    // then the screen theme is restored. jcChart re-themes on jc:themechange.
    if (!window._rptPrintBound) {
        window._rptPrintBound = true;
        var html = document.documentElement, was = null;
        function flip(theme) { html.setAttribute('data-theme', theme); try { window.dispatchEvent(new CustomEvent('jc:themechange', { detail: { theme: theme } })); } catch (e) {} }
        window.addEventListener('beforeprint', function () { if (!document.getElementById('rptRoot') && !document.getElementById('anRoot')) return; was = html.getAttribute('data-theme'); if (was === 'dark') flip('light'); });
        window.addEventListener('afterprint', function () { if (was === 'dark') flip('dark'); was = null; });
    }
})();
</script>