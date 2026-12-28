<?php
// ============================================
// BRAND AMBASSADOR - SESSIONS & SCHEDULE: AJAX ENDPOINTS
// Split out of sessions.php (which is now render-only) to fix a bug where
// this JSON API shared sessions.php's page-level Auth::requireRole() guard
// — that guard redirects (Location header) on an expired/logged-out
// session, which every fetch() on the calendar then tried to JSON-parse,
// failing with "Unexpected token '<'". Mirrors the pattern already used by
// api/notifications.php and brand_ambassador/approve_member_ajax.php: a
// plain session check that returns JSON either way.
// ============================================

header('Content-Type: application/json');

require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/SessionService.php';   // + session_alerts.php (time-off over booked sessions)
require_once '../includes/booking_rules.php';     // slot checks (venue + session) and rebooking
require_once '../includes/rental_payments.php';   // venue rental fee + payments

$session = Session::getInstance();
if (!$session->isLoggedIn() || $session->getUserRole() !== 'brand_ambassador') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
    exit;
}

// Every write carries the page's CSRF token (sessions.php post() sends it).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your session has expired or the request was not valid. Please reload the page and try again.']);
    exit;
}

$branch_id = (int)$session->getBranchId();
$admin_id  = (int)$session->getUserId();
$db        = Database::getInstance();

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function scFail(string $msg) { echo json_encode(['success' => false, 'message' => $msg]); exit; }
/** The signed-in BA's name, for notes ("Refunded … by Maria Santos"). */
function scActorName($db, int $uid): string {
    $u = $db->query("SELECT first_name, last_name FROM users WHERE user_id = :u")->bind(':u', $uid)->single();
    return $u ? trim(html_entity_decode($u['first_name'] . ' ' . $u['last_name'], ENT_QUOTES, 'UTF-8')) : '';
}

// A booked session's status (confirm / cancel / no-show / complete) is not a
// BA action: it stays between the trainer and the member (trainer Schedule
// Calendar + Record session). The BA calendar only views sessions — the old
// update_session_status action was removed.

