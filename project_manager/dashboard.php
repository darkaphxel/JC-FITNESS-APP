<?php
// ============================================
// PROJECT MANAGER DASHBOARD
// Full system overview and analytics with dynamic content loading
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/ui_sidebar.php';
require_once '../includes/ui_header.php';

// Ensure $auth is defined (included file may expose an Auth class/instance)
if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}

// Check if user is logged in and has project manager role
$auth->requireRole(['project_manager']);

// Ended memberships still marked Active (no expiry cron on this host yet) → Expired, once a day,
// so every count in the portal matches the database (includes/membership_upkeep.php)
require_once '../includes/membership_upkeep.php';
jcMembershipStatusUpkeep();

// ── AJAX handler — must be before ANY HTML output ────────────────────────────
// Only handle AJAX requests when dashboard.php is accessed directly
if (basename($_SERVER['SCRIPT_FILENAME']) === 'dashboard.php' && isset($_GET['ajax']) && $_GET['ajax'] === 'payment_data') {
    header('Content-Type: application/json');
    $_d = Database::getInstance();
    $type = $_GET['type'] ?? '';
    if ($type === 'members') {
        // m.*: the contract columns — a monthly contract still running locks the plan and its rate
        // (includes/plan_pricing.php jcContractLock); payments.php checks the same
        require_once '../includes/plan_pricing.php';
        $rows = $_d->query(
            "SELECT m.*, CONCAT(u.first_name,' ',u.last_name) as full_name,
             COALESCE(b.branch_name,'No Branch') as branch_name,
             COALESCE(mp.plan_name,'') as plan_name,
             COALESCE(mp.price,0) as price
             FROM members m
             JOIN users u ON m.user_id=u.user_id
             LEFT JOIN branches b ON u.branch_id=b.branch_id
             LEFT JOIN membership_plans mp ON m.membership_plan_id=mp.plan_id
             WHERE m.membership_status IN ('Pending','Active')
             ORDER BY u.first_name, u.last_name"
        )->resultSet();
        echo json_encode(array_map(function ($m) {
            $lock = !empty($m['contract_plan_id']) ? jcContractLock($m) : null;
            return ['member_id' => (int)$m['member_id'], 'membership_plan_id' => $m['membership_plan_id'], 'membership_status' => $m['membership_status'],
                    'full_name' => html_entity_decode((string)$m['full_name'], ENT_QUOTES, 'UTF-8'), 'branch_name' => $m['branch_name'],
                    'plan_name' => html_entity_decode((string)$m['plan_name'], ENT_QUOTES, 'UTF-8'), 'price' => $m['price'],
                    'lock' => $lock ? ['planId' => (int)$lock['plan']['plan_id'], 'name' => $lock['name'], 'rate' => $lock['rate'], 'end' => $lock['end'],
                                       'paid' => (int)$lock['paid'], 'months' => (int)$lock['months']] : null];
        }, $rows));
    } elseif ($type === 'plans') {
        // Source of truth is Settings → Payment plans (payment_configurations).
        // linked_plan_id is the FK-safe value to write to payments.plan_id / members.membership_plan_id.
        // Regular plans only: special offers are for new sign-ups (includes/plan_pricing.php),
        // and Process payment is for existing members.
        // price = membership_plans.price: what payments.php checks the amount against; term = how it's paid
        require_once '../includes/plan_pricing.php';
        echo json_encode(array_map(fn($p) => ['plan_id' => $p['plan_id'], 'plan_name' => $p['name'], 'price' => (string)$p['amount'],
                                              'term' => jcPlanTermText($p)], jcPlansOnSale('none')));
    } else {
        echo json_encode([]);
    }
    exit;
}


// Ensure $session is defined (included file may expose a Session class/instance)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        // fallback: instantiate if no singleton
        $session = new Session();
    } else {
        $session = null;
    }
}

$user_id = $session ? $session->getUserId() : null;
$user_name = $session ? $session->getUserName() : null;

// Header bell: the PM's latest in-app notifications. Opening one marks it read
// and goes to its page; the panel re-renders from notifications_api.php
// (same rows as Communications › Inbox — project_manager/notification_helpers.php).
require_once __DIR__ . '/notification_helpers.php';
$pm_notifs = pmNotifRows((int)$user_id, 12);
$pm_pulse  = pmNotifPulse((int)$user_id);   // real unread count, not just the 12 shown
$pm_unread = $pm_pulse['unread'];
?>
<!DOCTYPE html>
<html lang="en" class="jc-staff" data-theme="light">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; /* pinned libraries + jc-ui tokens/theme */ ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=no">
    <title>Project Manager Dashboard - JC Fitness</title>
    <link rel="stylesheet" href="../assets/css/jc-modal.css">
    <link rel="stylesheet" href="../assets/css/reports-shared.css?v=<?= filemtime(__DIR__ . '/../assets/css/reports-shared.css') ?>">
