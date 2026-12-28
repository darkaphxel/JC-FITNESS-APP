<?php
// ============================================
// BRAND AMBASSADOR - MEMBERS MANAGEMENT
// Full-featured: member list, add, view, approve,
// manual trainer assignment, terminate, reactivate/renew
// All logic DB-connected via functions.php / Database class
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/trainer_performance_functions.php';
require_once '../includes/body_units.php';
require_once '../includes/ui.php';
require_once '../includes/acquisition_sources.php';   // "How did you find us?" answers (Add / Edit Member)
require_once '../includes/registration_rules.php';    // Add Member = the online sign-up's rules (+ its wording)
require_once '../includes/privacy_policy.php';        // Add Member's Terms step (same policy as sign-up)
require_once '../includes/payment_proofs.php';        // staff payment methods (Add Member's payment step)
require_once '../includes/address_field.php';         // Region → Province → City address picker (same as sign-up)
require_once '../includes/pt_packages.php';           // PT packages (sell, sessions left) + the plan contract helpers
require_once '../includes/ui_adjust.php';             // "Discount or extra charge" in Add Member / Reactivate

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id = $session->getBranchId();
$user_id   = $session->getUserId();
$db        = Database::getInstance();

// Add Member form's gender choices — also what add_member accepts (members.gender).
// One list for sign-up, Add Member and the member profile (includes/registration_rules.php)
$GENDER_OPTIONS = JC_GENDER_OPTIONS;

/** A receipt number not used yet (payments.receipt_number is UNIQUE — a random pick alone can collide). */
function baNewReceiptNumber(Database $db): string {
    do {
        $r = 'RCT-' . date('Y') . '-' . str_pad((string)random_int(1, 99999), 5, '0', STR_PAD_LEFT);
    } while ($db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $r)->single());
    return $r;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Get member details for view modal