// ── AJAX: Handle time-off request (approve/reject) ──
// Booked sessions inside the dates: check=1 lists them without changing
// anything (the approve dialog shows them). Approving over booked sessions
// needs confirm=1 plus resolve=keep (they stay booked; the trainer and the
// members are alerted and the trainer picks new times) or resolve=cancel
// (cancelled, each member told why) — includes/session_alerts.php.
if (isset($_POST['action']) && $_POST['action'] === 'handle_timeoff') {
    $id      = (int)($_POST['request_id'] ?? 0);
    $type    = $_POST['decision'] ?? ''; // 'approve' or 'reject'
    $status  = $type === 'approve' ? 'Approved' : 'Rejected';
    $confirm = ($_POST['confirm'] ?? '') === '1';
    $resolve = ($_POST['resolve'] ?? '') === 'cancel' ? 'cancel' : 'keep';
    if (!$id || !in_array($type, ['approve', 'reject'], true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid request.']); exit;
    }
    // Branch-scoped: previously this had no branch check at all, so a BA
    // who knew/guessed another branch's request_id could approve or reject
    // a trainer's time-off outside their own branch.
    $findRequest = function ($lock) use ($db, $id, $branch_id) {
        return $db->query("
            SELECT ttr.*, t.user_id AS trainer_user_id,
                   CONCAT(u.first_name,' ',u.last_name) AS trainer_name
            FROM   trainer_timeoff_requests ttr
            JOIN   trainers t ON ttr.trainer_id = t.trainer_id
            JOIN   users    u ON t.user_id      = u.user_id
            WHERE  ttr.request_id = :id AND t.branch_id = :bid AND ttr.status = 'Pending'" . ($lock ? ' FOR UPDATE' : '')
        )->bind(':id', $id)->bind(':bid', $branch_id)->single();
    };
    $bookedOut = function (array $booked) {
        return array_map(function ($b) { return ['label' => jcSessionWhen($b['date'], $b['start']), 'member' => $b['member']]; }, $booked);
    };
    $gone = 'Request not found, not in your branch, or already reviewed.';

    if (!empty($_POST['check'])) {
        $req = $findRequest(false);
        if (!$req) { echo json_encode(['success' => false, 'message' => $gone]); exit; }
        $booked = $status === 'Approved' ? jcSessionsBooked($db, (int)$req['trainer_id'], $req['start_date'], $req['end_date']) : [];
        echo json_encode(['success' => true, 'booked' => $bookedOut($booked)]);
        exit;
    }

    try {
        $db->beginTransaction();
        $req = $findRequest(true);
        if (!$req) {
            $db->rollback();
            echo json_encode(['success' => false, 'message' => $gone]);
            exit;
        }

        $booked = $status === 'Approved' ? jcSessionsBooked($db, (int)$req['trainer_id'], $req['start_date'], $req['end_date']) : [];
        if ($booked && !$confirm) {
            $db->rollback();
            $n = count($booked);
            echo json_encode(['success' => false, 'needs_confirm' => true, 'affected' => $bookedOut($booked),
                              'message' => $n . ' booked session' . ($n === 1 ? ' falls' : 's fall') . ' within these dates.']);
            exit;
        }

        $db->query("UPDATE trainer_timeoff_requests SET status = :s, reviewed_by = :by, reviewed_at = NOW() WHERE request_id = :id")
           ->bind(':s', $status)->bind(':by', $admin_id)->bind(':id', $id)->execute();

        $range = jcSessionDateRange($req['start_date'], $req['end_date']);
        $msg   = "Your time-off request for {$range} has been " . ($status === 'Approved' ? 'approved ✅' : 'rejected ❌') . '.';
        $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status)
                    VALUES (:uid,'In-App','Time-Off Request {$status}',:msg,'timeoff',:rid,'Pending')")
           ->bind(':uid', $req['trainer_user_id'])->bind(':msg', $msg)->bind(':rid', $id)->execute();

        $handled = $booked ? jcSessionResolveAffected($db, array_column($booked, 'session_id'), $resolve, "Your time off for {$range} was approved") : 0;

        logActivity('TIMEOFF_' . strtoupper($status), 'trainer_timeoff_requests', $id, ['status' => 'Pending'],
                    ['status' => $status, 'affected_sessions' => array_column($booked, 'session_id'), 'sessions' => $booked ? $resolve : null]);
        $db->commit();
        $s = $handled === 1 ? ' booked session' : ' booked sessions';
        echo json_encode(['success' => true, 'status' => $status, 'affected' => $handled,
            'message' => ($status === 'Approved' ? 'Time-off approved.' : 'Time-off rejected.')
                       . (!$handled ? '' : ($resolve === 'cancel' ? " {$handled}{$s} cancelled; the members were told why."
                                                                  : " {$handled}{$s} need" . ($handled === 1 ? 's' : '') . ' a new time; the trainer and members were alerted.'))]);
    } catch (Exception $e) {
        $db->rollback();
        error_log('handle_timeoff error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not process this request.']);
    }
    exit;
}

