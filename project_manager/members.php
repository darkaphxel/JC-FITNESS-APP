<?php
// ============================================
// PROJECT MANAGER - ALL MEMBERS
// Server-side search / filters / sorting / pagination (.jc-table server mode).
// The View Member modal is the shared partial includes/ui_modals/member_view.php
// (rendered once by the PM shell).
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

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

$auth->requireRole(['project_manager']);
$db      = Database::getInstance();
$pdo     = $db->getConnection();   // raw PDO for LIMIT/OFFSET binding
// Ensure $session is defined (included file may expose a Session class/instance)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        $session = new Session();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Session service unavailable.');
    }
}
$auth->requireRole(['project_manager']);

$db = Database::getInstance();

// Same convention as member/dashboard.php, trainer/my_profile.php, etc. —
// resolves users.profile_photo to a servable URL, verifying the file
// actually exists on disk so a stale DB path never renders a broken image
// (the View Member modal falls back to initials instead).
function getProfilePhotoUrl($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}

// ── HANDLE ADD MEMBER ────────────────────────────────────────────────────────
$success = '';
$error   = '';

if (isset($_POST['add_member'])) {
    requirePostWithCsrf(false);
    $first_name  = sanitize($_POST['first_name']);
    $last_name   = sanitize($_POST['last_name']);
    $email       = sanitize($_POST['email']);
    $contact     = sanitize($_POST['contact_number']);
    $branch_id   = (int)$_POST['branch_id'];
    $plan_id     = (int)$_POST['membership_plan_id'];
    $password    = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);

    // Only a plan on sale right now — a special offer only while it runs (includes/plan_pricing.php)
    require_once '../includes/plan_pricing.php';
    $onSale = in_array($plan_id, array_column(jcPlansOnSale('live'), 'plan_id'), true);
    $exists = $db->query("SELECT user_id FROM users WHERE email=:e")->bind(':e', $email)->single();
    if (!$onSale) {
        $error = jcOfferClaimError($plan_id, date('Y-m-d')) ?? 'Choose one of the plans on sale.';
    } elseif ($exists) {
        $error = "Email '{$email}' is already registered.";
    } else {
        $db->query("INSERT INTO users (first_name,last_name,email,contact_number,password_hash,role_id,branch_id,is_active)
                    VALUES (:fn,:ln,:em,:cn,:pw,4,:br,1)")
           ->bind(':fn', $first_name)->bind(':ln', $last_name)
           ->bind(':em', $email)->bind(':cn', $contact)
           ->bind(':pw', $password)->bind(':br', $branch_id)
           ->execute();
        $user_id = $db->query("SELECT LAST_INSERT_ID() AS id")->single()['id'];

        $plan = $db->query("SELECT * FROM membership_plans WHERE plan_id=:id")->bind(':id', $plan_id)->single();
        $start = date('Y-m-d');
        $end   = date('Y-m-d', strtotime("+{$plan['duration_months']} months"));
        $code  = 'MBR' . strtoupper(substr(md5(uniqid()), 0, 6));

        $db->query("INSERT INTO members (user_id,membership_plan_id,member_code,membership_status,membership_start_date,membership_end_date,payment_status)
                    VALUES (:uid,:pid,:code,'Pending',:start,:end,'Pending')")
           ->bind(':uid',   $user_id)
           ->bind(':pid',   $plan_id)
           ->bind(':code',  $code)
           ->bind(':start', $start)
           ->bind(':end',   $end)
           ->execute();

        $setupUrl = APP_URL . '/reset_password.php?token=' . issueAccountSetupToken($db, $user_id);
        $welcomeBody = renderAccountSetupEmail($first_name, 'Member', $email, $setupUrl);
        queueEmail($email, "Welcome to JC Fitness!", $welcomeBody);

        $success = "Member '{$first_name} {$last_name}' added. A password setup link has been emailed to them.";
    }
}

// (No approve action here: approving a registration — which confirms its payment —
//  is the member's Brand Ambassador's task; approveMember() refuses any other role.)

// ── FILTERS, SORTING & PAGINATION (server mode) ──────────────────────────────
$p = jcTableParams([
    'member' => 'u.first_name', 'code' => 'm.member_code', 'branch' => 'b.branch_name',
    'status' => 'm.membership_status', 'joined' => 'm.created_at',
], 'joined', 'desc', 10);
$search    = $p['q'];
$branch_id = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$status    = isset($_GET['status']) ? (string)$_GET['status'] : '';
// Pending registrations aren't approved members yet — reviewing/approving
// them is a Brand Ambassador task, not a Project Manager one, so this page
// never shows them at all. Normalize away a crafted ?status=Pending too,
// since the base WHERE below already excludes Pending unconditionally.
if ($status === 'Pending') $status = '';

$where = "WHERE m.membership_status != 'Pending'";
$binds = [];
if ($search !== '') {
    $where .= " AND (u.first_name LIKE :search OR u.last_name LIKE :search2 OR u.email LIKE :search3 OR m.member_code LIKE :search4)";
    $binds[':search'] = $binds[':search2'] = $binds[':search3'] = $binds[':search4'] = '%' . sanitize($search) . '%';
}
if ($branch_id > 0) {
    $where .= " AND u.branch_id=:branch_id";
    $binds[':branch_id'] = $branch_id;
}
if ($status !== '') {
    $where .= " AND m.membership_status=:status";
    $binds[':status'] = $status;
}

$cq = $db->query("SELECT COUNT(*) as total FROM members m JOIN users u ON m.user_id=u.user_id LEFT JOIN branches b ON u.branch_id=b.branch_id $where");
foreach ($binds as $k => $v) $cq->bind($k, $v);
$total_members = (int)$cq->single()['total'];
jcTableClamp($p, $total_members);

// Trainer access (PT sessions left, or an old Premium plan) and the plan's billing
// shape come with the row — no per-row lookups (includes/pt_packages.php, plan_pricing.php)
require_once '../includes/pt_packages.php';
$accessSql = jcTrainerAccessSql('m', 'mp');
$sql = "SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, u.branch_id as user_branch_id,
        u.profile_photo,
        b.branch_name, mp.plan_name, mp.price, mp.duration_months AS plan_months, mp.features AS plan_features,
        $accessSql AS has_trainer_access,
        CONCAT(tu.first_name,' ',tu.last_name) as trainer_name,
        m.assignment_status, m.last_assignment_note
        FROM members m
        JOIN users u ON m.user_id=u.user_id
        LEFT JOIN branches b ON u.branch_id=b.branch_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id=mp.plan_id
        LEFT JOIN trainers t ON m.primary_trainer_id=t.trainer_id
        LEFT JOIN users tu ON t.user_id=tu.user_id
        $where ORDER BY {$p['order_sql']}, m.member_id DESC LIMIT :offset, :limit";

$mq = $db->query($sql);
foreach ($binds as $k => $v) $mq->bind($k, $v);
$mq->bind(':offset', $p['offset'], PDO::PARAM_INT);
$mq->bind(':limit',  $p['per_page'], PDO::PARAM_INT);
$members = $mq->resultSet();

$branches = $db->query("SELECT branch_id,branch_name FROM branches ORDER BY branch_name")->resultSet();
$plans    = $db->query("SELECT plan_id,plan_name,price FROM membership_plans WHERE is_active=1 ORDER BY plan_name")->resultSet();

// Pending excluded from "total" for the same reason as $where above —
// it's not an approved member yet, and it's a Brand Ambassador's data to
// review, not shown on this (PM) page.
$stats = $db->query("SELECT
    COUNT(*) as total,
    SUM(CASE WHEN membership_status='Active'  THEN 1 ELSE 0 END) as active,
    SUM(CASE WHEN membership_status='Expired' THEN 1 ELSE 0 END) as expired
    FROM members WHERE membership_status != 'Pending'")->single();

$statusTitle = $status === 'Active' ? 'Active members' : ($status === 'Expired' ? 'Expired members' : 'Members');
$filters = '<select class="jc-select" name="branch_id" aria-label="Branch"><option value="0">All branches</option>';
foreach ($branches as $br) $filters .= '<option value="' . (int)$br['branch_id'] . '"' . ($branch_id === (int)$br['branch_id'] ? ' selected' : '') . '>' . jcE($br['branch_name']) . '</option>';
$filters .= '</select><select class="jc-select" name="status" aria-label="Status"><option value="">All statuses</option>';
foreach (['Active', 'Expired'] as $s) $filters .= '<option' . ($status === $s ? ' selected' : '') . '>' . $s . '</option>';
$filters .= '</select>';
$isFiltered = $search !== '' || $branch_id > 0 || $status !== '';
?>
<?php /* Live page (assets/js/jc-ui.js): search, filters, sort, paging and the stat tiles swap the
         data-jc-part sections in place — no page reload. */ ?>
<div class="jc-page" data-jc-live="pm-members" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title" data-jc-part="title"><?= jcE($statusTitle) ?></h2>
            <p class="jc-page-sub">Approved members across all branches</p>
        </div>
    </div>

    <?php if ($success): ?>
    <div class="jc-alert jc-alert--success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><?= jcE($success) ?></div></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div><?= jcE($error) ?></div></div>
    <?php endif; ?>

    <div class="jc-stat-grid jc-stat-grid--3" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-users', 'label' => 'Total members', 'value' => number_format((int)$stats['total']), 'variant' => 'neutral', 'sub' => 'All approved',
                    'href' => 'members.php', 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Active', 'value' => number_format((int)$stats['active']), 'variant' => 'success', 'sub' => 'Currently active',
                    'href' => 'members.php?status=Active', 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-hourglass-half', 'label' => 'Expired', 'value' => number_format((int)$stats['expired']), 'variant' => 'brand', 'sub' => 'Memberships lapsed',
                    'href' => 'members.php?status=Expired', 'attrs' => 'data-jc-nav']) ?>
    </div>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Members', 'count' => $total_members, 'noun' => 'member', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search name, email or code…', 'filters' => $filters]) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" id="pmMembersTable" style="--jc-table-min: 900px">
                <thead data-jc-part="thead"><tr>
                    <?= jcSortTh('Member', 'member', $p, '', 'style="width:100%"') ?>
                    <?= jcSortTh('Code / Contact', 'code', $p, '', 'data-priority="mid" style="width:160px"') ?>
                    <?= jcSortTh('Branch', 'branch', $p, '', 'style="width:81%"') ?>
                    <th style="width:65%">Plan</th>
                    <th data-priority="low" style="width:55%">Trainer</th>
                    <?= jcSortTh('Status', 'status', $p, 'jc-col-status') ?>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$members):
                    echo jcEmptyRow(7, 'No members found', $isFiltered ? 'Try a different search or filter.' : 'Approved members appear here.', 'fa-users',
                        $isFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="members.php" data-jc-nav>Clear filters</a>' : '');
                else: foreach ($members as $m):
                    // Resolved once here (not in JS) so the View Member modal gets the same
                    // file-exists-checked, cache-busted URL every other profile photo uses.
                    $m['photo_url'] = getProfilePhotoUrl($m['profile_photo'] ?? '');
                    $name = ucfirst(strtolower((string)$m['first_name'])) . ' ' . ucfirst(strtolower((string)$m['last_name']));
                    $is_premium = (int)$m['has_trainer_access'] === 1;   // trains with a personal trainer
                    $planShape  = jcPlanShape(jcPlanJson($m['plan_features'] ?? null), $m['plan_months'] ?: null);
                ?>
                    <tr>
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?php if ($m['photo_url']): ?><img src="<?= jcE($m['photo_url']) ?>" alt="" data-initials="<?= jcE(jcInitials($m['first_name'], $m['last_name'])) ?>" onerror="jcAvatarFallback(this)"><?php else: ?><?= jcE(jcInitials($m['first_name'], $m['last_name'])) ?><?php endif; ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE(html_entity_decode($name, ENT_QUOTES)) ?></div><div class="jc-cell-sub jc-truncate" title="<?= jcE($m['email']) ?>"><?= jcE($m['email']) ?></div></div>
                        </div></td>
                        <td data-priority="mid"><div><?= jcE($m['member_code']) ?></div><div class="jc-cell-sub"><?= jcE($m['contact_number'] ?: '—') ?></div></td>
                        <td><?= jcE($m['branch_name'] ?? 'N/A') ?></td>
                        <td><?php if ($m['plan_name']): ?><div class="jc-cell-name"><?= jcE($m['plan_name']) ?></div><div class="jc-cell-sub"><?= jcE(jcMoney($m['price'])) ?> <?= jcE(jcPlanPer($planShape)) ?></div><?php else: ?><span class="jc-text-muted">No plan</span><?php endif; ?></td>
                        <td data-priority="low"><?php
                            if ($m['trainer_name']) echo jcE($m['trainer_name']);
                            elseif ($m['assignment_status'] === 'TBA' && $is_premium) echo jcStatusBadge('TBA', 'TBA');
                            else echo '<span class="jc-text-muted">—</span>';
                        ?></td>
                        <td><?= jcStatusBadge($m['membership_status']) ?></td>
                        <td class="jc-col-actions"><?= jcIconBtn('fa-eye', 'View member', "onclick='openViewMemberModal(" . json_encode($m, JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP) . ")'") ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($total_members, $p, 'data-jc-part="footer"') ?>
    </section>
</div>

<script>
// View Member — the shared master-template modal (includes/ui_modals/member_view.php),
// rendered from the row the PM clicked (no extra request, same as before).
window.openViewMemberModal = function (m) {
    if (!m) return;
    jcRenderMemberView(m, {});
    jcShowMemberView();
};
</script>