// ─────────────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_member' && isset($_GET['id'])) {
    header('Content-Type: application/json');
    $member_id = (int)$_GET['id'];

    $member = $db->query("
        SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number,
               u.profile_photo,
               b.branch_name, mp.plan_name, mp.price, mp.plan_type,
               mp.duration_months, mp.features,
               CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
               (SELECT GROUP_CONCAT(specialization_name ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name SEPARATOR ', ')
                  FROM trainer_specializations WHERE trainer_id = t.trainer_id) AS trainer_specialization
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN branches b ON u.branch_id = b.branch_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        LEFT JOIN trainers t ON m.primary_trainer_id = t.trainer_id
        LEFT JOIN users tu ON t.user_id = tu.user_id
        WHERE m.member_id = :member_id AND u.branch_id = :branch_id
    ")->bind(':member_id', $member_id)->bind(':branch_id', $branch_id)->single();

    $member['first_name'] = ucwords($member['first_name']);
    $member['last_name'] = ucwords($member['last_name']);
    $member['trainer_name'] = ucwords($member['trainer_name'] ?? '');
    $member['trainer_specialization'] = ucwords($member['trainer_specialization'] ?? '');

    $stats = $db->query("
        SELECT
            (SELECT COUNT(*) FROM sessions WHERE member_id = :mid AND status = 'Completed') AS total_workouts,
            (SELECT COUNT(*) FROM sessions WHERE member_id = :mid AND session_date >= CURDATE() AND status NOT IN ('Cancelled','Completed')) AS upcoming_sessions,
            (SELECT COUNT(*) FROM attendance_logs WHERE member_id = :mid AND DATE(access_time) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) AS monthly_visits
    ")->bind(':mid', $member_id)->single();

    $upcoming = $db->query("
        SELECT s.session_date, s.start_time, s.end_time, s.session_type, s.status,
               CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name
        FROM sessions s
        LEFT JOIN trainers t ON s.trainer_id = t.trainer_id
        LEFT JOIN users tu ON t.user_id = tu.user_id
        WHERE s.member_id = :mid AND s.session_date >= CURDATE()
        ORDER BY s.session_date, s.start_time LIMIT 5
    ")->bind(':mid', $member_id)->resultSet();

    // Latest PARQ health declaration + parent/guardian (14–17), with the
    // question wording (contract page 2) so the view can list the answers.
    $parq = null;
    if ($member) {
        $hd = $db->query("SELECT q1, q2, q3, q4, q5, q6, q7, any_yes, signed_at FROM member_health_declarations
                          WHERE member_id = :mid ORDER BY declaration_id DESC LIMIT 1")->bind(':mid', $member_id)->single();
        if ($hd) {
            require_once '../includes/registration_content.php';
            $parq = ['any_yes' => (int)$hd['any_yes'], 'signed_at' => $hd['signed_at'],
                     'answers' => array_map(fn($i) => (int)$hd["q$i"], range(1, 7)),
                     'questions' => jcRegistrationContent()['parq_questions']];
        }
        $member['guardian'] = $db->query("SELECT guardian_name, guardian_phone, signed_at FROM member_guardians
                                          WHERE member_id = :mid ORDER BY guardian_id DESC LIMIT 1")->bind(':mid', $member_id)->single() ?: null;
        // All saved contract PDFs, newest first (downloaded through ../member_document.php, branch-checked)
        require_once '../includes/registration_pdf.php';
        $member['documents'] = jcMemberDocList((int)$member_id);

        // Personal training (PT sessions left, or an old Premium plan), the plan's billing and
        // the contract / paid-in-full term — includes/pt_packages.php + plan_pricing.php
        require_once '../includes/pt_packages.php';
        $acc  = jcMemberTrainerAccess((int)$member_id);
        $pt   = jcMemberPtSummary((int)$member_id);
        $plan = !empty($member['membership_plan_id']) ? jcPlanInfo((int)$member['membership_plan_id']) : null;
        $ctr  = $member['membership_status'] !== 'Pending' ? jcMemberContract($member) : null;
        $member['has_trainer_access'] = $acc['access'];
        $member['pt_left']  = (int)$pt['left'];
        $member['plan_per'] = $plan ? jcPlanPer($plan) : '';
        $member['pt_text']  = $pt['left'] > 0
            ? $pt['left'] . ' of ' . $pt['total'] . ' sessions left' . ($pt['trainer_name'] ? ' · with ' . html_entity_decode($pt['trainer_name'], ENT_QUOTES, 'UTF-8') : '')
              . ($pt['next_expiry'] ? ' · use by ' . date('M j, Y', strtotime($pt['next_expiry'])) : '')
            : ($pt['pending'] ? 'PT package waiting for payment verification' : ($acc['via'] === 'plan' ? 'Included with their older plan' : ''));
        $member['contract_text'] = !$ctr ? ''
            : ($ctr['kind'] === 'contract'
                ? $ctr['months'] . '-month contract · ' . (int)$ctr['paid'] . ' of ' . $ctr['months'] . ' paid · ₱' . number_format((float)$ctr['rate'], 2) . '/month · runs until ' . date('M j, Y', strtotime($ctr['end']))
                : ($ctr['on_file'] ? 'Paid in full · ' . $ctr['months'] . ' month' . ($ctr['months'] === 1 ? '' : 's') . ' · ends ' . date('M j, Y', strtotime($ctr['end'])) : ''));
    }

    echo json_encode(['success' => true, 'member' => $member, 'stats' => $stats, 'upcoming' => $upcoming, 'parq' => $parq]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Get trainers for manual-assign dropdown
// ─────────────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_trainers') {
    header('Content-Type: application/json');
    $trainers = $db->query("
        SELECT t.trainer_id,
               CONCAT(u.first_name,' ',u.last_name) AS trainer_name,
               (SELECT GROUP_CONCAT(specialization_name ORDER BY FIELD(proficiency_level,'Primary','Secondary','Certified'), specialization_name SEPARATOR ', ')
                  FROM trainer_specializations WHERE trainer_id = t.trainer_id) AS specialization, t.years_experience,
               (SELECT COUNT(*) FROM members WHERE primary_trainer_id = t.trainer_id AND membership_status = 'Active') AS active_members,
               (SELECT COUNT(*) FROM sessions WHERE trainer_id = t.trainer_id AND session_date >= CURDATE() AND status NOT IN ('Cancelled','Completed')) AS upcoming_sessions
        FROM trainers t
        JOIN users u ON t.user_id = u.user_id
        WHERE t.branch_id = :branch_id AND t.is_active = 1
        ORDER BY active_members ASC, trainer_name ASC
    ")->bind(':branch_id', $branch_id)->resultSet();
    echo json_encode(['success' => true, 'trainers' => $trainers]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Manual trainer assignment
// ─────────────────────────────────────────────────────────────
if (isset($_POST['manual_assign_trainer'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');

    $member_id  = (int)($_POST['assign_member_id'] ?? 0);
    $trainer_id = (int)($_POST['assign_trainer_id'] ?? 0);
    $reason     = sanitize($_POST['assign_reason'] ?? 'Manually assigned by Club Admin');

    if ($member_id <= 0 || $trainer_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid member or trainer ID.']);
        exit;
    }

    $chk = $db->query("SELECT m.member_id, m.user_id, m.primary_trainer_id,
                               CONCAT(u.first_name,' ',u.last_name) AS member_name
                        FROM members m JOIN users u ON m.user_id = u.user_id
                        WHERE m.member_id = :mid AND u.branch_id = :bid")
               ->bind(':mid', $member_id)->bind(':bid', $branch_id)->single();
    if (!$chk) {
        echo json_encode(['success' => false, 'message' => 'Member not found in your branch.']);
        exit;
    }

    $trainerRow = $db->query("SELECT t.trainer_id, t.user_id,
                                      CONCAT(u.first_name,' ',u.last_name) AS trainer_name,
                                      COALESCE(tc.max_hours_per_week, 40) - COALESCE(tc.current_booked_hours, 0) AS available_hours,
                                      (SELECT COUNT(*) FROM trainer_leaves
                                        WHERE trainer_id = t.trainer_id AND status = 'Approved'
                                          AND CURDATE() BETWEEN start_date AND end_date)
                                      + (SELECT COUNT(*) FROM trainer_timeoff_requests   -- the table the time-off UI writes
                                        WHERE trainer_id = t.trainer_id AND status = 'Approved'
                                          AND CURDATE() BETWEEN start_date AND end_date) AS on_leave
                               FROM trainers t
                               JOIN users u ON t.user_id = u.user_id
                               LEFT JOIN trainer_capacity tc ON tc.trainer_id = t.trainer_id
                                   AND tc.week_start_date = DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
                               WHERE t.trainer_id = :tid AND t.branch_id = :bid AND t.is_active = 1")
                     ->bind(':tid', $trainer_id)->bind(':bid', $branch_id)->single();
    if (!$trainerRow) {
        echo json_encode(['success' => false, 'message' => 'Trainer not found or not active in your branch.']);
        exit;
    }
    if ($trainerRow['on_leave'] > 0) {
        echo json_encode(['success' => false, 'message' => 'That trainer is currently on approved leave.']);
        exit;
    }
    if ($trainerRow['available_hours'] < 2) {
        echo json_encode(['success' => false, 'message' => 'That trainer no longer has enough available hours this week — pick another trainer.']);
        exit;
    }

    if (!isMemberPremium($member_id)) {   // trainer access: a PT package with sessions left, or an old Premium plan
        echo json_encode(['success' => false, 'message' => 'This member has no PT sessions, so they can\'t have a trainer yet. Use Sell PT package on their row — choosing the trainer there assigns them.']);
        exit;
    }

    try {
        $db->beginTransaction();

        $old_trainer_id = $chk['primary_trainer_id'] ?: null;
        $action_type = $old_trainer_id ? 'Reassign' : 'Manual Assign';

        // The after_trainer_assignment trigger picks this UPDATE up: it cancels
        // the member's upcoming sessions with the old trainer (if any, giving
        // their capacity back) and tells the new trainer to schedule the
        // member. No sessions are booked — the trainer books every one.
        $db->query("UPDATE members SET
                        primary_trainer_id   = :tid,
                        assignment_status    = 'Assigned',
                        assigned_by          = :uid,
                        assigned_at          = NOW(),
                        last_assignment_note = :reason
                    WHERE member_id = :mid")
           ->bind(':tid',    $trainer_id)
           ->bind(':uid',    $user_id)
           ->bind(':reason', $reason)
           ->bind(':mid',    $member_id)
           ->execute();

        $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                    VALUES
                        (:uid, 'In-App', '🎉 Trainer Assigned!',
                         :msg, 'trainer_assignment', :mid, 'Pending', NOW())")
           ->bind(':uid', $chk['user_id'])
           ->bind(':msg', "You have been assigned to trainer {$trainerRow['trainer_name']}. Your trainer will schedule your training sessions with you.")
           ->bind(':mid', $member_id)
           ->execute();

        $db->query("INSERT INTO trainer_assignment_log
                        (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by, performed_at)
                    VALUES (:mid, :old, :new, :action_type, :reason, :uid, NOW())")
           ->bind(':mid',    $member_id)
           ->bind(':old',    $old_trainer_id)
           ->bind(':new',    $trainer_id)
           ->bind(':action_type', $action_type)
           ->bind(':reason', $reason)
           ->bind(':uid',    $user_id)
           ->execute();

        $db->commit();
        logActivity('MANUAL_ASSIGN_TRAINER', 'members', $member_id);

        echo json_encode([
            'success' => true,
            'message' => "Trainer <strong>{$trainerRow['trainer_name']}</strong> assigned to <strong>{$chk['member_name']}</strong>. The trainer was notified to schedule their sessions.",
        ]);

    } catch (Exception $e) {
        $db->rollback();
        error_log("Manual assign error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Assignment failed: ' . $e->getMessage()]);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Terminate Member
// ─────────────────────────────────────────────────────────────
if (isset($_POST['terminate_member'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $member_id = (int)$_POST['member_id'];
    $reason    = $_POST['termination_reason'] ?? '';

    // own branch only
    $member = $db->query("SELECT m.user_id, u.email, u.first_name, u.contact_number
                          FROM members m JOIN users u ON u.user_id = m.user_id
                          WHERE m.member_id = :mid AND u.branch_id = :bid")
                 ->bind(':mid', $member_id)->bind(':bid', $branch_id)->single();

    if ($member) {
        $db->query("UPDATE members SET membership_status = 'Terminated', terminated_at = NOW(), termination_reason = :reason, terminated_by = :uid WHERE member_id = :mid")
           ->bind(':reason', $reason)->bind(':uid', $user_id)->bind(':mid', $member_id)->execute();
        jcContractClear($member_id);   // a terminated membership ends its contract: nothing locks their next plan
        $db->query("UPDATE users SET is_active = 0 WHERE user_id = :uid")
           ->bind(':uid', $member['user_id'])->execute();
        logActivity('TERMINATE_MEMBER', 'members', $member_id);
        queueEmail($member['email'], 'Your JC Fitness Membership Has Been Terminated', renderTerminationEmail($member['first_name'], $reason, date('F j, Y')));
        sendSMS($member['contact_number'], "JC Fitness: Your membership has been terminated. Contact your branch for questions.");
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Member not found in your branch.']);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Reactivate / Renew Member
// ─────────────────────────────────────────────────────────────
if (isset($_POST['reactivate_member'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');

    $member_id      = (int)($_POST['member_id'] ?? 0);
    $plan_id        = (int)($_POST['plan_id'] ?? 0);
    require_once '../includes/payment_proofs.php';
    // Cashless: GCash / Bank Transfer / Credit Card / Debit Card only (checked on the server)
    $payment_method = (string)($_POST['payment_method'] ?? '');
    if (!in_array($payment_method, JC_STAFF_PAYMENT_METHODS, true)) {
        echo json_encode(['success' => false, 'message' => 'Payment method must be GCash, Bank Transfer, Credit Card or Debit Card.']);
        exit;
    }
    $payment_status = ($_POST['payment_status_input'] ?? '') === 'Pending' ? 'Pending' : 'Completed';
    $reference_num  = sanitize($_POST['reference_number'] ?? '');
    $payment_notes  = sanitize($_POST['payment_notes']    ?? '');

    // Verify member belongs to this branch (m.*: the contract columns, when this database has them)
    $member = $db->query("
        SELECT m.*, u.first_name, u.email,
               CONCAT(u.first_name,' ',u.last_name) AS member_name,
               mp.price AS current_price, mp.duration_months AS current_duration,
               mp.features AS current_features
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        WHERE m.member_id = :mid AND u.branch_id = :bid
    ")->bind(':mid', $member_id)->bind(':bid', $branch_id)->single();

    if (!$member) {
        echo json_encode(['success' => false, 'message' => 'Member not found in your branch.']);
        exit;
    }
    // One payment waiting at a time — a second one would extend the membership twice once both are confirmed
    $waiting = $db->query("SELECT receipt_number FROM payments WHERE member_id = :mid AND payment_status = 'Pending' ORDER BY payment_id DESC LIMIT 1")
                  ->bind(':mid', $member_id)->single();
    if ($waiting) {
        echo json_encode(['success' => false, 'message' => 'This member already has a payment waiting (receipt ' . $waiting['receipt_number'] . '). '
            . ($member['membership_status'] === 'Pending' ? 'Approve or reject them on Approve Members first.' : 'Verify or reject it on Payments first.')]);
        exit;
    }

    // Resolve which plan to use (new plan or keep existing)
    $use_plan_id = $plan_id > 0 ? $plan_id : $member['membership_plan_id'];

    $plan = $db->query("SELECT plan_id, plan_name, price, duration_months, features
                        FROM membership_plans WHERE plan_id = :pid AND is_active = 1")
               ->bind(':pid', $use_plan_id)->single();

    if (!$plan) {
        echo json_encode(['success' => false, 'message' => 'Selected membership plan not found or inactive.']);
        exit;
    }
    // A member admitted before (they have a tag) is an existing member: special offers are for new
    // sign-ups only. Someone never admitted re-applies today, so an offer only while it still runs.
    require_once '../includes/plan_pricing.php';
    $offerErr = !empty($member['rfid_tag']) ? (jcIsSpecialOfferPlan((int)$use_plan_id) ? JC_OFFER_NEW_ONLY_MSG : null)
                                            : jcOfferClaimError((int)$use_plan_id, date('Y-m-d'));
    if ($offerErr !== null) {
        echo json_encode(['success' => false, 'message' => $offerErr]);
        exit;
    }
    // A monthly contract still running: the next payment is that contract's month, at its rate
    if (($lockErr = jcContractLockError($member, (int)$use_plan_id)) !== null) {
        echo json_encode(['success' => false, 'message' => $lockErr]);
        exit;
    }
    // What it costs: the contract's locked rate while it runs, else the plan's price; plus any
    // discount / extra charge (a BA's own discount is limited — includes/payment_proofs.php)
    $price  = jcMemberPlanPrice($member, (int)$use_plan_id) ?? (float)$plan['price'];
    $adj    = jcReadAdjustment($_POST, $price, true, $price, 'membership');
    if (!$adj['ok']) { echo json_encode(['success' => false, 'message' => $adj['message']]); exit; }
    $amount = round($price + $adj['amount'], 2);

    // Marked Completed right away = the BA confirms the payment now: the tick is required
    if ($payment_status === 'Completed' && ($_POST['payment_confirmed'] ?? '') !== '1') {
        echo json_encode(['success' => false, 'message' => 'Tick "I checked this payment in the GCash/bank account" to mark it Completed.']);
        exit;
    }

    // Handle proof of payment upload (shared helper: JPG/PNG/PDF by real type, 5 MB, storage/proofs/)
    $proof_path = null;
    if (isset($_FILES['proof_of_payment']) && ($_FILES['proof_of_payment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $stored = jcStorePaymentProof($_FILES['proof_of_payment']);
        if (!$stored['success']) { echo json_encode(['success' => false, 'message' => $stored['message']]); exit; }
        $proof_path = $stored['path'];
    }
    // …and the same rule as approval: reference (card: approval code), proof (not for cards), unused reference
    if ($payment_status === 'Completed'
        && ($payErr = jcPaymentConfirmError($payment_method, $reference_num, $proof_path, $amount, $amount, 0, jcPriceOfLabel('the plan price', 0, $adj['amount']))) !== null) {
        if ($proof_path) jcDeletePaymentProof($proof_path);
        echo json_encode(['success' => false, 'message' => $payErr]);
        exit;
    }

    try {
        $db->beginTransaction();

        // A Pending payment: who checks it depends on whether the member was ever admitted
        // (every admission issues an RFID tag).
        //  - never admitted (e.g. a rejected applicant): back to Pending — the application and
        //    this payment are approved together on Approve Members, which issues the tag;
        //  - admitted before: a renewal — the status stays as it is (a lifted termination becomes
        //    Inactive) until the payment is verified on Payments, which activates and extends.
        //    (Setting Pending here used to lock them out and list them on Approve Members as a
        //    new applicant, where approving reset their dates and replaced their RFID.)
        $wasAdmitted  = !empty($member['rfid_tag']);
        $mem_status   = $payment_status === 'Completed' ? 'Active'
                      : (!$wasAdmitted ? 'Pending' : ($member['membership_status'] === 'Terminated' ? 'Inactive' : $member['membership_status']));
        $mem_pay_stat = ($payment_status === 'Completed') ? 'Paid' : 'Pending';

        // Re-issue RFID if missing and activating
        $rfid_tag = $member['rfid_tag'];
        if ($mem_status === 'Active' && empty($rfid_tag)) {
            $rfid_tag = 'RFID' . time() . rand(100, 999);
        }

        // Reactivate member record. Membership dates are NOT set here: a Completed
        // payment extends them below with the shared rule (extendMembershipFromPayment);
        // a Pending payment leaves them unchanged — verifying it extends them once.
        $db->query("UPDATE members SET
                        membership_status     = :status,
                        membership_plan_id    = :plan_id,
                        payment_status        = :pay_stat,
                        rfid_tag              = :rfid,
                        terminated_at         = NULL,
                        termination_reason    = NULL,
                        terminated_by         = NULL
                    WHERE member_id = :mid")
           ->bind(':status',   $mem_status)
           ->bind(':plan_id',  $use_plan_id)
           ->bind(':pay_stat', $mem_pay_stat)
           ->bind(':rfid',     $rfid_tag)
           ->bind(':mid',      $member_id)
           ->execute();

        // Re-enable user account
        $db->query("UPDATE users SET is_active = 1 WHERE user_id = :uid")
           ->bind(':uid', $member['user_id'])->execute();

        // Record new payment — amount = price (+ discount / extra charge); list_price keeps the price
        // it was sold at, so a later price change can't block verifying it (includes/payment_proofs.php)
        $receipt_number = baNewReceiptNumber($db);
        $pr = jcPricingReady();
        $db->query("INSERT INTO payments
                        (member_id, receipt_number, amount, " . ($pr ? 'list_price, adjustment_amount, adjustment_reason, adjusted_by, adjusted_at, ' : '') . "payment_date,
                         payment_method, payment_status, proof_of_payment,
                         plan_id, reference_number, notes, processed_by, verified_by, verified_at, created_at)
                    VALUES
                        (:mid, :rcpt, :amt, " . ($pr ? ':lp, :adj, :why, :aby, :aat, ' : '') . "CURDATE(),
                         :method, :pstat, :proof,
                         :plan_id, :ref, :notes, :uid, :vby, IF(:vby2 IS NULL, NULL, NOW()), NOW())")
           ->bind(':vby',    $payment_status === 'Completed' ? $user_id : null)   // who confirmed it, and when
           ->bind(':vby2',   $payment_status === 'Completed' ? $user_id : null)
           ->bind(':mid',    $member_id)
           ->bind(':rcpt',   $receipt_number)
           ->bind(':amt',    $amount)
           ->bind(':method', $payment_method)
           ->bind(':pstat',  $payment_status)
           ->bind(':proof',  $proof_path)
           ->bind(':plan_id',$use_plan_id)
           ->bind(':ref',    $reference_num ?: null)
           ->bind(':notes',  $payment_notes ?: null)
           ->bind(':uid',    $user_id);
        if ($pr) {
            $db->bind(':lp', $price)->bind(':adj', $adj['amount'])->bind(':why', $adj['reason'])
               ->bind(':aby', $adj['amount'] != 0 ? $user_id : null)->bind(':aat', $adj['amount'] != 0 ? date('Y-m-d H:i:s') : null);
        }
        $db->execute();
        $payment_id = (int)$db->lastInsertId();
        if ($adj['amount'] != 0) {
            jcSaveDiscountCols($payment_id, $adj);   // which listed discount / what %
            jcLogAdjustment($payment_id, 0, null, $adj['amount'], $adj['reason'], [
                'receipt' => $receipt_number, 'member' => $member['member_name'], 'for' => $plan['plan_name'],
                'price' => $price, 'paid' => $amount, 'where' => 'reactivate',
                'discount_id' => $adj['discount_id'], 'percent' => $adj['percent'],
            ]);
        }

        // Completed: extend with the same rule verify uses (extendMembershipFromPayment —
        // end from the later of current end / payment date; start date set there too).
        $end_date = $db->query("SELECT membership_end_date FROM members WHERE member_id = :mid")->bind(':mid', $member_id)->single()['membership_end_date'] ?? null;
        if ($payment_status === 'Completed') {
            $end_date = extendMembershipFromPayment($payment_id) ?? $end_date;
        }

        // Notify member if immediately activated
        if ($mem_status === 'Active') {
            $notif_msg = "Your membership has been reactivated!\n"
                       . "Plan valid until: " . date('F j, Y', strtotime($end_date)) . "\n"
                       . "Receipt: {$receipt_number}";
            $db->query("INSERT INTO notifications
                            (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                        VALUES (:uid, 'In-App', '🎉 Membership Reactivated!', :msg, 'reactivation', :mid, 'Pending', NOW())")
               ->bind(':uid', $member['user_id'])
               ->bind(':msg', $notif_msg)
               ->bind(':mid', $member_id)
               ->execute();
        }

        $db->commit();

        // Post-commit: re-run auto-assign if premium and no trainer
        $features_arr     = json_decode($plan['features'] ?? '{}', true);
        $trainer_sessions = (int)($features_arr['trainer_sessions'] ?? 0);
        $trainer_msg      = '';
        if ($mem_status === 'Active' && $trainer_sessions > 0 && empty($member['primary_trainer_id'])) {
            try {
                $pdo      = $db->getConnection();
                $safe_mid = (int)$member_id;
                $safe_uid = (int)$user_id;
                $pdo->exec("CALL auto_assign_trainer_to_member({$safe_mid}, {$safe_uid})");
                try { $drain = $pdo->query("SELECT 1"); if ($drain) { do {} while ($drain->nextRowset()); } } catch (Exception $d) {}
                $trainer_msg = ' Trainer auto-assigned.';
            } catch (Exception $te) {
                error_log("Auto-assign on reactivation failed for member {$member_id}: " . $te->getMessage());
                $trainer_msg = ' Assign the trainer manually.';
            }
        }

        logActivity('REACTIVATE_MEMBER', 'members', $member_id);

        // Renewal contract: a new renewal_YYYY-MM-DD[_N].pdf with RENEWAL ticked
        // (final.pdf and earlier renewals are kept), reusing the member's latest
        // PARQ + terms acceptance on file (after the trainer assignment above, so
        // the coach is included), then emailed to the member. A failure is logged
        // (member id only) and never fails the reactivation.
        try {
            require_once '../includes/registration_pdf.php';
            $pdfPath = jcGenerateMemberPdf((int)$member_id, 'final', ['renewal' => true, 'staff_user_id' => (int)$user_id, 'payment_method' => $payment_method]);
            $first = html_entity_decode((string)$member['first_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $body  = renderMembershipRenewedEmail($first, html_entity_decode((string)$plan['plan_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                                                  $rfid_tag,
                                                  // Pending: dates are only set when the payment is verified — don't quote the old end date
                                                  $mem_status === 'Active' ? date('F j, Y', strtotime($end_date)) : 'Set when your payment is confirmed',
                                                  $mem_status === 'Active',
                                                  APP_URL . '/member/dashboard.php');
            $subject = $mem_status === 'Active' ? 'Your JC Fitness Membership Has Been Renewed'
                                                : 'Your JC Fitness Membership Renewal — Payment Pending';
            $sent  = queueEmail($member['email'], $subject, $body, null,
                                $pdfPath ? [['path' => $pdfPath, 'name' => 'JC-Fitness-Membership-Agreement-Renewal-' . date('Y-m-d') . '.pdf']] : []);
            if (!$sent) error_log("Renewal email not queued: member_id={$member_id}");
        } catch (Throwable $e) {
            error_log("Renewal PDF/email failed: member_id={$member_id} (" . get_class($e) . ')');
        }

        $pay_msg = ($payment_status === 'Completed')
            ? " Payment ₱" . number_format($amount, 2) . " recorded" . ($adj['amount'] != 0 ? ' (' . jcAdjustmentText($adj['amount']) . ')' : '') . "."
            : " Payment pending — receipt: {$receipt_number}.";

        echo json_encode([
            'success' => true,
            'message' => $payment_status === 'Completed'
                ? "Membership for <strong>{$member['member_name']}</strong> reactivated!<br>Valid until <strong>" . date('F j, Y', strtotime($end_date)) . "</strong>." . $pay_msg . $trainer_msg
                : ($wasAdmitted
                    ? "Renewal for <strong>{$member['member_name']}</strong> saved.<br>Verify the payment on <strong>Payments</strong> once it arrives — that activates and extends the membership." . $pay_msg
                    : "<strong>{$member['member_name']}</strong> is back on <strong>Approve Members</strong>.<br>Approve them there once the payment arrives." . $pay_msg),
        ]);

    } catch (Exception $e) {
        $db->rollback();
        if ($proof_path) jcDeletePaymentProof($proof_path);   // nothing saved — don't orphan the file
        error_log("Reactivation error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Reactivation failed: ' . $e->getMessage()]);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: is this email free? (Add member, step 1 — the save checks again)
// ─────────────────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_email') {
    header('Content-Type: application/json');
    $email = strtolower(trim((string)($_GET['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { echo json_encode(['valid' => false, 'available' => false]); exit; }
    $dup = $db->query("SELECT 1 FROM users WHERE email = :e")->bind(':e', $email)->single();
    echo json_encode(['valid' => true, 'available' => !$dup]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Add Member — the online sign-up (login.php → Auth::register()), done
// at the counter, with the same 7 steps and the same rules:
// jcValidateRegistration() (includes/registration_rules.php) checks the
// required personal / contract fields, age 14+ with parent or guardian consent
// for 14–17, the PARQ, every Terms & Conditions box, the Risk & Release, the
// privacy consent and the typed signature. The same rows are saved (users,
// members, member_guardians, member_health_declarations,
// member_terms_acceptances, payments) and the member is emailed the contract PDF.
// Staff-side differences: the branch is the BA's own; card payments are
// accepted; a payment the BA has checked (Completed) activates the member
// at once — otherwise they wait on Approve Members like an online applicant;
// and there is no password here: the member sets their own through the
// emailed setup link (reset_password.php, the shared password policy).
// A refusal saves nothing: {success: false, message, step (1–7, as in
// sign-up), field}.
// ─────────────────────────────────────────────────────────────
if (isset($_POST['add_member'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    require_once '../includes/payment_proofs.php';
    $fail = function ($msg, $step = 0, $field = null) {
        echo json_encode(['success' => false, 'message' => $msg, 'step' => $step, 'field' => $field]);
        exit;
    };
    if ($branch_id <= 0) $fail('Your account is not assigned to a branch.');

    $line   = fn($k) => trim((string)preg_replace('/\s+/u', ' ', (string)($_POST[$k] ?? '')));
    $digits = fn($k) => (string)preg_replace('/\D/', '', (string)($_POST[$k] ?? ''));

    // Step 1 — account (no password: the member chooses one from the setup email)
    $first   = $line('first_name');
    $last    = $line('last_name');
    $email   = strtolower(trim((string)($_POST['email'] ?? '')));
    $contact = $digits('contact_number');
    foreach (['first_name' => [$first, 'first'], 'last_name' => [$last, 'last']] as $k => [$v, $w]) {
        if ($v === '')          $fail("Enter the member's {$w} name.", 1, $k);
        if (mb_strlen($v) > 50) $fail(ucfirst($w) . ' name: 50 characters at most.', 1, $k);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) $fail('Enter a valid email address.', 1, 'email');
    if ($db->query("SELECT 1 FROM users WHERE email = :e")->bind(':e', $email)->single()) $fail('This email address is already registered.', 1, 'email');
    if (!preg_match(JC_PHONE_REGEX, $contact)) $fail('Enter an 11-digit mobile number starting with 09.', 1, 'contact_number');

    // Steps 2–7 — the sign-up validator, given the same values login.php gives it.
    // Height / weight arrive in cm / kg; anything that isn't a number fails the range check.
    $measure = function ($k) { $v = trim((string)($_POST[$k] ?? '')); return $v === '' ? null : (is_numeric($v) ? (float)$v : -1.0); };
    $tv      = jcActiveTermsVersion();
    $tcNos   = $tv ? array_keys($tv['items']) : [];
    $d = [
        'first_name' => $first, 'last_name' => $last, 'contact_number' => $contact,
        'address'                        => (string)($_POST['address'] ?? ''),
        'birthdate'                      => (string)($_POST['birthdate'] ?? ''),
        'emergency_contact_relationship' => (string)($_POST['emergency_contact_relationship'] ?? ''),
        'emergency_phone'                => $digits('emergency_phone'),
        'height'                         => $measure('height'),
        'weight'                         => $measure('weight'),
        'experience_level'               => (string)($_POST['experience_level'] ?? ''),
        'preferred_time'                 => (string)($_POST['preferred_time'] ?? ''),
        'guardian_name'                  => $line('guardian_name'),
        'guardian_phone'                 => $digits('guardian_phone'),
        'guardian_signature'             => $line('guardian_signature'),
        'fitness_level'                  => (string)($_POST['fitness_level'] ?? ''),
        'fitness_goal'                   => (string)($_POST['fitness_goal'] ?? ''),
        'fitness_goal_other'             => (string)($_POST['fitness_goal_other'] ?? ''),   // "Others": their own goal
        'workout_days'                   => (int)($_POST['workout_days'] ?? 0),
        'workout_time'                   => (int)($_POST['workout_time'] ?? 0),
        'referral_source'                => (string)($_POST['referral_source'] ?? ''),
        'referral_source_other'          => (string)($_POST['referral_source_other'] ?? ''),
        'parq'                           => array_combine(range(1, 7), array_map(fn($i) => (string)($_POST["parq_$i"] ?? ''), range(1, 7))),
        'branch_id'                      => $branch_id,
        'plan_id'                        => (int)($_POST['plan_id'] ?? 0),
        'terms_version_id'               => (int)($_POST['terms_version_id'] ?? 0),
        'tc'                             => array_combine($tcNos, array_map(fn($n) => !empty($_POST["tc_$n"]), $tcNos)),
        'risk_release_accepted'          => !empty($_POST['risk_release_accepted']),
        'terms_accepted'                 => !empty($_POST['terms_accepted']),
        'member_signature'               => $line('member_signature'),
        'payment_method'                 => (string)($_POST['payment_method'] ?? ''),
    ];
    $check = jcValidateRegistration($d, ['payment_methods' => JC_STAFF_PAYMENT_METHODS]);
    if (!$check['ok']) $fail($check['message'], $check['step']);
    $clean  = $check['clean'];
    $gender = in_array($_POST['gender'] ?? '', $GENDER_OPTIONS, true) ? $_POST['gender'] : null;   // optional, BA form only
    $ecName = sanitize($line('emergency_contact_name'));                                           // optional, as online
    if (mb_strlen($ecName) > 100) $fail('Emergency contact name: 100 characters at most.', 2, 'emergency_contact_name');

    // Step 7 — payment. Paid now (Completed) = the BA checked it, so it must pass the
    // same rule as approval (jcPaymentConfirmError: reference, proof unless card,
    // amount, unused reference); Confirm later = it is checked on Approve Members.
    $method    = $d['payment_method'];
    $isCard    = in_array($method, JC_CARD_PAYMENT_METHODS, true);
    $payNow    = ($_POST['payment_status_input'] ?? '') === 'Completed';
    $reference = sanitize($_POST['reference_number'] ?? '');
    $notes     = sanitize($_POST['payment_notes'] ?? '');
    if (mb_strlen($reference) > 100) $fail('Reference number: 100 characters at most.', 7, 'reference_number');
    if ($payNow && ($_POST['payment_confirmed'] ?? '') !== '1') {
        $fail($isCard ? 'Tick "I checked this payment on the card terminal" to mark it paid.'
                      : 'Tick "I checked this payment in the GCash / bank account" to mark it paid.', 7, 'payment_confirmed');
    }
    if ($reference !== '' && jcReferenceTaken($method, $reference)) {
        $fail('This reference number is already used on another ' . $method . ' payment.', 7, 'reference_number');
    }
    $plan = $db->query("SELECT plan_id, plan_name, price, duration_months, features FROM membership_plans WHERE plan_id = :p")
               ->bind(':p', $d['plan_id'])->single();   // active and on offer — checked by the validator
    $proof_path = null;
    if (isset($_FILES['proof_of_payment']) && ($_FILES['proof_of_payment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $stored = jcStorePaymentProof($_FILES['proof_of_payment']);   // JPG / PNG / PDF by real type, 5 MB
        if (!$stored['success']) $fail($stored['message'], 7, 'proof_of_payment');
        $proof_path = $stored['path'];
    }
    // What the new member pays — the same as the online sign-up: the plan + the one-time sign-up fees
    // (joining fee, access card…), with any discount / extra charge the BA records (a % comes off the
    // plan price only; a BA's own discount is limited — includes/payment_proofs.php)
    $feeTotal = jcPricingReady() ? jcSignupFeesTotal() : 0.0;
    $adj      = jcReadAdjustment($_POST, round((float)$plan['price'] + $feeTotal, 2), true, (float)$plan['price'], 'membership');
    if (!$adj['ok']) { if ($proof_path) jcDeletePaymentProof($proof_path); $fail($adj['message'], 7, 'adjustment_amount'); }
    $amount   = round((float)$plan['price'] + $feeTotal + $adj['amount'], 2);
    if ($payNow && ($payErr = jcPaymentConfirmError($method, $reference, $proof_path, $amount, $amount, 0,
                                                    jcPriceOfLabel('the plan price', $feeTotal, $adj['amount']))) !== null) {
        if ($proof_path) jcDeletePaymentProof($proof_path);
        $fail($payErr, 7);
    }

    $features   = json_decode($plan['features'] ?? '{}', true) ?: [];
    $is_premium = (int)($features['trainer_sessions'] ?? 0) > 0;   // an old Premium plan: the trainer is matched automatically
    $status     = $payNow ? 'Active' : 'Pending';
    // An applicant has no dates or access card until approval sets them (approveMember), as online
    $start      = $payNow ? date('Y-m-d') : null;
    $end        = $payNow ? date('Y-m-d', strtotime('+' . (int)$plan['duration_months'] . ' months')) : null;
    $rfid       = $payNow ? 'RFID' . time() . random_int(100, 999) : null;
    $signedAt   = date('Y-m-d H:i:s');
    $ip         = $_SERVER['REMOTE_ADDR'] ?? null;
    $terms      = $clean['terms_version'];

    try {
        $db->beginTransaction();

        // No usable password until the member sets one. An applicant can't sign in before
        // approval (approveMember() activates the account), exactly like an online sign-up.
        $username = $auth->generateUsername($first, $last);   // its own query — run before the INSERT is prepared ($db has one statement)
        $db->query("INSERT INTO users (username, email, password_hash, first_name, last_name, contact_number,
                                       role_id, branch_id, is_active, email_verified, terms_accepted_at, terms_version_id, created_by, created_at)
                    VALUES (:username, :email, :password, :first, :last, :contact,
                            4, :branch, :active, 1, :signed, :tv, :by, NOW())")
           ->bind(':username', $username)
           ->bind(':email',    $email)
           ->bind(':password', password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT))
           ->bind(':first',    sanitize($first))
           ->bind(':last',     sanitize($last))
           ->bind(':contact',  $contact)
           ->bind(':branch',   $branch_id)
           ->bind(':active',   $payNow ? 1 : 0)
           ->bind(':signed',   $signedAt)
           ->bind(':tv',       $terms['version_id'])
           ->bind(':by',       $user_id)
           ->execute();
        $new_user_id = (int)$db->lastInsertId();

        $db->query("INSERT INTO members (
                        user_id, member_code, membership_plan_id, membership_status,
                        membership_start_date, membership_end_date, next_payment_due,
                        fitness_goal, fitness_level, height, weight,
                        emergency_contact_name, emergency_contact_number, emergency_contact_relationship,
                        address, birthdate, gender,
                        health_conditions, fitness_goals, experience_level, preferred_workout_time,
                        referral_source, referral_source_other, workout_days, workout_time,
                        payment_status, rfid_tag, approved_by, approved_at, registered_from, created_at
                    ) VALUES (
                        :user_id, :code, :plan_id, :status,
                        :start, :end, :due,
                        :goal, :level, :height, :weight,
                        :ec_name, :ec_phone, :ec_rel,
                        :address, :birthdate, :gender,
                        :health, :goals_text, :experience, :pref_time,
                        :src, :src_other, :days, :mins,
                        :pay_status, :rfid, :approved_by, :approved_at, 'ambassador', NOW()
                    )")
           ->bind(':user_id',     $new_user_id)
           ->bind(':code',        'TMP-' . bin2hex(random_bytes(8)))   // replaced below, once the id is known
           ->bind(':plan_id',     (int)$plan['plan_id'])
           ->bind(':status',      $status)
           ->bind(':start',       $start)
           ->bind(':end',         $end)
           ->bind(':due',         $end)
           ->bind(':goal',        $clean['fitness_goal'])    // validated; "Others" is saved as general_fitness
           ->bind(':level',       $d['fitness_level'])
           ->bind(':height',      $d['height'])
           ->bind(':weight',      $d['weight'])
           ->bind(':ec_name',     $ecName !== '' ? $ecName : null)
           ->bind(':ec_phone',    $d['emergency_phone'])
           ->bind(':ec_rel',      $clean['emergency_contact_relationship'])
           ->bind(':address',     $clean['address'])
           ->bind(':birthdate',   $clean['birthdate'])
           ->bind(':gender',      $gender)
           ->bind(':health',      sanitize($_POST['health_conditions'] ?? ''))
           ->bind(':goals_text',  $clean['fitness_goals'])   // their own goal when "Others", else NULL (as online)
           ->bind(':experience',  $d['experience_level'])
           ->bind(':pref_time',   $d['preferred_time'] !== '' ? $d['preferred_time'] : null)
           ->bind(':src',         $clean['referral_source'])
           ->bind(':src_other',   $clean['referral_source_other'])
           ->bind(':days',        $d['workout_days'])
           ->bind(':mins',        $d['workout_time'])
           ->bind(':pay_status',  $payNow ? 'Paid' : 'Pending')
           ->bind(':rfid',        $rfid)
           ->bind(':approved_by', $payNow ? $user_id : null)   // a checked payment = admitted now, by this BA
           ->bind(':approved_at', $payNow ? $signedAt : null)
           ->execute();
        $new_member_id = (int)$db->lastInsertId();

        // Same member code as online sign-up
        $member_code = 'MEM-' . date('Y') . '-' . str_pad((string)$new_member_id, 4, '0', STR_PAD_LEFT);
        $db->query("UPDATE members SET member_code = :c WHERE member_id = :m")->bind(':c', $member_code)->bind(':m', $new_member_id)->execute();

        // Signed contract parts — one typed signature signs the PARQ, the T&C and the Risk & Release
        if (!empty($clean['guardian'])) {   // 14–17 only
            $db->query("INSERT INTO member_guardians (member_id, guardian_name, guardian_phone, signed_name, signed_at)
                        VALUES (:mid, :name, :phone, :signed, :at)")
               ->bind(':mid', $new_member_id)->bind(':name', $clean['guardian']['name'])->bind(':phone', $clean['guardian']['phone'])
               ->bind(':signed', $clean['guardian']['signed_name'])->bind(':at', $signedAt)->execute();
        }
        $q = $clean['parq'];
        $db->query("INSERT INTO member_health_declarations
                        (member_id, q1, q2, q3, q4, q5, q6, q7, any_yes, signed_name, signed_at, ip_address, form_version)
                    VALUES (:mid, :q1, :q2, :q3, :q4, :q5, :q6, :q7, :any, :signed, :at, :ip, :ver)")
           ->bind(':mid', $new_member_id)
           ->bind(':q1', $q[1])->bind(':q2', $q[2])->bind(':q3', $q[3])->bind(':q4', $q[4])->bind(':q5', $q[5])->bind(':q6', $q[6])->bind(':q7', $q[7])
           ->bind(':any', $clean['any_yes'])->bind(':signed', $clean['member_signature'])->bind(':at', $signedAt)
           ->bind(':ip', $ip)->bind(':ver', JC_PARQ_FORM_VERSION)
           ->execute();
        $db->query("INSERT INTO member_terms_acceptances (member_id, terms_version_id, signed_name, signed_at, ip_address)
                    VALUES (:mid, :tv, :signed, :at, :ip)")
           ->bind(':mid', $new_member_id)->bind(':tv', $terms['version_id'])->bind(':signed', $clean['member_signature'])
           ->bind(':at', $signedAt)->bind(':ip', $ip)
           ->execute();

        $receipt = baNewReceiptNumber($db);
        $pr = jcPricingReady();   // fee / list price / adjustment columns (includes/pricing_schema.php)
        $db->query("INSERT INTO payments (member_id, receipt_number, amount, " . ($pr ? 'fee_amount, list_price, adjustment_amount, adjustment_reason, adjusted_by, adjusted_at, ' : '') . "payment_date, payment_method, payment_status, proof_of_payment,
                                          plan_id, reference_number, notes, processed_by, verified_by, verified_at, created_at)
                    VALUES (:mid, :rcpt, :amount, " . ($pr ? ':fee, :lp, :adj, :why, :aby, :aat, ' : '') . "CURDATE(), :method, :status, :proof,
                            :plan_id, :ref, :notes, :by, :vby, :vat, NOW())")
           ->bind(':mid',     $new_member_id)
           ->bind(':rcpt',    $receipt)
           ->bind(':amount',  $amount)
           ->bind(':method',  $method)
           ->bind(':status',  $payNow ? 'Completed' : 'Pending')
           ->bind(':proof',   $proof_path)
           ->bind(':plan_id', (int)$plan['plan_id'])
           ->bind(':ref',     $reference !== '' ? $reference : null)
           ->bind(':notes',   $notes !== '' ? $notes : null)
           ->bind(':by',      $user_id)
           ->bind(':vby',     $payNow ? $user_id : null)     // who confirmed it, and when
           ->bind(':vat',     $payNow ? $signedAt : null);
        if ($pr) {
            $db->bind(':fee', $feeTotal)->bind(':lp', (float)$plan['price'])->bind(':adj', $adj['amount'])->bind(':why', $adj['reason'])
               ->bind(':aby', $adj['amount'] != 0 ? $user_id : null)->bind(':aat', $adj['amount'] != 0 ? $signedAt : null);
        }
        $db->execute();
        $new_payment_id = (int)$db->lastInsertId();
        if ($adj['amount'] != 0) {
            jcSaveDiscountCols($new_payment_id, $adj);   // which listed discount / what %
            jcLogAdjustment($new_payment_id, 0, null, $adj['amount'], $adj['reason'], [
                'receipt' => $receipt, 'member' => $first . ' ' . $last, 'for' => $plan['plan_name'],
                'price' => round((float)$plan['price'] + $feeTotal, 2), 'paid' => $amount, 'where' => 'add_member',
                'discount_id' => $adj['discount_id'], 'percent' => $adj['percent'],
            ]);
        }
        // Paid now = admitted now: the plan's contract (monthly plans) or paid-in-full term starts today
        if ($payNow) jcContractApply($new_member_id, (int)$plan['plan_id'], $start, $end, (float)$plan['price']);

        if ($payNow) {
            $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                        VALUES (:uid, 'In-App', 'Welcome to JC Fitness!', :msg, 'registration', :mid, 'Pending', NOW())")
               ->bind(':uid', $new_user_id)
               ->bind(':msg', "Your membership has been registered and activated!\nMember Code: {$member_code}\nRFID: {$rfid}\nValid until: " . date('F j, Y', strtotime($end)))
               ->bind(':mid', $new_member_id)
               ->execute();
        }

        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        if ($proof_path) jcDeletePaymentProof($proof_path);   // nothing saved — don't orphan the file
        error_log('Add member failed: ' . get_class($e) . ': ' . $e->getMessage());
        $fail('Could not register the member (database error). Please try again.', 8);
    }

    // After the commit — none of these can undo the registration.
    // Premium + active: the auto-assign procedure picks the trainer (who then books every session).
    $trainer_note = '';
    if ($payNow && $is_premium) {
        try {
            $pdo = $db->getConnection();
            $pdo->exec('CALL auto_assign_trainer_to_member(' . (int)$new_member_id . ', ' . (int)$user_id . ')');
            try { $drain = $pdo->query('SELECT 1'); if ($drain) { do {} while ($drain->nextRowset()); } } catch (Exception $ignored) {}
            // Ask what the procedure decided — it marks the member TBA (and tells staff) when no trainer has room
            $outcome = $db->query("SELECT assignment_status FROM members WHERE member_id = :mid")->bind(':mid', $new_member_id)->single();
            $trainer_note = ($outcome && $outcome['assignment_status'] === 'Assigned')
                ? "Trainer assigned — they'll schedule the member's sessions."
                : 'No trainer has room right now — use Assign trainer on their row.';
        } catch (Exception $te) {
            error_log("Auto-assign after add_member failed for {$new_member_id}: " . $te->getMessage());
            $trainer_note = 'The trainer could not be assigned automatically — use Assign trainer on their row.';
        }
    } elseif ($is_premium) {
        $trainer_note = 'A trainer is assigned once you approve the payment.';
    }
    if ($payNow && function_exists('autoGenerateWorkoutForMember')) {
        try { autoGenerateWorkoutForMember($new_member_id); }
        catch (Throwable $we) { error_log("Workout generation after add_member failed for {$new_member_id}: " . get_class($we)); }
    }
    logActivity('ADD_MEMBER', 'members', $new_member_id);

    // Contract PDF — after the trainer step, so the final agreement names the coach: an active
    // member gets the final agreement now; an applicant the submitted form (approval sends the
    // final one). Then one welcome email: the password setup link (72 h) + the PDF.
    require_once '../includes/registration_pdf.php';
    $pdfPath  = jcGenerateMemberPdf($new_member_id, $payNow ? 'final' : 'registration', $payNow ? ['staff_user_id' => (int)$user_id] : []);
    $setupUrl = APP_URL . '/reset_password.php?token=' . issueAccountSetupToken($db, $new_user_id);
    $emailed  = false;
    try {
        $plain = fn($s) => html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $h     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $row   = fn($label, $value) => '<tr><td style="padding:4px 0;color:#999999;font-size:12.5px;">' . $label . '</td>'
                                     . '<td style="padding:4px 0;color:#0d0d0d;font-size:12.5px;text-align:right;">' . $h($value) . '</td></tr>';
        $extra = '<p style="margin:0 0 12px;color:#555555;font-size:14.5px;line-height:1.65;">'
               . ($payNow ? 'Your membership is <strong>active</strong>.'
                          : 'Your membership is <strong>pending approval</strong>. It becomes active once the branch confirms your payment — you can set your password now and sign in after that.')
               . '</p><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf5f5;border:1px solid #f1d9db;border-radius:8px;margin:0 0 16px;">'
               . '<tr><td style="padding:14px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
               . $row('Branch', $plain(getBranchName($branch_id))) . $row('Member code', $member_code) . $row('Plan', $plain($plan['plan_name']))
               . ($payNow ? $row('Access card (RFID)', $rfid) . $row('Valid until', date('F j, Y', strtotime($end))) : '')
               . '</table></td></tr></table>'
               . ($pdfPath ? '<p style="margin:0 0 12px;color:#555555;font-size:13.5px;line-height:1.6;">Your signed membership agreement (registration form, health declaration and Terms &amp; Conditions) is attached as a PDF for your records.</p>' : '');
        $emailed = (bool)queueEmail($email,
            $payNow ? 'Welcome to JC Fitness — Your Membership Is Active' : 'Welcome to JC Fitness — Registration Received (Pending Approval)',
            renderAccountSetupEmail($first, 'Member', $email, $setupUrl, $extra), null,
            $pdfPath ? [['path' => $pdfPath, 'name' => $payNow ? 'JC-Fitness-Membership-Agreement-Final.pdf' : 'JC-Fitness-Membership-Agreement.pdf']] : []);
    } catch (Throwable $e) {
        error_log("Add member email failed: member_id={$new_member_id} (" . get_class($e) . ')');
    }

    echo json_encode([
        'success'      => true,
        'member_id'    => $new_member_id,
        'name'         => $first . ' ' . $last,
        'code'         => $member_code,
        'active'       => $payNow,
        'rfid'         => $rfid,
        'valid_until'  => $end ? date('M j, Y', strtotime($end)) : null,
        'receipt'      => $receipt,
        'amount'       => $amount,
        'trainer_note' => $trainer_note,
        'parq_flag'    => (bool)$clean['any_yes'],
        'email'        => $email,
        'emailed'      => $emailed,
        'setup_url'    => $emailed ? null : $setupUrl,   // email is off: the BA hands the link over instead
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// AJAX: Edit member details (Edit Member modal in dashboard.php)
// Only contact details — never status, plan, dates or RFID; signed contract
// PDFs are records and are not regenerated. Own branch only.
// ─────────────────────────────────────────────────────────────
if (isset($_POST['edit_member'])) {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    require_once '../includes/registration_rules.php';
    $member_id = (int)($_POST['member_id'] ?? 0);
    $fail = function ($msg) { echo json_encode(['success' => false, 'message' => $msg]); exit; };

    $member = $db->query("SELECT m.member_id, m.user_id FROM members m JOIN users u ON u.user_id = m.user_id
                          WHERE m.member_id = :mid AND u.branch_id = :bid")
                 ->bind(':mid', $member_id)->bind(':bid', $branch_id)->single();
    if (!$member) $fail('Member not found in your branch.');

    $first   = trim((string)($_POST['first_name'] ?? ''));
    $last    = trim((string)($_POST['last_name'] ?? ''));
    $contact = trim((string)($_POST['contact_number'] ?? ''));
    $ePhone  = trim((string)($_POST['emergency_contact_number'] ?? ''));
    $rel     = (string)($_POST['emergency_contact_relationship'] ?? '');
    $address = trim((string)($_POST['address'] ?? ''));
    if ($first === '' || $last === '')                       $fail('First and last name are required.');
    if (mb_strlen($first) > 50 || mb_strlen($last) > 50)     $fail('Names can be up to 50 characters.');
    if (!preg_match(JC_PHONE_REGEX, $contact))               $fail('Contact number must be 11 digits starting with 09.');
    if ($ePhone !== '' && !preg_match(JC_PHONE_REGEX, $ePhone)) $fail('Emergency contact number must be 11 digits starting with 09.');
    if ($rel !== '' && !in_array($rel, jcRegistrationOptions()['relationship'], true)) $fail('Please choose a valid relationship.');
    if (mb_strlen($address) > 255)                           $fail('Address is too long (255 characters max).');
    // "How did you find us?" — optional here (records it for members who joined before it was
    // asked); only touched when the form sends it, blank = no answer on file
    $hasAcq = array_key_exists('referral_source', $_POST);
    $acq = $hasAcq ? jcCleanAcquisition($_POST['referral_source'], $_POST['referral_source_other'] ?? '', false) : null;
    if ($acq && !$acq['ok']) $fail($acq['message']);

    try {
        $db->beginTransaction();
        // Stored like registration: names/contact via sanitize() (legacy columns),
        // contract fields raw (escaped on display).
        $db->query("UPDATE users SET first_name = :fn, last_name = :ln, contact_number = :cn WHERE user_id = :uid")
           ->bind(':fn', sanitize($first))->bind(':ln', sanitize($last))->bind(':cn', $contact)
           ->bind(':uid', $member['user_id'])->execute();
        $db->query("UPDATE members SET emergency_contact_number = :ep, emergency_contact_relationship = :rel, address = :addr
                    WHERE member_id = :mid")
           ->bind(':ep', $ePhone !== '' ? $ePhone : null)->bind(':rel', $rel !== '' ? $rel : null)
           ->bind(':addr', $address !== '' ? $address : null)->bind(':mid', $member_id)->execute();
        if ($acq) {
            $db->query("UPDATE members SET referral_source = :src, referral_source_other = :other WHERE member_id = :mid")
               ->bind(':src', $acq['source'])->bind(':other', $acq['other'])->bind(':mid', $member_id)->execute();
        }
        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        error_log("Edit member failed: member_id={$member_id} (" . get_class($e) . ')');
        $fail('Could not save the changes. Please try again.');
    }
    logActivity('EDIT_MEMBER', 'members', $member_id);
    echo json_encode(['success' => true, 'message' => 'Member details updated.']);
    exit;
}

// (Approval is done on approve_members.php — the payment must be confirmed there;
//  the Members list's Approve button opens that screen.)


// ─────────────────────────────────────────────────────────────
// MAIN PAGE DATA
// ─────────────────────────────────────────────────────────────
// Server-side table: search / status / plan / trainer filters + sort + pagination.
// Branch lock: every query below keeps WHERE u.branch_id = :branch_id (session branch only).
// ?add=1 (dashboard quick action) opens Add member once; it is kept out of every link on the page.
$openAdd = !empty($_GET['add']);
unset($_GET['add']);
$p = jcTableParams(['member' => 'u.first_name', 'code' => 'm.member_code', 'plan' => 'mp.plan_name',
                    'status' => 'm.membership_status', 'joined' => 'm.created_at'], 'joined', 'desc', 10);
$search        = $p['q'] !== '' ? sanitize($p['q']) : (isset($_GET['search']) ? sanitize($_GET['search']) : '');
$status_filter = in_array($_GET['status'] ?? '', ['Active', 'Pending', 'Inactive', 'Expired', 'Terminated'], true) ? $_GET['status'] : '';
$plan_filter   = isset($_GET['plan_id']) ? (int)$_GET['plan_id'] : 0;
// ?trainer=coverage preselects the "No trainer assigned" filter (dashboard deep link)
$trainer_filter = in_array($_GET['trainer'] ?? '', ['assigned', 'unassigned', 'coverage'], true) ? $_GET['trainer'] : '';

// in_coverage_gap: the exact WHERE of getCoverageGapCount()
// (includes/trainer_performance_functions.php), so the filtered list and the
// "Needs Trainer" / dashboard tile count can never disagree.
// Trainer access = a PT package with sessions left, or an old Premium plan (includes/pt_packages.php).
$coverage_expr = "(m.assignment_status = 'TBA'
                AND m.membership_status = 'Active'
                AND " . jcTrainerAccessSql('m', 'mp') . ")";
$from_sql = "FROM members m
        JOIN users u ON m.user_id = u.user_id
        LEFT JOIN branches b ON u.branch_id = b.branch_id
        LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
        LEFT JOIN trainers t  ON m.primary_trainer_id = t.trainer_id
        LEFT JOIN users tu ON t.user_id = tu.user_id
        WHERE u.branch_id = :branch_id";
if ($search)          $from_sql .= " AND (u.first_name LIKE :search OR u.last_name LIKE :search OR u.email LIKE :search OR m.member_code LIKE :search)";
if ($status_filter)   $from_sql .= " AND m.membership_status = :status";
if ($plan_filter > 0) $from_sql .= " AND m.membership_plan_id = :plan_id";
// "Has trainer" = the joined trainer user exists (what the list shows as the trainer's name)
if ($trainer_filter === 'assigned')   $from_sql .= " AND tu.user_id IS NOT NULL";
if ($trainer_filter === 'unassigned') $from_sql .= " AND tu.user_id IS NULL";
if ($trainer_filter === 'coverage')   $from_sql .= " AND $coverage_expr";

$bindFilters = function ($q) use ($branch_id, $search, $status_filter, $plan_filter) {
    $q->bind(':branch_id', $branch_id);
    if ($search)          $q->bind(':search', "%$search%");
    if ($status_filter)   $q->bind(':status', $status_filter);
    if ($plan_filter > 0) $q->bind(':plan_id', $plan_filter);
    return $q;
};
$total_members = (int)($bindFilters($db->query("SELECT COUNT(*) AS c $from_sql"))->single()['c'] ?? 0);
jcTableClamp($p, $total_members);

$members = $bindFilters($db->query("SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number,
               u.profile_photo,
               b.branch_name, mp.plan_name, mp.price, mp.features,
               $coverage_expr AS in_coverage_gap,
               " . jcTrainerAccessSql('m', 'mp') . " AS has_trainer_access,
               " . (jcPricingReady() ? "(SELECT COALESCE(SUM(x.sessions_total - x.sessions_used), 0) FROM member_pt_packages x
                                         WHERE x.member_id = m.member_id AND " . jcPtActiveSql('x') . ")" : '0') . " AS pt_left,
               EXISTS(SELECT 1 FROM payments pp WHERE pp.member_id = m.member_id AND pp.payment_status = 'Pending') AS has_pending_pay,
               CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name,
               tu.profile_photo AS trainer_photo
        $from_sql
        ORDER BY {$p['order_sql']}, m.member_id DESC
        LIMIT :lim OFFSET :off"))
    ->bind(':lim', $p['per_page'], PDO::PARAM_INT)->bind(':off', $p['offset'], PDO::PARAM_INT)
    ->resultSet();

$stats = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN m.membership_status='Active'  THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN m.membership_status='Pending' THEN 1 ELSE 0 END) AS pending
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    WHERE u.branch_id = :branch_id
")->bind(':branch_id', $branch_id)->single();

// Canonical coverage-gap definition lives in
// includes/trainer_performance_functions.php (getCoverageGapCount()) —
// shared with project_manager/reports.php and analytics.php so this
// number can't drift from theirs.
$tba_count = getCoverageGapCount($branch_id);

// Plans on offer — the online sign-up's list (active configurations, special offers until they
// end), limited to active plans, the only ones the sign-up rules accept. Add Member shows and
// charges mp.price (the amount approval checks) with the plan's own duration and features.
// Reactivate uses the same list minus the special offers (new sign-ups only).
try {
    $plans_stmt2 = $db->getConnection()->prepare("
        SELECT pc.id, pc.name, pc.amount, pc.metadata, pc.is_promo, pc.promo_end_date, pc.linked_plan_id,
               mp.price AS plan_price, mp.duration_months AS plan_months, mp.features AS plan_features
        FROM payment_configurations pc
        JOIN membership_plans mp ON mp.plan_id = pc.linked_plan_id AND mp.is_active = 1
        WHERE pc.is_active = 1
          AND (pc.is_promo = 0 OR pc.promo_end_date IS NULL OR pc.promo_end_date >= CURDATE())
        ORDER BY pc.display_order ASC, pc.amount ASC
    ");
    $plans_stmt2->execute();
    $active_plans2 = $plans_stmt2->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $active_plans2 = [];
}

// Also build a simple $plans array for the plan filter dropdown
try {
    // plans on sale + retired plans members are still on (the old price list), so both can be filtered
    $plans_stmt3 = $db->getConnection()->prepare("
        SELECT plan_id, plan_name, price, duration_months, features, is_active
        FROM membership_plans mp
        WHERE is_active = 1 OR EXISTS (SELECT 1 FROM members x WHERE x.membership_plan_id = mp.plan_id)
        ORDER BY is_active DESC, price
    ");
    $plans_stmt3->execute();
    $plans = $plans_stmt3->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $plans = [];
}

// Add Member — the sign-up form's choices and wording (includes/registration_rules.php,
// registration_content.php), so both forms offer exactly what the rules accept.
$regOpts       = jcRegistrationOptions();
$regContent    = jcRegistrationContent();
$termsVersion  = jcActiveTermsVersion();
$FITNESS_GOALS = ['weight_loss' => 'Weight loss', 'muscle_gain' => 'Muscle gain', 'strength' => 'Strength', 'endurance' => 'Endurance',
                  'toning' => 'Toning', 'general_fitness' => 'General fitness', 'flexibility' => 'Flexibility',
                  'sports_training' => 'Sports training', 'rehabilitation' => 'Rehabilitation'];   // = $regOpts['fitness_goal']
$AM_STEPS      = ['account' => 'Account', 'personal' => 'Personal', 'goals' => 'Goals', 'health' => 'Health',
                  'plan' => 'Plan', 'terms' => 'Terms', 'payment' => 'Payment', 'review' => 'Review'];   // 1–7 = sign-up's steps
$AM_METHOD_ICONS = ['GCash' => 'fa-solid fa-mobile-screen-button', 'Bank Transfer' => 'fa-solid fa-building-columns',
                    'Credit Card' => 'fa-solid fa-credit-card', 'Debit Card' => 'fa-regular fa-credit-card'];
$amTimeLabel   = fn($t) => preg_replace('/(\d[AP]M)-(\d)/', '$1–$2', $t);   // "Morning (6AM-9AM)" → "Morning (6AM–9AM)"
/** Radio pills (a segmented control) — experience, fitness level, PARQ answers. */
$amSeg = function (string $name, array $opts, ?string $checked, string $labelledBy) {
    $h = '<div class="jc-pills am-seg" role="radiogroup" aria-labelledby="' . jcE($labelledBy) . '">';
    foreach ($opts as $value => $label) {
        $h .= '<label class="jc-pill"><input type="radio" name="' . jcE($name) . '" value="' . jcE($value) . '"'
            . ((string)$value === $checked ? ' checked' : '') . '>' . jcE($label) . '</label>';
    }
    return $h . '</div>';
};

/** Plan <option> text + data for the Reactivate select (no emoji). */
$planOption = function (array $plan, bool $withPc) {
    $metadata = is_string($plan['metadata']) ? json_decode($plan['metadata'], true) : ($plan['metadata'] ?? []);
    $shape    = jcPlanShape(($metadata ?: []) + jcPlanJson($plan['plan_features'] ?? null), $plan['plan_months'] ?? null);   // billing, contract, free months
    $is_promo = $plan['is_promo'] == 1;
    $label = $plan['name'] . ' — ₱' . number_format($plan['amount']) . ' ' . jcPlanPer($shape) . ' · ' . jcPlanTermText($shape)
           . ($shape['premium'] ? ' · personal trainer' : '')
           . ($is_promo ? ' · Special offer' . ($plan['promo_end_date'] ? ' until ' . date('M d, Y', strtotime($plan['promo_end_date'])) : '') : '');
    return '<option value="' . (int)$plan['linked_plan_id'] . '"' . ($withPc ? ' data-pc-id="' . (int)$plan['id'] . '"' : '')
         . ' data-price="' . jcE($plan['amount']) . '" data-duration="' . (int)$shape['months'] . '" data-premium="' . ($shape['premium'] ? '1' : '0') . '"'
         . ' data-term="' . jcE(jcPlanTermText($shape)) . '" data-commit="' . ($shape['contract'] ? (int)$shape['commitment'] : 0) . '"'
         . ' data-sessions="' . (int)$shape['sessions'] . '"' . ($withPc ? ' data-promo="' . ($is_promo ? '1' : '0') . '"' : '') . '>' . jcE($label) . '</option>';
};

// Toolbar filters (server mode: each change reloads the fragment)
$bmFilters = '<select class="jc-select" name="status" aria-label="Status"><option value="">All statuses</option>';
foreach (['Active', 'Pending', 'Inactive', 'Expired', 'Terminated'] as $s) $bmFilters .= '<option' . ($status_filter === $s ? ' selected' : '') . '>' . $s . '</option>';
$bmFilters .= '</select><select class="jc-select" name="plan_id" aria-label="Plan"><option value="">All plans</option>';
foreach ($plans as $plan) $bmFilters .= '<option value="' . (int)$plan['plan_id'] . '"' . ($plan_filter === (int)$plan['plan_id'] ? ' selected' : '') . '>'
                                     . jcE(html_entity_decode((string)$plan['plan_name'], ENT_QUOTES) . (empty($plan['is_active']) ? ' (no longer sold)' : '')) . '</option>';
$bmFilters .= '</select><select class="jc-select" name="trainer" aria-label="Trainer"><option value="">Any trainer status</option>'
    . '<option value="assigned"' . ($trainer_filter === 'assigned' ? ' selected' : '') . '>Has trainer</option>'
    . '<option value="unassigned"' . ($trainer_filter === 'unassigned' ? ' selected' : '') . '>No trainer</option>'
    . '<option value="coverage"' . ($trainer_filter === 'coverage' ? ' selected' : '') . '>Needs a trainer (has PT)</option></select>';
$bmFiltered = $search !== '' || $status_filter !== '' || $plan_filter > 0 || $trainer_filter !== '';
?>
<?php /* Live page (assets/js/jc-ui.js): search, filters, sort, paging and the stat tiles swap the
         data-jc-part sections in place; a save refreshes the same view (reload() below). */ ?>
<div class="jc-page" data-jc-live="ba-members" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Members</h2>
            <p class="jc-page-sub">Registered gym members · <?= jcE(getBranchName($branch_id)) ?></p>
        </div>
        <div class="jc-page-actions">
            <button type="button" class="jc-btn jc-btn--primary" onclick="showAddMemberModal()"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add member</button>
        </div>
    </div>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-users', 'label' => 'Total members', 'value' => number_format((int)$stats['total']), 'variant' => 'neutral', 'sub' => 'All registered members',
                    'href' => 'members.php', 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Active', 'value' => number_format((int)$stats['active']), 'variant' => 'success', 'sub' => 'Currently active memberships',
                    'href' => 'members.php?status=Active', 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Pending', 'value' => number_format((int)$stats['pending']), 'variant' => (int)$stats['pending'] > 0 ? 'warning' : 'neutral', 'sub' => 'Pending approval',
                    'href' => 'approve_members.php', 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-user-plus', 'label' => 'Needs trainer', 'value' => number_format($tba_count), 'variant' => $tba_count > 0 ? 'brand' : 'neutral',
                    'sub' => $tba_count > 0 ? 'Members with PT sessions but no trainer' : 'Every PT member has a trainer',
                    'href' => 'members.php?trainer=coverage', 'attrs' => 'data-jc-nav']) ?>
    </div>

    <div data-jc-part="alert"><?php if ($tba_count > 0 && $trainer_filter !== 'coverage'): ?>
    <div class="jc-alert jc-alert--warning">
        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <div><strong><?= $tba_count ?> active member<?= $tba_count > 1 ? 's' : '' ?> with PT sessions</strong> need<?= $tba_count === 1 ? 's' : '' ?> a trainer.
            Use <strong>Assign trainer</strong> on their row. <a href="members.php?trainer=coverage" data-jc-nav>Show them</a></div>
    </div>
    <?php endif; ?></div>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Members', 'count' => $total_members, 'noun' => 'member', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search name, email or code…', 'filters' => $bmFilters]) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" id="membersTable" style="--jc-table-min: 900px">
                <thead data-jc-part="thead"><tr>
                    <?= jcSortTh('Member', 'member', $p, '', 'style="width:100%"') ?>
                    <?= jcSortTh('Code / Contact', 'code', $p, '', 'data-priority="mid" style="width:184px"') ?>
                    <?= jcSortTh('Plan', 'plan', $p, '', 'style="width:62%"') ?>
                    <th style="width:52%">Trainer</th>
                    <?= jcSortTh('Status', 'status', $p, 'jc-col-status') ?>
                    <?= jcSortTh('Joined', 'joined', $p, 'jc-col-date', 'data-priority="mid"') ?>
                    <th class="jc-col-actions jc-col-actions--4"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody id="membersTableBody" data-jc-part="rows">
                <?php if (!$members):
                    echo jcEmptyRow(7, 'No members found', $bmFiltered ? 'Try a different search or filter.' : 'Use Add member to register the first one.', 'fa-users',
                        $bmFiltered ? '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="members.php" data-jc-nav>Clear filters</a>' : '');
                else: foreach ($members as $member):
                    $has_trainer  = !empty($member['trainer_name']) && trim($member['trainer_name']) !== '';
                    $is_premium   = !empty($member['has_trainer_access']);   // trainer access: PT sessions left, or an old Premium plan
                    $pt_left      = (int)($member['pt_left'] ?? 0);
                    $is_inactive  = in_array($member['membership_status'], ['Terminated', 'Expired', 'Inactive']);
                    // the plan contract / paid-in-full term (includes/plan_pricing.php) — "Month 3 of 6", "until Mar 3"
                    $ctr          = $member['membership_status'] !== 'Pending' ? jcMemberContract($member) : null;
                    $lock         = $ctr && $ctr['locked'] ? ['planId' => (int)$ctr['plan']['plan_id'], 'name' => $ctr['name'], 'rate' => $ctr['rate'],
                                                             'end' => $ctr['end'], 'paid' => (int)$ctr['paid'], 'months' => (int)$ctr['months']] : null;
                    $mName        = ucwords($member['first_name'] . ' ' . $member['last_name']);
                    $mPhoto       = !empty($member['profile_photo']) ? BASE_PATH . '/' . $member['profile_photo'] : '';
                    $jsName       = jcE(json_encode(html_entity_decode($mName, ENT_QUOTES)));
                ?>
                    <tr>
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?php if ($mPhoto): ?><img src="<?= jcE($mPhoto) ?>" alt="" data-initials="<?= jcE(jcInitials($member['first_name'], $member['last_name'])) ?>" onerror="jcAvatarFallback(this)"><?php else: ?><?= jcE(jcInitials($member['first_name'], $member['last_name'])) ?><?php endif; ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE(html_entity_decode($mName, ENT_QUOTES)) ?><?php if (!empty($member['is_migrated']) && empty($member['migration_completed_at'])): ?>
                                <span class="jc-badge jc-badge--warning jc-badge--tiny di-migrated" title="Imported from the gym’s previous records — hasn’t finished first sign-in yet">Migrated</span><?php endif; ?></div><div class="jc-cell-sub jc-truncate" title="<?= jcE($member['email']) ?>"><?= jcE($member['email']) ?></div></div>
                        </div></td>
                        <td data-priority="mid"><div><?= jcE($member['member_code']) ?></div><div class="jc-cell-sub"><?= jcE($member['contact_number'] ?: '—') ?></div></td>
                        <td><?php if ($member['plan_name']): ?>
                            <div class="jc-cell-name jc-truncate" title="<?= jcE(html_entity_decode((string)$member['plan_name'], ENT_QUOTES)) ?>"><?= jcE(html_entity_decode((string)$member['plan_name'], ENT_QUOTES)) ?></div>
                            <div class="jc-cell-sub"><?php if ($ctr && $ctr['kind'] === 'contract' && !$ctr['ended']): ?>Month <?= (int)$ctr['month_no'] ?> of <?= (int)$ctr['months'] ?> · <?= (int)$ctr['paid'] ?> paid<?php
                                elseif ($ctr && $ctr['on_file'] && !$ctr['ended']): ?><?= jcE(jcMoney($member['price'] ?? 0)) ?> · until <?= jcE(jcDate($ctr['end'])) ?><?php
                                else: ?><?= jcE(jcMoney($member['price'] ?? 0)) ?><?php endif; ?></div>
                            <?php else: ?><span class="jc-text-muted">No plan</span><?php endif; ?></td>
                        <td><?php if ($has_trainer): ?><div class="jc-cell-text"><div class="jc-truncate"><?= jcE(ucwords($member['trainer_name'])) ?></div>
                                <div class="jc-cell-sub"><?= $pt_left > 0 ? $pt_left . ' PT session' . ($pt_left === 1 ? '' : 's') . ' left' : ($is_premium ? 'Older plan includes a trainer' : 'No PT sessions left') ?></div></div>
                            <?php elseif ($is_premium && !$is_inactive): ?><span class="jc-badge jc-badge--warning" title="Has personal training but no trainer yet">No trainer yet</span>
                            <?php else: ?><span class="jc-text-muted">—</span><?php endif; ?></td>
                        <?php // a renewal payment waiting (an applicant's payment is part of Approve Members instead)
                              $renewalWaiting = !empty($member['has_pending_pay']) && $member['membership_status'] !== 'Pending'; ?>
                        <td><div class="jc-cell-text"><div><?= jcStatusBadge($member['membership_status']) ?></div><?php if ($renewalWaiting): ?><div class="jc-cell-sub jc-cell-warn" title="A renewal payment is waiting to be verified on Payments">Payment to verify</div><?php endif; ?></div></td>
                        <td data-priority="mid"><?= jcE(jcDate($member['created_at'])) ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View member', 'onclick="openViewMemberModal(' . (int)$member['member_id'] . ')"') ?>
                            <?php if ($member['membership_status'] === 'Pending'): ?>
                            <?= jcIconBtn('fa-check', 'Approve member', 'onclick="confirmApproveMember(' . (int)$member['member_id'] . ')"') ?>
                            <?php endif; ?>
                            <?php if (jcPtReady() && $member['membership_status'] === 'Active' && !empty($member['rfid_tag'])): ?>
                            <?= jcIconBtn('fa-dumbbell', $pt_left > 0 ? 'Add PT sessions' : 'Sell PT package', 'onclick="jcPtSaleOpen({ memberId: ' . (int)$member['member_id'] . ', onDone: reloadMembers })"') ?>
                            <?php endif; ?>
                            <?php if ($is_premium && !$has_trainer && $member['membership_status'] === 'Active'): ?>
                            <?= jcIconBtn('fa-user-plus', 'Assign trainer', 'onclick="openAssignTrainerModal(' . (int)$member['member_id'] . ', ' . $jsName . ')"') ?>
                            <?php elseif ($has_trainer): ?>
                            <?= jcIconBtn('fa-user-plus', 'Reassign trainer', 'onclick="openAssignTrainerModal(' . (int)$member['member_id'] . ', ' . $jsName . ', true)"') ?>
                            <?php endif; ?>
                            <?php if ($renewalWaiting): /* takes the renew / terminate slot until the payment is verified or rejected */ ?>
                            <?= jcIconBtn('fa-receipt', 'Verify payment', 'onclick="loadContent(' . jcE(json_encode('payments.php?' . http_build_query(['status' => 'Pending', 'range' => 'all', 'q' => html_entity_decode((string)$member['member_code'], ENT_QUOTES)]))) . ', \'Payments\')"') ?>
                            <?php elseif ($is_inactive): ?>
                            <?= jcIconBtn('fa-rotate', 'Reactivate / renew','onclick="openReactivateMemberModal(' . (int)$member['member_id'] . ', ' . $jsName . ', ' . (int)($member['membership_plan_id'] ?? 0) . ', ' . jcE(json_encode($lock)) . ')"') ?>
                            <?php else: ?>
                            <?= jcIconBtn('fa-ban', 'Terminate', 'onclick="terminateMember(' . (int)$member['member_id'] . ', ' . $jsName . ')"') ?>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($total_members, $p, 'data-jc-part="footer"') ?>
    </section>
</div>

<?= jcAdjustAssets() ?>
<style>.am-adj { margin: 0 0 var(--jc-space-4); }</style>
<!-- ═══ ADD MEMBER — the online sign-up's 7 steps (+ Review) and its rules; add_member above checks everything again ═══ -->
<div class="modal fade" id="addMemberModal" tabindex="-1" aria-hidden="true" aria-labelledby="addMemberTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="addMemberTitle">Add member</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="addMemberForm" novalidate onsubmit="return false;">
                <?php echo csrf_field(); ?>
                <ul class="jc-tabs am-steps" role="tablist" aria-label="Steps">
                    <?php $amN = 0; foreach ($AM_STEPS as $amKey => $amLabel): $amN++; ?>
                    <li class="jc-tab<?= $amN === 1 ? ' active' : '' ?>" data-step="<?= $amKey ?>" role="tab" tabindex="0" aria-selected="<?= $amN === 1 ? 'true' : 'false' ?>"><span class="am-step-no" aria-hidden="true"><?= $amN ?></span><?= $amLabel ?></li>
                    <?php endforeach; ?>
                </ul>
                <div class="jc-modal-body">
                    <div class="jc-alert-banner jc-alert-banner--error" data-am-banner role="alert" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div></div></div>

                    <!-- 1 · Account (no password: the member sets their own from the emailed link) -->
                    <div class="jc-tab-content active" data-step-panel="account">
                        <div class="jc-section-title">Account</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><label class="jc-label" for="am_fn">First name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="first_name" id="am_fn" maxlength="50" autocomplete="off" placeholder="e.g. Maria"></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_ln">Last name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="last_name" id="am_ln" maxlength="50" autocomplete="off" placeholder="e.g. Santos"></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_email">Email <span class="jc-required">*</span></label><input type="email" class="jc-input" name="email" id="am_email" maxlength="100" autocomplete="off" placeholder="name@example.com">
                                <p class="jc-help">They sign in with this. A link to set their own password is emailed here.</p></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_contact">Mobile number <span class="jc-required">*</span></label><input type="tel" class="jc-input" name="contact_number" id="am_contact" maxlength="11" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX"></div>
                        </div>
                    </div>

                    <!-- 2 · Personal -->
                    <div class="jc-tab-content" data-step-panel="personal">
                        <div class="jc-section-title">About the member</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><label class="jc-label" for="am_dob">Date of birth <span class="jc-required">*</span></label><input type="date" class="jc-input" name="birthdate" id="am_dob" max="<?= date('Y-m-d') ?>">
                                <p class="jc-help" data-am-age>Members must be at least <?= JC_MIN_AGE ?>.</p></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_gender">Gender</label>
                                <select class="jc-input" name="gender" id="am_gender"><option value="">Not given</option><?php foreach ($GENDER_OPTIONS as $g): ?><option value="<?= jcE($g) ?>"><?= jcE($g) ?></option><?php endforeach; ?></select></div>
                            <div class="jc-form-group jc-full-width"><label class="jc-label" for="am_addressRegion">Address <span class="jc-required">*</span></label><?= jcAddressField(['id' => 'am_address', 'class' => 'jc-input']) ?></div>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Body &amp; health</div>
                        <div class="jc-form-grid">
                            <!-- unit switch (includes/body_units.php) — still posts cm / kg -->
                            <div class="jc-form-group"><?= jcBodyUnitField('height', null, ['id' => 'am_height', 'input_class' => 'jc-input', 'label_class' => 'jc-label']) ?></div>
                            <div class="jc-form-group"><?= jcBodyUnitField('weight', null, ['id' => 'am_weight', 'input_class' => 'jc-input', 'label_class' => 'jc-label']) ?></div>
                            <div class="jc-form-group jc-full-width"><label class="jc-label" for="am_health">Health conditions</label><textarea class="jc-input" name="health_conditions" id="am_health" rows="2" placeholder="e.g. Asthma, high blood pressure, back problems — blank if none"></textarea></div>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Emergency contact</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group jc-full-width"><label class="jc-label" for="am_ec_name">Name</label><input type="text" class="jc-input" name="emergency_contact_name" id="am_ec_name" maxlength="100" autocomplete="off" placeholder="Full name"></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_ec_phone">Mobile number <span class="jc-required">*</span></label><input type="tel" class="jc-input" name="emergency_phone" id="am_ec_phone" maxlength="11" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX"></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_ec_rel">Relationship <span class="jc-required">*</span></label>
                                <select class="jc-input" name="emergency_contact_relationship" id="am_ec_rel"><option value="">Select</option><?php foreach ($regOpts['relationship'] as $rel): ?><option value="<?= jcE($rel) ?>"><?= jcE($rel) ?></option><?php endforeach; ?></select></div>
                        </div>
                        <!-- Ages 14–17 only (the server applies the same age rule from the date of birth) -->
                        <div data-am-guardian hidden>
                            <hr class="jc-divider">
                            <div class="jc-section-title">Parent / guardian consent</div>
                            <div class="am-legal">
                                <p><?= jcE($regContent['consent_intro']) ?></p>
                                <ul><?php foreach ($regContent['consent_bullets'] as $b): ?><li><?= jcE($b) ?></li><?php endforeach; ?></ul>
                                <p><?= jcE($regContent['consent_closing']) ?></p>
                            </div>
                            <div class="jc-form-grid">
                                <div class="jc-form-group"><label class="jc-label" for="am_g_name">Guardian's full name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="guardian_name" id="am_g_name" maxlength="150" autocomplete="off"></div>
                                <div class="jc-form-group"><label class="jc-label" for="am_g_phone">Guardian's mobile number <span class="jc-required">*</span></label><input type="tel" class="jc-input" name="guardian_phone" id="am_g_phone" maxlength="11" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX"></div>
                                <div class="jc-form-group jc-full-width"><label class="jc-label" for="am_g_sign">Guardian's signature <span class="jc-required">*</span></label><input type="text" class="jc-input" name="guardian_signature" id="am_g_sign" maxlength="150" autocomplete="off" placeholder="The parent or guardian types their full name">
                                    <p class="jc-help">Must match the guardian's name above.</p></div>
                            </div>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Training preferences</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><span class="jc-label" id="am_exp_label">Experience level</span><?= $amSeg('experience_level', array_combine($regOpts['experience_level'], $regOpts['experience_level']), 'Beginner', 'am_exp_label') ?></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_pref">Preferred workout time</label>
                                <select class="jc-input" name="preferred_time" id="am_pref"><?php foreach ($regOpts['preferred_time'] as $t): ?><option value="<?= jcE($t) ?>"><?= $t === '' ? 'No preference' : jcE($amTimeLabel($t)) ?></option><?php endforeach; ?></select></div>
                        </div>
                    </div>

                    <!-- 3 · Goals -->
                    <div class="jc-tab-content" data-step-panel="goals">
                        <div class="jc-section-title">Fitness goals</div>
                        <div class="jc-form-grid jc-form-grid--1">
                            <div class="jc-form-group"><span class="jc-label" id="am_goal_label">Primary goal</span>
                                <div class="jc-chips am-chips" role="radiogroup" aria-labelledby="am_goal_label">
                                    <?php foreach ($FITNESS_GOALS as $gk => $gl): ?><label class="jc-chip"><input type="radio" name="fitness_goal" value="<?= jcE($gk) ?>"<?= $gk === 'weight_loss' ? ' checked' : '' ?>><?= jcE($gl) ?></label><?php endforeach; ?>
                                    <label class="jc-chip"><input type="radio" name="fitness_goal" value="<?= jcE(JC_GOAL_OTHER) ?>">Others</label>
                                </div></div>
                            <!-- "Others": their own words, required then (registration_rules.php), same as online sign-up -->
                            <div class="jc-form-group" data-am-goal-other hidden><label class="jc-label" for="am_goal_other">Their fitness goal <span class="jc-required">*</span></label><input type="text" class="jc-input" name="fitness_goal_other" id="am_goal_other" maxlength="<?= JC_GOAL_OTHER_MAX ?>" autocomplete="off" placeholder="e.g. Improve stamina for basketball"></div>
                            <div class="jc-form-group"><span class="jc-label" id="am_level_label">Current fitness level</span><?= $amSeg('fitness_level', ['beginner' => 'Beginner', 'intermediate' => 'Intermediate', 'advanced' => 'Advanced'], 'beginner', 'am_level_label') ?></div>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Schedule</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><label class="jc-label" for="am_days">Workout days per week</label>
                                <select class="jc-input" name="workout_days" id="am_days"><?php foreach ($regOpts['workout_days'] as $wd): ?><option value="<?= $wd ?>"<?= $wd === 3 ? ' selected' : '' ?>><?= $wd ?> day<?= $wd > 1 ? 's' : '' ?></option><?php endforeach; ?></select></div>
                            <div class="jc-form-group"><label class="jc-label" for="am_mins">Session duration</label>
                                <select class="jc-input" name="workout_time" id="am_mins"><?php foreach ($regOpts['workout_time'] as $wm): ?><option value="<?= $wm ?>"<?= $wm === 60 ? ' selected' : '' ?>><?= $wm ?> minutes</option><?php endforeach; ?></select></div>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Source</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><label class="jc-label" for="am_src">How did they find us? <span class="jc-required">*</span></label>
                                <select class="jc-input" name="referral_source" id="am_src"><option value="">Select an answer</option><?php foreach (JC_ACQUISITION_SOURCES as $src): ?><option value="<?= jcE($src) ?>"><?= jcE($src) ?></option><?php endforeach; ?></select></div>
                            <div class="jc-form-group" data-am-src-other hidden><label class="jc-label" for="am_src_other">Other — please specify</label><input type="text" class="jc-input" name="referral_source_other" id="am_src_other" maxlength="<?= JC_ACQUISITION_OTHER_MAX ?>" autocomplete="off" placeholder="e.g. Flyer, event, radio (optional)"></div>
                        </div>
                    </div>

                    <!-- 4 · Health declaration (PARQ, contract page 2) — answered by the member -->
                    <div class="jc-tab-content" data-step-panel="health">
                        <p class="jc-detail-note am-handover"><i class="fa-solid fa-user-pen" aria-hidden="true"></i>The member answers these questions.</p>
                        <div class="jc-section-title">Health declaration (PARQ)</div>
                        <p class="am-legal-text"><?= jcE($regContent['parq_intro']) ?></p>
                        <ol class="am-parq">
                            <?php foreach ($regContent['parq_questions'] as $qi => $qText): $qn = $qi + 1; ?>
                            <li class="am-parq-q" data-am-parq="<?= $qn ?>">
                                <span class="am-parq-text" id="am_parq_<?= $qn ?>"><span class="am-parq-no"><?= $qn ?>.</span><?= jcE($qText) ?></span>
                                <?= $amSeg('parq_' . $qn, ['yes' => 'Yes', 'no' => 'No'], null, 'am_parq_' . $qn) ?>
                            </li>
                            <?php endforeach; ?>
                        </ol>
                        <div class="jc-alert jc-alert--warning" data-am-parq-yes hidden><i class="fa-solid fa-user-doctor" aria-hidden="true"></i><div><strong><?= jcE($regContent['parq_yes_notice']) ?></strong><br>They can still register.</div></div>
                        <p class="am-legal-text"><?= jcE($regContent['parq_sample_note']) ?></p>
                        <p class="am-legal-text"><?= jcE($regContent['parq_declaration']) ?> <em>The member signs this with their typed name on the Terms step.</em></p>
                    </div>

                    <!-- 5 · Plan (the branch is the BA's own) -->
                    <div class="jc-tab-content" data-step-panel="plan">
                        <dl class="jc-kv am-branch"><div><dt>Branch</dt><dd><?= jcE(getBranchName($branch_id)) ?></dd></div></dl>
                        <div class="jc-section-title">Membership plan <span class="jc-required">*</span></div>
                        <?php if (!$active_plans2): ?>
                        <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>No membership plan is on offer right now, so members can't be registered. Ask the Project Manager to activate one.</div></div>
                        <?php else: ?>
                        <div class="jc-choices am-plans" role="radiogroup" aria-label="Membership plan">
                            <?php foreach ($active_plans2 as $pl):
                                // billing, contract, free months (includes/plan_pricing.php); trainer_sessions only on old Premium plans
                                $plShape  = jcPlanShape(jcPlanJson($pl['metadata'] ?? null) + jcPlanJson($pl['plan_features'] ?? null), $pl['plan_months']);
                                $plSess   = $plShape['sessions'];
                                $plMonths = $plShape['months'];
                                $plPromo  = (int)$pl['is_promo'] === 1; ?>
                            <label class="jc-choice am-plan">
                                <input type="radio" name="plan_id" value="<?= (int)$pl['linked_plan_id'] ?>" data-name="<?= jcE($pl['name']) ?>" data-price="<?= jcE($pl['plan_price']) ?>"
                                       data-months="<?= $plMonths ?>" data-sessions="<?= $plSess ?>" data-term="<?= jcE(jcPlanTermText($plShape)) ?>" data-per="<?= jcE(jcPlanPer($plShape)) ?>">
                                <span class="jc-choice-icon"><i class="fa-solid <?= $plShape['billing'] === 'monthly' ? 'fa-calendar-days' : 'fa-wallet' ?>" aria-hidden="true"></i></span>
                                <span class="jc-choice-text">
                                    <span class="jc-choice-title"><?= jcE($pl['name']) ?></span>
                                    <span class="am-plan-price"><?= jcE(jcMoney($pl['plan_price'])) ?> <span><?= jcE(jcPlanPer($plShape)) ?></span></span>
                                    <span class="jc-choice-sub"><?= jcE(jcPlanTermText($plShape)) ?><?= $plSess > 0 ? ' · personal trainer' : '' ?><?= $plPromo ? ' · Special offer' . ($pl['promo_end_date'] ? ' until ' . jcE(date('M j', strtotime($pl['promo_end_date']))) : '') : '' ?></span>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- 6 · Terms & Conditions, Risk & Release, privacy, signature — the member reads, ticks and signs -->
                    <div class="jc-tab-content" data-step-panel="terms">
                        <p class="jc-detail-note am-handover"><i class="fa-solid fa-user-pen" aria-hidden="true"></i>The member reads the terms and ticks each item (or Mark all), then types their full name to sign.</p>
                        <?php if ($termsVersion && !empty($termsVersion['items'])): ?>
                        <input type="hidden" name="terms_version_id" value="<?= (int)$termsVersion['version_id'] ?>">
                        <div class="jc-section-title">Terms &amp; Conditions <span class="am-count" data-am-tc-count>0 of <?= count($termsVersion['items']) ?></span></div>
                        <div class="am-legal-box" data-am-tc>
                            <!-- Ticks / clears every item (amTcSync); unnamed, so only the tc_N boxes are posted -->
                            <label class="jc-check am-tc-item"><input type="checkbox" class="form-check-input" data-am-tc-all><span><strong>Mark all</strong> — the member has read all <?= count($termsVersion['items']) ?> terms below</span></label>
                            <?php foreach ($termsVersion['items'] as $tcNo => $tcText): ?>
                            <label class="jc-check am-tc-item"><input type="checkbox" class="form-check-input" name="tc_<?= (int)$tcNo ?>" value="1"><span><strong><?= (int)$tcNo ?>.</strong> <?= jcE($tcText) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>The Terms &amp; Conditions are unavailable, so members can't be registered right now.</div></div>
                        <?php endif; ?>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Risk and Release</div>
                        <div class="am-legal-box am-legal-box--text"><?php foreach ($regContent['risk_paragraphs'] as $rp): ?><p><?= jcE($rp) ?></p><?php endforeach; ?></div>
                        <details class="am-privacy" data-am-privacy-box>
                            <summary>Privacy Policy</summary>
                            <div class="am-legal-box am-legal-box--text"><?= jcPrivacyPolicyHtml() ?></div>
                        </details>
                        <div class="am-checks">
                            <label class="jc-check"><input type="checkbox" class="form-check-input" name="risk_release_accepted" value="1"><span>I have read and agree to the JC Fitness Risk and Release. <span class="jc-required">*</span></span></label>
                            <label class="jc-check"><input type="checkbox" class="form-check-input" name="terms_accepted" value="1"><span>I have read the <button type="button" class="am-link" data-am-privacy>Privacy Policy</button> and consent to JC Fitness collecting and processing my health declaration (PARQ) answers for safety purposes. <span class="jc-required">*</span></span></label>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Signature</div>
                        <div class="jc-form-grid jc-form-grid--1">
                            <div class="jc-form-group"><label class="jc-label" for="am_sign">Member's signature — typed full name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="member_signature" id="am_sign" maxlength="150" autocomplete="off" placeholder="First and last name">
                                <p class="jc-help am-sign-hint" data-am-sign-hint></p></div>
                        </div>
                    </div>

                    <!-- 7 · Payment (staff rules: cards accepted; Paid now must pass the approval check) -->
                    <div class="jc-tab-content" data-step-panel="payment">
                        <div class="am-due">
                            <div class="am-due-text"><span class="am-due-label">Amount due</span><span class="am-due-plan" data-am-due-plan>Choose a plan first</span></div>
                            <strong class="am-due-amount" data-am-due-amount>—</strong>
                        </div>
                        <?php /* The plan + the one-time sign-up fees (as online) ± a discount / extra charge — includes/ui_adjust.php */ ?>
                        <div class="am-adj"><?= jcAdjustFields('amAdj', 'Discount or extra charge', 'membership') ?></div>
                        <input type="hidden" name="payment_status_input" value="Completed">
                        <input type="hidden" name="payment_method" value="">
                        <div class="jc-form-grid">
                            <div class="jc-form-group jc-full-width">
                                <span class="jc-label" id="am_when_label">Payment</span>
                                <div class="jc-pills am-when" role="group" aria-labelledby="am_when_label">
                                    <button type="button" class="jc-pill" data-am-when="Completed" aria-pressed="true"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Paid now</button>
                                    <button type="button" class="jc-pill" data-am-when="Pending" aria-pressed="false"><i class="fa-regular fa-clock" aria-hidden="true"></i>Confirm later</button>
                                </div>
                                <p class="jc-help" data-am-when-help></p>
                            </div>
                            <div class="jc-form-group jc-full-width">
                                <span class="jc-label" id="am_method_label">Payment method <span class="jc-required">*</span></span>
                                <div class="jc-pills am-methods" role="group" aria-labelledby="am_method_label">
                                    <?php foreach (JC_STAFF_PAYMENT_METHODS as $pm): ?>
                                    <button type="button" class="jc-pill" data-am-method="<?= jcE($pm) ?>" aria-pressed="false"><i class="<?= $AM_METHOD_ICONS[$pm] ?? 'fa-solid fa-wallet' ?>" aria-hidden="true"></i><?= jcE($pm) ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="jc-form-group jc-full-width"><label class="jc-label" for="am_ref"><span data-am-ref-label>Reference number</span> <span class="jc-required" data-am-ref-req>*</span></label><input type="text" class="jc-input" name="reference_number" id="am_ref" maxlength="100" autocomplete="off" placeholder="e.g. 1009 223 4471"></div>
                            <div class="jc-form-group jc-full-width">
                                <span class="jc-label" id="am_proof_label">Proof of payment <span class="jc-required" data-am-proof-req>*</span></span>
                                <input type="file" name="proof_of_payment" id="am_proof" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" hidden>
                                <div class="jc-drop am-drop" data-am-drop role="button" tabindex="0" aria-labelledby="am_proof_label" aria-describedby="am_proof_help">
                                    <i class="fa-solid fa-upload" aria-hidden="true"></i>
                                    <div><strong>Click or drag the receipt here</strong></div>
                                    <div class="jc-help" id="am_proof_help">GCash / bank screenshot or PDF, up to 5 MB</div>
                                </div>
                                <div class="jc-file-chip am-proof" data-am-proof-chip hidden>
                                    <span class="jc-file-chip-icon"><img data-am-proof-thumb src="" alt="" hidden><i class="fa-solid fa-file-pdf" data-am-proof-pdf aria-hidden="true" hidden></i></span>
                                    <span class="jc-file-chip-text"><span class="jc-truncate" data-am-proof-name></span><span class="jc-help" data-am-proof-size></span></span>
                                    <button type="button" class="jc-btn jc-btn--icon" data-am-proof-clear aria-label="Remove proof" data-jc-tip="Remove"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                </div>
                            </div>
                            <div class="jc-form-group jc-full-width"><label class="jc-label" for="am_notes">Notes</label><input type="text" class="jc-input" name="payment_notes" id="am_notes" maxlength="255" autocomplete="off" placeholder="Optional"></div>
                            <label class="jc-check jc-full-width" data-am-confirm><input type="checkbox" class="form-check-input" name="payment_confirmed" value="1"><span><strong data-am-confirm-text>I checked this payment in the GCash / bank account.</strong></span></label>
                        </div>
                    </div>

                    <!-- 8 · Review -->
                    <div class="jc-tab-content" data-step-panel="review"><div data-am-review></div></div>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="jc-btn jc-btn--secondary" data-am-back hidden>Back</button>
                    <button type="button" class="jc-btn jc-btn--primary" data-am-next>Next: personal</button>
                    <button type="button" class="jc-btn jc-btn--primary" data-am-submit hidden><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Register member</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- View member: shared partial in the shell (includes/ui_modals/member_view.php), opened by openViewMemberModal(id) -->

<!-- ═══ ASSIGN / REASSIGN TRAINER ═══ -->
<div class="modal fade" id="assignTrainerModal" tabindex="-1" aria-hidden="true" aria-labelledby="assign_modal_title">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="assign_modal_title">Assign trainer</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body">
                <input type="hidden" id="assign_member_id_input">
                <p class="jc-detail-note">Member: <strong id="assign_member_name_display"></strong></p>
                <div id="trainer_list_loading" class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>Loading trainers…</div>
                <div id="trainer_list_container" class="jc-stack" hidden>
                    <div class="jc-section-title">Available trainers</div>
                    <div class="jc-table-wrap jc-table-wrap--scroll">
                        <table class="jc-table" id="trainer_select_table">
                            <thead><tr><th class="jc-col-actions"><span class="jc-sr-only">Select</span></th><th>Trainer</th><th data-priority="low">Specialization</th><th class="jc-num" data-priority="low">Experience</th><th class="jc-num">Active members</th><th class="jc-num" data-priority="low">Upcoming</th></tr></thead>
                            <tbody id="trainer_select_tbody"></tbody>
                        </table>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="assign_reason_input">Reason for assignment</label>
                        <textarea class="jc-input" id="assign_reason_input" rows="2" placeholder="e.g. No trainer available at registration, trainer was full, manual override…">Manually assigned by Club Admin</textarea>
                    </div>
                </div>
                <div id="no_trainers_msg" class="jc-alert jc-alert--danger" hidden>
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <div>No active trainers found in this branch. Please contact the admin.</div>
                </div>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="confirm_assign_btn" onclick="confirmAssignTrainer()" disabled>Confirm assignment</button>
            </div>
        </div>
    </div>
</div>

<!-- ═══ TERMINATE ═══ -->
<div class="modal fade" id="terminateMemberModal" tabindex="-1" aria-hidden="true" aria-labelledby="terminateTitle">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="terminateTitle">Terminate member</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body jc-stack">
                <input type="hidden" id="terminate_member_id">
                <p class="jc-detail-note">Terminate <strong id="terminate_member_name"></strong>? Their membership ends now.</p>
                <div class="jc-form-group">
                    <label class="jc-label" for="terminate_reason">Reason <span class="jc-required">*</span></label>
                    <select class="jc-input" id="terminate_reason">
                        <option value="">Select a reason</option>
                        <option value="payment">Payment Issues</option>
                        <option value="request">Member Request</option>
                        <option value="violation">Contract Violation</option>
                        <option value="medical">Medical Reasons</option>
                        <option value="relocation">Relocation</option>
                        <option value="other">Other</option>
                    </select>
                </div>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--danger" id="terminate_confirm_btn" onclick="confirmTerminateMember()">Terminate</button>
            </div>
        </div>
    </div>
</div>

<!-- ═══ REACTIVATE / RENEW ═══ -->
<div class="modal fade" id="reactivateMemberModal" tabindex="-1" aria-hidden="true" aria-labelledby="reactivate_modal_title">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="reactivate_modal_title">Reactivate membership</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="reactivateMemberForm" enctype="multipart/form-data" onsubmit="submitReactivateMember(event, this)">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="member_id"         id="reactivate_member_id">
                <input type="hidden" name="reactivate_member" value="1">

                <div class="jc-modal-body">
                    <p class="jc-detail-note">Member: <strong id="reactivate_member_name"></strong></p>

                    <div class="jc-section-title">Membership plan</div>
                    <div class="jc-alert jc-alert--info" id="reactivate_contract" hidden></div>
                    <div class="jc-form-grid jc-form-grid--1">
                        <div class="jc-form-group">
                            <label class="jc-label" for="reactivate_plan_id">Plan <span class="jc-required">*</span></label>
                            <select class="jc-input" name="plan_id" id="reactivate_plan_id" required onchange="onReactivatePlanChange()">
                                <option value="">Select a plan</option>
                                <?php // regular plans only — special offers are for new sign-ups (includes/plan_pricing.php)
                                      foreach ($active_plans2 as $plan) if ((int)$plan['is_promo'] !== 1) echo $planOption($plan, false); ?>
                            </select>
                            <p class="jc-help" id="reactivate_plan_help">Pre-selected to the member's previous plan when it's still sold.</p>
                        </div>
                    </div>

                    <div id="reactivate_plan_preview" hidden class="jc-plan-preview">
                        <div class="jc-plan-preview-grid">
                            <div><span class="jc-plan-label">Price</span><span class="jc-plan-value" id="rpp_price">—</span></div>
                            <div><span class="jc-plan-label">Covers</span><span class="jc-plan-value" id="rpp_duration">—</span></div>
                            <div><span class="jc-plan-label">Billing</span><span class="jc-plan-value" id="rpp_type">—</span></div>
                            <div><span class="jc-plan-label">Valid until</span><span class="jc-plan-value" id="rpp_end">—</span></div>
                        </div>
                    </div>

                    <hr class="jc-divider">
                    <div class="jc-section-title">Payment</div>
                    <div class="jc-form-grid">
                        <div class="jc-form-group">
                            <label class="jc-label" for="reactivate_pay_method">Payment method <span class="jc-required">*</span></label>
                            <select class="jc-input" name="payment_method" id="reactivate_pay_method" onchange="onReactivatePayMethodChange()" required>
                                <option value="GCash">GCash</option>
                                <option value="Bank Transfer">Bank Transfer</option>
                                <option value="Credit Card">Credit Card</option>
                                <option value="Debit Card">Debit Card</option>
                            </select>
                        </div>
                        <div class="jc-form-group">
                            <label class="jc-label" for="reactivate_pay_status">Payment status <span class="jc-required">*</span></label>
                            <select class="jc-input" name="payment_status_input" id="reactivate_pay_status" onchange="onReactivatePayStatusChange()" required>
                                <option value="Completed">Completed (paid)</option>
                                <option value="Pending">Pending (unpaid)</option>
                            </select>
                        </div>
                        <div class="jc-form-group" id="reactivate_ref_wrap">
                            <label class="jc-label" id="reactivate_ref_label" for="reactivate_ref_num">Reference number <span class="jc-required">*</span></label>
                            <input type="text" class="jc-input" name="reference_number" id="reactivate_ref_num" placeholder="GCash ref / bank transaction ID">
                        </div>
                        <div class="jc-form-group">
                            <label class="jc-label" for="reactivate_amount_display">Amount due</label>
                            <input type="text" class="jc-input" id="reactivate_amount_display" readonly placeholder="Select a plan first">
                        </div>
                        <div class="jc-form-group jc-full-width"><?= jcAdjustFields('raAdj', 'Discount or extra charge', 'membership') ?></div>
                        <div class="jc-form-group jc-full-width">
                            <label class="jc-label" for="reactivate_proof">Proof of payment</label>
                            <input type="file" class="jc-input" name="proof_of_payment" id="reactivate_proof" accept="image/*,.pdf">
                            <p class="jc-help">JPG, PNG or PDF — max 5 MB</p>
                        </div>
                        <div class="jc-form-group jc-full-width">
                            <label class="jc-label" for="reactivate_notes">Notes</label>
                            <input type="text" class="jc-input" name="payment_notes" id="reactivate_notes" placeholder="Optional notes about this renewal">
                        </div>
                    </div>

                    <div class="jc-alert jc-alert--success" id="reactivate_status_info"></div>

                    <label class="jc-check" id="reactivate_confirm_wrap">
                        <input type="checkbox" name="payment_confirmed" value="1" id="reactivate_confirmed" class="form-check-input">
                        <span><strong>I checked this payment in the GCash/bank account.</strong><br><span class="jc-help">Required to mark it Completed.</span></span>
                    </label>
                </div>

                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="jc-btn jc-btn--primary" id="reactivateSubmitBtn">Reactivate</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if (jcPtReady()) include __DIR__ . '/../includes/ui_modals/pt_sale.php';   // Sell PT package (row action) ?>

<script>
(function () {
'use strict';
if (window._pageInit_members) return;
window._pageInit_members = true;

var esc = jcEsc;
// After a save: the same filtered view, refreshed in place (live page); else a normal load
function reload() {
    if (window.jcLiveRefresh && jcLiveRefresh('ba-members')) return;
    typeof window.loadContent === 'function' ? window.loadContent('members.php', 'Members') : location.reload();
}
function modal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
function peso(v) { return jcFormat.money(v); }

// ══════════════ ADD MEMBER ══════════════
// The online sign-up's 7 steps + Review. These checks are only for speed: add_member
// runs the sign-up rules again (jcValidateRegistration) and names the step to reopen.
var addM = (function (id) {
    // this visit's copy — one left in <body> by an earlier visit is dropped
    var all = document.querySelectorAll('[id="' + id + '"]'), m = null;
    Array.prototype.forEach.call(all, function (x) { if (!m && !x.hasAttribute('data-jc-adopted')) m = x; });
    m = m || all[all.length - 1];
    Array.prototype.forEach.call(all, function (x) { if (x !== m && !x.classList.contains('show')) x.remove(); });
    return m;
})('addMemberModal');
var amForm = addM.querySelector('#addMemberForm');
var AM_STEPS = <?= json_encode(array_keys($AM_STEPS)) ?>, AM_LABELS = <?= json_encode(array_values($AM_STEPS)) ?>;
var AM_MIN_AGE = <?= (int)JC_MIN_AGE ?>, AM_ADULT_AGE = <?= (int)JC_ADULT_AGE ?>;
var AM_CARD = <?= json_encode(JC_CARD_PAYMENT_METHODS) ?>, AM_PROOF_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];
var AM_GOAL_OTHER = <?= json_encode(JC_GOAL_OTHER) ?>, AM_TC = '[data-am-tc] input[name^="tc_"]';   // goal "Others"; the T&C items (not Mark all)
var AM_BRANCH = <?= json_encode(html_entity_decode((string)getBranchName($branch_id), ENT_QUOTES, 'UTF-8')) ?>;
// One-time sign-up fees (charged with the first payment, as online) + a BA's largest discount
var AM_FEES = <?= json_encode(jcPricingReady() ? jcSignupFees() : []) ?>, AM_CAP_PCT = <?= json_encode(jcMaxBaDiscountPct()) ?>;   // a BA's own discount: up to this % of the plan price
var AM_PHONE_RE = /^09\d{9}$/, AM_EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
var amStep = 'account', amDone = {}, amEmail = { value: '', taken: false }, amIssue = { list: [], first: null };

function amF(n) { return amForm.elements[n]; }
function amQ(sel) { return addM.querySelector(sel); }
function amVal(n) { var el = amF(n); return el ? String(el.value == null ? '' : el.value).trim() : ''; }
function amRadio(n) { var r = amForm.querySelector('input[name="' + n + '"]:checked'); return r ? r.value : ''; }
function amNorm(s) { return String(s || '').toLowerCase().replace(/\s+/g, ' ').trim(); }   // = jcNormName() (signature vs name)
function amPanel(s) { return addM.querySelector('[data-step-panel="' + s + '"]'); }
function amMonths(n) { return n + ' month' + (n === 1 ? '' : 's'); }
function amToday() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
function amAge(dob) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dob || '');
    if (!m) return null;
    var t = new Date(), age = t.getFullYear() - +m[1], mo = t.getMonth() + 1;
    if (mo < +m[2] || (mo === +m[2] && t.getDate() < +m[3])) age--;
    return age;
}
function amMinor() { var a = amAge(amVal('birthdate')); return a !== null && a >= AM_MIN_AGE && a < AM_ADULT_AGE; }

/** Inline error under a field (null clears). Returns true when valid. */
function amFieldErr(el, msg) {
    if (!el) return !msg;
    var g = el.closest('.jc-form-group') || el.parentNode;
    var p = g.querySelector('.jc-field-error[data-for="' + el.id + '"]');
    if (!p && msg) {
        p = document.createElement('p'); p.className = 'jc-field-error'; p.setAttribute('data-for', el.id);
        p.innerHTML = '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span></span>';
        var help = Array.prototype.filter.call(g.children, function (c) { return c.classList.contains('jc-help'); })[0];
        g.insertBefore(p, help || null);
    }
    if (p) { p.hidden = !msg; p.querySelector('span').textContent = msg || ''; }
    el.classList.toggle('is-invalid', !!msg);
    if (msg) el.setAttribute('aria-invalid', 'true'); else el.removeAttribute('aria-invalid');
    return !msg;
}
function amBanner(html, keepScroll) {
    var b = amQ('[data-am-banner]');
    b.hidden = !html; b.querySelector('div').innerHTML = html || '';
    if (html && !keepScroll) amQ('.jc-modal-body').scrollTop = 0;
}
// While the banner lists problems, keep it in step with what has been fixed (no scroll jump)
function amRefreshBanner() {
    if (amQ('[data-am-banner]').hidden || amStep === 'review') return;
    amCheck(amStep);
    amBanner(amIssue.list.length ? amErrHtml(amIssue.list) : '', true);
}
function amErrHtml(list) { return list.length === 1 ? esc(list[0]) : '<strong>Please fix the following:</strong><ul>' + list.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>'; }

/** Checks one step: marks its fields and returns how many problems it found. amIssue keeps
 *  the ones without a field of their own (they go in the banner) and the first thing to focus. */
function amCheck(s) {
    var n = 0;
    amIssue = { list: [], first: null };
    function field(el, msg) { if (!amFieldErr(el, msg) && msg) { n++; amIssue.first = amIssue.first || el; } }
    function issue(msg, el) { n++; amIssue.list.push(msg); amIssue.first = amIssue.first || el || null; }
    if (s === 'account') {
        var em = amVal('email').toLowerCase(), ph = amVal('contact_number');
        field(amF('first_name'), amVal('first_name') ? null : "Enter the member's first name.");
        field(amF('last_name'), amVal('last_name') ? null : "Enter the member's last name.");
        field(amF('email'), !em ? 'Enter their email address.' : !AM_EMAIL_RE.test(em) ? 'Enter a valid email address.'
                            : (amEmail.value === em && amEmail.taken) ? 'This email address is already registered.' : null);
        field(amF('contact_number'), !ph ? 'Enter their mobile number.' : !AM_PHONE_RE.test(ph) ? 'Enter an 11-digit mobile number starting with 09.' : null);
    }
    if (s === 'personal') {
        var dob = amVal('birthdate'), age = amAge(dob), ep = amVal('emergency_phone');
        field(amF('birthdate'), !dob ? 'Enter their date of birth.' : (age === null || dob > amToday() || age > 120) ? 'Enter a valid date of birth.'
                                : age < AM_MIN_AGE ? 'JC Fitness does not accept members under ' + AM_MIN_AGE + '.' : null);
        // Address picker (includes/address_field.php): the message sits under it; focus goes to the missing part
        field(amF('address'), window.jcAddress ? (jcAddress.problem(amPanel('personal')) || null) : (amVal('address') ? null : 'Enter their address.'));
        if (amIssue.first === amF('address')) amIssue.first = amQ('[data-jc-addr] .is-invalid') || amIssue.first;
        if (window.jcBodyUnits) n += jcBodyUnits.errors(amPanel('personal')).length;   // shown under the height / weight fields
        field(amF('emergency_phone'), !ep ? "Enter the emergency contact's mobile number." : !AM_PHONE_RE.test(ep) ? 'Enter an 11-digit mobile number starting with 09.' : null);
        field(amF('emergency_contact_relationship'), amVal('emergency_contact_relationship') ? null : 'Choose how they are related to the member.');
        var minor = amMinor(), gn = amVal('guardian_name'), gp = amVal('guardian_phone'), gs = amVal('guardian_signature');
        field(amF('guardian_name'), minor && !gn ? "Enter the parent or guardian's full name." : null);
        field(amF('guardian_phone'), !minor ? null : !gp ? "Enter the guardian's mobile number." : !AM_PHONE_RE.test(gp) ? 'Enter an 11-digit mobile number starting with 09.' : null);
        field(amF('guardian_signature'), !minor ? null : !gs ? 'The parent or guardian types their full name to sign.'
                                         : (gn && amNorm(gs) !== amNorm(gn)) ? "The signature must match the guardian's name." : null);
    }
    if (s === 'goals') {
        field(amF('fitness_goal_other'), amRadio('fitness_goal') === AM_GOAL_OTHER && !amVal('fitness_goal_other') ? 'Type their fitness goal, or choose one of the listed goals.' : null);
        field(amF('referral_source'), amVal('referral_source') ? null : 'Choose how they found JC Fitness.');
    }
    if (s === 'health') {
        var missing = [];
        addM.querySelectorAll('[data-am-parq]').forEach(function (row) {
            var q = row.getAttribute('data-am-parq'), ok = !!amRadio('parq_' + q);
            row.classList.toggle('is-invalid', !ok);
            if (!ok) missing.push(q);
        });
        if (missing.length) issue('Answer Yes or No to question' + (missing.length > 1 ? 's ' : ' ') + missing.join(', ') + '.', addM.querySelector('[data-am-parq].is-invalid input'));
    }
    if (s === 'plan' && !amRadio('plan_id')) issue('Choose a membership plan.', addM.querySelector('input[name="plan_id"]'));
    if (s === 'terms') {
        var boxes = addM.querySelectorAll(AM_TC), open = [];
        if (!boxes.length) issue("The Terms & Conditions are unavailable, so members can't be registered right now.");
        boxes.forEach(function (c) { c.closest('.am-tc-item').classList.toggle('is-invalid', !c.checked); if (!c.checked) open.push(c); });
        if (open.length) issue(open.length === boxes.length ? 'Tick each Terms & Conditions item once the member has read it.'
                                : open.length + ' of the Terms & Conditions ' + (open.length === 1 ? 'is' : 'are') + ' not ticked yet.', open[0]);
        ['risk_release_accepted', 'terms_accepted'].forEach(function (k) {
            var c = amF(k);
            c.closest('.jc-check').classList.toggle('is-invalid', !c.checked);
            if (!c.checked) issue(k === 'risk_release_accepted' ? 'Tick the Risk and Release.' : 'Tick the Privacy Policy consent.', c);
        });
        var sig = amVal('member_signature'), full = (amVal('first_name') + ' ' + amVal('last_name')).trim();
        field(amF('member_signature'), !sig ? 'The member types their full name to sign.'
                                       : amNorm(sig) !== amNorm(full) ? 'The signature must match the name on step 1 (' + full + ').' : null);
    }
    if (s === 'payment') {
        var now = amPayNow(), m = amVal('payment_method'), card = AM_CARD.indexOf(m) > -1;
        if (!m) issue('Choose the payment method.', addM.querySelector('[data-am-method]'));
        field(amF('reference_number'), now && m && !amVal('reference_number') ? (card ? 'Enter the approval code from the card terminal.' : 'Enter the ' + m + ' reference number.') : null);
        if (now && m && !card && !(amF('proof_of_payment').files || [])[0]) issue('Attach the proof of payment for ' + m + '.', amQ('[data-am-drop]'));
        if (now && m && !amF('payment_confirmed').checked) {
            issue(card ? 'Tick "I checked this payment on the card terminal".' : 'Tick "I checked this payment in the GCash / bank account".', amF('payment_confirmed'));
        }
        var adjS = amAdjCtl() ? amAdjCtl().get() : null;   // discount / extra charge: a listed one, or an amount within the limit + its reason
        var adjPickErr = adjS && adjS.kind === 'discount' && adjS.pick !== 'other';
        if (adjS && adjS.error) issue(adjS.error, addM.querySelector(adjPickErr ? '#amAdj [data-adj-pick]' : '#amAdj [data-adj-amt]'));
        else if (adjS && adjS.needsReason) issue('Enter the reason for the ' + (adjS.kind === 'discount' ? 'discount' : 'extra charge') + '.', addM.querySelector('#amAdj [data-adj-why]'));
    }
    return n;
}
/** Shows what amCheck() found: the banner for problems without a field, else scrolls to the first field. */
function amShowIssues() {
    var f = amIssue.first;
    if (amIssue.list.length) { amBanner(amErrHtml(amIssue.list)); if (f && f.focus) f.focus({ preventScroll: true }); return; }
    amBanner('');
    if (f) { if (f.scrollIntoView) f.scrollIntoView({ block: 'center' }); if (f.focus) f.focus({ preventScroll: true }); }
}

// ── Steps ──
function amGo(s) {
    amStep = s;
    var i = AM_STEPS.indexOf(s);
    addM.querySelectorAll('.am-steps .jc-tab').forEach(function (t) {
        var k = t.getAttribute('data-step'), on = k === s;
        t.classList.toggle('active', on);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.classList.toggle('is-done', !on && !!amDone[k]);
    });
    addM.querySelectorAll('[data-step-panel]').forEach(function (p) { p.classList.toggle('active', p.getAttribute('data-step-panel') === s); });
    amQ('[data-am-back]').hidden = i === 0;
    amQ('[data-am-next]').hidden = s === 'review';
    amQ('[data-am-next]').textContent = s === 'payment' ? 'Review' : 'Next: ' + String(AM_LABELS[i + 1] || '').toLowerCase();
    amQ('[data-am-submit]').hidden = s !== 'review';
    if (s === 'terms') amSignSync();
    if (s === 'payment') amPaySync();
    if (s === 'review') amReview();
    amQ('.jc-modal-body').scrollTop = 0;
    // phones: keep the open step's tab in view
    var tab = addM.querySelector('.am-steps .jc-tab.active'), bar = tab && tab.parentNode;
    if (bar && bar.scrollWidth > bar.clientWidth + 1) {
        var b = bar.getBoundingClientRect(), r = tab.getBoundingClientRect();
        bar.scrollLeft += (r.left - b.left) - (b.width - r.width) / 2;
    }
}
function amNext() {
    if (amCheck(amStep)) { amDone[amStep] = false; amShowIssues(); return; }
    amDone[amStep] = true;
    amBanner('');
    amGo(AM_STEPS[AM_STEPS.indexOf(amStep) + 1]);
}
/** Opens step s — going forward checks every step before it first. */
function amJump(s) {
    for (var k = 0; k < AM_STEPS.indexOf(s); k++) {
        if (amCheck(AM_STEPS[k])) { amDone[AM_STEPS[k]] = false; amGo(AM_STEPS[k]); amShowIssues(); return; }
        amDone[AM_STEPS[k]] = true;
    }
    amBanner('');
    amGo(s);
}
amQ('[data-am-next]').addEventListener('click', amNext);
amQ('[data-am-back]').addEventListener('click', function () { amBanner(''); amGo(AM_STEPS[AM_STEPS.indexOf(amStep) - 1]); });
addM.querySelectorAll('.am-steps .jc-tab').forEach(function (t) {
    t.addEventListener('click', function () { amJump(t.getAttribute('data-step')); });
    t.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); amJump(t.getAttribute('data-step')); } });
});

// ── Field behaviour ──
['contact_number', 'emergency_phone', 'guardian_phone'].forEach(function (n) {
    amF(n).addEventListener('input', function () { var v = this.value.replace(/\D/g, '').slice(0, 11); if (v !== this.value) this.value = v; });
});
addM.addEventListener('input', function (e) { var t = e.target; if (t.classList && t.classList.contains('is-invalid')) amFieldErr(t, null); });
addM.addEventListener('change', function (e) {
    var t = e.target, name = t.name || '';
    if (/^parq_\d$/.test(name)) { t.closest('[data-am-parq]').classList.remove('is-invalid'); amParqSync(); }
    else if (/^tc_\d+$/.test(name)) { if (t.checked) t.closest('.am-tc-item').classList.remove('is-invalid'); amTcSync(); }
    else if (t.hasAttribute('data-am-tc-all')) {   // Mark all: tick / clear every item
        addM.querySelectorAll(AM_TC).forEach(function (c) { c.checked = t.checked; if (t.checked) c.closest('.am-tc-item').classList.remove('is-invalid'); });
        amTcSync();
    }
    else if (name === 'fitness_goal') amGoalSync(true);
    else if (name === 'risk_release_accepted' || name === 'terms_accepted') { if (t.checked) t.closest('.jc-check').classList.remove('is-invalid'); }
    else if (name === 'plan_id') amPlanSync();
    else if (t.tagName === 'SELECT' && t.classList.contains('is-invalid')) amFieldErr(t, null);
    amRefreshBanner();
});
// Email: format + already registered? (checked when leaving the field; the save checks again)
amF('email').addEventListener('change', function () {
    var el = this, em = el.value.trim().toLowerCase();
    if (!AM_EMAIL_RE.test(em)) { amFieldErr(el, em ? 'Enter a valid email address.' : null); return; }
    fetch('members.php?ajax=check_email&email=' + encodeURIComponent(em)).then(function (r) { return r.json(); }).then(function (d) {
        if (el.value.trim().toLowerCase() !== em) return;
        amEmail = { value: em, taken: d.valid && !d.available };
        amFieldErr(el, amEmail.taken ? 'This email address is already registered.' : null);
    }).catch(function () {});
});
// Date of birth: age, and the guardian section for 14–17
function amAgeSync() {
    var dob = amVal('birthdate'), age = amAge(dob), minor = amMinor();
    amQ('[data-am-age]').textContent = (age === null || age < 0 || dob > amToday()) ? 'Members must be at least ' + AM_MIN_AGE + '.'
        : age < AM_MIN_AGE ? age + ' years old — under ' + AM_MIN_AGE + ", so they can't join."
        : age + ' years old' + (minor ? ' · a parent or guardian must consent' : '');
    amQ('[data-am-guardian]').hidden = !minor;
}
amF('birthdate').addEventListener('input', amAgeSync);
amF('birthdate').addEventListener('change', amAgeSync);
amF('referral_source').addEventListener('change', function () {
    var other = this.value === 'Other';
    amQ('[data-am-src-other]').hidden = !other;
    if (!other) amF('referral_source_other').value = '';
});
function amParqSync() { amQ('[data-am-parq-yes]').hidden = !addM.querySelector('[data-am-parq] input[value="yes"]:checked'); }
// Primary goal → Others: the "their fitness goal" box
function amGoalSync(focus) {
    var other = amRadio('fitness_goal') === AM_GOAL_OTHER;
    amQ('[data-am-goal-other]').hidden = !other;
    if (!other) amFieldErr(amF('fitness_goal_other'), null);
    else if (focus) amF('fitness_goal_other').focus();
}
// T&C count + "Mark all" (ticked when every item is, a dash when some are)
function amTcSync() {
    var all = addM.querySelectorAll(AM_TC).length, done = addM.querySelectorAll(AM_TC + ':checked').length, c = amQ('[data-am-tc-count]'), m = amQ('[data-am-tc-all]');
    if (c) { c.textContent = done + ' of ' + all; c.classList.toggle('is-complete', all > 0 && done === all); }
    if (m) { m.checked = all > 0 && done === all; m.indeterminate = done > 0 && done < all; }
}
function amSignSync() {
    var full = (amVal('first_name') + ' ' + amVal('last_name')).trim(), sig = amVal('member_signature'), ok = !!sig && amNorm(sig) === amNorm(full);
    var h = amQ('[data-am-sign-hint]');
    h.classList.toggle('is-match', ok);
    h.innerHTML = ok ? '<i class="fa-solid fa-circle-check" aria-hidden="true"></i> Matches the member\'s name.'
                     : 'Must match the name on step 1: <strong>' + esc(full || '—') + '</strong>. It signs the Terms &amp; Conditions, the Risk and Release and the health declaration.';
}
amF('member_signature').addEventListener('input', amSignSync);
amQ('[data-am-privacy]').addEventListener('click', function (e) {
    e.preventDefault();   // a button inside the consent label: show the policy, don't tick the box
    var box = amQ('[data-am-privacy-box]');
    box.open = true;
    box.scrollIntoView({ block: 'nearest' });
});

// ── Plan ──
function amPlan() {
    var r = amForm.querySelector('input[name="plan_id"]:checked');
    return r ? { name: r.getAttribute('data-name'), price: parseFloat(r.getAttribute('data-price')) || 0,
                 months: parseInt(r.getAttribute('data-months'), 10) || 1, sessions: parseInt(r.getAttribute('data-sessions'), 10) || 0,
                 term: r.getAttribute('data-term') || '' } : null;
}
// Amount due = the plan + the one-time fees ± the discount / extra charge (includes/ui_adjust.php);
// the server prices it again (add_member) and refuses anything that doesn't add up
function amAdjCtl() {
    var el = addM.querySelector('#amAdj');
    if (!el || !window.jcAdjust) return null;
    return el._jcAdj || jcAdjust.bind(el, { lines: [], paid: null, capPct: AM_CAP_PCT, for: 'membership', onChange: amDueSync });
}
function amDueSync() {
    var p = amPlan(), ctl = amAdjCtl(), s = ctl ? ctl.get() : null;
    var total = p ? (s && s.expected !== null ? s.expected : p.price + AM_FEES.reduce(function (t, f) { return t + f.amount; }, 0)) : null;
    amQ('[data-am-due-plan]').textContent = p ? p.name + (p.term ? ' · ' + p.term : '') + (AM_FEES.length ? ' + one-time fees' : '') : 'Choose a plan first';
    amQ('[data-am-due-amount]').textContent = total !== null ? jcFormat.money(total) : '—';
}
function amPlanSync() {
    var p = amPlan(), ctl = amAdjCtl();
    if (ctl) {
        var lines = p ? [{ label: p.name, sub: p.term, amount: p.price }] : [];
        AM_FEES.forEach(function (f) { if (p) lines.push({ label: f.name, sub: 'One-time, new members', amount: f.amount, fee: true }); });   // a % discount never comes off the fees
        ctl.set({ lines: lines });
    }
    amDueSync();
}

// ── Payment: paid now / confirm later, method, proof ──
function amPayNow() { return amF('payment_status_input').value !== 'Pending'; }
function amSetWhen(w) {
    amF('payment_status_input').value = w;
    addM.querySelectorAll('[data-am-when]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-am-when') === w ? 'true' : 'false'); });
    amPaySync();
}
function amSetMethod(m) {
    amF('payment_method').value = m;
    addM.querySelectorAll('[data-am-method]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-am-method') === m ? 'true' : 'false'); });
    amPaySync();
}
// cards: the reference is the terminal approval code and the proof is optional
function amPaySync() {
    var now = amPayNow(), card = AM_CARD.indexOf(amVal('payment_method')) > -1;
    amQ('[data-am-when-help]').textContent = now ? 'Active as soon as you register them.' : 'They wait on Approve Members until you confirm the payment there.';
    amQ('[data-am-ref-label]').textContent = card ? 'Approval code' : 'Reference number';
    amF('reference_number').placeholder = card ? 'Code on the terminal slip' : 'e.g. 1009 223 4471';
    amQ('[data-am-ref-req]').hidden = !now;
    amQ('[data-am-proof-req]').hidden = !now || card;
    amQ('#am_proof_help').textContent = card ? 'Optional for cards: a photo of the terminal slip, up to 5 MB' : 'GCash / bank screenshot or PDF, up to 5 MB';
    amQ('[data-am-confirm]').hidden = !now;
    amQ('[data-am-confirm-text]').textContent = card ? 'I checked this payment on the card terminal.' : 'I checked this payment in the GCash / bank account.';
    if (!now) { amF('payment_confirmed').checked = false; amFieldErr(amF('reference_number'), null); }
}
// Proof of payment: picker or drop, JPG / PNG / PDF up to 5 MB (includes/payment_proofs.php checks again)
function amProofSet(file) {
    if (!file) return;
    var bad = AM_PROOF_TYPES.indexOf(file.type) === -1 ? 'Proof of payment must be a JPG, PNG or PDF file.'
            : file.size > 5 * 1024 * 1024 ? 'Proof of payment must be 5 MB or smaller.' : '';
    if (bad) { amProofClear(); amBanner(esc(bad)); return; }
    var input = amF('proof_of_payment');
    if (input.files[0] !== file) { var dt = new DataTransfer(); dt.items.add(file); input.files = dt.files; }   // a dropped file goes into the input too
    var pdf = file.type === 'application/pdf', img = amQ('[data-am-proof-thumb]');
    amQ('[data-am-drop]').hidden = true;
    amQ('[data-am-proof-chip]').hidden = false;
    amQ('[data-am-proof-name]').textContent = file.name;
    amQ('[data-am-proof-size]').textContent = file.size < 1048576 ? Math.max(1, Math.round(file.size / 1024)) + ' KB' : (file.size / 1048576).toFixed(1) + ' MB';
    amQ('[data-am-proof-pdf]').hidden = !pdf;
    img.hidden = pdf;
    if (!pdf) { var rd = new FileReader(); rd.onload = function (e) { img.src = e.target.result; }; rd.readAsDataURL(file); }
    amRefreshBanner();
}
function amProofClear() {
    amF('proof_of_payment').value = '';
    amQ('[data-am-proof-thumb]').removeAttribute('src');
    amQ('[data-am-proof-chip]').hidden = true;
    amQ('[data-am-drop]').hidden = false;
}
amF('proof_of_payment').addEventListener('change', function () { amProofSet(this.files && this.files[0]); });
(function (drop) {
    drop.addEventListener('click', function () { amF('proof_of_payment').click(); });
    drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); amF('proof_of_payment').click(); } });
    ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'dragend', 'drop'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) { var f = e.dataTransfer.files && e.dataTransfer.files[0]; if (f) { amProofSet(f); addM._jcDirty = true; } });
})(amQ('[data-am-drop]'));
addM.addEventListener('click', function (e) {
    var w = e.target.closest('[data-am-when]');
    if (w) { amSetWhen(w.getAttribute('data-am-when')); addM._jcDirty = true; amRefreshBanner(); return; }
    var m = e.target.closest('[data-am-method]');
    if (m) { amSetMethod(m.getAttribute('data-am-method')); addM._jcDirty = true; amRefreshBanner(); return; }
    if (e.target.closest('[data-am-proof-clear]')) { amProofClear(); return; }
    var g = e.target.closest('[data-am-goto]');
    if (g) { amBanner(''); amGo(g.getAttribute('data-am-goto')); }
});

// ── Review ──
function amSection(title, step, fields) {
    return '<section class="jc-detail-section"><h3 class="jc-detail-title">' + esc(title)
         + '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm jc-av-review-edit" data-am-goto="' + step + '">Edit</button></h3>'
         + jcDetail.grid(fields) + '</section>';
}
function amOptText(n) { var el = amF(n); return el && el.value && el.selectedIndex > -1 ? el.options[el.selectedIndex].text : ''; }
function amRadioText(n) { var r = amForm.querySelector('input[name="' + n + '"]:checked'); return r ? r.parentNode.textContent.trim() : ''; }
function amBody() {
    var h = parseFloat(amVal('height')), w = parseFloat(amVal('weight')), out = [];
    if (h > 0) { var inch = Math.round(h / 2.54), ft = Math.floor(inch / 12); out.push(Math.round(h) + ' cm (' + ft + ' ft ' + (inch - ft * 12) + ' in)'); }
    if (w > 0) out.push((Math.round(w * 10) / 10) + ' kg');
    return out.join(' · ');
}
function amReview() {
    var v = amVal, p = amPlan(), now = amPayNow(), m = v('payment_method'), card = AM_CARD.indexOf(m) > -1;
    var age = amAge(v('birthdate')), file = (amF('proof_of_payment').files || [])[0], tcN = addM.querySelectorAll(AM_TC).length;
    var yes = [];
    for (var q = 1; q <= 7; q++) if (amRadio('parq_' + q) === 'yes') yes.push(q);
    var src = v('referral_source') + (v('referral_source') === 'Other' && v('referral_source_other') ? ' — ' + v('referral_source_other') : '');
    amQ('[data-am-review]').innerHTML =
        amSection('Account', 'account', [
            { label: 'Name', value: v('first_name') + ' ' + v('last_name') },
            { label: 'Mobile number', value: v('contact_number') },
            { label: 'Email', value: v('email').toLowerCase(), full: true }
        ]) +
        amSection('Personal', 'personal', [
            { label: 'Date of birth', value: v('birthdate') ? jcFormat.date(v('birthdate')) + ' · ' + age + ' years old' : '' },
            { label: 'Gender', value: v('gender'), empty: 'Not given' },
            { label: 'Address', value: v('address'), full: true, wrap: true },
            { label: 'Height · weight', value: amBody(), empty: 'Not given' },
            { label: 'Health conditions', value: v('health_conditions'), empty: 'None given', wrap: true },
            { label: 'Emergency contact', value: [v('emergency_contact_name'), v('emergency_phone'), v('emergency_contact_relationship')].filter(Boolean).join(' · '), full: true },
            amMinor() ? { label: 'Parent / guardian', value: v('guardian_name') + ' · ' + v('guardian_phone') + ' · signed', full: true } : null,
            { label: 'Experience level', value: amRadioText('experience_level') },
            { label: 'Preferred workout time', value: amOptText('preferred_time'), empty: 'No preference' }
        ]) +
        amSection('Goals', 'goals', [
            { label: 'Primary goal', value: amRadio('fitness_goal') === AM_GOAL_OTHER ? 'Others — ' + v('fitness_goal_other') : amRadioText('fitness_goal'), wrap: true },
            { label: 'Fitness level', value: amRadioText('fitness_level') },
            { label: 'Schedule', value: amOptText('workout_days') + ' a week · ' + amOptText('workout_time') },
            { label: 'Found us through', value: src }
        ]) +
        amSection('Health declaration', 'health', [
            { label: 'PARQ answers', full: true, html: yes.length
                ? '<span class="jc-badge jc-badge--warning">Yes to question' + (yes.length > 1 ? 's ' : ' ') + yes.join(', ') + '</span>&nbsp;<span class="jc-text-muted">Recommend a doctor\'s clearance first.</span>'
                : '<span class="jc-badge jc-badge--success">No to all 7</span>' }
        ]) +
        amSection('Plan', 'plan', [
            { label: 'Branch', value: AM_BRANCH },
            { label: 'Plan', value: p ? p.name + (p.term ? ' · ' + p.term : '') : '' },
            { label: 'Trainer', value: p ? (p.sessions > 0 ? 'Personal trainer, matched automatically' : 'None yet — sell a PT package after registering to add one') : '', full: true }
        ]) +
        amSection('Terms', 'terms', [
            { label: 'Terms & Conditions', value: tcN + ' of ' + tcN + ' ticked' },
            { label: 'Risk and Release · privacy', value: 'Agreed' },
            { label: 'Signed as', value: v('member_signature'), full: true }
        ]) +
        amSection('Payment', 'payment', [
            { label: 'Amount', value: p ? amQ('[data-am-due-amount]').textContent : '' },
            (amAdjCtl() && amAdjCtl().get().adj) ? { label: amAdjCtl().get().adj < 0 ? 'Discount' : 'Extra charge',
                value: jcFormat.money(Math.abs(amAdjCtl().get().adj)) + ' — ' + amAdjCtl().get().reason } : null,
            { label: 'Status', html: now ? '<span class="jc-badge jc-badge--success">Paid now</span>' : '<span class="jc-badge jc-badge--warning">Confirm later</span>' },
            { label: 'Method', value: m },
            { label: card ? 'Approval code' : 'Reference number', value: v('reference_number'), empty: 'Not given yet' },
            { label: 'Proof of payment', value: file ? file.name : '', empty: card ? 'Not needed for cards' : 'Not attached yet', full: true },
            v('payment_notes') ? { label: 'Notes', value: v('payment_notes'), full: true, wrap: true } : null
        ]) +
        '<div class="jc-alert ' + (now ? 'jc-alert--success' : 'jc-alert--warning') + ' am-outcome"><i class="fa-solid ' + (now ? 'fa-circle-check' : 'fa-clock') + '" aria-hidden="true"></i><div>'
        + (now ? '<strong>Active right away</strong> — an RFID access card is issued' + (p && p.sessions > 0 ? ' and a trainer is matched' : '') + '.'
               : '<strong>Waits on Approve Members</strong> — the membership starts when you confirm the payment there.')
        + ' The password setup link and the signed agreement go to <strong>' + esc(v('email').toLowerCase()) + '</strong>.</div></div>';
}

// ── Register ──
amQ('[data-am-submit]').addEventListener('click', function () {
    for (var k = 0; k < AM_STEPS.length - 1; k++) {
        if (amCheck(AM_STEPS[k])) { amDone[AM_STEPS[k]] = false; amGo(AM_STEPS[k]); amShowIssues(); return; }
    }
    var btn = this, fd = new FormData(amForm);
    fd.set('email', amVal('email').toLowerCase());
    fd.append('add_member', '1');
    jcBtnLoading(btn, true);
    fetch('members.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            jcBtnLoading(btn, false);
            if (!d.success) { amServerError(d); return; }
            addM._jcSubmitted = true;
            bootstrap.Modal.getOrCreateInstance(addM).hide();
            amDoneDialog(d);
        })
        .catch(function () { jcBtnLoading(btn, false); amBanner('Network error — please check your connection and try again.'); });
});
// A refusal reopens its step (1–7 = sign-up's steps) and marks the field when there is one
function amServerError(d) {
    var s = d.step >= 1 && d.step <= 7 ? AM_STEPS[d.step - 1] : 'review';
    amDone[s] = false;
    amGo(s);
    var el = d.field ? amForm.querySelector('[name="' + d.field + '"]') : null;
    if (el && /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) && !/^(checkbox|radio|file|hidden)$/.test(el.type)) {
        amBanner('');
        amFieldErr(el, d.message);
        el.focus();
        if (d.field === 'email') amEmail = { value: amVal('email').toLowerCase(), taken: /already/i.test(d.message || '') };
    } else amBanner(esc(d.message || 'Could not register the member.'));
}
function amDoneDialog(d) {
    var notes = [];
    if (d.trainer_note) notes.push(esc(d.trainer_note));
    if (d.parq_flag) notes.push('They answered Yes on the health declaration — recommend a doctor\'s clearance before training.');
    if (d.emailed) notes.push('The password setup link and the signed agreement were emailed to <strong>' + esc(d.email) + '</strong>.');
    var link = d.setup_url ? '<div class="jc-alert jc-alert--warning am-setup-link"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>Email is off, so nothing was sent. Give the member this link to set their password (valid 72 hours):'
             + '<input type="text" class="jc-input" readonly value="' + esc(d.setup_url) + '" onclick="this.select()"></div></div>' : '';
    var fact = function (k, v) { return '<dt>' + k + '</dt><dd>' + esc(v) + '</dd>'; };
    jcAlert({
        title: 'Member registered', variant: 'success',
        html: '<strong>' + esc(d.name) + '</strong> · ' + (d.active ? 'active now' : 'waiting on Approve Members')
            + '<dl class="am-facts">' + fact('Member code', d.code)
            + (d.active ? fact('Access card', d.rfid) + fact('Valid until', d.valid_until) : '')
            + fact('Receipt', d.receipt + ' · ' + jcFormat.money(d.amount) + (d.active ? '' : ' to confirm')) + '</dl>'
            + (notes.length ? '<ul class="jc-list am-done-notes">' + notes.map(function (n) { return '<li>' + n + '</li>'; }).join('') + '</ul>' : '')
            + link
    }).then(reload);
}

// ── Open ──
window.showAddMemberModal = function () {
    if (window.jcBodyUnits) jcBodyUnits.mount(amForm);   // the unit fields redraw on reset
    amForm.reset();
    addM.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); el.removeAttribute('aria-invalid'); });
    addM.querySelectorAll('.jc-field-error[data-for]').forEach(function (p) { p.hidden = true; });
    amEmail = { value: '', taken: false };
    amDone = {};
    amQ('[data-am-src-other]').hidden = true;
    amQ('[data-am-privacy-box]').open = false;
    amProofClear();
    amSetWhen('Completed');   // hidden inputs keep a set value through reset()
    amSetMethod('');
    if (amAdjCtl()) amAdjCtl().reset();   // no discount / extra charge
    amAgeSync(); amParqSync(); amTcSync(); amGoalSync(); amPlanSync(); amSignSync();
    amBanner('');
    amGo('account');
    bootstrap.Modal.getOrCreateInstance(addM).show();
};

// ── Payment helpers (Reactivate) ──
function refLabel(labelId, method) {
    const card = ['Credit Card', 'Debit Card'].includes(method);
    const lbl = document.getElementById(labelId);
    if (lbl) lbl.innerHTML = (card ? 'Terminal approval code' : 'Reference number') + ' <span class="jc-required">*</span>';
}
function statusInfo(infoId, tickId, status, activeText, pendingText) {
    const info = document.getElementById(infoId), tick = document.getElementById(tickId);
    if (tick) tick.hidden = status !== 'Completed';
    if (!info) return;
    const done = status === 'Completed';
    info.className = 'jc-alert ' + (done ? 'jc-alert--success' : 'jc-alert--warning');
    info.innerHTML = '<i class="fa-solid ' + (done ? 'fa-circle-check' : 'fa-circle-info') + '" aria-hidden="true"></i><div>' + (done ? activeText : pendingText) + '</div>';
}

// ── From the View Member modal ────────────────────────────────
window.openAssignFromView = function () {
    if (!window._currentViewMemberId) return;
    bootstrap.Modal.getInstance(document.getElementById('viewMemberModal'))?.hide();
    setTimeout(function () { openAssignTrainerModal(window._currentViewMemberId, window._currentViewMemberName || ''); }, 350);
};

// Approval confirms the payment, so it happens on the Approve Members screen.
window.confirmApproveMember = function (memberId) {
    if (typeof window.loadContent === 'function') window.loadContent('approve_members.php?review=' + encodeURIComponent(memberId), 'Approve Members');
    else location.href = 'dashboard.php';
};

// ── Manual trainer assignment ─────────────────────────────────
var _selectedTrainerId = null;
window.openAssignTrainerModal = function (memberId, memberName, isReassign) {
    _selectedTrainerId = null;
    document.getElementById('assign_member_id_input').value = memberId;
    document.getElementById('assign_member_name_display').textContent = memberName;
    document.getElementById('assign_modal_title').textContent = isReassign ? 'Reassign trainer' : 'Assign trainer';
    document.getElementById('assign_reason_input').value = isReassign ? 'Trainer reassignment requested' : 'Manually assigned by Club Admin';
    document.getElementById('trainer_list_loading').hidden = false;
    document.getElementById('trainer_list_container').hidden = true;
    document.getElementById('no_trainers_msg').hidden = true;
    document.getElementById('confirm_assign_btn').disabled = true;
    document.getElementById('trainer_select_tbody').innerHTML = '';
    modal('assignTrainerModal').show();

    fetch('members.php?ajax=get_trainers')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            document.getElementById('trainer_list_loading').hidden = true;
            if (!data.success || !data.trainers.length) { document.getElementById('no_trainers_msg').hidden = false; return; }
            document.getElementById('trainer_select_tbody').innerHTML = data.trainers.map(function (t) {
                const load = parseInt(t.active_members, 10);
                // At/over the shared cap = danger, 80% of it = warning (TRAINER_MEMBER_CAP_DISPLAY, as assign_trainer.php)
                const v = load >= <?php echo TRAINER_MEMBER_CAP_DISPLAY; ?> ? 'danger' : load >= <?php echo (int)round(TRAINER_MEMBER_CAP_DISPLAY * 0.8); ?> ? 'warning' : 'success';
                return '<tr class="is-clickable" data-id="' + t.trainer_id + '" onclick="selectTrainer(' + t.trainer_id + ', this)">' +
                    '<td class="jc-col-actions"><input type="radio" name="trainer_radio" value="' + t.trainer_id + '" class="form-check-input" aria-label="Select ' + esc(t.trainer_name) + '"></td>' +
                    '<td><span class="jc-cell-name">' + esc(t.trainer_name) + '</span></td>' +
                    '<td data-priority="low"><span class="jc-truncate" title="' + esc(t.specialization || 'General') + '">' + esc(t.specialization || 'General') + '</span></td>' +
                    '<td class="jc-num" data-priority="low">' + (t.years_experience || 0) + ' yr' + (t.years_experience != '1' ? 's' : '') + '</td>' +
                    '<td class="jc-num"><span class="jc-badge jc-badge--' + v + ' jc-badge--nodot">' + load + '</span></td>' +
                    '<td class="jc-num" data-priority="low">' + (t.upcoming_sessions || 0) + '</td></tr>';
            }).join('');
            document.getElementById('trainer_list_container').hidden = false;
        })
        .catch(function () {
            document.getElementById('trainer_list_loading').hidden = true;
            document.getElementById('no_trainers_msg').hidden = false;
        });
};
window.selectTrainer = function (trainerId, row) {
    document.querySelectorAll('#trainer_select_tbody tr').forEach(function (r) { r.classList.remove('is-selected'); });
    row.classList.add('is-selected');
    row.querySelector('input[type="radio"]').checked = true;
    _selectedTrainerId = trainerId;
    document.getElementById('confirm_assign_btn').disabled = false;
};
window.confirmAssignTrainer = function () {
    if (!_selectedTrainerId) { jcToast('Select a trainer first.', 'error'); return; }
    const fd = new FormData();
    fd.append('manual_assign_trainer', '1');
    fd.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
    fd.append('assign_member_id', document.getElementById('assign_member_id_input').value);
    fd.append('assign_trainer_id', _selectedTrainerId);
    fd.append('assign_reason', document.getElementById('assign_reason_input').value.trim() || 'Manual assignment');
    const btn = document.getElementById('confirm_assign_btn');
    jcBtnLoading(btn, true);
    fetch('members.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            modal('assignTrainerModal').hide();
            if (data.success) jcAlert({ title: 'Trainer assigned', html: data.message, variant: 'success' }).then(reload);
            else jcAlert({ title: 'Not assigned', text: data.message, variant: 'warning' });
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
};

// ── Terminate ─────────────────────────────────────────────────
window.terminateMember = function (memberId, memberName) {
    document.getElementById('terminate_member_id').value = memberId;
    document.getElementById('terminate_member_name').textContent = memberName;
    document.getElementById('terminate_reason').value = '';
    modal('terminateMemberModal').show();
};
window.confirmTerminateMember = function () {
    const reason = document.getElementById('terminate_reason').value;
    if (!reason) { jcToast('Select a reason for the termination.', 'error'); return; }
    const btn = document.getElementById('terminate_confirm_btn');
    const fd = new FormData();
    fd.append('terminate_member', '1');
    fd.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
    fd.append('member_id', document.getElementById('terminate_member_id').value);
    fd.append('termination_reason', reason);
    jcBtnLoading(btn, true);
    fetch('members.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            jcBtnLoading(btn, false);
            if (!data.success) { jcToast('Failed to terminate the member.', 'error'); return; }
            document.getElementById('terminateMemberModal')._jcSubmitted = true;
            modal('terminateMemberModal').hide();
            jcToast('Member terminated.', 'success');
            reload();
        })
        .catch(function () { jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
};

// ── Reactivate / renew ────────────────────────────────────────
// lock (optional): the member's monthly contract still running — {planId, name, rate, end, paid, months};
// until it ends every payment is that contract's month at its locked rate (the server checks the same)
var _raLock = null;
function raAdj() {
    var el = document.getElementById('raAdj');
    if (!el || !window.jcAdjust) return null;
    return el._jcAdj || jcAdjust.bind(el, { lines: [], paid: null, capPct: AM_CAP_PCT, for: 'membership', onChange: function (s) {
        var d = document.getElementById('reactivate_amount_display');
        if (d) d.value = s.expected !== null ? peso(s.expected) : '';
    } });
}
window.openReactivateMemberModal = function (memberId, memberName, currentPlanId, lock) {
    _raLock = lock || null;
    document.getElementById('reactivate_member_id').value = memberId;
    document.getElementById('reactivate_member_name').textContent = memberName;
    document.getElementById('reactivate_modal_title').textContent = 'Reactivate membership';
    const form = document.getElementById('reactivateMemberForm');
    if (form) { form.querySelector('[name="proof_of_payment"]').value = ''; form.querySelector('[name="payment_notes"]').value = ''; }
    const planSel = document.getElementById('reactivate_plan_id');
    if (planSel) {
        planSel.value = '';
        const pick = String(_raLock ? _raLock.planId : (currentPlanId || ''));
        if (Array.prototype.some.call(planSel.options, function (o) { return o.value === pick; })) planSel.value = pick;   // the member's plan, when it's still sold
        Array.prototype.forEach.call(planSel.options, function (o) { o.disabled = !!(_raLock && o.value && o.value !== String(_raLock.planId)); });
    }
    const note = document.getElementById('reactivate_contract');
    note.hidden = !_raLock;
    if (_raLock) note.innerHTML = '<i class="fa-solid fa-file-signature" aria-hidden="true"></i><div><strong>' + esc(_raLock.name) + ' — ' + _raLock.paid + ' of ' + _raLock.months + ' months paid</strong><br>'
        + 'The contract runs until ' + esc(jcFormat.date(_raLock.end)) + ', so this payment is its next month at ' + esc(peso(_raLock.rate)) + '.</div>';
    document.getElementById('reactivate_plan_help').textContent = _raLock ? 'Locked to the contract\'s plan until it ends.' : 'Pre-selected to the member\'s previous plan when it\'s still sold.';
    if (raAdj()) raAdj().reset();
    onReactivatePlanChange(); onReactivatePayMethodChange(); onReactivatePayStatusChange();
    modal('reactivateMemberModal').show();
};
window.onReactivatePlanChange = function () {
    const sel = document.getElementById('reactivate_plan_id'), opt = sel.options[sel.selectedIndex];
    const preview = document.getElementById('reactivate_plan_preview'), amtDisp = document.getElementById('reactivate_amount_display');
    if (!opt || !opt.value) { preview.hidden = true; if (amtDisp) amtDisp.value = ''; if (raAdj()) raAdj().set({ lines: [] }); return; }
    // the contract's locked rate while it runs, else the plan's price
    const price = _raLock && String(_raLock.planId) === opt.value ? Number(_raLock.rate) : parseFloat(opt.dataset.price || 0);
    const duration = parseInt(opt.dataset.duration || 0, 10);
    const endDate = new Date(); endDate.setMonth(endDate.getMonth() + duration);   // projected end date
    document.getElementById('rpp_price').textContent    = peso(price);
    document.getElementById('rpp_duration').textContent = duration + ' month' + (duration > 1 ? 's' : '');
    document.getElementById('rpp_type').textContent     = opt.dataset.term || '—';
    document.getElementById('rpp_end').textContent      = jcFormat.date(endDate);
    if (amtDisp) amtDisp.value = peso(price);
    if (raAdj()) raAdj().set({ lines: [{ label: (opt.text.split(' — ')[0] || 'Plan'), sub: opt.dataset.term || '', amount: price }] });
    preview.hidden = false;
};
window.onReactivatePayMethodChange = function () {
    const refIn = document.getElementById('reactivate_ref_num');
    if (refIn) refIn.required = true;
    refLabel('reactivate_ref_label', document.getElementById('reactivate_pay_method')?.value);
};
window.onReactivatePayStatusChange = function () {
    statusInfo('reactivate_status_info', 'reactivate_confirm_wrap', document.getElementById('reactivate_pay_status')?.value,
        'The member is <strong>activated immediately</strong> on submission.',
        'Nothing changes yet — verify the payment on <strong>Payments</strong> once it arrives; that activates and extends the membership.');
};
window.submitReactivateMember = function (event, form) {
    event.preventDefault();
    const planSel = document.getElementById('reactivate_plan_id');
    if (!planSel.value) { jcToast('Choose a membership plan.', 'error'); return; }
    const method = document.getElementById('reactivate_pay_method').value;
    const ref = document.getElementById('reactivate_ref_num')?.value.trim();
    if (!ref) {
        const card = ['Credit Card', 'Debit Card'].includes(method);
        jcToast(card ? 'Enter the card terminal approval code.' : 'Enter a reference number for ' + method + ' payments.', 'error'); return;
    }
    const payStat = document.getElementById('reactivate_pay_status').value;
    if (payStat === 'Completed' && !document.getElementById('reactivate_confirmed').checked) {
        jcToast('Tick "I checked this payment in the GCash/bank account" to mark it Completed.', 'error'); return;
    }
    const adjS = raAdj() ? raAdj().get() : null;   // discount / extra charge (posted as adjustment_amount / _reason)
    if (adjS && adjS.error) { jcToast(adjS.error, 'error'); raAdj().focus(); return; }
    if (adjS && adjS.needsReason) { jcToast('Enter the reason for the ' + (adjS.kind === 'discount' ? 'discount' : 'extra charge') + '.', 'error'); raAdj().focus(); return; }
    jcConfirm({
        title: 'Reactivate this membership?', variant: 'info', icon: 'fa-rotate', confirmText: 'Reactivate',
        html: '<dl class="jc-detail-grid jc-dialog-summary">' +
              '<div class="jc-detail-field jc-detail-field--full"><dt class="jc-detail-label">Member</dt><dd class="jc-detail-value">' + esc(document.getElementById('reactivate_member_name').textContent) + '</dd></div>' +
              '<div class="jc-detail-field jc-detail-field--full"><dt class="jc-detail-label">Plan</dt><dd class="jc-detail-value">' + esc(planSel.options[planSel.selectedIndex]?.text || '—') + '</dd></div>' +
              '<div class="jc-detail-field jc-detail-field--full"><dt class="jc-detail-label">Payment</dt><dd class="jc-detail-value">' + esc(method + ' — ' + payStat + ' · ' + document.getElementById('reactivate_amount_display').value) + '</dd></div>' +
              (adjS && adjS.adj ? '<div class="jc-detail-field jc-detail-field--full"><dt class="jc-detail-label">' + (adjS.adj < 0 ? 'Discount' : 'Extra charge') + '</dt><dd class="jc-detail-value">' + esc(peso(Math.abs(adjS.adj)) + ' — ' + adjS.reason) + '</dd></div>' : '') + '</dl>'
    }).then(function (ok) {
        if (!ok) return;
        const btn = document.getElementById('reactivateSubmitBtn');
        jcBtnLoading(btn, true);
        fetch('members.php', { method: 'POST', body: new FormData(form) })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                jcBtnLoading(btn, false);
                if (!data.success) { jcAlert({ title: 'Not reactivated', text: data.message, variant: 'warning' }); return; }
                document.getElementById('reactivateMemberModal')._jcSubmitted = true;
                modal('reactivateMemberModal').hide();
                jcAlert({ title: 'Membership reactivated', html: data.message, variant: 'success' }).then(reload);
            })
            .catch(function () { jcBtnLoading(btn, false); jcToast('Network error. Please try again.', 'error'); });
    });
};

window.esc = esc;
window.reloadMembers = reload;   // the shared Sell PT package dialog refreshes the list after a sale

// members.php?add=1 (dashboard quick action) opens Add member right away
if (<?= json_encode($openAdd) ?>) setTimeout(function () { window.showAddMemberModal(); }, 60);
})();
</script>
