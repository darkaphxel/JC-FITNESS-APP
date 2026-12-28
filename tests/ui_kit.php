<?php
// ============================================================
// UI kit — every PM/BA design-system component on one page (staff only).
// Open /JC/tests/ui_kit.php while logged in as a Project Manager or Brand
// Ambassador. Uses fixed sample data; nothing here reads or writes the DB.
// ============================================================
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ui.php';
Auth::getInstance()->requireRole(['project_manager', 'brand_ambassador']);

// ── Sample data ──
$first = ['Patricia','Marco','Aileen','Jomar','Liza','Ramon','Kristine','Paolo','Andrea','Miguel','Bea','Carlo'];
$last  = ['Flores','Santos','Reyes','Cruz','Bautista','Garcia','Mendoza','Torres','Ramos','Aquino'];
$statuses = ['Active','Active','Active','Pending','Expired','Inactive','Terminated'];
$plans = ['Basic Monthly','Premium Monthly','Premium Annual','Student'];
$rows = [];
for ($i = 1; $i <= 120; $i++) {
    $rows[] = [
        'id' => $i, 'first' => $first[$i % 12], 'last' => $last[($i * 7) % 10],
        'code' => sprintf('MBR%04d', 1000 + $i), 'email' => strtolower($first[$i % 12]) . $i . '@example.com',
        'plan' => $plans[$i % 4], 'status' => $statuses[$i % 7],
        'amount' => 800 + ($i * 137) % 4200, 'date' => date('Y-m-d H:i:s', strtotime("-{$i} days 7:04")),
    ];
}
// Server-mode demo: filter/sort/page in PHP over the same array
$p = jcTableParams(['name' => 'last', 'amount' => 'amount', 'date' => 'date'], 'date', 'desc', 10);
$status = $_GET['status'] ?? '';
$filtered = array_values(array_filter($rows, function ($r) use ($p, $status) {
    if ($status !== '' && $r['status'] !== $status) return false;
    if ($p['q'] === '') return true;
    return stripos($r['first'] . ' ' . $r['last'] . ' ' . $r['code'] . ' ' . $r['email'], $p['q']) !== false;
}));
if ($p['sort']) {
    $k = ['name' => 'last', 'amount' => 'amount', 'date' => 'date'][$p['sort']];
    usort($filtered, fn($a, $b) => ($p['dir'] === 'asc' ? 1 : -1) * ($a[$k] <=> $b[$k]));
}
jcTableClamp($p, count($filtered));
$pageRows = array_slice($filtered, $p['offset'], $p['per_page']);
?>
<!DOCTYPE html>
<html lang="en" class="jc-staff" data-theme="light">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>UI kit - JC Fitness</title>
    <style>
        /* page chrome for the kit only */
        .kit { max-width: 1200px; margin: 0 auto; padding: 32px 24px 64px; }
        .kit-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .kit-sec > h2 { font-size: 13px; font-weight: 600; color: var(--jc-muted); margin: 0 0 12px; }
        @media (max-width: 575.98px) { .kit { padding: 16px 16px 48px; } }
    </style>
