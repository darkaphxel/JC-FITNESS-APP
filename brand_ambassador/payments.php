<?php
// ============================================
// PAYMENTS MANAGEMENT — Brand Ambassador View
// Scoped to the BA's branch
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/payment_proofs.php';   // payment rule + which queue a pending payment belongs to
require_once '../includes/plan_pricing.php';     // plan labels, member-chosen lengths (payments.term_months), contracts
require_once '../includes/pt_packages.php';      // PT package payments: activate on verify, cancel on reject
require_once '../includes/ui_adjust.php';        // the "Discount or extra charge" control in the verify dialog

$session = Session::getInstance();
$auth = Auth::getInstance();

$auth->requireRole(['brand_ambassador']);

$user_id   = $session->getUserId();
$branch_id = $session->getBranchId();
$db        = Database::getInstance();

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// ============================================
// AJAX ACTIONS
// ============================================
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) &&
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

if ($is_ajax && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requirePostWithCsrf();   // verify / reject need the token (payments are cashless — no 'record cash' action)
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    // ── Shared audit helper ─────────────────────────────────────────
    // Inserts a row into audit_logs with old/new JSON snapshots.
    $write_audit = function(string $act, string $table, int $record_id, ?array $old, ?array $new) use ($db, $user_id) {
        $db->query("INSERT INTO audit_logs
                        (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent, created_at)
                    VALUES
                        (:uid, :act, :tbl, :rid, :old, :new, :ip, :ua, NOW())")
           ->bind(':uid', $user_id)
           ->bind(':act', $act)
           ->bind(':tbl', $table)
           ->bind(':rid', $record_id)
           ->bind(':old', $old  ? json_encode($old)  : null)
           ->bind(':new', $new  ? json_encode($new)  : null)
           ->bind(':ip',  $_SERVER['REMOTE_ADDR']     ?? null)
           ->bind(':ua',  $_SERVER['HTTP_USER_AGENT'] ?? null)
           ->execute();
    };

    // ── Verify payment ──────────────────────────────────────────────
    if ($action === 'verify') {
        $payment_id = (int)($_POST['payment_id'] ?? 0);
        if (!$payment_id) { echo json_encode(['success' => false, 'message' => 'Invalid payment ID']); exit(); }

        // Confirm payment belongs to this branch
        $pay = $db->query("
            SELECT p.*, m.member_id, m.membership_plan_id, m.rfid_tag,
                   m.membership_status   AS old_membership_status,
                   m.payment_status      AS old_payment_status,
                   m.membership_end_date AS old_membership_end_date,
                   CONCAT(u.first_name, ' ', u.last_name) AS member_name, mp.plan_name
            FROM payments p
            JOIN members m  ON p.member_id  = m.member_id
            JOIN users   u  ON m.user_id    = u.user_id
            LEFT JOIN membership_plans mp ON mp.plan_id = p.plan_id
            WHERE p.payment_id = :pid AND u.branch_id = :bid
        ")->bind(':pid', $payment_id)->bind(':bid', $branch_id)->single();

        if (!$pay) { echo json_encode(['success' => false, 'message' => 'Payment not found']); exit(); }
        if ($pay['payment_status'] !== 'Pending') {
            echo json_encode(['success' => false, 'message' => 'Only pending payments can be verified']); exit();
        }
        $isPt = ($pay['payment_category'] ?? '') === 'PT Package';
        // A member still waiting for approval: their membership payment is part of the application and
        // is confirmed by approving them (approve_members.php) — never verified on its own.
        if (!$isPt && $pay['old_membership_status'] === 'Pending') {
            echo json_encode(['success' => false, 'message' => JC_SIGNUP_PAYMENT_MSG]); exit();
        }
        // Confirming a payment: the BA's tick + the shared payment rule (includes/payment_proofs.php)
        if (($_POST['payment_confirmed'] ?? '') !== '1') {
            echo json_encode(['success' => false, 'message' => 'Tick "I checked this payment in the GCash/bank account" to verify it.']); exit();
        }
        // Discount / extra charge chosen in the dialog (a listed discount, an "Other" one, or a late
        // charge): none clears one on file. A BA's own discount is limited to a % of the plan /
        // package price — never the fees; a listed one applies in full (payment_proofs.php jcReadAdjustment).
        $origAdj = ['amount' => (float)($pay['adjustment_amount'] ?? 0), 'reason' => $pay['adjustment_reason'] ?? null];
        $adjChanged = false;
        $adj = null;
        if (isset($_POST['adjustment_amount'])) {
            $exp  = jcPaymentExpected(['adjustment_amount' => 0] + $pay, $pay['membership_plan_id']);
            $base = round((float)($exp['base'] ?? $pay['amount']) + $exp['fee'], 2);
            $adj  = jcReadAdjustment($_POST, $base, true, $exp['base'] !== null ? (float)$exp['base'] : null, $isPt ? 'pt' : 'membership');
            if (!$adj['ok']) { echo json_encode(['success' => false, 'message' => $adj['message']]); exit(); }
            $adjChanged = abs($adj['amount'] - $origAdj['amount']) >= 0.005 || $adj['reason'] !== $origAdj['reason'];
            $pay['adjustment_amount'] = $adj['amount'];
            $pay['adjustment_reason'] = $adj['reason'];
        }
        if (($payErr = jcPaymentRowConfirmError($pay, $pay['membership_plan_id'])) !== null) {
            echo json_encode(['success' => false, 'message' => $payErr]); exit();
        }

        try {
            $db->beginTransaction();

            // Save the adjustment the check above passed with (amount stays what the member paid)
            if ($adjChanged && jcAdjustmentsReady()) {
                $db->query("UPDATE payments SET adjustment_amount = :a, adjustment_reason = :r,
                                   adjusted_by = :by, adjusted_at = IF(:a2 = 0, NULL, NOW())
                            WHERE payment_id = :pid AND payment_status = 'Pending'")
                   ->bind(':a', $pay['adjustment_amount'])->bind(':r', $pay['adjustment_reason'])
                   ->bind(':by', $pay['adjustment_amount'] == 0 ? null : $user_id)->bind(':a2', $pay['adjustment_amount'])
                   ->bind(':pid', $payment_id)->execute();
                if ($adj) jcSaveDiscountCols($payment_id, $adj);   // which listed discount / what %
                $e0 = jcPaymentExpected(['adjustment_amount' => 0] + $pay, $pay['membership_plan_id']);
                jcLogAdjustment($payment_id, $origAdj['amount'], $origAdj['reason'], (float)$pay['adjustment_amount'], $pay['adjustment_reason'], [
                    'receipt' => $pay['receipt_number'], 'member' => $pay['member_name'], 'where' => 'verify', 'paid' => $pay['amount'],
                    'for' => $isPt ? 'PT package' : ($pay['plan_name'] ?? null), 'price' => $e0['expected'],
                    'discount_id' => $adj['discount_id'] ?? null, 'percent' => $adj['percent'] ?? null,
                ]);
            }

            // Mark payment completed (only a Pending → Completed change, so it can't happen twice)
            $db->query("UPDATE payments
                        SET payment_status = 'Completed',
                            verified_by    = :user_id,
                            verified_at    = NOW()
                        WHERE payment_id = :payment_id AND payment_status = 'Pending'")
               ->bind(':user_id',    $user_id)
               ->bind(':payment_id', $payment_id)
               ->execute();
            if ($db->rowCount() === 0) throw new Exception('This payment was already processed.');

            if ($isPt) {
                // A PT package: it starts now — the trainer becomes the member's trainer and both are told
                // (includes/pt_packages.php). The membership itself doesn't change.
                $pk = jcPtActivate($payment_id, (int)$user_id);
                $write_audit('VERIFY_PAYMENT', 'payments', $payment_id,
                    ['payment_status' => 'Pending', 'verified_by' => null, 'verified_at' => null],
                    ['payment_status' => 'Completed', 'verified_by' => $user_id, 'verified_at' => date('Y-m-d H:i:s'),
                     'pt_package' => $pk ? jcPtSessionsText((int)$pk['sessions_total']) : null]);
                if ($pk) $write_audit('PT_PACKAGE_ACTIVATED', 'member_pt_packages', (int)$pk['member_package_id'], ['status' => 'Pending'],
                    ['status' => 'Active', 'member' => html_entity_decode((string)$pay['member_name'], ENT_QUOTES, 'UTF-8'),
                     'sessions' => (int)$pk['sessions_total'], 'trainer_id' => $pk['trainer_id'] ? (int)$pk['trainer_id'] : null, 'receipt' => $pay['receipt_number']]);
                $db->commit();
                echo json_encode(['success' => true, 'message' => 'Payment verified. The PT package (' . ($pk ? jcPtSessionsText((int)$pk['sessions_total']) : 'sessions') . ') is active.']);
                exit();
            }

            // Extend membership — shared rule (includes/functions.php)
            $new_end = extendMembershipFromPayment($payment_id) ?? $pay['old_membership_end_date'];

            $db->query("UPDATE members
                        SET membership_plan_id    = COALESCE(:pid, membership_plan_id),
                            membership_status     = 'Active',
                            payment_status        = 'Paid',
                            last_payment_date     = CURDATE()
                        WHERE member_id = :mid")
               ->bind(':pid',   $pay['plan_id'])
               ->bind(':mid',   $pay['member_id'])
               ->execute();

            // Reactivate user account
            $db->query("UPDATE users u
                        JOIN members m ON m.user_id = u.user_id
                        SET u.is_active = 1
                        WHERE m.member_id = :mid")
               ->bind(':mid', $pay['member_id'])->execute();

            // Notification to member
            $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                        SELECT m.user_id, 'In-App', 'Payment Verified',
                               CONCAT('Your payment of ₱', FORMAT(:amt,2), ' has been verified. Membership renewed until ', DATE_FORMAT(:end,'%M %d, %Y'), '.'),
                               'payment', :pid, 'Pending', NOW()
                        FROM members m WHERE m.member_id = :mid")
               ->bind(':amt', $pay['amount'])
               ->bind(':end', $new_end)
               ->bind(':pid', $payment_id)
               ->bind(':mid', $pay['member_id'])
               ->execute();

            // Audit log — payment row
            $write_audit('VERIFY_PAYMENT', 'payments', $payment_id,
                ['payment_status' => 'Pending', 'verified_by' => null, 'verified_at' => null]
                    + ($adjChanged ? ['adjustment_amount' => $origAdj['amount'], 'adjustment_reason' => $origAdj['reason']] : []),
                ['payment_status' => 'Completed', 'verified_by' => $user_id, 'verified_at' => date('Y-m-d H:i:s')]
                    + ($adjChanged ? ['adjustment_amount' => $pay['adjustment_amount'], 'adjustment_reason' => $pay['adjustment_reason']] : [])
            );

            // Audit log — member row
            $write_audit('VERIFY_PAYMENT', 'members', $pay['member_id'],
                [
                    'membership_status'   => $pay['old_membership_status'],
                    'payment_status'      => $pay['old_payment_status'],
                    'membership_end_date' => $pay['old_membership_end_date'],
                ],
                [
                    'membership_status'   => 'Active',
                    'payment_status'      => 'Paid',
                    'membership_end_date' => $new_end,
                ]
            );

            $db->commit();
            echo json_encode(['success' => true, 'message' => 'Payment verified. Membership renewed until ' . date('M d, Y', strtotime($new_end)) . '.']);
        } catch (Exception $e) {
            $db->rollback();
            error_log('Payment verify error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    // ── Reject payment ──────────────────────────────────────────────
    if ($action === 'reject') {
        $payment_id = (int)($_POST['payment_id'] ?? 0);
        $reason     = trim($_POST['reason'] ?? '');
        if (!$payment_id) { echo json_encode(['success' => false, 'message' => 'Invalid payment ID']); exit(); }

        $pay = $db->query("
            SELECT p.*, m.member_id, m.membership_status AS member_status
            FROM payments p
            JOIN members m ON p.member_id = m.member_id
            JOIN users   u ON m.user_id   = u.user_id
            WHERE p.payment_id = :pid AND u.branch_id = :bid
        ")->bind(':pid', $payment_id)->bind(':bid', $branch_id)->single();

        if (!$pay) { echo json_encode(['success' => false, 'message' => 'Payment not found']); exit(); }
        if ($pay['payment_status'] !== 'Pending') {
            echo json_encode(['success' => false, 'message' => 'Only pending payments can be rejected']); exit();
        }
        // Failing a sign-up's payment alone used to leave the applicant Pending with no payment
        // and no word to them — the application is rejected (or approved) as a whole instead.
        $isPt = ($pay['payment_category'] ?? '') === 'PT Package';
        if (!$isPt && $pay['member_status'] === 'Pending') {
            echo json_encode(['success' => false, 'message' => JC_SIGNUP_PAYMENT_MSG]); exit();
        }

        try {
            $db->beginTransaction();

            // Safe null-aware notes append
            $new_notes = trim(($pay['notes'] ?? '') . "\nRejected: " . $reason);

            $db->query("UPDATE payments SET payment_status = 'Failed', notes = :notes WHERE payment_id = :pid")
               ->bind(':notes', $new_notes)
               ->bind(':pid',   $payment_id)
               ->execute();
            if ($isPt) jcPtCancelForPayment($payment_id, $reason);   // the package it would have bought

            // Notification to member
            $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                        SELECT m.user_id, 'In-App', 'Payment Rejected',
                               CONCAT('Your payment of ₱', FORMAT(:amt,2), ' was rejected.',
                                      IF(:reason != '', CONCAT(' Reason: ', :reason2), '')),
                               'payment', :pid, 'Pending', NOW()
                        FROM members m WHERE m.member_id = :mid")
               ->bind(':amt',     $pay['amount'])
               ->bind(':reason',  $reason)
               ->bind(':reason2', $reason)
               ->bind(':pid',     $payment_id)
               ->bind(':mid',     $pay['member_id'])
               ->execute();

            // Audit log
            $write_audit('REJECT_PAYMENT', 'payments', $payment_id,
                ['payment_status' => 'Pending', 'notes' => $pay['notes']],
                ['payment_status' => 'Failed',  'notes' => $new_notes, 'rejection_reason' => $reason, 'rejected_by' => $user_id, 'rejected_at' => date('Y-m-d H:i:s')]
            );

            $db->commit();
            echo json_encode(['success' => true, 'message' => 'Payment has been rejected.']);
        } catch (Exception $e) {
            $db->rollback();
            error_log('Payment reject error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    exit();
}

// ============================================
// PAGE DATA — the PM Payments page (project_manager/payments.php), locked to the session branch.
// The bar at the top — period pills (+ custom From/To) and method — scopes the stats, both charts,
// the table and the CSV export; the status pills and the search in the table toolbar only narrow
// the table. Live page (data-jc-live, assets/js/jc-ui.js): a filter, sort or page change swaps
// the data-jc-part sections in place — no reload.
// GET: range=today|this_week|this_month|last_month|this_year|all, or range=custom + date_from /
//      date_to (empty = open bound); method; status=Pending|Completed|Failed|Refunded; q; sort; dir;
//      page; per_page. Older links: filter=pending|completed|failed (= that status, every date).
// ============================================
require_once '../includes/report_functions.php'; // rptDateRangeLabel()
require_once '../includes/rental_payments.php';  // venue rentals: payments-with-branch SQL, record dialog rules
$branch_id = (int)$branch_id;
$tp = jcTableParams(['date' => 'p.payment_date', 'amount' => 'p.amount', 'member' => jcPayNameSql(), 'status' => 'p.payment_status'], '', 'desc', 10);
$PAY_STATUSES = ['Pending', 'Completed', 'Failed', 'Refunded'];
$PAY_METHODS  = ['Cash', 'GCash', 'Bank Transfer', 'Credit Card', 'Debit Card'];

$legacyStatus   = ['pending' => 'Pending', 'completed' => 'Completed', 'failed' => 'Failed'][$_GET['filter'] ?? ''] ?? '';
$payment_status = in_array($_GET['status'] ?? '', $PAY_STATUSES, true) ? $_GET['status'] : $legacyStatus;
$payment_method = in_array($_GET['method'] ?? '', $PAY_METHODS, true) ? $_GET['method'] : '';
$payment_type   = jcRentalReady() && isset(JC_PAY_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';   // membership | rental
$search         = $tp['q'] !== '' ? $tp['q'] : trim((string)($_GET['search'] ?? ''));

// Period: a preset key, or custom dates. Opens on this month (old status links: every date).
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
} elseif ($legacyStatus !== '') {
    $range = 'all'; $date_from = $date_to = '';
} else {
    $range = 'this_month';
    [, $date_from, $date_to] = $PAY_RANGES[$range];
}
$periodLabel = $date_from !== '' && $date_to !== '' ? rptDateRangeLabel($date_from, $date_to)
             : ($date_from !== '' ? 'From ' . jcDate($date_from) : ($date_to !== '' ? 'Until ' . jcDate($date_to) : 'All time'));

/** " AND …" conditions + binds for the active filters (aliases p, u, vb) — always this branch; $skip leaves dimensions out.
 *  Branch: a venue rental counts under the booking's branch, a membership payment under the member's (jcPayBranchCol). */
$scope = function (array $skip = []) use ($branch_id, $payment_status, $payment_method, $payment_type, $date_from, $date_to, $search): array {
    $on = fn(string $dim, $value) => $value !== '' && !in_array($dim, $skip, true);
    $w = ' AND ' . jcPayBranchCol() . ' = :bid'; $b = [':bid' => $branch_id];
    if ($on('type', $payment_type))     { $w .= jcPayTypeSql($payment_type); }
    if ($on('status', $payment_status)) { $w .= ' AND p.payment_status = :status';   $b[':status']    = $payment_status; }
    if ($on('method', $payment_method)) { $w .= ' AND p.payment_method = :method';   $b[':method']    = $payment_method; }
    if ($on('date', $date_from))        { $w .= ' AND p.payment_date >= :date_from'; $b[':date_from'] = $date_from; }
    if ($on('date', $date_to))          { $w .= ' AND p.payment_date <= :date_to';   $b[':date_to']   = $date_to; }
    if ($on('search', $search))         { $w .= ' AND (' . jcPayNameSql() . ' LIKE :s OR p.receipt_number LIKE :s2 OR p.reference_number LIKE :s3'
                                              . (jcRentalReady() ? ' OR vb.title LIKE :s4' : '') . ')';
                                          $b[':s'] = $b[':s2'] = $b[':s3'] = "%$search%"; if (jcRentalReady()) $b[':s4'] = "%$search%"; }
    return [$w, $b];
};
$run = function (string $sql, array $binds) use ($db) {
    $q = $db->query($sql);
    foreach ($binds as $k => $v) $q->bind($k, $v);
    return $q;
};
$PAY_FROM = 'FROM ' . jcPayFromSql() . jcPayRentalJoin();

[$where, $binds] = $scope();
$orderSql = $tp['order_sql'] !== '' ? $tp['order_sql'] . ', p.payment_id DESC'
          : "FIELD(p.payment_status,'Pending','Completed','Failed','Refunded','Partial'), p.payment_date DESC, p.payment_id DESC";   // to-do first
$listSql = "SELECT p.*,
                   " . jcPayNameSql() . " AS member_name,
                   u.email AS member_email, m.member_code, m.rfid_tag, m.membership_status AS member_status,
                   COALESCE(pc.name, mp.plan_name) AS plan_name,
                   CONCAT(vu.first_name,' ',vu.last_name) AS verified_by_name
                   " . (jcAdjustmentsReady() ? ", CONCAT(au.first_name,' ',au.last_name) AS adjusted_by_name" : '') . "
                   " . jcPayRentalCols() . jcPtPayCols() . "
            $PAY_FROM" . jcPtPayJoin() . "
            LEFT JOIN payment_configurations pc ON pc.id = (SELECT MIN(pc2.id) FROM payment_configurations pc2 WHERE pc2.linked_plan_id = p.plan_id)
            LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
            LEFT JOIN users vu ON p.verified_by = vu.user_id
            " . (jcAdjustmentsReady() ? 'LEFT JOIN users au ON p.adjusted_by = au.user_id' : '') . "
            WHERE 1=1 $where ORDER BY $orderSql";
/** What a payment row was for, in words: the plan, "PT package · 12 sessions · Coach", or the venue booking. */
$payFor = function (array $r): string {
    if (($r['payment_category'] ?? '') === 'Rental') return trim(($r['rental_title'] ?? 'Venue booking') . (!empty($r['rental_date']) ? ' (' . $r['rental_date'] . ')' : ''));
    if (($r['payment_category'] ?? '') === 'PT Package') return jcPtLabel($r['pt_package_name'] ?? null, isset($r['pt_sessions']) ? (int)$r['pt_sessions'] : null, $r['pt_trainer_name'] ?? null);
    if (($r['payment_category'] ?? '') === 'Other') return 'Other sale · ' . (trim(html_entity_decode((string)($r['item_label'] ?? ''), ENT_QUOTES, 'UTF-8')) ?: 'sales records');
    return jcPaymentPlanLabel(html_entity_decode((string)($r['plan_name'] ?? ''), ENT_QUOTES, 'UTF-8'), $r['term_months'] ?? null);
};

// ── CSV EXPORT — the table's rows under the same filters and sort, unpaginated ──
if (($_GET['export'] ?? '') === 'csv') {
    $rows = $run($listSql, $binds)->resultSet();
    // decode entities stored by sanitize() and defuse spreadsheet formulas
    $cell = fn($v) => is_string($v) ? preg_replace('/^[=+\-@\t\r]/', '\'$0', html_entity_decode($v, ENT_QUOTES, 'UTF-8')) : $v;
    $filterLine = implode(' · ', array_filter([getBranchName($branch_id), $payment_type !== '' ? JC_PAY_TYPES[$payment_type] : 'All payments',
                                               $payment_status ?: 'All statuses', $payment_method ?: 'All methods',
                                               $periodLabel, $search !== '' ? 'Search "' . $search . '"' : '']));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="jc-payments-branch' . $branch_id . '-' . ($date_from ?: 'any') . '_' . ($date_to ?: 'any') . '.csv"');
    header('Cache-Control: no-store');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows ₱ and — correctly
    foreach ([['JC Fitness — Payments'], ['Filters', $filterLine],
              ['Records', count($rows), 'Total amount', round(array_sum(array_column($rows, 'amount')), 2)],
              ['Generated', date('Y-m-d H:i')], [],
              ['Receipt #', 'Payment date', 'Type', 'Member / payer', 'Member code', 'Email', 'Plan / booking', 'Method', 'Reference #', 'Amount',
               'One-time fees', 'Adjustment', 'Adjustment reason', 'Adjusted by', 'Status', 'Verified by', 'Verified at', 'Notes'],
             ] as $line) fputcsv($fh, array_map($cell, $line));
    foreach ($rows as $r) {
        $cat = $r['payment_category'] ?? 'Membership';
        fputcsv($fh, array_map($cell, [
            $r['receipt_number'], $r['payment_date'], ['Rental' => 'Venue rental', 'PT Package' => 'PT package', 'Other' => 'Other sale'][$cat] ?? 'Membership',
            $r['member_name'], $r['member_code'] ?? '', $r['member_email'] ?? '',
            $payFor($r),
            $r['payment_method'], $r['reference_number'] ?? '', round((float)$r['amount'], 2),
            round((float)($r['fee_amount'] ?? 0), 2), round((float)($r['adjustment_amount'] ?? 0), 2), $r['adjustment_reason'] ?? '', $r['adjusted_by_name'] ?? '',
            $r['payment_status'],
            $r['payment_status'] === 'Completed' ? ($r['verified_by_name'] ?? '') : '', $r['payment_status'] === 'Completed' ? ($r['verified_at'] ?? '') : '', $r['notes'] ?? '',
        ]));
    }
    fclose($fh);
    exit;
}

// ── EXCEL EXPORT — the "Report sheet + lists" workbook (includes/jc_report_xlsx.php) for the view on
// screen: a Summary (collected · payments · waiting · discounts, then by method / type / status and the
// discounts given, each table with its chart) + every payment under the same filters and sort ──
if (($_GET['export'] ?? '') === 'xlsx') {
    require_once '../includes/jc_report_xlsx.php';
    $rows = $run($listSql, $binds)->resultSet();
    $dec  = fn($v) => html_entity_decode((string)($v ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $TYPE = ['Rental' => 'Venue rental', 'PT Package' => 'PT package', 'Other' => 'Other sale'];
    $typeOf = fn($r) => $TYPE[$r['payment_category'] ?? 'Membership'] ?? 'Membership';
    $filterLine = implode(' · ', array_filter([$dec(getBranchName($branch_id)), $payment_type !== '' ? JC_PAY_TYPES[$payment_type] : '', $payment_status, $payment_method,
                                               $periodLabel, $search !== '' ? 'Search "' . $search . '"' : '']));
    $R = new JcReportXlsx('Payments', $filterLine, ['by' => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))]);
    $C = JcReportXlsx::C; $ser = [JcReportXlsx::class, 'ser']; $cat = [JcReportXlsx::class, 'cat'];
    $frac = fn($a, $b) => $b > 0 ? $a / $b : null;
    $peso = fn($v) => '₱' . number_format((float)$v, 2);
    $small = fn(array $values) => array_keys(array_filter(array_values($values), fn($v) => array_sum($values) > 0 && $v / array_sum($values) < 0.04));
    $done = array_values(array_filter($rows, fn($r) => $r['payment_status'] === 'Completed'));
    $revenue = (float)array_sum(array_column($done, 'amount'));
    $wait = array_values(array_filter($rows, fn($r) => $r['payment_status'] === 'Pending'));
    $discRows = array_values(array_filter($rows, fn($r) => (float)($r['adjustment_amount'] ?? 0) < 0));
    $discTotal = -(float)array_sum(array_map(fn($r) => (float)$r['adjustment_amount'], $discRows));
    $R->summary([
        ['label' => 'Collected', 'value' => $revenue, 'fmt' => 'money0', 'note' => 'Completed payments in this view', 'tone' => 'success'],
        ['label' => 'Completed payments', 'value' => count($done), 'fmt' => 'int', 'note' => number_format(count($rows)) . ' payments in this view, any status', 'tone' => 'info'],
        ['label' => 'Waiting', 'value' => (float)array_sum(array_column($wait, 'amount')), 'fmt' => 'money0', 'note' => number_format(count($wait)) . ' not verified yet', 'tone' => $wait ? 'warning' : 'neutral'],
        ['label' => 'Discounts given', 'value' => $discTotal, 'fmt' => 'money0', 'note' => 'On ' . number_format(count($discRows)) . ' payment' . (count($discRows) === 1 ? '' : 's'), 'tone' => 'neutral'],
    ]);
    $sum = function (array $list, callable $key) { $out = []; foreach ($list as $r) { $k = $key($r); $out[$k] = $out[$k] ?? ['n' => 0, 'amt' => 0.0]; $out[$k]['n']++; $out[$k]['amt'] += (float)$r['amount']; } return $out; };
    $share = ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['brand'], 'barMax' => 1, 'total' => $revenue > 0 ? 1 : null];
    $byMethod = $sum($done, fn($r) => $r['payment_method'] ?: 'Unknown');
    uasort($byMethod, fn($a, $b) => $b['amt'] <=> $a['amt']);
    $R->section('By payment method', 'Completed payments in this view.',
        [['label' => 'Method', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'], $share],
        array_map(fn($k, $v) => [$k, $v['n'], $v['amt'], $frac($v['amt'], $revenue)], array_keys($byMethod), $byMethod),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 2, ['hideSmall' => $small(array_column($byMethod, 'amt'))])]],
        ['empty' => 'No completed payments in this view']);
    $byType = $sum($done, $typeOf);
    uasort($byType, fn($a, $b) => $b['amt'] <=> $a['amt']);
    $R->section('By type', 'Memberships, PT packages and venue rentals — completed payments in this view.',
        [['label' => 'Type', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'], $share],
        array_map(fn($k, $v) => [$k, $v['n'], $v['amt'], $frac($v['amt'], $revenue)], array_keys($byType), $byType),
        fn($sh, $t) => ['type' => 'bar', 'cat' => $cat($sh, $t), 'valFmt' => JcReportXlsx::MONEY_AXIS, 'series' => [$ser($sh, $t, 2, ['labels' => 1, 'labelFmt' => JcReportXlsx::MONEY_LABEL, 'color' => $C['info']])]],
        ['empty' => 'No completed payments in this view']);
    $byStatus = $sum($rows, fn($r) => $r['payment_status'] ?: 'Unknown');
    $order = array_flip(['Completed', 'Pending', 'Failed', 'Refunded']);
    uksort($byStatus, fn($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));
    $statusColor = ['Completed' => $C['success'], 'Pending' => $C['warning'], 'Failed' => $C['brand'], 'Refunded' => $C['faint']];
    $R->section('By status', 'Every payment in this view, any status. Only Completed payments are money collected. Share = of the payments.',
        [['label' => 'Status', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'], ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum'],
         ['label' => 'Share', 'fmt' => 'pct', 'bar' => $C['info'], 'barMax' => 1, 'total' => $rows ? 1 : null]],
        array_map(fn($k, $v) => [$k, $v['n'], $v['amt'], $frac($v['n'], count($rows))], array_keys($byStatus), $byStatus),
        fn($sh, $t) => ['type' => 'doughnut', 'cat' => $cat($sh, $t), 'series' => [$ser($sh, $t, 1, ['pointColors' => array_map(fn($s) => $statusColor[$s] ?? $C['muted'], array_keys($byStatus)),
                                                                                                    'hideSmall' => $small(array_column($byStatus, 'n'))])]],
        ['empty' => 'No payments in this view']);
    if (jcAdjustmentsReady()) {
        $groups = [];
        foreach ($rows as $r) {
            $a = (float)($r['adjustment_amount'] ?? 0);
            if ($a == 0.0) continue;
            $k = $a > 0 ? 'Extra charges' : (trim($dec($r['adjustment_reason'])) ?: 'Discount');
            $groups[$k] = $groups[$k] ?? ['n' => 0, 'amt' => 0.0, 'plus' => $a > 0];
            $groups[$k]['n']++; $groups[$k]['amt'] += $a;
        }
        uasort($groups, fn($a, $b) => $a['plus'] <=> $b['plus'] ?: $a['amt'] <=> $b['amt']);
        $R->section('Discounts and extra charges', 'Payments in this view with a discount (−) or an extra charge (+). A listed discount reads "Name (%)".',
            [['label' => 'Discount or charge', 'total' => 'label'], ['label' => 'Payments', 'fmt' => 'int', 'total' => 'sum'],
             ['label' => 'Amount', 'fmt' => 'money0', 'total' => 'sum', 'color' => fn($row) => $row[2] < 0 ? '15803D' : 'B45309']],
            array_map(fn($k, $g) => [$k, $g['n'], round($g['amt'], 2)], array_keys($groups), $groups),
            null, ['empty' => 'No discounts or extra charges in this view']);
    }
    $R->listSheet('Payments', 'Payments', 'Every payment in this view, in the table\'s order — use the filter arrows in the header row. Price = before one-time fees and any discount / extra charge; Paid = what was paid.',
        [['label' => 'Date', 'fmt' => 'date', 'w' => 13], ['label' => 'Receipt #', 'w' => 20], ['label' => 'Type', 'w' => 13], ['label' => 'Member / payer', 'w' => 26],
         ['label' => 'Member code', 'w' => 16], ['label' => 'For', 'w' => 30], ['label' => 'Method', 'w' => 15], ['label' => 'Reference #', 'w' => 18],
         ['label' => 'Status', 'w' => 12, 'color' => fn($row) => ['Completed' => '15803D', 'Pending' => 'B45309', 'Failed' => 'B91C1C', 'Refunded' => '6B7280'][$row[8]] ?? null],
         ['label' => 'Price', 'fmt' => 'money', 'w' => 14], ['label' => 'One-time fees', 'fmt' => 'money', 'w' => 14], ['label' => 'Discount / extra', 'fmt' => 'money', 'w' => 15],
         ['label' => 'Reason', 'w' => 28], ['label' => 'Paid', 'fmt' => 'money', 'w' => 15, 'total' => 'sum'], ['label' => 'Verified by', 'w' => 20]],
        array_map(function ($r) use ($dec, $typeOf, $payFor) {
            $fee = (float)($r['fee_amount'] ?? 0); $adj = (float)($r['adjustment_amount'] ?? 0); $amt = (float)$r['amount'];
            return [substr((string)$r['payment_date'], 0, 10), $r['receipt_number'], $typeOf($r), $dec($r['member_name']), $r['member_code'] ?: '—', $dec($payFor($r)),
                    $r['payment_method'], $r['reference_number'] ?: '—', $r['payment_status'], round($amt - $fee - $adj, 2), $fee ?: null, $adj ?: null,
                    $adj ? $dec($r['adjustment_reason']) : null, $amt, $r['payment_status'] === 'Completed' ? ($r['verified_by_name'] ?: 'System') : null];
        }, $rows),
        ['empty' => 'No payments in this view', 'totalLabel' => 'Total']);
    $hl = [];
    if ($done) {
        $topM = array_key_first($byMethod);
        $hl[] = $peso($revenue) . ' collected from ' . number_format(count($done)) . ' completed payment' . (count($done) === 1 ? '' : 's') . '; ' . $topM . ' brought in the most (' . $peso($byMethod[$topM]['amt']) . ').';
    } else {
        $hl[] = 'No completed payments in this view.';
    }
    if ($wait) $hl[] = number_format(count($wait)) . ' payment' . (count($wait) === 1 ? ' is' : 's are') . ' still waiting for verification (' . $peso(array_sum(array_column($wait, 'amount'))) . ').';
    if ($discRows) $hl[] = $peso($discTotal) . ' in discounts on ' . number_format(count($discRows)) . ' payment' . (count($discRows) === 1 ? '' : 's') . '.';
    $R->notes($hl, ['This view = the Payments page\'s filters when the file was made: ' . $filterLine . '. A membership payment counts under the member\'s branch, a venue rental under where it was paid.',
                    'Collected = Completed payments only. Waiting = not verified yet (renewals and PT bought online — a new member\'s first payment is confirmed on Approve Members).',
                    'Sheets: Summary · Payments (' . number_format(count($rows)) . ' rows).']);
    $file = 'JC_Fitness_Payments_' . (preg_replace('/[^A-Za-z0-9]+/', '', $dec(getBranchName($branch_id))) ?: 'Branch') . '_' . ($date_from ?: 'start') . '_to_' . ($date_to ?: date('Y-m-d')) . '.xlsx';
    if (PHP_SAPI === 'cli' && ($savePath = getenv('PAY_XLSX_SAVE'))) { $R->saveAs($savePath); return; }
    $R->download($file);
    exit;
}

$total = (int)$run("SELECT COUNT(*) AS c $PAY_FROM WHERE 1=1 $where", $binds)->single()['c'];
jcTableClamp($tp, $total);
$payments = $run("$listSql LIMIT :lim OFFSET :off", $binds)
    ->bind(':lim', $tp['per_page'], PDO::PARAM_INT)->bind(':off', $tp['offset'], PDO::PARAM_INT)->resultSet() ?: [];

// ── STATS & CHARTS — follow method and dates. Status is what each figure measures and the
// search only narrows the table; the methods chart also ignores the method filter.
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

// "Pending verification" = what the BA verifies HERE (renewals); a new member's payment waits on
// Approve Members instead (JC_SIGNUP_PAYMENT_SQL) and is only counted in the tile's note.
[$w, $b] = $scope(['status', 'search', 'date']);
$pending_all = $run("SELECT COUNT(*) AS cnt, COALESCE(SUM(p.amount), 0) AS amt $PAY_FROM WHERE " . JC_TO_VERIFY_SQL . " $w", $b)->single();
$signup_pending = (int)$run("SELECT COUNT(*) AS c $PAY_FROM WHERE " . JC_SIGNUP_PAYMENT_SQL . " $w", $b)->single()['c'];

// Status pill counts: the table's scope without its status
[$w, $b] = $scope(['status']);
$statusCounts = array_column($run("SELECT p.payment_status AS s, COUNT(*) AS c $PAY_FROM WHERE 1=1 $w GROUP BY p.payment_status", $b)->resultSet(), 'c', 's');

// Revenue trend over the period: one bar per day up to two months, else one point per month
// (a month the period only partly covers is labelled with its dates). Open bounds take the
// first / last completed payment in scope.
[$w, $b] = $scope(['status', 'search']);
$span  = $run("SELECT MIN(p.payment_date) AS lo, MAX(p.payment_date) AS hi $PAY_FROM WHERE p.payment_status = 'Completed' $w", $b)->single();
$tFrom = $date_from !== '' ? $date_from : (string)($span['lo'] ?? '');
$tTo   = $date_to !== '' ? $date_to : max($today, (string)($span['hi'] ?? ''));
$trend = ['labels' => [], 'data' => [], 'daily' => true];
if ($tFrom !== '' && $tFrom <= $tTo) {
    $trend['daily'] = (new DateTime($tFrom))->diff(new DateTime($tTo))->days < 62;
    $bucket = $trend['daily'] ? 'p.payment_date' : "DATE_FORMAT(p.payment_date,'%Y-%m')";
    $sums   = array_column($run("SELECT $bucket AS k, SUM(p.amount) AS total $PAY_FROM WHERE p.payment_status = 'Completed' $w GROUP BY k", $b)->resultSet(), 'total', 'k');
    $cur    = new DateTime($trend['daily'] ? $tFrom : substr($tFrom, 0, 7) . '-01');
    $end    = new DateTime($trend['daily'] ? $tTo : substr($tTo, 0, 7) . '-01');
    for (; $cur <= $end; $cur->modify($trend['daily'] ? '+1 day' : '+1 month')) {
        if ($trend['daily']) {
            $label = $cur->format('M j');
        } else {
            [$ms, $me] = [$cur->format('Y-m-01'), $cur->format('Y-m-t')];
            $s = max($ms, $date_from);
            $e = max($s, min($me, $date_to !== '' ? $date_to : $today));
            $label = $s === $ms && $e === $me ? $cur->format('M Y') : date('M j', strtotime($s)) . ($s !== $e ? '–' . date('j', strtotime($e)) : '');
        }
        $trend['labels'][] = $label;
        $trend['data'][]   = round((float)($sums[$cur->format($trend['daily'] ? 'Y-m-d' : 'Y-m')] ?? 0), 2);
    }
}

// Methods doughnut: fixed slice order + colour per method (never by rank, so switching the period
// can't repaint a slice); a selected method keeps its colour and the rest go grey.
[$w, $b] = $scope(['status', 'search', 'method']);
$methodTotals = array_column($run("SELECT p.payment_method, SUM(p.amount) AS total $PAY_FROM WHERE p.payment_status = 'Completed' $w GROUP BY p.payment_method", $b)->resultSet(), 'total', 'payment_method');
$methodNames  = array_combine($PAY_METHODS, $PAY_METHODS);
foreach (array_keys($methodTotals) as $mk) $methodNames[$mk] ??= $mk;
$SLOTS = ['brand', 'info', 'success', 'warning', 'accent', 'muted'];
$donut = ['labels' => [], 'data' => [], 'colors' => [], 'center' => $payment_method !== '' ? 'All methods' : 'Revenue'];
$i = 0;
foreach ($methodNames as $key => $name) {
    $slot = $SLOTS[min($i++, count($SLOTS) - 1)];
    $tot = round((float)($methodTotals[$key] ?? 0), 2);
    if ($tot <= 0) continue;
    $donut['labels'][] = $name; $donut['data'][] = $tot;
    $donut['colors'][] = $payment_method === '' || $payment_method === (string)$key ? $slot : 'faint';
}

// The current view as URL params (page left out: any filter change starts on page 1)
$keep    = fn($v) => $v !== '' && $v !== null;
$state   = array_filter(['range' => $range, 'type' => $payment_type, 'method' => $payment_method, 'status' => $payment_status,
                         'q' => $search, 'sort' => $tp['sort'], 'dir' => $tp['sort'] !== '' ? $tp['dir'] : '', 'per_page' => $tp['per_page'] !== 10 ? $tp['per_page'] : ''], $keep)
         + ($range === 'custom' ? array_filter(['date_from' => $date_from, 'date_to' => $date_to], $keep) : []);
$viewUrl = fn(array $over = []) => 'payments.php?' . http_build_query(array_filter(array_merge($state, $over), $keep));
$pendingHref = $viewUrl(['status' => 'Pending', 'range' => 'all', 'date_from' => null, 'date_to' => null, 'q' => null]);
$exportUrl   = 'payments.php?' . http_build_query(array_filter(['export' => 'xlsx', 'type' => $payment_type, 'status' => $payment_status, 'method' => $payment_method,
                                                                'q' => $search, 'sort' => $tp['sort'], 'dir' => $tp['dir']], $keep)
                                                  + ['range' => 'custom', 'date_from' => $date_from, 'date_to' => $date_to]);

// Top bar: period pills (+ custom From/To) · method — they scope the whole page
$navOpt = fn(string $url, string $label, bool $on) => '<option value="' . jcE($url) . '"' . ($on ? ' selected' : '') . '>' . jcE($label) . '</option>';
$methodSel = '<label class="jc-sr-only" for="baPayMethod">Payment method</label><select id="baPayMethod" class="jc-select" data-jc-nav-select>'
           . $navOpt($viewUrl(['method' => null]), 'All methods', $payment_method === '');
foreach ($PAY_METHODS as $method) $methodSel .= $navOpt($viewUrl(['method' => $method]), $method, $method === $payment_method);
$methodSel .= '</select>';
// Type: memberships / venue rentals (includes/rental_payments.php)
$typeSel = '';
if (jcRentalReady()) {
    $typeSel = '<label class="jc-sr-only" for="baPayType">Payment type</label><select id="baPayType" class="jc-select" data-jc-nav-select>'
             . $navOpt($viewUrl(['type' => null]), 'All payments', $payment_type === '');
    foreach (JC_PAY_TYPES as $k => $label) $typeSel .= $navOpt($viewUrl(['type' => $k]), $label, $k === $payment_type);
    $typeSel .= '</select>';
}
$filterBar = '<div class="jc-toolbar-row" data-jc-part="filters">'
    . jcPeriodPills(array_map(fn($r) => $r[0], $PAY_RANGES) + ['custom' => 'Custom'], $range,
                    fn($k) => $viewUrl(['range' => $k, 'date_from' => null, 'date_to' => null]),
                    ['from' => $date_from, 'to' => $date_to, 'param_from' => 'date_from', 'param_to' => 'date_to', 'action' => 'payments.php',
                     'hidden' => ['range' => 'custom'] + array_diff_key($state, ['range' => 1, 'date_from' => 1, 'date_to' => 1])])
    . '<div class="jc-toolbar-group">' . $typeSel . $methodSel . '</div></div>';

// Table toolbar: status pills (with counts in the current scope) — they only narrow the table
$pills = '<nav class="jc-pills" aria-label="Status" data-jc-part="status">';
foreach (['' => 'All', 'Pending' => 'Pending', 'Completed' => 'Completed', 'Failed' => 'Failed'] as $k => $label) {
    $n = $k === '' ? array_sum($statusCounts) : (int)($statusCounts[$k] ?? 0);
    $pills .= '<a class="jc-pill" href="' . jcE($viewUrl(['status' => $k === '' ? null : $k])) . '" data-jc-nav aria-pressed="' . ($payment_status === $k ? 'true' : 'false') . '">'
            . $label . ' <span class="jc-tabbar-count">' . number_format($n) . '</span></a>';
}
$pills .= '</nav>';
$isFiltered = $search !== '' || $payment_status !== '' || $payment_method !== '' || $payment_type !== '';
$branchName = getBranchName($branch_id);
$dx = fn($s) => html_entity_decode((string)($s ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
?>
<div class="jc-page" data-jc-live="ba-payments" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Payments</h2>
            <p class="jc-page-sub" data-jc-part="sub">Verify renewals and PT packages · sell PT packages · record venue rental payments · <?= jcE(implode(' · ', array_filter([$branchName, $payment_type !== '' ? JC_PAY_TYPES[$payment_type] : '', $payment_method, $periodLabel]))) ?></p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" data-jc-part="export" href="<?= jcE($exportUrl) ?>" title="Download this view as an Excel workbook — a summary with charts, and every payment below (same filters and sort)"><i class="fa-solid fa-file-excel" aria-hidden="true"></i>Export to Excel</a>
            <?php if (jcRentalReady()): ?>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="jcRentalPayOpen({ onDone: reloadPayments })"><i class="fa-solid fa-building" aria-hidden="true"></i>Record rental payment</button>
            <?php endif; ?>
            <?php if (jcPtReady()): ?>
            <button type="button" class="jc-btn jc-btn--primary" onclick="jcPtSaleOpen({ onDone: reloadPayments })"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>Sell PT package</button>
            <?php endif; ?>
        </div>
    </div>

    <?= $filterBar ?>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-peso-sign', 'label' => 'Revenue', 'value' => jcE(jcMoney($total_revenue)), 'variant' => 'success',
                    'sub' => 'Completed · ' . $periodLabel . ($rental_revenue > 0 ? ' · ' . jcMoney($rental_revenue) . ' venue rentals' : '')]) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Pending verification', 'value' => number_format((int)$pending_all['cnt']), 'variant' => (int)$pending_all['cnt'] > 0 ? 'warning' : 'neutral',
                    'sub' => 'Renewals · ' . jcMoney($pending_all['amt']) . ($signup_pending > 0 ? ' · +' . $signup_pending . ' sign-up' . ($signup_pending > 1 ? 's' : '') . ' on Approve Members' : ' · all dates'),
                    'href' => $pendingHref, 'attrs' => 'data-jc-nav']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Completion rate', 'value' => $rate . '%', 'variant' => 'info', 'sub' => number_format($completed_cnt) . ' of ' . number_format($total_all) . ' completed']) ?>
        <?= jcStat(['icon' => 'fa-credit-card', 'label' => 'Average payment', 'value' => jcE(jcMoney($avg)), 'variant' => 'neutral', 'sub' => 'Per completed payment']) ?>
    </div>

    <div class="jc-grid-2">
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Payment methods</h3><p class="jc-card-sub" data-jc-part="methods-sub">Completed · <?= jcE($periodLabel) ?><?= $payment_method !== '' ? ' · all methods' : '' ?></p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="baPayMethodsChart" role="img" aria-label="Completed revenue by payment method"></canvas></div></div>
        </section>
        <section class="jc-card">
            <div class="jc-card-header"><div class="jc-card-heading"><h3 class="jc-card-title">Revenue trend</h3><p class="jc-card-sub" data-jc-part="trend-sub">Completed · <?= $trend['daily'] ? 'by day' : 'by month' ?> · <?= jcE($periodLabel) ?></p></div></div>
            <div class="jc-chart-body"><div class="jc-chart-box"><canvas id="baPayTrendChart" role="img" aria-label="Completed revenue over the selected period"></canvas></div></div>
        </section>
    </div>
    <div hidden data-jc-part="chart-data" data-json="<?= jcE(json_encode(['methods' => $donut, 'trend' => $trend])) ?>"></div>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Transactions', 'count' => $total, 'noun' => 'payment', 'server' => true, 'q' => $search,
                            'placeholder' => 'Search payments…', 'filters' => $pills,
                            'keep' => ['range', 'date_from', 'date_to', 'type', 'method', 'status', 'filter']]) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 960px">
                <thead data-jc-part="thead"><tr>
                    <?= jcSortTh('Member', 'member', $tp, '', 'style="width:100%"') ?>
                    <th style="width:96%">Payment</th>
                    <th data-priority="mid" style="width:74%">Method</th>
                    <?= jcSortTh('Amount', 'amount', $tp, 'jc-num', 'style="width:120px"') ?>
                    <?= jcSortTh('Date', 'date', $tp, 'jc-col-date') ?>
                    <?= jcSortTh('Status', 'status', $tp, 'jc-col-status') ?>
                    <th class="jc-col-actions jc-col-actions--3"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="rows">
                <?php if (!$payments):
                    // Clear filters keeps the period; with nothing else set, offer all time instead
                    if ($isFiltered)          echo jcEmptyRow(7, 'No payments found', 'Try a different search or filter.', 'fa-credit-card',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['type' => null, 'method' => null, 'status' => null, 'q' => null])) . '" data-jc-nav>Clear filters</a>');
                    elseif ($range !== 'all') echo jcEmptyRow(7, 'No payments in this period', $periodLabel, 'fa-credit-card',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE($viewUrl(['range' => 'all', 'date_from' => null, 'date_to' => null])) . '" data-jc-nav>Show all time</a>');
                    else                      echo jcEmptyRow(7, 'No payments yet', 'Branch payments appear here.', 'fa-credit-card');
                else: foreach ($payments as $p):
                    $isRental  = ($p['payment_category'] ?? '') === 'Rental';
                    $isPt      = ($p['payment_category'] ?? '') === 'PT Package';
                    // the plan ("· 5 months" when the member chose the length) or "PT package · 12 sessions · Coach"
                    if (!$isRental) $p['plan_name'] = $isPt || $p['plan_name'] !== null ? $payFor($p) : null;
                    // A new member's membership payment is confirmed by approving them (Approve Members) — here it
                    // only links there; verify / reject are for renewals and PT packages.
                    $isSignup  = $p['payment_status'] === 'Pending' && !$isRental && !$isPt && ($p['member_status'] ?? '') === 'Pending';
                    $isPending = $p['payment_status'] === 'Pending' && !$isRental && !$isSignup;
                    // served through ../payment_proof.php (role + branch checked), never a direct file URL
                    $proofPath = $p['proof_of_payment'] ? '../payment_proof.php?payment_id=' . (int)$p['payment_id'] : null;
                    $isImg     = $proofPath && in_array(strtolower(pathinfo($p['proof_of_payment'], PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
                    $name      = $dx($p['member_name']);
                    $rentalFor = $isRental ? $dx($p['rental_title'] ?? '') : '';
                    $viewData  = ['receipt_number' => $p['receipt_number'], 'payment_status' => $p['payment_status'], 'member_name' => $name, 'member_email' => $p['member_email'],
                                  'branch_name' => $branchName, 'plan_name' => $p['plan_name'], 'amount' => (float)$p['amount'], 'payment_date' => $p['payment_date'],
                                  'payment_method' => $p['payment_method'], 'reference_number' => $p['reference_number'], 'notes' => $dx($p['notes']),
                                  'verified_by_name' => $p['payment_status'] === 'Completed' ? ($p['verified_by_name'] ?: 'System') : '', 'verified_at' => $p['verified_at'],
                                  'proof_url' => $proofPath, 'payment_category' => $p['payment_category'] ?? 'Membership', 'rental_title' => $rentalFor,
                                  'rental_type' => $dx($p['rental_type'] ?? ''), 'rental_date' => $p['rental_date'] ?? null, 'rental_start' => $p['rental_start'] ?? null, 'rental_end' => $p['rental_end'] ?? null,
                                  // a PT package: its trainer and sessions (includes/pt_packages.php jcPtPayCols)
                                  'pt_trainer' => $isPt ? $dx($p['pt_trainer_name'] ?? '') : '', 'pt_sessions' => $isPt ? (int)($p['pt_sessions'] ?? 0) : 0,
                                  'pt_used' => $isPt ? (int)($p['pt_used'] ?? 0) : 0, 'pt_status' => $isPt ? ($p['pt_status'] ?? '') : ''];
                    // One-time fees + discount / extra charge on the payment (the amount is what was paid)
                    $fee    = (float)($p['fee_amount'] ?? 0);
                    $adjAmt = (float)($p['adjustment_amount'] ?? 0);
                    $adjTxt = $adjAmt < 0 ? '−' . jcMoney(-$adjAmt) . ' discount' : ($adjAmt > 0 ? '+' . jcMoney($adjAmt) . ' extra charge' : '');
                    if ($adjTxt !== '') {   // the shared view dialog shows notes, so the adjustment goes first there
                        $viewData['notes'] = trim('Adjustment: ' . $adjTxt . ($p['adjustment_reason'] ? ' (' . $dx($p['adjustment_reason']) . ')' : '')
                                           . (!empty($p['adjusted_by_name']) ? ' by ' . $p['adjusted_by_name'] : '') . "\n" . $viewData['notes']);
                    }
                    $payData   = ['id' => (int)$p['payment_id'], 'name' => $name, 'method' => $p['payment_method'], 'amount' => (float)$p['amount'], 'reference' => $p['reference_number'],
                                  'proof' => $proofPath, 'proofImg' => $isImg, 'receipt' => $p['receipt_number'], 'plan' => $p['plan_name'], 'pt' => $isPt];
                    if ($isPending) {   // what the verify dialog checks the amount against: the price parts, before the adjustment
                        $exp = jcPaymentExpected(['adjustment_amount' => 0] + $p, $p['plan_id'] ?? null);
                        $lines = [['label' => $isPt ? jcPtLabel($p['pt_package_name'] ?? null, isset($p['pt_sessions']) ? (int)$p['pt_sessions'] : null)
                                                    : ($p['plan_name'] ?? 'Membership'),
                                   'sub' => $isPt ? (!empty($p['pt_trainer_name']) ? 'with ' . $dx($p['pt_trainer_name']) : '') : ($exp['base'] !== null && ($p['list_price'] ?? null) === null ? 'Today\'s price' : ''),
                                   'amount' => $exp['base']]];
                        if ($exp['fee'] > 0) $lines[] = ['label' => 'One-time fees', 'sub' => 'Joining fee, access card', 'amount' => $exp['fee'], 'fee' => true];
                        $payData += ['lines' => $lines, 'adj' => $adjAmt, 'adjReason' => $dx($p['adjustment_reason'] ?? ''), 'discountId' => (int)($p['discount_id'] ?? 0),
                                     'capPct' => jcMaxBaDiscountPct()];
                    }
                ?>
                    <tr>
                        <td><div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($name) ?></div><div class="jc-cell-sub"><?= $isRental ? '<span class="pay-rental-tag"><i class="fa-solid fa-building" aria-hidden="true"></i>Venue client</span>' : jcE($p['member_code']) ?></div></div></td>
                        <td><div class="jc-cell-text"><div class="jc-truncate"><?php if ($isPt): ?><span class="pay-pt-tag"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>PT</span> <?php endif; ?><?= $isRental ? 'Venue rental · ' . jcE($rentalFor !== '' ? $rentalFor : 'booking') : jcE($p['plan_name'] ?? 'Other payment') ?></div><div class="jc-cell-sub"><?= jcE($p['receipt_number']) ?><?= $isRental && !empty($p['rental_date']) ? ' · for ' . jcE(jcDate($p['rental_date'])) : '' ?></div></div></td>
                        <td data-priority="mid"><div class="jc-cell-text"><div><?= jcE($p['payment_method']) ?></div><div class="jc-cell-sub"><?= !empty($p['reference_number']) ? 'Ref ' . jcE($p['reference_number']) : ($proofPath ? 'Proof attached' : 'No reference') ?></div></div></td>
                        <td class="jc-num"><div class="jc-cell-text"><div><?= jcE(jcMoney($p['amount'])) ?></div><?php if ($adjTxt !== ''): ?><div class="jc-cell-sub" title="<?= jcE($dx($p['adjustment_reason'] ?? '')) ?>"><?= jcE($adjTxt) ?></div><?php elseif ($fee > 0): ?><div class="jc-cell-sub">incl. <?= jcE(jcMoney($fee)) ?> fees</div><?php endif; ?></div></td>
                        <td><?= jcE(jcDate($p['payment_date'])) ?></td>
                        <td><div class="jc-cell-text"><div><?= jcStatusBadge($p['payment_status']) ?></div><?php if ($p['payment_status'] === 'Completed' && $p['verified_by_name']): ?><div class="jc-cell-sub">by <?= jcE($p['verified_by_name']) ?></div><?php elseif ($isSignup): ?><div class="jc-cell-sub" title="Confirmed when the member is approved on Approve Members">New sign-up</div><?php endif; ?></div></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View payment', "onclick='jcRenderPaymentView(" . json_encode($viewData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ")'") ?>
                            <?php if ($isSignup): ?>
                            <?= jcIconBtn('fa-user-check', 'Review application','onclick="confirmApproveMember(' . (int)$p['member_id'] . ')"') ?>
                            <?php elseif ($isPending): ?>
                            <?= jcIconBtn('fa-circle-check', 'Verify payment', 'onclick="verifyPayment(this)" data-pay="' . jcE(json_encode($payData)) . '"') ?>
                            <?= jcIconBtn('fa-circle-xmark', 'Reject payment', 'onclick="rejectPayment(' . (int)$p['payment_id'] . ', ' . jcE(json_encode($name)) . ')"') ?>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($total, $tp, 'data-jc-part="footer"') ?>
    </section>
</div>

<style>
.pay-pt-tag { display: inline-flex; align-items: center; gap: 4px; padding: 1px 7px; border-radius: var(--jc-radius-pill);
              background: var(--jc-brand-tint); color: var(--jc-brand-text); font-size: 11px; font-weight: 700; vertical-align: 1px; }
.pay-pt-tag i { font-size: 10px; }
</style>
<?= jcAdjustAssets() ?>
<!-- ═══ VERIFY ═══ -->
<div class="modal fade" id="payVerifyModal" tabindex="-1" aria-hidden="true" aria-labelledby="payVerifyTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="payVerifyTitle">Verify payment</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body jc-stack">
                <p class="jc-detail-note"><strong id="vm_name"></strong> <span class="jc-text-muted" id="vm_receipt"></span></p>
                <dl class="jc-detail-grid">
                    <div class="jc-detail-field"><dt class="jc-detail-label" id="vm_plan_label">Plan</dt><dd class="jc-detail-value" id="vm_plan">—</dd></div>
                    <div class="jc-detail-field"><dt class="jc-detail-label">Amount paid</dt><dd class="jc-detail-value" id="vm_amount">—</dd></div>
                    <div class="jc-detail-field"><dt class="jc-detail-label">Method</dt><dd class="jc-detail-value" id="vm_method">—</dd></div>
                    <div class="jc-detail-field"><dt class="jc-detail-label">Reference</dt><dd class="jc-detail-value" id="vm_ref">—</dd></div>
                    <div class="jc-detail-field jc-detail-field--full"><dt class="jc-detail-label">Proof of payment</dt><dd class="jc-detail-value jc-detail-value--wrap" id="vm_proof">—</dd></div>
                </dl>
                <?php /* Discount / extra charge (includes/ui_adjust.php): the breakdown shows the price, the fees, the
                         adjustment and the total due against what was paid, and updates as the BA types */ ?>
                <?= jcAdjustFields('vmAdj') ?>
                <label class="jc-check"><input type="checkbox" id="vm_confirmed" class="form-check-input">
                    <span><strong>I checked this payment in the GCash/bank account.</strong><br><span class="jc-help">Verifying activates / extends the membership.</span></span></label>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="verifyConfirmBtn"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Verify payment</button>
            </div>
        </div>
    </div>
</div>

<!-- ═══ REJECT ═══ -->
<div class="modal fade" id="payRejectModal" tabindex="-1" aria-hidden="true" aria-labelledby="payRejectTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="payRejectTitle">Reject payment</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body jc-stack">
                <p class="jc-detail-note" id="rejectModalDesc"></p>
                <div class="jc-form-group">
                    <label class="jc-label" for="rejectReasonInput">Reason <span class="jc-help">(optional — sent to the member)</span></label>
                    <input type="text" id="rejectReasonInput" class="jc-input" placeholder="e.g. Invalid reference, wrong amount…">
                </div>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--danger" id="rejectConfirmBtn">Reject payment</button>
            </div>
        </div>
    </div>
</div>

<?php if (jcRentalReady()) include __DIR__ . '/../includes/ui_modals/rental_payment.php'; ?>
<?php if (jcPtReady()) include __DIR__ . '/../includes/ui_modals/pt_sale.php'; ?>

<script>
(function () {
if (window._pageInit_payments) return;
window._pageInit_payments = true;

var root = document.querySelector('[data-jc-live="ba-payments"]');
function modal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
// Old name kept for any caller; messages are toasts now
function payAlert(msg, type) { jcToast(msg, type === 'success' ? 'success' : 'error'); }
// After a verify / reject: the same filtered view, refreshed in place
function reloadPayments() {
    if (window.jcLiveRefresh && jcLiveRefresh('ba-payments')) return;
    if (typeof loadContent === 'function') loadContent('payments.php', 'Payments'); else location.reload();
}
function post(fd) {
    return fetch('payments.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { if (r.redirected) { if (window.jcSessionExpired) jcSessionExpired(r.url); throw new Error('expired'); } return r.json(); });
}

// ── Charts: read the data part, so they redraw from it after every live change ──
function draw() {
    var el = root && root.querySelector('[data-jc-part="chart-data"]'); if (!el || typeof window.jcChart !== 'function') return;
    var D = JSON.parse(el.getAttribute('data-json'));
    jcChart('baPayMethodsChart', { type: 'doughnut', labels: D.methods.labels, series: [{ label: 'Revenue', data: D.methods.data, colors: D.methods.colors }],
        format: 'money', centerLabel: D.methods.center, emptyText: 'No completed payments in this period' });
    jcChart('baPayTrendChart', { type: D.trend.daily ? 'bar' : 'line', labels: D.trend.labels, series: [{ label: 'Revenue', data: D.trend.data }],
        format: 'money', emptyText: 'No completed payments in this period' });
}
if (root) root.addEventListener('jc:live', draw);
draw();

// ── Verify (renewals — a new member's payment is confirmed on Approve Members) ──
// Shows plan, amount, method, reference and the proof (image inline); the "I checked this
// payment" tick is required (the server re-checks it and the full payment rule).
function verifyPayment(btn) {
    var p = JSON.parse(btn.dataset.pay);
    var txt = function (id, v) { document.getElementById(id).textContent = v || '—'; };
    txt('vm_name', p.name); txt('vm_method', p.method); txt('vm_ref', p.reference); txt('vm_plan', p.plan);
    document.getElementById('vm_plan_label').textContent = p.pt ? 'PT package' : 'Plan';
    document.getElementById('vm_receipt').textContent = p.receipt ? '· ' + p.receipt : '';
    txt('vm_amount', jcFormat.money(p.amount));
    var proof = document.getElementById('vm_proof');
    proof.textContent = '—';
    if (p.proof) {
        proof.textContent = '';
        var a = document.createElement('a'); a.href = p.proof; a.target = '_blank'; a.rel = 'noopener';
        if (p.proofImg) { var img = document.createElement('img'); img.src = p.proof; img.alt = 'Proof of payment'; img.className = 'jc-preview-img'; a.appendChild(img); }
        else a.textContent = 'Open proof (PDF)';
        proof.appendChild(a);
    }
    document.getElementById('vm_confirmed').checked = false;

    // Discount / extra charge (includes/ui_adjust.php): the amount paid must equal the price (+ fees)
    // with the discount taken off or the extra charge added — the breakdown re-checks as the BA types
    var ok = document.getElementById('verifyConfirmBtn'), adjEl = document.getElementById('vmAdj');
    if (!window.jcAdjust) { jcToast('Please reload the page (Ctrl+F5) to verify payments.', 'error'); return; }
    if (window.jcAdjust.v < 3) { jcToast('Please reload the page (Ctrl+F5) to verify payments.', 'error'); return; }
    var adj = jcAdjust.bind(adjEl, {
        lines: p.lines || [], paid: p.amount, capPct: p.capPct, for: p.pt ? 'pt' : 'membership',
        value: p.adj, reason: p.adjReason, discountId: p.discountId,
        noPriceText: p.pt ? 'This PT package\'s price can\'t be found. Reject the payment and sell the package again.'
                          : 'This plan is no longer sold, so the amount can\'t be checked. Ask the Project Manager to put the plan back on sale, or reject the payment.',
        onChange: function (s) { ok.disabled = !(s.matches && !s.error); }
    });

    ok.onclick = function () {
        var s = adj.get();
        if (s.error) { jcToast(s.error, 'error'); adj.focus(); return; }
        if (s.needsReason) { jcToast('Enter the reason for the ' + (s.kind === 'discount' ? 'discount' : 'extra charge') + '.', 'error'); adj.focus(); return; }
        if (!document.getElementById('vm_confirmed').checked) { jcToast('Tick "I checked this payment in the GCash/bank account" first.', 'error'); return; }
        var fd = new FormData();
        fd.append('action', 'verify');
        fd.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
        fd.append('payment_id', p.id);
        fd.append('payment_confirmed', '1');
        adj.append(fd);   // adjustment_amount / _reason + discount_id / discount_percent
        jcBtnLoading(ok, true);
        post(fd).then(function (d) {
            jcBtnLoading(ok, false);
            if (!d.success) { jcAlert({ title: 'Not verified', text: d.message || 'Error.', variant: 'warning' }); return; }
            var el = document.getElementById('payVerifyModal'); el._jcSubmitted = true;
            modal('payVerifyModal').hide();
            jcToast(d.message || 'Verified.', 'success');
            reloadPayments();
        }).catch(function () { jcBtnLoading(ok, false); jcToast('Request failed.', 'error'); });
    };
    modal('payVerifyModal').show();
}

// ── Reject ─────────────────────────────────────────────────────────
function rejectPayment(id, name) {
    document.getElementById('rejectModalDesc').textContent = 'Rejecting the payment from ' + name + '.';
    document.getElementById('rejectReasonInput').value = '';
    var btn = document.getElementById('rejectConfirmBtn');
    btn.onclick = function () {
        var fd = new FormData();
        fd.append('action', 'reject');
        fd.append('csrf_token', <?php echo json_encode(csrf_token()); ?>);
        fd.append('payment_id', id);
        fd.append('reason', document.getElementById('rejectReasonInput').value.trim());
        jcBtnLoading(btn, true);
        post(fd).then(function (d) {
            jcBtnLoading(btn, false);
            if (!d.success) { jcAlert({ title: 'Not rejected', text: d.message || 'Error.', variant: 'warning' }); return; }
            var el = document.getElementById('payRejectModal'); el._jcSubmitted = true;
            modal('payRejectModal').hide();
            jcToast(d.message || 'Rejected.', 'success');
            reloadPayments();
        }).catch(function () { jcBtnLoading(btn, false); jcToast('Request failed.', 'error'); });
    };
    modal('payRejectModal').show();
}

// Expose to global scope for inline onclick= handlers in HTML
window.payAlert       = payAlert;
window.reloadPayments = reloadPayments;
window.verifyPayment  = verifyPayment;
window.rejectPayment  = rejectPayment;
window.closeVerifyModal = function () { modal('payVerifyModal').hide(); };
window.closeRejectModal = function () { modal('payRejectModal').hide(); };
})();
</script>
