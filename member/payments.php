<?php
// ============================================
// MY PAYMENTS — membership status, payment history, receipts and online
// (GCash / Bank Transfer) payment submission.
// Rendered as an SPA fragment inside member/dashboard.php (loadContent);
// a direct, non-AJAX visit is sent to that shell instead.
// Deep links (dashboard renewal card, access modal, banner, profile, emails):
//   ?renew=1[&plan=ID]   payment sheet at step 2 on the member's renewal plan (or plan ID)
//   ?plans=1[&plan=ID]   payment sheet at step 1, same pre-pick
//   ?pt=1 / ?upgrade=1   payment sheet on "Personal training" (PT packages; the old
//                        "Upgrade to Premium" buttons on profile, Sessions and Messages)
//   ?retry=PAYMENT_ID    payment sheet at step 2 with that payment's plan or PT package
//   ?receipt=PAYMENT_ID  that payment's receipt drawer
// Every row in Payment history opens its receipt; paid ones also download as a
// PDF (receipt.php, includes/payment_receipt.php).
//
// What a member can buy (includes/plan_pricing.php, renewal_helpers.php, pt_packages.php):
//   - a membership plan on sale: monthly (paid every month while its contract
//     runs) or paid in full. While a monthly contract runs with months unpaid,
//     its next month — at the locked rate — is the only membership payment;
//   - a PT package (sessions with a trainer of their branch) once their
//     membership is active; it starts when the BA verifies the payment;
//   - never a special offer — those are for new sign-ups. An applicant still
//     Pending pays for the plan they signed up with + the one-time fees.
// The server prices every pick again and never trusts the form.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/renewal_helpers.php'; // plans on sale + contracts + membership_gate.php
require_once '../includes/pt_packages.php';     // PT packages: catalog, branch trainers, the member's sessions
require_once '../includes/payment_receipt.php';  // receipt line items + issuer (shared with receipt.php, the PDF)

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
$auth->requireRole(['member']);

$user_id = $session->getUserId();
$db = Database::getInstance();
jcPaymentTermReady(true);   // payments.term_months (older member-chosen lengths) — added here if a DB copy lacks it, outside any transaction

$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

// The old stand-alone shell here had a stale sidebar and injected the
// fragment with innerHTML (so none of its scripts ran). The dashboard shell
// already supports ?page=payments, so a direct visit just goes there. The
// deep-link keys ride along (the "Renew now" button in the reminder emails
// links to payments.php?renew=1) and the shell hands them back to this fragment.
if (!$is_ajax && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $pw_keep = array_intersect_key($_GET, array_flip(['renew', 'plans', 'plan', 'months', 'upgrade', 'pt', 'retry', 'receipt']));
    header('Location: dashboard.php?page=payments' . ($pw_keep ? '&' . http_build_query($pw_keep) : ''));
    exit();
}

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}
function pw_json($v) {
    return is_array($v) ? $v : (json_decode((string)$v, true) ?: []);
}
// An old Premium plan (features.trainer_sessions > 0) — a personal trainer came with it.
function pw_is_premium($features) {
    return (int)(pw_json($features)['trainer_sessions'] ?? 0) > 0;
}
function pw_peso($n) {
    return '₱' . number_format((float)$n, 2);
}
function pw_peso_short($n) {
    $n = (float)$n;
    return '₱' . number_format($n, floor($n) == $n ? 0 : 2);
}
function pw_days_between($from, $to) {
    return (int)floor((strtotime(date('Y-m-d', $to)) - strtotime(date('Y-m-d', $from))) / 86400);
}
function pw_ago($ts) {
    $d = pw_days_between($ts, time());
    if ($d <= 0)  return 'today';
    if ($d === 1) return 'yesterday';
    if ($d < 60)  return $d . ' days ago';
    return floor($d / 30) . ' months ago';
}
// The extension rule approval applies (membershipExtendedEnd): stack onto a
// membership still running on the payment date, otherwise start from it.
function pw_estimated_end($current_end, $months, $paid_on = null) {
    $end = !empty($current_end) ? date('Y-m-d', strtotime($current_end)) : null;
    $on  = $paid_on ? date('Y-m-d', strtotime($paid_on)) : date('Y-m-d');
    return strtotime(membershipExtendedEnd($end, $on, max(1, (int)$months)));
}
// The plan an applicant (status Pending) signed up with — the only thing they can pay
// for until they're approved: its price + the one-time sign-up fees (what approval checks).
function pw_signup_plan(Database $db, array $member): ?array {
    if (empty($member['membership_plan_id'])) return null;
    $p = jcPlanInfo((int)$member['membership_plan_id']);
    if (!$p || (float)$p['amount'] <= 0) return null;
    // A special offer stays theirs only if they signed up while it ran (includes/plan_pricing.php)
    $blocked = jcOfferClaimError((int)$p['plan_id'], date('Y-m-d', strtotime($member['created_at'] ?? 'now')),
                                 'Please ask the front desk to switch you to a regular plan.');
    $fees = jcPricingReady() ? jcSignupFeesTotal() : 0.0;
    return [
        'blocked'  => $blocked,
        'plan_id'  => (int)$p['plan_id'],
        'name'     => $p['name'],
        'price'    => (float)$p['amount'],
        'fees'     => $fees,
        'feesText' => $fees > 0 ? jcSignupFeesText() : '',
        'amount'   => round((float)$p['amount'] + $fees, 2),
        'months'   => (int)$p['months'],
        'term'     => jcPlanTermText($p),
        'premium'  => (bool)$p['premium'],
    ];
}

