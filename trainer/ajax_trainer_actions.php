<?php
// ============================================
// AJAX HANDLER FOR TRAINER MANAGEMENT
// Actions (trainer): schedule, timeoff, reschedule
// ============================================

// Ensure clean JSON output - suppress all warnings/errors
error_reporting(0);
ini_set('display_errors', 0);

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

error_log("=== AJAX REQUEST RECEIVED ===");
error_log("Action: " . ($_POST['action'] ?? $_GET['action'] ?? 'none'));
error_log("Method: " . $_SERVER['REQUEST_METHOD']);
error_log("Session ID: " . session_id());
error_log("User ID from session: " . ($_SESSION['user_id'] ?? 'NOT SET'));

$action = $_REQUEST['action'] ?? '';
$db = Database::getInstance();

// Get current user ID from session
$session = Session::getInstance();
if (!$session->isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit();
}

$current_user_id = $session->getUserId();
$user_role = $session->getUserRole();
$branch_id = $session->getBranchId(); // null for project_manager (branch-unrestricted)

if (!verifyCsrfToken($_REQUEST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh the page and try again.']);
    exit();
}

// ============================================
// TRAINER ACTIONS (available to trainers)
// ============================================
if ($action === 'schedule' || $action === 'timeoff') {
    // Trainers can use these actions
    if (!in_array($user_role, ['trainer', 'brand_ambassador', 'project_manager'])) {
        echo json_encode(['success' => false, 'message' => 'Permission denied']);
        exit();
    }
    
    // Get trainer ID
    $trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")
        ->bind(':uid', $current_user_id)->single();
    
    if (!$trainer) {
        echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
        exit();
    }
    
    $trainer_id = $trainer['trainer_id'];
    
    // ============================================
    // SCHEDULE SESSION ACTION
    // ============================================
    if ($action === 'schedule') {
        $member_id = (int)($_POST['member_id'] ?? 0);
        $session_date = $_POST['session_date'] ?? '';
        $start_time = $_POST['start_time'] ?? '';
        $end_time = $_POST['end_time'] ?? '';
        $notes = trim($_POST['notes'] ?? '');
        
        if (!$member_id || !$session_date || !$start_time || !$end_time) {
            echo json_encode(['success' => false, 'message' => 'All fields are required']);
            exit();
        }

        // ── Get member info, verify assignment, and load preferences ──
        $member_info = $db->query("
            SELECT m.member_id, m.user_id, u.first_name,
                   CONCAT(u.first_name, ' ', u.last_name) as member_name,
                   m.preferred_workout_time,
                   m.workout_days
            FROM members m
            JOIN users u ON m.user_id = u.user_id
            WHERE m.member_id = :mid AND m.primary_trainer_id = :tid
        ")->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single();

        if (!$member_info) {
            echo json_encode(['success' => false, 'message' => 'Member not found or not assigned to you']);
            exit();
        }

        // Whether the slot can be booked at all is decided in the transaction
        // below (includes/booking_rules.php → jcSessionSlotError). These are
        // only notes for a booking that goes through.
        // ── Working hours for this date (weekly hours + branch one-date
        //    changes, includes/trainer_availability.php — same answer as the
        //    trainer's calendar and the BA Trainer Availability page) ──
        require_once '../includes/booking_rules.php';
        $day_of_week = date('l', strtotime($session_date)); // e.g. "Monday"
        $hours = jcAvailForDate($db, (int)$trainer_id, $session_date);

        $availability_warning = null;
        if ($hours['start'] === null) {
            // Not a working day — warn but allow (trainer may have a reason)
            $availability_warning = "Note: {$day_of_week} is not one of your working days. Session was saved.";
        } elseif (!jcAvailFits($hours, $start_time, $end_time)) {
            $availability_warning = "Note: This session (" . date('g:i A', strtotime($start_time)) . "–" . date('g:i A', strtotime($end_time)) . ") falls outside your hours"
                . ($hours['state'] === 'custom' ? ' for this date' : " for {$day_of_week}") . " (" . jcAvailRangeLabel($hours['start'], $hours['end']) . "). Session was saved.";
        }

        // ── Check member's preferred workout time ──
        $preference_warning = null;
        $pref_window = parsePreferredTimeWindow($member_info['preferred_workout_time'] ?? null);
        if ($pref_window) {
            $hour = (int)date('G', strtotime($start_time));
            if ($hour < $pref_window['start_hour'] || $hour >= $pref_window['end_hour']) {
                $preference_warning = "Note: {$member_info['member_name']} prefers " . $member_info['preferred_workout_time'] . " sessions. This session is scheduled at " . date('g:i A', strtotime($start_time)) . ".";
            }
        }

        // NOTE: members.workout_days is only ever a weekly frequency count
        // (e.g. 3, 5 days/week) — there is no stored day-of-week preference
        // for members to check this session's day against, so no such check
        // exists here.

        // ── Branch session density check — warn if this slot is already busy ──
        $branch_load_warning = null;
        $branch_load = $db->query("
            SELECT COUNT(*) as slot_sessions
            FROM sessions s
            JOIN trainers t2 ON s.trainer_id = t2.trainer_id
            WHERE t2.branch_id = (SELECT branch_id FROM trainers WHERE trainer_id = :tid)
              AND s.session_date = :date
              AND s.status NOT IN ('Cancelled')
              AND (s.start_time < :end AND s.end_time > :start)
        ")->bind(':tid', $trainer_id)
          ->bind(':date', $session_date)
          ->bind(':start', $start_time)
          ->bind(':end', $end_time)
          ->single();

        if (($branch_load['slot_sessions'] ?? 0) >= 5) {
            $branch_load_warning = "⚠️ High gym load: " . $branch_load['slot_sessions'] . " sessions already scheduled at this time in your branch. Consider staggering to reduce foot traffic.";
        }
        
        // Personal training: each session needs a PT session left that isn't booked yet
        // (members on an old Premium plan are exempt) — includes/pt_packages.php
        require_once '../includes/pt_packages.php';
        if (($pt_error = jcPtBookingError((int)$member_id)) !== null) {
            echo json_encode(['success' => false, 'message' => $pt_error]);
            exit();
        }

        try {
            $db->beginTransaction();

            // The same checks as every booking, with this trainer's bookings
            // taken one at a time (a double-click can't book twice): not
            // passed, approved time off / branch "unavailable" date, free for
            // you AND the member, your daily maximum, and the exact start not
            // held by an old cancelled row. A day off / outside your hours is
            // allowed (noted above).
            jcBookingLockTrainer($db, (int)$trainer_id);
            $slot_error = jcSessionSlotError($db, [
                'trainer_id' => (int)$trainer_id, 'member_id' => $member_id, 'date' => (string)$session_date,
                'start' => (string)$start_time, 'end' => (string)$end_time,
                'member_first' => html_entity_decode((string)$member_info['first_name'], ENT_QUOTES, 'UTF-8'),
                'for' => 'trainer', 'allow_outside' => true, 'lock' => true,
            ]);
            if ($slot_error) {
                $db->rollback();
                echo json_encode(['success' => false, 'message' => $slot_error]);
                exit();
            }
            $start_time = jcBookingTime($start_time);
            $end_time   = jcBookingTime($end_time);

            $db->query("
                INSERT INTO sessions
                    (member_id, trainer_id, session_date, start_time, end_time,
                     session_type, notes, status, created_by, created_at)
                VALUES
                    (:mid, :tid, :date, :start, :end,
                     'Personal Training', :notes, 'Scheduled', :created_by, NOW())
            ")
            ->bind(':mid', $member_id)
            ->bind(':tid', $trainer_id)
            ->bind(':date', $session_date)
            ->bind(':start', $start_time)
            ->bind(':end', $end_time)
            ->bind(':notes', $notes)
            ->bind(':created_by', $current_user_id)
            ->execute();
            
            $session_id = $db->lastInsertId();

            // The hour counts toward the trainer's booked week (auto-assign
            // balances trainers on it; cancelling takes it back off — see
            // SessionService). Same math as rescheduleSession().
            $cap_hours = max(1, round((strtotime($end_time) - strtotime($start_time)) / 3600));
            $db->query("INSERT INTO trainer_capacity (trainer_id, week_start_date, max_hours_per_week, current_booked_hours)
                        VALUES (:tid, :wk, 40, :hrs)
                        ON DUPLICATE KEY UPDATE current_booked_hours = current_booked_hours + :hrs2")
               ->bind(':tid', $trainer_id)
               ->bind(':wk', date('Y-m-d', strtotime('monday this week', strtotime($session_date))))
               ->bind(':hrs', $cap_hours)->bind(':hrs2', $cap_hours)
               ->execute();

            // Send notification
            $trainer_info = $db->query("SELECT first_name, last_name FROM users WHERE user_id = :uid")
                ->bind(':uid', $current_user_id)->single();
            $trainer_name = $trainer_info['first_name'] . ' ' . $trainer_info['last_name'];
            
            $db->query("
                INSERT INTO notifications 
                    (user_id, notification_type, subject, message, reference_type, reference_id, created_at)
                VALUES 
                    (:uid, 'In-App', 'Session Scheduled', 
                     CONCAT('Your trainer ', :trainer, ' has scheduled a session on ', DATE_FORMAT(:date, '%M %d, %Y'), ' at ', TIME_FORMAT(:start, '%h:%i %p')),
                     'session', :sid, NOW())
            ")
            ->bind(':uid', $member_info['user_id'])
            ->bind(':trainer', $trainer_name)
            ->bind(':date', $session_date)
            ->bind(':start', $start_time)
            ->bind(':sid', $session_id)
            ->execute();
            
            $db->commit();

            // Collect all warnings to surface to the trainer
            $warnings = array_filter([
                $availability_warning,
                $preference_warning,
                $branch_load_warning,
            ]);

            echo json_encode([
                'success'    => true,
                'message'    => 'Session scheduled successfully!',
                'warnings'   => array_values($warnings),
                'session_id' => (int)$session_id,   // the Book picker offers "Plan workout for it"
            ]);
        } catch (Exception $e) {
            if ($db->getConnection()->inTransaction()) $db->rollback();
            error_log('schedule session error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Could not schedule the session. Please try again.']);
        }
        exit();
    }

    // ============================================
    // TIMEOFF REQUEST ACTION
    // ============================================
    if ($action === 'timeoff') {
        $start_date = $_POST['start_date'] ?? '';
        $end_date = $_POST['end_date'] ?? '';
        $reason = trim($_POST['reason'] ?? '');
        
        if (!$start_date || !$end_date) {
            echo json_encode(['success' => false, 'message' => 'Start date and end date are required']);
            exit();
        }
        
        if (strtotime($start_date) < strtotime(date('Y-m-d'))) {
            echo json_encode(['success' => false, 'message' => 'Cannot request time-off for past dates']);
            exit();
        }
        
        if (strtotime($end_date) < strtotime($start_date)) {
            echo json_encode(['success' => false, 'message' => 'End date must be after start date']);
            exit();
        }
        
        try {
            // Check for overlapping requests
            $existing = $db->query("
                SELECT COUNT(*) as cnt FROM trainer_timeoff_requests 
                WHERE trainer_id = :tid 
                AND status != 'Rejected'
                AND ((start_date <= :end_date AND end_date >= :start_date))
            ")->bind(':tid', $trainer_id)
              ->bind(':start_date', $start_date)
              ->bind(':end_date', $end_date)
              ->single();
            
            if ($existing['cnt'] > 0) {
                echo json_encode(['success' => false, 'message' => 'You already have a time-off request overlapping these dates']);
                exit();
            }
            
            $db->query("INSERT INTO trainer_timeoff_requests
                        (trainer_id, request_date, start_date, end_date, reason, status)
                        VALUES (:tid, CURDATE(), :start, :end, :reason, 'Pending')")
                ->bind(':tid', $trainer_id)
                ->bind(':start', $start_date)
                ->bind(':end', $end_date)
                ->bind(':reason', $reason)
                ->execute();

            // Sessions already booked in those dates: the trainer hears it now;
            // members only once it's approved (includes/session_alerts.php)
            require_once '../includes/session_alerts.php';
            $booked = array_map(function ($b) { return ['label' => jcSessionWhen($b['date'], $b['start']), 'member' => $b['member']]; },
                                jcSessionsBooked($db, (int)$trainer_id, $start_date, $end_date));
            echo json_encode(['success' => true, 'message' => 'Time-off request submitted for approval.', 'booked' => $booked]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }
}

// ============================================
// RESCHEDULE ACTION (trainer: own sessions only)
// Moves a Scheduled/Confirmed session — SessionService::rescheduleSession()
// checks the new slot against the trainer's hours (time off and branch date
// changes included) and both calendars, and notifies the member.
// ============================================
if ($action === 'reschedule') {
    if ($user_role !== 'trainer') {
        echo json_encode(['success' => false, 'message' => 'Permission denied']);
        exit();
    }
    $trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")->bind(':uid', $current_user_id)->single();
    if (!$trainer) {
        echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
        exit();
    }
    require_once '../includes/SessionService.php';
    echo json_encode((new SessionService())->rescheduleSession((int)($_POST['session_id'] ?? 0), ['trainer_id' => (int)$trainer['trainer_id']],
        (string)($_POST['session_date'] ?? ''), (string)($_POST['start_time'] ?? ''), (string)($_POST['end_time'] ?? '')));
    exit();
}

// ============================================
// TRAINER QUICK ACTIONS (own sessions only)
//   noshow        POST session_id             — on or after the session day
//   cancel        POST session_id, reason     — the member is told, with the reason
//   book_context  GET  member_id?, session_id? — the Book / Move picker: members, next 21 days, the session being moved
//   day_slots     GET  date, member_id, exclude — hours that day + what's already booked (trainer and member)
// Status changes go through SessionService like every other path.
// ============================================
if (in_array($action, ['noshow', 'cancel', 'book_context', 'day_slots'], true)) {
    if ($user_role !== 'trainer') {
        echo json_encode(['success' => false, 'message' => 'Permission denied']);
        exit();
    }
    $trainer = $db->query("SELECT trainer_id, max_sessions_per_day FROM trainers WHERE user_id = :uid")->bind(':uid', $current_user_id)->single();
    if (!$trainer) {
        echo json_encode(['success' => false, 'message' => 'Trainer profile not found']);
        exit();
    }
    $tid = (int)$trainer['trainer_id'];
    require_once '../includes/SessionService.php';
    require_once '../includes/booking_rules.php';
    $fail = function ($m) { echo json_encode(['success' => false, 'message' => $m]); exit(); };
    $dec  = function ($s) { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); };

    if ($action === 'noshow' || $action === 'cancel') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('Invalid request.');
        $sid = (int)($_POST['session_id'] ?? 0);
        $row = $db->query("SELECT session_date FROM sessions WHERE session_id = :sid AND trainer_id = :tid")->bind(':sid', $sid)->bind(':tid', $tid)->single();
        if (!$row) $fail('Session not found or not yours.');
        if ($action === 'noshow') {
            if ($row['session_date'] > date('Y-m-d')) $fail('You can mark a no-show on the day of the session.');
            echo json_encode((new SessionService())->markNoShow($sid, ['trainer_id' => $tid]));
            exit();
        }
        $reason = mb_substr(trim(strip_tags($dec($_POST['reason'] ?? ''))), 0, 500);
        if ($reason === '') $fail('Add a reason — the member sees it.');
        if ($row['session_date'] < date('Y-m-d')) $fail('This session has passed. Record it, or mark it as a no-show.');
        echo json_encode((new SessionService())->cancelSession($sid, ['trainer_id' => $tid], $reason));
        exit();
    }

    if ($action === 'book_context') {
        $today = date('Y-m-d'); $to = date('Y-m-d', strtotime('+20 days'));
        $members = $db->query("SELECT m.member_id, m.member_code, m.preferred_workout_time, u.first_name, u.last_name, u.profile_photo,
                                      (SELECT MIN(CONCAT(s.session_date, ' ', s.start_time)) FROM sessions s
                                        WHERE s.member_id = m.member_id AND s.trainer_id = :tid2 AND s.status IN ('Scheduled','Confirmed')
                                          AND s.session_date >= CURDATE()) AS next_at
                               FROM members m JOIN users u ON u.user_id = m.user_id
                               WHERE m.primary_trainer_id = :tid AND m.membership_status = 'Active'
                               ORDER BY u.first_name, u.last_name")
                      ->bind(':tid2', $tid)->bind(':tid', $tid)->resultSet();
        $members = array_map(function ($m) use ($dec) {
            $first = $dec($m['first_name']); $last = $dec($m['last_name']);
            return ['id' => (int)$m['member_id'], 'name' => trim("$first $last"), 'first' => $first, 'code' => (string)$m['member_code'],
                    'initials' => mb_strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1)) ?: '?',
                    'photo' => $m['profile_photo'] ? BASE_PATH . '/' . ltrim($m['profile_photo'], '/') : '',
                    'pref' => (string)($m['preferred_workout_time'] ?? ''),
                    'next' => $m['next_at'] ? date('D, M j · g:i A', strtotime($m['next_at'])) : ''];
        }, $members);

        $week = jcAvailWeekly($db, [$tid])[$tid] ?? [];
        $ovs  = jcAvailOverrides($db, [$tid], $today, $to)[$tid] ?? [];
        $tos  = jcAvailTimeOff($db, [$tid], $today, $to)[$tid] ?? [];
        $counts = [];
        foreach ($db->query("SELECT session_date, COUNT(*) AS c FROM sessions WHERE trainer_id = :tid AND session_date BETWEEN :f AND :t
                             AND status NOT IN ('Cancelled', 'No-Show') GROUP BY session_date")
                    ->bind(':tid', $tid)->bind(':f', $today)->bind(':t', $to)->resultSet() as $c) $counts[$c['session_date']] = (int)$c['c'];
        $days = [];
        for ($d = $today; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $r = jcAvailResolve($week, $ovs[$d] ?? null, $tos, $d);
            $days[] = ['date' => $d, 'dow' => date('D', strtotime($d)), 'day' => (int)date('j', strtotime($d)), 'mon' => date('M', strtotime($d)),
                       'state' => $r['state'], 'start' => $r['start'], 'end' => $r['end'], 'reason' => $r['reason'], 'pending' => !empty($r['pending']),
                       'hours' => $r['start'] !== null ? jcAvailRangeShort($r['start'], $r['end']) : '', 'booked' => $counts[$d] ?? 0];
        }

        $move = null;
        $msid = (int)($_GET['session_id'] ?? 0);
        if ($msid) {
            $s = $db->query("SELECT s.session_id, s.member_id, s.session_date, s.start_time, s.end_time, s.status,
                                    u.first_name, u.last_name, u.profile_photo, m.member_code, m.preferred_workout_time
                             FROM sessions s JOIN members m ON m.member_id = s.member_id JOIN users u ON u.user_id = m.user_id
                             WHERE s.session_id = :sid AND s.trainer_id = :tid")
                    ->bind(':sid', $msid)->bind(':tid', $tid)->single();
            if (!$s) $fail('Session not found or not yours.');
            if (!in_array($s['status'], ['Scheduled', 'Confirmed'], true)) $fail("This session is already {$s['status']}.");
            $first = $dec($s['first_name']); $last = $dec($s['last_name']);
            $move = ['session_id' => (int)$s['session_id'], 'member_id' => (int)$s['member_id'], 'name' => trim("$first $last"), 'first' => $first,
                     'code' => (string)$s['member_code'], 'initials' => mb_strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1)) ?: '?',
                     'photo' => $s['profile_photo'] ? BASE_PATH . '/' . ltrim($s['profile_photo'], '/') : '', 'pref' => (string)($s['preferred_workout_time'] ?? ''),
                     'date' => $s['session_date'], 'start' => substr($s['start_time'], 0, 5), 'end' => substr($s['end_time'], 0, 5),
                     'length' => max(30, (int)round((strtotime($s['end_time']) - strtotime($s['start_time'])) / 60)),
                     'when' => date('D, M j', strtotime($s['session_date'])) . ' · ' . jcAvailRangeLabel(substr($s['start_time'], 0, 5), substr($s['end_time'], 0, 5))];
        }
        echo json_encode(['success' => true, 'members' => $members, 'days' => $days, 'max_per_day' => (int)($trainer['max_sessions_per_day'] ?? 0),
                          'move' => $move, 'today' => $today, 'now' => (int)date('G') * 60 + (int)date('i')]);
        exit();
    }

    if ($action === 'day_slots') {
        $date = (string)($_GET['date'] ?? '');
        if (!jcBookingValidDate($date)) $fail('Choose a valid date.');
        $mid = (int)($_GET['member_id'] ?? 0);
        if ($mid && !$db->query("SELECT 1 AS ok FROM members WHERE member_id = :mid AND primary_trainer_id = :tid")->bind(':mid', $mid)->bind(':tid', $tid)->single()) {
            $fail('Member not found or not assigned to you.');
        }
        $info = jcSessionDayInfo($db, $tid, $mid, $date, (int)($_GET['exclude'] ?? 0));
        $own = count(array_filter($info['busy'], fn($b) => $b['who'] !== 'member, other trainer'));
        echo json_encode(['success' => true, 'date' => $date, 'own_booked' => $own] + $info);
        exit();
    }
}

// Trainer working hours are edited on brand_ambassador/trainer_availability.php
// (trainer_availability_ajax.php — validated, conflict-checked, audited), and
// time-off requests are approved or rejected in brand_ambassador/sessions_ajax.php
// (handles the sessions booked in those dates). The old get_availability /
// update_availability / handle_timeoff actions here were removed: nothing
// called them, and they skipped all of that.
echo json_encode(['success' => false, 'message' => 'Invalid action']);