</head>
<body>
<div class="kit jc-page">

    <div class="jc-page-head">
        <div>
            <h1 class="jc-page-title">UI kit</h1>
            <p class="jc-page-sub">Every PM / BA component in light and dark</p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--secondary" id="themeToggle"><i class="fa-solid fa-moon" id="themeIcon"></i>Toggle theme</button>
        </div>
    </div>

    <section class="kit-sec">
        <h2>Buttons</h2>
        <div class="jc-card"><div class="jc-card-body jc-page" style="gap:16px">
            <div class="kit-row">
                <button class="jc-btn jc-btn--primary"><i class="fa-solid fa-plus"></i>Add member</button>
                <button class="jc-btn jc-btn--secondary">Cancel</button>
                <button class="jc-btn jc-btn--ghost">Ghost</button>
                <button class="jc-btn jc-btn--danger">Remove</button>
                <button class="jc-btn jc-btn--icon" title="View"><i class="fa-solid fa-eye"></i></button>
                <button class="jc-btn jc-btn--icon" title="Edit"><i class="fa-solid fa-pen-to-square"></i></button>
                <button class="jc-btn jc-btn--primary" disabled>Disabled</button>
                <button class="jc-btn jc-btn--primary" id="kitLoadBtn"><i class="fa-solid fa-paper-plane"></i>Send (click)</button>
            </div>
            <div class="kit-row">
                <button class="jc-btn jc-btn--primary jc-btn--sm">Small 32</button>
                <button class="jc-btn jc-btn--primary">Default 36</button>
                <button class="jc-btn jc-btn--primary jc-btn--lg">Large 40</button>
                <button class="btn btn-primary">Bootstrap .btn-primary</button>
                <button class="btn btn-outline-secondary">.btn-outline-secondary</button>
                <button class="btn btn-outline-danger btn-sm">.btn-outline-danger</button>
            </div>
            <div class="kit-row">
                <button class="jc-btn jc-btn--secondary"><i class="fa-solid fa-file-export"></i>Export</button>
                <button class="jc-btn jc-btn--secondary"><i class="fa-solid fa-print"></i>Print</button>
                <button class="jc-btn jc-btn--secondary"><i class="fa-solid fa-download"></i>Download</button>
                <button class="jc-btn jc-btn--secondary"><i class="fa-solid fa-upload"></i>Upload</button>
                <button class="jc-btn jc-btn--primary"><i class="fa-solid fa-check"></i>Approve</button>
                <button class="jc-btn jc-btn--primary"><i class="fa-solid fa-circle-check"></i>Verify</button>
            </div>
        </div></div>
    </section>

    <section class="kit-sec">
        <h2>Badges, stars, chips, pills, tabs</h2>
        <div class="jc-card"><div class="jc-card-body jc-page" style="gap:16px">
            <div class="kit-row">
                <?php foreach (['Active','Completed','Verified','Positive','Pending','Expired','Failed','Negative','Inactive','Terminated','Neutral','Renewal','Scheduled'] as $s) echo jcStatusBadge($s); ?>
            </div>
            <div class="kit-row"><?= jcStars(4.5) ?> <?= jcStars(3.2) ?> <?= jcStars(1) ?> <?= jcStars(null) ?></div>
            <div class="jc-chips">
                <button type="button" class="jc-chip" aria-pressed="true">Friendly staff <span class="jc-chip-count">24</span></button>
                <button type="button" class="jc-chip" aria-pressed="false">Clean equipment <span class="jc-chip-count">18</span></button>
                <button type="button" class="jc-chip" aria-pressed="false">Crowded <span class="jc-chip-count">7</span></button>
            </div>
            <div class="jc-pills" role="tablist">
                <button type="button" class="jc-pill" aria-pressed="false">7 days</button>
                <button type="button" class="jc-pill" aria-pressed="true">30 days</button>
                <button type="button" class="jc-pill" aria-pressed="false">90 days</button>
                <button type="button" class="jc-pill" aria-pressed="false">This year</button>
            </div>
            <div class="jc-tabbar" role="tablist">
                <button type="button" class="jc-tabbar-item is-active" aria-selected="true">Overview</button>
                <button type="button" class="jc-tabbar-item">Members <span class="jc-tabbar-count">590</span></button>
                <button type="button" class="jc-tabbar-item">Payments</button>
            </div>
        </div></div>
    </section>

    <section class="kit-sec">
        <h2>Stat tiles</h2>
        <div class="jc-stat-grid">
            <?= jcStat(['icon' => 'fa-users', 'label' => 'Active members', 'value' => '1,204', 'delta' => 3.2, 'deltaLabel' => 'vs last month']) ?>
            <?= jcStat(['icon' => 'fa-peso-sign', 'label' => 'Revenue this month', 'value' => jcE(jcMoney(152400)), 'variant' => 'success', 'delta' => -4.1, 'deltaLabel' => 'vs last month']) ?>
            <?= jcStat(['icon' => 'fa-clock', 'label' => 'Pending payments', 'value' => '12', 'variant' => 'warning', 'sub' => '₱18,400.00 awaiting review', 'onclick' => "jcToast('Tile clicked','info');return false;"]) ?>
            <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Check-ins today', 'value' => '86', 'variant' => 'info', 'sub' => 'Unique members']) ?>
        </div>
    </section>

    <section class="kit-sec">
        <h2>Card + alerts + empty / loading / skeleton</h2>
        <div class="jc-grid-2">
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Card title</h3><p class="jc-card-sub">Subtitle · Sep 1 – Sep 29</p></div>
                    <div class="jc-card-actions"><button class="jc-btn jc-btn--secondary jc-btn--sm">Action</button></div></div>
                <div class="jc-card-body jc-page" style="gap:12px">
                    <div class="jc-alert jc-alert--info"><i class="fa-solid fa-circle-info"></i><div>Info alert with a single line of text.</div></div>
                    <div class="jc-alert jc-alert--success"><i class="fa-solid fa-circle-check"></i><div>Payment verified and membership extended.</div></div>
                    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation"></i><div>3 members expire in the next 7 days.</div></div>
                    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation"></i><div>Could not save. Check the highlighted fields.</div></div>
                </div>
                <div class="jc-card-footer"><span class="jc-text-muted">Card footer</span></div>
            </div>
            <div class="jc-card">
                <div class="jc-card-header"><h3 class="jc-card-title">States</h3></div>
                <div class="jc-card-body jc-page" style="gap:16px">
                    <?= jcEmpty('No members found', 'Try a different search or filter.', 'fa-users', '<button class="jc-btn jc-btn--secondary jc-btn--sm">Clear filters</button>', 'jc-empty--compact') ?>
                    <span class="jc-loading"><span class="jc-spinner"></span>Loading members…</span>
                    <div><span class="jc-skeleton jc-skeleton--title"></span><div style="height:8px"></div><span class="jc-skeleton jc-skeleton--line"></span></div>
                </div>
            </div>
        </div>
    </section>

    <section class="kit-sec">
        <h2>Table — client mode (60 rows)</h2>
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar([
                'title' => 'Members', 'count' => 60, 'noun' => 'member',
                'filters' => '<select class="jc-select" data-jc-filter="status" aria-label="Status"><option value="">All statuses</option><option>Active</option><option>Pending</option><option>Expired</option><option>Inactive</option></select>',
                'actions' => '<button type="button" class="jc-btn jc-btn--primary"><i class="fa-solid fa-plus"></i>Add member</button>',
            ]) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table id="kitClientTable" data-noun="member">
                    <thead><tr><th>Member</th><th>Plan</th><th data-priority="low">Joined</th><th class="jc-num">Amount</th><th>Status</th><th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($rows, 0, 60) as $r): ?>
                        <tr data-status="<?= jcE($r['status']) ?>">
                            <td><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($r['first'], $r['last'])) ?></span>
                                <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($r['first'] . ' ' . $r['last']) ?></div><div class="jc-cell-sub"><?= jcE($r['code']) ?></div></div></div></td>
                            <td><?= jcE($r['plan']) ?></td>
                            <td data-priority="low" data-sort="<?= jcE($r['date']) ?>" class="jc-nowrap"><?= jcE(jcDate($r['date'])) ?></td>
                            <td class="jc-num"><?= jcE(jcMoney($r['amount'])) ?></td>
                            <td><?= jcStatusBadge($r['status']) ?></td>
                            <td class="jc-col-actions"><div class="jc-row-actions">
                                <?= jcIconBtn('fa-eye', 'View', 'onclick="kitOpenMember(' . (int)$r['id'] . ')"') ?>
                                <?= jcIconBtn('fa-pen-to-square', 'Edit', 'data-bs-toggle="modal" data-bs-target="#kitFormModal"') ?>
                                <?= jcRowMenu([
                                    ['label' => 'Renew', 'icon' => 'fa-rotate', 'attrs' => 'onclick="jcToast(\'Renewal started\',\'success\')"'],
                                    ['label' => 'Assign trainer', 'icon' => 'fa-user-plus', 'attrs' => 'onclick="jcToast(\'Assign trainer\',\'info\')"'],
                                    'divider',
                                    ['label' => 'Terminate member', 'icon' => 'fa-ban', 'danger' => true, 'attrs' => 'onclick="kitTerminate()"'],
                                ]) ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="kit-sec">
        <h2>Table — server mode (GET q / status / page / per_page / sort / dir)</h2>
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar([
                'title' => 'Payments', 'count' => count($filtered), 'noun' => 'payment', 'server' => true, 'q' => $p['q'],
                'filters' => '<select class="jc-select" name="status" aria-label="Status"><option value="">All statuses</option>'
                    . implode('', array_map(fn($s) => '<option' . ($status === $s ? ' selected' : '') . '>' . $s . '</option>', ['Active','Pending','Expired','Inactive','Terminated'])) . '</select>',
                'actions' => '<button type="button" class="jc-btn jc-btn--secondary"><i class="fa-solid fa-file-export"></i>Export</button>',
            ]) ?>
            <div class="jc-table-wrap">
                <table class="jc-table">
                    <thead><tr>
                        <?= jcSortTh('Member', 'name', $p) ?>
                        <th>Receipt</th>
                        <?= jcSortTh('Date', 'date', $p, '', 'data-priority="low"') ?>
                        <?= jcSortTh('Amount', 'amount', $p, 'jc-num') ?>
                        <th>Status</th>
                    </tr></thead>
                    <tbody>
                    <?php if (!$pageRows): echo jcEmptyRow(5, 'No payments found', 'Try a different search or filter.', 'fa-credit-card',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE(jcUrl(['q' => null, 'status' => null, 'page' => null])) . '" data-jc-nav>Clear filters</a>');
                    else: foreach ($pageRows as $r): ?>
                        <tr>
                            <td><div class="jc-cell-primary"><div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($r['first'] . ' ' . $r['last']) ?></div><div class="jc-cell-sub"><?= jcE($r['email']) ?></div></div></div></td>
                            <td><?= jcE('RCP-' . $r['code']) ?></td>
                            <td data-priority="low" class="jc-nowrap"><?= jcE(jcDateTime($r['date'])) ?></td>
                            <td class="jc-num"><?= jcE(jcMoney($r['amount'])) ?></td>
                            <td><?= jcStatusBadge($r['status']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?= jcPagination(count($filtered), $p) ?>
        </div>
    </section>

    <section class="kit-sec">
        <h2>Compact table (dashboard card, 5 rows)</h2>
        <div class="jc-card jc-table-card">
            <?= jcTableToolbar(['title' => 'Expiring in 7 days', 'count' => 12, 'noun' => 'member']) ?>
            <div class="jc-table-wrap">
                <table class="jc-table" data-jc-table data-per-page="5">
                    <thead><tr><th>Member</th><th>Ends</th><th class="jc-num">Days left</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($rows, 0, 12) as $i => $r): ?>
                        <tr><td><div class="jc-cell-primary"><span class="jc-avatar"><?= jcE(jcInitials($r['first'], $r['last'])) ?></span><div class="jc-cell-name"><?= jcE($r['first'] . ' ' . $r['last']) ?></div></div></td>
                            <td><?= jcE(jcDate(date('Y-m-d', strtotime('+' . ($i % 7) . ' days')))) ?></td><td class="jc-num"><?= $i % 7 ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="kit-sec">
        <h2>Charts (values tag, legend, re-theme)</h2>
        <div class="jc-grid-2">
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Daily revenue</h3><p class="jc-card-sub"><?= date('M j', strtotime('-29 days')) ?> – <?= date('M j') ?></p></div></div>
                <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="kitLine"></canvas></div></div>
            </div>
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Revenue vs previous period</h3><p class="jc-card-sub">Last 6 months</p></div></div>
                <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="kitCompare"></canvas></div></div>
            </div>
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Members by branch</h3><p class="jc-card-sub">Active only</p></div></div>
                <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="kitBar"></canvas></div></div>
            </div>
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Payment methods</h3><p class="jc-card-sub">This month</p></div></div>
                <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="kitDoughnut"></canvas></div></div>
            </div>
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Rating distribution</h3><p class="jc-card-sub">Horizontal bars</p></div></div>
                <div class="jc-chart-body"><div class="jc-chart-box jc-chart-box--compact"><canvas id="kitHbar"></canvas></div></div>
            </div>
            <div class="jc-card">
                <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Sparkline + no data</h3><p class="jc-card-sub">Last 6 months</p></div></div>
                <div class="jc-chart-body jc-page" style="gap:16px">
                    <?= jcSparkline([42000, 51000, 38000, 61000, 58000, 72000], ['id' => 'kitSpark', 'labels' => array_map(fn($v) => jcMoneyCompact($v), [42000, 51000, 38000, 61000, 58000, 72000])]) ?>
                    <div class="jc-chart-box jc-chart-box--compact"><canvas id="kitEmpty"></canvas></div>
                </div>
            </div>
        </div>
        <div class="jc-card" style="margin-top:16px">
            <div class="jc-card-header"><h3 class="jc-card-title">Sentiment distribution</h3></div>
            <div class="jc-card-body jc-page" style="gap:12px">
                <div class="jc-hbar" role="img" aria-label="Positive 62%, Neutral 25%, Negative 13%"><span class="is-success" style="width:62%"></span><span class="is-neutral" style="width:25%"></span><span class="is-brand" style="width:13%"></span></div>
                <div class="jc-legend jc-legend--static" style="padding:0">
                    <span class="jc-legend-item"><i class="jc-dot is-success"></i>Positive <b>124</b> 62%</span>
                    <span class="jc-legend-item"><i class="jc-dot is-neutral"></i>Neutral <b>50</b> 25%</span>
                    <span class="jc-legend-item"><i class="jc-dot is-brand"></i>Negative <b>26</b> 13%</span>
                </div>
            </div>
        </div>
    </section>

    <section class="kit-sec">
        <h2>Modals + dialogs + toasts</h2>
        <div class="jc-card"><div class="jc-card-body kit-row">
            <button class="jc-btn jc-btn--secondary" data-bs-toggle="modal" data-bs-target="#kitSm">Small (400)</button>
            <button class="jc-btn jc-btn--secondary" data-bs-toggle="modal" data-bs-target="#kitFormModal">Form with errors (560)</button>
            <button class="jc-btn jc-btn--secondary" onclick="kitOpenMember(3)">Detail view (800)</button>
            <button class="jc-btn jc-btn--secondary" data-bs-toggle="modal" data-bs-target="#kitXl">Extra large (1100)</button>
            <button class="jc-btn jc-btn--secondary" onclick="kitTerminate()">jcConfirm (danger)</button>
            <button class="jc-btn jc-btn--secondary" onclick="jcConfirm({title:'Approve this member?',text:'Their payment will be marked as verified.',confirmText:'Approve member'}).then(function(ok){jcToast(ok?'Approved':'Cancelled', ok?'success':'info')})">jcConfirm (warning)</button>
            <button class="jc-btn jc-btn--secondary" onclick="jcAlert({title:'Heads up',text:'Exports include only the selected branch.'})">jcAlert</button>
            <button class="jc-btn jc-btn--secondary" onclick="jcToast('Member saved','success')">Toast success</button>
            <button class="jc-btn jc-btn--secondary" onclick="jcToast('3 payments still pending','warning')">Toast warning</button>
            <button class="jc-btn jc-btn--secondary" onclick="jcToast('Could not reach the server. Try again.','error')">Toast error</button>
            <button class="jc-btn jc-btn--secondary" onclick="jcToast('Export started','info')">Toast info</button>
        </div></div>
    </section>