<!-- For Page Builder -->
<link href="https://cdn.jsdelivr.net/npm/quill@1.3.7/dist/quill.snow.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/quill@1.3.7/dist/quill.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>

    <style>
        :root {
            color-scheme: light;
            --red:          var(--jc-brand);
            --red-dark:     var(--jc-brand-hover);
            --red-soft:     var(--jc-brand-soft);
            --red-mid:      var(--jc-brand-mid);

            --bg:           var(--jc-bg);
            --surface:      var(--jc-surface);
            --surface-2:    var(--jc-surface-2);
            --border:       var(--jc-border);
            --text:         var(--jc-text);
            --text-muted:   var(--jc-muted);
            --text-light:   var(--jc-faint);

            --sb-bg:        var(--jc-surface);
            --sb-border:    var(--jc-border);
            --sb-text:      var(--jc-muted);
            --sb-hover-bg:  var(--jc-brand-soft);
            --sb-hover-text:var(--jc-brand-text);
            --sb-active-bg: var(--jc-brand-soft);
            --sb-active-text:var(--jc-brand-text);

            /* Status/semantic tokens — consolidated from ~15 competing hex
               values found scattered across analytics.php/reports.php
               (5+ "warning" ambers, 2 "info" blues, ~5 "success" greens),
               none of which previously flowed through this variable system
               (dark mode was instead patched via ~15 hand-written
               per-class [data-theme="dark"] overrides). Every value here
               is one already in use somewhere in this app — nothing new
               invented. --red already covers "danger"; RGB companions
               exist for rgba(var(--x-rgb),.1) icon-tint backgrounds. */
            --red-rgb:      var(--jc-brand-rgb);
            --success:      var(--jc-success);
            --success-rgb:  var(--jc-success-rgb);
            --success-soft: var(--jc-success-soft);
            --warning:      var(--jc-warning);
            --warning-rgb:  var(--jc-warning-rgb);
            --warning-text: var(--jc-warning-text);
            --warning-soft: var(--jc-warning-soft);
            --info:         var(--jc-info);
            --info-rgb:     var(--jc-info-rgb);
            --purple:       var(--jc-chart-accent);
            --purple-rgb:   var(--jc-chart-accent-rgb);

            --shadow-xs:    0 1px 2px rgba(0,0,0,.05);
            --shadow-sm:    0 1px 4px rgba(0,0,0,.08), 0 1px 2px rgba(0,0,0,.04);
            --shadow-md:    0 4px 16px rgba(0,0,0,.10);
            --shadow-red:   0 4px 16px rgba(220,53,69,.18);

            --radius:       12px;
            --radius-sm:    8px;
            --radius-xs:    5px;

            --sb-w:         272px;
            --sb-rail-w:    68px;
            --header-h:     66px;
            --transition:   .18s ease;
        }

        [data-theme="dark"] {
            color-scheme: dark;
            --bg:           var(--jc-bg);
            --surface:      var(--jc-surface);
            --surface-2:    var(--jc-surface-2);
            --border:       var(--jc-border);
            --text:         var(--jc-text);
            --text-muted:   var(--jc-muted);
            --text-light:   var(--jc-faint);
            --red-soft:     var(--jc-brand-soft);
            --red-mid:      var(--jc-brand-mid);
            --sb-bg:        var(--jc-surface);
            --sb-border:    var(--jc-border);
            --sb-text:      var(--jc-muted);
            --sb-hover-bg:  var(--jc-brand-soft);
            --sb-hover-text:var(--jc-brand-text);
            --sb-active-bg: var(--jc-brand-soft);
            --sb-active-text:var(--jc-brand-text);
            --success:      var(--jc-success);
            --success-rgb:  var(--jc-success-rgb);
            --success-soft: var(--jc-success-soft);
            --warning:      var(--jc-warning);
            --warning-rgb:  var(--jc-warning-rgb);
            --warning-text: var(--jc-warning-text);
            --warning-soft: var(--jc-warning-soft);
            --info:         var(--jc-info);
            --info-rgb:     var(--jc-info-rgb);
            --purple:       var(--jc-chart-accent);
            --purple-rgb:   var(--jc-chart-accent-rgb);
            --shadow-sm:    0 1px 4px rgba(0,0,0,.4);
            --shadow-md:    0 4px 20px rgba(0,0,0,.5);
            --shadow-red:   0 4px 20px rgba(220,53,69,.3);
        }

        /* Loaded page fragments occasionally lean on raw Bootstrap utility
           classes/components (.bg-white, .bg-light, .table-light, .text-muted,
           .border*) which are hardcoded to Bootstrap's own light-mode colors
           (some via CSS variables like --bs-table-bg, some via !important
           utility rules) and never picked up this app's dark theme.
           Re-pointing them at our own tokens fixes any such card/table across
           every page loaded into #content-area at once. */
        [data-theme="dark"] #content-area .bg-white,
        [data-theme="dark"] #content-area .bg-light,
        [data-theme="dark"] #content-area thead.bg-light,
        [data-theme="dark"] #content-area .table thead { background-color: var(--surface-2) !important; }
        [data-theme="dark"] #content-area .text-muted,
        [data-theme="dark"] #content-area .small.text-muted { color: var(--text-muted) !important; }
        [data-theme="dark"] #content-area .border,
        [data-theme="dark"] #content-area .border-top,
        [data-theme="dark"] #content-area .border-bottom,
        [data-theme="dark"] #content-area .border-start,
        [data-theme="dark"] #content-area .border-end { border-color: var(--border) !important; }
        [data-theme="dark"] #content-area .form-control,
        [data-theme="dark"] #content-area .form-select { background-color: var(--surface-2); border-color: var(--border); color: var(--text); }
        [data-theme="dark"] #content-area .form-control:focus,
        [data-theme="dark"] #content-area .form-select:focus { background-color: var(--surface-2); color: var(--text); }
        [data-theme="dark"] #content-area .table-hover>tbody>tr:hover>* { background-color: var(--surface-2); color: var(--text); }
        [data-theme="dark"] #content-area .table {
            --bs-table-bg: transparent;
            --bs-table-color: var(--text);
            --bs-table-striped-bg: rgba(255,255,255,.03);
            --bs-table-striped-color: var(--text);
            --bs-table-active-bg: rgba(255,255,255,.06);
            --bs-table-active-color: var(--text);
            --bs-table-hover-bg: rgba(255,255,255,.04);
            --bs-table-hover-color: var(--text);
            --bs-table-border-color: var(--border);
            color: var(--text);
        }
        [data-theme="dark"] #content-area .table-light {
            --bs-table-bg: var(--surface-2);
            --bs-table-color: var(--text-muted);
            --bs-table-border-color: var(--border);
        }
        [data-theme="dark"] #content-area .table-dark {
            --bs-table-bg: #171a1d;
            --bs-table-color: var(--text);
            --bs-table-border-color: var(--border);
        }
        [data-theme="dark"] #content-area .card:not(.jc-modal) { background: var(--surface); color: var(--text); border-color: var(--border); }
        * { margin: 0; padding: 0; box-sizing: border-box; }

        html { height: 100%; }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--bg);
            color: var(--text);
            overflow-x: hidden;
            transition: background var(--transition), color var(--transition);
        }

        /* ══ TOP LOADER BAR ══ */
        .loader {
            position: fixed;
            top: 0; left: 0;
            width: 100%; height: 3px;
            background: linear-gradient(90deg, var(--jc-brand), var(--jc-brand-mid), var(--jc-brand));
            background-size: 200% 100%;
            animation: loader-anim 1.4s ease infinite;
            z-index: 9999;
            display: none;
        }
        @keyframes loader-anim {
            0%   { background-position: 0% 0; }
            100% { background-position: -200% 0; }
        }

        /* Sidebar + header: shared .jc-sidebar / .jc-header (includes/ui_sidebar.php, ui_header.php, assets/css/jc-ui.css) */

        /* ══ CONTENT AREA ══ */
        .content-area {
            flex: 1; padding: 24px;
            /* CRITICAL: No overflow-y:auto here. An overflow:auto ancestor creates a
               new stacking context that traps Bootstrap's modal backdrop (position:fixed,
               appended to <body>) behind this container, causing the gray screen.
               Page scrolling is handled by the browser's natural document scroll. */
            overflow-x: hidden;
        }

        /* ══ CONTENT WRAPPER ══ */
        .content-area-wrapper {
            position: relative; min-height: 500px;
            opacity: 1;
            /* NOTE: No transform here — transform creates a new stacking context
               which traps Bootstrap modal backdrops (position:fixed on <body>)
               behind this element, causing the gray-screen bug. */
            transition: opacity .28s ease;
        }

        .content-loading-spinner {
            display: none;
            position: absolute; top: 120px; left: 50%;
            transform: translateX(-50%); z-index: 100;
        }

        .content-loading-spinner .spinner {
            width: 40px; height: 40px;
            border: 3px solid var(--red-mid);
            border-radius: 50%;
            border-top-color: var(--red);
            animation: spin .9s ease-in-out infinite;
        }

        #content-area {
            min-height: 500px; width: 100%;
            /* No transform transition — prevents stacking context during animation
               that would trap Bootstrap modal backdrops behind this container. */
            transition: opacity .28s ease;
        }

        /* PAGE BUILDER FULL-BLEED OVERRIDE
           Force full height chain: main-col > .content-area > .content-area-wrapper
           > #content-area > .pb-shell > .pb-wrap all need explicit heights. */
        .main-col:has(.pb-wrap) {
            height: 100vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }
        .content-area:has(.pb-wrap) {
            padding: 0;
            overflow: hidden;
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
        }
        .content-area:has(.pb-wrap) .content-area-wrapper {
            flex: 1;
            min-height: 0;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }
        .content-area:has(.pb-wrap) #content-area {
            flex: 1;
            min-height: 0;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        @media (max-width: 768px) { .content-area { padding: 16px; } }

    /* JC Modal System — moved to assets/css/jc-modal.css (shared across the app) */

    </style>
</head>
<body>
<div class="loader" id="loader"></div>

<?= jcRenderSidebar(jcMenuPM(), ['role' => 'pm', 'roleLabel' => 'Project Manager', 'userName' => (string)$user_name]) ?>

