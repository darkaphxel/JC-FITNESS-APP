<?php
// ============================================
// PROJECT MANAGER - AUDIT TRAIL  (DB-synced)
// Tab 1: Activity Log  (approvals, payments, edits — no login noise)
// Tab 2: Login History (sign-ins, sign-outs, failed attempts)
//
// DB facts confirmed against jc_fitness_db_21.sql:
//  audit_logs       : audit_id, user_id(nullable), action, table_name,
//                     record_id, old_data, new_data, ip_address,
//                     user_agent, created_at
//  payment_audit_logs: id, payment_config_id, action, old_data, new_data,
//                     changed_by, changed_at, ip_address, user_agent
//  roles.role_name  : project_manager | brand_ambassador | trainer | member
//  users.branch_id  : nullable (PM has NULL branch_id)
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

// ── AJAX: single audit_logs row for the shared Audit Detail modal ─────────────
// (window.openAuditDetail() in dashboard.php). Ported from the retired
// reports.php?tab=audit (was reports.php?ajax=at_detail) — same query/shape.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detail') {
    header('Content-Type: application/json');
    $aid = (int)($_GET['id'] ?? 0);
    $row = $db->query("SELECT al.*,
                              CONCAT(u.first_name,' ',u.last_name) AS performed_by,
                              u.email, r.role_name, b.branch_name
                       FROM audit_logs al
                       LEFT JOIN users    u ON al.user_id  = u.user_id
                       LEFT JOIN roles    r ON u.role_id   = r.role_id
                       LEFT JOIN branches b ON u.branch_id = b.branch_id
                       WHERE al.audit_id = :aid")
             ->bind(':aid', $aid)->single();
    echo json_encode(['success' => !!$row, 'row' => $row]);
    exit;
}

// ── Active tab ────────────────────────────────────────────────────────────────
$active_tab = (isset($_GET['tab']) && $_GET['tab'] === 'logins') ? 'logins' : 'activity';

// ── Shared filter values ──────────────────────────────────────────────────────
// NOTE: $search is only ever used as a bound SQL param (:s) and later
// escaped with htmlspecialchars() at render time — it must NOT be
// HTML-escaped here too, or names like "O'Brien" (→ O&#039;Brien) will
// never match the raw value stored in the DB.
// Table params (q / page / per_page) from the shared server-table helper; ?search= still works.
$tp        = jcTableParams([], '', 'desc', 25, [10, 25, 50]);
$search    = $tp['q'] !== '' ? $tp['q'] : (isset($_GET['search']) ? trim($_GET['search']) : '');
$branch_f  = isset($_GET['branch_id']) ? (int)$_GET['branch_id']        : 0;
$date_from = (isset($_GET['date_from']) && $_GET['date_from']) ? $_GET['date_from'] : date('Y-m-01');
$date_to   = (isset($_GET['date_to'])   && $_GET['date_to'])   ? $_GET['date_to']   : date('Y-m-d');
$page      = $tp['page'];
$limit     = $tp['per_page'];
$offset    = $tp['offset'];

// ── Branches dropdown ─────────────────────────────────────────────────────────
$branches = [];
try {
    $bstmt    = $pdo->query("SELECT branch_id, branch_name FROM branches ORDER BY branch_name");
    $branches = $bstmt->fetchAll(PDO::FETCH_ASSOC);
    $bstmt->closeCursor();
} catch (Exception $e) { error_log("Audit branches: " . $e->getMessage()); }

// =============================================================================
// TAB 1 — ACTIVITY LOG
// Combines audit_logs (non-login actions) + payment_audit_logs in one view.
// =============================================================================
$action_f    = isset($_GET['action']) ? sanitize($_GET['action']) : '';
$total_logs  = 0;
$total_pages = 1;
$logs        = [];