</div>

<!-- Small -->
<div class="modal fade" id="kitSm" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content jc-modal">
    <div class="jc-modal-header"><h2 class="jc-modal-title">Reactivate member</h2><button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark"></i></button></div>
    <div class="jc-modal-body"><p style="margin:0">Reactivating restores access for the remaining membership period.</p></div>
    <div class="jc-modal-footer"><button class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button><button class="jc-btn jc-btn--primary" data-bs-dismiss="modal">Reactivate member</button></div>
  </div></div>
</div>

<!-- Form with errors -->
<div class="modal fade" id="kitFormModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content jc-modal">
    <div class="jc-modal-header"><h2 class="jc-modal-title">Edit member</h2><button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark"></i></button></div>
    <form onsubmit="event.preventDefault(); var b=this.querySelector('[type=submit]'); jcBtnLoading(b,true); var f=this; setTimeout(function(){ jcBtnLoading(b,false); bootstrap.Modal.getInstance(document.getElementById('kitFormModal')).hide(); jcToast('Member updated','success'); }, 1200);">
      <div class="jc-modal-body">
        <div class="jc-section-title">Personal information</div>
        <div class="jc-form-grid">
          <div class="jc-form-group"><label class="jc-label" for="kf1">First name <span class="jc-required">*</span></label><input class="jc-input" id="kf1" value="Patricia"></div>
          <div class="jc-form-group"><label class="jc-label" for="kf2">Last name <span class="jc-required">*</span></label><input class="jc-input is-invalid" id="kf2" value=""><p class="jc-field-error"><i class="fa-solid fa-circle-exclamation"></i>Last name is required.</p></div>
          <div class="jc-form-group jc-full-width"><label class="jc-label" for="kf3">Email</label><input class="jc-input" id="kf3" type="email" value="patricia@example.com"><p class="jc-help">A password setup link is sent here.</p></div>
          <div class="jc-form-group"><label class="jc-label" for="kf4">Plan</label><select class="jc-input" id="kf4"><option>Premium Monthly</option><option>Basic Monthly</option></select></div>
          <div class="jc-form-group"><label class="jc-label" for="kf5">Contact number</label><input class="jc-input" id="kf5" placeholder="09XXXXXXXXX"></div>
          <div class="jc-form-group jc-full-width"><label class="jc-label" for="kf6">Address</label><textarea class="jc-input" id="kf6" rows="2"></textarea></div>
        </div>
      </div>
      <div class="jc-modal-footer"><button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="jc-btn jc-btn--primary">Save</button></div>
    </form>
  </div></div>