// ── Member + current plan ─────────────────────────────────────
$member = $db->query("
    SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, u.branch_id AS member_branch_id,
           mp.plan_name AS current_plan_name, mp.features AS current_plan_features,
           mp.duration_months AS current_plan_months
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
    WHERE m.user_id = :user_id
")->bind(':user_id', $user_id)->single();

if (!$member) {
    http_response_code(403);
    exit('Member record not found.');
}

// ============================================
// HANDLE PAYMENT SUBMISSION
// ============================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_payment'])) {
    if (ob_get_level()) ob_clean();
    header('Content-Type: application/json');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'error' => 'Invalid or expired security token. Please refresh the page and try again.']);
        exit();
    }

    // What's being bought: a membership plan, or a PT package with a trainer.
    // Priced below from what's on sale — never from the form.
    $kind             = ($_POST['kind'] ?? '') === 'pt' ? 'pt' : 'plan';
    $plan_id_in       = (int)($_POST['plan_id'] ?? 0);
    $package_id       = (int)($_POST['package_id'] ?? 0);
    $trainer_id       = (int)($_POST['trainer_id'] ?? 0);
    $payment_method   = (string)($_POST['payment_method'] ?? '');
    $reference_number = trim((string)($_POST['reference_number'] ?? ''));
    $notes            = trim((string)($_POST['notes'] ?? ''));

    $proof_path = null;
    $error      = null;
    $buy        = null;   // kind, plan_id, amount, list_price, fee, name (+ package, trainer for PT)

    $pay_access = jcMemberAccess($member);
    if (in_array($pay_access['reason'], ['suspended', 'terminated'], true)) {
        $error = 'Online payments are paused for your account. Please visit the front desk.';
    } elseif ($kind === 'pt') {
        // A PT package: an active member, a package on sale, a trainer of their branch
        $pkg = jcPtPackage($package_id);
        $trainerOk = null;
        foreach (jcPtBranchTrainers((int)$member['member_branch_id']) as $t) if ((int)$t['trainer_id'] === $trainer_id) $trainerOk = $t;
        $waitingPt = jcPtReady() ? $db->query("SELECT 1 FROM member_pt_packages WHERE member_id = :m AND status = 'Pending' LIMIT 1")
                                      ->bind(':m', (int)$member['member_id'])->single() : null;
        if (!jcPtReady()) {
            $error = 'PT packages aren\'t available online right now. Please ask the front desk.';
        } elseif ($member['membership_status'] !== 'Active' || empty($member['rfid_tag']) || $pay_access['state'] === 'locked') {
            $error = 'PT packages are for active members. Renew your membership first, then add personal training.';
        } elseif (!$pkg) {
            $error = 'Choose one of the PT packages on sale.';
        } elseif (!$trainerOk) {
            $error = 'Choose a trainer from your branch.';
        } elseif ($waitingPt) {
            $error = 'You already have a PT package waiting for verification. You can buy another once it\'s verified.';
        } else {
            $buy = ['kind' => 'pt', 'package' => $pkg, 'trainer_id' => $trainer_id, 'trainer' => trim(html_entity_decode((string)$trainerOk['name'], ENT_QUOTES, 'UTF-8')),
                    'amount' => $pkg['price'], 'name' => jcPtLabel($pkg['name'], $pkg['sessions'])];
        }
    } elseif (($member['membership_status'] ?? '') === 'Pending') {
        // An applicant pays for the plan they signed up with (+ the one-time fees) — approval checks that
        $sp = pw_signup_plan($db, $member);
        if (!$sp) {
            $error = 'Your sign-up plan isn\'t available. Please contact the front desk.';
        } elseif ($sp['blocked']) {
            $error = $sp['blocked'];
        } elseif ($plan_id_in !== $sp['plan_id']) {
            $error = 'You can pay for the plan you signed up with. You can change plans once your membership is approved.';
        } else {
            $buy = ['kind' => 'plan', 'plan_id' => $sp['plan_id'], 'amount' => $sp['amount'], 'list_price' => $sp['price'], 'fee' => $sp['fees'], 'name' => $sp['name']];
        }
    } else {
        // A renewal: a running monthly contract's next month at its rate, else any regular plan on sale
        $lock = jcContractLock($member);
        $plan = null;
        foreach (jcRenewalPlans($db, $member) as $p) if ($p['plan_id'] === $plan_id_in && empty($p['offer'])) $plan = $p;
        if ($lock) {
            if ($plan_id_in !== (int)$lock['plan']['plan_id']) $error = jcContractLockError($member, $plan_id_in, 'member');
            else $buy = ['kind' => 'plan', 'plan_id' => (int)$lock['plan']['plan_id'], 'amount' => round($lock['rate'], 2), 'list_price' => round($lock['rate'], 2), 'fee' => 0.0, 'name' => $lock['name']];
        } elseif (!$plan) {
            $error = 'Choose one of the plans on sale.';
        } else {
            $buy = ['kind' => 'plan', 'plan_id' => $plan['plan_id'], 'amount' => $plan['amount'], 'list_price' => $plan['amount'], 'fee' => 0.0, 'name' => $plan['name']];
        }
    }

    // Online payments: GCash / Bank Transfer only (no Cash, no Card) — shared list.
    require_once '../includes/payment_proofs.php';
    if ($error) {
        // the plan error comes first
    } elseif (!in_array($payment_method, JC_ONLINE_PAYMENT_METHODS, true)) {
        $error = "Please select a valid online payment method.";
    } elseif ($reference_number === '') {
        // The Brand Ambassador matches this against the transfer, so it's required.
        $error = "Enter the reference number from your {$payment_method} receipt.";
    } elseif (mb_strlen($reference_number) > 100) {
        $error = "That reference number is too long.";
    } elseif (mb_strlen($notes) > 500) {
        $error = "Notes can be up to 500 characters.";
    } elseif (jcReferenceTaken($payment_method, $reference_number)) {
        // The same transfer submitted twice (double tap, or a re-used receipt) — same rule as approval
        $error = "This reference number has already been submitted. Check your payment history, or contact the front desk if this is a new payment.";
    } elseif ((float)$buy['amount'] <= 0) {
        $error = "Invalid amount.";
    }

    // Handle file upload (optional) — shared helper: JPG/PNG/PDF by real type, 5 MB, storage/proofs/
    if (!$error && isset($_FILES['proof_of_payment']) && ($_FILES['proof_of_payment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $stored = jcStorePaymentProof($_FILES['proof_of_payment']);
        if ($stored['success']) $proof_path = $stored['path'];
        else $error = $stored['message'];
    }

    if (!$error) {
        $amount = round((float)$buy['amount'], 2);
        try {
            $db->beginTransaction();
            if ($buy['kind'] === 'pt') {
                // the payment (category PT Package) + the member's package, Pending until a BA verifies it
                $sale = jcPtCreatePurchase([
                    'member_id' => (int)$member['member_id'], 'package' => $buy['package'], 'trainer_id' => $buy['trainer_id'],
                    'method' => $payment_method, 'reference' => $reference_number, 'proof' => $proof_path, 'status' => 'Pending',
                    'adjustment' => ['amount' => 0], 'user_id' => (int)$user_id, 'notes' => $notes !== '' ? $notes : 'Bought online with ' . $buy['trainer'] . '.',
                ]);
                $payment_id = $sale['payment_id']; $receipt = $sale['receipt'];
            } else {
                // receipt_number is UNIQUE — a random collision used to fail the whole submission
                $receipt = jcPtNewReceipt();
                $withCols = jcPricingReady();   // list_price (the price it was sold at) + fee_amount
                $db->query("INSERT INTO payments
                            (member_id, receipt_number, amount, " . ($withCols ? 'list_price, fee_amount, ' : '') . "payment_date, payment_method,
                             payment_status, proof_of_payment, plan_id, reference_number, notes, processed_by)
                            VALUES
                            (:member_id, :receipt, :amount, " . ($withCols ? ':lp, :fee, ' : '') . "CURDATE(), :method,
                             'Pending', :proof, :plan_id, :ref, :notes, :user_id)")
                   ->bind(':member_id', $member['member_id'])
                   ->bind(':receipt',   $receipt)
                   ->bind(':amount',    $amount)
                   ->bind(':method',    $payment_method)
                   ->bind(':proof',     $proof_path)
                   ->bind(':plan_id',   (int)$buy['plan_id'])   // membership_plans FK ✓
                   ->bind(':ref',       $reference_number)
                   ->bind(':notes',     $notes)
                   ->bind(':user_id',   $user_id);
                if ($withCols) $db->bind(':lp', (float)$buy['list_price'])->bind(':fee', (float)$buy['fee']);
                $db->execute();
                $payment_id = (int)$db->lastInsertId();
            }

            // ── Every online payment stays Pending until a Brand Ambassador verifies it ──
            // Tell the BAs of the member's branch (else every active BA).
            $member_name = trim($member['first_name'] . ' ' . $member['last_name']);
            $ba_users = $db->query("
                SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id
                WHERE r.role_name = 'brand_ambassador' AND u.is_active = 1
                  AND u.branch_id = (SELECT branch_id FROM users WHERE user_id = :uid LIMIT 1)
            ")->bind(':uid', $user_id)->resultSet();
            if (empty($ba_users)) {
                $ba_users = $db->query("SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id
                                        WHERE r.role_name = 'brand_ambassador' AND u.is_active = 1")->resultSet();
            }
            $what = $buy['kind'] === 'pt' ? $buy['name'] . ' with ' . $buy['trainer'] : $buy['name'];
            foreach ($ba_users as $ba) {
                $db->query("
                    INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                    VALUES (:ba_uid, 'In-App', 'Payment Approval Required',
                            CONCAT(:member_name, ' submitted a payment of ₱', :amount, ' for ', :plan, ' via ', :method,
                                   '. Receipt: ', :receipt, '. Please review and approve or reject.'),
                            'payment', :payment_id, 'Pending', NOW())
                ")->bind(':ba_uid', $ba['user_id'])->bind(':member_name', $member_name)->bind(':plan', $what)
                  ->bind(':amount', number_format($amount, 2))->bind(':method', $payment_method)->bind(':receipt', $receipt)
                  ->bind(':payment_id', $payment_id)->execute();
            }
            // and the member: under review
            $db->query("
                INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                VALUES (:user_id, 'In-App', 'Payment Under Review',
                        CONCAT('Your payment of ₱', :amount, ' for ', :plan, ' (Receipt: ', :receipt,
                               ') has been received and is awaiting approval by your Club Admin.'),
                        'payment', :payment_id, 'Pending', NOW())
            ")->bind(':user_id', $user_id)->bind(':plan', $what)->bind(':amount', number_format($amount, 2))
              ->bind(':receipt', $receipt)->bind(':payment_id', $payment_id)->execute();

            $db->commit();
            echo json_encode([
                'success' => true,
                'kind'    => $buy['kind'],
                'receipt' => $receipt,
                'amount'  => $amount,
                'plan'    => $what,
                'message' => "Payment submitted! Reference: {$receipt}. Your Club Admin will review it shortly.",
            ]);
            exit();
        } catch (Exception $e) {
            $db->rollback();
            if ($proof_path) jcDeletePaymentProof($proof_path);   // nothing saved — don't orphan the file
            error_log("Payment error: " . $e->getMessage());
            echo json_encode(['success' => false, 'error' => 'Something went wrong while saving your payment. Please try again.']);
            exit();
        }
    } else {
        echo json_encode(['success' => false, 'error' => $error ?: "Please select a plan."]);
        exit();
    }
}

// ── Payments ──────────────────────────────────────────────────
// Plan name comes from membership_plans; the payment_configurations name is
// only a fallback, read through a subquery so a plan with two configs
// can't duplicate a payment row. A PT package payment carries its package
// and trainer (jcPtPayCols()).
$payments = $db->query("
    SELECT p.*,
           COALESCE(mp.plan_name,
                    (SELECT pc.name FROM payment_configurations pc
                      WHERE pc.linked_plan_id = p.plan_id
                      ORDER BY pc.display_order LIMIT 1),
                    '—') AS plan_name,
           mp.features        AS plan_features,
           mp.duration_months AS plan_months,
           TRIM(CONCAT_WS(' ', vu.first_name, vu.last_name)) AS verifier_name,
           TRIM(CONCAT_WS(' ', pu.first_name, pu.last_name)) AS recorder_name
           " . jcPtPayCols() . (jcPricingReady() ? ', mpp.package_id AS pt_catalog_id' : ', NULL AS pt_catalog_id') . "
    FROM payments p" . jcPtPayJoin() . "
    LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
    LEFT JOIN users vu ON vu.user_id = p.verified_by
    LEFT JOIN users pu ON pu.user_id = p.processed_by AND p.processed_by <> :uid
    WHERE p.member_id = :member_id
    ORDER BY p.payment_date DESC, p.created_at DESC, p.payment_id DESC
")->bind(':uid', $user_id)->bind(':member_id', $member['member_id'])->resultSet();

// ── Gym contact (receipts + "taking long?" hint) ──────────────
$gym = ['company_name' => 'JC Fitness', 'company_phone' => '', 'company_address' => ''];
try {
    foreach ($db->query("SELECT setting_key, setting_value FROM settings
                         WHERE setting_key IN ('company_name', 'company_phone', 'company_address')")->resultSet() as $s) {
        if (trim((string)$s['setting_value']) !== '') $gym[$s['setting_key']] = $s['setting_value'];
    }
} catch (Exception $e) { /* defaults are fine */ }

// ── Membership state: the dashboard's rules (membership_gate.php), so the
//    last paid day still counts and the grace period keeps access ──
$access     = jcMemberAccess($member);
$ms_status  = $member['membership_status'] ?: 'Pending';
$ms_start   = $member['membership_start_date'] ?: null;
$ms_end     = $member['membership_end_date'] ?: null;
$days_left  = $access['days_left']; // 0 = last paid day; null once ended
$is_premium = pw_is_premium($member['current_plan_features'] ?? '');   // an old Premium plan
$plan_name  = $member['current_plan_name'] ?: 'No plan yet';
$pw_plan    = $member['membership_plan_id'] ? jcPlanInfo((int)$member['membership_plan_id']) : null;
$pw_ctr     = $ms_status !== 'Pending' ? jcMemberContract($member) : null;   // contract / paid-in-full term
$pw_ptsum   = jcMemberPtSummary((int)$member['member_id']);                   // PT sessions left, trainer
$pw_access  = jcMemberTrainerAccess((int)$member['member_id']);

if (in_array($access['reason'], ['suspended', 'terminated'], true)) {
    $ms_state = 'blocked';
} elseif ($access['reason'] === 'pending') {
    $ms_state = 'pending';
} elseif ($access['state'] === 'locked') {
    $ms_state = 'expired';
} elseif ($access['state'] === 'grace') {
    $ms_state = 'grace';
} elseif ($access['state'] === 'expiring') {
    $ms_state = 'expiring';
} else {
    $ms_state = 'active';
}
$ms_pill = [
    'active'   => ['success', 'Active'],
    'expiring' => ['warning', $days_left === 0 ? 'Ends today' : 'Expiring soon'],
    'grace'    => ['danger', 'Grace period'],
    'expired'  => ['danger', $ms_status === 'Active' ? 'Expired' : $ms_status],
    'pending'  => ['info', 'Pending'],
    'blocked'  => ['danger', $ms_status],
][$ms_state];

$ms_meter = 0;
if (in_array($ms_state, ['active', 'expiring'], true) && $ms_start && $ms_end && $days_left !== null) {
    $total_days = max(1, pw_days_between(strtotime($ms_start), strtotime($ms_end)));
    $ms_meter   = max(0, min(100, round($days_left / $total_days * 100)));
}

// ── What the sheet sells (renewal_helpers.php — the same prices the dashboard
//    quotes; the submit handler prices the pick again) ───────────────────────
// Applicants (Pending) pay for the plan they signed up with (+ one-time fees).
// Everyone else: the plans on sale as cards — or, while a monthly contract runs
// with months unpaid, just that contract's next month at its locked rate.
$pw_signup = $ms_state === 'pending' ? pw_signup_plan($db, $member) : null;
$pw_plans  = jcRenewalPlans($db, $member);
$pw_renew  = $ms_state !== 'pending' ? jcRenewalFor($member, $pw_plans) : ['option' => null, 'swapped' => false, 'better' => null, 'locked' => null];
$pw_lock   = $pw_renew['locked'];
$pw_cards  = [];   // plan_id => what a plan card shows (and the bill)
if ($ms_state !== 'pending') {
    $card = fn(array $p, array $o, string $badge) => [
        'id' => (int)$o['plan_id'], 'name' => $o['name'], 'amount' => $o['amount'], 'term' => $o['term'],
        'per' => jcPlanPer($p), 'months' => (int)$o['months'], 'perMonth' => $o['per_month'], 'save' => (float)($p['save'] ?? 0),
        'contract' => !empty($p['contract']), 'commit' => (int)($p['commitment'] ?? 1), 'bonus' => (int)($p['bonus'] ?? 0),
        'current' => (int)$o['plan_id'] === (int)($member['membership_plan_id'] ?? 0), 'badge' => $badge,
        'end' => date('M j, Y', strtotime($o['end'])),
    ];
    if ($pw_lock) {
        $o = $pw_renew['option'];
        $pw_cards[$o['plan_id']] = $card($pw_lock['plan'], $o, 'Your contract');
    } else {
        foreach ($pw_plans as $p) {
            if (!empty($p['offer'])) continue;
            $pw_cards[$p['plan_id']] = $card($p, jcRenewalPlanOption($p, $ms_end), $p['billing'] === 'monthly' ? 'Monthly' : 'Paid in full');
        }
    }
}
$pw_default = $pw_renew['option']['plan_id'] ?? (array_key_first($pw_cards) ?: null);   // what "Renew" pre-picks

// PT packages: what's on sale, the branch's trainers, and whether this member can buy now
$pw_pt_can = jcPtReady() && $member['membership_status'] === 'Active' && !empty($member['rfid_tag']) && $access['state'] !== 'locked';
$pw_pt = [
    'packages' => jcPtReady() ? jcPtPackagesOnSale() : [],
    'trainers' => $pw_pt_can ? array_map(fn($t) => ['id' => (int)$t['trainer_id'], 'name' => html_entity_decode((string)$t['name'], ENT_QUOTES, 'UTF-8'),
                                                     'spec' => html_entity_decode((string)$t['specialization'], ENT_QUOTES, 'UTF-8'),
                                                     'years' => $t['years'] !== null ? (int)$t['years'] : null, 'leave' => (bool)$t['on_leave']],
                                          jcPtBranchTrainers((int)$member['member_branch_id'])) : [],
    'trainer'  => $pw_ptsum['trainer_id'] ?: ((int)($member['primary_trainer_id'] ?? 0) ?: null),   // pre-picked: their trainer
    'left'     => $pw_ptsum['left'],
    'pending'  => count($pw_ptsum['pending']) > 0,
    'can'      => $pw_pt_can && count($pw_ptsum['pending']) === 0,
    'why'      => !jcPtReady() ? 'PT packages aren\'t available online yet.'
                : (!$pw_pt_can ? 'PT packages are for active members — renew your membership first.'
                : (count($pw_ptsum['pending']) ? 'Your PT package payment is being verified. You can buy another once it\'s done.' : '')),
];

// ── Rows, groups, totals ──────────────────────────────────────
$PW_STATUS = [
    'Completed' => ['label' => 'Paid',         'tone' => 'green',  'icon' => 'fa-check'],
    'Pending'   => ['label' => 'Under review', 'tone' => 'amber',  'icon' => 'fa-hourglass-half'],
    'Failed'    => ['label' => 'Rejected',     'tone' => 'red',    'icon' => 'fa-xmark'],
    'Refunded'  => ['label' => 'Refunded',     'tone' => 'blue',   'icon' => 'fa-rotate-left'],
    'Partial'   => ['label' => 'Partial',      'tone' => 'purple', 'icon' => 'fa-circle-half-stroke'],
];
$PW_METHOD = [
    'GCash'         => ['icon' => 'fa-mobile-screen-button', 'key' => 'gcash'],
    'Bank Transfer' => ['icon' => 'fa-building-columns',     'key' => 'bank'],
    'Cash'          => ['icon' => 'fa-money-bill-wave',      'key' => 'cash'],
    'Credit Card'   => ['icon' => 'fa-credit-card',          'key' => 'card'],
    'Debit Card'    => ['icon' => 'fa-credit-card',          'key' => 'card'],
];
// Colour follows the method, never its rank (dataviz categorical slots 1-4).
$pw_split = [
    'gcash' => ['label' => 'GCash',         'n' => 0, 'slot' => 1],
    'bank'  => ['label' => 'Bank transfer', 'n' => 0, 'slot' => 2],
    'cash'  => ['label' => 'Cash',          'n' => 0, 'slot' => 3],
    'card'  => ['label' => 'Card',          'n' => 0, 'slot' => 4],
];
$pw_months = [];
for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime(date('Y-m-01') . " -{$i} months");
    $pw_months[date('Y-m', $ts)] = ['short' => date('M', $ts), 'full' => date('F Y', $ts), 'total' => 0.0, 'count' => 0];
}

$pw_rows   = [];
$pw_groups = [];
$pw_counts = ['all' => 0, 'Completed' => 0, 'Pending' => 0, 'Failed' => 0, 'Refunded' => 0, 'Partial' => 0];
$total_paid = 0; $paid_this_year = 0; $pending_amount = 0;
$pending = []; $last_paid = null;

foreach ($payments as $p) {
    $st   = isset($PW_STATUS[$p['payment_status']]) ? $p['payment_status'] : 'Pending';
    $meta = $PW_STATUS[$st];
    $mth  = $PW_METHOD[$p['payment_method']] ?? ['icon' => 'fa-wallet', 'key' => 'card'];
    $ts   = strtotime($p['payment_date']);
    $amt  = (float)$p['amount'];

    // brand_ambassador/payments.php appends "\nRejected: <reason>" to notes (stored encoded by sanitize()).
    $notes  = jcReceiptText($p['notes'] ?? '');
    $reason = '';
    if ($st === 'Failed' && ($pos = strrpos($notes, 'Rejected:')) !== false) {
        $reason = trim(substr($notes, $pos + 9));
        $notes  = trim(substr($notes, 0, $pos));
    }

    $proof = '';
    $proof_is_image = false;
    if (!empty($p['proof_of_payment'])) {
        // served through ../payment_proof.php (own payments only), never a direct file URL
        $proof = '../payment_proof.php?payment_id=' . (int)$p['payment_id'];
        $proof_is_image = in_array(strtolower(pathinfo($p['proof_of_payment'], PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif'], true);
    }

    $isPt    = ($p['payment_category'] ?? '') === 'PT Package';
    $premium = !$isPt && pw_is_premium($p['plan_features'] ?? '');
    $months  = max(1, (int)(($p['term_months'] ?? null) ?: ($p['plan_months'] ?: 1)));
    // "Premium · 5 months" when the member chose a length other than the plan's own; a PT package's sessions + trainer
    [$plan, $plan_sub] = jcReceiptLineFor($p, $premium, $months);   // a PT package, an other sale (imported), or the plan
    // Receipt line items: the plan, + sign-up fees, + a staff discount / extra charge (= amount)
    $bill    = jcReceiptLines($p, $plan, $plan_sub);
    $row = [
        'id'         => (int)$p['payment_id'],
        'receipt'    => $p['receipt_number'],
        'amount'     => $amt,
        'amountFmt'  => pw_peso($amt),
        'status'     => $st,
        'label'      => $meta['label'],
        'tone'       => $meta['tone'],
        'icon'       => $meta['icon'],
        'plan'       => $plan,
        'planId'     => (int)$p['plan_id'],
        'pt'         => $isPt,
        'ptPackage'  => $isPt ? (int)($p['pt_catalog_id'] ?? 0) : 0,
        'ptTrainer'  => $isPt ? (int)($p['pt_trainer_id'] ?? 0) : 0,
        'months'     => $months,
        'premium'    => $premium,
        'method'     => $p['payment_method'],
        'methodIcon' => $mth['icon'],
        'date'       => date('M j, Y', $ts),
        'dateShort'  => date('M j', $ts),
        'ref'        => jcReceiptText($p['reference_number'] ?? ''),
        'notes'      => $notes,
        'reason'     => $reason,
        'created'    => $p['created_at'] ? date('M j, Y · g:i A', strtotime($p['created_at'])) : '',
        'verified'   => $p['verified_at'] ? date('M j, Y · g:i A', strtotime($p['verified_at'])) : '',
        'verifier'   => jcReceiptText($p['verifier_name'] ?? ''),
        'recorder'   => jcReceiptText($p['recorder_name'] ?? ''),
        'proof'      => $proof,
        'proofImage' => $proof_is_image,
        'lines'      => array_map(fn($l) => ['label' => $l['label'], 'sub' => $l['sub'], 'amount' => jcReceiptPeso($l['amount']), 'minus' => $l['amount'] < 0], $bill['lines']),
        'pdf'        => jcReceiptHasPdf($st),   // receipt.php serves paid / refunded / partial ones
    ];
    $search = strtolower(implode(' ', [
        $row['receipt'], $row['plan'], $row['method'], $row['ref'], $row['label'],
        number_format($amt, 2), number_format($amt, 2, '.', ''), $row['date'],
    ]));
    $pw_rows[$row['id']] = $row;

    $gk = date('Y-m', $ts);
    if (!isset($pw_groups[$gk])) $pw_groups[$gk] = ['label' => date('F Y', $ts), 'paid' => 0.0, 'rows' => []];
    $pw_groups[$gk]['rows'][] = $row + ['search' => $search];

    $pw_counts['all']++;
    $pw_counts[$st]++;

    if ($st === 'Completed') {
        $total_paid += $amt;
        $pw_groups[$gk]['paid'] += $amt;
        if (date('Y', $ts) === date('Y')) $paid_this_year += $amt;
        if (isset($pw_months[$gk])) { $pw_months[$gk]['total'] += $amt; $pw_months[$gk]['count']++; }
        $pw_split[$mth['key']]['n']++;
        if (!$last_paid) $last_paid = $row + ['ts' => $ts];
    } elseif ($st === 'Pending') {
        $pending_amount += $amt;
        $pending[] = $row + ['submitted_ts' => strtotime($p['created_at'] ?: $p['payment_date']), 'paid_on' => $p['payment_date']];
    }
}

$latest      = $payments ? $pw_rows[(int)$payments[0]['payment_id']] : null;
$side        = $pending ? 'pending' : (($latest && $latest['status'] === 'Failed') ? 'rejected' : 'settled');
$month_max   = max(1, max(array_column($pw_months, 'total')));
$split_total = array_sum(array_column($pw_split, 'n'));

// Deep link (see the header comment). Paying is closed to blocked members.
$pw_open = null;
if ($ms_state !== 'blocked') {
    $pw_lp = fn() => isset($pw_cards[(int)($_GET['plan'] ?? 0)]) ? (int)$_GET['plan'] : $pw_default;
    if (isset($_GET['retry']))                          $pw_open = ['act' => 'retry', 'id' => (int)$_GET['retry']];
    elseif (isset($_GET['upgrade']) || isset($_GET['pt'])) $pw_open = ['act' => 'pt'];
    elseif (isset($_GET['plans']))                      $pw_open = ['act' => 'plans', 'plan' => $pw_lp()];
    elseif (isset($_GET['renew']))                      $pw_open = ['act' => 'renew', 'plan' => $pw_lp()];
}
if (!$pw_open && isset($_GET['receipt'])) $pw_open = ['act' => 'receipt', 'id' => (int)$_GET['receipt']];

$pw_json = json_encode([
    'rows'   => (object)$pw_rows,
    'issuer' => jcReceiptIssuer((int)$user_id),   // the receipt's letterhead: the member's branch
    'member' => [
        'name'  => jcReceiptText($member['first_name'] . ' ' . $member['last_name']),
        'code'  => jcReceiptText($member['member_code'] ?? ''),
        'email' => jcReceiptText($member['email'] ?? ''),
    ],
    // plan_id => {name, amount, term, per, months, perMonth, save, contract, commit, bonus, current, badge, end}
    'plans'  => (object)$pw_cards,
    'order'  => array_keys($pw_cards),
    'pick'   => $pw_default,                 // what "Renew" pre-picks
    'lock'   => $pw_lock ? ['name' => $pw_lock['name'], 'paid' => (int)$pw_lock['paid'], 'months' => (int)$pw_lock['months'],
                            'end' => date('M j, Y', strtotime($pw_lock['end'])), 'rate' => $pw_lock['rate']] : null,
    'pt'     => $pw_pt,
    'signup' => $pw_signup && !$pw_signup['blocked'] ? ['plan' => $pw_signup['plan_id'], 'name' => $pw_signup['name'], 'amount' => $pw_signup['amount'],
                              'price' => $pw_signup['price'], 'fees' => $pw_signup['fees'], 'feesText' => $pw_signup['feesText'],
                              'term' => $pw_signup['term'], 'premium' => $pw_signup['premium'],
                              'end' => date('M j, Y', pw_estimated_end($ms_end, $pw_signup['months']))] : null,
    'open'   => $pw_open,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
?>
<div class="pw" id="pwRoot">

    <!-- ── Header ── -->
    <header class="pw-head">
        <div class="pw-head-text">
            <div class="pw-head-ico"><i class="fas fa-wallet"></i></div>
            <div>
                <h2 class="pw-title">My Payments</h2>
                <p class="pw-sub">Your membership, renewals and receipts in one place</p>
            </div>
        </div>
        <?php if ($ms_state !== 'blocked' && !($pw_signup && $pending)): ?>
        <button type="button" class="pw-btn is-primary" data-act="pay"><i class="fas fa-plus"></i><span>Make a payment</span></button>
        <?php endif; ?>
    </header>

    <!-- ── Membership + review status ── -->
    <div class="pw-top">
        <section class="pw-mcard <?= in_array($ms_state, ['expired', 'blocked', 'pending'], true) ? 'is-muted' : '' ?> <?= $pw_access['access'] ? 'is-premium' : '' ?>" aria-label="Membership status">
            <div class="pw-mc-top">
                <div class="pw-mc-kicker">
                    <span>Your membership</span>
                    <span class="pw-mc-status <?= $ms_pill[0] ?>"><?= h($ms_pill[1]) ?></span>
                </div>
                <img class="pw-mc-logo" src="../assets/images/logo2.png" alt="JC Fitness">
            </div>
            <div class="pw-mc-plan">
                <?= h($plan_name) ?>
                <?php $pw_bill = $pw_plan ? ($pw_plan['billing'] === 'monthly' ? 'Monthly' : 'Paid in full') : ''; ?>
                <?php if ($pw_bill && stripos($plan_name, $pw_bill) === false): /* "Monthly · …" already says it */ ?>
                    <span class="pw-mc-tier"><?= strtoupper($pw_bill) ?></span>
                <?php endif; ?>
                <?php if ($pw_access['via'] === 'pt'): ?>
                    <span class="pw-mc-tier is-gold"><i class="fas fa-dumbbell"></i>PT · <?= (int)$pw_access['left'] ?> LEFT</span>
                <?php elseif ($pw_access['via'] === 'plan'): ?>
                    <span class="pw-mc-tier is-gold"><i class="fas fa-dumbbell"></i>TRAINER</span>
                <?php endif; ?>
            </div>

            <div class="pw-mc-fig">
                <?php if (in_array($ms_state, ['active', 'expiring'], true) && $days_left === 0): ?>
                    <b class="is-word">Last day</b>
                <?php elseif (in_array($ms_state, ['active', 'expiring'], true) && $days_left !== null): ?>
                    <b><?= $days_left ?></b><span>day<?= $days_left != 1 ? 's' : '' ?> left</span>
                <?php elseif ($ms_state === 'grace'): ?>
                    <b><?= (int)$access['grace_left'] ?></b><span>grace day<?= $access['grace_left'] != 1 ? 's' : '' ?> left</span>
                <?php elseif ($ms_state === 'active'): ?>
                    <b class="is-word">Active</b>
                <?php elseif ($ms_state === 'expired'): ?>
                    <b class="is-word"><?= $ms_end ? 'Expired' : 'No active membership' ?></b>
                <?php elseif ($ms_state === 'pending'): ?>
                    <b class="is-word">Awaiting activation</b>
                <?php else: ?>
                    <b class="is-word"><?= h($ms_status) ?></b>
                <?php endif; ?>
            </div>
            <p class="pw-mc-sub">
                <?php if (in_array($ms_state, ['active', 'expiring'], true) && $ms_end): ?>
                    Valid until <b><?= date('F j, Y', strtotime($ms_end)) ?></b><?= $ms_state === 'expiring' ? ' — renew now to keep your access uninterrupted.' : '' ?>
                <?php elseif ($ms_state === 'grace'): ?>
                    Ended <b><?= date('F j, Y', strtotime($ms_end)) ?></b>. You still have access during the grace period — renew before <b><?= date('M j', strtotime($access['locks_on'])) ?></b> to keep it.
                <?php elseif ($ms_state === 'expired' && $ms_end): ?>
                    Ended <b><?= date('F j, Y', strtotime($ms_end)) ?></b> · <?= pw_ago(strtotime($ms_end)) ?>. Renew to restore gym access.
                <?php elseif ($ms_state === 'expired'): ?>
                    Choose a plan to get started.
                <?php elseif ($ms_state === 'pending'): ?>
                    Your membership starts once your payment is verified.
                <?php elseif ($ms_state === 'blocked'): ?>
                    Contact the front desk to reinstate your membership.
                <?php else: ?>
                    Your membership is active.
                <?php endif; ?>
            </p>

            <?php if (in_array($ms_state, ['active', 'expiring'], true) && $days_left !== null): ?>
            <div class="pw-mc-meter <?= $ms_state ?>" role="meter" aria-label="Membership time remaining"
                 aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$ms_meter ?>">
                <i style="width:<?= (int)$ms_meter ?>%"></i>
            </div>
            <?php endif; ?>

            <?php if ($member['current_plan_name']): ?>
            <ul class="pw-mc-perks" aria-label="Your plan">
                <?php if ($pw_ctr && $pw_ctr['kind'] === 'contract' && !$pw_ctr['ended']): ?>
                <li><i class="fas fa-file-signature" aria-hidden="true"></i>Contract: month <?= (int)$pw_ctr['month_no'] ?> of <?= (int)$pw_ctr['months'] ?> · <?= (int)$pw_ctr['paid'] ?> paid · ends <?= date('M j, Y', strtotime($pw_ctr['end'])) ?></li>
                <?php elseif ($pw_plan): ?>
                <li><i class="fas fa-check" aria-hidden="true"></i><?= h(jcPlanTermText($pw_plan)) ?></li>
                <?php endif; ?>
                <li><i class="fas fa-check" aria-hidden="true"></i>Full gym floor access</li>
                <?php if ($pw_access['via'] === 'pt'): ?>
                <li><i class="fas fa-dumbbell" aria-hidden="true"></i><?= (int)$pw_access['left'] ?> PT session<?= (int)$pw_access['left'] === 1 ? '' : 's' ?> left<?= $pw_ptsum['trainer_name'] ? ' with ' . h(html_entity_decode((string)$pw_ptsum['trainer_name'], ENT_QUOTES)) : '' ?></li>
                <?php elseif ($pw_access['via'] === 'plan'): ?>
                <li><i class="fas fa-dumbbell" aria-hidden="true"></i>Personal trainer included with your plan</li>
                <?php else: ?>
                <li class="is-off"><i class="fas fa-minus" aria-hidden="true"></i>No personal training yet — PT packages are sold separately</li>
                <?php endif; ?>
            </ul>
            <?php endif; ?>

            <div class="pw-mc-foot">
                <dl class="pw-mc-facts">
                    <div><dt>Started</dt><dd><?= $ms_start ? date('M j, Y', strtotime($ms_start)) : '—' ?></dd></div>
                    <div><dt>Valid until</dt><dd><?= $ms_end ? date('M j, Y', strtotime($ms_end)) : '—' ?></dd></div>
                    <div><dt>Last paid</dt><dd><?= $last_paid ? h($last_paid['date']) : '—' ?></dd></div>
                </dl>
                <div class="pw-mc-acts">
                    <?php if ($ms_state === 'blocked'): ?>
                        <?php if ($gym['company_phone']): ?>
                        <a class="pw-btn is-light" href="tel:<?= h(preg_replace('/[^0-9+]/', '', $gym['company_phone'])) ?>"><i class="fas fa-phone"></i>Call front desk</a>
                        <?php endif; ?>
                    <?php elseif ($pw_signup): /* applicant: their sign-up plan, unless it's already in review (or an offer that can't be taken) */ ?>
                        <?php if (!$pending && !$pw_signup['blocked']): ?>
                            <button type="button" class="pw-btn is-light" data-act="pay"><i class="fas fa-wallet"></i>Pay for your plan</button>
                        <?php endif; ?>
                    <?php elseif ($pw_cards): ?>
                        <button type="button" class="pw-btn is-light" data-act="renew">
                            <i class="fas fa-rotate-right"></i><?= $pw_lock ? 'Pay this month' : ($ms_state === 'active' ? 'Extend membership' : 'Renew now') ?>
                        </button>
                        <?php if ($pw_pt['can'] && $pw_pt['packages']): ?>
                            <button type="button" class="pw-btn is-gold" data-act="pt"><i class="fas fa-dumbbell"></i><?= $pw_ptsum['left'] > 0 ? 'Add PT sessions' : 'Get a personal trainer' ?></button>
                        <?php elseif (!$pw_lock): ?>
                            <button type="button" class="pw-btn is-ghost-light" data-act="plans"><i class="fas fa-layer-group"></i>All plans</button>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <?php if ($side === 'pending'):
            $pp   = $pending[0];
            $wait = pw_days_between($pp['submitted_ts'], time());
        ?>
        <section class="pw-side" aria-label="Payment under review">
            <div class="pw-side-head">
                <span class="pw-tag" data-tone="amber"><i class="fas fa-hourglass-half"></i>Under review</span>
                <?php if (count($pending) > 1): ?>
                <button type="button" class="pw-link" data-act="show-pending">+<?= count($pending) - 1 ?> more</button>
                <?php endif; ?>
            </div>
            <div class="pw-side-amt"><?= h($pp['amountFmt']) ?></div>
            <div class="pw-side-meta"><?= h($pp['plan']) ?> · <?= h($pp['method']) ?> · <span class="pw-mono"><?= h($pp['receipt']) ?></span></div>

            <ol class="pw-track">
                <li class="is-done">
                    <span class="pw-track-dot"><i class="fas fa-check"></i></span>
                    <div><b>Submitted</b><small><?= date('M j, Y', $pp['submitted_ts']) ?><?= $pp['ref'] ? ' · Ref ' . h($pp['ref']) : '' ?></small></div>
                </li>
                <li class="is-now">
                    <span class="pw-track-dot"><i></i></span>
                    <div><b>Verification</b><small><?= $wait <= 0 ? 'Waiting since today' : 'Waiting ' . $wait . ' day' . ($wait != 1 ? 's' : '') ?> · your Club Admin checks the transfer</small></div>
                </li>
                <li>
                    <span class="pw-track-dot"></span>
                    <?php if ($pp['pt']): ?>
                    <div><b>PT package starts</b><small>Your trainer books your sessions with you once it's verified</small></div>
                    <?php else: ?>
                    <div><b>Membership extended</b><small>Active until about <?= date('M j, Y', pw_estimated_end($ms_end, $pp['months'], $pp['paid_on'])) ?> once verified</small></div>
                    <?php endif; ?>
                </li>
            </ol>

            <div class="pw-side-foot">
                <?php if ($wait > 3 && $gym['company_phone']): ?>
                    <p class="pw-hint"><i class="fas fa-circle-info"></i><span>Taking longer than usual? Call the front desk at <b><?= h($gym['company_phone']) ?></b>.</span></p>
                <?php endif; ?>
                <button type="button" class="pw-btn is-sm" data-act="receipt" data-id="<?= $pp['id'] ?>">View details</button>
            </div>
        </section>

        <?php elseif ($side === 'rejected'): ?>
        <section class="pw-side" aria-label="Last payment rejected">
            <div class="pw-side-head">
                <span class="pw-tag" data-tone="red"><i class="fas fa-xmark"></i>Payment rejected</span>
            </div>
            <div class="pw-side-amt"><?= h($latest['amountFmt']) ?></div>
            <div class="pw-side-meta"><?= h($latest['plan']) ?> · <?= h($latest['method']) ?> · <?= h($latest['date']) ?></div>
            <div class="pw-callout" data-tone="red">
                <i class="fas fa-circle-exclamation"></i>
                <div><b>Reason</b><p><?= $latest['reason'] !== '' ? h($latest['reason']) : 'No reason was given. Double-check your reference number and try again.' ?></p></div>
            </div>
            <div class="pw-side-foot">
                <?php if ($ms_state !== 'blocked'): ?>
                <button type="button" class="pw-btn is-primary is-sm" data-act="retry" data-id="<?= $latest['id'] ?>"><i class="fas fa-rotate-right"></i>Try again</button>
                <?php endif; ?>
                <button type="button" class="pw-btn is-sm" data-act="receipt" data-id="<?= $latest['id'] ?>">Details</button>
            </div>
        </section>

        <?php else: ?>
        <section class="pw-side" aria-label="Payment status">
            <div class="pw-side-head">
                <span class="pw-tag" data-tone="green"><i class="fas fa-circle-check"></i>All settled</span>
            </div>
            <h3 class="pw-side-title">No payments waiting for review</h3>
            <p class="pw-side-text">
                <?php if (in_array($ms_state, ['active', 'expiring'], true) && $ms_end): ?>
                    Next payment is due <b><?= date('M j, Y', strtotime($ms_end)) ?></b><?= $days_left === 0 ? ' (today)' : ($days_left !== null ? ' (in ' . $days_left . ' day' . ($days_left != 1 ? 's' : '') . ')' : '') ?>.
                <?php else: ?>
                    Pay online and your Club Admin will activate your plan.
                <?php endif; ?>
            </p>
            <div class="pw-side-label">How online payments work</div>
            <ol class="pw-how">
                <li><span>1</span><div><b>Pick a plan</b><small>Pay the amount via GCash or bank transfer</small></div></li>
                <li><span>2</span><div><b>Submit the reference no.</b><small>Attach a screenshot to speed things up</small></div></li>
                <li><span>3</span><div><b>We verify it</b><small>Your membership is extended and you're notified</small></div></li>
            </ol>
        </section>
        <?php endif; ?>
    </div>

    <!-- ── Summary tiles ── -->
    <div class="pw-kpis">
        <article class="pw-kpi">
            <div class="pw-kpi-head">
                <span class="pw-kpi-ico" data-tone="green"><i class="fas fa-sack-dollar"></i></span>
                <span class="pw-kpi-label">Total paid</span>
            </div>
            <div class="pw-kpi-val"><?= h(pw_peso($total_paid)) ?></div>
            <div class="pw-kpi-sub"><?= h(pw_peso($paid_this_year)) ?> in <?= date('Y') ?> · <?= $pw_counts['Completed'] ?> payment<?= $pw_counts['Completed'] != 1 ? 's' : '' ?></div>
            <div class="pw-spark" aria-label="Paid per month, last 6 months">
                <?php foreach ($pw_months as $mo):
                    $mo_txt = pw_peso($mo['total']) . ' · ' . $mo['count'] . ' payment' . ($mo['count'] != 1 ? 's' : ''); ?>
                <div class="pw-spark-col" tabindex="0" role="img"
                     aria-label="<?= h($mo['full'] . ': ' . $mo_txt) ?>"
                     data-tip-h="<?= h($mo['full']) ?>" data-tip-v="<?= h($mo_txt) ?>">
                    <span class="pw-spark-plot"><span class="pw-spark-bar <?= $mo['total'] <= 0 ? 'is-zero' : '' ?>" style="height:<?= $mo['total'] > 0 ? max(6, round($mo['total'] / $month_max * 100)) : 0 ?>%"></span></span>
                    <span class="pw-spark-x"><?= h($mo['short']) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </article>

        <article class="pw-kpi">
            <div class="pw-kpi-head">
                <span class="pw-kpi-ico" data-tone="blue"><i class="fas fa-calendar-check"></i></span>
                <span class="pw-kpi-label">Last payment</span>
            </div>
            <?php if ($last_paid): ?>
                <div class="pw-kpi-val"><?= h($last_paid['date']) ?></div>
                <div class="pw-kpi-sub"><?= h($last_paid['amountFmt']) ?> · <?= h($last_paid['plan']) ?></div>
                <div class="pw-kpi-foot">
                    <span class="pw-chip"><i class="fas <?= h($last_paid['methodIcon']) ?>"></i><?= h($last_paid['method']) ?></span>
                    <span class="pw-kpi-note"><?= pw_ago($last_paid['ts']) ?></span>
                    <button type="button" class="pw-link" data-act="receipt" data-id="<?= $last_paid['id'] ?>">View receipt</button>
                </div>
            <?php else: ?>
                <div class="pw-kpi-val is-empty">No payments yet</div>
                <div class="pw-kpi-sub">Your paid receipts will show up here.</div>
            <?php endif; ?>
        </article>

        <article class="pw-kpi">
            <div class="pw-kpi-head">
                <span class="pw-kpi-ico" data-tone="purple"><i class="fas fa-chart-simple"></i></span>
                <span class="pw-kpi-label">How you pay</span>
            </div>
            <?php if ($split_total > 0): ?>
                <div class="pw-split" aria-hidden="true">
                    <?php foreach ($pw_split as $s): if (!$s['n']) continue; $pct = round($s['n'] / $split_total * 100); ?>
                    <span class="pw-split-seg" style="flex-grow:<?= $s['n'] ?>;background:var(--pw-s<?= $s['slot'] ?>)"
                          data-tip-h="<?= h($s['label']) ?>" data-tip-v="<?= $s['n'] ?> payment<?= $s['n'] != 1 ? 's' : '' ?> · <?= $pct ?>%"></span>
                    <?php endforeach; ?>
                </div>
                <ul class="pw-legend">
                    <?php foreach ($pw_split as $s): if (!$s['n']) continue; ?>
                    <li><i style="background:var(--pw-s<?= $s['slot'] ?>)"></i><span><?= h($s['label']) ?></span><b><?= $s['n'] ?></b><small><?= round($s['n'] / $split_total * 100) ?>%</small></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="pw-kpi-val is-empty">—</div>
                <div class="pw-kpi-sub">Shows your payment methods once a payment is verified.</div>
            <?php endif; ?>
        </article>
    </div>

    <!-- ── History ── -->
    <section class="pw-panel" id="pwHistory" aria-label="Payment history">
        <div class="pw-panel-head">
            <div class="pw-panel-title">
                <h3>Payment history</h3>
                <span id="pwCount" data-total="<?= (int)$pw_counts['all'] ?>"><?= $pw_counts['all'] ?> payment<?= $pw_counts['all'] != 1 ? 's' : '' ?></span>
            </div>
            <?php if ($pw_counts['all'] > 0): ?>
            <div class="pw-bar">
                <label class="pw-search">
                    <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" id="pwSearch" placeholder="Search receipt, plan, reference…" autocomplete="off" aria-label="Search payments">
                </label>
                <div class="pw-seg" role="group" aria-label="Filter by status">
                    <button type="button" data-act="filter" data-filter="all" aria-pressed="true">All<b><?= $pw_counts['all'] ?></b></button>
                    <?php foreach ($PW_STATUS as $key => $meta):
                        if (!in_array($key, ['Completed', 'Pending'], true) && !$pw_counts[$key]) continue; ?>
                    <button type="button" data-act="filter" data-filter="<?= $key ?>" aria-pressed="false"><?= h($meta['label']) ?><b><?= $pw_counts[$key] ?></b></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($pw_counts['all'] > 0): ?>
        <div class="pw-list">
            <?php foreach ($pw_groups as $g): ?>
            <div class="pw-group">
                <h4 class="pw-group-h"><?= h($g['label']) ?><span><?= $g['paid'] > 0 ? h(pw_peso($g['paid'])) . ' paid' : '' ?></span></h4>
                <?php foreach ($g['rows'] as $r): ?>
                <button type="button" class="pw-row <?= $r['status'] === 'Failed' ? 'is-failed' : '' ?>" data-act="receipt" data-id="<?= $r['id'] ?>"
                        data-status="<?= h($r['status']) ?>" data-search="<?= h($r['search']) ?>" data-tone="<?= $r['tone'] ?>"
                        aria-label="<?= h($r['plan'] . ', ' . $r['amountFmt'] . ', ' . $r['label'] . ', ' . $r['date'] . ($r['pdf'] ? '. Open receipt' : '. Open details')) ?>">
                    <span class="pw-row-ico" aria-hidden="true"><i class="fas <?= $r['icon'] ?>"></i></span>
                    <span class="pw-row-main">
                        <span class="pw-row-title">
                            <span class="pw-row-plan"><?= h($r['plan']) ?></span>
                            <?php if ($r['pt']): ?><i class="fas fa-dumbbell pw-crown" title="Personal training" aria-label="Personal training"></i><?php elseif ($r['premium']): ?><i class="fas fa-dumbbell pw-crown" title="Plan with a personal trainer" aria-label="Plan with a personal trainer"></i><?php endif; ?>
                            <?php if ($r['status'] !== 'Completed'): ?><span class="pw-tag"><?= h($r['label']) ?></span><?php endif; ?>
                        </span>
                        <span class="pw-row-meta">
                            <span><i class="fas <?= $r['methodIcon'] ?>" aria-hidden="true"></i><?= h($r['method']) ?></span>
                            <span class="pw-mono"><?= h($r['receipt']) ?></span>
                            <?php if ($r['proof']): ?><span><i class="fas fa-paperclip" aria-hidden="true"></i>Proof</span><?php endif; ?>
                        </span>
                    </span>
                    <span class="pw-row-end">
                        <span class="pw-row-amt"><?= h($r['amountFmt']) ?></span>
                        <span class="pw-row-date"><?= h($r['dateShort']) ?></span>
                    </span>
                    <?php if ($r['pdf']): ?>
                    <span class="pw-row-rc" aria-hidden="true"><i class="fas fa-receipt"></i><span>Receipt</span></span>
                    <?php else: ?>
                    <span class="pw-row-rc is-plain" aria-hidden="true"><span>Details</span><i class="fas fa-chevron-right"></i></span>
                    <?php endif; ?>
                </button>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
            <div class="pw-empty is-small" id="pwNoMatch" hidden>
                <div class="pw-empty-ico"><i class="fas fa-magnifying-glass"></i></div>
                <h4>No payments match</h4>
                <p>Try a different search or status.</p>
                <button type="button" class="pw-btn is-sm" data-act="clear">Clear filters</button>
            </div>
        </div>
        <?php else: ?>
        <div class="pw-empty">
            <div class="pw-empty-ico"><i class="fas fa-receipt"></i></div>
            <h4>No payments yet</h4>
            <p>Once you pay for a plan, your receipts will show up here.</p>
            <?php if ($ms_state !== 'blocked'): ?>
            <button type="button" class="pw-btn is-primary" data-act="pay"><i class="fas fa-plus"></i>Make your first payment</button>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>

    <!-- ── Payment sheet ── -->
    <div class="pw-layer pw-sheet" id="pwSheet" hidden>
        <div class="pw-scrim" data-act="close"></div>
        <div class="pw-dialog" role="dialog" aria-modal="true" aria-labelledby="pwSheetTitle">
            <header class="pw-dlg-head">
                <div class="pw-dlg-title">
                    <span class="pw-dlg-ico"><i class="fas fa-wallet"></i></span>
                    <div><h3 id="pwSheetTitle">Make a payment</h3><p>Pay online with GCash or bank transfer</p></div>
                </div>
                <button type="button" class="pw-x" data-act="close" aria-label="Close"><i class="fas fa-xmark"></i></button>
            </header>
            <ol class="pw-steps" id="pwSteps">
                <li data-step="1"><span>1</span>Choose</li>
                <li data-step="2"><span>2</span>Payment</li>
                <li data-step="3"><span>3</span>Review</li>
            </ol>

            <form class="pw-dlg-body" id="pwForm" novalidate>
                <?= csrf_field() ?>
                <div class="pw-callout" data-tone="red" id="pwFormErr" role="alert" hidden></div>

                <section class="pw-pane" data-pane="1">
                    <?php if ($pending): ?>
                    <div class="pw-note" data-tone="amber">
                        <i class="fas fa-hourglass-half"></i>
                        <p>You already have <b><?= h(pw_peso($pending_amount)) ?></b> under review. A new payment is reviewed separately.</p>
                    </div>
                    <?php endif; ?>

                    <?php if (!$pw_signup && $pw_cards && $pw_pt['packages']): /* what is being paid for: a membership plan, or personal training */ ?>
                    <div class="pw-kinds" role="group" aria-label="What are you paying for?">
                        <button type="button" class="pw-kind" data-kind="plan" aria-pressed="true">
                            <i class="fas fa-id-card" aria-hidden="true"></i><span><b>Membership</b><small><?= $pw_lock ? 'Your contract\'s next month' : 'Renew or change your plan' ?></small></span>
                        </button>
                        <button type="button" class="pw-kind" data-kind="pt" aria-pressed="false">
                            <i class="fas fa-dumbbell" aria-hidden="true"></i><span><b>Personal training</b><small><?= $pw_ptsum['left'] > 0 ? $pw_ptsum['left'] . ' session' . ($pw_ptsum['left'] === 1 ? '' : 's') . ' left' : 'Sessions with a coach' ?></small></span>
                        </button>
                    </div>
                    <?php endif; ?>

                    <div data-kind-pane="plan">
                    <?php if ($pw_signup && $pw_signup['blocked']): /* applicant on a special offer that ended before they signed up */ ?>
                    <div class="pw-callout" data-tone="red">
                        <i class="fas fa-circle-exclamation"></i>
                        <div><b>This plan can't be paid for</b><p><?= h($pw_signup['blocked']) ?><?= $gym['company_phone'] ? ' Front desk: ' . h($gym['company_phone']) . '.' : '' ?></p></div>
                    </div>

                    <?php elseif ($pw_signup): /* applicant: the plan they signed up with (+ the one-time fees), nothing else */ ?>
                    <div class="pw-note" data-tone="blue">
                        <i class="fas fa-id-card"></i>
                        <p>This is the plan you signed up with<?= $pw_signup['fees'] > 0 ? ', plus the one-time fees for new members' : '' ?>. You can choose any plan when you renew.</p>
                    </div>
                    <div class="pw-plans is-single" role="radiogroup" aria-label="Membership plan">
                        <label class="pw-plan is-picked">
                            <input type="radio" name="plan_id" value="<?= $pw_signup['plan_id'] ?>" checked>
                            <span class="pw-plan-check" aria-hidden="true"><i class="fas fa-check"></i></span>
                            <span class="pw-plan-name"><?= h($pw_signup['name']) ?></span>
                            <span class="pw-plan-tags"><span class="pw-tag" data-tone="ink">Your sign-up plan</span></span>
                            <span class="pw-plan-price"><b><?= h(pw_peso_short($pw_signup['amount'])) ?></b><small>total</small></span>
                            <ul class="pw-plan-perks">
                                <li class="is-on"><i class="fas fa-check" aria-hidden="true"></i><?= h($pw_signup['term']) ?> · <?= h(pw_peso($pw_signup['price'])) ?></li>
                                <?php if ($pw_signup['fees'] > 0): ?>
                                <li class="is-on"><i class="fas fa-check" aria-hidden="true"></i>One-time: <?= h($pw_signup['feesText']) ?></li>
                                <?php endif; ?>
                            </ul>
                        </label>
                    </div>

                    <?php elseif ($pw_cards): ?>
                    <?php if ($pw_lock): /* a monthly contract still running: its next month is the only membership payment */ ?>
                    <div class="pw-note" data-tone="blue">
                        <i class="fas fa-file-signature"></i>
                        <p><b><?= h($pw_lock['name']) ?></b> — <?= (int)$pw_lock['paid'] ?> of <?= (int)$pw_lock['months'] ?> months paid. Your contract runs until <b><?= date('M j, Y', strtotime($pw_lock['end'])) ?></b>, so each payment is its next month at <?= h(pw_peso($pw_lock['rate'])) ?>. You can switch plans once it ends.</p>
                    </div>
                    <?php else: ?>
                    <div class="pw-label is-first" id="pwPlanLabel">Plan</div>
                    <?php endif; ?>
                    <div class="pw-plans <?= count($pw_cards) === 1 ? 'is-single' : 'is-list' ?>" role="radiogroup" aria-label="Membership plan">
                        <?php foreach ($pw_cards as $c): ?>
                        <label class="pw-plan">
                            <input type="radio" name="plan_id" value="<?= (int)$c['id'] ?>">
                            <span class="pw-plan-check" aria-hidden="true"><i class="fas fa-check"></i></span>
                            <span class="pw-plan-name"><?= h($c['name']) ?></span>
                            <span class="pw-plan-tags">
                                <?php if (stripos($c['name'], $c['badge']) === false): /* "Monthly · …" already says it */ ?><span class="pw-tag" data-tone="<?= $c['contract'] ? 'blue' : 'ink' ?>"><?= h($c['badge']) ?></span><?php endif; ?>
                                <?php if ($c['current'] && !$pw_lock): ?><span class="pw-tag" data-tone="ink">Your plan</span><?php endif; ?>
                                <?php if ($c['save'] > 0): ?><span class="pw-tag" data-tone="green"><i class="fas fa-tag"></i>Save <?= h(pw_peso_short($c['save'])) ?></span><?php endif; ?>
                            </span>
                            <span class="pw-plan-price"><b><?= h(pw_peso_short($c['amount'])) ?></b><small><?= h($c['per']) ?></small></span>
                            <ul class="pw-plan-perks">
                                <li class="is-on"><i class="fas fa-check" aria-hidden="true"></i><?= h($c['term']) ?></li>
                                <?php if ($c['months'] > 1): ?><li class="is-on"><i class="fas fa-check" aria-hidden="true"></i><?= h(pw_peso_short(round($c['perMonth']))) ?> a month</li><?php endif; ?>
                                <?php if ($c['contract'] && !$pw_lock): ?><li class="is-on"><i class="fas fa-check" aria-hidden="true"></i>You pay it every month for <?= (int)$c['commit'] ?> months</li><?php endif; ?>
                                <li class="is-on"><i class="fas fa-calendar-check" aria-hidden="true"></i>Active until <?= h($c['end']) ?> if verified today</li>
                            </ul>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <?php else: ?>
                    <div class="pw-empty is-small">
                        <div class="pw-empty-ico"><i class="fas fa-layer-group"></i></div>
                        <h4>No plans available right now</h4>
                        <p>Please check back later or ask at the front desk.</p>
                    </div>
                    <?php endif; ?>
                    </div>

                    <?php if (!$pw_signup && $pw_pt['packages']): ?>
                    <div data-kind-pane="pt" hidden>
                        <?php if (!$pw_pt['can']): ?>
                        <div class="pw-callout" data-tone="amber"><i class="fas fa-circle-info"></i><div><b>Personal training isn't available yet</b><p><?= h($pw_pt['why']) ?></p></div></div>
                        <?php else: ?>
                        <div class="pw-note" data-tone="gold">
                            <i class="fas fa-dumbbell"></i>
                            <p>Train one-on-one with a coach. Your trainer books each session with you; every completed session uses one.<?= $pw_ptsum['left'] > 0 ? ' You have <b>' . (int)$pw_ptsum['left'] . '</b> left — new sessions are added on top.' : '' ?></p>
                        </div>
                        <div class="pw-label is-first" id="pwPkgLabel">Package</div>
                        <div class="pw-plans is-list" role="radiogroup" aria-labelledby="pwPkgLabel">
                            <?php foreach ($pw_pt['packages'] as $k): ?>
                            <label class="pw-plan">
                                <input type="radio" name="package_id" value="<?= (int)$k['package_id'] ?>">
                                <span class="pw-plan-check" aria-hidden="true"><i class="fas fa-check"></i></span>
                                <span class="pw-plan-name"><?= h(jcPtSessionsText($k['sessions'])) ?></span>
                                <span class="pw-plan-tags"><?php if ($k['save'] > 0): ?><span class="pw-tag" data-tone="green"><i class="fas fa-tag"></i>Save <?= h(pw_peso_short($k['save'])) ?></span><?php endif; ?></span>
                                <span class="pw-plan-price"><b><?= h(pw_peso_short($k['price'])) ?></b><small><?= $k['sessions'] > 1 ? h(pw_peso_short(round($k['per_session']))) . ' a session' : 'one session' ?></small></span>
                                <?php if ($k['validity_days']): ?><ul class="pw-plan-perks"><li class="is-on"><i class="fas fa-clock" aria-hidden="true"></i>Use within <?= (int)$k['validity_days'] ?> days</li></ul><?php endif; ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="pw-field">
                            <label class="pw-label" for="pwTrainer">Trainer <span class="pw-req">*</span></label>
                            <select class="pw-input" id="pwTrainer" name="trainer_id">
                                <option value="">Choose your coach</option>
                                <?php foreach ($pw_pt['trainers'] as $t): ?>
                                <option value="<?= (int)$t['id'] ?>"<?= (int)$t['id'] === (int)$pw_pt['trainer'] ? ' selected' : '' ?>><?= h($t['name'] . ($t['spec'] ? ' — ' . $t['spec'] : '') . ($t['leave'] ? ' (on leave)' : '')) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="pw-help" id="pwTrainerHint"><?= $pw_pt['trainer'] ? 'Your current trainer is picked. Choosing someone else moves you (and any sessions left) to them.' : 'Your trainer will book your sessions with you.' ?></small>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <p class="pw-field-err" id="pwPlanErr" hidden></p>
                </section>

                <section class="pw-pane" data-pane="2" hidden>
                    <div class="pw-label is-first">Payment method</div>
                    <div class="pw-methods" role="radiogroup" aria-label="Payment method">
                        <label class="pw-method is-picked">
                            <input type="radio" name="payment_method" value="GCash" checked>
                            <span class="pw-method-ico" data-tone="blue"><i class="fas fa-mobile-screen-button"></i></span>
                            <span><b>GCash</b><small>Send from your GCash app</small></span>
                        </label>
                        <label class="pw-method">
                            <input type="radio" name="payment_method" value="Bank Transfer">
                            <span class="pw-method-ico" data-tone="purple"><i class="fas fa-building-columns"></i></span>
                            <span><b>Bank transfer</b><small>Online banking or deposit</small></span>
                        </label>
                    </div>

                    <div class="pw-field">
                        <label class="pw-label" for="pwRef">Reference number <span class="pw-req">*</span></label>
                        <input type="text" class="pw-input pw-mono" id="pwRef" name="reference_number" maxlength="100" autocomplete="off" placeholder="e.g. 1012 345 678901">
                        <small class="pw-help" id="pwRefHint">The Ref No. on your GCash receipt — we match it with the transfer.</small>
                        <p class="pw-field-err" id="pwRefErr" hidden></p>
                    </div>

                    <div class="pw-field">
                        <span class="pw-label">Proof of payment <span class="pw-opt">optional, speeds up verification</span></span>
                        <button type="button" class="pw-drop" id="pwDrop">
                            <i class="fas fa-cloud-arrow-up"></i>
                            <b>Upload a screenshot or PDF</b>
                            <small>Drag it here or click · JPG, PNG, GIF or PDF · max 5MB</small>
                        </button>
                        <div class="pw-file" id="pwFile" hidden>
                            <span class="pw-file-thumb" id="pwFileThumb"></span>
                            <span class="pw-file-txt"><b id="pwFileName"></b><small id="pwFileSize"></small></span>
                            <button type="button" class="pw-x is-sm" id="pwFileRemove" aria-label="Remove file"><i class="fas fa-xmark"></i></button>
                        </div>
                        <input type="file" id="pwProof" accept=".jpg,.jpeg,.png,.gif,.pdf" hidden>
                        <p class="pw-field-err" id="pwFileErr" hidden></p>
                    </div>

                    <div class="pw-field">
                        <label class="pw-label" for="pwNotes">Notes <span class="pw-opt">optional</span></label>
                        <textarea class="pw-input" id="pwNotes" name="notes" rows="2" maxlength="500" placeholder="Anything your Club Admin should know"></textarea>
                    </div>
                </section>

                <section class="pw-pane" data-pane="3" hidden>
                    <div id="pwReview"></div>
                    <div class="pw-label">What happens next</div>
                    <ol class="pw-track is-plain" id="pwNext"></ol>
                </section>

                <section class="pw-pane pw-done" data-pane="done" hidden></section>
            </form>

            <footer class="pw-dlg-foot">
                <div class="pw-total" id="pwTotal"><span>Total</span><b>—</b></div>
                <div class="pw-foot-btns">
                    <button type="button" class="pw-btn" id="pwBack">Back</button>
                    <button type="button" class="pw-btn is-primary" id="pwNextBtn">Continue</button>
                </div>
            </footer>
        </div>
    </div>

    <!-- ── Receipt drawer (rendered by openDrawer) ── -->
    <div class="pw-layer pw-drawer" id="pwDrawer" hidden>
        <div class="pw-scrim" data-act="close"></div>
        <aside class="pw-dialog" role="dialog" aria-modal="true" aria-labelledby="pwDrawerTitle">
            <header class="pw-dlg-head">
                <div class="pw-dlg-title">
                    <span class="pw-dlg-ico"><i class="fas fa-receipt"></i></span>
                    <div><h3 id="pwDrawerTitle">Receipt</h3><p id="pwDrawerSub"></p></div>
                </div>
                <div class="pw-rc-nav" id="pwRcNav">
                    <button type="button" class="pw-x is-sm" data-act="rc-step" data-step="-1" aria-label="Newer payment"><i class="fas fa-chevron-up"></i></button>
                    <button type="button" class="pw-x is-sm" data-act="rc-step" data-step="1" aria-label="Older payment"><i class="fas fa-chevron-down"></i></button>
                </div>
                <button type="button" class="pw-x" data-act="close" aria-label="Close" data-autofocus><i class="fas fa-xmark"></i></button>
            </header>
            <div class="pw-dlg-body" id="pwDrawerBody"></div>
            <footer class="pw-dlg-foot" id="pwDrawerFoot"></footer>
        </aside>
    </div>

    <div class="pw-tip" id="pwTip" role="tooltip" hidden></div>
</div>

<style>
.pw {
    --pw-red: var(--red, #dc3545);  --pw-red-bg: var(--red-soft, #fff1f0);
    --pw-green: #2f9e44;            --pw-green-bg: #ebfbee;
    --pw-amber: #c2410c;            --pw-amber-bg: #fff4e6;
    --pw-blue: #1c7ed6;             --pw-blue-bg: #e7f5ff;
    --pw-purple: #6741d9;           --pw-purple-bg: #f3f0ff;
    --pw-gold: #9a6a00;             --pw-gold-bg: #fdf5dc;
    /* dataviz categorical slots 1-4 (light) */
    --pw-s1: #2a78d6; --pw-s2: #eb6834; --pw-s3: #1baf7a; --pw-s4: #eda100;
    --pw-track: rgba(16,24,40,.07);
    --pw-desk: #eef0f3; --pw-paper: #fff;   /* receipt drawer */
    padding-bottom: 64px; /* clear the floating chat button */
}
[data-theme="dark"] .pw {
    --pw-red: #ff6b6b;    --pw-red-bg: rgba(255,107,107,.13);
    --pw-green: #69db7c;  --pw-green-bg: rgba(105,219,124,.13);
    --pw-amber: #ffa94d;  --pw-amber-bg: rgba(255,169,77,.13);
    --pw-blue: #74c0fc;   --pw-blue-bg: rgba(116,192,252,.13);
    --pw-purple: #b197fc; --pw-purple-bg: rgba(177,151,252,.15);
    --pw-gold: #f2c94c;   --pw-gold-bg: rgba(242,201,76,.12);
    --pw-s1: #3987e5; --pw-s2: #d95926; --pw-s3: #199e70; --pw-s4: #c98500;
    --pw-track: rgba(255,255,255,.09);
    --pw-desk: #25292d; --pw-paper: #343a40;
}
.pw [hidden] { display: none !important; }
.pw [data-tone="ink"]    { --tone: var(--text);       --tone-bg: var(--surface-2); }
.pw [data-tone="red"]    { --tone: var(--pw-red);     --tone-bg: var(--pw-red-bg); }
.pw [data-tone="green"]  { --tone: var(--pw-green);   --tone-bg: var(--pw-green-bg); }
.pw [data-tone="amber"]  { --tone: var(--pw-amber);   --tone-bg: var(--pw-amber-bg); }
.pw [data-tone="blue"]   { --tone: var(--pw-blue);    --tone-bg: var(--pw-blue-bg); }
.pw [data-tone="purple"] { --tone: var(--pw-purple);  --tone-bg: var(--pw-purple-bg); }
.pw [data-tone="gold"]   { --tone: var(--pw-gold);    --tone-bg: var(--pw-gold-bg); }
.pw-mono { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: .92em; letter-spacing: .01em; }
html.pw-lock, html.pw-lock body, html.pw-lock #content-area { overflow: hidden !important; }

/* ── Buttons, tags, links ── */
.pw-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 40px; padding: 0 16px; border-radius: 11px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; font-size: 13px; font-weight: 600; white-space: nowrap; cursor: pointer; text-decoration: none;
    transition: background .15s ease, border-color .15s ease, color .15s ease, box-shadow .15s ease, transform .15s ease;
}
.pw-btn i { font-size: 12.5px; }
.pw-btn:hover { background: var(--surface-2); color: var(--text); }
.pw-btn:disabled { opacity: .55; cursor: default; }
.pw-btn.is-sm { height: 34px; padding: 0 12px; font-size: 12.5px; border-radius: 9px; }
.pw-btn.is-primary { background: var(--red, #dc3545); border-color: var(--red, #dc3545); color: #fff; box-shadow: 0 6px 16px -8px rgba(220,53,69,.7); }
.pw-btn.is-primary:hover:not(:disabled) { background: var(--red-dark, #c82333); border-color: var(--red-dark, #c82333); color: #fff; transform: translateY(-1px); }
.pw-btn.is-light { background: #fff; border-color: #fff; color: #111316; }
.pw-btn.is-light:hover { background: #f1f1f1; color: #111316; transform: translateY(-1px); }
.pw-btn.is-gold { background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); border-color: transparent; color: #4a3200; }
.pw-btn.is-gold:hover { filter: brightness(1.05); color: #4a3200; transform: translateY(-1px); }
.pw-btn.is-ghost-light { background: transparent; border-color: rgba(255,255,255,.3); color: #fff; }
.pw-btn.is-ghost-light:hover { background: rgba(255,255,255,.1); color: #fff; }
.pw-btn:focus-visible, .pw-x:focus-visible, .pw-link:focus-visible, .pw-seg button:focus-visible,
.pw-row:focus-visible, .pw-drop:focus-visible, .pw-spark-col:focus-visible, .pw-copy:focus-visible { outline: 2px solid var(--pw-red); outline-offset: 2px; }
.pw-x {
    width: 36px; height: 36px; border-radius: 10px; border: 1px solid transparent; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: transparent; color: var(--text-muted); font-size: 15px; cursor: pointer;
    transition: background .15s ease, color .15s ease;
}
.pw-x:hover { background: var(--surface-2); color: var(--text); }
.pw-x.is-sm { width: 30px; height: 30px; font-size: 13px; }
.pw-tag {
    display: inline-flex; align-items: center; gap: 5px; height: 22px; padding: 0 9px; border-radius: 20px;
    background: var(--tone-bg, var(--surface-2)); color: var(--tone, var(--text-muted));
    font-size: 11.5px; font-weight: 700; white-space: nowrap;
}
.pw-tag i { font-size: 10px; }
.pw-link { border: 0; background: none; padding: 0; font: inherit; font-size: 12.5px; font-weight: 600; color: var(--pw-red); cursor: pointer; }
.pw-link:hover { text-decoration: underline; }
.pw-chip {
    display: inline-flex; align-items: center; gap: 6px; height: 26px; padding: 0 10px; border-radius: 8px;
    background: var(--surface-2); color: var(--text); font-size: 12px; font-weight: 600;
}
.pw-chip i { font-size: 11px; color: var(--text-muted); }

/* ── Header ── */
.pw-head { display: flex; align-items: center; justify-content: space-between; gap: var(--jc-space-4); flex-wrap: wrap; margin-bottom: var(--jc-space-5); }
.pw-head-text { display: flex; align-items: center; gap: 14px; min-width: 0; }
.pw-head-ico {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--pw-red-bg); color: var(--pw-red); font-size: 18px;
}
.pw-title { font-size: var(--jc-fs-h2); font-weight: 700; color: var(--text); line-height: 1.2; margin: 0 0 2px; }
.pw-sub { font-size: 13px; color: var(--text-muted); margin: 0; }

/* ── Top row ── */
.pw-top { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr); gap: 16px; margin-bottom: 16px; }

/* Membership card — same visual family as profile.php's member card */
.pw-mcard {
    position: relative; overflow: hidden; isolation: isolate;
    display: flex; flex-direction: column; min-width: 0;
    padding: 22px 26px; border-radius: 20px; color: #fff;
    background:
        radial-gradient(120% 90% at 100% 0%, rgba(220,53,69,.55) 0, transparent 55%),
        radial-gradient(90% 80% at 0% 100%, rgba(220,53,69,.22) 0, transparent 60%),
        linear-gradient(135deg, #23262c 0%, #111316 100%);
    box-shadow: 0 22px 40px -24px rgba(0,0,0,.6), inset 0 1px 0 rgba(255,255,255,.08);
}
.pw-mcard::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background: repeating-linear-gradient(115deg, rgba(255,255,255,.035) 0 2px, transparent 2px 14px);
}
.pw-mcard.is-muted {
    background:
        radial-gradient(120% 90% at 100% 0%, rgba(148,163,184,.26) 0, transparent 55%),
        linear-gradient(135deg, #2a2d33 0%, #16181c 100%);
}
.pw-mcard.is-premium { box-shadow: 0 22px 40px -24px rgba(0,0,0,.6), inset 0 0 0 1px rgba(233,196,106,.5); }
.pw-mc-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.pw-mc-kicker { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 10.5px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: rgba(255,255,255,.6); }
.pw-mc-logo { height: 30px; width: auto; display: block; opacity: .95; }
.pw-mcard.is-muted .pw-mc-logo { filter: grayscale(1) brightness(1.4); opacity: .7; }
.pw-mc-status {
    display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 30px;
    font-size: 10.5px; font-weight: 800; letter-spacing: .1em; border: 1px solid transparent;
}
.pw-mc-status::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.pw-mc-status.success { background: rgba(34,197,94,.16);  color: #4ade80; border-color: rgba(74,222,128,.35); }
.pw-mc-status.warning { background: rgba(245,158,11,.16); color: #fbbf24; border-color: rgba(251,191,36,.35); }
.pw-mc-status.info    { background: rgba(59,130,246,.16); color: #93c5fd; border-color: rgba(147,197,253,.35); }
.pw-mc-status.danger  { background: rgba(239,68,68,.18);  color: #fca5a5; border-color: rgba(252,165,165,.35); }
.pw-mc-plan { margin-top: 8px; font-size: 22px; font-weight: 800; letter-spacing: -.3px; line-height: 1.2; display: flex; align-items: center; flex-wrap: wrap; gap: 4px 10px; }
.pw-mc-tier {
    display: inline-flex; align-items: center; gap: 5px; padding: 3px 8px; border-radius: 6px;
    font-size: 9.5px; font-weight: 800; letter-spacing: .12em;
    background: rgba(255,255,255,.14); color: rgba(255,255,255,.85);
}
.pw-mc-tier.is-gold { background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); color: #4a3200; }
.pw-mc-fig { display: flex; align-items: baseline; gap: 10px; margin-top: 18px; }
.pw-mc-fig b { font-size: 52px; font-weight: 800; line-height: 1; letter-spacing: -1.5px; }
.pw-mc-fig b.is-word { font-size: 38px; letter-spacing: -1px; }
.pw-mc-fig span { font-size: 16px; font-weight: 600; color: rgba(255,255,255,.7); }
.pw-mc-sub { margin: 8px 0 0; font-size: 13.5px; color: rgba(255,255,255,.7); line-height: 1.5; }
.pw-mc-sub b { color: #fff; font-weight: 600; }
.pw-mc-meter { height: 8px; border-radius: 8px; background: rgba(255,255,255,.14); overflow: hidden; margin-top: 16px; }
.pw-mc-meter i { display: block; height: 100%; border-radius: 8px; background: #4ade80; transition: width .6s ease; }
.pw-mc-meter.expiring i { background: #fbbf24; }
.pw-mc-perks { list-style: none; display: flex; flex-wrap: wrap; gap: 6px; margin: 18px 0 0; padding: 0; }
.pw-mc-perks li {
    display: inline-flex; align-items: center; gap: 7px; height: 28px; padding: 0 11px; border-radius: 8px;
    background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.12);
    font-size: 12px; font-weight: 600; color: rgba(255,255,255,.88);
}
.pw-mc-perks li i { font-size: 10px; color: #4ade80; }
.pw-mc-perks li.is-off { background: transparent; border-style: dashed; color: rgba(255,255,255,.5); }
.pw-mc-perks li.is-off i { color: rgba(255,255,255,.4); }
.pw-mc-foot { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px 24px; flex-wrap: wrap; margin-top: auto; padding-top: 18px; }
.pw-mc-facts { display: grid; grid-template-columns: repeat(3, auto); gap: 4px 28px; margin: 0; }
.pw-mc-facts dt { font-size: 9.5px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: rgba(255,255,255,.5); }
.pw-mc-facts dd { margin: 3px 0 0; font-size: 13.5px; font-weight: 600; white-space: nowrap; }
.pw-mc-acts { display: flex; gap: 8px; flex-wrap: wrap; }

/* Side card */
.pw-side {
    display: flex; flex-direction: column; min-width: 0;
    padding: 20px 22px; border-radius: 20px;
    background: var(--surface); border: 1px solid var(--border); box-shadow: var(--shadow-sm);
}
.pw-side-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.pw-side-amt { margin-top: 14px; font-size: 28px; font-weight: 800; color: var(--text); letter-spacing: -.5px; line-height: 1.1; }
.pw-side-meta { margin-top: 4px; font-size: 12.5px; color: var(--text-muted); }
.pw-side-title { margin: 14px 0 4px; font-size: 16px; font-weight: 700; color: var(--text); }
.pw-side-text { margin: 0; font-size: 13px; color: var(--text-muted); line-height: 1.5; }
.pw-side-text b { color: var(--text); }
.pw-side-label, .pw-label { display: block; margin: 18px 0 10px; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.pw-label.is-first { margin-top: 0; }
.pw-side-foot { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: auto; padding-top: 16px; }
.pw-hint { flex-basis: 100%; display: flex; gap: 8px; margin: 0 0 4px; font-size: 12px; color: var(--text-muted); line-height: 1.45; }
.pw-hint i { color: var(--pw-blue); margin-top: 2px; }
.pw-hint b { color: var(--text); }

/* Vertical tracker (review status + "what happens next") */
.pw-track { list-style: none; margin: 18px 0 0; padding: 0; }
.pw-track li { position: relative; display: flex; gap: 12px; padding-bottom: 16px; }
.pw-track li:last-child { padding-bottom: 0; }
.pw-track li:not(:last-child)::after {
    content: ''; position: absolute; left: 11px; top: 26px; bottom: 2px; width: 2px; border-radius: 2px; background: var(--border);
}
.pw-track li.is-done::after { background: var(--pw-green); }
.pw-track-dot {
    width: 24px; height: 24px; border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    border: 2px solid var(--border); background: var(--surface); color: #fff; font-size: 10px;
}
.pw-track li.is-done .pw-track-dot { background: var(--pw-green); border-color: var(--pw-green); }
.pw-track li.is-now .pw-track-dot { border-color: var(--pw-amber); background: var(--pw-amber-bg); }
.pw-track li.is-now .pw-track-dot i { width: 8px; height: 8px; border-radius: 50%; background: var(--pw-amber); animation: pwPulse 1.6s ease-in-out infinite; }
.pw-track li.is-you .pw-track-dot { border-color: var(--pw-red); background: var(--pw-red-bg); }
@keyframes pwPulse { 0%,100% { opacity: 1; transform: scale(1); } 50% { opacity: .45; transform: scale(.8); } }
.pw-track li > div { min-width: 0; padding-top: 2px; }
.pw-track b { display: block; font-size: 13.5px; font-weight: 700; color: var(--text); }
.pw-track small { display: block; margin-top: 2px; font-size: 12px; color: var(--text-muted); line-height: 1.45; overflow-wrap: anywhere; }
.pw-track.is-plain { margin-top: 0; }

.pw-how { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.pw-how li { display: flex; gap: 12px; align-items: flex-start; padding: 10px 12px; border-radius: 12px; background: var(--surface-2); }
.pw-how li > span {
    width: 24px; height: 24px; border-radius: 8px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--surface); color: var(--pw-red); font-size: 12px; font-weight: 800;
}
.pw-how b { display: block; font-size: 13px; color: var(--text); }
.pw-how small { display: block; font-size: 12px; color: var(--text-muted); margin-top: 1px; }

/* Callouts + notes */
.pw-callout {
    display: flex; gap: 12px; margin-top: 14px; padding: 12px 14px; border-radius: 12px;
    background: var(--tone-bg); color: var(--text); font-size: 13px; line-height: 1.5;
}
.pw-callout > i { color: var(--tone); margin-top: 3px; }
.pw-callout b { display: block; color: var(--tone); font-size: 12.5px; }
.pw-callout p { margin: 2px 0 0; overflow-wrap: anywhere; }
.pw-note {
    display: flex; align-items: flex-start; gap: 10px; margin: 0 0 14px; padding: 10px 14px; border-radius: 12px;
    background: var(--tone-bg); font-size: 12.5px; line-height: 1.5; color: var(--text);
}
.pw-note i { color: var(--tone); margin-top: 3px; font-size: 12px; }
.pw-note p { margin: 0; }
.pw-note b { font-weight: 700; }
#pwFormErr { margin: 0 0 14px; }

/* ── KPI tiles ── */
.pw-kpis { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 16px; }
.pw-kpi {
    position: relative; display: flex; flex-direction: column; min-width: 0;
    padding: 18px 20px; border-radius: 16px;
    background: var(--surface); border: 1px solid var(--border); box-shadow: var(--shadow-sm);
}
.pw-kpi-head { display: flex; align-items: center; gap: 10px; }
.pw-kpi-ico {
    width: 32px; height: 32px; border-radius: 9px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tone-bg); color: var(--tone); font-size: 13px;
}
.pw-kpi-label { font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
.pw-kpi-val { margin-top: 14px; font-size: 26px; font-weight: 800; color: var(--text); letter-spacing: -.5px; line-height: 1.1; }
.pw-kpi-val.is-empty { font-size: 18px; color: var(--text-muted); letter-spacing: 0; }
.pw-kpi-sub { margin-top: 4px; font-size: 12.5px; color: var(--text-muted); }
.pw-kpi-foot { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: auto; padding-top: 14px; }
.pw-kpi-note { font-size: 12px; color: var(--text-muted); }
.pw-kpi-foot .pw-link { margin-left: auto; }

/* Month columns: one series, one hue */
.pw-spark { display: flex; align-items: flex-end; gap: 6px; margin-top: auto; padding-top: 14px; }
.pw-spark-col { flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: stretch; gap: 6px; cursor: default; border-radius: 6px; }
.pw-spark-plot { position: relative; height: 52px; display: flex; align-items: flex-end; border-bottom: 1px solid var(--border); }
.pw-spark-bar { display: block; width: 100%; max-width: 26px; margin: 0 auto; border-radius: 4px 4px 0 0; background: var(--pw-s1); transition: opacity .15s ease; }
.pw-spark-bar.is-zero { height: 2px !important; background: var(--border); border-radius: 2px; }
.pw-spark:hover .pw-spark-bar:not(.is-zero) { opacity: .45; }
.pw-spark .pw-spark-col:hover .pw-spark-bar, .pw-spark .pw-spark-col:focus-visible .pw-spark-bar { opacity: 1; }
.pw-spark-x { text-align: center; font-size: 10.5px; font-weight: 600; color: var(--text-muted); }

/* Method split: part-to-whole stacked bar, 2px surface gaps */
.pw-split { display: flex; gap: 2px; height: 12px; margin-top: 18px; }
.pw-split-seg { flex-basis: 0; min-width: 6px; border-radius: 3px; transition: opacity .15s ease; }
.pw-split-seg:first-child { border-radius: 4px 3px 3px 4px; }
.pw-split-seg:last-child { border-radius: 3px 4px 4px 3px; }
.pw-split:hover .pw-split-seg { opacity: .45; }
.pw-split .pw-split-seg:hover { opacity: 1; }
.pw-legend { list-style: none; margin: 14px 0 0; padding: 0; display: grid; gap: 7px; }
.pw-legend li { display: flex; align-items: center; gap: 9px; font-size: 12.5px; color: var(--text); }
.pw-legend i { width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
.pw-legend span { flex: 1; min-width: 0; }
.pw-legend b { font-weight: 700; font-variant-numeric: tabular-nums; }
.pw-legend small { width: 38px; text-align: right; font-size: 12px; color: var(--text-muted); font-variant-numeric: tabular-nums; }

/* Tooltip */
.pw-tip {
    position: fixed; z-index: 2200; pointer-events: none; transform: translate(-50%, calc(-100% - 8px));
    padding: 7px 10px; border-radius: 9px; background: #111316; color: #fff; box-shadow: 0 8px 20px -6px rgba(0,0,0,.35);
    font-size: 12px; line-height: 1.35; white-space: nowrap;
}
.pw-tip b { display: block; font-size: 11px; font-weight: 600; color: rgba(255,255,255,.65); }
[data-theme="dark"] .pw-tip { background: #f0f0f4; color: #111316; }
[data-theme="dark"] .pw-tip b { color: rgba(17,19,22,.6); }

/* ── History panel ── */
.pw-panel { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; box-shadow: var(--shadow-sm); }
.pw-panel-head {
    display: flex; align-items: center; justify-content: space-between; gap: 12px 16px; flex-wrap: wrap;
    padding: 14px 16px 14px 20px; border-bottom: 1px solid var(--border);
}
.pw-panel-title { display: flex; align-items: baseline; gap: 10px; }
.pw-panel-title h3 { margin: 0; font-size: 15px; font-weight: 700; color: var(--text); }
.pw-panel-title span { font-size: 12.5px; color: var(--text-muted); }
.pw-bar { display: flex; align-items: center; gap: 10px; flex: 1; justify-content: flex-end; min-width: 0; }
.pw-search {
    flex: 0 1 300px; min-width: 0; display: flex; align-items: center; gap: 10px;
    height: 40px; padding: 0 14px; margin: 0; border-radius: 10px;
    background: var(--surface-2); border: 1px solid transparent; cursor: text;
    transition: border-color .15s ease, background .15s ease, box-shadow .15s ease;
}
.pw-search:focus-within { background: var(--surface); border-color: var(--pw-red); box-shadow: 0 0 0 3px var(--pw-red-bg); }
.pw-search i { font-size: 13px; color: var(--text-light); }
.pw-search input { flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; padding: 0; font: inherit; font-size: 13.5px; color: var(--text); }
.pw-search input::placeholder { color: var(--text-light); }
.pw-seg { display: inline-flex; gap: 2px; padding: 3px; border-radius: 10px; background: var(--surface-2); flex-shrink: 0; }
.pw-seg button {
    display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 12px; border: 0; border-radius: 8px;
    background: transparent; font: inherit; font-size: 12.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; cursor: pointer;
    transition: background .15s ease, color .15s ease, box-shadow .15s ease;
}
.pw-seg button b {
    min-width: 20px; height: 18px; padding: 0 6px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center;
    background: var(--pw-track); font-size: 11px; font-weight: 700; font-variant-numeric: tabular-nums;
}
.pw-seg button:hover { color: var(--text); }
.pw-seg button[aria-pressed="true"] { background: var(--surface); color: var(--text); box-shadow: 0 1px 2px rgba(16,24,40,.08), 0 1px 3px rgba(16,24,40,.06); }
.pw-seg button[aria-pressed="true"] b { background: var(--text); color: var(--surface); }

.pw-list { border-radius: 0 0 16px 16px; overflow: hidden; }
.pw-group-h {
    display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin: 0;
    padding: 16px 20px 6px; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted);
}
.pw-group-h span { font-weight: 600; letter-spacing: 0; text-transform: none; font-size: 12px; color: var(--text-muted); font-variant-numeric: tabular-nums; }
.pw-row {
    position: relative; display: flex; align-items: center; gap: 14px; width: 100%;
    padding: 12px 20px; border: 0; background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer;
    transition: background .15s ease;
}
.pw-row + .pw-row::before { content: ''; position: absolute; top: 0; left: 74px; right: 20px; height: 1px; background: var(--border); }
.pw-row:hover { background: var(--surface-2); }
.pw-row:focus-visible { outline-offset: -2px; }
.pw-row-ico {
    width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--tone-bg); color: var(--tone); font-size: 15px;
}
.pw-row-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px; }
.pw-row-title { display: flex; align-items: center; gap: 8px; min-width: 0; }
.pw-row-plan { font-size: 14px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pw-crown { font-size: 11px; color: #d4a843; }
.pw-row-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 4px 14px; font-size: 12px; color: var(--text-muted); }
.pw-row-meta > span { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
.pw-row-meta i { font-size: 11px; color: var(--text-light); }
.pw-row-end { display: flex; flex-direction: column; align-items: flex-end; gap: 3px; flex-shrink: 0; }
.pw-row-amt { font-size: 14.5px; font-weight: 700; color: var(--text); font-variant-numeric: tabular-nums; }
.pw-row.is-failed .pw-row-amt { color: var(--text-muted); text-decoration: line-through; font-weight: 600; }
.pw-row-date { font-size: 12px; color: var(--text-muted); font-variant-numeric: tabular-nums; }
/* Trailing pill: "Receipt" (paid) or "Details" — same width, so the amounts line up */
.pw-row-rc {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-width: 92px; height: 30px; padding: 0 11px;
    border-radius: 9px; flex-shrink: 0;
    border: 1px solid var(--border); background: var(--surface); color: var(--text-muted); font-size: 12px; font-weight: 600;
    transition: background .15s ease, border-color .15s ease, color .15s ease;
}
.pw-row-rc i { font-size: 11px; }
.pw-row-rc.is-plain { border-color: transparent; background: transparent; }
.pw-row-rc.is-plain i { font-size: 10px; transition: transform .15s ease; }
.pw-row:hover .pw-row-rc { border-color: var(--pw-red); background: var(--pw-red-bg); color: var(--pw-red); }
.pw-row:hover .pw-row-rc.is-plain { border-color: transparent; background: transparent; }
.pw-row:hover .pw-row-rc.is-plain i { transform: translateX(2px); }

.pw-empty { text-align: center; padding: 56px 20px 60px; }
.pw-empty.is-small { padding: 36px 20px 40px; }
.pw-empty-ico {
    width: 64px; height: 64px; margin: 0 auto 14px; border-radius: 20px;
    display: flex; align-items: center; justify-content: center;
    background: var(--pw-red-bg); color: var(--pw-red); font-size: 24px;
}
.pw-empty h4 { font-size: 16px; font-weight: 700; color: var(--text); margin: 0 0 4px; }
.pw-empty p { font-size: 13px; color: var(--text-muted); margin: 0 auto; max-width: 340px; }
.pw-empty .pw-btn { margin-top: 16px; }

/* ── Overlays: sheet + drawer ── */
.pw-layer { position: fixed; inset: 0; z-index: 2100; display: flex; }
.pw-scrim { position: absolute; inset: 0; background: rgba(15,17,21,.5); backdrop-filter: blur(2px); opacity: 0; transition: opacity .2s ease; }
.pw-layer.is-open .pw-scrim { opacity: 1; }
.pw-dialog {
    position: relative; display: flex; flex-direction: column; min-height: 0;
    background: var(--surface); color: var(--text); box-shadow: 0 24px 60px -12px rgba(0,0,0,.4);
}
.pw-sheet { align-items: center; justify-content: center; padding: 24px; }
.pw-sheet .pw-dialog {
    width: min(760px, 100%); max-height: calc(100vh - 48px); border-radius: 20px;
    opacity: 0; transform: translateY(12px) scale(.98); transition: opacity .2s ease, transform .2s ease;
}
.pw-sheet.is-open .pw-dialog { opacity: 1; transform: none; }
.pw-drawer { justify-content: flex-end; }
.pw-drawer .pw-dialog {
    width: min(500px, 100%); height: 100%; border-radius: 20px 0 0 20px;
    transform: translateX(100%); transition: transform .24s cubic-bezier(.4,0,.2,1);
}
.pw-drawer.is-open .pw-dialog { transform: none; }
.pw-dlg-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 18px 20px 14px 24px; }
.pw-dlg-title { display: flex; align-items: center; gap: 12px; min-width: 0; }
.pw-dlg-ico {
    width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--pw-red-bg); color: var(--pw-red); font-size: 16px;
}
.pw-dlg-title h3 { margin: 0; font-size: 17px; font-weight: 700; color: var(--text); }
.pw-dlg-title p { margin: 1px 0 0; font-size: 12.5px; color: var(--text-muted); }
.pw-dlg-body { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; padding: 18px 24px 22px; }
.pw-drawer .pw-dlg-body { border-top: 1px solid var(--border); background: var(--pw-desk); padding-top: 20px; }
.pw-dlg-foot {
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 14px 20px 14px 24px; border-top: 1px solid var(--border);
}
.pw-foot-btns { display: flex; gap: 8px; margin-left: auto; }
.pw-total { display: flex; flex-direction: column; line-height: 1.15; }
.pw-total span { font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.pw-total b { font-size: 19px; font-weight: 800; color: var(--text); font-variant-numeric: tabular-nums; }

/* Stepper */
.pw-steps { display: flex; gap: 8px; list-style: none; margin: 0; padding: 0 24px 16px; border-bottom: 1px solid var(--border); }
.pw-steps li { flex: 1; display: flex; align-items: center; gap: 8px; font-size: 12.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; }
.pw-steps li:last-child { flex: 0 0 auto; }
.pw-steps li > span {
    width: 24px; height: 24px; border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--surface-2); color: var(--text-muted); font-size: 11.5px; font-weight: 700;
    transition: background .2s ease, color .2s ease, box-shadow .2s ease;
}
.pw-steps li:not(:last-child)::after { content: ''; flex: 1; height: 2px; border-radius: 2px; background: var(--border); margin-left: 4px; transition: background .2s ease; }
.pw-steps li.is-current { color: var(--text); }
.pw-steps li.is-current > span { background: var(--pw-red); color: #fff; box-shadow: 0 0 0 4px var(--pw-red-bg); }
.pw-steps li.is-done > span { background: var(--pw-green); color: #fff; }
.pw-steps li.is-done::after { background: var(--pw-green) !important; }

/* Plan cards */
.pw-plans { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.pw-plan {
    position: relative; display: flex; flex-direction: column; gap: 8px; margin: 0;
    padding: 16px 16px 14px; border-radius: 16px; border: 1.5px solid var(--border); background: var(--surface);
    cursor: pointer; transition: border-color .15s ease, box-shadow .15s ease, transform .15s ease;
}
.pw-plan:hover { border-color: var(--border-strong, var(--border)); transform: translateY(-1px); box-shadow: var(--shadow-sm); }
.pw-plan.is-premium { background: linear-gradient(180deg, var(--pw-gold-bg), var(--surface) 70%); }
.pw-plan input, .pw-method input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
.pw-plan.is-picked { border-color: var(--pw-red); box-shadow: 0 0 0 3px var(--pw-red-bg); transform: none; }
.pw-plan:has(input:focus-visible), .pw-method:has(input:focus-visible) { outline: 2px solid var(--pw-red); outline-offset: 2px; }
.pw-plan-check {
    position: absolute; top: 14px; right: 14px; width: 22px; height: 22px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    border: 1.5px solid var(--border-strong, var(--border)); color: transparent; font-size: 10px;
    transition: background .15s ease, border-color .15s ease, color .15s ease;
}
.pw-plan.is-picked .pw-plan-check { background: var(--pw-red); border-color: var(--pw-red); color: #fff; }
.pw-plan-name { padding-right: 30px; font-size: 14.5px; font-weight: 700; color: var(--text); }
.pw-plan-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.pw-plan-tags:empty { display: none; }
.pw-plan-price { display: flex; align-items: baseline; gap: 5px; margin-top: 2px; }
.pw-plan-price b { font-size: 24px; font-weight: 800; color: var(--text); letter-spacing: -.5px; }
.pw-plan-price small { font-size: 12.5px; color: var(--text-muted); font-weight: 600; }
.pw-plan-save { margin-top: -6px; font-size: 12px; font-weight: 600; color: var(--pw-green); }
.pw-plan-perks { list-style: none; margin: 4px 0 0; padding: 10px 0 0; border-top: 1px dashed var(--border); display: grid; gap: 5px; }
.pw-plan-perks li { display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: var(--text-muted); }
.pw-plan-perks li i { width: 14px; font-size: 10.5px; text-align: center; color: var(--text-light); }
.pw-plan-perks li.is-on { color: var(--text); }
.pw-plan-perks li.is-on i { color: var(--pw-green); }
.pw-plans.is-single { grid-template-columns: minmax(0, 1fr); }
.pw-plans.is-single .pw-plan-perks { grid-template-columns: repeat(2, minmax(0, 1fr)); }
/* Membership / Personal training switch */
.pw-kinds { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
.pw-kind {
    display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 14px; text-align: left;
    border: 1.5px solid var(--border); background: var(--surface); color: var(--text); font: inherit; cursor: pointer;
    transition: border-color .15s ease, box-shadow .15s ease, background .15s ease;
}
.pw-kind > i { width: 36px; height: 36px; border-radius: 10px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: var(--surface-2); color: var(--text-muted); font-size: 14px; transition: background .15s ease, color .15s ease; }
.pw-kind b { display: block; font-size: 13.5px; }
.pw-kind small { display: block; font-size: 12px; color: var(--text-muted); }
.pw-kind:hover { border-color: var(--border-strong, var(--border)); }
.pw-kind:focus-visible { outline: 2px solid var(--pw-red); outline-offset: 2px; }
.pw-kind[aria-pressed="true"] { border-color: var(--pw-red); box-shadow: 0 0 0 3px var(--pw-red-bg); }
.pw-kind[aria-pressed="true"] > i { background: var(--pw-red); color: #fff; }
.pw-kind[data-kind="pt"][aria-pressed="true"] > i { background: #d4a843; }
[data-kind-pane="pt"] .pw-field .pw-label { margin-top: 18px; }
/* Method cards */
.pw-methods { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
.pw-method {
    position: relative; display: flex; align-items: center; gap: 12px; margin: 0; padding: 12px 14px;
    border-radius: 14px; border: 1.5px solid var(--border); background: var(--surface); cursor: pointer;
    transition: border-color .15s ease, box-shadow .15s ease;
}
.pw-method:hover { border-color: var(--border-strong, var(--border)); }
.pw-method.is-picked { border-color: var(--pw-red); box-shadow: 0 0 0 3px var(--pw-red-bg); }
.pw-method-ico { width: 38px; height: 38px; border-radius: 11px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: var(--tone-bg); color: var(--tone); font-size: 15px; }
.pw-method b { display: block; font-size: 13.5px; color: var(--text); }
.pw-method small { display: block; font-size: 12px; color: var(--text-muted); }

/* Fields */
.pw-field .pw-label { margin-top: 16px; margin-bottom: 8px; }
.pw-req { color: var(--pw-red); }
.pw-opt { font-weight: 500; letter-spacing: 0; text-transform: none; color: var(--text-muted); margin-left: 4px; }
.pw-input {
    display: block; width: 100%; padding: 10px 14px; border-radius: 11px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font: inherit; font-size: 14px; outline: 0; resize: vertical;
    transition: border-color .15s ease, box-shadow .15s ease;
}
.pw-input.pw-mono { font-size: 14px; letter-spacing: .04em; }
.pw-input::placeholder { color: var(--text-light); letter-spacing: 0; }
.pw-input:focus { border-color: var(--pw-red); box-shadow: 0 0 0 3px var(--pw-red-bg); }
.pw-input.is-invalid { border-color: var(--pw-red); }
.pw-help { display: block; margin-top: 6px; font-size: 12px; color: var(--text-muted); }
.pw-field-err { display: flex; align-items: center; gap: 6px; margin: 6px 0 0; font-size: 12.5px; font-weight: 600; color: var(--pw-red); }
#pwPlanErr { margin-top: 12px; }
.pw-drop {
    display: flex; flex-direction: column; align-items: center; gap: 4px; width: 100%;
    padding: 20px; border-radius: 14px; border: 1.5px dashed var(--border-strong, var(--border));
    background: var(--surface-2); color: var(--text); font: inherit; cursor: pointer;
    transition: border-color .15s ease, background .15s ease;
}
.pw-drop i { font-size: 22px; color: var(--pw-red); margin-bottom: 4px; }
.pw-drop b { font-size: 13.5px; }
.pw-drop small { font-size: 12px; color: var(--text-muted); }
.pw-drop:hover, .pw-drop.is-over { border-color: var(--pw-red); background: var(--pw-red-bg); }
.pw-file { display: flex; align-items: center; gap: 12px; padding: 10px; border-radius: 14px; border: 1px solid var(--border); background: var(--surface-2); }
.pw-file-thumb {
    width: 48px; height: 48px; border-radius: 10px; flex-shrink: 0; overflow: hidden;
    display: flex; align-items: center; justify-content: center; background: var(--pw-red-bg); color: var(--pw-red); font-size: 20px;
}
.pw-file-thumb img { width: 100%; height: 100%; object-fit: cover; }
.pw-file-txt { flex: 1; min-width: 0; }
.pw-file-txt b { display: block; font-size: 13px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pw-file-txt small { font-size: 12px; color: var(--text-muted); }

/* Review + receipt details */
.pw-rv-plan {
    display: flex; align-items: center; justify-content: space-between; gap: 16px;
    padding: 16px 18px; border-radius: 16px; background: var(--surface-2);
}
.pw-rv-plan small { display: block; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.pw-rv-plan b { display: block; font-size: 16px; color: var(--text); margin-top: 2px; }
.pw-rv-plan span { font-size: 12.5px; color: var(--text-muted); }
.pw-rv-amt { font-size: 26px; font-weight: 800; color: var(--text); letter-spacing: -.5px; white-space: nowrap; }
.pw-dl { margin: 14px 0 0; display: grid; }
.pw-dl > div { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; padding: 10px 0; border-bottom: 1px solid var(--border); }
.pw-dl > div:last-child { border-bottom: 0; }
.pw-dl dt { font-size: 12.5px; font-weight: 500; color: var(--text-muted); flex-shrink: 0; }
.pw-dl dd { margin: 0; font-size: 13px; font-weight: 600; color: var(--text); text-align: right; min-width: 0; overflow-wrap: anywhere; display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
.pw-dl dd > i { color: var(--text-muted); font-size: 12px; }
.pw-dl dd.is-note { display: block; font-weight: 500; white-space: pre-line; }
.pw-copy {
    width: 26px; height: 26px; border-radius: 7px; border: 0; background: transparent; color: var(--text-muted);
    display: inline-flex; align-items: center; justify-content: center; font-size: 12px; cursor: pointer; flex-shrink: 0;
}
.pw-copy:hover { background: var(--surface-2); color: var(--text); }
.pw-copy.is-copied { color: var(--pw-green); }
/* Receipt: a paper slip on a "desk" — dark brand letterhead, stamp, line items, torn edge */
.pw-paper-wrap { filter: drop-shadow(0 1px 1px rgba(16,24,40,.06)) drop-shadow(0 14px 24px rgba(16,24,40,.11)); }
[data-theme="dark"] .pw-paper-wrap { filter: drop-shadow(0 14px 24px rgba(0,0,0,.4)); }
.pw-paper {
    --z: 7px;
    background: var(--pw-paper); border-radius: 16px 16px 0 0; overflow: hidden;
    padding-bottom: calc(var(--z) + 8px);
    -webkit-mask: conic-gradient(from -45deg at bottom, #0000, #000 1deg 89deg, #0000 90deg) 50% / calc(2 * var(--z)) 100%;
            mask: conic-gradient(from -45deg at bottom, #0000, #000 1deg 89deg, #0000 90deg) 50% / calc(2 * var(--z)) 100%;
}
.pw-pp-head {
    position: relative; isolation: isolate; display: flex; align-items: center; justify-content: space-between; gap: 14px;
    padding: 16px 20px; color: #fff;
    background:
        radial-gradient(120% 140% at 100% 0%, rgba(220,53,69,.5) 0, transparent 55%),
        linear-gradient(135deg, #23262c 0%, #111316 100%);
}
.pw-pp-head::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background: repeating-linear-gradient(115deg, rgba(255,255,255,.035) 0 2px, transparent 2px 14px);
}
.pw-pp-head img { height: 42px; width: auto; flex-shrink: 0; margin: -4px 0 -4px -6px; }
.pw-pp-co { min-width: 0; text-align: right; font-size: 11.5px; line-height: 1.45; color: rgba(255,255,255,.66); }
.pw-pp-co b { display: block; font-size: 13px; color: #fff; }
.pw-pp-co span { display: block; overflow-wrap: anywhere; }
.pw-pp-body { padding: 18px 20px 4px; color: var(--text); }
.pw-pp-title { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.pw-pp-title small, .pw-pp-amt small, .pw-pp-grid dt {
    display: block; font-size: 10.5px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--text-muted);
}
.pw-pp-no { display: flex; align-items: center; gap: 2px; margin-top: 3px; }
.pw-pp-no b { font-size: 16px; font-weight: 800; letter-spacing: .02em; }
.pw-stamp {
    flex-shrink: 0; display: inline-flex; flex-direction: column; align-items: center; gap: 1px;
    margin: 2px 2px 0 0; padding: 6px 12px 5px; border-radius: 9px; border: 2px solid var(--tone); color: var(--tone);
    box-shadow: inset 0 0 0 2px var(--pw-paper), inset 0 0 0 3px var(--tone);
    transform: rotate(-7deg); opacity: .92;
}
.pw-stamp b { font-size: 15px; font-weight: 900; letter-spacing: .14em; line-height: 1.1; white-space: nowrap; }
.pw-stamp small { font-size: 9.5px; font-weight: 700; letter-spacing: .04em; white-space: nowrap; }
.pw-stamp.is-long b { font-size: 12px; letter-spacing: .1em; }
.pw-pp-amt { margin-top: 16px; }
.pw-pp-amt b { display: block; margin-top: 2px; font-size: 34px; font-weight: 800; letter-spacing: -1px; line-height: 1.1; font-variant-numeric: tabular-nums; }
.pw-paper.is-failed .pw-pp-amt b { color: var(--text-muted); text-decoration: line-through; text-decoration-thickness: 2px; }
.pw-pp-grid {
    display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 18px; margin: 18px 0 0; padding: 16px 0 0;
    border-top: 1.5px dashed var(--border);
}
.pw-pp-grid dd { margin: 4px 0 0; min-width: 0; font-size: 13.5px; font-weight: 700; color: var(--text); overflow-wrap: anywhere; }
.pw-pp-grid dd > small { display: block; margin-top: 1px; font-size: 12px; font-weight: 500; color: var(--text-muted); }
.pw-pp-grid dd i { margin-right: 5px; font-size: 12px; color: var(--text-muted); }
.pw-pp-grid .pw-pp-ref { display: flex; align-items: center; gap: 2px; }
.pw-pp-items { width: 100%; margin-top: 18px; border-collapse: collapse; font-size: 13px; }
.pw-pp-items th { padding: 8px 10px; background: var(--pw-track); font-size: 10.5px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--text-muted); text-align: left; }
.pw-pp-items thead th:first-child { border-radius: 8px 0 0 8px; }
.pw-pp-items thead th:last-child { border-radius: 0 8px 8px 0; text-align: right; }
.pw-pp-items td { padding: 10px; border-bottom: 1px solid var(--border); vertical-align: top; }
.pw-pp-items td:last-child { text-align: right; font-weight: 700; white-space: nowrap; font-variant-numeric: tabular-nums; }
.pw-pp-items td b { display: block; font-weight: 700; color: var(--text); }
.pw-pp-items td small { display: block; margin-top: 2px; font-size: 12px; color: var(--text-muted); overflow-wrap: anywhere; }
.pw-pp-items tr.is-minus td:last-child { color: var(--pw-green); }
.pw-pp-items tfoot th, .pw-pp-items tfoot td { padding: 12px 10px; border: 0; background: var(--pw-red-bg); }
.pw-pp-items tfoot th { border-radius: 10px 0 0 10px; font-size: 12px; color: var(--text); }
.pw-pp-items tfoot td { border-radius: 0 10px 10px 0; font-size: 17px; font-weight: 800; color: var(--pw-red); }
.pw-paper.is-failed .pw-pp-items tfoot td { color: var(--text-muted); text-decoration: line-through; }
.pw-pp-verify { display: flex; align-items: flex-start; gap: 8px; margin: 14px 0 0; font-size: 12.5px; color: var(--text-muted); line-height: 1.45; }
.pw-pp-verify i { margin-top: 2px; color: var(--tone); }
.pw-pp-verify b { color: var(--text); font-weight: 600; }
.pw-pp-thanks { margin: 16px 0 0; padding-top: 14px; border-top: 1.5px dashed var(--border); text-align: center; font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
.pw-rc-after { margin-top: 16px; }
.pw-rc-after > .pw-callout:first-child { margin-top: 0; }
.pw-rc-sec h5 { margin: 18px 0 10px; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.pw-rc-note { margin: 0; padding: 12px 14px; border-radius: 12px; background: var(--pw-paper); font-size: 13px; color: var(--text); line-height: 1.5; white-space: pre-line; overflow-wrap: anywhere; }
.pw-rc-nav { display: flex; gap: 2px; margin-left: auto; }
.pw-rc-nav .pw-x:disabled { opacity: .3; cursor: default; background: transparent; }
.pw-foot-note { display: flex; align-items: center; gap: 8px; min-width: 0; font-size: 12.5px; color: var(--text-muted); }
.pw-foot-note i { color: var(--pw-amber); }
.pw-proof { display: block; border-radius: 14px; overflow: hidden; border: 1px solid var(--border); background: var(--surface-2); }
.pw-proof img { display: block; width: 100%; max-height: 260px; object-fit: contain; background: var(--surface-2); }
.pw-proof-pdf { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 14px; border: 1px solid var(--border); color: var(--text); text-decoration: none; font-size: 13px; font-weight: 600; }
.pw-proof-pdf > i:first-child { font-size: 22px; color: var(--pw-red); }
.pw-proof-pdf > i:last-child { margin-left: auto; font-size: 12px; color: var(--text-muted); }
.pw-proof-pdf:hover { background: var(--surface-2); color: var(--text); }
.pw-muted { font-size: 13px; color: var(--text-muted); margin: 0; }

/* Success */
.pw-done { text-align: center; padding: 18px 0 8px; }
.pw-done-ico {
    width: 72px; height: 72px; margin: 0 auto 14px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    background: var(--pw-green-bg); color: var(--pw-green); font-size: 28px;
    animation: pwPop .35s cubic-bezier(.2,1.4,.4,1) both;
}
@keyframes pwPop { from { transform: scale(.6); opacity: 0; } to { transform: none; opacity: 1; } }
.pw-done h3 { margin: 0 0 6px; font-size: 20px; font-weight: 800; color: var(--text); }
.pw-done > p { margin: 0 auto; max-width: 420px; font-size: 13.5px; color: var(--text-muted); line-height: 1.55; }
.pw-done-card { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; max-width: 420px; margin: 18px auto 0; }
.pw-done-card > div { padding: 12px 14px; border-radius: 14px; background: var(--surface-2); text-align: left; }
.pw-done-card small { display: block; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.pw-done-card b { display: block; margin-top: 3px; font-size: 15px; color: var(--text); }

/* ── Responsive ── */
@media (max-width: 1180px) {
    .pw-top { grid-template-columns: minmax(0, 1fr); }
    .pw-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .pw-kpis .pw-kpi:first-child { grid-column: 1 / -1; }
}
@media (max-width: 640px) {
    .pw-head { margin-bottom: var(--jc-space-4); }
    .pw-head > .pw-btn { width: 100%; }
    .pw-mcard { padding: 18px 18px 20px; }
    .pw-mc-fig b { font-size: 44px; }
    .pw-mc-fig b.is-word { font-size: 30px; }
    .pw-mc-facts { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 4px 12px; width: 100%; }
    .pw-mc-facts dd { font-size: 12.5px; white-space: normal; }
    .pw-mc-acts { width: 100%; }
    .pw-mc-acts .pw-btn { flex: 1; }
    .pw-kpis { grid-template-columns: minmax(0, 1fr); }
    .pw-panel-head { padding: 14px; }
    .pw-bar { flex-direction: column; align-items: stretch; flex-basis: 100%; }
    .pw-search { flex: 1 1 auto; }
    .pw-seg { display: flex; overflow-x: auto; scrollbar-width: none; }
    .pw-seg::-webkit-scrollbar { display: none; }
    .pw-seg button { flex: 1 0 auto; justify-content: center; }
    .pw-group-h { padding: 14px 14px 6px; }
    .pw-row { padding: 12px 14px; gap: 12px; }
    .pw-row + .pw-row::before { left: 62px; right: 14px; }
    .pw-row-ico { width: 36px; height: 36px; border-radius: 10px; font-size: 14px; }
    .pw-row-meta .pw-mono { display: none; }
    .pw-row-rc { min-width: 0; width: 30px; padding: 0; }
    .pw-row-rc span { display: none; }
    .pw-row-title { flex-wrap: wrap; row-gap: 3px; }   /* the status tag drops under a long plan name */
    .pw-pp-head { padding: 14px 16px; }
    .pw-pp-head img { height: 36px; }
    .pw-pp-body { padding: 16px 16px 4px; }
    .pw-pp-amt b { font-size: 30px; }
    .pw-pp-items th, .pw-pp-items td { padding-left: 8px; padding-right: 8px; }

    .pw-sheet { padding: 0; align-items: flex-end; }
    .pw-sheet .pw-dialog { width: 100%; max-height: 94vh; border-radius: 20px 20px 0 0; transform: translateY(24px); }
    .pw-drawer { align-items: flex-end; }
    .pw-drawer .pw-dialog { width: 100%; height: auto; max-height: 90vh; border-radius: 20px 20px 0 0; transform: translateY(100%); }
    .pw-dlg-head { padding: 16px 14px 12px 18px; }
    .pw-dlg-body { padding: 16px 18px 20px; }
    .pw-dlg-foot { padding: 12px 14px 12px 18px; }
    .pw-steps { padding: 0 18px 14px; }
    .pw-plans, .pw-methods { grid-template-columns: minmax(0, 1fr); }
    .pw-plans.is-single .pw-plan-perks { grid-template-columns: minmax(0, 1fr); }
    .pw-kind { padding: 10px 12px; gap: 10px; }
    .pw-kind > i { width: 32px; height: 32px; }
    .pw-done-card { grid-template-columns: minmax(0, 1fr); }
}
@media (prefers-reduced-motion: reduce) {
    .pw-plan, .pw-row, .pw-btn, .pw-sheet .pw-dialog, .pw-drawer .pw-dialog, .pw-mc-meter i { transition: none; }
    .pw-track li.is-now .pw-track-dot i, .pw-done-ico { animation: none; }
}
</style>

<script>
(function () {
    // dashboard.php re-injects fragment scripts globally on every visit,
    // so everything stays inside this IIFE.
    const root = document.getElementById('pwRoot');
    if (!root) return;

    const DATA = <?= $pw_json ?>;
    const $  = (sel, ctx) => (ctx || root).querySelector(sel);
    const $$ = (sel, ctx) => Array.from((ctx || root).querySelectorAll(sel));
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const peso = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const FOCUSABLE = 'button:not([disabled]), [href], input:not([disabled]):not([type="hidden"]), textarea, select, [tabindex]:not([tabindex="-1"])';
    const visible = el => el.offsetParent !== null || el.getClientRects().length > 0;

    function reloadPage() {
        if (typeof window.loadContent === 'function') window.loadContent('payments.php', 'My Payments');
        else location.reload();
    }

    /* ── Overlays ─────────────────────────────────────────── */
    const sheet  = $('#pwSheet');
    const drawer = $('#pwDrawer');
    let openLayer = null, lastFocus = null, sheetDone = false;

    function openOverlay(el) {
        if (openLayer && openLayer !== el) closeOverlay(openLayer, true);
        else lastFocus = document.activeElement;
        el.hidden = false;
        document.documentElement.classList.add('pw-lock');
        void el.offsetHeight;
        el.classList.add('is-open');
        openLayer = el;
        setTimeout(() => {
            // [data-autofocus] first (the receipt drawer's Close), else the first control
            const dlg = el.querySelector('.pw-dialog');
            const f = dlg.querySelector('[data-autofocus]') || $$(FOCUSABLE, dlg).find(visible);
            if (f) f.focus({ preventScroll: true });
        }, 80);
    }
    function closeOverlay(el, handoff) {
        el = el || openLayer;
        if (!el) return;
        el.classList.remove('is-open');
        if (openLayer === el) openLayer = null;
        setTimeout(() => { if (!el.classList.contains('is-open')) el.hidden = true; }, 240);
        if (handoff) return;
        document.documentElement.classList.remove('pw-lock');
        if (lastFocus && document.contains(lastFocus)) lastFocus.focus({ preventScroll: true });
        if (el === sheet && sheetDone) reloadPage();
    }

    function onKey(e) {
        if (!document.body.contains(root)) {
            document.removeEventListener('keydown', onKey);
            document.documentElement.classList.remove('pw-lock');
            return;
        }
        if (!openLayer) return;
        if (e.key === 'Escape') { e.preventDefault(); closeOverlay(); return; }
        if (e.key === 'Tab') {
            const f = $$(FOCUSABLE, openLayer.querySelector('.pw-dialog')).filter(visible);
            if (!f.length) return;
            const first = f[0], last = f[f.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    }
    if (window.__pwKeyHandler) document.removeEventListener('keydown', window.__pwKeyHandler);
    window.__pwKeyHandler = onKey;
    document.addEventListener('keydown', onKey);

    /* ── Chart tooltip ────────────────────────────────────── */
    const tip = $('#pwTip');
    function showTip(t) {
        tip.innerHTML = '<b>' + esc(t.dataset.tipH) + '</b>' + esc(t.dataset.tipV);
        const r = t.getBoundingClientRect();
        const bar = t.querySelector('.pw-spark-bar:not(.is-zero)');
        tip.style.left = (r.left + r.width / 2) + 'px';
        tip.style.top  = (bar ? bar.getBoundingClientRect().top : r.top) + 'px';
        tip.hidden = false;
    }
    const hideTip = () => { tip.hidden = true; };
    root.addEventListener('mouseover', e => { const t = e.target.closest('[data-tip-h]'); if (t) showTip(t); });
    root.addEventListener('mouseout',  e => { const t = e.target.closest('[data-tip-h]'); if (t && !t.contains(e.relatedTarget)) hideTip(); });
    root.addEventListener('focusin',   e => { const t = e.target.closest('[data-tip-h]'); if (t) showTip(t); else hideTip(); });
    root.addEventListener('focusout',  hideTip);
    const scroller = document.getElementById('content-area');
    if (scroller) scroller.addEventListener('scroll', hideTip, { passive: true });

    /* ── History filters ──────────────────────────────────── */
    let fStatus = 'all', fQuery = '';
    const search = $('#pwSearch');
    function applyFilters() {
        const q = fQuery.trim().toLowerCase();
        let shown = 0;
        $$('.pw-group').forEach(g => {
            let n = 0;
            $$('.pw-row', g).forEach(r => {
                const ok = (fStatus === 'all' || r.dataset.status === fStatus) && (!q || r.dataset.search.includes(q));
                r.hidden = !ok;
                if (ok) n++;
            });
            g.hidden = n === 0;
            shown += n;
        });
        const none = $('#pwNoMatch');
        if (none) none.hidden = shown > 0;
        $$('[data-filter]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.filter === fStatus)));
        // the count follows the filters: "3 of 12 payments"
        const cnt = $('#pwCount');
        if (cnt) {
            const total = +cnt.dataset.total, filtered = !!q || fStatus !== 'all';
            cnt.textContent = (filtered ? shown + ' of ' : '') + total + ' payment' + (total === 1 ? '' : 's');
        }
    }
    if (search) {
        search.addEventListener('input', () => { fQuery = search.value; applyFilters(); });
        // Esc clears the search, like every other table search box
        search.addEventListener('keydown', e => { if (e.key === 'Escape' && search.value) { e.preventDefault(); search.value = ''; fQuery = ''; applyFilters(); } });
    }

    /* ── Receipt drawer ───────────────────────────────────── */
    const copyBtn = text => `<button type="button" class="pw-copy" data-act="copy" data-copy="${esc(text)}" aria-label="Copy ${esc(text)}"><i class="far fa-copy"></i></button>`;

    // Per status: the slip's kicker, stamp, amount/total labels and drawer subtitle
    const RC = {
        Completed: { kicker: 'Payment receipt',         stamp: 'PAID',         amt: 'Amount paid',      total: 'Total paid',      sub: 'Paid · ready to download' },
        Partial:   { kicker: 'Payment receipt',         stamp: 'PARTIAL',      amt: 'Amount paid',      total: 'Total paid',      sub: 'Partial payment' },
        Refunded:  { kicker: 'Payment receipt',         stamp: 'REFUNDED',     amt: 'Amount refunded',  total: 'Total refunded',  sub: 'Refunded payment' },
        Pending:   { kicker: 'Payment acknowledgement', stamp: 'UNDER REVIEW', amt: 'Amount submitted', total: 'Total submitted', sub: 'Under review · receipt once verified' },
        Failed:    { kicker: 'Rejected payment',        stamp: 'REJECTED',     amt: 'Amount submitted', total: 'Not accepted',    sub: 'Rejected · see the reason below' },
    };
    let rcId = 0;

    // Newer / older = the rows the history currently shows (filters + search apply)
    function rcSiblings() {
        return $$('.pw-row').filter(b => !b.hidden && !b.closest('.pw-group').hidden).map(b => Number(b.dataset.id));
    }
    function syncRcNav() {
        const ids = rcSiblings(), i = ids.indexOf(rcId);
        const nav = $('#pwRcNav');
        nav.hidden = ids.length < 2 || i < 0;
        $('[data-step="-1"]', nav).disabled = i <= 0;
        $('[data-step="1"]', nav).disabled = i < 0 || i >= ids.length - 1;
    }

    function openDrawer(id) {
        const r = DATA.rows[id];
        if (!r) return;
        const rc = RC[r.status] || RC.Pending, iss = DATA.issuer || {}, m = DATA.member || {};
        rcId = r.id;
        $('#pwDrawerTitle').textContent = r.pdf ? 'Receipt' : 'Payment details';
        $('#pwDrawerSub').textContent = rc.sub;

        // who verified it, on the slip
        let verify;
        if (r.status === 'Pending') {
            verify = `<i class="fas fa-hourglass-half"></i><span>Waiting for verification${r.created ? ' · submitted <b>' + esc(r.created) + '</b>' : ''}</span>`;
        } else if (r.status === 'Failed') {
            verify = `<i class="fas fa-circle-xmark"></i><span>Not accepted by your Club Admin. The reason is below.</span>`;
        } else if (r.verified) {
            verify = `<i class="fas fa-circle-check"></i><span>Verified <b>${esc(r.verified)}</b>${r.verifier ? ' by <b>' + esc(r.verifier) + '</b>' : ''}</span>`;
        } else if (r.recorder) {
            verify = `<i class="fas fa-circle-check"></i><span>Recorded at the front desk by <b>${esc(r.recorder)}</b>${r.created ? ' · ' + esc(r.created) : ''}</span>`;
        } else {
            verify = `<i class="fas fa-circle-check"></i><span>Payment confirmed by ${esc(iss.company || 'JC Fitness')}</span>`;
        }

        const lines = (r.lines || []).map(l => `
            <tr class="${l.minus ? 'is-minus' : ''}">
                <td><b>${esc(l.label)}</b>${l.sub ? `<small>${esc(l.sub)}</small>` : ''}</td>
                <td>${esc(l.amount)}</td>
            </tr>`).join('');

        let callout = '';
        if (r.status === 'Pending') {
            callout = `<div class="pw-callout" data-tone="amber"><i class="fas fa-hourglass-half"></i><div><b>Your receipt is on its way</b><p>Your Club Admin is checking this payment. Once it's verified, this becomes your receipt and you can download it as a PDF.</p></div></div>`;
        } else if (r.status === 'Failed') {
            callout = `<div class="pw-callout" data-tone="red"><i class="fas fa-circle-exclamation"></i><div><b>Why it was rejected</b><p>${r.reason ? esc(r.reason) : 'No reason was given. Double-check your reference number and try again.'}</p></div></div>`;
        } else if (r.status === 'Refunded') {
            callout = `<div class="pw-callout" data-tone="blue"><i class="fas fa-rotate-left"></i><div><b>This payment was refunded</b><p>It no longer counts toward your membership. Ask the front desk if you have questions.</p></div></div>`;
        }

        let proof = '';
        if (r.proof && r.proofImage) {
            proof = `<a class="pw-proof" href="${esc(r.proof)}" target="_blank" rel="noopener" title="Open full size"><img src="${esc(r.proof)}" alt="Proof of payment for ${esc(r.receipt)}"></a>`;
        } else if (r.proof) {
            proof = `<a class="pw-proof-pdf" href="${esc(r.proof)}" target="_blank" rel="noopener"><i class="fas fa-file-pdf"></i>Open PDF proof<i class="fas fa-arrow-up-right-from-square"></i></a>`;
        }

        const body = $('#pwDrawerBody');
        body.innerHTML = `
            <div class="pw-paper-wrap">
            <article class="pw-paper ${r.status === 'Failed' ? 'is-failed' : ''}" data-tone="${esc(r.tone)}" aria-label="${esc(rc.kicker + ' ' + r.receipt)}">
                <header class="pw-pp-head">
                    <img src="../assets/images/email_logo_on_dark.png" alt="${esc(iss.company || 'JC Fitness')}">
                    <div class="pw-pp-co">
                        <b>${esc(iss.name || 'JC Fitness')}</b>
                        ${iss.address ? `<span>${esc(iss.address)}</span>` : ''}
                        ${iss.phone ? `<span>${esc(iss.phone)}</span>` : ''}
                    </div>
                </header>
                <div class="pw-pp-body">
                    <div class="pw-pp-title">
                        <div>
                            <small>${esc(rc.kicker)}</small>
                            <div class="pw-pp-no"><b class="pw-mono">${esc(r.receipt)}</b>${copyBtn(r.receipt)}</div>
                        </div>
                        <span class="pw-stamp ${rc.stamp.length > 8 ? 'is-long' : ''}"><b>${esc(rc.stamp)}</b><small>${esc(r.date)}</small></span>
                    </div>
                    <div class="pw-pp-amt"><small>${esc(rc.amt)}</small><b>${esc(r.amountFmt)}</b></div>
                    <dl class="pw-pp-grid">
                        <div><dt>Billed to</dt><dd>${esc(m.name)}${m.code ? `<small>${esc(m.code)}</small>` : ''}</dd></div>
                        <div><dt>Payment date</dt><dd>${esc(r.date)}</dd></div>
                        <div><dt>Method</dt><dd><i class="fas ${esc(r.methodIcon)}"></i>${esc(r.method)}</dd></div>
                        <div><dt>Reference no.</dt><dd>${r.ref ? `<span class="pw-pp-ref"><span class="pw-mono">${esc(r.ref)}</span>${copyBtn(r.ref)}</span>` : '—'}</dd></div>
                    </dl>
                    <table class="pw-pp-items">
                        <thead><tr><th scope="col">Description</th><th scope="col">Amount</th></tr></thead>
                        <tbody>${lines}</tbody>
                        <tfoot><tr><th scope="row">${esc(rc.total)}</th><td>${esc(r.amountFmt)}</td></tr></tfoot>
                    </table>
                    <p class="pw-pp-verify">${verify}</p>
                    <p class="pw-pp-thanks">${r.status === 'Failed'
                        ? 'Questions about this payment? Ask the front desk' + (iss.phone ? ' at ' + esc(iss.phone) : '') + '.'
                        : 'Thank you for training with ' + esc(iss.company || 'JC Fitness') + '!'}</p>
                </div>
            </article>
            </div>
            <div class="pw-rc-after">
                ${callout}
                ${proof ? `<div class="pw-rc-sec"><h5>Proof of payment</h5>${proof}</div>` : ''}
                ${r.notes ? `<div class="pw-rc-sec"><h5>Notes</h5><p class="pw-rc-note">${esc(r.notes)}</p></div>` : ''}
            </div>`;
        body.scrollTop = 0;

        // Footer: paid → print + download the PDF; under review → a note; rejected → try again
        let foot;
        if (r.pdf) {
            const url = 'receipt.php?id=' + r.id;
            foot = `<div class="pw-foot-btns">
                <a class="pw-btn" href="${url}&print=1" target="_blank" rel="noopener"><i class="fas fa-print"></i>Print</a>
                <a class="pw-btn is-primary" href="${url}&download=1"><i class="fas fa-file-arrow-down"></i>Download PDF</a>
            </div>`;
        } else if (r.status === 'Failed' && $('[data-act="pay"]')) {
            foot = `<div class="pw-foot-btns"><button type="button" class="pw-btn" data-act="close">Close</button>
                <button type="button" class="pw-btn is-primary" data-act="retry" data-id="${r.id}"><i class="fas fa-rotate-right"></i>Try again</button></div>`;
        } else {
            foot = (r.status === 'Pending' ? '<span class="pw-foot-note"><i class="fas fa-hourglass-half"></i>PDF receipt once verified</span>' : '')
                 + '<div class="pw-foot-btns"><button type="button" class="pw-btn" data-act="close">Close</button></div>';
        }
        $('#pwDrawerFoot').innerHTML = foot;
        syncRcNav();
        if (!drawer.classList.contains('is-open')) openOverlay(drawer);
    }
    function stepDrawer(dir) {
        const ids = rcSiblings(), i = ids.indexOf(rcId);
        const next = ids[i + dir];
        if (i < 0 || next === undefined) return;
        openDrawer(next);
        // keep focus on the arrow that was used (or its partner once the end is reached)
        const nav = $('#pwRcNav'), b = $(`[data-step="${dir}"]`, nav);
        (b.disabled ? $(`[data-step="${-dir}"]`, nav) : b).focus({ preventScroll: true });
    }

    function copyText(btn) {
        const text = btn.dataset.copy || '';
        const done = () => {
            btn.classList.add('is-copied');
            btn.innerHTML = '<i class="fas fa-check"></i>';
            setTimeout(() => { btn.classList.remove('is-copied'); btn.innerHTML = '<i class="far fa-copy"></i>'; }, 1200);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, () => {});
            return;
        }
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.cssText = 'position:fixed;opacity:0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); done(); } catch (e) {}
        ta.remove();
    }

    /* ── Payment sheet ────────────────────────────────────── */
    const form = $('#pwForm');
    const panes = $$('.pw-pane', sheet);
    const nextBtn = $('#pwNextBtn'), backBtn = $('#pwBack');
    const refInput = $('#pwRef'), notesInput = $('#pwNotes');
    const proofInput = $('#pwProof'), drop = $('#pwDrop'), fileBox = $('#pwFile');
    let step = 1, submitting = false, objectUrl = null;

    const pickedMethod = () => form.querySelector('input[name="payment_method"]:checked');

    // What's being bought: a membership plan (DATA.plans — a running monthly
    // contract leaves only its next month) or a PT package with a trainer of the
    // branch (DATA.pt). Applicants: their sign-up plan + one-time fees (DATA.signup).
    // The server prices the pick again and never trusts these numbers.
    const PLANS = DATA.plans || {};
    const PT = Object.assign({ packages: [], trainers: [], can: false, why: '', trainer: null }, DATA.pt || {});
    const PKGS = {};
    PT.packages.forEach(k => { PKGS[k.package_id] = k; });
    const trainerSel = $('#pwTrainer');
    let kind = 'plan';
    const plural    = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const pesoShort = n => '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: Number(n) % 1 ? 2 : 0 });
    const checked   = name => { const r = form.querySelector(`input[name="${name}"]:checked`); return r ? r.value : ''; };
    const trainerOf = id => PT.trainers.find(t => t.id === Number(id)) || null;
    const canBuy    = () => DATA.signup ? true : kind === 'pt' ? !!PT.can : Object.keys(PLANS).length > 0;

    // The bill: {kind, amount, name, sub, end, sessions, trainer} or null
    function picked() {
        if (DATA.signup) {
            const s = DATA.signup;
            return { kind: 'plan', amount: s.amount, name: s.name, end: s.end,
                     sub: s.term + (s.fees > 0 ? ' + one-time ' + s.feesText : '') };
        }
        if (kind === 'pt') {
            const k = PKGS[checked('package_id')], t = trainerSel && trainerOf(trainerSel.value);
            if (!PT.can || !k || !t) return null;
            return { kind: 'pt', amount: k.price, name: 'Personal training · ' + plural(k.sessions, 'session'), sessions: k.sessions, trainer: t,
                     sub: 'with ' + t.name + (k.sessions > 1 ? ' · ' + pesoShort(Math.round(k.per_session)) + ' a session' : '') };
        }
        const p = PLANS[checked('plan_id')];
        return p ? { kind: 'plan', amount: p.amount, name: p.name, end: p.end, sub: p.term + (p.months > 1 ? ' · ' + pesoShort(Math.round(p.perMonth)) + ' a month' : '') } : null;
    }

    // Membership / Personal training switch (only shown when both are on sale)
    function setKind(k) {
        kind = k === 'pt' && PT.packages.length && !DATA.signup ? 'pt' : 'plan';
        $$('.pw-kind', form).forEach(b => b.setAttribute('aria-pressed', String(b.dataset.kind === kind)));
        $$('[data-kind-pane]', form).forEach(p => { p.hidden = p.dataset.kindPane !== kind; });
        setErr($('#pwPlanErr'), '');
        syncPicks();
    }

    function syncPicks() {
        $$('.pw-plan', form).forEach(l => l.classList.toggle('is-picked', l.querySelector('input').checked));
        $$('.pw-method', form).forEach(l => l.classList.toggle('is-picked', l.querySelector('input').checked));
        const p = picked();
        $('#pwTotal b').textContent = p ? peso(p.amount) : '—';
        if (trainerSel) {
            // picking someone other than their trainer moves them (sessions left go along)
            const t = trainerOf(trainerSel.value), own = PT.trainer && Number(PT.trainer) === Number(trainerSel.value);
            $('#pwTrainerHint').textContent = !t ? 'Your trainer books your sessions with you.'
                : own ? 'Your current trainer. They book your sessions with you.'
                : PT.trainer ? 'You\'ll move to ' + t.name + (PT.left > 0 ? ', and your ' + plural(PT.left, 'session') + ' left go with you' : '') + '.'
                : t.name + ' books your sessions with you.';
        }
        const m = pickedMethod();
        const gcash = !m || m.value === 'GCash';
        refInput.placeholder = gcash ? 'e.g. 1012 345 678901' : 'Transaction or confirmation no.';
        $('#pwRefHint').textContent = gcash
            ? 'The Ref No. on your GCash receipt — we match it with the transfer.'
            : 'The transaction / confirmation number from your bank receipt.';
        if (step === 1 && !sheetDone && !submitting) nextBtn.disabled = !canBuy();
    }

    function setErr(el, msg) {
        if (!el) return;
        el.innerHTML = msg ? '<i class="fas fa-circle-exclamation"></i>' + esc(msg) : '';
        el.hidden = !msg;
    }
    function formError(msg) {
        const box = $('#pwFormErr');
        box.innerHTML = msg ? `<i class="fas fa-circle-exclamation"></i><div><b>Couldn't submit</b><p>${esc(msg)}</p></div>` : '';
        box.hidden = !msg;
        if (msg) form.scrollTop = 0;
    }

    function clearFile() {
        if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
        proofInput.value = '';
        fileBox.hidden = true;
        drop.hidden = false;
        setErr($('#pwFileErr'), '');
    }
    function takeFile(file) {
        if (!file) return;
        const errEl = $('#pwFileErr');
        const ext = (file.name.split('.').pop() || '').toLowerCase();
        const bad = !['jpg', 'jpeg', 'png', 'gif', 'pdf'].includes(ext) ? 'Only JPG, PNG, GIF or PDF files.'
                  : file.size > 5000000 ? 'That file is over 5MB.' : '';
        if (bad) {
            if (!fileBox.hidden) { setErr(errEl, bad); return; } // keep the file already picked
            proofInput.value = '';
            setErr(errEl, bad);
            return;
        }
        setErr(errEl, '');
        if (proofInput.files[0] !== file) {
            const dt = new DataTransfer();
            dt.items.add(file);
            proofInput.files = dt.files;
        }
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
        const thumb = $('#pwFileThumb');
        if (ext === 'pdf') thumb.innerHTML = '<i class="fas fa-file-pdf"></i>';
        else { objectUrl = URL.createObjectURL(file); thumb.innerHTML = `<img src="${objectUrl}" alt="">`; }
        $('#pwFileName').textContent = file.name;
        $('#pwFileSize').textContent = file.size >= 1048576 ? (file.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(file.size / 1024)) + ' KB';
        fileBox.hidden = false;
        drop.hidden = true;
    }

    function validate(n) {
        if (n === 1) {
            let msg = '';
            if (picked()) msg = '';
            else if (kind === 'pt') msg = !PT.can ? (PT.why || 'Personal training isn\'t available right now.')
                                        : !PKGS[checked('package_id')] ? 'Choose a package to continue.' : 'Choose your trainer to continue.';
            else msg = 'Choose a plan to continue.';
            setErr($('#pwPlanErr'), msg);
            if (msg && kind === 'pt' && PKGS[checked('package_id')] && trainerSel) trainerSel.focus();
            return !msg;
        }
        if (n === 2) {
            const m = pickedMethod();
            const ok = refInput.value.trim() !== '';
            refInput.classList.toggle('is-invalid', !ok);
            setErr($('#pwRefErr'), ok ? '' : `Enter the reference number from your ${m && m.value === 'Bank Transfer' ? 'bank' : 'GCash'} receipt.`);
            if (!ok) refInput.focus();
            return ok;
        }
        return true;
    }

    function renderReview() {
        const p = picked(), m = pickedMethod(), file = proofInput.files[0];
        const notes = notesInput.value.trim();
        $('#pwReview').innerHTML = `
            <div class="pw-rv-plan">
                <div><small>${p.kind === 'pt' ? 'Personal training' : 'Plan'}</small><b>${esc(p.kind === 'pt' ? plural(p.sessions, 'session') : p.name)}</b><span>${esc(p.sub)}</span></div>
                <div class="pw-rv-amt">${peso(p.amount)}</div>
            </div>
            <dl class="pw-dl">
                <div><dt>Method</dt><dd>${esc(m.value)}</dd></div>
                <div><dt>Reference no.</dt><dd class="pw-mono">${esc(refInput.value.trim())}</dd></div>
                <div><dt>Proof</dt><dd>${file ? esc(file.name) : 'None attached'}</dd></div>
                ${notes ? `<div><dt>Notes</dt><dd class="is-note">${esc(notes)}</dd></div>` : ''}
            </dl>`;
        const last = p.kind === 'pt'
            ? `<b>Your sessions are added</b><small>${esc(p.trainer.name)} gets your ${plural(p.sessions, 'session')} and books them with you — we'll notify you</small>`
            : DATA.signup
            ? `<b>Membership activated</b><small>Your plan starts once your registration is approved — we'll notify you</small>`
            : `<b>Membership extended</b><small>Active until about ${esc(p.end)} if verified today — we'll notify you</small>`;
        $('#pwNext').innerHTML = `
            <li class="is-you"><span class="pw-track-dot"></span><div><b>You submit</b><small>It shows up in your history as “Under review”</small></div></li>
            <li><span class="pw-track-dot"></span><div><b>Your Club Admin verifies it</b><small>They match your reference number with the ${m.value === 'GCash' ? 'GCash' : 'bank'} transfer</small></div></li>
            <li><span class="pw-track-dot"></span><div>${last}</div></li>`;
    }

    function goStep(n) {
        step = n;
        panes.forEach(p => { p.hidden = p.dataset.pane !== String(n); });
        $$('li', $('#pwSteps')).forEach(li => {
            const s = Number(li.dataset.step);
            li.classList.toggle('is-current', s === n);
            li.classList.toggle('is-done', s < n);
            li.querySelector('span').innerHTML = s < n ? '<i class="fas fa-check" style="font-size:10px"></i>' : s;
        });
        backBtn.hidden = n === 1;
        if (n === 3) renderReview();
        const p = picked();
        nextBtn.innerHTML = n === 1 ? 'Continue<i class="fas fa-arrow-right"></i>'
                          : n === 2 ? 'Review payment<i class="fas fa-arrow-right"></i>'
                          : '<i class="fas fa-paper-plane"></i>Submit ' + (p ? peso(p.amount) : '');
        nextBtn.disabled = n === 1 && !canBuy();   // nothing on sale / PT not open to them yet
        form.scrollTop = 0;
    }

    function resetSheet() {
        form.reset();
        clearFile();
        formError('');
        setErr($('#pwPlanErr'), '');
        setErr($('#pwRefErr'), '');
        refInput.classList.remove('is-invalid');
        sheetDone = false;
        submitting = false;
        $('#pwSteps').hidden = false;
        $('#pwTotal').hidden = false;
        backBtn.disabled = false;
    }

    // opts: kind ('plan' | 'pt'), plan (plan_id; default DATA.pick — their plan,
    // or the running contract), package + trainer (PT), step (2 = straight to payment)
    function openSheet(opts) {
        opts = opts || {};
        resetSheet();
        step = 1;
        const planId = PLANS[opts.plan] ? opts.plan : DATA.pick;
        const pr = planId && form.querySelector(`input[name="plan_id"][value="${Number(planId)}"]`);
        if (pr) pr.checked = true;
        const kr = PKGS[opts.package] && form.querySelector(`input[name="package_id"][value="${Number(opts.package)}"]`);
        if (kr) kr.checked = true;
        if (trainerSel && opts.trainer && trainerOf(opts.trainer)) trainerSel.value = String(opts.trainer);
        setKind(opts.kind);
        goStep(opts.step && picked() ? opts.step : 1);
        openOverlay(sheet);
    }
    // "Try again" on a rejected payment: the same plan, or the same package + trainer
    function retrySheet(id) {
        const r = DATA.rows[id];
        if (!r) { openSheet(); return; }
        if (r.pt) openSheet({ kind: 'pt', package: r.ptPackage, trainer: r.ptTrainer, step: PKGS[r.ptPackage] ? 2 : 1 });
        else openSheet({ plan: r.planId, step: DATA.signup || PLANS[r.planId] ? 2 : 1 });   // a plan no longer sold → pick again
    }

    async function submitPayment() {
        if (submitting) return;
        const p = picked(), m = pickedMethod(), file = proofInput.files[0];
        if (!p) { goStep(1); validate(1); return; }
        submitting = true;
        formError('');
        const fd = new FormData();
        fd.append('csrf_token', form.querySelector('[name="csrf_token"]').value);
        fd.append('kind', p.kind);
        if (p.kind === 'pt') {
            fd.append('package_id', checked('package_id'));
            fd.append('trainer_id', trainerSel.value);
        } else {
            fd.append('plan_id', DATA.signup ? DATA.signup.plan : checked('plan_id'));
        }
        fd.append('payment_method', m.value);
        fd.append('reference_number', refInput.value.trim());
        fd.append('notes', notesInput.value.trim());
        if (file) fd.append('proof_of_payment', file);
        fd.append('submit_payment', '1');

        nextBtn.disabled = true;
        backBtn.disabled = true;
        nextBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>Submitting…';
        try {
            const res = await fetch('payments.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            let data;
            try { data = await res.json(); } catch (e) { throw new Error('The server sent an unexpected response. Please try again.'); }
            if (!data.success) throw new Error(data.error || 'Please try again.');
            sheetDone = true;
            panes.forEach(pn => { pn.hidden = pn.dataset.pane !== 'done'; });
            const when = p.kind === 'pt' ? 'your sessions are ready' : DATA.signup ? 'your membership is active' : 'your membership is extended';
            $('.pw-done', sheet).innerHTML = `
                <div class="pw-done-ico"><i class="fas fa-check"></i></div>
                <h3>Payment submitted</h3>
                <p>Your Club Admin will verify your <b>${esc(data.plan || p.name)}</b> payment soon. We'll notify you as soon as ${when}.</p>
                <div class="pw-done-card">
                    <div><small>Receipt no.</small><b class="pw-mono">${esc(data.receipt || '')}</b></div>
                    <div><small>Amount</small><b>${peso(data.amount || p.amount)}</b></div>
                </div>`;
            $('#pwSteps').hidden = true;
            $('#pwTotal').hidden = true;
            backBtn.hidden = true;
            nextBtn.disabled = false;
            nextBtn.innerHTML = 'Done';
            nextBtn.focus();
        } catch (err) {
            goStep(3);
            formError(err.message && err.message !== 'Failed to fetch' ? err.message : 'Connection problem. Please try again.');
        } finally {
            backBtn.disabled = false;
            submitting = false;
        }
    }

    form.addEventListener('change', e => {
        if (['plan_id', 'package_id', 'trainer_id'].includes(e.target.name)) { setErr($('#pwPlanErr'), ''); formError(''); }
        if (['plan_id', 'package_id', 'trainer_id', 'payment_method'].includes(e.target.name)) syncPicks();
    });
    form.addEventListener('click', e => {
        const b = e.target.closest('.pw-kind');
        if (b) { formError(''); setKind(b.dataset.kind); }
    });
    form.addEventListener('submit', e => e.preventDefault());
    refInput.addEventListener('input', () => { refInput.classList.remove('is-invalid'); setErr($('#pwRefErr'), ''); });
    refInput.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); nextBtn.click(); } });

    drop.addEventListener('click', () => proofInput.click());
    proofInput.addEventListener('change', () => takeFile(proofInput.files[0]));
    $('#pwFileRemove').addEventListener('click', () => { clearFile(); drop.focus(); });
    ['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', e => { if (e.dataTransfer.files[0]) takeFile(e.dataTransfer.files[0]); });

    backBtn.addEventListener('click', () => { formError(''); goStep(Math.max(1, step - 1)); });
    nextBtn.addEventListener('click', () => {
        if (sheetDone) { closeOverlay(sheet); return; }
        if (step < 3) { if (validate(step)) goStep(step + 1); return; }
        if (!validate(1)) { goStep(1); return; }
        if (!validate(2)) { goStep(2); refInput.focus(); return; }
        submitPayment();
    });

    /* ── One delegated click handler ──────────────────────── */
    root.addEventListener('click', e => {
        const el = e.target.closest('[data-act]');
        if (!el || !root.contains(el)) return;
        const id = Number(el.dataset.id);
        switch (el.dataset.act) {
            case 'pay':
            case 'plans':   openSheet(); break;
            case 'renew':   openSheet({ step: 2 }); break;
            case 'pt':
            case 'upgrade': openSheet({ kind: 'pt' }); break;
            case 'retry':   retrySheet(id); break;
            case 'receipt': openDrawer(id); break;
            case 'rc-step': stepDrawer(Number(el.dataset.step)); break;
            case 'copy':    copyText(el); break;
            case 'close':   closeOverlay(); break;
            case 'filter':  fStatus = el.dataset.filter; applyFilters(); break;
            case 'clear':
                fStatus = 'all'; fQuery = '';
                if (search) search.value = '';
                applyFilters();
                break;
            case 'show-pending':
                fStatus = 'Pending';
                applyFilters();
                $('#pwHistory').scrollIntoView({ behavior: 'smooth', block: 'start' });
                break;
        }
    });

    /* ── Deep links: ?renew / ?plans / ?retry / ?receipt ──── */
    // dashboard.php animates the fragment wrapper with a transform, which
    // would pin the fixed-position sheet to the wrapper until it finishes.
    if (DATA.open) {
        const o = DATA.open;
        const open = () => {
            if (o.act === 'receipt') { openDrawer(o.id); return; }
            if (o.act === 'retry') { retrySheet(o.id); return; }
            if (o.act === 'pt') { openSheet({ kind: 'pt' }); return; }
            // plans → step 1, renew → step 2; o.plan = the link's plan (server-checked, else their own)
            openSheet({ plan: o.plan, step: o.act === 'plans' ? 1 : 2 });
        };
        const wrap = root.closest('#dynamic-content');
        if (wrap && wrap.style.animation) {
            let fired = false;
            const once = e => {
                if (fired || (e && e.target !== wrap)) return;
                fired = true;
                wrap.removeEventListener('animationend', once);
                open();
            };
            wrap.addEventListener('animationend', once);
            setTimeout(once, 600);
        } else {
            open();
        }
    }
})();
</script>