if ($active_tab === 'activity') {

    // ── Build the UNION of the two audit tables ───────────────────────────────
    // Segment A: main audit_logs (exclude LOGIN/LOGOUT noise and numeric junk)
    $a_where = "al.created_at BETWEEN :df AND :dt
                AND al.action NOT LIKE 'LOGIN%'
                AND al.action NOT LIKE 'LOGOUT%'
                AND al.action REGEXP '^[A-Z]'";

    // Segment B: payment_audit_logs — map raw action names to our convention
    // DB stores: CREATE, UPDATE, DELETE, TOGGLE → we prefix with PAYMENT_CONFIG_
    $b_where = "pal.changed_at BETWEEN :df AND :dt";

    // Segment C: trainer_assignment_log (ported from the retired
    // reports.php?tab=audit) — action_type 'Auto Assign' → TRAINER_AUTO_ASSIGN.
    // Branch = the performer's branch, same as segment A.
    $c_where = "tal.performed_at BETWEEN :df AND :dt";

    $binds = [
        ':df' => $date_from . ' 00:00:00',
        ':dt' => $date_to   . ' 23:59:59',
    ];

    // action filter applies to the human-readable label, so we filter post-union
    // branch filter and search are segment-specific
    if ($branch_f > 0) {
        $a_where .= " AND u.branch_id = :branch_id";
        $c_where .= " AND uc.branch_id = :branch_id";
        $binds[':branch_id'] = $branch_f;
        // payment_audit_logs has no direct branch link, skip for segment B
    }
    if ($search) {
        $a_where .= " AND (al.action LIKE :s
                       OR CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) LIKE :s
                       OR CAST(al.record_id AS CHAR) LIKE :s
                       OR (al.action IN ('PAYMENT_DISCOUNT','PAYMENT_EXTRA_CHARGE','PAYMENT_ADJUSTMENT_REMOVED','PT_PACKAGE_SALE') AND al.new_data LIKE :s))";   // reason, receipt, member
        $b_where .= " AND (CONCAT(COALESCE(ub.first_name,''),' ',COALESCE(ub.last_name,'')) LIKE :s)";
        $c_where .= " AND (CONCAT(COALESCE(uc.first_name,''),' ',COALESCE(uc.last_name,'')) LIKE :s
                       OR CAST(tal.member_id AS CHAR) LIKE :s)";
        $binds[':s'] = "%$search%";
    }

    // Map payment_audit_logs.action → our canonical action strings
    $pal_action_expr = "CONCAT('PAYMENT_CONFIG_', UPPER(pal.action))";

    // Wrapping action filter around the union
    $action_having = '';
    if ($action_f) {
        $action_having = "HAVING unified_action LIKE :action";
        $binds[':action'] = $action_f . '%';
    }

    $union_sql = "
        (
            SELECT
                al.audit_id          AS src_id,
                'audit'              AS src,
                al.action            AS unified_action,
                al.table_name,
                al.record_id,
                al.created_at        AS event_time,
                COALESCE(CONCAT(u.first_name,' ',u.last_name), 'System') AS performed_by,
                COALESCE(r.role_name, '—')   AS role_name,
                COALESCE(b.branch_name, '—') AS branch_name,
                CASE WHEN al.action IN ('PAYMENT_DISCOUNT','PAYMENT_EXTRA_CHARGE','PAYMENT_ADJUSTMENT_REMOVED','PT_PACKAGE_SALE','PT_PACKAGE_ACTIVATED','PRICE_LIST_UPDATE',
                                        'DISCOUNT_CONFIG_ADD','DISCOUNT_CONFIG_UPDATE','DISCOUNT_CONFIG_OFF','DISCOUNT_CONFIG_ON','DISCOUNT_CONFIG_DELETE','DISCOUNT_LIMIT_UPDATE')
                     THEN al.new_data END AS detail
            FROM audit_logs al
            LEFT JOIN users    u ON al.user_id  = u.user_id
            LEFT JOIN roles    r ON u.role_id   = r.role_id
            LEFT JOIN branches b ON u.branch_id = b.branch_id
            WHERE $a_where
        )
        UNION ALL
        (
            SELECT
                pal.id               AS src_id,
                'payment'            AS src,
                $pal_action_expr     AS unified_action,
                'payment_configurations' AS table_name,
                pal.payment_config_id    AS record_id,
                pal.changed_at           AS event_time,
                COALESCE(CONCAT(ub.first_name,' ',ub.last_name), 'System') AS performed_by,
                COALESCE(rb.role_name, '—')   AS role_name,
                '—'                           AS branch_name,
                NULL                          AS detail
            FROM payment_audit_logs pal
            LEFT JOIN users    ub ON pal.changed_by = ub.user_id
            LEFT JOIN roles    rb ON ub.role_id     = rb.role_id
            WHERE $b_where
        )
        UNION ALL
        (
            SELECT
                tal.log_id           AS src_id,
                'assignment'         AS src,
                CONCAT('TRAINER_', UPPER(REPLACE(tal.action_type,' ','_'))) AS unified_action,
                'members'            AS table_name,
                tal.member_id        AS record_id,
                tal.performed_at     AS event_time,
                COALESCE(CONCAT(uc.first_name,' ',uc.last_name), 'System') AS performed_by,
                COALESCE(rc.role_name, '—')   AS role_name,
                COALESCE(bc.branch_name, '—') AS branch_name,
                NULL                          AS detail
            FROM trainer_assignment_log tal
            LEFT JOIN users    uc ON tal.performed_by = uc.user_id
            LEFT JOIN roles    rc ON uc.role_id       = rc.role_id
            LEFT JOIN branches bc ON uc.branch_id     = bc.branch_id
            WHERE $c_where
        )
    ";

    $wrapped = "SELECT * FROM ($union_sql) AS combined $action_having ORDER BY event_time DESC";

    try {
        $cstmt = $pdo->prepare("SELECT COUNT(*) FROM ($wrapped) AS cnt_wrap");
        foreach ($binds as $k => $v) $cstmt->bindValue($k, $v);
        $cstmt->execute();
        $total_logs  = (int)($cstmt->fetchColumn() ?? 0);
        $total_pages = max(1, (int)ceil($total_logs / $limit));
        $cstmt->closeCursor();
    } catch (Exception $e) { error_log("Audit count: " . $e->getMessage()); }

    try {
        $lstmt = $pdo->prepare("$wrapped LIMIT :lim OFFSET :off");
        foreach ($binds as $k => $v) $lstmt->bindValue($k, $v);
        $lstmt->bindValue(':lim', $limit,  PDO::PARAM_INT);
        $lstmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $lstmt->execute();
        $logs = $lstmt->fetchAll(PDO::FETCH_ASSOC);
        $lstmt->closeCursor();
    } catch (Exception $e) { error_log("Audit fetch: " . $e->getMessage()); }

    // ── CSV export — same filtered result set as on screen, just unpaginated ──
    if (isset($_GET['ajax']) && $_GET['ajax'] === 'export') {
        try {
            $estmt = $pdo->prepare($wrapped);
            foreach ($binds as $k => $v) $estmt->bindValue($k, $v);
            $estmt->execute();
            $exportRows = $estmt->fetchAll(PDO::FETCH_ASSOC);
            $estmt->closeCursor();
        } catch (Exception $e) { error_log("Audit export: " . $e->getMessage()); $exportRows = []; }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="activity_log_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Time', 'Performed By', 'Role', 'Branch', 'Action', 'Affected Area', 'Record #', 'Details']);
        foreach ($exportRows as $r) {
            fputcsv($out, [
                date('Y-m-d', strtotime($r['event_time'])),
                date('h:i A', strtotime($r['event_time'])),
                $r['performed_by'],
                friendlyRole($r['role_name']),
                $r['branch_name'],
                $r['unified_action'],
                friendlyTable($r['table_name']),
                ($r['record_id'] > 0) ? $r['record_id'] : '',
                atDetail($r['detail'] ?? null, $r['unified_action']),
            ]);
        }
        fclose($out);
        exit;
    }
}