// ── AJAX: Create venue booking (+ rental fee, + the payment if paid now) ──
// The slot runs the same check as a rebook (includes/booking_rules.php
// jcVenueSlotError: 5 AM – midnight, not in the past, no overlap) under a
// branch lock, so two BAs can't take one slot. rental_fee '' = no charge; a
// fee needs the organizer / client who pays it.
// pay_now=1 records the payment with the booking — amount, payment_method,
// reference_number, payment_date, proof (file), payment_confirmed=1 — under
// the same rules as "Record rental payment" (includes/rental_payments.php:
// proof required for GCash / Bank Transfer). Anything wrong with the payment
// and neither is saved. Otherwise the payment is recorded later from the
// booking's details (rental_payments_ajax.php).
if (isset($_POST['action']) && $_POST['action'] === 'create_venue_booking') {
    $title     = trim($_POST['title'] ?? '');
    $type      = trim($_POST['booking_type'] ?? '');
    $date      = trim($_POST['booking_date'] ?? '');
    $start     = trim($_POST['start_time'] ?? '');
    $end       = trim($_POST['end_time'] ?? '');
    $notes     = trim($_POST['notes'] ?? '');
    $organizer = trim($_POST['organizer'] ?? '');
    $capacity  = (int)($_POST['capacity'] ?? 0);

    if (!$title || !$type || !$date || !$start || !$end) scFail('All required fields must be filled.');
    if (mb_strlen($title) > 150 || mb_strlen($organizer) > 150) scFail('Keep the event name and organizer under 150 characters.');
    [$fee, $feeErr] = jcRentalParseFee($_POST['rental_fee'] ?? '');
    if ($feeErr) scFail($feeErr);
    if ($fee !== null && $organizer === '') scFail('Enter the organizer / client who pays the rental fee.');
    if ($fee !== null && !jcRentalReady()) scFail('Rental fees need the database update (migrations/2026_10_rental_payments.sql).');

    $payNow = $fee !== null && ($_POST['pay_now'] ?? '') === '1';
    $proof  = null;
    if ($payNow) {
        $payMethod = (string)($_POST['payment_method'] ?? '');
        $payRef    = trim((string)($_POST['reference_number'] ?? ''));
        $payAmount = (string)($_POST['amount'] ?? '');
        $payDate   = trim((string)($_POST['payment_date'] ?? '')) ?: date('Y-m-d');
        if (($_POST['payment_confirmed'] ?? '') !== '1') scFail('Tick "I checked this payment" to record it.');
        if (mb_strlen($payRef) > 100) scFail('The reference number is too long.');
        // stored first so the rule check can see it; removed again if anything below fails
        if (isset($_FILES['proof']) && ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $stored = jcStorePaymentProof($_FILES['proof']);
            if (!$stored['success']) scFail($stored['message']);
            $proof = $stored['path'];
        }
    }
    $failPay = function (string $msg) use ($db, &$proof) {
        jcBookingRollback($db);
        if ($proof) jcDeletePaymentProof($proof);
        scFail($msg);
    };

    try {
        $db->beginTransaction();
        jcBookingLockBranch($db, $branch_id);
        if ($err = jcVenueSlotError($db, $branch_id, $date, $start, $end, 0, true)) $failPay($err);

        $withFee = jcRentalReady();   // rental_fee exists once the migration ran
        $q = $db->query("
            INSERT INTO venue_bookings
                (branch_id, title, booking_type, booking_date, start_time, end_time,
                 organizer, capacity" . ($withFee ? ', rental_fee' : '') . ", notes, status, created_by, created_at)
            VALUES
                (:bid, :title, :type, :date, :start, :end,
                 :organizer, :capacity" . ($withFee ? ', :fee' : '') . ", :notes, 'Scheduled', :by, NOW())
        ")->bind(':bid', $branch_id)
          ->bind(':title', $title)
          ->bind(':type', $type)
          ->bind(':date', $date)
          ->bind(':start', jcBookingTime($start))
          ->bind(':end', jcBookingTime($end))
          ->bind(':organizer', $organizer ?: null)
          ->bind(':capacity', $capacity > 0 ? $capacity : null)
          ->bind(':notes', $notes ?: null)
          ->bind(':by', $admin_id);
        if ($withFee) $q->bind(':fee', $fee);
        $q->execute();

        $booking_id = (int)$db->lastInsertId();
        logActivity('CREATE_VENUE_BOOKING', 'venue_bookings', $booking_id, null,
                    ['title' => $title, 'date' => $date, 'start' => $start, 'end' => $end, 'rental_fee' => $fee]);

        $message = 'Venue booking added to the calendar.';
        $receipt = null;
        if ($payNow) {
            $b   = jcRentalBooking($db, $booking_id, $branch_id, true);
            $sum = jcRentalSummary($db, $b);
            if ($err = jcRentalPaymentError($b, $sum, $payMethod, $payRef, $proof, $payAmount, $payDate)) $failPay($err);
            [, $receipt] = jcRentalInsertPayment($db, $b, round((float)$payAmount, 2), $payMethod, $payRef, $proof, $payDate,
                                                 $organizer, '', $admin_id);
            $left = round($fee - round((float)$payAmount, 2), 2);
            $message = "Venue booking added and payment recorded — receipt {$receipt}."
                     . ($left > 0 ? ' ' . jcRentalMoney($left) . ' still due.' : ' The rental is fully paid.');
        } elseif ($fee !== null) {
            $message .= ' Unpaid: record the payment from the booking when the client pays.';
        }

        $db->commit();
        echo json_encode(['success' => true, 'booking_id' => $booking_id, 'rental_fee' => $fee, 'receipt' => $receipt, 'message' => $message]);
    } catch (Exception $e) {
        jcBookingRollback($db);
        if ($proof) jcDeletePaymentProof($proof);
        error_log('create_venue_booking error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not create this booking.']);
    }
    exit;
}

