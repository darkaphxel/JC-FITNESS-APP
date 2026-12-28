<?php
// ============================================
// PROJECT MANAGER - PAYMENTS
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/plan_pricing.php';   // special offers, member-chosen lengths (payments.term_months)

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
$db = Database::getInstance();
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

$success = '';
$error   = '';

// ── PROCESS NEW PAYMENT ─────────────────────────────────────────────
if (isset($_POST['process_payment'])) {
    requirePostWithCsrf(false);
    $member_id      = (int)$_POST['member_id'];
    $plan_id        = (int)$_POST['plan_id'];
    $amount         = (float)$_POST['amount'];
    $payment_method = (string)($_POST['payment_method'] ?? '');
    $reference      = sanitize($_POST['reference_number'] ?? '');
    $notes          = sanitize($_POST['notes'] ?? '');
    $payment_date   = sanitize($_POST['payment_date']);
    $current_user   = $session->getUserId();
    $receipt        = 'RCP' . strtoupper(substr(md5(uniqid()), 0, 7));

    require_once '../includes/payment_proofs.php';
    // A payment created as Completed = confirmed now: the PM's tick + the shared payment
    // rule (cashless method, reference / card approval code, proof for GCash / Bank
    // Transfer, amount = plan price, unused reference). A refusal stores nothing.
    $proof_path = null;
    if (!in_array($payment_method, JC_STAFF_PAYMENT_METHODS, true)) {
        $error = 'Payment method must be GCash, Bank Transfer, Credit Card or Debit Card.';
    } elseif (($_POST['payment_confirmed'] ?? '') !== '1') {
        $error = 'Tick "I checked this payment in the GCash/bank account" to record it.';
    } elseif (isset($_FILES['proof_of_payment']) && ($_FILES['proof_of_payment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
              && !($stored = jcStorePaymentProof($_FILES['proof_of_payment']))['success']) {
        $error = $stored['message'];
    } else {
        $proof_path = $stored['path'] ?? null;
        // m.*: the contract columns. A monthly contract still running: the payment must be its next
        // month, at the rate locked in (includes/plan_pricing.php); otherwise the plan's price.
        $pmMember   = $db->query("SELECT m.*, CONCAT(u.first_name, ' ', u.last_name) AS member_name FROM members m JOIN users u ON u.user_id = m.user_id
                                  WHERE m.member_id = :m")->bind(':m', $member_id)->single() ?: [];
        $planPrice  = $pmMember ? jcMemberPlanPrice($pmMember, $plan_id) : null;
        $lockErr    = $pmMember ? jcContractLockError($pmMember, $plan_id) : 'Member not found.';
        // Discount / extra charge (a listed discount, an "Other" one, or a late charge): the PM has no
        // limit, but anything not on the list needs a reason. The amount must then equal the price + adjustment.
        $adj = jcReadAdjustment($_POST, (float)($planPrice ?? $amount), false, null, 'membership');
        if ($lockErr !== null) {
            $error = $lockErr;
        } elseif (!$adj['ok']) {
            $error = $adj['message'];
        } else {
            $expected = $planPrice !== null ? round((float)$planPrice + $adj['amount'], 2) : null;
            $error = jcPaymentConfirmError($payment_method, $reference, $proof_path, $amount, $expected, 0,
                                           jcPriceOfLabel('the plan price', 0, $adj['amount']));
        }
        // Special offers are for new sign-ups only, and only for someone who signed up while the
        // offer ran (includes/plan_pricing.php)
        if ($error === null) {
            require_once '../includes/plan_pricing.php';
            $pp = $db->query("SELECT membership_status, DATE(created_at) AS applied FROM members WHERE member_id = :m")->bind(':m', $member_id)->single();
            $error = ($pp['membership_status'] ?? '') !== 'Pending'
                ? (jcIsSpecialOfferPlan($plan_id) ? JC_OFFER_NEW_ONLY_MSG : null)
                : jcOfferClaimError($plan_id, (string)($pp['applied'] ?? date('Y-m-d')));
        }
        if ($error !== null && $proof_path) jcDeletePaymentProof($proof_path);
    }
    if (!$error) {
    try {
    $db->beginTransaction();
    $hasAdj = $adj['amount'] != 0;
    $withLp = jcPricingReady();   // list_price: the price it was sold at
    $ins = $db->query("INSERT INTO payments
            (member_id, plan_id, amount, " . ($withLp ? 'list_price, ' : '') . ($hasAdj ? 'adjustment_amount, adjustment_reason, adjusted_by, adjusted_at, ' : '') . "payment_method, reference_number, proof_of_payment,
             notes, payment_date, payment_status, receipt_number,
             created_by, processed_by, verified_by, verified_at)
            VALUES (:mid, :pid, :amt, " . ($withLp ? ':lp, ' : '') . ($hasAdj ? ':adj, :adj_reason, :uid, NOW(), ' : '') . ":mth, :ref, :proof, :nts, :pdt, 'Completed', :rcp,
                    :uid, :uid, :uid, NOW())");
    if ($hasAdj) $ins->bind(':adj', $adj['amount'])->bind(':adj_reason', $adj['reason']);
    if ($withLp) $ins->bind(':lp', $planPrice);
    $ins->bind(':uid', $current_user)
           ->bind(':mid', $member_id)->bind(':pid', $plan_id)
           ->bind(':amt', $amount)->bind(':mth', $payment_method)
           ->bind(':ref', $reference)->bind(':proof', $proof_path)->bind(':nts', $notes)
           ->bind(':pdt', $payment_date)->bind(':rcp', $receipt)
           ->bind(':uid', $current_user)->execute();
        $newPaymentId = (int)$db->lastInsertId();
        if ($hasAdj) {
            jcSaveDiscountCols($newPaymentId, $adj);   // which listed discount / what %
            jcLogAdjustment($newPaymentId, 0, null, $adj['amount'], $adj['reason'], [
                'receipt' => $receipt, 'member' => $pmMember['member_name'] ?? null, 'where' => 'process',
                'for' => jcPlanInfo($plan_id)['name'] ?? null, 'price' => $planPrice, 'paid' => $amount,
                'discount_id' => $adj['discount_id'], 'percent' => $adj['percent'],
            ]);
        }
        logActivity('PROCESS_PAYMENT', 'payments', $newPaymentId, null, ['receipt' => $receipt, 'amount' => $amount, 'plan_id' => $plan_id, 'method' => $payment_method]);

        // Extend membership — shared rule (includes/functions.php)
        extendMembershipFromPayment($newPaymentId);

        $db->query("UPDATE members SET membership_status='Active', payment_status='Paid'
                    WHERE member_id=:mid")
           ->bind(':mid', $member_id)->execute();

        $db->commit();
        $success = "Payment processed successfully! Receipt #: <strong>{$receipt}</strong>";
    } catch (Exception $e) {
        $db->rollback();
        if ($proof_path) jcDeletePaymentProof($proof_path);
        $error = "Failed to process payment.";
        error_log($e->getMessage());
    }
    }
}

// ── VERIFY PENDING PAYMENT ─────────────────────────────────────────
if (isset($_POST['verify_payment'])) {
    requirePostWithCsrf(false);
    $payment_id  = (int)$_POST['payment_id'];
    $verified_by = $session->getUserId();

    // A member still waiting for approval: the payment is part of the application and is
    // confirmed when the branch BA approves them — never by verify (JC_SIGNUP_PAYMENT_MSG).
    require_once '../includes/plan_pricing.php';
    // p.*: also fee_amount / term_months / adjustment_* when those columns exist (jcPaymentRowConfirmError)
    $owner = $db->query("SELECT p.*, m.rfid_tag, m.membership_plan_id,
                                m.membership_status AS old_membership_status, m.payment_status AS old_payment_status,
                                m.membership_end_date AS old_membership_end_date,
                                CONCAT(u.first_name, ' ', u.last_name) AS member_name, mp.plan_name
                         FROM payments p JOIN members m ON m.member_id = p.member_id JOIN users u ON u.user_id = m.user_id
                         LEFT JOIN membership_plans mp ON mp.plan_id = p.plan_id
                         WHERE p.payment_id = :pid")
                ->bind(':pid', $payment_id)->single();
    require_once '../includes/payment_proofs.php';
    require_once '../includes/pt_packages.php';   // a PT package payment activates the package instead of extending the membership
    $isPt = $owner && ($owner['payment_category'] ?? '') === 'PT Package';
    // Discount / extra charge chosen in the verify dialog (none clears one on file). PM: no cap, reason required.
    $origAdj = $owner ? ['amount' => (float)($owner['adjustment_amount'] ?? 0), 'reason' => $owner['adjustment_reason'] ?? null] : null;
    $adjChanged = false; $adjErr = null; $adj = null;
    if ($owner && isset($_POST['adjustment_amount'])) {
        $e0  = jcPaymentExpected(['adjustment_amount' => 0] + $owner, $owner['membership_plan_id']);
        $adj = jcReadAdjustment($_POST, round((float)($e0['base'] ?? $owner['amount']) + $e0['fee'], 2), false,
                                $e0['base'] !== null ? (float)$e0['base'] : null, $isPt ? 'pt' : 'membership');
        if (!$adj['ok']) {
            $adjErr = $adj['message'];
        } else {
            $adjChanged = abs($adj['amount'] - $origAdj['amount']) >= 0.005 || $adj['reason'] !== $origAdj['reason'];
            $owner['adjustment_amount'] = $adj['amount'];
            $owner['adjustment_reason'] = $adj['reason'];
        }
    }
    if (!$owner || $owner['payment_status'] !== 'Pending') {
        $error = 'Only pending payments can be verified.';
    } elseif (!$isPt && $owner['old_membership_status'] === 'Pending') {
        $error = 'This payment is part of a new member application — the branch Club Admin confirms it when they approve the member.';
    } elseif (($_POST['payment_confirmed'] ?? '') !== '1') {
        // Confirming a payment: the PM's tick + the shared payment rule
        $error = 'Tick "I checked this payment in the GCash/bank account" to verify it.';
    } elseif ($adjErr !== null) {
        $error = $adjErr;
    } elseif (($payErr = jcPaymentRowConfirmError($owner, $owner['membership_plan_id'])) !== null) {
        $error = $payErr;
    } else {
    try {
        $db->beginTransaction();
        // Save the adjustment the check above passed with (amount stays what the member paid)
        if ($adjChanged && jcAdjustmentsReady()) {
            $db->query("UPDATE payments SET adjustment_amount = :a, adjustment_reason = :r,
                               adjusted_by = :by, adjusted_at = IF(:a2 = 0, NULL, NOW())
                        WHERE payment_id = :pid AND payment_status = 'Pending'")
               ->bind(':a', $owner['adjustment_amount'])->bind(':r', $owner['adjustment_reason'])
               ->bind(':by', $owner['adjustment_amount'] == 0 ? null : $verified_by)->bind(':a2', $owner['adjustment_amount'])
               ->bind(':pid', $payment_id)->execute();
            if ($adj) jcSaveDiscountCols($payment_id, $adj);   // which listed discount / what %
            $e0 = jcPaymentExpected(['adjustment_amount' => 0] + $owner, $owner['membership_plan_id']);
            jcLogAdjustment($payment_id, $origAdj['amount'], $origAdj['reason'], (float)$owner['adjustment_amount'], $owner['adjustment_reason'], [
                'receipt' => $owner['receipt_number'], 'member' => $owner['member_name'], 'where' => 'verify', 'paid' => $owner['amount'],
                'for' => $isPt ? 'PT package' : ($owner['plan_name'] ?? null), 'price' => $e0['expected'],
                'discount_id' => $adj['discount_id'] ?? null, 'percent' => $adj['percent'] ?? null,
            ]);
        }
$db->query("UPDATE payments
            SET payment_status = 'Completed',
                verified_by = :user_id,
                verified_at = NOW()
            WHERE payment_id = :payment_id AND payment_status = 'Pending'")
   ->bind(':user_id', $verified_by)
   ->bind(':payment_id', $payment_id)
   ->execute();
        $changed = $db->rowCount() > 0;
        if ($changed && $isPt) {
            // A PT package starts now (includes/pt_packages.php); the membership itself doesn't change
            $pk = jcPtActivate($payment_id, (int)$verified_by);
            logActivity('VERIFY_PAYMENT', 'payments', $payment_id, ['payment_status' => 'Pending'],
                        ['payment_status' => 'Completed', 'verified_by' => $verified_by, 'pt_package' => $pk ? jcPtSessionsText((int)$pk['sessions_total']) : null]);
            if ($pk) logActivity('PT_PACKAGE_ACTIVATED', 'member_pt_packages', (int)$pk['member_package_id'], ['status' => 'Pending'],
                                 ['status' => 'Active', 'sessions' => (int)$pk['sessions_total'], 'receipt' => $owner['receipt_number']]);
            $changed = false;   // nothing below applies to a PT package
        }
        // Only a Pending → Completed transition extends the membership (never twice)
        if ($changed) {
            $new_end = extendMembershipFromPayment($payment_id) ?? $owner['old_membership_end_date'];
            $db->query("UPDATE members m JOIN payments p ON p.member_id = m.member_id
                        SET m.membership_plan_id = COALESCE(p.plan_id, m.membership_plan_id),
                            m.membership_status = 'Active', m.payment_status = 'Paid',
                            m.last_payment_date = CURDATE()
                        WHERE p.payment_id = :payment_id")
               ->bind(':payment_id', $payment_id)->execute();

            // Same side effects as BA verify (brand_ambassador/payments.php): re-enable
            // the account, notify the member, and write the two audit entries.
            $db->query("UPDATE users u JOIN members m ON m.user_id = u.user_id SET u.is_active = 1 WHERE m.member_id = :mid")
               ->bind(':mid', $owner['member_id'])->execute();
            $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                        SELECT m.user_id, 'In-App', 'Payment Verified',
                               CONCAT('Your payment of ₱', FORMAT(:amt,2), ' has been verified. Membership renewed until ', DATE_FORMAT(:end,'%M %d, %Y'), '.'),
                               'payment', :pid, 'Pending', NOW()
                        FROM members m WHERE m.member_id = :mid")
               ->bind(':amt', $owner['amount'])->bind(':end', $new_end)
               ->bind(':pid', $payment_id)->bind(':mid', $owner['member_id'])->execute();
            $audit = function (string $table, int $record_id, array $old, array $new) use ($db, $verified_by) {
                $db->query("INSERT INTO audit_logs
                                (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent, created_at)
                            VALUES (:uid, 'VERIFY_PAYMENT', :tbl, :rid, :old, :new, :ip, :ua, NOW())")
                   ->bind(':uid', $verified_by)->bind(':tbl', $table)->bind(':rid', $record_id)
                   ->bind(':old', json_encode($old))->bind(':new', json_encode($new))
                   ->bind(':ip', $_SERVER['REMOTE_ADDR'] ?? null)->bind(':ua', $_SERVER['HTTP_USER_AGENT'] ?? null)
                   ->execute();
            };
            $audit('payments', $payment_id,
                   ['payment_status' => 'Pending', 'verified_by' => null, 'verified_at' => null]
                       + ($adjChanged ? ['adjustment_amount' => $origAdj['amount'], 'adjustment_reason' => $origAdj['reason']] : []),
                   ['payment_status' => 'Completed', 'verified_by' => $verified_by, 'verified_at' => date('Y-m-d H:i:s')]
                       + ($adjChanged ? ['adjustment_amount' => $owner['adjustment_amount'], 'adjustment_reason' => $owner['adjustment_reason']] : []));
            $audit('members', (int)$owner['member_id'],
                   ['membership_status' => $owner['old_membership_status'], 'payment_status' => $owner['old_payment_status'], 'membership_end_date' => $owner['old_membership_end_date']],
                   ['membership_status' => 'Active', 'payment_status' => 'Paid', 'membership_end_date' => $new_end]);
        }
        $db->commit();
        $success = "Payment verified and marked as Completed!";
    } catch (Exception $e) {
        $db->rollback();
        $error = "Failed to verify payment.";
        error_log($e->getMessage());
    }
    }
}

// Process / verify were sent by fetch (dashboard modals): answer with the outcome
// so a refusal is shown to the PM instead of being lost in a page reload.
if ((isset($_POST['process_payment']) || isset($_POST['verify_payment']))
    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
    header('Content-Type: application/json');
    echo json_encode($error ? ['success' => false, 'message' => $error] : ['success' => true, 'message' => strip_tags($success)]);
    exit;
}

// ── FILTERS, SORTING & PAGINATION (server mode) ────────────────────
// One validated filter set drives the table, the stats/charts and the CSV export.
// The bar at the top — period (range=today|this_week|this_month|last_month|this_year|all,
// or custom + date_from/date_to), branch and method — scopes everything on the page;
// status and search sit in the table toolbar and only narrow the table.
// The page is live (data-jc-live, assets/js/jc-ui.js): a filter, sort or page change
// fetches this file again and swaps only the data-jc-part sections — no reload.
require_once '../includes/ui.php';
require_once '../includes/report_functions.php'; // rptDateRangeLabel()
require_once '../includes/rental_payments.php';  // venue rentals (recorded by BAs): payments-with-branch SQL
require_once '../includes/payment_proofs.php';   // adjustments: jcAdjustmentsReady(), jcPaymentExpected(), jcPriceOfLabel()
require_once '../includes/pt_packages.php';      // PT package payments: jcPtPayCols() / jcPtPayJoin(), labels
/** What a payment row was for, in words: the plan, "PT package · 12 sessions · Coach", or the venue booking. */
function pmPayFor(array $r): string {
    if (($r['payment_category'] ?? '') === 'Rental') return trim(($r['rental_title'] ?? 'Venue booking') . (!empty($r['rental_date']) ? ' (' . $r['rental_date'] . ')' : ''));
    if (($r['payment_category'] ?? '') === 'PT Package') return jcPtLabel($r['pt_package_name'] ?? null, isset($r['pt_sessions']) ? (int)$r['pt_sessions'] : null, $r['pt_trainer_name'] ?? null);
    if (($r['payment_category'] ?? '') === 'Other') return 'Other sale · ' . (trim(html_entity_decode((string)($r['item_label'] ?? ''), ENT_QUOTES, 'UTF-8')) ?: 'sales records');
    return jcPaymentPlanLabel(html_entity_decode((string)($r['plan_name'] ?? ''), ENT_QUOTES, 'UTF-8'), $r['term_months'] ?? null);
}
$p = jcTableParams([
    'date' => 'p.payment_date', 'amount' => 'p.amount', 'member' => jcPayNameSql(), 'status' => 'p.payment_status',
], 'date', 'desc', 10);
$PAY_STATUSES = ['Completed', 'Pending', 'Failed', 'Refunded'];
$PAY_METHODS  = ['Cash', 'GCash', 'Bank Transfer', 'Credit Card', 'Debit Card'];
$branches     = $db->query("SELECT branch_id, branch_name FROM branches ORDER BY branch_name")->resultSet();
$branchNames  = array_column($branches, 'branch_name', 'branch_id');

$branch_id      = (int)($_GET['branch_id'] ?? 0);
if (!isset($branchNames[$branch_id])) $branch_id = 0;
$payment_status = in_array($_GET['status'] ?? '', $PAY_STATUSES, true) ? $_GET['status'] : '';
$payment_method = in_array($_GET['method'] ?? '', $PAY_METHODS, true) ? $_GET['method'] : '';
$payment_type   = jcRentalReady() && isset(JC_PAY_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';   // membership | rental
$search         = $p['q'] !== '' ? sanitize($p['q']) : '';
// Period: a preset key, or custom dates. The page opens on this month. Older links pass the
// dates alone (date_from=&date_to= = all time); an empty custom date is an open bound.
$today = date('Y-m-d');
$PAY_RANGES = [   // key => [pill label, from, to]; '' = open bound
    'today'      => ['Today',      $today, $today],
    'this_week'  => ['This week',  date('Y-m-d', strtotime('-' . (date('N') - 1) . ' days')), $today],
    'this_month' => ['This month', date('Y-m-01'), $today],
    'last_month' => ['Last month', date('Y-m-d', strtotime('first day of last month')), date('Y-m-d', strtotime('last day of last month'))],
    'this_year'  => ['This year',  date('Y-01-01'), $today],
    'all'        => ['All time',   '', ''],
];
$ymd   = fn($d) => is_string($d) && ($t = DateTime::createFromFormat('!Y-m-d', $d)) && $t->format('Y-m-d') === $d ? $d : '';
$range = (string)($_GET['range'] ?? '');
if (isset($PAY_RANGES[$range])) {
    [, $date_from, $date_to] = $PAY_RANGES[$range];
} elseif ($range === 'custom' || array_key_exists('date_from', $_GET) || array_key_exists('date_to', $_GET)) {
    $date_from = $ymd($_GET['date_from'] ?? '');
    $date_to   = $ymd($_GET['date_to'] ?? '');
    if ($date_from !== '' && $date_to !== '' && $date_from > $date_to) [$date_from, $date_to] = [$date_to, $date_from];
    $range = $date_from === '' && $date_to === '' ? 'all' : 'custom';
} else {
    $range = 'this_month';
    [, $date_from, $date_to] = $PAY_RANGES[$range];
}

$branchLabel = $branch_id ? $branchNames[$branch_id] : 'All branches';
$periodLabel = $date_from !== '' && $date_to !== '' ? rptDateRangeLabel($date_from, $date_to)
             : ($date_from !== '' ? 'From ' . jcDate($date_from) : ($date_to !== '' ? 'Until ' . jcDate($date_to) : 'All time'));

/** " AND …" conditions + binds for the active filters (aliases p, u, vb); $skip leaves dimensions out.
 *  Branch: a venue rental counts under the booking's branch, a membership payment under the member's (jcPayBranchCol). */
$scope = function (array $skip = []) use ($branch_id, $payment_status, $payment_method, $payment_type, $date_from, $date_to, $search): array {
    $on = fn(string $dim, $value) => $value !== '' && $value !== 0 && !in_array($dim, $skip, true);
    $w = ''; $b = [];
    if ($on('branch', $branch_id))      { $w .= ' AND ' . jcPayBranchCol() . ' = :branch_id'; $b[':branch_id'] = $branch_id; }
    if ($on('type', $payment_type))     { $w .= jcPayTypeSql($payment_type); }
    if ($on('status', $payment_status)) { $w .= ' AND p.payment_status = :status';   $b[':status']    = $payment_status; }
    if ($on('method', $payment_method)) { $w .= ' AND p.payment_method = :method';   $b[':method']    = $payment_method; }
    if ($on('date', $date_from))        { $w .= ' AND p.payment_date >= :date_from'; $b[':date_from'] = $date_from; }
    if ($on('date', $date_to))          { $w .= ' AND p.payment_date <= :date_to';   $b[':date_to']   = $date_to; }
    if ($on('search', $search))         { $w .= ' AND (u.first_name LIKE :s OR u.last_name LIKE :s2 OR p.receipt_number LIKE :s3'
                                              . (jcRentalReady() ? ' OR p.payer_name LIKE :s4 OR vb.title LIKE :s5' : '') . ')';
                                          $b[':s'] = $b[':s2'] = $b[':s3'] = "%$search%"; if (jcRentalReady()) $b[':s4'] = $b[':s5'] = "%$search%"; }
    return [$w, $b];
};
$run = function (string $sql, array $binds) use ($db) {
    $q = $db->query($sql);
    foreach ($binds as $k => $v) $q->bind($k, $v);
    return $q;
};
$PAY_FROM = 'FROM ' . jcPayFromSql() . jcPayRentalJoin();

// Member name as the table shows it (first and last word capitalised)
function pmMemberName(string $name): string {
    $parts = explode(' ', $name);
    $parts[0] = ucfirst(strtolower($parts[0]));
    if (count($parts) > 1) $parts[count($parts) - 1] = ucfirst(strtolower($parts[count($parts) - 1]));
    return implode(' ', $parts);
}
// Display name of whoever verified a completed payment (same fallbacks as before)
function pmVerifierName(array $p): string {
    if ($p['payment_status'] !== 'Completed') return '';
    if (!empty($p['verified_by_name']) && $p['verified_by_name'] != 'System') return $p['verified_by_name'];
    if ($p['verified_by'] == 2) return 'Maria Santos';
    if ($p['verified_by'] == 1) return 'Nick Project';
    if ($p['verified_by'] == 3) return 'Juan Dela Cruz';
    return 'ID: ' . $p['verified_by'];
}

[$where, $binds] = $scope();
$listSql = "SELECT p.*,
                   " . jcPayNameSql() . " as member_name,
                   u.email as member_email, m.membership_status AS member_status,
                   b.branch_name,
                   COALESCE(pc.name, mp.plan_name) as plan_name,
                   CONCAT(vu.first_name,' ',vu.last_name) as verified_by_name
                   " . (jcAdjustmentsReady() ? ", CONCAT(au.first_name,' ',au.last_name) AS adjusted_by_name" : '') . "
                   " . jcPayRentalCols() . jcPtPayCols() . "
            $PAY_FROM" . jcPtPayJoin() . "
            LEFT JOIN branches b ON b.branch_id = " . jcPayBranchCol() . "
            LEFT JOIN membership_plans mp ON p.plan_id=mp.plan_id
            LEFT JOIN payment_configurations pc ON pc.id = (SELECT MIN(pc2.id) FROM payment_configurations pc2 WHERE pc2.linked_plan_id = p.plan_id)
            LEFT JOIN users vu ON p.verified_by = vu.user_id
            " . (jcAdjustmentsReady() ? 'LEFT JOIN users au ON p.adjusted_by = au.user_id' : '') . "
            WHERE 1=1 $where ORDER BY {$p['order_sql']}, p.payment_id DESC";

// ── CSV EXPORT — the table's rows under the same filters and sort, unpaginated ──
if (($_GET['export'] ?? '') === 'csv') {
    $rows = $run($listSql, $binds)->resultSet();
    // decode entities stored by sanitize() and defuse spreadsheet formulas
    $cell = fn($v) => is_string($v) ? preg_replace('/^[=+\-@\t\r]/', '\'$0', html_entity_decode($v, ENT_QUOTES, 'UTF-8')) : $v;
    $filterLine = implode(' · ', array_filter([$branchLabel, $payment_type !== '' ? JC_PAY_TYPES[$payment_type] : 'All payments',
                                               $payment_status ?: 'All statuses', $payment_method ?: 'All methods',
                                               $periodLabel, $search !== '' ? 'Search "' . $p['q'] . '"' : '']));
    $name = 'jc-payments-' . ($branch_id ? 'branch' . $branch_id : 'all') . '-' . ($date_from ?: 'any') . '_' . ($date_to ?: 'any') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows ₱ and — correctly
    foreach ([['JC Fitness — Payments'], ['Filters', $filterLine],
              ['Records', count($rows), 'Total amount', round(array_sum(array_column($rows, 'amount')), 2)],
              ['Generated', date('Y-m-d H:i')], [],
              ['Receipt #', 'Payment date', 'Type', 'Member / payer', 'Email', 'Branch', 'Plan / booking', 'Method', 'Reference #', 'Amount',
               'One-time fees', 'Adjustment', 'Adjustment reason', 'Adjusted by', 'Status', 'Verified by', 'Verified at', 'Notes'],
             ] as $line) fputcsv($fh, array_map($cell, $line));
    foreach ($rows as $r) {
        $rental = ($r['payment_category'] ?? '') === 'Rental';
        fputcsv($fh, array_map($cell, [
            $r['receipt_number'], $r['payment_date'], ['Rental' => 'Venue rental', 'PT Package' => 'PT package', 'Other' => 'Other sale'][$r['payment_category'] ?? ''] ?? 'Membership',
            $rental ? (string)$r['member_name'] : pmMemberName((string)$r['member_name']), $r['member_email'] ?? '',
            $r['branch_name'] ?? '', pmPayFor($r),
            $r['payment_method'], $r['reference_number'] ?? '',
            round((float)$r['amount'], 2),
            round((float)($r['fee_amount'] ?? 0), 2), round((float)($r['adjustment_amount'] ?? 0), 2), $r['adjustment_reason'] ?? '', $r['adjusted_by_name'] ?? '',
            $r['payment_status'], pmVerifierName($r),
            $r['payment_status'] === 'Completed' ? ($r['verified_at'] ?? '') : '', $r['notes'] ?? '',
        ]));
    }
    fclose($fh);
    exit;
}

$total_payments = (int)$run("SELECT COUNT(*) as total $PAY_FROM WHERE 1=1 $where", $binds)->single()['total'];
jcTableClamp($p, $total_payments);
$payments = $run("$listSql LIMIT :offset,:limit", $binds)
    ->bind(':offset', $p['offset'], PDO::PARAM_INT)->bind(':limit', $p['per_page'], PDO::PARAM_INT)->resultSet();

// ── STATS & CHARTS — follow branch, method and dates. Status is what each figure measures and
// the search only narrows the table; a breakdown chart also ignores its own dimension.
[$w, $b] = $scope(['status', 'search']);
$period = $run("SELECT COUNT(*) AS cnt, COALESCE(SUM(p.payment_status = 'Completed'), 0) AS completed,
                       COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN p.amount END), 0) AS revenue
                $PAY_FROM WHERE 1=1 $w", $b)->single();
$total_revenue = (float)$period['revenue'];
$completed_cnt = (int)$period['completed'];
$total_all     = (int)$period['cnt'];
$rate          = $total_all > 0 ? round(($completed_cnt / $total_all) * 100) : 0;
$avg           = $completed_cnt > 0 ? $total_revenue / $completed_cnt : 0;
// the venue-rental share of that revenue (shown under the Revenue tile when both kinds are in view)
$rental_revenue = $payment_type === '' && jcRentalReady()
    ? (float)$run("SELECT COALESCE(SUM(p.amount), 0) AS t $PAY_FROM WHERE p.payment_status = 'Completed' AND p.payment_category = 'Rental' $w", $b)->single()['t'] : 0.0;

[$w, $b] = $scope(['status', 'search', 'date']);
$pending_data  = $run("SELECT COUNT(*) as cnt, COALESCE(SUM(p.amount),0) as amt $PAY_FROM WHERE p.payment_status='Pending' $w", $b)->single();

// Revenue trend over the selected period: one bar per day up to two months, else one point
// per month. An open bound takes the first / last completed payment in scope. A month the
// period only partly covers (e.g. this month so far) is labelled with its dates, not "Oct 2026",
// so a low last point reads as a short month rather than a drop.
[$w, $b] = $scope(['status', 'search']);
$span  = $run("SELECT MIN(p.payment_date) AS lo, MAX(p.payment_date) AS hi $PAY_FROM WHERE p.payment_status='Completed' $w", $b)->single();
$tFrom = $date_from !== '' ? $date_from : (string)($span['lo'] ?? '');
$tTo   = $date_to !== '' ? $date_to : max($today, (string)($span['hi'] ?? ''));
$trend = ['labels' => [], 'data' => [], 'daily' => true];
if ($tFrom !== '' && $tFrom <= $tTo) {
    $trend['daily'] = (new DateTime($tFrom))->diff(new DateTime($tTo))->days < 62;
    $bucket = $trend['daily'] ? 'p.payment_date' : "DATE_FORMAT(p.payment_date,'%Y-%m')";
    $sums   = array_column($run("SELECT $bucket AS k, SUM(p.amount) AS total $PAY_FROM WHERE p.payment_status='Completed' $w GROUP BY k", $b)->resultSet(), 'total', 'k');
    $cur    = new DateTime($trend['daily'] ? $tFrom : substr($tFrom, 0, 7) . '-01');
    $end    = new DateTime($trend['daily'] ? $tTo : substr($tTo, 0, 7) . '-01');
    for (; $cur <= $end; $cur->modify($trend['daily'] ? '+1 day' : '+1 month')) {
        if ($trend['daily']) {
            $label = $cur->format('M j');
        } else {
            [$ms, $me] = [$cur->format('Y-m-01'), $cur->format('Y-m-t')];
            $s = max($ms, $date_from);                                   // open start: whole month
            $e = max($s, min($me, $date_to !== '' ? $date_to : $today)); // open end: up to today
            $label = $s === $ms && $e === $me ? $cur->format('M Y')
                   : date('M j', strtotime($s)) . ($s !== $e ? '–' . date('j', strtotime($e)) : '');
        }
        $trend['labels'][] = $label;
        $trend['data'][]   = round((float)($sums[$cur->format($trend['daily'] ? 'Y-m-d' : 'Y-m')] ?? 0), 2);
    }
}

[$w, $b] = $scope(['status', 'search', 'method']);
$payment_methods = $run("SELECT p.payment_method, COUNT(*) as count, SUM(p.amount) as total
                         $PAY_FROM WHERE p.payment_status='Completed' $w
                         GROUP BY p.payment_method", $b)->resultSet();

// by the payment's branch: a member's payment under the member's branch, a venue rental under the booking's
[$w, $b] = $scope(['status', 'search', 'branch']);
$branch_revenue = $run("SELECT " . jcPayBranchCol() . " AS branch_id, COALESCE(SUM(p.amount),0) as total, COUNT(*) as count
                        $PAY_FROM WHERE p.payment_status='Completed' $w
                        GROUP BY " . jcPayBranchCol(), $b)->resultSet();

// Both doughnuts: slices in a fixed order with one colour per method / branch — never by rank,
// so switching the period can't repaint a slice. Empty slices are left out. Each chart ignores
// its own filter to show shares; a selected method / branch keeps its colour, the rest go grey.
$donut = function (array $totals, array $names, $selected): array {
    $SLOTS = ['brand', 'info', 'success', 'warning', 'accent', 'muted']; // jcChart palette order
    $out = ['labels' => [], 'data' => [], 'colors' => []];
    $i = 0;
    foreach ($names as $key => $name) {
        $slot = $SLOTS[min($i++, count($SLOTS) - 1)];
        $total = round((float)($totals[$key] ?? 0), 2);
        if ($total <= 0) continue;
        $out['labels'][] = $name;
        $out['data'][]   = $total;
        $out['colors'][] = $selected === '' || $selected === 0 || (string)$selected === (string)$key ? $slot : 'faint';
    }
    return $out;
};
$methodTotals = array_column($payment_methods, 'total', 'payment_method');
$methodNames  = array_combine($PAY_METHODS, $PAY_METHODS);
foreach (array_keys($methodTotals) as $m) $methodNames[$m] ??= $m;   // a method outside the list still shows
$branchOrder  = $branchNames; ksort($branchOrder);                   // by branch_id: Main first
$methodsSub   = 'Completed · ' . $periodLabel . ($payment_method !== '' ? ' · all methods' : '');
$branchesSub  = 'Completed · ' . $periodLabel . ($branch_id ? ' · all branches' : '');

// The current view as URL params (page left out: any filter change starts on page 1)
$keep    = fn($v) => $v !== '' && $v !== 0 && $v !== null;
$state   = array_filter(['range' => $range, 'branch_id' => $branch_id, 'type' => $payment_type, 'method' => $payment_method, 'status' => $payment_status,
                         'q' => $p['q'], 'sort' => $p['sort'], 'dir' => $p['dir'], 'per_page' => $p['per_page']], $keep)
         + ($range === 'custom' ? array_filter(['date_from' => $date_from, 'date_to' => $date_to], $keep) : []);
$viewUrl = fn(array $over = []) => 'payments.php?' . http_build_query(array_filter(array_merge($state, $over), $keep));
$pendingHref = $viewUrl(['status' => 'Pending', 'range' => 'all', 'date_from' => null, 'date_to' => null, 'q' => null]);
$exportUrl   = 'payments.php?' . http_build_query(array_filter(['export' => 'csv', 'branch_id' => $branch_id, 'type' => $payment_type, 'status' => $payment_status,
                                                                'method' => $payment_method, 'q' => $p['q'], 'sort' => $p['sort'], 'dir' => $p['dir']], $keep)
                                                  + ['range' => 'custom', 'date_from' => $date_from, 'date_to' => $date_to]);

// Top bar: period pills (+ custom From/To) · branch · method — they scope the whole page
$navOpt = fn(string $url, string $label, bool $on) => '<option value="' . jcE($url) . '"' . ($on ? ' selected' : '') . '>' . jcE($label) . '</option>';
$branchSel = '<label class="jc-sr-only" for="payBranch">Branch</label><select id="payBranch" class="jc-select" data-jc-nav-select>'
           . $navOpt($viewUrl(['branch_id' => null]), 'All branches', !$branch_id);
foreach ($branches as $br) $branchSel .= $navOpt($viewUrl(['branch_id' => (int)$br['branch_id']]), $br['branch_name'], (int)$br['branch_id'] === $branch_id);
$branchSel .= '</select>';
$methodSel = '<label class="jc-sr-only" for="payMethod">Payment method</label><select id="payMethod" class="jc-select" data-jc-nav-select>'
           . $navOpt($viewUrl(['method' => null]), 'All methods', $payment_method === '');
foreach ($PAY_METHODS as $method) $methodSel .= $navOpt($viewUrl(['method' => $method]), $method, $method === $payment_method);
$methodSel .= '</select>';
// Type: memberships / venue rentals (recorded by the BAs — includes/rental_payments.php)
$typeSel = '';
if (jcRentalReady()) {
    $typeSel = '<label class="jc-sr-only" for="payType">Payment type</label><select id="payType" class="jc-select" data-jc-nav-select>'
             . $navOpt($viewUrl(['type' => null]), 'All payments', $payment_type === '');
    foreach (JC_PAY_TYPES as $k => $label) $typeSel .= $navOpt($viewUrl(['type' => $k]), $label, $k === $payment_type);
    $typeSel .= '</select>';
}
$filterBar = '<div class="jc-toolbar-row" data-jc-part="filters">'
    . jcPeriodPills(array_map(fn($r) => $r[0], $PAY_RANGES) + ['custom' => 'Custom'], $range,
                    fn($k) => $viewUrl(['range' => $k, 'date_from' => null, 'date_to' => null]),
                    ['from' => $date_from, 'to' => $date_to, 'param_from' => 'date_from', 'param_to' => 'date_to', 'action' => 'payments.php',
                     'hidden' => ['range' => 'custom'] + array_diff_key($state, ['range' => 1, 'date_from' => 1, 'date_to' => 1])])
    . '<div class="jc-toolbar-group">' . $branchSel . $typeSel . $methodSel . '</div></div>';

// Table toolbar: status + search only narrow the table
$opt = fn($value, string $label, $current) => '<option value="' . jcE($value) . '"' . ((string)$value === (string)$current ? ' selected' : '') . '>' . jcE($label) . '</option>';
$filters = '<select class="jc-select" name="status" aria-label="Status">' . $opt('', 'All statuses', $payment_status);
foreach ($PAY_STATUSES as $s) $filters .= $opt($s, $s, $payment_status);
$filters .= '</select>';
$isFiltered = $search !== '' || $branch_id > 0 || $payment_status !== '' || $payment_method !== '' || $payment_type !== '';
$chartData = [
    'methods'  => $donut($methodTotals, $methodNames, $payment_method) + ['center' => $payment_method !== '' ? 'All methods' : 'Revenue'],
    'branches' => $donut(array_column($branch_revenue, 'total', 'branch_id'), $branchOrder, $branch_id) + ['center' => $branch_id ? 'All branches' : 'Revenue'],
    'trend'    => $trend,
];
?>
<div class="jc-page" data-jc-live="payments" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Payments</h2>
            <p class="jc-page-sub" data-jc-part="sub">Process and verify member payments · venue rentals recorded by the branches · <?= jcE(implode(' · ', array_filter([$branchLabel, $payment_type !== '' ? JC_PAY_TYPES[$payment_type] : '', $payment_method, $periodLabel]))) ?></p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" data-jc-part="export" href="<?= jcE($exportUrl) ?>" title="Download the transactions below as CSV — same filters and sort as the table"><i class="fa-solid fa-file-export" aria-hidden="true"></i>Export CSV</a>
            <button type="button" class="jc-btn jc-btn--primary" onclick="showModal('processPaymentModal')"><i class="fa-solid fa-plus" aria-hidden="true"></i>Process payment</button>
        </div>
    </div>

    <?php if ($success): ?>
    <div class="jc-alert jc-alert--success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><?= $success ?></div></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div><?= jcE($error) ?></div></div>
    <?php endif; ?>

    <?= $filterBar ?>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-peso-sign', 'label' => 'Revenue', 'value' => jcE(jcMoney($total_revenue)), 'variant' => 'success',
                    'sub' => 'Completed · ' . $periodLabel . ($rental_revenue > 0 ? ' · ' . jcMoney($rental_revenue) . ' venue rentals' : '')]) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Pending payments', 'value' => jcE(jcMoney($pending_data['amt'])), 'variant' => 'warning',
                    'sub' => number_format((int)$pending_data['cnt']) . ' transactions · all dates', 'href' => $pendingHref, 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Completion rate', 'value' => $rate . '%', 'variant' => 'info', 'sub' => number_format((int)$completed_cnt) . ' of ' . number_format((int)$total_all) . ' completed']) ?>
        <?= jcStat(['icon' => 'fa-credit-card', 'label' => 'Average payment', 'value' => jcE(jcMoney($avg)), 'variant' => 'neutral', 'sub' => 'Per completed payment']) ?>
    </div>

    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Payment methods</h3><p class="jc-card-sub" data-jc-part="methods-sub"><?= jcE($methodsSub) ?></p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="paymentMethodsChart" role="img" aria-label="Completed revenue by payment method"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Revenue by branch</h3><p class="jc-card-sub" data-jc-part="branches-sub"><?= jcE($branchesSub) ?></p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="branchRevenueChart" role="img" aria-label="Completed revenue by branch"></canvas></div></div>
        </section>
    </div>

    <section class="jc-card">
        <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Revenue trend</h3><p class="jc-card-sub" data-jc-part="trend-sub">Completed · <?= $trend['daily'] ? 'by day' : 'by month' ?> · <?= jcE($periodLabel) ?></p></div></div>
        <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="revenueTrendChart" role="img" aria-label="Completed revenue over the selected period"></canvas></div></div>
    </section>
    <div hidden data-jc-part="chart-data" data-json="<?= jcE(json_encode($chartData)) ?>"></div>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Transactions', 'count' => $total_payments, 'noun' => 'payment', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search member or receipt…', 'filters' => $filters,
                            'keep' => ['range', 'date_from', 'date_to', 'branch_id', 'type', 'method']]) ?>
        <div class="jc-table-wrap">
            <table class="jc-table">
                <thead data-jc-part="thead"><tr>
                    <?= jcSortTh('Member', 'member', $p) ?>
                    <th data-priority="low">Receipt</th>
                    <th>Branch</th>
                    <th data-priority="mid">Plan</th>
                    <?= jcSortTh('Amount', 'amount', $p, 'jc-num') ?>
                    <?= jcSortTh('Date', 'date', $p) ?>
                    <th data-priority="mid">Method</th>
                    <?= jcSortTh('Status', 'status', $p) ?>
                    <th data-priority="mid">Verified by</th>
                    <th class="jc-col-actions"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$payments):
                    // Clear filters keeps the period; with nothing else set, offer all time instead
                    if ($isFiltered)          echo jcEmptyRow(10, 'No payments found', 'Try a different search or filter.', 'fa-credit-card',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['branch_id' => null, 'type' => null, 'method' => null, 'status' => null, 'q' => null])) . '" data-jc-nav>Clear filters</a>');
                    elseif ($range !== 'all') echo jcEmptyRow(10, 'No payments in this period', $periodLabel, 'fa-credit-card',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['range' => 'all', 'date_from' => null, 'date_to' => null])) . '" data-jc-nav>Show all time</a>');
                    else                      echo jcEmptyRow(10, 'No payments found', 'Payments appear here.', 'fa-credit-card');
                else: foreach ($payments as $pay):
                    $isRental = ($pay['payment_category'] ?? '') === 'Rental';
                    $isPt     = ($pay['payment_category'] ?? '') === 'PT Package';
                    // the plan ("· 5 months" when the member chose the length) or "PT package · 12 sessions · Coach"
                    if (!$isRental && ($isPt || $pay['plan_name'] !== null)) $pay['plan_name'] = pmPayFor($pay);
                    $verifier = pmVerifierName($pay);
                    $viewData = $pay; $viewData['verified_by_name'] = $pay['payment_status'] === 'Completed' ? ($pay['verified_by_name'] ?: 'System') : '';
                    if ($isPt) $viewData += ['pt_trainer' => html_entity_decode((string)($pay['pt_trainer_name'] ?? ''), ENT_QUOTES, 'UTF-8'),
                                             'pt_sessions' => (int)($pay['pt_sessions'] ?? 0), 'pt_used' => (int)($pay['pt_used'] ?? 0)];   // the view dialog's PT lines
                    $proof = !empty($pay['proof_of_payment']) ? '../payment_proof.php?payment_id=' . (int)$pay['payment_id'] : null;
                    if ($proof) $viewData['proof_url'] = $proof;
                    $rentalFor = $isRental ? html_entity_decode((string)($pay['rental_title'] ?? ''), ENT_QUOTES, 'UTF-8') : '';
                    // One-time fees + discount / extra charge (the amount is what was paid)
                    $fee    = (float)($pay['fee_amount'] ?? 0);
                    $adjAmt = (float)($pay['adjustment_amount'] ?? 0);
                    $adjWhy = html_entity_decode((string)($pay['adjustment_reason'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $adjTxt = $adjAmt < 0 ? '−' . jcMoney(-$adjAmt) . ' discount' : ($adjAmt > 0 ? '+' . jcMoney($adjAmt) . ' extra charge' : '');
                    if ($adjTxt !== '') {   // the shared view dialog shows notes, so the adjustment goes first there
                        $viewData['notes'] = trim('Adjustment: ' . $adjTxt . ($adjWhy !== '' ? ' (' . $adjWhy . ')' : '')
                                           . (!empty($pay['adjusted_by_name']) ? ' by ' . $pay['adjusted_by_name'] : '') . "\n" . html_entity_decode((string)($pay['notes'] ?? ''), ENT_QUOTES, 'UTF-8'));
                    }
                    $verifyData = ['method' => $pay['payment_method'], 'amount' => (float)$pay['amount'], 'reference' => $pay['reference_number'] ?? null, 'proof' => $proof];
                    if ($pay['payment_status'] === 'Pending' && !$isRental) {   // the verify dialog's breakdown: the price parts, before the adjustment
                        $exp   = jcPaymentExpected(['adjustment_amount' => 0] + $pay, $pay['plan_id'] ?? null);
                        $lines = [['label' => $isPt ? jcPtLabel($pay['pt_package_name'] ?? null, isset($pay['pt_sessions']) ? (int)$pay['pt_sessions'] : null) : ($pay['plan_name'] ?? 'Membership'),
                                   'sub' => $isPt ? (!empty($pay['pt_trainer_name']) ? 'with ' . $pay['pt_trainer_name'] : '') : '', 'amount' => $exp['base']]];
                        if ($exp['fee'] > 0) $lines[] = ['label' => 'One-time fees', 'sub' => 'Joining fee, access card', 'amount' => $exp['fee'], 'fee' => true];
                        $verifyData += ['lines' => $lines, 'pt' => $isPt, 'adj' => $adjAmt, 'adjReason' => $adjWhy, 'discountId' => (int)($pay['discount_id'] ?? 0)];
                    }
                ?>
                    <tr>
                        <?php if ($isRental): ?>
                        <td><div class="jc-cell-text"><div class="jc-cell-name"><?= jcE(html_entity_decode((string)$pay['member_name'], ENT_QUOTES, 'UTF-8')) ?></div><div class="jc-cell-sub"><span class="pay-rental-tag"><i class="fa-solid fa-building" aria-hidden="true"></i>Venue client</span></div></div></td>
                        <?php else: ?>
                        <td><div class="jc-cell-text"><div class="jc-cell-name"><?= jcE(pmMemberName((string)$pay['member_name'])) ?></div><div class="jc-cell-sub jc-truncate" title="<?= jcE($pay['member_email']) ?>"><?= jcE($pay['member_email']) ?></div></div></td>
                        <?php endif; ?>
                        <td data-priority="low" class="jc-nowrap"><?= jcE($pay['receipt_number']) ?></td>
                        <td><?= jcE($pay['branch_name'] ?? 'N/A') ?></td>
                        <td data-priority="mid"><?= $isRental ? '<span class="jc-truncate" title="' . jcE($rentalFor) . '">Venue rental' . ($rentalFor !== '' ? ' · ' . jcE($rentalFor) : '') . '</span>' : jcE($pay['plan_name'] ?? 'N/A') ?></td>
                        <td class="jc-num jc-nowrap"><div class="jc-cell-text"><div><?= jcE(jcMoney($pay['amount'])) ?></div><?php if ($adjTxt !== ''): ?><div class="jc-cell-sub" title="<?= jcE($adjWhy . (!empty($pay['adjusted_by_name']) ? ' — ' . $pay['adjusted_by_name'] : '')) ?>"><?= jcE($adjTxt) ?></div><?php elseif ($fee > 0): ?><div class="jc-cell-sub">incl. <?= jcE(jcMoney($fee)) ?> fees</div><?php endif; ?></div></td>
                        <td class="jc-nowrap"><?= jcE(jcDate($pay['payment_date'])) ?></td>
                        <td data-priority="mid"><?= jcE($pay['payment_method']) ?></td>
                        <?php // a new member's payment is confirmed by the branch BA's approval, not verified here
                              $isSignup = $pay['payment_status'] === 'Pending' && !$isRental && !$isPt && ($pay['member_status'] ?? '') === 'Pending'; ?>
                        <td><div class="jc-cell-text"><div><?= jcStatusBadge($pay['payment_status']) ?></div><?php if ($isSignup): ?><div class="jc-cell-sub" title="Confirmed when the branch Club Admin approves the member">New sign-up</div><?php endif; ?></div></td>
                        <td data-priority="mid"><?= $verifier !== '' ? jcE($verifier) : '<span class="jc-text-muted">—</span>' ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View payment', "onclick='openViewPayment(" . json_encode($viewData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ")'") ?>
                            <?php if ($pay['payment_status'] === 'Pending' && !$isRental && !$isSignup): ?>
                            <?= jcIconBtn('fa-circle-check', 'Verify payment', 'onclick="' . jcE('openVerifyPayment(' . (int)$pay['payment_id'] . ', ' . json_encode((string)$pay['receipt_number']) . ', ' . json_encode((string)$pay['member_name']) . ', ' . json_encode($verifyData) . ')') . '"') ?>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($total_payments, $p, 'data-jc-part="footer"') ?>
    </section>
</div>

<script>
// View Payment — shared master-template modal (includes/ui_modals/payment_view.php)
window.openViewPayment = function (p) { jcRenderPaymentView(p); };
(function () {
    var root = document.querySelector('[data-jc-live="payments"]');
    if (!root) return;
    // Charts read the data part, so they redraw from it after every live filter change
    function draw() {
        var el = root.querySelector('[data-jc-part="chart-data"]'); if (!el) return;
        var DATA = JSON.parse(el.getAttribute('data-json'));
        jcChart('paymentMethodsChart', { type: 'doughnut', labels: DATA.methods.labels, series: [{ label: 'Revenue', data: DATA.methods.data, colors: DATA.methods.colors }], format: 'money', centerLabel: DATA.methods.center, emptyText: 'No completed payments in this period' });
        jcChart('branchRevenueChart', { type: 'doughnut', labels: DATA.branches.labels, series: [{ label: 'Revenue', data: DATA.branches.data, colors: DATA.branches.colors }], format: 'money', centerLabel: DATA.branches.center, emptyText: 'No completed payments in this period' });
        jcChart('revenueTrendChart', { type: DATA.trend.daily ? 'bar' : 'line', labels: DATA.trend.labels, series: [{ label: 'Revenue', data: DATA.trend.data }], format: 'money', emptyText: 'No completed payments in this period' });
    }
    root.addEventListener('jc:live', function () { if (typeof Chart !== 'undefined') draw(); });
    if (typeof Chart === 'undefined') { var s = document.createElement('script'); s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js'; s.onload = draw; document.head.appendChild(s); }
    else draw();
})();
</script>