// =============================================================================
// TAB 2 — LOGIN HISTORY
// =============================================================================
$login_total = 0;
$login_pages = 1;
$login_logs  = [];
$login_f     = isset($_GET['login_type']) ? sanitize($_GET['login_type']) : '';

if ($active_tab === 'logins') {
    $lwhere = "al.created_at BETWEEN :df AND :dt
               AND (al.action LIKE 'LOGIN%' OR al.action LIKE 'LOGOUT%')
               AND al.action REGEXP '^[A-Z]'";
    $lbinds = [
        ':df' => $date_from . ' 00:00:00',
        ':dt' => $date_to   . ' 23:59:59',
    ];
    if ($login_f) {
        $lwhere .= " AND al.action LIKE :ltype";
        $lbinds[':ltype'] = $login_f . '%';
    }
    if ($branch_f > 0) {
        $lwhere .= " AND u.branch_id = :branch_id";
        $lbinds[':branch_id'] = $branch_f;
    }
    if ($search) {
        $lwhere .= " AND (CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) LIKE :s
                      OR u.email LIKE :s
                      OR al.ip_address LIKE :s)";
        $lbinds[':s'] = "%$search%";
    }

    $lbase = "FROM audit_logs al
              LEFT JOIN users    u ON al.user_id  = u.user_id
              LEFT JOIN roles    r ON u.role_id   = r.role_id
              LEFT JOIN branches b ON u.branch_id = b.branch_id
              WHERE $lwhere";

    try {
        $lcstmt = $pdo->prepare("SELECT COUNT(*) $lbase");
        foreach ($lbinds as $k => $v) $lcstmt->bindValue($k, $v);
        $lcstmt->execute();
        $login_total = (int)($lcstmt->fetchColumn() ?? 0);
        $login_pages = max(1, (int)ceil($login_total / $limit));
        $lcstmt->closeCursor();
    } catch (Exception $e) { error_log("Login count: " . $e->getMessage()); }

    try {
        $llstmt = $pdo->prepare(
            "SELECT al.audit_id,
                    al.action,
                    al.ip_address,
                    al.user_agent,
                    al.created_at,
                    al.user_id,
                    COALESCE(CONCAT(u.first_name,' ',u.last_name), 'Unknown') AS performed_by,
                    COALESCE(u.email, '—')                                    AS email,
                    COALESCE(r.role_name, '—')   AS role_name,
                    COALESCE(b.branch_name, '—') AS branch_name
             $lbase
             ORDER BY al.created_at DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($lbinds as $k => $v) $llstmt->bindValue($k, $v);
        $llstmt->bindValue(':lim', $limit,  PDO::PARAM_INT);
        $llstmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $llstmt->execute();
        $login_logs = $llstmt->fetchAll(PDO::FETCH_ASSOC);
        $llstmt->closeCursor();
    } catch (Exception $e) { error_log("Login fetch: " . $e->getMessage()); }

    // ── CSV export — same filtered result set as on screen, just unpaginated ──
    if (isset($_GET['ajax']) && $_GET['ajax'] === 'export') {
        try {
            $estmt = $pdo->prepare(
                "SELECT al.action, al.ip_address, al.user_agent, al.created_at,
                        COALESCE(CONCAT(u.first_name,' ',u.last_name), 'Unknown') AS performed_by,
                        COALESCE(u.email, '—')                                    AS email,
                        COALESCE(r.role_name, '—')   AS role_name,
                        COALESCE(b.branch_name, '—') AS branch_name
                 $lbase
                 ORDER BY al.created_at DESC"
            );
            foreach ($lbinds as $k => $v) $estmt->bindValue($k, $v);
            $estmt->execute();
            $exportRows = $estmt->fetchAll(PDO::FETCH_ASSOC);
            $estmt->closeCursor();
        } catch (Exception $e) { error_log("Login export: " . $e->getMessage()); $exportRows = []; }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="login_history_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Time', 'Name', 'Email', 'Role', 'Branch', 'Event', 'IP Address', 'Browser / Device']);
        foreach ($exportRows as $r) {
            fputcsv($out, [
                date('Y-m-d', strtotime($r['created_at'])),
                date('h:i A', strtotime($r['created_at'])),
                $r['performed_by'],
                $r['email'],
                friendlyRole($r['role_name']),
                $r['branch_name'],
                $r['action'],
                $r['ip_address'],
                friendlyAgent($r['user_agent']),
            ]);
        }
        fclose($out);
        exit;
    }
}