// ── AJAX: Cancel venue booking ──────────────────
// refund=1 also marks every completed rental payment Refunded (they leave
// revenue); otherwise they are kept (e.g. a non-refundable deposit) and the
// booking shows "Payment kept". Either way the booking can be rebooked later
// from the Cancelled bookings tab, and its payments stay with it.
if (isset($_POST['action']) && $_POST['action'] === 'cancel_venue_booking') {
    $booking_id = (int)($_POST['booking_id'] ?? 0);
    $reason     = trim($_POST['reason'] ?? '');
    $refund     = ($_POST['refund'] ?? '') === '1';
    if (!$booking_id) scFail('Invalid request.');
    if (mb_strlen($reason) > 255) scFail('Keep the reason under 255 characters.');
    try {
        $db->beginTransaction();
        $db->query("
            UPDATE venue_bookings
            SET status = 'Cancelled', cancelled_by = :by, cancelled_at = NOW(), cancel_reason = :reason
            WHERE booking_id = :id AND branch_id = :bid AND status = 'Scheduled'
        ")->bind(':by', $admin_id)->bind(':reason', $reason ?: null)
          ->bind(':id', $booking_id)->bind(':bid', $branch_id)->execute();

        if ($db->rowCount() === 0) {
            $db->rollback();
            echo json_encode(['success' => false, 'message' => 'Booking not found, not in your branch, or already cancelled.']);
            exit;
        }

        [$n, $amt] = [0, 0.0];
        if ($refund) {
            $booking = jcRentalBooking($db, $booking_id, $branch_id, true);
            [$n, $amt] = jcRentalRefundAll($db, $booking, 'Booking cancelled' . ($reason !== '' ? " ({$reason})" : ''), scActorName($db, $admin_id));
        }

        logActivity('CANCEL_VENUE_BOOKING', 'venue_bookings', $booking_id, ['status' => 'Scheduled'],
                    ['status' => 'Cancelled', 'reason' => $reason, 'refunded_payments' => $n, 'refunded_amount' => $amt]);
        $db->commit();
        echo json_encode(['success' => true, 'message' => 'Booking cancelled.' . ($n ? ' ' . jcRentalMoney($amt) . ' marked refunded.' : '')]);
    } catch (Exception $e) {
        jcBookingRollback($db);
        error_log('cancel_venue_booking error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not cancel this booking.']);
    }
    exit;
}

// ── AJAX: Rebook a cancelled booking (Cancelled bookings tab, session / venue details) ──
// kind=session|venue, id, date, start_time, end_time. The same checks as a new
// booking run on the new slot (includes/booking_rules.php); the cancelled row
// is reused. A session goes to the member's current trainer.
if (isset($_POST['action']) && $_POST['action'] === 'rebook') {
    $kind  = (string)($_POST['kind'] ?? '');
    $id    = (int)($_POST['id'] ?? 0);
    $date  = trim((string)($_POST['date'] ?? ''));
    $start = trim((string)($_POST['start_time'] ?? ''));
    $end   = trim((string)($_POST['end_time'] ?? ''));
    if (!$id || !in_array($kind, ['session', 'venue'], true)) scFail('Invalid request.');
    echo json_encode($kind === 'session'
        ? jcRebookSession($db, $id, $branch_id, $date, $start, $end, $admin_id, scActorName($db, $admin_id))
        : jcRebookVenue($db, $id, $branch_id, $date, $start, $end, $admin_id));
    exit;
}

// ── AJAX: The day a rebook would land on (rebook dialog hints) ──
// kind=session: the member's current trainer's hours that date + what the
// trainer / member already have booked; kind=venue: the venue's bookings.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'rebook_slots') {
    $kind = (string)($_GET['kind'] ?? '');
    $id   = (int)($_GET['id'] ?? 0);
    $date = (string)($_GET['date'] ?? '');
    if (!jcBookingValidDate($date)) scFail('Choose a valid date.');
    if ($kind === 'session') {
        $r = jcRebookSessionRow($db, $id, $branch_id);
        if (!$r || empty($r['cur_trainer_id'])) scFail('Session not found, or the member has no trainer.');
        echo json_encode(['success' => true] + jcSessionDayInfo($db, (int)$r['cur_trainer_id'], (int)$r['member_id'], $date, $id));
    } elseif ($kind === 'venue') {
        if (!jcRentalBooking($db, $id, $branch_id)) scFail('Booking not found in your branch.');
        echo json_encode(['success' => true] + jcVenueDayInfo($db, $branch_id, $date, $id));
    } else {
        scFail('Invalid request.');
    }
    exit;
}

