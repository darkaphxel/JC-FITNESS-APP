<?php
// ============================================
// BRAND AMBASSADOR - APPROVE MEMBERS
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/acquisition_sources.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id = $session->getBranchId();
$user_id = $session->getUserId();
$user_role = $session->getUserRole();

error_log("Brand Ambassador Approval Page - User ID: $user_id, Branch ID: $branch_id, Role: $user_role");

$db = Database::getInstance();

// Rejected applicants are remembered in members.rejected_at / rejected_by / rejection_reason
// (add_rejection_columns.sql) so the Rejected list can show them and restore them. Until that SQL
// is run the page still works — rejections just aren't remembered.
$hasRejCols = false;
try { $hasRejCols = (bool)$db->query("SHOW COLUMNS FROM members LIKE 'rejected_at'")->single(); } catch (Throwable $e) {}
$stampRejected = function (int $mid, string $reason) use ($db, $user_id, $hasRejCols) {
    if (!$hasRejCols) return;
    $db->query("UPDATE members SET rejected_at = NOW(), rejected_by = :by, rejection_reason = :r WHERE member_id = :m")
       ->bind(':by', (int)$user_id)->bind(':r', $reason)->bind(':m', $mid)->execute();
};

$message = '';
$error = '';

// Old GET approve link (?approve=1&id=X) — refused, nothing changes. Approving
// is POST-only with a CSRF token (the Approve buttons below).
if (isset($_GET['approve']) || isset($_GET['reject'])) {
    $_SESSION['approve_error'] = 'Please use the Approve / Reject buttons on this page.';
    header('Location: approve_members.php');
    exit;
}