// =============================================================================
// SUMMARY STATS
// =============================================================================
$stats = [];
try {
    // Combine counts from both tables for the activity stat
    $sstmt = $pdo->query(
        "SELECT
            (SELECT COUNT(*) FROM audit_logs
             WHERE action NOT LIKE 'LOGIN%'
               AND action NOT LIKE 'LOGOUT%'
               AND action REGEXP '^[A-Z]'
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
            +
            (SELECT COUNT(*) FROM payment_audit_logs
             WHERE changed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                                                     AS total_activity,

            (SELECT COUNT(*) FROM audit_logs
             WHERE action = 'LOGIN'
               AND DATE(created_at) = CURDATE())     AS logins_today,

            (SELECT COUNT(*) FROM audit_logs
             WHERE action = 'LOGIN_FAILED'
               AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY))
                                                     AS failed_week,

            (SELECT COUNT(*) FROM audit_logs
             WHERE (action LIKE '%PAYMENT%' OR action LIKE 'VERIFY%')
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
            +
            (SELECT COUNT(*) FROM payment_audit_logs
             WHERE changed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                                                     AS payments,

            (SELECT COUNT(*) FROM audit_logs
             WHERE action = 'APPROVE_MEMBER'
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                                                     AS approvals"
    );
    $stats = $sstmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $sstmt->closeCursor();
} catch (Exception $e) { error_log("Audit stats: " . $e->getMessage()); }

// =============================================================================
// HELPERS
// =============================================================================

/**
 * Badge for an activity-log action (audit_logs actions + the synthetic PAYMENT_CONFIG_* / TRAINER_* ones).
 * Colour = outcome: success (created/approved/verified), danger (removed/rejected), warning (changed),
 * info (assignment/communication), neutral (everything else).
 */
function atBadge(string $action): string {
    $a = strtoupper(trim($action));

    $pairs = [
        // Payment config (from payment_audit_logs UNION)
        'PAYMENT_CONFIG_CREATE' => ['success', 'Payment Config Created'],
        'PAYMENT_CONFIG_UPDATE' => ['warning', 'Payment Config Updated'],
        'PAYMENT_CONFIG_DELETE' => ['danger',  'Payment Config Deleted'],
        'PAYMENT_CONFIG_TOGGLE' => ['neutral', 'Payment Config Toggled'],
        // Keep old names as fallbacks in case they ever appear
        'CREATE_PAYMENT_CONFIG' => ['success', 'Payment Config Created'],
        'UPDATE_PAYMENT_CONFIG' => ['warning', 'Payment Config Updated'],
        'DELETE_PAYMENT_CONFIG' => ['danger',  'Payment Config Deleted'],
        'TOGGLE_PAYMENT_CONFIG' => ['neutral', 'Payment Config Toggled'],
        // Payments
        'VERIFY_PAYMENT'        => ['success', 'Payment Verified'],
        'PROCESS_PAYMENT'       => ['success', 'Payment Processed'],
        'REJECT_PAYMENT'        => ['danger',  'Payment Rejected'],
        'PAYMENT_DISCOUNT'      => ['warning', 'Discount Given'],
        'PAYMENT_EXTRA_CHARGE'  => ['warning', 'Extra Charge Added'],
        'PAYMENT_ADJUSTMENT_REMOVED' => ['neutral', 'Discount / Charge Removed'],
        'PRICE_LIST_UPDATE'     => ['info',    'Price List Updated'],
        'FEE_ADDED'             => ['success', 'One-time Fee Added'],
        'FEE_UPDATED'           => ['warning', 'One-time Fee Edited'],
        'FEE_SWITCHED_OFF'      => ['neutral', 'One-time Fee Switched Off'],
        'FEE_SWITCHED_ON'       => ['success', 'One-time Fee Switched On'],
        // The discount list + the Brand Ambassador's limit (Settings › Payment plans › Discounts)
        'DISCOUNT_CONFIG_ADD'    => ['success', 'Discount Added'],
        'DISCOUNT_CONFIG_UPDATE' => ['warning', 'Discount Edited'],
        'DISCOUNT_CONFIG_OFF'    => ['neutral', 'Discount Switched Off'],
        'DISCOUNT_CONFIG_ON'     => ['success', 'Discount Switched On'],
        'DISCOUNT_CONFIG_DELETE' => ['danger',  'Discount Removed'],
        'DISCOUNT_LIMIT_UPDATE'  => ['warning', 'Club Admin Discount Limit Changed'],
        // PT packages (includes/pt_packages.php, Settings › Payment plans)
        'PT_PACKAGE_SALE'       => ['success', 'PT Package Sold'],
        'PT_PACKAGE_ACTIVATED'  => ['success', 'PT Package Activated'],
        'PT_PACKAGE_CONFIG_ADD' => ['success', 'PT Package Added'],
        'PT_PACKAGE_CONFIG_UPDATE' => ['warning', 'PT Package Edited'],
        'PT_PACKAGE_CONFIG_OFF' => ['neutral', 'PT Package Off Sale'],
        'PT_PACKAGE_CONFIG_ON'  => ['success', 'PT Package On Sale'],
        // Members
        'APPROVE_MEMBER'        => ['success', 'Member Approved'],
        'REJECT_MEMBER'         => ['danger',  'Member Rejected'],
        'BULK_REJECT_MEMBERS'   => ['danger',  'Applications Rejected (Bulk)'],
        'RESTORE_MEMBER'        => ['success', 'Applicant Restored'],
        'ADD_MEMBER'            => ['success', 'Member Added'],
        'EDIT_MEMBER'           => ['warning', 'Member Edited'],
        // Trainers
        'ADD_TRAINER'           => ['success', 'Trainer Added'],
        'EDIT_TRAINER'          => ['warning', 'Trainer Edited'],
        'DELETE_TRAINER'        => ['danger',  'Trainer Deleted'],
        'TOGGLE_TRAINER'        => ['neutral', 'Trainer Toggled'],
        'TRAINER_AUTO_ASSIGN'   => ['info',    'Trainer Auto-Assigned'],
        'TRAINER_MANUAL_ASSIGN' => ['info',    'Trainer Manually Assigned'],
        'TRAINER_REASSIGN'      => ['info',    'Trainer Reassigned'],
        'TRAINER_UNASSIGN'      => ['warning', 'Trainer Unassigned'],
        'TRAINER_TBA'           => ['neutral', 'Trainer Set to TBA'],
        // Branches
        'ADD_BRANCH'            => ['success', 'Branch Added'],
        'EDIT_BRANCH'           => ['warning', 'Branch Edited'],
        'REPLACE_BRANCH_MANAGER' => ['warning', 'Branch Manager Replaced'],
        'RESEND_MANAGER_SETUP'  => ['neutral', 'Setup Email Resent'],
        // Staff accounts (project_manager/staff.php)
        'STAFF_ADD'             => ['success', 'Staff Account Added'],
        'STAFF_ACCESS_CHANGE'   => ['warning', 'Staff Access Changed'],
        'STAFF_DEACTIVATE'      => ['danger',  'Staff Account Switched Off'],
        'STAFF_ACTIVATE'        => ['success', 'Staff Account Switched On'],
        'STAFF_RESEND_SETUP'    => ['neutral', 'Setup Email Resent'],
        'STAFF_EDIT'            => ['warning', 'Staff Account Edited'],
        // Comms
        'CREATE_ANNOUNCEMENT'   => ['info',    'Announcement Created'],
        'SEND_NOTIFICATION'     => ['info',    'Notification Sent'],
        // Account security (member/profile.php, reset_password.php, trainer/change_password.php)
        'PASSWORD_CHANGE'       => ['warning', 'Password Changed'],
        'PASSWORD_RESET'        => ['warning', 'Password Reset'],
        'PASSWORD_CODE_SENT'    => ['neutral', 'Password Code Sent'],
        'PASSWORD_CODE_LOCKED'  => ['danger',  'Password Code Locked'],
        // Data import (BA Settings › Data Import — includes/data_import_run.php); longer prefixes first
        'DATA_IMPORT_UNDO'        => ['danger',  'Import Undone'],
        'DATA_IMPORT_FAILED'      => ['danger',  'Import Failed'],
        'DATA_IMPORT_LOGIN_RESET' => ['warning', 'Imported Member Login Reset'],
        'DATA_IMPORT'             => ['info',    'Data Imported'],
        'MIGRATION_COMPLETED'     => ['success', 'Imported Member Registered'],
        // Misc
        'BACKUP'                => ['neutral', 'System Backup'],
    ];

    foreach ($pairs as $prefix => [$variant, $label]) {
        if (str_starts_with($a, $prefix)) return '<span class="jc-badge jc-badge--' . $variant . '">' . jcE($label) . '</span>';
    }
    $display = ucwords(strtolower(str_replace(['PAYMENT_CONFIG_', '_'], ['Payment Config ', ' '], $action)));
    return '<span class="jc-badge jc-badge--neutral">' . jcE($display) . '</span>';
}

/**
 * One line under the badge for the money entries, from their new_data JSON:
 * "−₱200.00 discount · Voucher JC200 · RCT-2026-123456 · Juan Cruz" ·
 * "12 sessions with Mike Tolentino · ₱11,400.00 · Juan Cruz" · "5 plans · 2 one-time fees · 4 PT packages".
 */
function atDetail(?string $json, string $action): string {
    $d = $json ? (json_decode($json, true) ?: []) : [];
    if (!$d) return '';
    $peso = fn($n) => '₱' . number_format((float)$n, 2);
    $a = strtoupper($action);
    if (str_starts_with($a, 'PAYMENT_DISCOUNT') || str_starts_with($a, 'PAYMENT_EXTRA_CHARGE') || str_starts_with($a, 'PAYMENT_ADJUSTMENT_REMOVED')) {
        $what = $a === 'PAYMENT_ADJUSTMENT_REMOVED' ? 'Removed' : ($a === 'PAYMENT_DISCOUNT' ? '−' : '+') . $peso($d['amount'] ?? abs((float)($d['adjustment'] ?? 0))) . ($a === 'PAYMENT_DISCOUNT' ? ' discount' : ' extra charge');
        $parts = [$what, $d['reason'] ?? '', $d['for'] ?? '', isset($d['amount_paid']) ? 'paid ' . $peso($d['amount_paid']) : '', $d['receipt'] ?? '', $d['member'] ?? ''];
    } elseif ($a === 'PT_PACKAGE_SALE') {
        $parts = [($d['package'] ?? '') . (!empty($d['trainer']) ? ' with ' . $d['trainer'] : ''), isset($d['paid']) ? $peso($d['paid']) : '',
                  !empty($d['adjustment']) ? ((float)$d['adjustment'] < 0 ? 'discount ' : 'extra ') . $peso(abs((float)$d['adjustment'])) : '', $d['receipt'] ?? '', $d['member'] ?? ''];
    } elseif ($a === 'PT_PACKAGE_ACTIVATED') {
        $parts = [isset($d['sessions']) ? $d['sessions'] . ' sessions' : '', $d['receipt'] ?? '', $d['member'] ?? ''];
    } elseif ($a === 'PRICE_LIST_UPDATE') {
        $parts = [count($d['plans'] ?? []) . ' plans', count($d['one_time_fees'] ?? []) . ' one-time fees', count($d['pt_packages'] ?? []) . ' PT packages'];
    } elseif (str_starts_with($a, 'DISCOUNT_CONFIG_')) {
        $parts = [$d['discount'] ?? '', isset($d['percent']) ? rtrim(rtrim(number_format((float)$d['percent'], 2, '.', ''), '0'), '.') . '%' : '', $d['for'] ?? ''];
    } elseif ($a === 'DISCOUNT_LIMIT_UPDATE') {
        $parts = [isset($d['percent']) ? 'Up to ' . rtrim(rtrim(number_format((float)$d['percent'], 2, '.', ''), '0'), '.') . '% without a listed discount' : ''];
    } else {
        return '';
    }
    return implode(' · ', array_filter(array_map(fn($p) => trim((string)$p), $parts), fn($p) => $p !== ''));
}

function loginBadge(string $action): string {
    $a = strtoupper(trim($action));
    if ($a === 'LOGIN')                 return '<span class="jc-badge jc-badge--success">Signed in</span>';
    if ($a === 'LOGIN_FAILED')          return '<span class="jc-badge jc-badge--danger">Failed attempt</span>';
    if (str_starts_with($a, 'LOGOUT'))  return '<span class="jc-badge jc-badge--neutral">Signed out</span>';
    return '<span class="jc-badge jc-badge--neutral">' . jcE($action) . '</span>';
}

/** Strips user-agent string down to "Browser on OS" */
function friendlyAgent(?string $ua): string {
    if (!$ua) return '—';
    $browser = 'Unknown browser';
    $os      = '';
    if (str_contains($ua, 'Edg/'))         $browser = 'Microsoft Edge';
    elseif (str_contains($ua, 'OPR/') || str_contains($ua, 'Opera/')) $browser = 'Opera';
    elseif (str_contains($ua, 'Chrome/'))  $browser = 'Google Chrome';
    elseif (str_contains($ua, 'Firefox/')) $browser = 'Firefox';
    elseif (str_contains($ua, 'Safari/') && !str_contains($ua, 'Chrome/')) $browser = 'Safari';

    if (str_contains($ua, 'Windows NT'))   $os = 'Windows';
    elseif (str_contains($ua, 'Mac OS X')) $os = 'Mac';
    elseif (str_contains($ua, 'Android'))  $os = 'Android';
    elseif (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad')) $os = 'iOS';
    elseif (str_contains($ua, 'Linux'))    $os = 'Linux';

    return $os ? "{$browser} on {$os}" : $browser;
}

/** Human-readable table names including the payment_configurations table */
function friendlyTable(?string $t): string {
    if (!$t) return '—';
    $map = [
        'members'                => 'Members',
        'users'                  => 'Users',
        'payments'               => 'Payments',
        'payment_configurations' => 'Payment Configs',
        'trainers'               => 'Trainers',
        'branches'               => 'Branches',
        'notifications'          => 'Notifications',
        'announcements'          => 'Announcements',
        'training_sessions'      => 'Sessions',
        'sessions'               => 'Sessions',
        'member_pt_packages'     => 'PT Packages',
        'pt_packages'            => 'PT Package Catalog',
        'membership_fees'        => 'One-time Fees',
    ];
    return $map[strtolower($t)] ?? ucfirst(str_replace('_', ' ', $t));
}

/**
 * Role display: matches roles.role_name enum values exactly.
 * DB values: project_manager | brand_ambassador | trainer | member
 */
function friendlyRole(?string $r): string {
    if (!$r || $r === '—') return '—';
    $map = [
        'project_manager'  => 'Project Manager',
        'brand_ambassador' => 'Club Admin',
        'trainer'          => 'Trainer',
        'member'           => 'Member',
    ];
    return $map[strtolower($r)] ?? ucwords(str_replace('_', ' ', $r));
}

// ── Toolbar filters (server mode: every change reloads the fragment) ──────────
$atBranchSel = '<select class="jc-select" name="branch_id" aria-label="Branch"><option value="0">All branches</option>';
foreach ($branches as $br) $atBranchSel .= '<option value="' . (int)$br['branch_id'] . '"' . ($branch_f == $br['branch_id'] ? ' selected' : '') . '>' . jcE($br['branch_name']) . '</option>';
$atBranchSel .= '</select>';
$atDates = '<label class="jc-sr-only" for="atFrom">From</label><input type="date" id="atFrom" class="jc-field" name="date_from" value="' . jcE($date_from) . '">'
         . '<label class="jc-sr-only" for="atTo">To</label><input type="date" id="atTo" class="jc-field" name="date_to" value="' . jcE($date_to) . '">';
if ($active_tab === 'activity') {
    $opt = function (string $v, string $label) use ($action_f) { return '<option value="' . $v . '"' . ($action_f === $v ? ' selected' : '') . '>' . $label . '</option>'; };
    $atFilters = $atDates . '<select class="jc-select" name="action" aria-label="Category"><option value="">All actions</option>'
        . '<optgroup label="Members">' . $opt('APPROVE_MEMBER', 'Member approvals') . $opt('REJECT_MEMBER', 'Member rejections') . $opt('BULK_REJECT_MEMBERS', 'Bulk rejections') . $opt('RESTORE_MEMBER', 'Restored applicants') . $opt('ADD_MEMBER', 'Member additions') . $opt('EDIT_MEMBER', 'Member edits') . '</optgroup>'
        . '<optgroup label="Payments">' . $opt('VERIFY_PAYMENT', 'Payment verifications') . $opt('PROCESS_PAYMENT', 'Payment processing') . $opt('REJECT_PAYMENT', 'Payment rejections')
              . $opt('PAYMENT_DISCOUNT', 'Discounts given') . $opt('PAYMENT_EXTRA_CHARGE', 'Extra charges added') . $opt('PAYMENT_ADJUSTMENT_REMOVED', 'Discounts / charges removed')
              . $opt('PAYMENT_CONFIG_', 'Payment plan changes') . $opt('FEE_', 'One-time fee changes') . $opt('DISCOUNT_', 'Discount list changes') . $opt('PRICE_LIST_UPDATE', 'Price list updates') . '</optgroup>'
        . '<optgroup label="PT packages">' . $opt('PT_PACKAGE_SALE', 'PT packages sold') . $opt('PT_PACKAGE_ACTIVATED', 'PT packages activated') . $opt('PT_PACKAGE_CONFIG_', 'PT package changes') . '</optgroup>'
        . '<optgroup label="Trainers">' . $opt('ADD_TRAINER', 'Trainer additions') . $opt('TOGGLE_TRAINER', 'Trainer status toggles') . $opt('TRAINER_', 'Trainer assignments') . '</optgroup>'
        . '<optgroup label="Branches">' . $opt('ADD_BRANCH', 'Branch additions') . $opt('EDIT_BRANCH', 'Branch edits') . '</optgroup>'
        . '<optgroup label="Staff accounts">' . $opt('STAFF_', 'All staff account changes') . $opt('STAFF_ACCESS_CHANGE', 'Access changes') . $opt('STAFF_DEACTIVATE', 'Accounts switched off') . '</optgroup>'
        . '<optgroup label="Security">' . $opt('PASSWORD_', 'Password activity') . '</optgroup>'
        . '<optgroup label="System">' . $opt('BACKUP', 'System backups') . $opt('DATA_IMPORT', 'Data imports') . '</optgroup></select>' . $atBranchSel;
} else {
    $lopt = function (string $v, string $label) use ($login_f) { return '<option value="' . $v . '"' . ($login_f === $v ? ' selected' : '') . '>' . $label . '</option>'; };
    $atFilters = $atDates . '<select class="jc-select" name="login_type" aria-label="Event type"><option value="">All events</option>'
        . $lopt('LOGIN', 'Signed in') . $lopt('LOGOUT', 'Signed out') . $lopt('LOGIN_FAILED', 'Failed attempts') . '</select>' . $atBranchSel;
}
$atFiltered = $search !== '' || $branch_f > 0 || $action_f !== '' || $login_f !== '';
$atExportUrl = 'audit_trail.php?' . http_build_query(array_merge(array_diff_key($_GET, ['_t' => 1, 'ajax' => 1, 'page' => 1]), ['tab' => $active_tab, 'ajax' => 'export']));
?>
<?php /* Live page (assets/js/jc-ui.js): tabs, search, filters, dates and paging swap the data-jc-part
         sections in place — no page reload. Each tab's toolbar carries a view key, so switching tabs
         brings that tab's filters, while typing in a search box never swaps the box out. */ ?>
<div class="jc-page" data-jc-live="pm-audit" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Audit trail</h2>
            <p class="jc-page-sub">Everything that happens in the system — approvals, payments, sign-ins and sign-outs</p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--ghost" onclick="if (!(window.jcLiveRefresh && jcLiveRefresh('pm-audit'))) loadContent(<?= jcE(json_encode(jcUrl([]))) ?>, 'Audit Trail')"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Refresh</button>
            <a class="jc-btn jc-btn--secondary" href="<?= jcE($atExportUrl) ?>" target="_blank" rel="noopener" data-jc-part="export"><i class="fa-solid fa-file-export" aria-hidden="true"></i>Export CSV</a>
        </div>
    </div>

    <div class="jc-stat-grid jc-stat-grid--5" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-clock-rotate-left', 'label' => 'Actions', 'value' => number_format((int)($stats['total_activity'] ?? 0)), 'variant' => 'neutral', 'sub' => 'Last 30 days']) ?>
        <?= jcStat(['icon' => 'fa-check', 'label' => 'Members approved', 'value' => number_format((int)($stats['approvals'] ?? 0)), 'variant' => 'success', 'sub' => 'Last 30 days']) ?>
        <?= jcStat(['icon' => 'fa-credit-card', 'label' => 'Payment actions', 'value' => number_format((int)($stats['payments'] ?? 0)), 'variant' => 'info', 'sub' => 'Last 30 days']) ?>
        <?= jcStat(['icon' => 'fa-right-to-bracket', 'label' => 'Sign-ins', 'value' => number_format((int)($stats['logins_today'] ?? 0)), 'variant' => 'neutral', 'sub' => 'Today']) ?>
        <?= jcStat(['icon' => 'fa-circle-exclamation', 'label' => 'Failed logins', 'value' => number_format((int)($stats['failed_week'] ?? 0)), 'variant' => (int)($stats['failed_week'] ?? 0) > 0 ? 'brand' : 'neutral', 'sub' => 'Last 7 days']) ?>
    </div>

    <nav class="jc-tabbar" aria-label="Audit views" data-jc-part="tabs">
        <?php if ($active_tab === 'activity'): ?>
        <span class="jc-tabbar-item is-active" aria-current="page">Activity log</span>
        <a class="jc-tabbar-item" href="audit_trail.php?tab=logins" data-jc-nav>Login history</a>
        <?php else: ?>
        <a class="jc-tabbar-item" href="audit_trail.php?tab=activity" data-jc-nav>Activity log</a>
        <span class="jc-tabbar-item is-active" aria-current="page">Login history</span>
        <?php endif; ?>
    </nav>

    <section class="jc-card jc-table-card">
        <?php if ($active_tab === 'activity'): ?>
        <?= jcTableToolbar(['title' => 'Activity log', 'count' => $total_logs, 'noun' => 'record', 'server' => true, 'q' => $search,
                            'placeholder' => 'Name, action or record ID…', 'filters' => $atFilters, 'keep' => ['tab'], 'view' => 'activity']) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 640px">
                <thead data-jc-part="thead"><tr>
                    <th class="jc-col-date">When</th>
                    <th style="width:64%">Who</th>
                    <th data-priority="mid" style="width:74%">Role</th>
                    <th data-priority="low" style="width:92%">Branch</th>
                    <th style="width:100%">What happened</th>
                    <th data-priority="mid" style="width:80%">Affected area</th>
                    <th class="jc-num" data-priority="mid" style="width:96px">Record</th>
                    <th class="jc-col-actions"><span class="jc-sr-only">Details</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$logs):
                    echo jcEmptyRow(8, 'No activity found', $atFiltered ? 'Try a different search or filter.' : 'Nothing was recorded in this date range.', 'fa-clock-rotate-left',
                        $atFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="audit_trail.php?tab=activity" data-jc-nav>Clear filters</a>' : '');
                else: foreach ($logs as $log): ?>
                    <tr>
                        <td class="jc-nowrap"><div><?= jcE(jcDate($log['event_time'])) ?></div><div class="jc-cell-sub"><?= jcE(jcTime($log['event_time'])) ?></div></td>
                        <td><div class="jc-cell-name"><?= jcE($log['performed_by']) ?></div></td>
                        <td data-priority="mid"><?= jcE(friendlyRole($log['role_name'])) ?></td>
                        <td data-priority="low"><?= jcE($log['branch_name']) ?></td>
                        <td><?= atBadge($log['unified_action']) ?><?php $atLine = atDetail($log['detail'] ?? null, $log['unified_action']); if ($atLine !== ''): ?><div class="jc-cell-sub jc-truncate" title="<?= jcE($atLine) ?>"><?= jcE($atLine) ?></div><?php endif; ?></td>
                        <td data-priority="mid"><?= jcE(friendlyTable($log['table_name'])) ?></td>
                        <td class="jc-num" data-priority="mid"><?= (!empty($log['record_id']) && $log['record_id'] > 0) ? '#' . (int)$log['record_id'] : '<span class="jc-text-muted">—</span>' ?></td>
                        <td class="jc-col-actions"><?php if ($log['src'] === 'audit'): /* old/new data + IP only exist on audit_logs rows */
                            echo jcIconBtn('fa-eye', 'View details', 'onclick="openAuditDetail(' . (int)$log['src_id'] . ', ' . jcE(json_encode(strip_tags(atBadge($log['unified_action'])))) . ')"');
                        endif; ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($total_logs, $tp, 'data-jc-part="footer"') ?>

        <?php else: ?>
        <?= jcTableToolbar(['title' => 'Login history', 'count' => $login_total, 'noun' => 'event', 'server' => true, 'q' => $search,
                            'placeholder' => 'Name, email or IP address…', 'filters' => $atFilters, 'keep' => ['tab'], 'view' => 'logins']) ?>
        <div class="jc-table-wrap">
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 640px">
                <thead data-jc-part="thead"><tr>
                    <th class="jc-col-date">When</th>
                    <th style="width:100%">Who</th>
                    <th data-priority="mid" style="width:85%">Role</th>
                    <th data-priority="low" style="width:105%">Branch</th>
                    <th style="width:148px">Event</th>
                    <th data-priority="mid" style="width:128px">IP address</th>
                    <th data-priority="mid" style="width:118%">Browser / device</th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$login_logs):
                    echo jcEmptyRow(7, 'No login events found', $atFiltered ? 'Try a different search or filter.' : 'Nothing was recorded in this date range.', 'fa-right-to-bracket',
                        $atFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="audit_trail.php?tab=logins" data-jc-nav>Clear filters</a>' : '');
                else: foreach ($login_logs as $log): ?>
                    <tr>
                        <td class="jc-nowrap"><div><?= jcE(jcDate($log['created_at'])) ?></div><div class="jc-cell-sub"><?= jcE(jcTime($log['created_at'])) ?></div></td>
                        <td><div class="jc-cell-name"><?= jcE($log['performed_by']) ?></div>
                            <?php if (!empty($log['email']) && $log['email'] !== '—'): ?><div class="jc-cell-sub jc-truncate" title="<?= jcE($log['email']) ?>"><?= jcE($log['email']) ?></div><?php endif; ?></td>
                        <td data-priority="mid"><?= jcE(friendlyRole($log['role_name'])) ?></td>
                        <td data-priority="low"><?= jcE($log['branch_name']) ?></td>
                        <td><?= loginBadge($log['action']) ?></td>
                        <td data-priority="mid" class="jc-nowrap"><?= jcE($log['ip_address'] ?? '—') ?></td>
                        <td data-priority="mid"><?= jcE(friendlyAgent($log['user_agent'])) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($login_total, $tp, 'data-jc-part="footer"') ?>
        <?php endif; ?>
    </section>
</div>