// ── AJAX: Get session detail ──────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_session') {
    $sid = (int)($_GET['id'] ?? 0);
    $detail = $db->query("
        SELECT s.*,
               CONCAT(mu.first_name,' ',mu.last_name) AS member_name,
               m.member_code, m.fitness_goal,
               CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name,
               b.branch_name
        FROM   sessions s
        JOIN   members  m  ON s.member_id  = m.member_id
        JOIN   users    mu ON m.user_id    = mu.user_id
        LEFT   JOIN trainers t  ON s.trainer_id = t.trainer_id
        LEFT   JOIN users   tu ON t.user_id    = tu.user_id
        LEFT   JOIN branches b  ON mu.branch_id = b.branch_id
        WHERE  s.session_id = :sid AND mu.branch_id = :bid
    ")->bind(':sid', $sid)->bind(':bid', $branch_id)->single();
    // a cancelled session: can it be rebooked (and with what the dialog needs)?
    if ($detail && $detail['status'] === 'Cancelled') {
        $r   = jcRebookSessionRow($db, $sid, $branch_id);
        $why = $r ? jcRebookSessionBlock($r) : 'Not found.';
        $detail['rebook'] = ['ok' => $why === null, 'why' => $why, 'data' => $why === null ? jcRebookSessionPayload($r) : null];
    }
    echo $detail ? json_encode(['success' => true, 'session' => $detail])
                 : json_encode(['success' => false, 'message' => 'Not found.']);
    exit;
}

// ── AJAX: Get venue booking detail (+ rental fee, payments, rebook) ──
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_venue_booking') {
    $b = jcRentalBooking($db, (int)($_GET['id'] ?? 0), $branch_id);
    if (!$b) scFail('Not found.');
    $out = jcRentalJson($db, $b);
    $out['can_cancel'] = $b['status'] === 'Scheduled' && strtotime($b['booking_date'] . ' ' . $b['end_time']) > time();
    if ($b['status'] === 'Cancelled') {
        $why = jcRebookVenueBlock($b);
        $out['rebook'] = ['ok' => $why === null, 'why' => $why, 'data' => $why === null ? jcRebookVenuePayload($b) : null];
    }
    echo json_encode(['success' => true, 'booking' => $out]);
    exit;
}