// Handle approval (AJAX POST from the "Confirm payment & approve" modal).
// payment_confirmed = the BA's tick; payment_entry = 1 when the BA entered/completed
// the payment details (method, reference) on this screen. No proof upload here: the
// member sends the screenshot when they sign up, and approving means the BA found the
// money in the GCash/bank account. All rules are enforced in approveMember(); a refusal
// saves nothing.
if (isset($_POST['approve_member'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    require_once '../includes/payment_proofs.php';
    $member_id = (int)($_POST['member_id'] ?? 0);
    $fail = function ($msg) { echo json_encode(['success' => false, 'message' => $msg]); exit; };
    if ($member_id <= 0) $fail('Invalid member ID.');
    if (($pre = jcPendingMemberActionError($member_id, $user_id, $user_role, 'approve')) !== null) $fail($pre);

    $entry = null; $proofPath = null;
    if (($_POST['payment_entry'] ?? '') === '1') {
        $method = (string)($_POST['payment_method'] ?? '');
        if (!in_array($method, JC_STAFF_PAYMENT_METHODS, true)) $fail('Payment method must be GCash, Bank Transfer, Credit Card or Debit Card.');
        $entry = ['payment_method' => $method, 'reference_number' => (string)($_POST['reference_number'] ?? ''), 'proof_path' => null];
    }

    // Amount ≠ plan price: the BA may switch the member to the plan that matches what was paid.
    // Only an active plan whose price equals the pending payment's amount is accepted; if the
    // approval is then refused, the old plan is put back.
    require_once '../includes/plan_pricing.php';
    $newPlanId = (int)($_POST['change_plan_id'] ?? 0);
    if ($newPlanId > 0 && jcIsSpecialOfferPlan($newPlanId)) $fail(JC_OFFER_NEW_ONLY_MSG);
    $oldPlanId = null;
    if ($newPlanId > 0) {
        $cur = $db->query("SELECT p.*, m.membership_plan_id, p.plan_id AS payment_plan_id
                           FROM members m
                           LEFT JOIN payments p ON p.payment_id =
                                (SELECT MAX(p2.payment_id) FROM payments p2 WHERE p2.member_id = m.member_id AND p2.payment_status = 'Pending')
                           WHERE m.member_id = :m")->bind(':m', $member_id)->single();
        $newPlan = $db->query("SELECT price FROM membership_plans WHERE plan_id = :p AND is_active = 1")->bind(':p', $newPlanId)->single();
        if (!$cur || $cur['amount'] === null) $fail('There is no pending payment to match a plan to.');
        // the payment = the plan + its one-time fees + any discount on file
        $extra = (float)($cur['fee_amount'] ?? 0) + (float)($cur['adjustment_amount'] ?? 0);
        if (!$newPlan || abs((float)$newPlan['price'] + $extra - (float)$cur['amount']) > 0.005) $fail('The chosen plan does not match the amount paid.');
        if ((int)$cur['membership_plan_id'] !== $newPlanId) {
            $oldPlanId = $cur['membership_plan_id'] !== null ? (int)$cur['membership_plan_id'] : null;
            $oldListPrice = $cur['list_price'] ?? null;
            $db->query("UPDATE members SET membership_plan_id = :p WHERE member_id = :m")
               ->bind(':p', $newPlanId)->bind(':m', $member_id)->execute();
            // keep the payment record pointing at the plan (and price) it now pays for
            $db->query("UPDATE payments SET plan_id = :p" . (jcPricingReady() ? ', list_price = :lp' : '') . " WHERE payment_id = :pid")
               ->bind(':p', $newPlanId)->bind(':pid', (int)$cur['payment_id']);
            if (jcPricingReady()) $db->bind(':lp', (float)$newPlan['price']);
            $db->execute();
        }
    }

    $result = approveMember($member_id, $user_id, $user_role, ($_POST['payment_confirmed'] ?? '') === '1', $entry);
    if ($result['success']) {
        logActivity('APPROVE_MEMBER', 'members', $member_id);
        if ($oldPlanId !== null || ($newPlanId > 0 && isset($cur) && (int)$cur['membership_plan_id'] !== $newPlanId)) logActivity('CHANGE_MEMBER_PLAN', 'members', $member_id);
    } else {
        if ($proofPath) jcDeletePaymentProof($proofPath);
        if ($newPlanId > 0 && isset($cur) && (int)$cur['membership_plan_id'] !== $newPlanId) {   // refused → undo the plan change
            $db->query("UPDATE members SET membership_plan_id = :p WHERE member_id = :m")
               ->bind(':p', $cur['membership_plan_id'] !== null ? (int)$cur['membership_plan_id'] : null)->bind(':m', $member_id)->execute();
            $db->query("UPDATE payments SET plan_id = :p" . (jcPricingReady() ? ', list_price = :lp' : '') . " WHERE payment_id = :pid")
               ->bind(':p', $cur['payment_plan_id'] !== null ? (int)$cur['payment_plan_id'] : null)->bind(':pid', (int)$cur['payment_id']);
            if (jcPricingReady()) $db->bind(':lp', $oldListPrice ?? null);
            $db->execute();
        }
    }
    echo json_encode($result);
    exit;
}

// Pick up flash messages set by the GET redirect above
if (!empty($_SESSION['approve_message'])) {
    $message = $_SESSION['approve_message'];
    unset($_SESSION['approve_message']);
}
if (!empty($_SESSION['approve_error'])) {
    $error = $_SESSION['approve_error'];
    unset($_SESSION['approve_error']);
}

// Handle rejection (POST + CSRF; answers JSON to the fetch in rejectModal)
if (isset($_POST['reject'])) {
    requirePostWithCsrf();
    $member_id = (int)($_POST['member_id'] ?? 0);
    $reason    = trim((string)($_POST['rejection_reason'] ?? ''));

    if ($member_id <= 0) {
        $error = 'Invalid member ID.';
    } elseif ($reason === '') {
        $error = 'Please enter a reason for the rejection — it is sent to the member.';
    } else {
        try {
            $db->beginTransaction();

            // Same rule as approval: Pending only, own branch only — refusal changes nothing.
            $refused = jcPendingMemberActionError($member_id, $user_id, $user_role, 'reject', true);
            if ($refused !== null) throw new RuntimeException($refused);

            $member = $db->query("SELECT m.user_id, u.email, u.first_name
                                  FROM members m JOIN users u ON u.user_id = m.user_id
                                  WHERE m.member_id = :member_id")
                         ->bind(':member_id', $member_id)
                         ->single();

            if (!$member) {
                throw new Exception('Member record not found.');
            }

            // Set member Inactive
            $db->query("UPDATE members SET membership_status = 'Inactive' WHERE member_id = :member_id")
               ->bind(':member_id', $member_id)
               ->execute();
            $stampRejected((int)$member_id, $reason);

            // Deactivate user account
            $db->query("UPDATE users SET is_active = 0 WHERE user_id = :user_id")
               ->bind(':user_id', $member['user_id'])
               ->execute();

            // ── Payment synchronisation on rejection ─────────────────────
            // Any Pending payment for this member must also be marked Failed
            // so the payments ledger stays consistent with the member status.
            $db->query("
                UPDATE payments
                SET    payment_status = 'Failed',
                       notes          = CONCAT(IFNULL(notes,''), '\nRejected: ', :reason)
                WHERE  member_id      = :member_id
                  AND  payment_status = 'Pending'
            ")
            ->bind(':reason',    $reason)
            ->bind(':member_id', $member_id)
            ->execute();
            // ── End payment synchronisation ───────────────────────────────

            // Rejection notification
            $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id)
                        VALUES (:user_id, 'Email', 'Membership Application Status',
                        :message, 'rejection', :member_id)")
               ->bind(':user_id',   $member['user_id'])
               ->bind(':message',   "Your membership application has been reviewed and was not approved at this time. Reason: " . $reason)
               ->bind(':member_id', $member_id)
               ->execute();

            $db->commit();

            $rejectionEmailBody = "<p>Hi {$member['first_name']},</p>"
                                 . "<p>Your JC Fitness membership application has been reviewed and was not approved at this time.</p>"
                                 . "<p><strong>Reason:</strong> " . htmlspecialchars($reason) . "</p>"
                                 . "<p>If you have questions, please contact your branch.</p>";
            queueEmail($member['email'], "Your JC Fitness Membership Application Status", $rejectionEmailBody);

            $message = "Member rejected successfully.";
            logActivity('REJECT_MEMBER', 'members', $member_id);

        } catch (Exception $e) {
            $db->rollback();
            $error = "Failed to reject member: " . $e->getMessage();
        }
    }
    header('Content-Type: application/json');
    echo json_encode($error ? ['success' => false, 'message' => $error] : ['success' => true, 'message' => $message]);
    exit;
}

// ── Pending list — server-side search / plan filter / sort / pagination ─────────
// Same columns and joins as getPendingMembers() (functions.php), always locked to
// the session branch (no branch on the account → no rows).
$view = ($_GET['view'] ?? '') === 'rejected' ? 'rejected' : 'pending';   // Pending | Rejected tab of this page
$p = jcTableParams(['applicant' => 'u.first_name', 'plan' => 'mp.plan_name', 'submitted' => 'm.created_at', 'rejected' => 'm.rejected_at'],
                   $view === 'rejected' ? 'rejected' : 'submitted', 'desc', 10);
$search      = sanitize($p['q']);
$plan_filter = (int)($_GET['plan_id'] ?? 0);
$pay_filter  = in_array($_GET['pay'] ?? '', ['none', 'has', 'spam'], true) ? $_GET['pay'] : '';   // payment view: none | has | spam
const AP_SPAM_DAYS = 14;   // no payment after this many days = "possible spam"
$review_id   = (int)($_GET['review'] ?? 0);   // ?review=ID (Members list / dashboard) — that member is listed first
unset($_GET['review']);                         // …once: sort / page links on this view don't carry it (it forces page 1)

$pend_from = "FROM members m
            JOIN users u ON m.user_id = u.user_id
            LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
            WHERE m.membership_status = 'Pending' AND u.branch_id = :branch_id";
$noPaySql = "NOT EXISTS (SELECT 1 FROM payments pp WHERE pp.member_id = m.member_id AND pp.payment_status = 'Pending')";
$spamDays = (int)AP_SPAM_DAYS;
$pend_all = $db->query("SELECT COUNT(*) AS c, MIN(m.created_at) AS oldest,
                               COALESCE(SUM($noPaySql), 0) AS no_pay,
                               COALESCE(SUM($noPaySql AND m.created_at < DATE_SUB(NOW(), INTERVAL $spamDays DAY)), 0) AS spam
                        $pend_from")->bind(':branch_id', (int)$branch_id)->single();
if ($search)          $pend_from .= " AND (u.first_name LIKE :search OR u.last_name LIKE :search OR u.email LIKE :search OR m.member_code LIKE :search)";
if ($plan_filter > 0) $pend_from .= " AND m.membership_plan_id = :plan_id";
if ($pay_filter === 'none')      $pend_from .= " AND $noPaySql";
elseif ($pay_filter === 'has')   $pend_from .= " AND NOT ($noPaySql)";
elseif ($pay_filter === 'spam')  $pend_from .= " AND $noPaySql AND m.created_at < DATE_SUB(NOW(), INTERVAL $spamDays DAY)";
$pendBind = function ($q) use ($branch_id, $search, $plan_filter) {
    $q->bind(':branch_id', (int)$branch_id);
    if ($search)          $q->bind(':search', "%$search%");
    if ($plan_filter > 0) $q->bind(':plan_id', $plan_filter);
    return $q;
};

// ── Reject all (the CURRENT filtered list — every page) ─────────────────────────────
// Same effect as the single Reject button, for every application in the filtered list: member
// Inactive, account deactivated, Pending payments Failed, the reason notified + emailed.
// POST + CSRF, typed confirmation. Pending applications of this branch only; ones that already
// have a completed payment are skipped. One summary row (who was rejected, which filter) goes to
// the audit trail in the SAME transaction — no audit row, no rejection — and each member also
// gets the usual REJECT_MEMBER entry.
if (isset($_POST['reject_all'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $fail = function ($msg) { echo json_encode(['success' => false, 'message' => $msg]); exit; };
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));
    if ($reason === '') $fail('Please enter a reason for the rejection — it is sent to every applicant.');
    if (trim((string)($_POST['confirm_text'] ?? '')) !== 'REJECT') $fail('Type REJECT to confirm.');
    // Ticked rows only (ids[]), else the whole filtered list. Either way: Pending, this branch, inside the filter.
    $pickIds = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($i) => $i > 0));
    $idSql = $pickIds ? ' AND m.member_id IN (' . implode(',', $pickIds) . ')' : '';
    $rows = $pendBind($db->query("SELECT m.member_id, m.user_id, m.member_code, u.first_name, u.last_name, u.email, mp.plan_name,
                (SELECT COUNT(*) FROM payments px WHERE px.member_id = m.member_id AND px.payment_status NOT IN ('Pending', 'Failed')) AS other_pay
            $pend_from$idSql"))->resultSet();
    if (!$rows) $fail($pickIds ? 'None of the selected applications can be rejected (already handled?).' : 'There are no applications to reject in this list.');

    $done = []; $skipped = 0;
    try {
        $db->beginTransaction();
        foreach ($rows as $r) {
            if ((int)$r['other_pay'] > 0) { $skipped++; continue; }   // has a completed payment — leave it
            $mid = (int)$r['member_id']; $uid = (int)$r['user_id'];
            $db->query("UPDATE members SET membership_status = 'Inactive' WHERE member_id = :m AND membership_status = 'Pending'")->bind(':m', $mid)->execute();
            $stampRejected($mid, $reason);
            $db->query("UPDATE users SET is_active = 0 WHERE user_id = :u")->bind(':u', $uid)->execute();
            $db->query("UPDATE payments SET payment_status = 'Failed', notes = CONCAT(IFNULL(notes,''), '\nRejected: ', :reason)
                        WHERE member_id = :m AND payment_status = 'Pending'")->bind(':reason', $reason)->bind(':m', $mid)->execute();
            $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id)
                        VALUES (:u, 'Email', 'Membership Application Status', :msg, 'rejection', :m)")
               ->bind(':u', $uid)
               ->bind(':msg', "Your membership application has been reviewed and was not approved at this time. Reason: " . $reason)
               ->bind(':m', $mid)->execute();
            $done[] = ['member_id' => $mid, 'code' => $r['member_code'],
                       'name' => html_entity_decode(trim($r['first_name'] . ' ' . $r['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                       'email' => $r['email'], 'plan' => $r['plan_name'], 'first_name' => $r['first_name']];
        }
        if (!$done) throw new RuntimeException('Nothing was rejected: every application in this list has a completed payment.');

        $payLabels = ['' => 'All payments', 'none' => 'No payment yet', 'has' => 'Payment submitted', 'spam' => 'Possible spam'];
        $db->query("INSERT INTO audit_logs (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent, created_at)
                    VALUES (:uid, 'BULK_REJECT_MEMBERS', 'members', 0, :old, :new, :ip, :ua, NOW())")
           ->bind(':uid', (int)$user_id)
           ->bind(':old', json_encode(array_map(fn($d) => array_diff_key($d, ['first_name' => 1]), array_slice($done, 0, 500)), JSON_UNESCAPED_UNICODE))
           ->bind(':new', json_encode(['rejected' => count($done), 'skipped_with_payment' => $skipped, 'reason' => $reason, 'branch_id' => (int)$branch_id, 'scope' => $pickIds ? 'selected rows' : 'whole filtered list',
                                       'filter' => ['payment' => $payLabels[$pay_filter] ?? 'All payments', 'plan_id' => $plan_filter ?: null, 'search' => $search ?: null]],
                                      JSON_UNESCAPED_UNICODE))
           ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? '')
           ->bind(':ua', substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255))
           ->execute();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('Bulk reject failed: ' . $e->getMessage());
        $fail('Could not reject: ' . $e->getMessage());
    }
    foreach ($done as $d) {
        logActivity('REJECT_MEMBER', 'members', $d['member_id']);
        try {
            queueEmail($d['email'], "Your JC Fitness Membership Application Status",
                "<p>Hi {$d['first_name']},</p>"
                . "<p>Your JC Fitness membership application has been reviewed and was not approved at this time.</p>"
                . "<p><strong>Reason:</strong> " . htmlspecialchars($reason) . "</p>"
                . "<p>If you have questions, please contact your branch.</p>");
        } catch (Throwable $e) { error_log('Bulk reject email: ' . $e->getMessage()); }
    }
    echo json_encode(['success' => true, 'rejected' => count($done), 'skipped' => $skipped,
        'message' => count($done) . ' application' . (count($done) === 1 ? '' : 's') . ' rejected.' . ($skipped ? " $skipped skipped (they have a completed payment)." : '')]);
    exit;
}

// ── Restore a rejected applicant (POST + CSRF → JSON) ────────────────────────────────
// Rejected → Pending, account active again, the rejection details cleared (the history stays in the
// audit trail). The old payment stays Failed — the payment is entered again when approving.
if (isset($_POST['restore_members'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $fail = function ($msg) { echo json_encode(['success' => false, 'message' => $msg]); exit; };
    if (!$hasRejCols) $fail('Run add_rejection_columns.sql first.');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($i) => $i > 0)));
    if (!$ids) $fail('Select at least one applicant to restore.');
    $rows = $db->query("SELECT m.member_id, m.user_id, m.member_code, m.rejected_at, m.rejection_reason, u.first_name, u.last_name, u.email, mp.plan_name
                        FROM members m JOIN users u ON u.user_id = m.user_id
                        LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                        WHERE m.membership_status = 'Inactive' AND m.rejected_at IS NOT NULL AND u.branch_id = :b
                          AND m.member_id IN (" . implode(',', $ids) . ")")
                 ->bind(':b', (int)$branch_id)->resultSet();
    if (!$rows) $fail('These applicants can no longer be restored (already restored?).');
    $done = [];
    try {
        $db->beginTransaction();
        foreach ($rows as $r) {
            $mid = (int)$r['member_id'];
            $db->query("UPDATE members SET membership_status = 'Pending', rejected_at = NULL, rejected_by = NULL, rejection_reason = NULL
                        WHERE member_id = :m AND membership_status = 'Inactive'")->bind(':m', $mid)->execute();
            $db->query("UPDATE users SET is_active = 1 WHERE user_id = :u")->bind(':u', (int)$r['user_id'])->execute();
            $done[] = ['member_id' => $mid, 'code' => $r['member_code'],
                       'name' => html_entity_decode(trim($r['first_name'] . ' ' . $r['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                       'email' => $r['email'], 'plan' => $r['plan_name'],
                       'was_rejected_at' => $r['rejected_at'], 'was_rejected_for' => $r['rejection_reason']];
        }
        // Audit trail — one row for the whole restore (same transaction: no audit row, no restore)
        $db->query("INSERT INTO audit_logs (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent, created_at)
                    VALUES (:uid, 'RESTORE_MEMBER', 'members', :rid, :old, :new, :ip, :ua, NOW())")
           ->bind(':uid', (int)$user_id)
           ->bind(':rid', count($done) === 1 ? (int)$done[0]['member_id'] : 0)
           ->bind(':old', json_encode(array_slice($done, 0, 500), JSON_UNESCAPED_UNICODE))
           ->bind(':new', json_encode(['restored' => count($done), 'status' => 'Pending', 'branch_id' => (int)$branch_id], JSON_UNESCAPED_UNICODE))
           ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? '')
           ->bind(':ua', substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255))
           ->execute();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('Restore members failed: ' . $e->getMessage());
        $fail('Could not restore: ' . $e->getMessage());
    }
    echo json_encode(['success' => true, 'restored' => count($done),
        'message' => count($done) . ' applicant' . (count($done) === 1 ? '' : 's') . ' moved back to Pending.']);
    exit;
}

// Defaults for the Rejected tab (the Pending-only queries below are skipped there)
$pending_members = []; $approveData = []; $apReady = 0; $pending_total = 0; $apFilters = ''; $apFiltered = false;
$apPendingAll = (int)($pend_all['c'] ?? 0);
$rejected = []; $rej_total = 0; $rej_sum = ['c' => 0, 'm30' => 0, 'latest' => null];

if ($view === 'pending') {
$pending_total = (int)($pendBind($db->query("SELECT COUNT(*) AS c $pend_from"))->single()['c'] ?? 0);
if ($review_id) { $p['page'] = 1; $p['offset'] = 0; }
jcTableClamp($p, $pending_total);
$pq = $pendBind($db->query("SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, u.branch_id, mp.plan_name,
               hd.any_yes AS parq_any_yes, hd.q1 AS parq_q1, hd.q2 AS parq_q2, hd.q3 AS parq_q3, hd.q4 AS parq_q4,
               hd.q5 AS parq_q5, hd.q6 AS parq_q6, hd.q7 AS parq_q7,
               g.guardian_name, g.guardian_phone
        " . str_replace('WHERE m.membership_status', "LEFT JOIN member_health_declarations hd ON hd.declaration_id =
                 (SELECT MAX(h2.declaration_id) FROM member_health_declarations h2 WHERE h2.member_id = m.member_id)
            LEFT JOIN member_guardians g ON g.guardian_id =
                 (SELECT MAX(g2.guardian_id) FROM member_guardians g2 WHERE g2.member_id = m.member_id)
            WHERE m.membership_status", $pend_from) . "
        ORDER BY " . ($review_id ? "(m.member_id = :review) DESC, " : '') . "{$p['order_sql']}, m.member_id DESC
        LIMIT :lim OFFSET :off"));
if ($review_id) $pq->bind(':review', $review_id);
$pending_members = $pq->bind(':lim', $p['per_page'], PDO::PARAM_INT)->bind(':off', $p['offset'], PDO::PARAM_INT)->resultSet();

// The payment approval confirms, for EVERY pending member of the branch (one query — it also
// feeds the "Ready to approve" tile): the latest Pending payment, the plan price, and each
// check of the shared payment rule (includes/payment_proofs.php jcPaymentChecks()). A sign-up's
// payment is only ever confirmed here — Payments links back to this page for it.
require_once '../includes/payment_proofs.php';
require_once '../includes/plan_pricing.php';
require_once '../includes/rental_payments.php';   // jcRentalReady(): payments.payment_category exists
$pendPay = [];   // member_id => latest Pending payment (payment_id NULL = none) + plan_price + due + checks + error
foreach ($db->query("SELECT p.*, m.member_id, m.membership_plan_id, mp.price AS plan_price, p.notes AS payment_notes
                     FROM members m
                     JOIN users u ON u.user_id = m.user_id
                     LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                     LEFT JOIN payments p ON p.payment_id =
                          (SELECT MAX(p2.payment_id) FROM payments p2 WHERE p2.member_id = m.member_id AND p2.payment_status = 'Pending'"
                          . (jcRentalReady() ? " AND p2.payment_category = 'Membership'" : '') . ")
                     WHERE m.membership_status = 'Pending' AND u.branch_id = :bid")
             ->bind(':bid', (int)$branch_id)->resultSet() as $r) {
    // The shared rule (includes/payment_proofs.php jcPaymentExpected): the price it was sold at (or
    // the plan / chosen length's price for an older row) + the one-time sign-up fees + any discount.
    // An older sign-up saved before fee_amount existed may include today's fees without saying so.
    $r['member_id'] = (int)$r['member_id'];   // p.* has no member_id when there's no payment
    $exp = $r['payment_id'] ? jcPaymentExpected($r, $r['membership_plan_id'], true) : null;
    $expect = $exp['expected'] ?? null; $priceOf = $exp['price_of'] ?? 'the plan price';
    // what approval charges when the BA enters the details (approveMember): the plan + today's fees
    $r['due'] = $exp ? $expect : ($r['plan_price'] !== null ? round((float)$r['plan_price'] + (jcPricingReady() ? jcSignupFeesTotal() : 0), 2) : null);
    // proof not required: approving = the BA checked the money in the account (approveMember)
    $r['checks'] = $r['payment_id'] ? jcPaymentChecks($r['payment_method'], $r['reference_number'], $r['proof_of_payment'],
                                                      $r['amount'], $expect, (int)$r['payment_id'], $priceOf, false) : [];
    $r['error'] = $r['payment_id'] ? null : 'No payment on file yet — enter the payment details.';
    foreach ($r['checks'] as $c) if ($c['ok'] === false) { $r['error'] = $c['message']; break; }   // = jcPaymentConfirmError()
    $pendPay[(int)$r['member_id']] = $r;
}
$apReady = count(array_filter($pendPay, fn($r) => $r['error'] === null));

$apPlanPrices = $db->query("SELECT plan_id, plan_name, price FROM membership_plans WHERE is_active = 1 ORDER BY price")->resultSet();
$approveData = [];   // member_id => what the approve dialog shows
foreach ($pending_members as &$m) {
    $pay = $pendPay[(int)$m['member_id']] ?? null;
    $has = $pay && $pay['payment_id'];
    foreach (['amount' => 'payment_amount', 'payment_method' => 'payment_method', 'payment_status' => 'payment_status_val', 'reference_number' => 'reference_number',
              'proof_of_payment' => 'proof_of_payment', 'payment_id' => 'payment_id', 'payment_date' => 'payment_date',
              'receipt_number' => 'receipt_number', 'payment_notes' => 'payment_notes'] as $src => $dst) {
        $m[$dst] = $has ? $pay[$src] : null;
    }
    $proofFile = $has ? jcPaymentProofFile($pay['proof_of_payment']) : null;
    $approveData[(int)$m['member_id']] = [
        'name'       => html_entity_decode(trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'plan'       => html_entity_decode((string)($m['plan_name'] ?? '—'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'plan_price' => $pay && $pay['plan_price'] !== null ? (float)$pay['plan_price'] : null,
        'due'        => $pay && $pay['due'] !== null ? (float)$pay['due'] : null,   // plan + one-time fees (± a discount on file)
        // active plans priced exactly what was paid — offered when the amount doesn't match the member's plan
        'plan_options' => $has ? array_values(array_map(
            fn($pl) => ['id' => (int)$pl['plan_id'], 'name' => html_entity_decode((string)$pl['plan_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'price' => (float)$pl['price']],
            // (the payment = that plan + its one-time fees + any discount on file)
            array_filter($apPlanPrices, fn($pl) => abs((float)$pl['price'] + (float)($pay['fee_amount'] ?? 0) + (float)($pay['adjustment_amount'] ?? 0) - (float)$pay['amount']) < 0.005
                                                   && (int)$pl['plan_id'] !== (int)($m['membership_plan_id'] ?? 0) && !jcIsSpecialOfferPlan((int)$pl['plan_id'])))) : [],
        'payment'    => $has ? ['method' => $pay['payment_method'], 'amount' => (float)$pay['amount'], 'reference' => $pay['reference_number'],
                                'receipt' => $pay['receipt_number'], 'date' => $pay['payment_date'],
                                'proof_url' => $proofFile ? '../payment_proof.php?payment_id=' . (int)$pay['payment_id'] : null,
                                'proof_img' => $proofFile && in_array(strtolower(pathinfo($proofFile, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true)] : null,
        'checks'     => array_map(fn($c) => ['key' => $c['key'], 'label' => $c['label'], 'ok' => $c['ok']], $has ? $pay['checks'] : []),
        // null = ready to confirm; otherwise why not (the dialog then asks for the details, or — amount — says it can't be approved as is).
        // Not `$pay['error'] ?? …`: a passing payment's error IS null, and ?? would turn it into "no payment".
        'payment_error' => $pay ? $pay['error'] : 'No payment on file yet — enter the payment details.',
    ];
}
unset($m);

$apPlans = $db->query("SELECT plan_id, plan_name FROM membership_plans WHERE is_active = 1 ORDER BY price")->resultSet();
$apFilters = '<select class="jc-select" name="plan_id" aria-label="Plan"><option value="">All plans</option>';
foreach ($apPlans as $pl) $apFilters .= '<option value="' . (int)$pl['plan_id'] . '"' . ($plan_filter === (int)$pl['plan_id'] ? ' selected' : '') . '>' . jcE($pl['plan_name']) . '</option>';
$apFilters .= '</select>';
$apPayOpts = ['' => 'All payments', 'none' => 'No payment yet', 'has' => 'Payment submitted', 'spam' => 'Possible spam'];
$apFilters .= '<select class="jc-select" name="pay" aria-label="Payment">';
foreach ($apPayOpts as $k => $lbl) $apFilters .= '<option value="' . $k . '"' . ($pay_filter === $k ? ' selected' : '') . '>' . jcE($lbl) . '</option>';
$apFilters .= '</select>';
$apFiltered = $search !== '' || $plan_filter > 0 || $pay_filter !== '';
$apPendingAll = (int)($pend_all['c'] ?? 0);
}   // end Pending-only data

// ── Rejected tab data (needs members.rejected_at — add_rejection_columns.sql) ───────
if ($view === 'rejected') {
    $apFiltered = $search !== '' || $plan_filter > 0;
    if ($hasRejCols) {
        $rfrom = "FROM members m
                  JOIN users u ON m.user_id = u.user_id
                  LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                  LEFT JOIN users ru ON ru.user_id = m.rejected_by
                  WHERE m.membership_status = 'Inactive' AND m.rejected_at IS NOT NULL AND u.branch_id = :branch_id";
        $rej_sum = $db->query("SELECT COUNT(*) AS c, COALESCE(SUM(m.rejected_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)), 0) AS m30, MAX(m.rejected_at) AS latest $rfrom")
                      ->bind(':branch_id', (int)$branch_id)->single() ?: $rej_sum;
        if ($search)          $rfrom .= " AND (u.first_name LIKE :search OR u.last_name LIKE :search OR u.email LIKE :search OR m.member_code LIKE :search)";
        if ($plan_filter > 0) $rfrom .= " AND m.membership_plan_id = :plan_id";
        $rBind = function ($q) use ($branch_id, $search, $plan_filter) {
            $q->bind(':branch_id', (int)$branch_id);
            if ($search)          $q->bind(':search', "%$search%");
            if ($plan_filter > 0) $q->bind(':plan_id', $plan_filter);
            return $q;
        };
        $rej_total = (int)($rBind($db->query("SELECT COUNT(*) AS c $rfrom"))->single()['c'] ?? 0);
        jcTableClamp($p, $rej_total);
        $rejected = $rBind($db->query("SELECT m.member_id, m.member_code, m.rejected_at, m.rejection_reason, u.first_name, u.last_name, u.email, u.contact_number,
                                              mp.plan_name, CONCAT(ru.first_name, ' ', ru.last_name) AS rejected_by_name
                                       $rfrom ORDER BY {$p['order_sql']}, m.member_id DESC LIMIT :lim OFFSET :off"))
            ->bind(':lim', $p['per_page'], PDO::PARAM_INT)->bind(':off', $p['offset'], PDO::PARAM_INT)->resultSet();
        $rPlans = $db->query("SELECT plan_id, plan_name FROM membership_plans WHERE is_active = 1 ORDER BY price")->resultSet();
        $apFilters = '<select class="jc-select" name="plan_id" aria-label="Plan"><option value="">All plans</option>';
        foreach ($rPlans as $pl) $apFilters .= '<option value="' . (int)$pl['plan_id'] . '"' . ($plan_filter === (int)$pl['plan_id'] ? ' selected' : '') . '>' . jcE($pl['plan_name']) . '</option>';
        $apFilters .= '</select>';
    }
}
$dx = fn($x) => html_entity_decode((string)($x ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
?>
<?php /* Live page (assets/js/jc-ui.js): search, plan, sort and paging swap the data-jc-part sections in
         place; an approve / reject refreshes the same view (reload() below). */ ?>
<div class="jc-page" data-jc-live="ba-approve" data-jc-url="<?= jcE(jcUrl()) ?>">
<style>
/* Select mode: the tick boxes and the action bar only exist after "Select" is pressed */
#pendingTable .ap-selcol { display: none; width: 52px; padding-left: 18px; padding-right: 0; overflow: visible; text-overflow: clip; }
#pendingTable.is-selecting .ap-selcol { display: table-cell; }
#pendingTable .ap-selcol .form-check-input { width: 1.1rem; height: 1.1rem; margin: 0; vertical-align: middle; cursor: pointer; }
#pendingTable.is-selecting tbody tr { cursor: pointer; }
#pendingTable tbody tr.is-picked > td { background: color-mix(in srgb, var(--bs-danger, #dc3545) 7%, transparent); }
.ap-bulkbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
    padding: 10px 18px; border-top: 1px solid color-mix(in srgb, currentColor 12%, transparent);
    border-bottom: 1px solid color-mix(in srgb, currentColor 12%, transparent);
    background: color-mix(in srgb, currentColor 4%, transparent); animation: apBarIn .16s ease-out; }
.ap-bulkbar[hidden] { display: none; }
.ap-bulk-all { display: inline-flex; align-items: center; gap: 10px; margin: 0; font-weight: 600; cursor: pointer; }
.ap-bulk-all .form-check-input { width: 1.1rem; height: 1.1rem; margin: 0; cursor: pointer; }
.ap-bulk-actions { display: inline-flex; align-items: center; gap: 8px; }
@keyframes apBarIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: none; } }
</style>

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Approve members</h2>
            <p class="jc-page-sub"><?= $view === 'rejected' ? 'Rejected applicants · who, when and why · restore anyone who should be reconsidered' : 'New sign-ups · check the payment and approve in one step' ?> · <?= jcE(getBranchName($branch_id)) ?></p>
        </div>
    </div>

    <?php if (!$hasRejCols): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <div>Rejections are not being remembered yet. Run <strong>add_rejection_columns.sql</strong> once on the database to turn on the Rejected list.</div></div>
    <?php endif; ?>

    <nav class="jc-tabbar" aria-label="Approve members views">
        <?php if ($view === 'pending'): ?>
        <span class="jc-tabbar-item is-active" aria-current="page">Pending</span>
        <a class="jc-tabbar-item" href="approve_members.php?view=rejected" onclick="loadContent('approve_members.php?view=rejected', 'Approve Members'); return false;">Rejected</a>
        <?php else: ?>
        <a class="jc-tabbar-item" href="approve_members.php" onclick="loadContent('approve_members.php', 'Approve Members'); return false;">Pending</a>
        <span class="jc-tabbar-item is-active" aria-current="page">Rejected</span>
        <?php endif; ?>
    </nav>

    <?php if ($view === 'pending'): ?>
    <div class="jc-alert jc-alert--info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
        <div>A new member's first payment is confirmed <strong>here</strong>, when you approve them — it is not verified separately on Payments.
            Payments is for renewals of existing members.</div></div>
    <?php endif; ?>

    <?php if ($message): ?>
    <div class="jc-alert jc-alert--success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><?= jcE($message) ?></div></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div><?= jcE($error) ?></div></div>
    <?php endif; ?>

    <?php if ($view === 'pending'): ?>
    <div class="jc-stat-grid jc-stat-grid--3" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Pending requests', 'value' => number_format($apPendingAll), 'variant' => $apPendingAll > 0 ? 'warning' : 'neutral',
                    'sub' => $apPendingAll > 0 ? 'Awaiting your review' : 'All caught up']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Ready to approve', 'value' => number_format($apReady), 'variant' => $apReady > 0 ? 'success' : 'neutral',
                    'sub' => $apPendingAll - $apReady > 0 ? number_format($apPendingAll - $apReady) . ' still need payment details' : ($apPendingAll > 0 ? 'Every payment passes the checks' : 'Nothing waiting')]) ?>
        <?= jcStat(['icon' => 'fa-hourglass-half', 'label' => 'Oldest request', 'value' => $pend_all['oldest'] ? jcE(timeAgo($pend_all['oldest'])) : '—', 'variant' => 'neutral',
                    'sub' => $pend_all['oldest'] ? 'Submitted ' . jcDateTime($pend_all['oldest']) : 'No requests waiting']) ?>
    </div>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Pending approvals', 'count' => $pending_total, 'noun' => 'request', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search name, email or code…', 'filters' => $apFilters,
                            'keep' => ['view'],
                            'actions' => '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" id="apSelectBtn" onclick="toggleSelectMode(true)"><i class="fa-regular fa-square-check" aria-hidden="true"></i>Select</button><button type="button" class="jc-btn jc-btn--danger jc-btn--sm" id="apRejectBtn" onclick="openRejectAllModal()"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i><span>Reject all</span></button>']) ?>
        <div class="ap-bulkbar" id="apBulkBar" hidden>
            <label class="ap-bulk-all"><input type="checkbox" class="form-check-input" id="apSelAll" aria-label="Select all on this page"><span id="apBulkCount">Select applicants</span></label>
            <div class="ap-bulk-actions">
                <button type="button" class="jc-btn jc-btn--danger jc-btn--sm" id="apRejectSelBtn" onclick="openRejectAllModal()" disabled><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>Reject selected</button>
                <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" onclick="toggleSelectMode(false)">Cancel</button>
            </div>
        </div>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" id="pendingTable" style="--jc-table-min: 920px">
                <thead data-jc-part="thead"><tr>
                    <th class="ap-selcol" style="width:52px"><span class="jc-sr-only">Select</span></th>
                    <?= jcSortTh('Applicant', 'applicant', $p, '', 'style="width:100%"') ?>
                    <th data-priority="mid" style="width:184px">Code / Contact</th>
                    <?= jcSortTh('Plan', 'plan', $p, '', 'style="width:62%"') ?>
                    <th style="width:78%">Payment</th>
                    <?= jcSortTh('Submitted', 'submitted', $p, 'jc-col-date') ?>
                    <th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$pending_members):
                    echo jcEmptyRow(7, $apFiltered ? 'No applicants match' : 'All caught up',
                        $apFiltered ? 'Try a different search, plan or payment filter.' : 'There are no pending registrations for ' . getBranchName($branch_id) . '.',
                        $apFiltered ? 'fa-magnifying-glass' : 'fa-circle-check',
                        $apFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="approve_members.php" data-jc-nav>Clear filters</a>' : '');
                else: foreach ($pending_members as $member):
                    $ad = $approveData[(int)$member['member_id']] ?? null; $ap = $ad['payment'] ?? null;
                    $fullName = ($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? '');
                    $detail = [
                        'member_id' => $member['member_id'],
                        'full_name' => $fullName,
                        'first_name' => $member['first_name'] ?? '',
                        'last_name' => $member['last_name'] ?? '',
                        'email' => $member['email'] ?? '—',
                        'contact_number' => $member['contact_number'] ?? '—',
                        'branch_name' => getBranchName($member['branch_id'] ?? $branch_id),
                        'plan_name' => $member['plan_name'] ?? 'Not selected',
                        'experience_level' => $member['experience_level'] ?? 'Beginner',
                        'preferred_workout_time' => $member['preferred_workout_time'] ?? 'Not specified',
                        'referral_source' => jcAcquisitionLabel($member['referral_source'] ?? null, $member['referral_source_other'] ?? null),
                        // the "Others" goal in their words; older rows were stored escaped — the JS escapes it once
                        'fitness_goals' => html_entity_decode((string)($member['fitness_goals'] ?? ''), ENT_QUOTES, 'UTF-8') ?: 'Not specified',
                        'health_conditions' => $member['health_conditions'] ?? '',
                        'emergency_contact_name' => $member['emergency_contact_name'] ?? 'Not provided',
                        'emergency_contact_number' => $member['emergency_contact_number'] ?? 'Not provided',
                        'created_at' => $member['created_at'] ?? date('Y-m-d H:i:s'),
                        'member_code' => $member['member_code'] ?? 'Pending',
                        'height' => $member['height'] ?? null,
                        'weight' => $member['weight'] ?? null,
                        'fitness_goal' => $member['fitness_goal'] ?? null,
                        'registered_from' => $member['registered_from'] ?? 'online',
                        // Contract fields + PARQ (null when the member signed up before the declaration existed)
                        'address'       => $member['address'] ?? null,
                        'birthdate'     => $member['birthdate'] ?? null,
                        'gender'        => $member['gender'] ?? null,
                        'emergency_contact_relationship' => $member['emergency_contact_relationship'] ?? null,
                        'guardian_name' => $member['guardian_name'] ?? null,
                        'guardian_phone'=> $member['guardian_phone'] ?? null,
                        'parq_any_yes'  => isset($member['parq_any_yes']) ? (int)$member['parq_any_yes'] : null,
                        'parq_answers'  => isset($member['parq_any_yes']) ? array_map(fn($i) => (int)$member["parq_q$i"], range(1, 7)) : null,
                        'payment_amount'     => $member['payment_amount']     ?? null,
                        'payment_method'     => $member['payment_method']     ?? null,
                        'payment_status_val' => $member['payment_status_val'] ?? null,
                        'reference_number'   => $member['reference_number']   ?? null,
                        'proof_of_payment'   => $member['proof_of_payment']   ?? null,
                        'payment_id'         => $member['payment_id']         ?? null,
                        'payment_date'       => $member['payment_date']       ?? null,
                        'receipt_number'     => $member['receipt_number']     ?? null,
                        'payment_notes'      => $member['payment_notes']      ?? null,
                    ];
                ?>
                    <tr>
                        <td class="ap-selcol"><input type="checkbox" class="form-check-input ap-sel" value="<?= (int)$member['member_id'] ?>" aria-label="Select <?= jcE(html_entity_decode($fullName, ENT_QUOTES)) ?>"></td>
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?= jcE(jcInitials($member['first_name'] ?? '', $member['last_name'] ?? '')) ?></span>
                            <div class="jc-cell-text">
                                <div class="jc-cell-name"><?= jcE(html_entity_decode($fullName, ENT_QUOTES)) ?>
                                    <?php if (!empty($member['parq_any_yes'])): ?><span class="jc-badge jc-badge--danger" title="Answered Yes to at least one PARQ health question — advised to consult a doctor">PARQ: Yes</span><?php endif; ?></div>
                                <div class="jc-cell-sub jc-truncate" title="<?= jcE($member['email'] ?? '') ?>"><?= jcE($member['email'] ?? '—') ?></div>
                            </div>
                        </div></td>
                        <td data-priority="mid"><div><?= jcE($member['member_code'] ?? 'Pending') ?></div><div class="jc-cell-sub"><?= jcE($member['contact_number'] ?? '—') ?></div></td>
                        <td><?= !empty($member['plan_name']) ? jcE($member['plan_name']) : '<span class="jc-text-muted">Not selected</span>' ?></td>
                        <td>
                            <?php if ($ap): $payErr = $ad['payment_error'] ?? null; ?>
                            <div><?= jcE($ap['method']) ?> · <?= jcE(jcMoney($ap['amount'])) ?></div>
                            <?php if ($payErr !== null): ?>
                            <div class="jc-cell-sub jc-cell-warn jc-truncate" title="<?= jcE($payErr) ?>"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <?= jcE($payErr) ?></div>
                            <?php else: ?>
                            <div class="jc-cell-sub"><span class="jc-badge jc-badge--success">Ready</span> Ref <?= jcE($ap['reference'] ?: '—') ?></div>
                            <?php endif; ?>
                            <?php else: ?>
                            <span class="jc-badge jc-badge--warning" title="<?= jcE($ad['payment_error'] ?? 'No payment on file') ?>">No payment yet</span>
                            <?php endif; ?>
                        </td>
                        <?php $subAt = strtotime((string)$member['created_at']) < strtotime('-30 days') ? jcTime($member['created_at']) : timeAgo($member['created_at']); /* older: the time, not the date twice */ ?>
                        <td title="<?= jcE(jcDateTime($member['created_at'])) ?>"><div><?= jcE(jcDate($member['created_at'])) ?></div><div class="jc-cell-sub"><?= jcE($subAt) ?></div></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View details', "onclick='viewMemberDetails(" . json_encode($detail, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ")'") ?>
                            <?= jcIconBtn('fa-check', 'Confirm payment & approve', 'onclick="openApprovePayModal(' . (int)$member['member_id'] . ')"') ?>
                            <?= jcIconBtn('fa-circle-xmark', 'Reject application', 'onclick="showRejectModal(' . (int)$member['member_id'] . ', ' . jcE(json_encode(html_entity_decode($fullName, ENT_QUOTES))) . ')"') ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($pending_total, $p, 'data-jc-part="footer"') ?>
    </section>
    <?php /* What the approve dialog shows for the rows on screen — a part, so a live swap (approve,
             search, page) brings the matching data with the rows (a <script> constant went stale) */ ?>
    <div hidden data-jc-part="approve-data" data-json="<?= jcE(json_encode((object)$approveData)) ?>"></div>

    <?php else: /* ═══ REJECTED TAB ═══ */ ?>
    <?php if (!$hasRejCols): ?>
    <div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <div>The Rejected list is not set up yet. Run <strong>add_rejection_columns.sql</strong> once on the database, then reload this page.</div></div>
    <?php else: ?>
    <div class="jc-stat-grid jc-stat-grid--3" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-user-xmark', 'label' => 'Rejected applicants', 'value' => number_format((int)$rej_sum['c']), 'variant' => 'neutral', 'sub' => 'Kept here in case you need them']) ?>
        <?= jcStat(['icon' => 'fa-calendar-days', 'label' => 'Last 30 days', 'value' => number_format((int)$rej_sum['m30']), 'variant' => 'neutral', 'sub' => 'Rejected recently']) ?>
        <?= jcStat(['icon' => 'fa-clock-rotate-left', 'label' => 'Latest rejection', 'value' => !empty($rej_sum['latest']) ? jcE(timeAgo($rej_sum['latest'])) : '—', 'variant' => 'neutral',
                    'sub' => !empty($rej_sum['latest']) ? jcDateTime($rej_sum['latest']) : 'None yet']) ?>
    </div>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Rejected', 'count' => $rej_total, 'noun' => 'applicant', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search name, email or code…', 'filters' => $apFilters, 'keep' => ['view'],
                            'actions' => '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" id="apSelectBtn" onclick="toggleSelectMode(true)"><i class="fa-regular fa-square-check" aria-hidden="true"></i>Select</button>']) ?>
        <div class="ap-bulkbar" id="apBulkBar" hidden>
            <label class="ap-bulk-all"><input type="checkbox" class="form-check-input" id="apSelAll" aria-label="Select all on this page"><span id="apBulkCount">Select applicants</span></label>
            <div class="ap-bulk-actions">
                <button type="button" class="jc-btn jc-btn--primary jc-btn--sm" id="apRestoreBtn" onclick="openRestoreSelected()" disabled><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore selected</button>
                <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" onclick="toggleSelectMode(false)">Cancel</button>
            </div>
        </div>
        <div class="jc-table-wrap">
            <?php /* same id as the Pending table so the shared tick-box code (select all / count) works on both */ ?>
            <table class="jc-table jc-table--fixed" id="pendingTable" style="--jc-table-min: 980px">
                <thead data-jc-part="thead"><tr>
                    <th class="ap-selcol" style="width:52px"><span class="jc-sr-only">Select</span></th>
                    <?= jcSortTh('Applicant', 'applicant', $p, '', 'style="width:70%"') ?>
                    <th data-priority="mid" style="width:184px">Code / Contact</th>
                    <?= jcSortTh('Plan', 'plan', $p, '', 'style="width:40%"') ?>
                    <?= jcSortTh('Rejected', 'rejected', $p, 'jc-col-date') ?>
                    <th data-priority="low" style="width:34%">Rejected by</th>
                    <th style="width:100%">Reason</th>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$rejected):
                    echo jcEmptyRow(8, $apFiltered ? 'No applicants match' : 'No rejected applicants',
                        $apFiltered ? 'Try a different search or plan.' : 'Anyone you reject will appear here.',
                        $apFiltered ? 'fa-magnifying-glass' : 'fa-user-check',
                        $apFiltered ? '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="loadContent(\'approve_members.php?view=rejected\', \'Approve Members\')">Clear filters</button>' : '');
                else: foreach ($rejected as $r):
                    $rfull = $dx(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')));
                ?>
                    <tr>
                        <td class="ap-selcol"><input type="checkbox" class="form-check-input ap-sel" value="<?= (int)$r['member_id'] ?>" data-name="<?= jcE($rfull) ?>" aria-label="Select <?= jcE($rfull) ?>"></td>
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?= jcE(jcInitials($r['first_name'] ?? '', $r['last_name'] ?? '')) ?></span>
                            <div class="jc-cell-text">
                                <div class="jc-cell-name"><?= jcE($rfull) ?></div>
                                <div class="jc-cell-sub jc-truncate" title="<?= jcE($r['email'] ?? '') ?>"><?= jcE($r['email'] ?? '—') ?></div>
                            </div></div></td>
                        <td data-priority="mid"><div><?= jcE($r['member_code'] ?? '—') ?></div><div class="jc-cell-sub"><?= jcE($r['contact_number'] ?? '—') ?></div></td>
                        <td><?= !empty($r['plan_name']) ? jcE($r['plan_name']) : '<span class="jc-text-muted">Not selected</span>' ?></td>
                        <td title="<?= jcE(jcDateTime($r['rejected_at'])) ?>"><div><?= jcE(jcDate($r['rejected_at'])) ?></div><div class="jc-cell-sub"><?= jcE(timeAgo($r['rejected_at'])) ?></div></td>
                        <td data-priority="low"><?= trim((string)$r['rejected_by_name']) !== '' ? jcE($dx($r['rejected_by_name'])) : '<span class="jc-text-muted">—</span>' ?></td>
                        <td><?= !empty($r['rejection_reason']) ? '<span class="jc-truncate" title="' . jcE($r['rejection_reason']) . '">' . jcE($r['rejection_reason']) . '</span>' : '<span class="jc-text-muted">No reason saved</span>' ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-rotate-left', 'Restore to Pending', 'onclick="openRestoreOne(' . (int)$r['member_id'] . ', ' . jcE(json_encode($rfull)) . ')"') ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($rej_total, $p, 'data-jc-part="footer"') ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- ═══ VIEW DETAILS ═══ -->
<div class="modal fade" id="viewDetailsModal" tabindex="-1" aria-hidden="true" aria-labelledby="modalTitle">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="modalTitle">Applicant</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body" id="modalBody"></div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="jc-btn jc-btn--danger" id="modalRejectBtn">Reject</button>
                <button type="button" class="jc-btn jc-btn--primary" id="modalApproveBtn">Approve member</button>
            </div>
        </div>
    </div>
</div>

<!-- ═══ REJECT ═══ -->
<div class="modal fade" id="rejectModal" tabindex="-1" aria-hidden="true" aria-labelledby="rejectTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="rejectTitle">Reject application</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form method="POST" action="approve_members.php" id="rejectForm" onsubmit="return submitRejectMember(event, this)">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="reject" value="1">
                <input type="hidden" name="member_id" id="rejectMemberId">
                <div class="jc-modal-body jc-stack">
                    <p class="jc-detail-note">Applicant: <strong id="rejectMemberName"></strong></p>
                    <div class="jc-alert jc-alert--info"><i class="fa-solid fa-envelope" aria-hidden="true"></i><div>The reason is emailed to the applicant.</div></div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rejectQuick">Quick reason</label>
                        <select class="jc-select" id="rejectQuick" onchange="if (this.value) document.getElementById('rejectionReason').value = this.value;">
                            <option value="">Choose a quick reason (optional)…</option>
                            <option value="Spam or fake application.">Spam / fake application</option>
                            <option value="No payment was received for this application.">No payment received</option>
                            <option value="The payment details could not be verified.">Payment could not be verified</option>
                            <option value="Duplicate application.">Duplicate application</option>
                        </select>
                        <label class="jc-label" for="rejectionReason">Reason for rejection <span class="jc-required">*</span></label>
                        <textarea class="jc-input" id="rejectionReason" name="rejection_reason" rows="4" placeholder="A clear and helpful reason…" required></textarea>
                    </div>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="jc-btn jc-btn--danger" id="rejectSubmitBtn">Reject application</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ RESTORE (from the Rejected tab) ═══ -->
<div class="modal fade" id="restoreModal" tabindex="-1" aria-hidden="true" aria-labelledby="restoreTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="restoreTitle">Restore to Pending</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="restoreForm" onsubmit="return submitRestore(event, this)">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="restore_members" value="1">
                <div class="jc-modal-body jc-stack">
                    <p>Are you sure you want to restore <strong id="rsWho">this applicant</strong>?</p>
                    <div class="jc-alert jc-alert--info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                        <div>They go back to the <strong>Pending</strong> list and their account is active again, so you can approve them as usual.
                            Their earlier payment stays marked Failed, so enter the payment again when approving. The restore is recorded in the audit trail.</div></div>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="jc-btn jc-btn--primary" id="rsSubmit">Restore</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ REJECT ALL (current list) ═══ -->
<div class="modal fade" id="deleteAllModal" tabindex="-1" aria-hidden="true" aria-labelledby="deleteAllTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="deleteAllTitle">Reject applications</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="deleteAllForm" onsubmit="return submitRejectAll(event, this)">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="reject_all" value="1">
                <div class="jc-modal-body jc-stack">
                    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <div>You are about to reject <strong id="daCount">0 requests</strong> (<span id="daFilter">all pending</span>).
                            Are you sure you want to reject them? Each applicant's account is deactivated and the reason below is emailed to them.
                            Applications that already have a completed payment are skipped. The action is recorded in the audit trail.</div></div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="daQuick">Quick reason</label>
                        <select class="jc-select" id="daQuick" onchange="if (this.value) document.getElementById('daReason').value = this.value;">
                            <option value="">Choose a quick reason (optional)…</option>
                            <option value="Spam or fake application.">Spam / fake application</option>
                            <option value="No payment was received for this application.">No payment received</option>
                            <option value="The payment details could not be verified.">Payment could not be verified</option>
                            <option value="Duplicate application.">Duplicate application</option>
                        </select>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="daReason">Reason for rejection <span class="jc-required">*</span></label>
                        <textarea class="jc-input" id="daReason" name="rejection_reason" rows="3" placeholder="A clear and helpful reason…" required></textarea>
                    </div>
                    <label class="jc-check"><input type="checkbox" id="daAgree" class="form-check-input"><span>I understand these applications will be rejected.</span></label>
                    <div class="jc-form-group">
                        <label class="jc-label" for="daText">Type <strong>REJECT</strong> to confirm</label>
                        <input type="text" class="jc-input" id="daText" name="confirm_text" autocomplete="off" placeholder="REJECT">
                    </div>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="jc-btn jc-btn--danger" id="daSubmit" disabled>Reject all</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ CONFIRM PAYMENT & APPROVE ═══ -->
<div class="modal fade" id="approvePayModal" tabindex="-1" aria-hidden="true" aria-labelledby="approvePayTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="approvePayTitle">Approve member</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="approvePayForm" onsubmit="return submitApprovePay(event, this)">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="approve_member" value="1">
                <input type="hidden" name="member_id" id="ap_member_id">
                <input type="hidden" name="payment_entry" id="ap_payment_entry" value="0">
                <div class="jc-modal-body jc-stack">
                    <p class="jc-detail-note"><strong id="ap_name"></strong> <span class="jc-text-muted" id="ap_plan"></span></p>

                    <?php /* Step 1 — the payment on file and the automatic checks of the shared rule */ ?>
                    <div class="jc-section-title">1 · Payment on file</div>
                    <div id="ap_onfile" class="ap-pay">
                        <div id="ap_proof"></div>
                        <div>
                            <dl class="ap-facts">
                                <dt>Method</dt><dd id="ap_method">—</dd>
                                <dt>Amount</dt><dd id="ap_amount">—</dd>
                                <dt id="ap_ref_dt">Reference</dt><dd id="ap_ref">—</dd>
                                <dt>Receipt</dt><dd id="ap_receipt">—</dd>
                            </dl>
                            <ul class="ap-checks" id="ap_checks" aria-label="Automatic checks"></ul>
                        </div>
                    </div>
                    <div id="ap_problem" class="jc-alert jc-alert--warning" hidden>
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div id="ap_problem_text"></div>
                    </div>
                    <div id="ap_planfix" class="jc-form-group" hidden>
                        <label class="jc-label" for="ap_change_plan">Change plan to match the payment <span class="jc-required">*</span></label>
                        <select class="jc-input" name="change_plan_id" id="ap_change_plan" disabled>
                            <option value="">Choose a plan…</option>
                        </select>
                        <p class="jc-help">Only plans priced the same as the amount paid are listed. The member is moved to the plan you pick when you approve.</p>
                    </div>
                    <div id="ap_entry" class="jc-form-grid jc-form-grid--1" hidden>
                        <div class="jc-form-group">
                            <label class="jc-label" for="ap_entry_method">Payment method <span class="jc-required">*</span></label>
                            <select class="jc-input" name="payment_method" id="ap_entry_method" onchange="onApproveMethodChange()">
                                <?php foreach (JC_STAFF_PAYMENT_METHODS as $pm): ?><option value="<?php echo htmlspecialchars($pm); ?>"><?php echo htmlspecialchars($pm); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="jc-form-group">
                            <label class="jc-label" id="ap_entry_ref_label" for="ap_entry_ref">Reference number <span class="jc-required">*</span></label>
                            <input type="text" class="jc-input" name="reference_number" id="ap_entry_ref" maxlength="100" oninput="updateLookFor()">
                        </div>
                    </div>

                    <?php /* Step 2 — the one thing the system can't check: the money actually arrived */ ?>
                    <div id="ap_step2" class="jc-stack">
                        <div class="jc-section-title">2 · Find it in the account</div>
                        <p class="ap-lookfor" id="ap_lookfor"></p>
                        <label class="jc-check">
                            <input type="checkbox" name="payment_confirmed" value="1" id="ap_confirmed" class="form-check-input" required>
                            <span><strong>I checked this payment in the GCash/bank account.</strong><br><span class="jc-help">Approving marks the payment Completed, activates the membership and issues the RFID tag.</span></span>
                        </label>
                    </div>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="jc-btn jc-btn--danger" id="ap_reject_btn">Reject</button>
                    <button type="submit" class="jc-btn jc-btn--primary" id="ap_submit"><i class="fa-solid fa-check" aria-hidden="true"></i>Approve &amp; activate</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
if (window._pageInit_approve_members) return;
window._pageInit_approve_members = true;

var D = window.jcDetail, esc = jcEsc;
// member_id => what the approve dialog shows, read from the live part at open time (fresh after every swap)
function approveDataFor(id) {
    var part = document.querySelector('[data-jc-live="ba-approve"] [data-jc-part="approve-data"]');
    try { return part ? JSON.parse(part.getAttribute('data-json'))[id] || null : null; } catch (e) { return null; }
}
var VIEW = <?= json_encode($view) ?>;   // 'pending' | 'rejected'
var REVIEW_ID = <?php echo $review_id; ?>;   // ?review=ID (from Members / dashboard) opens that member's approval dialog
// PARQ health declaration (questions word for word from the contract, page 2)
var PARQ_QUESTIONS = <?php require_once '../includes/registration_content.php'; echo json_encode(jcRegistrationContent()['parq_questions'], JSON_HEX_TAG | JSON_HEX_AMP); ?>;
function modal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
// After an approve / reject: the same filtered view, refreshed in place (live page); else a normal load
function reload() {
    if (window.jcLiveRefresh && jcLiveRefresh('ba-approve')) return;
    typeof window.loadContent === 'function' ? window.loadContent('approve_members.php' + (VIEW === 'rejected' ? '?view=rejected' : ''), 'Approve Members') : location.reload();
}
function titleCase(s) { return String(s || '').replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); }); }

// ── View applicant (jcDetail layout, same fields as before) ──
function viewMemberDetails(member) {
    var dec = window.jcDecode || function (s) { return s; };
    var badges = '<span class="jc-badge jc-badge--warning">Pending review</span>';
    if (member.parq_any_yes === 1) badges += '<span class="jc-badge jc-badge--danger">PARQ: Yes</span>';
    var html = D.head({ initials: ((member.first_name || '').charAt(0) + (member.last_name || '').charAt(0)).toUpperCase() || 'M',
                        name: dec(member.full_name || 'Applicant'), code: member.member_code, badges: badges });

    var body = [
        { label: 'Height', value: member.height ? member.height + ' cm' : '' },
        { label: 'Weight', value: member.weight ? member.weight + ' kg' : '' }
    ];
    html += D.section('Personal information', 'fa-user', D.grid([
        { label: 'Email', value: member.email },
        { label: 'Contact', value: member.contact_number },
        { label: 'Date of birth', value: member.birthdate ? jcFormat.date(member.birthdate) : '' },
        { label: 'Gender', value: member.gender },
        { label: 'Address', value: member.address, full: true, wrap: true },
        { label: 'Emergency contact', value: [member.emergency_contact_name, member.emergency_contact_number].filter(function (v) { return v && v !== 'Not provided'; }).join(' · ') },
        { label: 'Relationship', value: member.emergency_contact_relationship },
        member.guardian_name ? { label: 'Parent / guardian (14–17)', value: member.guardian_name + (member.guardian_phone ? ' · ' + member.guardian_phone : ''), full: true } : null,
        { label: 'Registered from', value: member.registered_from === 'ambassador' ? 'Club Admin' : titleCase(member.registered_from || 'online') },
        { label: 'Submitted', value: jcFormat.dateTime(member.created_at) }
    ]));
    html += D.section('Membership', 'fa-id-card', D.grid([
        { label: 'Branch', value: member.branch_name },
        { label: 'Plan', value: member.plan_name },
        { label: 'Experience level', value: member.experience_level },
        { label: 'Preferred workout time', value: member.preferred_workout_time },
        { label: 'How they found us', value: member.referral_source },
        { label: 'Fitness goal', value: member.fitness_goal ? titleCase(member.fitness_goal) : '' }
    ].concat(body)));

    // Payment — the key evidence for the approval decision
    var proofUrl = member.payment_id ? '../payment_proof.php?payment_id=' + encodeURIComponent(member.payment_id) : '';
    var proof = '';
    if (member.proof_of_payment) {   // served through ../payment_proof.php (role + branch checked)
        var ext = String(member.proof_of_payment).split('.').pop().toLowerCase();
        proof = ['jpg', 'jpeg', 'png', 'gif', 'webp'].indexOf(ext) > -1
            ? '<a href="' + esc(proofUrl) + '" target="_blank" rel="noopener"><img class="jc-proof-img" src="' + esc(proofUrl) + '" alt="Proof of payment" onerror="this.replaceWith(document.createTextNode(\'Image could not be loaded.\'))"></a>'
            : '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' + esc(proofUrl) + '" target="_blank" rel="noopener"><i class="fa-solid ' + (ext === 'pdf' ? 'fa-file-pdf' : 'fa-download') + '" aria-hidden="true"></i>' + (ext === 'pdf' ? 'View PDF receipt' : 'Download file') + '</a>';
    }
    html += D.section('Payment', 'fa-credit-card', D.grid([
        { label: 'Amount', value: member.payment_amount ? jcFormat.money(member.payment_amount) : '' },
        { label: 'Method', value: member.payment_method },
        { label: 'Status', html: member.payment_status_val ? jcStatusBadge(member.payment_status_val) : '' },
        { label: 'Receipt number', value: member.receipt_number },
        { label: 'Reference number', value: member.reference_number },
        { label: 'Payment date', value: member.payment_date ? jcFormat.date(member.payment_date) : '' },
        member.payment_notes ? { label: 'Notes', value: member.payment_notes, full: true, wrap: true } : null
    ]) + '<div class="jc-detail-block">' + (proof
        ? '<div class="jc-alert jc-alert--success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><strong>Proof of payment submitted</strong><div class="jc-proof">' + proof + '</div></div></div>'
        : '<div class="jc-alert jc-alert--warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div><strong>No screenshot sent</strong><br>Look for the payment in the GCash/bank account before approving.</div></div>') + '</div>');

    html += D.section('Fitness goals', 'fa-chart-line', '<p class="jc-detail-note jc-prewrap">' + (member.fitness_goals ? esc(member.fitness_goals) : 'Not specified') + '</p>');

    var health = '';
    if (member.health_conditions) health += '<div class="jc-alert jc-alert--danger"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i><div><strong>Health conditions</strong><div>' + esc(member.health_conditions) + '</div></div></div>';
    if (member.parq_any_yes === null || member.parq_any_yes === undefined) {
        health += '<p class="jc-detail-note">No PARQ declaration on file (signed up before the PARQ was added).</p>';
    } else {
        var yes = member.parq_any_yes === 1;
        health += '<div class="jc-alert ' + (yes ? 'jc-alert--danger' : 'jc-alert--success') + '"><i class="fa-solid ' + (yes ? 'fa-circle-exclamation' : 'fa-circle-check') + '" aria-hidden="true"></i><div>' +
            '<strong>' + (yes ? 'Answered Yes to at least one question — the member was advised to consult a doctor.' : 'All answers No.') + '</strong>' +
            '<ol>' + PARQ_QUESTIONS.map(function (q, i) { return '<li>' + esc(q) + ' — <strong>' + (member.parq_answers[i] === 1 ? 'Yes' : 'No') + '</strong></li>'; }).join('') + '</ol></div></div>';
    }
    html += D.section('Health', 'fa-heart-pulse', '<div class="jc-detail-block">' + health + '</div>');

    var bodyEl = document.getElementById('modalBody');
    bodyEl.innerHTML = html; bodyEl.scrollTop = 0;
    document.getElementById('modalTitle').textContent = 'Applicant';
    document.getElementById('modalApproveBtn').onclick = function () {
        modal('viewDetailsModal').hide();
        setTimeout(function () { openApprovePayModal(member.member_id); }, 300);
    };
    document.getElementById('modalRejectBtn').onclick = function () {
        modal('viewDetailsModal').hide();
        setTimeout(function () { showRejectModal(member.member_id, dec(member.full_name)); }, 300);
    };
    modal('viewDetailsModal').show();
}

function showRejectModal(memberId, memberName) {
    document.getElementById('rejectMemberId').value = memberId;
    document.getElementById('rejectMemberName').textContent = memberName || '';
    document.getElementById('rejectionReason').value = '';
    var rq = document.getElementById('rejectQuick'); if (rq) rq.value = '';
    modal('rejectModal').show();
}

// ── Approve (confirms the payment in the same step) ───────────────────────
// Step 1 shows the payment on file — proof preview, details and each automatic check of the
// shared rule (jcPaymentChecks). If a check fails (or there is no payment) the BA enters /
// completes the details here; a wrong AMOUNT can't be fixed that way, so the dialog says so
// and offers Reject. Step 2 is the one manual check: the money is in the GCash/bank account.
// The server re-checks everything (approveMember()).
var CARD_METHODS = ['Credit Card', 'Debit Card'];
function el(id) { return document.getElementById(id); }
function openApprovePayModal(memberId) {
    var d = approveDataFor(memberId);
    if (!d) { jcAlert({ title: 'Not found', text: 'This member is no longer pending.', variant: 'warning' }); return; }
    el('approvePayForm').reset();
    el('ap_member_id').value = memberId;
    el('ap_name').textContent = d.name;
    el('ap_plan').textContent = '— ' + d.plan + (d.plan_price !== null ? ' (' + jcFormat.money(d.plan_price) + ')' : '');

    var p = d.payment, card = !!(p && CARD_METHODS.indexOf(p.method) > -1);
    el('ap_onfile').hidden = !p;
    if (p) {
        el('ap_proof').innerHTML = p.proof_url
            ? (p.proof_img
                ? '<a class="ap-proof" href="' + esc(p.proof_url) + '" target="_blank" rel="noopener" title="Open full size"><img src="' + esc(p.proof_url) + '" alt="Proof of payment"></a>'
                : '<a class="ap-proof ap-proof--file" href="' + esc(p.proof_url) + '" target="_blank" rel="noopener"><i class="fa-solid fa-file-pdf" aria-hidden="true"></i>Open PDF</a>')
            : '<div class="ap-proof ap-proof--none"><i class="fa-regular fa-image" aria-hidden="true"></i>' + (card ? 'No slip (optional)' : 'No screenshot sent') + '</div>';
        el('ap_method').textContent = p.method || '—';
        el('ap_amount').textContent = jcFormat.money(p.amount);
        el('ap_ref_dt').textContent = card ? 'Approval code' : 'Reference';
        el('ap_ref').textContent = p.reference || '—';
        el('ap_receipt').textContent = (p.receipt || '—') + (p.date ? ' · ' + jcFormat.date(p.date) : '');
        el('ap_checks').innerHTML = d.checks.map(function (c) {
            var cls = c.ok === true ? 'is-ok' : (c.ok === false ? 'is-bad' : 'is-na');
            var icon = c.ok === true ? 'fa-circle-check' : (c.ok === false ? 'fa-circle-xmark' : 'fa-minus');
            return '<li class="' + cls + '"><i class="fa-solid ' + icon + '" aria-hidden="true"></i><span>' + esc(c.label)
                 + '<span class="jc-sr-only">' + (c.ok === true ? ' — passed' : (c.ok === false ? ' — failed' : ' — not needed')) + '</span></span></li>';
        }).join('');
    } else {
        el('ap_proof').innerHTML = '';
        el('ap_checks').innerHTML = '';
    }

    // A wrong amount can't be corrected here (only method / reference can) — Reject instead
    var amountBad = d.checks.some(function (c) { return c.key === 'amount' && c.ok === false; });
    var otherBad = d.checks.some(function (c) { return c.key !== 'amount' && c.ok === false; });
    // The amount can be matched by moving the member to the plan priced what they paid
    var planFix = amountBad && !otherBad && !!(d.plan_options && d.plan_options.length);
    var blocked = amountBad && !planFix;
    var needsEntry = d.payment_error !== null && !amountBad;
    el('ap_problem').hidden = d.payment_error === null;
    el('ap_problem').className = 'jc-alert ' + (blocked ? 'jc-alert--danger' : 'jc-alert--warning');
    el('ap_problem_text').innerHTML = planFix
        ? '<strong>' + esc(d.payment_error) + '</strong><br>If the applicant meant to take a different plan, choose the plan that matches the payment below. If the payment is wrong, reject the application instead (the reason is emailed to them).'
        : (amountBad
            ? '<strong>' + esc(d.payment_error) + '</strong><br>This can\'t be approved as it is. Check with the applicant — reject the application if the payment is wrong (the reason is emailed to them).'
            : esc(d.payment_error || '') + (p ? ' Complete the details below.' : ''));
    var planSel = el('ap_change_plan');
    planSel.innerHTML = '<option value="">Choose a plan…</option>' + (planFix ? d.plan_options.map(function (o) {
        return '<option value="' + o.id + '">' + esc(o.name) + ' (' + esc(jcFormat.money(o.price)) + ')</option>';
    }).join('') : '');
    planSel.disabled = !planFix;
    planSel.required = planFix;
    el('ap_planfix').hidden = !planFix;
    el('ap_entry').hidden = !needsEntry;
    el('ap_payment_entry').value = needsEntry ? '1' : '0';
    if (needsEntry && p) {   // complete the same payment: start from what is on file
        var sel = el('ap_entry_method');
        if ([].slice.call(sel.options).some(function (o) { return o.value === p.method; })) sel.value = p.method;
        el('ap_entry_ref').value = p.reference || '';
    }
    el('ap_step2').hidden = blocked;
    el('ap_confirmed').required = !blocked;
    el('ap_submit').disabled = blocked;
    el('ap_reject_btn').onclick = function () {
        modal('approvePayModal').hide();
        setTimeout(function () { showRejectModal(memberId, d.name); }, 300);
    };
    el('approvePayModal').dataset.mode = needsEntry ? 'entry' : 'onfile';
    el('approvePayModal')._apData = d;
    onApproveMethodChange();
    modal('approvePayModal').show();
}

// Step 2's "what to look for": the payment on file, or — while entering details — the plan price
function updateLookFor() {
    var d = el('approvePayModal')._apData; if (!d) return;
    var p = d.payment, entry = el('approvePayModal').dataset.mode === 'entry';
    var method = entry ? el('ap_entry_method').value : (p && p.method);
    var amount = jcFormat.money(entry || !p ? (d.due !== null && d.due !== undefined ? d.due : d.plan_price) : p.amount);   // the plan + one-time fees
    var ref = entry ? el('ap_entry_ref').value.trim() : (p && p.reference);
    el('ap_lookfor').innerHTML = CARD_METHODS.indexOf(method) > -1
        ? 'Check the card terminal slip: <strong>' + esc(amount) + '</strong>' + (ref ? ', approval code <strong>' + esc(ref) + '</strong>' : '') + '.'
        : 'Look for <strong>' + esc(amount) + '</strong>' + (ref ? ' with reference <strong>' + esc(ref) + '</strong>' : '')
          + ' in the ' + (method === 'Bank Transfer' ? 'bank account' : 'GCash account') + '.';
}

function onApproveMethodChange() {
    var card = CARD_METHODS.indexOf(el('ap_entry_method').value) > -1;
    el('ap_entry_ref_label').innerHTML = (card ? 'Terminal approval code' : 'Reference number') + ' <span class="jc-required">*</span>';
    updateLookFor();
}

function submitApprovePay(event, form) {
    event.preventDefault();
    var btn = document.getElementById('ap_submit');
    jcBtnLoading(btn, true);
    fetch('approve_members.php', { method: 'POST', body: new FormData(form) })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            if (!data.success) { jcAlert({ title: 'Not approved', text: data.message || 'Please check the payment details.', variant: 'warning' }); return; }
            var el = document.getElementById('approvePayModal'); el._jcSubmitted = true;
            modal('approvePayModal').hide();
            jcAlert({ title: 'Member approved', variant: 'success',
                      html: 'Payment confirmed and the membership is <strong>active</strong>.<br>RFID tag: <code>' + esc(data.rfid || '') + '</code>' })
                .then(function () {
                    if (typeof window._decrementPendingBadge === 'function') window._decrementPendingBadge();
                    reload();
                });
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Could not reach the server. Please try again.', 'error'); });
    return false;
}

// Reject — POSTed by fetch (the page is a shell fragment, where a plain form submit
// would go to dashboard.php); the handler answers JSON.
function submitRejectMember(event, form) {
    event.preventDefault();
    var btn = document.getElementById('rejectSubmitBtn');
    jcBtnLoading(btn, true);
    fetch('approve_members.php', { method: 'POST', body: new FormData(form) })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            if (!data.success) { jcAlert({ title: 'Rejection failed', text: data.message || '', variant: 'warning' }); return; }
            var el = document.getElementById('rejectModal'); el._jcSubmitted = true;
            modal('rejectModal').hide();
            jcToast(data.message || 'Application rejected.', 'success');
            reload();
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Could not reach the server. Please try again.', 'error'); });
    return false;
}

// ── Reject all: acts on the list as filtered right now (all pages) ──────────────────
function toolbarQuery() {
    var f = document.querySelector('form.jc-table-toolbar[data-jc-server]'), qs = new URLSearchParams();
    if (f) ['q', 'plan_id', 'pay'].forEach(function (n) { var e = f.elements[n]; if (e && e.value) qs.set(n, e.value); });
    return qs.toString();
}
function deleteAllReady() {
    el('daSubmit').disabled = !(el('daAgree').checked && el('daText').value.trim() === 'REJECT' && el('daReason').value.trim() !== '');
}
function pickedIds() {
    return Array.prototype.map.call(document.querySelectorAll('#pendingTable .ap-sel:checked'), function (c) { return c.value; });
}
// ── Select mode: tick boxes + action bar appear only after "Select" is pressed ─────────
var selecting = false;
function toggleSelectMode(on) {
    selecting = !!on;
    var t = el('pendingTable'), bar = el('apBulkBar'), sb = el('apSelectBtn'), rj = el('apRejectBtn');
    if (t) t.classList.toggle('is-selecting', selecting);
    if (bar) bar.hidden = !selecting;
    if (sb) sb.hidden = selecting;
    if (rj) rj.hidden = selecting;
    if (!selecting) document.querySelectorAll('#pendingTable .ap-sel').forEach(function (c) {
        c.checked = false; var tr = c.closest('tr'); if (tr) tr.classList.remove('is-picked');
    });
    updatePickBar();
}
// Count, action buttons and the select-all box follow the ticked rows
function updatePickBar() {
    var ids = pickedIds(), all = document.querySelectorAll('#pendingTable .ap-sel'), sa = el('apSelAll');
    var cnt = el('apBulkCount'), rj = el('apRejectSelBtn'), rs = el('apRestoreBtn');
    if (cnt) cnt.textContent = ids.length ? ids.length + ' selected' : 'Select applicants';
    if (rj) rj.disabled = !ids.length;
    if (rs) rs.disabled = !ids.length;
    if (sa) { sa.checked = all.length > 0 && ids.length === all.length; sa.indeterminate = ids.length > 0 && ids.length < all.length; }
}
function markPicked(c) { var tr = c.closest('tr'); if (tr) tr.classList.toggle('is-picked', c.checked); }
document.addEventListener('change', function (e) {
    if (e.target && e.target.id === 'apSelAll') {
        document.querySelectorAll('#pendingTable .ap-sel').forEach(function (c) { c.checked = e.target.checked; markPicked(c); });
        updatePickBar();
    } else if (e.target && e.target.classList && e.target.classList.contains('ap-sel')) { markPicked(e.target); updatePickBar(); }
});
document.addEventListener('click', function (e) {   // in select mode a click anywhere on the row ticks it
    if (!selecting) return;
    var tr = e.target.closest ? e.target.closest('#pendingTable tbody tr') : null;
    if (!tr || e.target.closest('a, button, input, label, .jc-row-actions')) return;
    var cb = tr.querySelector('.ap-sel');
    if (cb) { cb.checked = !cb.checked; cb.dispatchEvent(new Event('change', { bubbles: true })); }
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && selecting && !document.querySelector('.modal.show')) toggleSelectMode(false);
});
(function () {   // a live swap (search, page, sort, reject) replaces the rows → ticks are gone, so is the count
    var t = document.getElementById('pendingTable');
    if (t && window.MutationObserver) new MutationObserver(updatePickBar).observe(t, { childList: true, subtree: true });
})();
window.toggleSelectMode = toggleSelectMode;
function openRejectAllModal() {
    var picked = pickedIds();
    var cnt = document.querySelector('.jc-table-count[data-jc-count]');
    var n = picked.length || (cnt ? parseInt(cnt.textContent.replace(/[^0-9]/g, ''), 10) || 0 : 0);
    if (!n) { jcToast('There is nothing to reject in this list.', 'error'); return; }
    var parts = [];
    document.querySelectorAll('form.jc-table-toolbar[data-jc-server] select').forEach(function (s) {
        if (s.value) parts.push(s.options[s.selectedIndex].text);
    });
    var q = document.querySelector('form.jc-table-toolbar[data-jc-server] input[type=search]');
    if (q && q.value.trim()) parts.push('search “' + q.value.trim() + '”');
    el('daCount').textContent = n + (n === 1 ? ' application' : ' applications');
    el('daFilter').textContent = picked.length ? 'the ones you selected' : (parts.length ? parts.join(' · ') : 'every pending application');
    el('daAgree').checked = false; el('daText').value = ''; el('daReason').value = ''; el('daQuick').value = ''; deleteAllReady();
    modal('deleteAllModal').show();
}
function submitRejectAll(event, form) {
    event.preventDefault();
    if (el('daSubmit').disabled) return false;
    var btn = el('daSubmit');
    jcBtnLoading(btn, true);
    var fd = new FormData(form);
    pickedIds().forEach(function (id) { fd.append('ids[]', id); });
    fetch('approve_members.php?' + toolbarQuery(), { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            if (!data.success) { jcAlert({ title: 'Rejection failed', text: data.message || '', variant: 'warning' }); return; }
            modal('deleteAllModal').hide();
            toggleSelectMode(false);
            jcToast(data.message || 'Rejected.', 'success');
            reload();
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Could not reach the server. Please try again.', 'error'); });
    return false;
}
el('daAgree').addEventListener('change', deleteAllReady);
el('daText').addEventListener('input', deleteAllReady);
el('daReason').addEventListener('input', deleteAllReady);

// ── Rejected tab: restore one / the ticked ones back to Pending ─────────────────────
var restoreIds = [];
function openRestore(ids, who) { restoreIds = ids; el('rsWho').textContent = who; modal('restoreModal').show(); }
function openRestoreOne(id, name) { openRestore([String(id)], name || 'this applicant'); }
function openRestoreSelected() {
    var picked = Array.prototype.slice.call(document.querySelectorAll('#pendingTable .ap-sel:checked'));
    if (!picked.length) { jcToast('Tick the applicants to restore first.', 'error'); return; }
    openRestore(picked.map(function (c) { return c.value; }), picked.length === 1 ? picked[0].getAttribute('data-name') : picked.length + ' applicants');
}
function submitRestore(event, form) {
    event.preventDefault();
    var btn = el('rsSubmit');
    jcBtnLoading(btn, true);
    var fd = new FormData(form);
    restoreIds.forEach(function (id) { fd.append('ids[]', id); });
    fetch('approve_members.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            if (!data.success) { jcAlert({ title: 'Restore failed', text: data.message || '', variant: 'warning' }); return; }
            modal('restoreModal').hide();
            toggleSelectMode(false);
            jcToast(data.message || 'Restored.', 'success');
            reload();
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Could not reach the server. Please try again.', 'error'); });
    return false;
}
window.openRestoreOne      = openRestoreOne;
window.openRestoreSelected = openRestoreSelected;
window.submitRestore       = submitRestore;
window.openRejectAllModal = openRejectAllModal;
window.submitRejectAll    = submitRejectAll;

// Expose to global scope for inline onclick= handlers
window.viewMemberDetails     = viewMemberDetails;
window.showRejectModal       = showRejectModal;
window.openApprovePayModal   = openApprovePayModal;
window.onApproveMethodChange = onApproveMethodChange;
window.updateLookFor         = updateLookFor;
window.submitApprovePay      = submitApprovePay;
window.submitRejectMember    = submitRejectMember;

// Opened from the Members list / dashboard "Approve" button (?review=ID)
if (REVIEW_ID && approveDataFor(REVIEW_ID)) setTimeout(function () { openApprovePayModal(REVIEW_ID); }, 300);
})();
</script>