</div>

<!-- XL -->
<div class="modal fade" id="kitXl" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl"><div class="modal-content jc-modal">
    <div class="jc-modal-header"><h2 class="jc-modal-title">Import attendance</h2><button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark"></i></button></div>
    <div class="jc-modal-body"><?php for ($i = 0; $i < 30; $i++) echo '<p>Scrollable body line ' . ($i + 1) . ' — only the body scrolls, header and footer stay put.</p>'; ?></div>
    <div class="jc-modal-footer"><button class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button><button class="jc-btn jc-btn--primary"><i class="fa-solid fa-upload"></i>Upload</button></div>
  </div></div>
</div>

<?php include __DIR__ . '/../includes/ui_modals/member_view.php'; ?>

<script>
function kitOpenMember(id) {
    jcMemberViewLoading();
    jcShowMemberView();
    setTimeout(function () {
        jcRenderMemberView({
            member_id: id, first_name: 'Patricia', last_name: 'Flores', member_code: 'MBR1003', membership_status: 'Active',
            email: 'patricia.flores@example.com', contact_number: '09171234567', birthdate: '1994-03-12',
            emergency_contact_name: 'Rosa Flores', emergency_contact_number: '09179876543', emergency_contact_relationship: 'Mother',
            address: '12 Mabini St., Barangay San Roque, Makati City', branch_name: 'JC Fitness Makati', plan_name: 'Premium Monthly', price: 2500,
            trainer_name: '', assignment_status: 'TBA', membership_end_date: '2026-10-29', rfid_tag: '', fitness_goal: 'muscle_gain',
            health_conditions: 'Mild asthma — carries an inhaler.', documents: [{ label: 'Registration agreement', date: '2026-09-01 07:04:00', doc: 'registration' }]
        }, {
            premium: true, showPrice: true, contract: true,
            stats: { total_workouts: 18, upcoming_sessions: 2, monthly_visits: 11 },
            parq: { any_yes: 0, questions: ['Heart condition?', 'Chest pain during activity?'], answers: [0, 0] },
            upcoming: [{ session_type: 'Strength', trainer_name: 'Joyce Tan', session_date: '2026-10-02', start_time: '07:00:00', status: 'Scheduled' }],
            onEdit: function () { bootstrap.Modal.getInstance(document.getElementById('viewMemberModal')).hide(); setTimeout(function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('kitFormModal')).show(); }, 200); },
            onAssign: function () { jcToast('Assign trainer', 'info'); }
        });
    }, 500);
}
function kitTerminate() {
    jcConfirm({ title: 'Terminate this member?', text: 'Their access card stops working immediately. This cannot be undone.', confirmText: 'Terminate member', variant: 'danger', icon: 'fa-ban' })
        .then(function (ok) { if (ok) jcToast('Member terminated', 'success'); });
}
document.getElementById('kitLoadBtn').addEventListener('click', function () {
    var b = this; jcBtnLoading(b, true); setTimeout(function () { jcBtnLoading(b, false); jcToast('Sent', 'success'); }, 1500);
});
document.addEventListener('DOMContentLoaded', function () {
    var days = [], vals = [];
    for (var i = 29; i >= 0; i--) { var d = new Date(); d.setDate(d.getDate() - i); days.push(jcFormat.date(d).replace(/, \d{4}$/, '')); vals.push(Math.round(2000 + 6000 * Math.abs(Math.sin(i / 3)) + (i % 5) * 400)); }
    jcChart('kitLine', { type: 'line', labels: days, series: [{ label: 'Revenue', data: vals }], format: 'money' });
    jcChart('kitCompare', { type: 'line', labels: ['Apr','May','Jun','Jul','Aug','Sep'], format: 'money',
        series: [{ label: 'This period', data: [42000, 51000, 38000, 61000, 58000, 72000] }, { label: 'Previous period', data: [39000, 44000, 41000, 50000, 55000, 60000], compare: true }] });
    jcChart('kitBar', { type: 'bar', labels: ['Makati','Quezon City','Pasig','Taguig','Manila'], series: [{ label: 'Members', data: [214, 188, 142, 97, 66] }] });
    jcChart('kitDoughnut', { type: 'doughnut', labels: ['GCash','Bank transfer','Credit card','Debit card'], series: [{ label: 'Payments', data: [62, 21, 11, 6] }], centerLabel: 'Payments' });
    jcChart('kitHbar', { type: 'hbar', labels: ['5 ★','4 ★','3 ★','2 ★','1 ★'], series: [{ label: 'Ratings', data: [124, 61, 22, 9, 4] }] });
    jcChart('kitEmpty', { type: 'bar', labels: ['A','B'], series: [{ label: 'x', data: [0, 0] }] });
});
</script>
</body>
</html>