// ── AJAX: Calendar events JSON ────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'events') {
    $from = $_GET['from'] ?? date('Y-m-01');
    $to   = $_GET['to']   ?? date('Y-m-t');

    $events = [];

    // Personal training sessions
    $rows = $db->query("
        SELECT s.session_id, s.session_date, s.start_time, s.end_time,
               s.status, s.session_type, s.trainer_id,
               CONCAT(mu.first_name,' ',mu.last_name) AS member_name,
               CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name
        FROM   sessions s
        JOIN   members  m  ON s.member_id  = m.member_id
        JOIN   users    mu ON m.user_id    = mu.user_id
        LEFT   JOIN trainers t  ON s.trainer_id = t.trainer_id
        LEFT   JOIN users   tu ON t.user_id    = tu.user_id
        WHERE  mu.branch_id = :bid
          AND  s.session_date BETWEEN :from AND :to
    ")->bind(':bid', $branch_id)->bind(':from', $from)->bind(':to', $to)->resultSet();

    $statusColors = [
        'Scheduled'   => '#3b82f6',
        'Confirmed'   => '#16a34a',
        'Completed'   => '#15803d',
        'Cancelled'   => '#dc3545',
        'No-Show'     => '#d97706',
        'Rescheduled' => '#6c757d',
    ];

    foreach ($rows as $r) {
        $events[] = [
            'id'     => 'sess_' . $r['session_id'],
            'type'   => 'session',
            'title'  => ($r['member_name'] ?? 'Member'),
            'sub'    => $r['trainer_name'] ? '👤 ' . $r['trainer_name'] : 'No trainer',
            'date'   => $r['session_date'],
            'start'  => $r['start_time'],
            'end'    => $r['end_time'],
            'color'  => $statusColors[$r['status']] ?? '#6c757d',
            'status' => $r['status'],
            'sid'    => $r['session_id'],
            // plain fields for the calendar (no emoji): trainer filter + day view columns
            'tid'     => $r['trainer_id'] !== null ? (int)$r['trainer_id'] : null,
            'member'  => html_entity_decode((string)($r['member_name'] ?? 'Member'), ENT_QUOTES, 'UTF-8'),
            'trainer' => $r['trainer_name'] ? html_entity_decode((string)$r['trainer_name'], ENT_QUOTES, 'UTF-8') : '',
            'stype'   => (string)($r['session_type'] ?? ''),
        ];
    }

    // Venue bookings — own table now, no more session_type string parsing.
    // pay: where the rental fee stands (includes/rental_payments.php), for the tooltip.
    $venues = $db->query("
        SELECT vb.booking_id, vb.title, vb.booking_type, vb.booking_date, vb.start_time, vb.end_time, vb.status, vb.rental_fee,
               COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN p.amount END), 0) AS paid
        FROM venue_bookings vb
        LEFT JOIN payments p ON p.venue_booking_id = vb.booking_id AND p.payment_category = 'Rental'
        WHERE vb.branch_id = :bid AND vb.status != 'Cancelled'
          AND vb.booking_date BETWEEN :from AND :to
        GROUP BY vb.booking_id
    ")->bind(':bid', $branch_id)->bind(':from', $from)->bind(':to', $to)->resultSet();

    foreach ($venues as $v) {
        $rent = jcRentalStatus($v['rental_fee'], (float)$v['paid'], 0, $v['status']);
        $events[] = [
            'id'    => 'venue_' . $v['booking_id'],
            'type'  => 'venue',
            'title' => '🏟 ' . $v['title'],
            'sub'   => $v['booking_type'],
            'date'  => $v['booking_date'],
            'start' => $v['start_time'],
            'end'   => $v['end_time'],
            'color' => '#8b5cf6',
            'bid'   => (int)$v['booking_id'],
            'pay'   => $rent['status'] === 'none' ? '' : $rent['label'] . ($rent['balance'] > 0 ? ' · ' . jcRentalMoney($rent['balance']) . ' due' : ''),
        ];
    }

    // Trainer time-off (Approved & Pending) — BA sees all
    $timeoffs = $db->query("
        SELECT ttr.request_id, ttr.start_date, ttr.end_date,
               ttr.status, ttr.reason,
               CONCAT(u.first_name,' ',u.last_name) AS trainer_name,
               t.trainer_id
        FROM   trainer_timeoff_requests ttr
        JOIN   trainers t ON ttr.trainer_id = t.trainer_id
        JOIN   users    u ON t.user_id       = u.user_id
        WHERE  t.branch_id = :bid
          AND  ttr.status IN ('Pending', 'Approved')
          AND  ttr.end_date >= :from AND ttr.start_date <= :to
    ")->bind(':bid', $branch_id)->bind(':from', $from)->bind(':to', $to)->resultSet();

    foreach ($timeoffs as $to_row) {
        $color = $to_row['status'] === 'Approved' ? '#dc3545' :
                ($to_row['status'] === 'Pending' ? '#f59e0b' : '#6c757d');
        $events[] = [
            'id'      => 'to_' . $to_row['request_id'],
            'type'    => 'timeoff',
            'title'   => '⛔ ' . $to_row['trainer_name'] . ' (Time-Off)',
            'sub'     => $to_row['status'],
            'date'    => $to_row['start_date'],
            'dateEnd' => $to_row['end_date'],
            'color'   => $color,
            'status'  => $to_row['status'],
            'rid'     => $to_row['request_id'],
            'trainer' => html_entity_decode((string)$to_row['trainer_name'], ENT_QUOTES, 'UTF-8'),
            'tid'     => (int)$to_row['trainer_id'],
            'reason'  => $to_row['reason'],
        ];
    }

    echo json_encode($events);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