<!-- ══ MAIN COLUMN ══ -->
<div class="main-col">

    <?= jcRenderHeader([
        'title' => 'JC Fitness Gym Management Information System',
        'unread' => $pm_unread,
        'bellPanel' => pmBellPanel($pm_notifs, $pm_unread),
    ]) ?>

    <!-- Content -->
    <main class="content-area">
        <div class="content-area-wrapper">
            <div class="content-loading-spinner" id="contentSpinner">
                <div class="spinner"></div>
            </div>
            <div id="content-area">
                <div class="jc-loading jc-loading--block" role="status"><span class="jc-spinner" aria-hidden="true"></span>Loading dashboard…</div>
            </div>
        </div>
    </main>


<?php
// Modal data — available to all inline modal HTML below
$_modal_db = Database::getInstance();
$_modal_branches = $_modal_db->query("SELECT branch_id,branch_name FROM branches ORDER BY branch_name")->resultSet();
$_modal_plans    = $_modal_db->query("SELECT pc.linked_plan_id AS plan_id, pc.name AS plan_name, pc.amount AS price
                                       FROM payment_configurations pc
                                       WHERE pc.is_active=1 AND pc.linked_plan_id IS NOT NULL
                                       ORDER BY pc.display_order ASC, pc.amount ASC")->resultSet();
// Make available as $branches and $plans for modal templates
$branches = $_modal_branches;
$plans    = $_modal_plans;
?>

<!-- ================================================================
     PERMANENT MODALS — loaded once, never destroyed by AJAX
     All modals from branches, members, trainers, admins live here.
     Child pages call showModal('modalId') to open them.
     ================================================================ -->

<!-- AUDIT DETAIL (audit_trail.php → openAuditDetail) -->
<div class="modal fade" id="auditDetailModal" tabindex="-1" aria-hidden="true" aria-labelledby="auditDetailTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="auditDetailTitle">Audit detail</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="auditDetailBody"></div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- ══ MEMBERS MODALS ══ -->

<!-- VIEW MEMBER MODAL — shared master-template partial (same IDs as BA) -->
<?php include __DIR__ . '/../includes/ui_modals/member_view.php'; ?>






<script>
// View Member (any PM page): the shared master-template modal, rendered from the row object.
window.openViewMemberModal = function (m) {
    if (!m) return;
    jcRenderMemberView(m, {});
    jcShowMemberView();
};
</script>

<!-- ══ TRAINERS MODALS ══ -->
<!-- VIEW TRAINER + SCHEDULE — shared master-template partial (same IDs as BA) -->
<?php include __DIR__ . '/../includes/ui_modals/trainer_view.php'; ?>

<!-- FEEDBACK & RATINGS: EXPORT GYM SENTIMENT (opened by gym_sentiment.php — pmsOpenExport / fiDownloadGymExport in includes/pm_sentiment_tools.php) -->
<div class="modal fade" id="fiExportModal" tabindex="-1" aria-hidden="true" aria-labelledby="fiExportTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="fiExportTitle">Export gym sentiment report</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body">
        <p class="jc-help">Downloads a formatted Excel workbook: this week / this month / selected-period summary,
            an 8-week and a 12-month sentiment trend, and the full negative &amp; positive written feedback.</p>
        <hr class="jc-divider">
        <div class="jc-form-grid jc-form-grid--1">
          <div class="jc-form-group">
            <span class="jc-label">Branch</span>
            <div id="fiExportBranchLabel">All Branches</div>
          </div>
          <div class="jc-form-group">
            <label class="jc-label" for="fiExportPeriod">Feedback detail period</label>
            <select id="fiExportPeriod" class="jc-input" onchange="fiExportPeriodChanged()">
                <option value="this_week">This Week</option>
                <option value="this_month">This Month</option>
                <option value="last_3_months" selected>Last 3 Months</option>
                <option value="last_6_months">Last 6 Months</option>
                <option value="last_12_months">Last 12 Months</option>
                <option value="this_year">This Year</option>
                <option value="all_time">All Time</option>
                <option value="custom">Custom Range&hellip;</option>
            </select>
            <p class="jc-help">Scopes the KPI summary and the Negative/Positive Feedback sheets. The Weekly and Monthly Trend sheets always show the last 8 weeks / 12 months for context.</p>
          </div>
        </div>
        <div class="jc-form-grid" id="fiExportCustomRange" style="display:none;">
          <div class="jc-form-group">
            <label class="jc-label" for="fiExportFrom">From</label>
            <input type="date" id="fiExportFrom" class="jc-input">
          </div>
          <div class="jc-form-group">
            <label class="jc-label" for="fiExportTo">To</label>
            <input type="date" id="fiExportTo" class="jc-input">
          </div>
        </div>
      </div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="jc-btn jc-btn--primary" onclick="fiDownloadGymExport()"><i class="fa-solid fa-download" aria-hidden="true"></i>Download Excel report</button>
      </div>
    </div>
  </div>
</div>

<script>
// PM trainers list rows → shared trainer modals
window.openViewTrainer = function (t) { jcOpenTrainerView(t); };
window.openSchedule = function (t) { jcOpenTrainerSchedule(t.trainer_id, ((t.first_name || '') + ' ' + (t.last_name || '')).trim()); };
</script>
<!-- Branch managers (formerly the Branch Admins page + its edit modal) are managed in branches.php -->
<!-- ══ PAYMENTS MODALS ══ -->
<?php require_once '../includes/ui_adjust.php'; echo jcAdjustAssets();   // "Discount or extra charge" (Process / Verify payment) ?>

<!-- PROCESS PAYMENT MODAL -->
<div class="modal fade" id="processPaymentModal" tabindex="-1" aria-hidden="true" aria-labelledby="processPaymentTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="processPaymentTitle">Process payment</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="processPaymentForm" onsubmit="submitPaymentForm(event,this)"><?php echo csrf_field(); ?>
        <div class="jc-modal-body">
          <div class="jc-section-title">Member</div>
          <div class="jc-form-grid jc-form-grid--1">
            <div class="jc-form-group">
              <label class="jc-label" for="pp_member_id">Member <span class="jc-required">*</span></label>
              <select class="jc-input" name="member_id" id="pp_member_id" required onchange="onMemberSelect(this)">
                <option value="">Loading members…</option>
              </select>
            </div>
            <div id="pp_member_info" class="jc-alert jc-alert--info" style="display:none;">
              <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
              <div>Plan: <strong id="pp_info_plan">—</strong> · Branch: <strong id="pp_info_branch">—</strong> · Default: <strong id="pp_info_price">—</strong></div>
            </div>
          </div>
          <hr class="jc-divider">
          <div class="jc-section-title">Payment details</div>
          <div class="jc-form-grid">
            <div class="jc-form-group">
              <label class="jc-label" for="pp_plan_id">Membership plan <span class="jc-required">*</span></label>
              <select class="jc-input" name="plan_id" id="pp_plan_id" required onchange="onPlanSelect(this)">
                <option value="">Loading plans…</option>
              </select>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="pp_amount">Amount (₱) <span class="jc-required">*</span></label>
              <input type="number" class="jc-input" name="amount" id="pp_amount" min="0" step="0.01" placeholder="0.00" required readonly>
              <p class="jc-help" id="pp_amount_help">The plan's price, with any discount or extra charge below.</p>
            </div>
            <div class="jc-form-group jc-full-width">
              <div class="jc-alert jc-alert--info" id="pp_contract" hidden></div>
              <?= jcAdjustFields('ppAdj') ?>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="pp_method">Payment method <span class="jc-required">*</span></label>
              <select class="jc-input" name="payment_method" id="pp_method" required onchange="togglePpRef(this.value)">
                <option value="GCash">GCash</option>
                <option value="Bank Transfer">Bank Transfer</option>
                <option value="Credit Card">Credit Card</option>
                <option value="Debit Card">Debit Card</option>
              </select>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="pp_date">Payment date <span class="jc-required">*</span></label>
              <input type="date" class="jc-input" name="payment_date" id="pp_date" required>
            </div>
            <div class="jc-form-group" id="pp_ref_group" style="display:flex;">
              <label class="jc-label" for="pp_reference">Reference no. / card approval code <span class="jc-required">*</span></label>
              <input type="text" class="jc-input" name="reference_number" id="pp_reference" placeholder="e.g. GCash ref #" required>
            </div>
            <div class="jc-form-group">
              <label class="jc-label" for="pp_proof">Proof of payment</label>
              <input type="file" class="jc-input" name="proof_of_payment" id="pp_proof" accept=".jpg,.jpeg,.png,.pdf">
              <p class="jc-help">Required for GCash and Bank Transfer.</p>
            </div>
            <div class="jc-form-group jc-full-width">
              <label class="jc-label" for="pp_notes">Notes</label>
              <input type="text" class="jc-input" name="notes" id="pp_notes" placeholder="Optional notes">
            </div>
          </div>
          <hr class="jc-divider">
          <label class="jc-check"><input type="checkbox" name="payment_confirmed" value="1" class="form-check-input" required>
            <span><strong>I checked this payment in the GCash/bank account.</strong><br><span class="jc-help">The member is set to Active and the payment is recorded immediately.</span></span></label>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" id="pp_submit_btn" class="jc-btn jc-btn--primary">Process payment</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- VIEW PAYMENT MODAL — shared master-template partial -->
<?php include __DIR__ . '/../includes/ui_modals/payment_view.php'; ?>

<!-- VERIFY PAYMENT MODAL -->
<div class="modal fade" id="verifyPaymentModal" tabindex="-1" aria-hidden="true" aria-labelledby="verifyPaymentTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="verifyPaymentTitle">Verify payment</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <form id="verifyPaymentForm" onsubmit="submitVerifyForm(event,this)"><?php echo csrf_field(); ?>
        <input type="hidden" name="payment_id" id="vp_payment_id">
        <div class="jc-modal-body">
          <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>This payment will be marked <strong>Completed</strong>.</div></div>
          <hr class="jc-divider">
          <dl class="jc-detail-grid">
            <div class="jc-detail-field"><dt class="jc-detail-label">Receipt</dt><dd class="jc-detail-value" id="vp_receipt">—</dd></div>
            <div class="jc-detail-field"><dt class="jc-detail-label">Member</dt><dd class="jc-detail-value" id="vp_member">—</dd></div>
            <div class="jc-detail-field"><dt class="jc-detail-label">Method</dt><dd class="jc-detail-value" id="vp_method">—</dd></div>
            <div class="jc-detail-field"><dt class="jc-detail-label">Amount</dt><dd class="jc-detail-value" id="vp_amount">—</dd></div>
            <div class="jc-detail-field"><dt class="jc-detail-label">Reference</dt><dd class="jc-detail-value" id="vp_ref">—</dd></div>
            <div class="jc-detail-field"><dt class="jc-detail-label">Proof</dt><dd class="jc-detail-value" id="vp_proof">—</dd></div>
          </dl>
          <div id="vp_adj_wrap"><?= jcAdjustFields('vpAdj') ?></div>
          <hr class="jc-divider">
          <label class="jc-check"><input type="checkbox" name="payment_confirmed" value="1" id="vp_confirmed" class="form-check-input" required>
            <span><strong>I checked this payment in the GCash/bank account.</strong><br><span class="jc-help">Verifying marks it Completed and activates / extends the membership.</span></span></label>
        </div>
        <div class="jc-modal-footer">
          <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" id="vp_submit_btn" class="jc-btn jc-btn--primary"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Verify payment</button>
        </div>
      </form>
    </div>
  </div>
</div>



<!-- ================================================================
     HOMEPAGE BUILDER MODAL - Permanent modal for block editing
     ================================================================ -->
<div class="modal fade" id="pbBlockModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title">
                    <i class="fas fa-edit me-2"></i>
                    <span id="pbModalTitle">Edit Block</span>
                </div>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="jc-modal-body pb-modal-body" id="pbModalBody">
                <!-- Filled dynamically -->
            </div>
            <div class="jc-modal-footer" style="justify-content:space-between;align-items:center;">
                <span style="font-size:.75rem;color:var(--text-muted);">
                    <i class="fas fa-info-circle me-1"></i>Saving stores a draft. Click Publish to go live.
                </span>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="jc-btn jc-btn--red" id="pbSaveBtn" onclick="window.pbSaveBlock && pbSaveBlock(this)">
                        <i class="fas fa-save me-1"></i> Save Draft
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.pb-modal-body { padding: 24px; max-height: 72vh; overflow-y: auto; }
.pb-field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.pb-field-grid .span-2 { grid-column: 1 / -1; }
.pb-field { display: flex; flex-direction: column; gap: 4px; }
.pb-label { font-size: .8rem; font-weight: 600; color: var(--text); }
.pb-input, .pb-select, .pb-textarea {
    border: 1px solid var(--border);
    border-radius: var(--radius-xs);
    padding: 8px 11px;
    font-size: .875rem;
    background: var(--surface);
    color: var(--text);
    width: 100%;
    transition: border-color var(--transition);
}
.pb-input:focus, .pb-select:focus, .pb-textarea:focus {
    outline: none;
    border-color: var(--red);
    box-shadow: 0 0 0 3px rgba(220,53,69,.1);
}
.pb-textarea { resize: vertical; min-height: 80px; }
.pb-hint { font-size: .72rem; color: var(--text-muted); margin-top: 2px; }
.pb-quill-wrap { border: 1px solid var(--border); border-radius: var(--radius-xs); overflow: hidden; }
.pb-quill-wrap .ql-toolbar { background: var(--surface-2); border: none; border-bottom: 1px solid var(--border); padding: 6px 8px; }
.pb-quill-wrap .ql-container { border: none; font-size: .875rem; background: var(--surface); color: var(--text); min-height: 80px; }
.pb-quill-wrap .ql-editor { min-height: 80px; color: var(--text); }
.pb-sub-list { display: flex; flex-direction: column; gap: 8px; margin-top: 8px; }
.pb-sub-card {
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: var(--radius-xs);
    padding: 10px 12px;
    display: flex;
    align-items: flex-start;
    gap: 8px;
}
.pb-sub-card .pb-drag-handle { margin-top: 2px; cursor: grab; }
.pb-sub-fields { flex: 1; display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.pb-sub-fields.cols-1 { grid-template-columns: 1fr; }
.pb-sub-remove {
    color: var(--text-muted);
    background: none;
    border: none;
    cursor: pointer;
    padding: 2px 5px;
    font-size: .85rem;
    transition: color var(--transition);
    flex-shrink: 0;
}
.pb-sub-remove:hover { color: var(--jc-brand); }
.pb-sub-add-btn {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: .82rem;
    color: var(--red);
    background: var(--red-soft);
    border: 1px dashed var(--red-mid);
    border-radius: var(--radius-xs);
    padding: 7px 12px;
    cursor: pointer;
    transition: var(--transition);
    margin-top: 4px;
    width: 100%;
}
.pb-sub-add-btn:hover { background: var(--red-mid); }
.pb-media-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
    gap: 6px;
    max-height: 200px;
    overflow-y: auto;
    border: 1px solid var(--border);
    border-radius: var(--radius-xs);
    padding: 7px;
    background: var(--surface-2);
}
.pb-media-thumb {
    aspect-ratio: 1;
    border-radius: 4px;
    overflow: hidden;
    cursor: pointer;
    border: 2px solid transparent;
    transition: border-color var(--transition);
    position: relative;
}
.pb-media-thumb:hover, .pb-media-thumb.selected { border-color: var(--red); }
.pb-media-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.pb-media-thumb.selected::after {
    content: '✓';
    position: absolute;
    inset: 0;
    background: rgba(var(--jc-brand-rgb), .5);
    color: var(--jc-on-color);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.1rem;
    font-weight: 700;
}
.pb-media-path {
    font-size: .71rem;
    font-family: monospace;
    background: var(--surface-2);
    padding: 4px 8px;
    border-radius: 4px;
    color: var(--text-muted);
    margin-top: 4px;
    word-break: break-all;
}
</style>

</div>

<script>
    // ─── Toast: pages still calling showNotification() get the shared jcToast ───
    function showNotification(message, type) { jcToast(message, type || 'info'); }

    // ─── Loader ──────────────────────────────────────────
    function showLoading() { document.getElementById('loader').style.display = 'block'; }
    function hideLoading() { document.getElementById('loader').style.display = 'none'; }

    // ════════════════════════════════════════════════════════
    // MODAL SYSTEM
    // Modals now live permanently in dashboard.php, outside
    // #content-area. AJAX never touches them. No backdrop
    // issues possible — dispose/hide are not needed at all.
    // ════════════════════════════════════════════════════════

    function showModal(id) {
        var el = document.getElementById(id);
        if (!el) { console.warn('[JCF] showModal: not found:', id); return; }
        bootstrap.Modal.getOrCreateInstance(el).show();
    }

    function hideModal(id) {
        var el = document.getElementById(id);
        if (!el) return;
        var inst = bootstrap.Modal.getInstance(el);
        if (inst) inst.hide();
    }

    // Safety net: clean body state after any modal closes
    document.addEventListener('hidden.bs.modal', function() {
        if (!document.querySelector('.modal.show')) {
            document.querySelectorAll('.modal-backdrop').forEach(function(e) { e.remove(); });
            document.body.classList.remove('modal-open');
            document.body.style.overflow = '';
            document.body.style.paddingRight = '';
        }
    });

    // Compat stubs — no longer needed but kept for safety
    function cleanupModals()    {}
    function destroyAllModals() {}
    function initModals()       {}

    // ─── loadContent ─────────────────────────────────────
    // Modals are outside #content-area so we never need to
    // dispose anything before swapping page content.
    // ── Session-expired notice: overlay + redirect to login ──
    window.jcSessionExpired = function(loginUrl) {
        if (window._jcSessExpShown) return; // once
        window._jcSessExpShown = true;
        // the reason travels as login.php?message=… (Auth::enforceAccountActive)
        var why = (String(loginUrl).match(/[?&]message=([a-z_]+)/) || [])[1];
        var says = why === 'access_changed' ? ['Access updated', 'A Project Manager changed your access. Please log in again to continue.', 'fa-user-shield']
                 : why === 'deactivated'    ? ['Account switched off', 'Your account was switched off, so you were signed out.', 'fa-user-slash']
                 : ['Session expired', 'You were signed out due to inactivity. Please log in to continue.', 'fa-clock'];
        jcAlert({ title: says[0], text: says[1], icon: says[2], variant: 'warning', confirmText: 'Log in' })
            .then(function () { window.location.href = loginUrl; });
        setTimeout(function(){ window.location.href = loginUrl; }, 3000); // auto-redirect after 3s
    };

    function loadContent(url, pageTitle) {
        showLoading();

        // One active-state rule for the whole sidebar (assets/js/jc-ui.js):
        // exactly one item highlighted, its group opened.
        if (window.jcNavActivate) jcNavActivate(url);

        // #headerTitle stays fixed to the org name — only the browser tab
        // title still reflects the current page.
        if (pageTitle) {
            document.title = pageTitle + ' - JC Fitness';
        }

        var contentArea = document.getElementById('content-area');
        var spinner     = document.getElementById('contentSpinner');
        contentArea.style.opacity = '0';
        // NOTE: Do NOT set transform here — it creates a stacking context that
        // traps Bootstrap modal backdrops behind #content-area (gray screen bug).
        spinner.style.display = 'block';

        // Cache-buster: loadContent fetches PHP fragments (e.g. page_builder.php)
        // with no version param, so a swapped file can be served stale from cache.
        // Append a timestamp so every panel load fetches the current file.
        var _cbUrl = url + (url.indexOf('?') > -1 ? '&' : '?') + '_t=' + Date.now();
        fetch(_cbUrl)
            .then(function(r) {
                // Session-death guard: if the fragment request got redirected
                // (requireRole → login.php after session timeout), don't inject
                // the login page into the content area — take the whole app there.
                if (r.redirected) { jcSessionExpired(r.url); return Promise.reject(new Error('redirected')); }
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function(html) {
                contentArea.innerHTML = html;
                spinner.style.display = 'none';
                hideLoading();

                // Re-execute inline <script> tags
                contentArea.querySelectorAll('script').forEach(function(old) {
                    var s = document.createElement('script');
                    if (old.src) { s.src = old.src; s.async = false; }
                    else         { s.textContent = old.textContent; }
                    old.parentNode.replaceChild(s, old);
                });

                requestAnimationFrame(function() {
                    contentArea.style.transition = 'opacity .28s ease, transform .28s ease';
                    contentArea.style.opacity    = '1';
                    contentArea.style.transform  = 'translateY(0)';
                });
                window.scrollTo(0, 0);
            })
            .catch(function(err) {
                contentArea.innerHTML =
                    '<div class="jc-empty"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>' +
                    '<p class="jc-empty-title">Failed to load content</p><p class="jc-empty-text">' + jcEsc(err.message) + '</p></div>';
                spinner.style.display = 'none';
                hideLoading();
                contentArea.style.opacity   = '1';
                contentArea.style.transform = 'translateY(0)';
            });
    }

    // ─── Sidebar (includes/ui_sidebar.php + jc-ui.js): item clicks load the
    // page and close the mobile drawer; the Members group toggles in place ───
    jcSidebarInit({ navigate: function (url, title) { loadContent(url, title); }, initial: 'dashboard_content.php' });
    function closeSidebar() { jcSidebarClose(); }

    // ─── Initial load ─────────────────────────────────────
    document.addEventListener('DOMContentLoaded', function() {
        setTimeout(function() { loadContent('dashboard_content.php', 'Dashboard'); }, 80);
    });

    // ─── Shared chart palette ──────────────────────────────
    // One categorical color order for every pie/doughnut/multi-series chart
    // across the PM section (Payments, Analytics, Reports, Feedback
    // Intelligence) so the same slot always means the same color no matter
    // which page you're on. Chosen to stay legible on both light and dark
    // surfaces — no pale pastels, nothing near-black.

    // ─── Dark mode: handled by assets/js/jc-ui.js (one "jcf-theme" key, #themeToggle) ───

    // ─── Logout: [data-jc-logout] (sidebar) → jcLogout() in jc-ui.js ───

    // ─── Global exports for child pages ──────────────────

    // ════════════════════════════════════════════════════════
    // UNIVERSAL MODAL FORM SUBMIT
    // Handles every modal form: fetch POST → close modal →
    // reload the correct page via loadContent (no full reload).
    //
    // Parameters:
    //   e          – submit Event
    //   form       – the <form> element
    //   action     – PHP file to POST to  e.g. 'branches.php'
    //   pageTitle  – sidebar title        e.g. 'Branches'
    //   modalId    – modal to close after success
    // ════════════════════════════════════════════════════════
    function submitModalForm(e, form, action, pageTitle, modalId) {
        e.preventDefault();
        

        // Disable the submit button and show its spinner (width unchanged)
        var btn = form.querySelector('[type="submit"]');
        if (btn) jcBtnLoading(btn, true);

        var data = new FormData(form);
        // FormData(form) leaves out the clicked submit button, but the page's POST handler
        // keys on its name (e.g. isset($_POST['edit_admin'])) — send it too.
        if (e.submitter && e.submitter.name) data.append(e.submitter.name, e.submitter.value || '1');

        fetch(action, { method: 'POST', body: data })
            .then(function(r) { return r.text(); })
            .then(function(html) {
                // Show the page's own success / error message (its .jc-alert) as a toast
                var parsed = new DOMParser().parseFromString(html, 'text/html');
                var bad = parsed.querySelector('.jc-alert--danger'), ok = parsed.querySelector('.jc-alert--success');
                if (bad) { jcToast(bad.textContent.trim(), 'error'); return; }
                if (ok) jcToast(ok.textContent.trim(), 'success');

                var modalEl = document.getElementById(modalId);
                if (modalEl) modalEl._jcSubmitted = true;
                var inst = modalEl ? bootstrap.Modal.getInstance(modalEl) : null;
                if (inst) inst.hide();

                // Reset the form
                form.reset();

                // Refresh the page in place when it's a live page (keeps its search, filters,
                // sort and page); otherwise reload its content
                var live = document.querySelector('#content-area [data-jc-live]');
                if (live && (live.getAttribute('data-jc-url') || '').split('?')[0] === action.split('?')[0]
                    && window.jcLiveRefresh && jcLiveRefresh(live)) return;
                if (typeof loadContent === 'function') {
                    loadContent(action, pageTitle);
                }
            })
            .catch(function(err) {
                console.error('Form submit error:', err);
                jcToast('Something went wrong. Please try again.', 'error');
            })
            .finally(function() {
                if (btn) jcBtnLoading(btn, false);
            });
    }

    window.submitModalForm = submitModalForm;
// ============================================
// AUDIT DETAIL MODAL - opened from audit_trail.php's Activity Log
// (the Reports page's old Audit Trail tab was retired into that page)
// ============================================
window.openAuditDetail = function(auditId, actionLabel) {
    var modalEl = document.getElementById('auditDetailModal');
    if (!modalEl) return;
    var D = window.jcDetail, body = document.getElementById('auditDetailBody');
    document.getElementById('auditDetailTitle').textContent = 'Audit detail';
    body.innerHTML = D.loading('Loading details…');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();

    // old_data / new_data are JSON objects → one field per key (raw text if not JSON)
    function changes(jsonStr, title, icon) {
        if (!jsonStr) return '';
        var fields;
        try {
            var obj = JSON.parse(jsonStr);
            fields = Object.keys(obj).map(function (k) {
                var v = obj[k];
                return { label: k.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); }),
                         value: v === null || v === undefined ? '' : (typeof v === 'object' ? JSON.stringify(v) : String(v)), wrap: true, empty: '—' };
            });
        } catch (e) { fields = [{ label: 'Data', value: jsonStr, full: true, wrap: true }]; }
        return D.section(title, icon, D.grid(fields));
    }

    fetch('audit_trail.php?ajax=detail&id=' + auditId)
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.success || !data.row) { body.innerHTML = D.error('Record not found.'); return; }
            var r = data.row;
            body.innerHTML =
                '<div class="jc-detail-head"><div class="jc-detail-name">' + D.esc(actionLabel || r.action || 'Audit entry') + '</div><div class="jc-detail-code">#' + D.esc(auditId) + '</div></div>' +
                D.section('Event', 'fa-clock-rotate-left', D.grid([
                    { label: 'Timestamp', value: r.created_at ? jcFormat.dateTime(r.created_at) : '' },
                    { label: 'Performed by', value: r.performed_by || 'System' },
                    { label: 'Email', value: r.email },
                    { label: 'Role', value: r.role_name },
                    { label: 'Branch', value: r.branch_name },
                    { label: 'Table', value: r.table_name },
                    { label: 'Record ID', value: r.record_id ? '#' + r.record_id : '' },
                    { label: 'IP address', value: r.ip_address }
                ])) +
                changes(r.old_data, 'Before changes', 'fa-clock-rotate-left') +
                changes(r.new_data, 'After changes', 'fa-pen-to-square');
        })
        .catch(function() { body.innerHTML = D.error('Network error. Please try again.'); });
};

    // ════════════════════════════════════════════════════════
    // PAYMENT MODAL JS
    // ════════════════════════════════════════════════════════

    // Populate member + plan dropdowns on modal open (always fresh data)
    var _ppMembers = {};   // member_id => row (with the contract lock, if any)
    document.getElementById('processPaymentModal').addEventListener('show.bs.modal', function() {
        // Set today's date
        document.getElementById('pp_date').value = new Date().toISOString().split('T')[0];
        document.getElementById('pp_member_info').style.display = 'none';
        document.getElementById('pp_ref_group').style.display   = 'flex';
        document.getElementById('pp_contract').hidden = true;
        if (ppAdjCtl()) ppAdjCtl().reset();

        // Load members
        fetch('dashboard.php?ajax=payment_data&type=members')
            .then(function(r){ return r.json(); })
            .then(function(data) {
                var sel = document.getElementById('pp_member_id');
                sel.innerHTML = '<option value="">Select a member</option>';
                _ppMembers = {};
                data.forEach(function(m) {
                    _ppMembers[m.member_id] = m;
                    var opt = document.createElement('option');
                    opt.value = m.member_id;
                    opt.dataset.planId   = m.membership_plan_id;
                    opt.dataset.planName = m.plan_name || '';
                    opt.dataset.price    = m.price || 0;
                    opt.dataset.branch   = m.branch_name || '';
                    opt.dataset.status   = m.membership_status;
                    opt.textContent = m.full_name + ' — ' + (m.branch_name || 'No Branch') + ' (' + m.membership_status + ')';
                    sel.appendChild(opt);
                });
            })
            .catch(function() {
                document.getElementById('pp_member_id').innerHTML =
                    '<option value="">Could not load members</option>';
            });

        // Load plans (on sale, regular — includes/plan_pricing.php)
        fetch('dashboard.php?ajax=payment_data&type=plans')
            .then(function(r){ return r.json(); })
            .then(function(data) {
                var sel = document.getElementById('pp_plan_id');
                sel.innerHTML = '<option value="">Select a plan</option>';
                data.forEach(function(p) {
                    var opt = document.createElement('option');
                    opt.value = p.plan_id;
                    opt.dataset.price = p.price;
                    opt.dataset.term  = p.term || '';
                    opt.textContent = p.plan_name + ' — ' + jcFormat.money(p.price) + (p.term ? ' · ' + p.term : '');
                    sel.appendChild(opt);
                });
            });
    });

    // The member's monthly contract still running: the payment is its next month at the locked rate
    function ppLock() { var id = document.getElementById('pp_member_id').value; return id && _ppMembers[id] ? _ppMembers[id].lock : null; }
    function onMemberSelect(sel) {
        var opt = sel.selectedOptions[0];
        if (!opt || !opt.value) {
            document.getElementById('pp_member_info').style.display = 'none';
            document.getElementById('pp_contract').hidden = true;
            return;
        }
        document.getElementById('pp_info_plan').textContent   = opt.dataset.planName || '—';
        document.getElementById('pp_info_branch').textContent = opt.dataset.branch   || '—';
        document.getElementById('pp_info_price').textContent  = opt.dataset.price ? jcFormat.money(opt.dataset.price) : '—';
        document.getElementById('pp_member_info').style.display = 'flex';

        var lock = ppLock(), note = document.getElementById('pp_contract');
        note.hidden = !lock;
        if (lock) note.innerHTML = '<i class="fa-solid fa-file-signature" aria-hidden="true"></i><div><strong>' + jcEsc(lock.name) + ' — ' + lock.paid + ' of ' + lock.months + ' months paid</strong><br>'
            + 'Until ' + jcEsc(jcFormat.date(lock.end)) + ' each payment is this contract\'s month at ' + jcEsc(jcFormat.money(lock.rate)) + '.</div>';
        // Auto-select the plan: the contract's, else the member's own when it's still sold
        var planSel = document.getElementById('pp_plan_id'), want = String(lock ? lock.planId : opt.dataset.planId);
        planSel.selectedIndex = 0;
        for (var i = 0; i < planSel.options.length; i++) {
            planSel.options[i].disabled = !!(lock && planSel.options[i].value && planSel.options[i].value !== want);
            if (planSel.options[i].value === want) planSel.selectedIndex = i;
        }
        ppSyncAmount();
    }

    function onPlanSelect(sel) { ppSyncAmount(); }

    // Discount / extra charge on Process payment (includes/ui_adjust.php): the amount = the price
    // (the contract's rate while it runs) with the discount taken off or the extra charge added.
    // payments.php checks exactly that; the PM has no discount cap, a reason is required.
    function ppAdjCtl() {
        var el = document.getElementById('ppAdj');
        if (!el || !window.jcAdjust) return null;
        return el._jcAdj || jcAdjust.bind(el, { lines: [], paid: null, capPct: null, for: 'membership', onChange: function (s) {
            document.getElementById('pp_amount').value = s.expected !== null ? s.expected.toFixed(2) : '';
        } });
    }
    function ppSyncAmount() {
        var planOpt = document.getElementById('pp_plan_id').selectedOptions[0], lock = ppLock();
        var price = planOpt && planOpt.value ? (lock && String(lock.planId) === planOpt.value ? Number(lock.rate) : parseFloat(planOpt.dataset.price)) : null;
        var ctl = ppAdjCtl();
        if (ctl) ctl.set({ lines: price === null ? [] : [{ label: planOpt.textContent.split(' — ')[0], sub: lock ? 'Contract rate' : (planOpt.dataset.term || ''), amount: price }] });
        if (price === null) { document.getElementById('pp_amount').value = ''; return; }
        var s = ctl ? ctl.get() : { expected: price };
        document.getElementById('pp_amount').value = (s.expected !== null ? s.expected : price).toFixed(2);
    }

    function togglePpRef(method) {
        var needs = ['GCash','Bank Transfer','Credit Card','Debit Card'].indexOf(method) !== -1;
        document.getElementById('pp_ref_group').style.display = needs ? 'flex' : 'none';
    }

    function openViewPayment(p) { jcRenderPaymentView(p); }

    // p (optional): {method, amount, reference, proof, lines, pt, adj, adjReason} — the dialog's breakdown
    // (includes/ui_adjust.php) checks the amount paid against the price parts ± a discount / extra charge
    var _vpAdj = null;
    function openVerifyPayment(paymentId, receipt, memberName, p) {
        p = p || {};
        document.getElementById('vp_payment_id').value    = paymentId;
        document.getElementById('vp_receipt').textContent  = receipt;
        document.getElementById('vp_member').textContent   = memberName;
        document.getElementById('vp_method').textContent   = p.method || '—';
        document.getElementById('vp_amount').textContent   = p.amount != null ? jcFormat.money(p.amount) : '—';
        document.getElementById('vp_ref').textContent      = p.reference || '—';
        var pr = document.getElementById('vp_proof'); pr.textContent = '—';
        if (p.proof) { pr.textContent = ''; var a = document.createElement('a'); a.href = p.proof; a.target = '_blank'; a.rel = 'noopener'; a.textContent = 'Open proof'; pr.appendChild(a); }
        document.getElementById('vp_confirmed').checked = false;
        var btn = document.getElementById('vp_submit_btn'), wrap = document.getElementById('vp_adj_wrap');
        wrap.hidden = !p.lines || !window.jcAdjust;
        btn.disabled = false;
        _vpAdj = p.lines && window.jcAdjust ? jcAdjust.bind(document.getElementById('vpAdj'), {
            lines: p.lines, paid: p.amount, capPct: null, for: p.pt ? 'pt' : 'membership', value: p.adj, reason: p.adjReason, discountId: p.discountId,
            noPriceText: 'This plan is no longer sold, so the amount can\'t be checked. Put the plan back on sale in Settings, or have the branch reject the payment.',
            onChange: function (s) { btn.disabled = !(s.matches && !s.error); }
        }) : null;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('verifyPaymentModal')).show();
    }
    function vpSync() { if (_vpAdj) _vpAdj.render(); }

    // Process / verify answer JSON (X-Requested-With): show a refusal, reload on success.
    function _payResult(res, modalId, form) {
        if (!res.success) { jcAlert({ title: 'Not saved', text: res.message || 'Please check the payment.', variant: 'warning' }); return; }
        var el = document.getElementById(modalId);
        if (el) el._jcSubmitted = true;
        bootstrap.Modal.getOrCreateInstance(el).hide();
        if (form) form.reset();
        jcToast(res.message || 'Saved.', 'success');
        // On the Payments page: refresh its current filtered view in place; elsewhere open Payments
        if (window.jcLiveRefresh && jcLiveRefresh('payments')) return;
        if (typeof loadContent === 'function') loadContent('payments.php', 'Payments');
    }

    function _paySubmit(form, btnId, flag, modalId, onSuccess) {
        var btn = document.getElementById(btnId);
        jcBtnLoading(btn, true);
        var data = new FormData(form);
        data.append(flag, '1');
        fetch('payments.php', {method:'POST', body:data, headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(r){ return r.json(); })
            .then(function(res) {
                if (res.success && onSuccess) onSuccess();
                _payResult(res, modalId, modalId === 'processPaymentModal' ? form : null);
            })
            .catch(function() { jcToast('Something went wrong. Please try again.', 'error'); })
            .finally(function() { jcBtnLoading(btn, false); });
    }
    // a discount / extra charge needs an amount within the rules and its reason
    function _adjProblem(ctl, rootId) {
        var s = ctl ? ctl.get() : null;
        if (!s) return false;
        if (s.error) { jcToast(s.error, 'error'); if (ctl.focus) ctl.focus(); return true; }
        if (s.needsReason) { jcToast('Enter the reason for the ' + (s.kind === 'discount' ? 'discount' : 'extra charge') + '.', 'error'); if (ctl.focus) ctl.focus(); return true; }
        return false;
    }

    function submitPaymentForm(e, form) {
        e.preventDefault();
        if (_adjProblem(ppAdjCtl(), 'ppAdj')) return;
        _paySubmit(form, 'pp_submit_btn', 'process_payment', 'processPaymentModal', function () {
            document.getElementById('pp_member_info').style.display = 'none';
            document.getElementById('pp_contract').hidden = true;
            if (ppAdjCtl()) ppAdjCtl().reset();
        });
    }

    function submitVerifyForm(e, form) {
        e.preventDefault();
        if (_adjProblem(_vpAdj, 'vpAdj')) return;
        _paySubmit(form, 'vp_submit_btn', 'verify_payment', 'verifyPaymentModal', null);
    }



    window.openViewPayment    = openViewPayment;
    window.openVerifyPayment  = openVerifyPayment;
    window.onMemberSelect     = onMemberSelect;
    window.onPlanSelect       = onPlanSelect;
    window.togglePpRef        = togglePpRef;
    window.ppSyncAmount       = ppSyncAmount;
    window.vpSync             = vpSync;
    window.submitPaymentForm  = submitPaymentForm;
    window.submitVerifyForm   = submitVerifyForm;

    window.loadContent      = loadContent;
    window.showModal        = showModal;
    window.hideModal        = hideModal;
    window.showNotification = showNotification;
    window.showLoading      = showLoading;
    window.hideLoading      = hideLoading;
    window.cleanupModals    = cleanupModals;
    window.destroyAllModals = destroyAllModals;
    window.initModals       = initModals;

    // ─── Notification bell ───────────────────────────────────────
    // Panel HTML comes from notifications_api.php (same rows as Communications ›
    // Inbox). Opening a row marks it read, then goes to its page. Polls every
    // 60s — only while the tab is visible and the PM was active in the last 50
    // minutes, because every request refreshes the session and an idle PM must
    // still time out (SESSION_TIMEOUT = 1h).
    (function () {
        var API = 'notifications_api.php', CSRF = <?= json_encode(csrf_token()) ?>;
        var dd = document.getElementById('notifDropdown'), badge = document.getElementById('notifBadge'), btn = document.getElementById('notifBellBtn');
        if (!dd) return;
        var st = { unread: <?= (int)$pm_pulse['unread'] ?>, latest: <?= (int)$pm_pulse['latest'] ?>, active: Date.now() };

        function api(method, params) {
            var url = API, opts = { method: method, credentials: 'same-origin' };
            if (method === 'GET') {
                url += '?' + new URLSearchParams(params).toString() + '&_t=' + Date.now();
            } else {
                var fd = new FormData();
                Object.keys(params).forEach(function (k) { fd.append(k, params[k]); });
                fd.append('csrf_token', CSRF);
                opts.body = fd;
            }
            return fetch(url, opts).then(function (r) {
                if (r.status === 401 || r.redirected) { jcSessionExpired('../login.php'); throw new Error('expired'); }
                return r.json();
            });
        }
        function setBadge(n) {
            st.unread = Math.max(0, n | 0);
            if (badge) {
                badge.style.display = st.unread > 0 ? '' : 'none';
                badge.textContent = st.unread > 9 ? '9+' : String(st.unread);
            }
            var chip = document.getElementById('notifNewChip');
            if (chip) { chip.textContent = st.unread + ' new'; chip.hidden = st.unread <= 0; }
            var all = dd.querySelector('.notif-dd-markall');
            if (all) all.hidden = st.unread <= 0;
            if (btn) btn.setAttribute('aria-label', st.unread ? 'Notifications, ' + st.unread + ' unread' : 'Notifications');
        }
        function render(d) {
            if (!d || !d.success) return;
            var list = dd.querySelector('.notif-dd-list'), top = list ? list.scrollTop : 0;
            dd.innerHTML = d.html;
            list = dd.querySelector('.notif-dd-list'); if (list) list.scrollTop = top;
            st.latest = d.latest;
            setBadge(d.unread);
        }
        function refresh() { return api('GET', { action: 'panel' }).then(render).catch(function () {}); }
        // Communications › Inbox registers cmInboxSync while it's on screen
        function tellPage() { if (document.getElementById('cmRoot') && typeof window.cmInboxSync === 'function') window.cmInboxSync(); }
        function afterWrite(d) {
            if (d && d.success) { st.latest = d.latest; setBadge(d.unread); tellPage(); }
            else { if (d && d.message) jcToast(d.message, 'error'); refresh(); }
        }
        function unmark(el) {
            if (!el || !el.classList.contains('unread')) return false;
            el.classList.remove('unread');
            var dot = el.querySelector('.notif-dd-dot'); if (dot) dot.remove();
            return true;
        }

        window.handleNotifClick = function (id, page, title, el) {
            var p = Promise.resolve();
            if (unmark(el)) {
                setBadge(st.unread - 1);
                p = api('POST', { action: 'mark_read', notification_id: id }).then(afterWrite).catch(function () {});
            }
            window.jcDropdownClose();
            // The Inbox must load after the read is saved, or it shows the row as unread
            p.then(function () { if (page) loadContent(page, title); });
        };
        window.markAllNotifsRead = function (e) {
            if (e) e.stopPropagation();
            dd.querySelectorAll('.notif-dd-item.unread').forEach(unmark);
            setBadge(0);
            api('POST', { action: 'mark_read', all: 1 }).then(afterWrite).catch(function () {});
        };
        window.deleteSingleNotif = function (e, id) {
            if (e) e.stopPropagation();
            var it = dd.querySelector('.notif-dd-item[data-id="' + id + '"]');
            if (it) { if (it.classList.contains('unread')) setBadge(st.unread - 1); it.remove(); }
            api('POST', { action: 'delete', notification_id: id })
                .then(function (d) { afterWrite(d); return refresh(); })   // refill the list / empty state
                .catch(function () {});
        };
        window.closeNotifDropdown = window.jcDropdownClose;
        window.pmBellRefresh = refresh;   // Communications › Inbox calls this after it changes something

        // Fresh rows (and "5m ago" labels) every time the panel opens
        if (btn) btn.addEventListener('click', function () { if (!dd.classList.contains('open')) refresh(); });

        ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(function (ev) {
            document.addEventListener(ev, function () { st.active = Date.now(); }, { passive: true, capture: true });
        });
        function poll() {
            if (document.hidden || Date.now() - st.active > 50 * 60 * 1000) return;
            api('GET', { action: 'poll' }).then(function (d) {
                if (!d || !d.success || (d.latest === st.latest && d.unread === st.unread)) return;
                var fresh = d.latest > st.latest;
                refresh().then(function () {
                    tellPage();
                    if (fresh && btn) { btn.classList.remove('is-ringing'); void btn.offsetWidth; btn.classList.add('is-ringing'); }
                });
            }).catch(function () {});
        }
        setInterval(poll, 60000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
    })();

    // ═══════════════════════════════════════════════════════════════════════════
    // BRIDGE FUNCTIONS — Forward calls from dynamically-loaded pages (e.g. page_builder.php)
    // When page_builder.php loads via AJAX, onclick handlers call functions that
    // aren't yet defined. These wrappers ensure the functions exist globally.
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Page Builder: Add element (Text/Image/Shape) to freeform
     * Called by onclick handlers in page_builder.php palette buttons
     */
    window.pbAddElement = function(elementType) {
        console.log('🔍 pbAddElement called from dashboard:', elementType);
        // Forward to page_builder.php's real implementation if it exists
        if (typeof window._pbAddElementReal === 'function') {
            return window._pbAddElementReal(elementType);
        }
        console.warn('⚠️ pbAddElement: page_builder.php not yet loaded');
    };

    /**
     * Page Builder: Toggle section visibility
     */
    window.pbToggleSection = function(sectionId) {
        if (typeof window._pbToggleSectionReal === 'function') {
            return window._pbToggleSectionReal(sectionId);
        }
    };

    /**
     * Page Builder: Publish changes
     */
    window.pbPublish = function() {
        if (typeof window._pbPublishReal === 'function') {
            return window._pbPublishReal();
        }
    };

    /**
     * Page Builder: Save draft
     */
    window.pbSaveDraft = function() {
        if (typeof window._pbSaveDraftReal === 'function') {
            return window._pbSaveDraftReal();
        }
    };

    /**
     * Register page_builder.php's actual functions when it loads
     * Call this from page_builder.php at the end of its script section
     */
    window.registerPageBuilderFunctions = function(funcs) {
        if (funcs.pbAddElement) window._pbAddElementReal = funcs.pbAddElement;
        if (funcs.pbToggleSection) window._pbToggleSectionReal = funcs.pbToggleSection;
        if (funcs.pbPublish) window._pbPublishReal = funcs.pbPublish;
        if (funcs.pbSaveDraft) window._pbSaveDraftReal = funcs.pbSaveDraft;
        console.log('✓ Page Builder functions registered');
    };

</script>
</body>
</html>