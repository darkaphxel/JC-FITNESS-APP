<?php
// ============================================
// SESSION SERVICE
// Single authoritative place for personal-training session state
// transitions (confirm/complete/no-show/cancel).
//
// Replaces includes/SessionValidator.php (deleted — it was never actually
// called anywhere in the app, and its credit-check referenced a
// member_entitlement table that doesn't exist in the current schema; this
// app tracks PT sessions as the bookings each trainer makes, not a
// per-session credit ledger). Moving a session (rescheduleSession) and the
// member/trainer notices on cancel and move live here too.
//
// Why this file exists: before this, four different files each had their
// own partial, inconsistent idea of what "complete/cancel/no-show a
// session" means — see trainer/record_session.php, trainer/sessions.php,
// and brand_ambassador/sessions.php's old update_session_status handler.
// Depending on which UI closed out a session, a member's workout streak
// might or might not advance, a rating-request notification might or might
// not fire, and (the one with real operational impact) a trainer's
// trainer_capacity.current_booked_hours might or might not get decremented
// on cancellation — it only did when cancellation went through the
// cancel_member_trainer_sessions stored procedure (reassignment flow),
// never for a single ad-hoc cancel/no-show click. Every caller should now
// go through this class so all of that happens exactly once, correctly,
// regardless of which role triggered it.
// ============================================

require_once 'database.php';
require_once 'functions.php'; // logActivity()
require_once __DIR__ . '/session_alerts.php'; // trainer hours + member/trainer notices
require_once __DIR__ . '/pt_packages.php';    // a completed session uses one PT-package session

class SessionService {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    // Booking-time checks (is this slot free and inside the trainer's
    // hours?) live in includes/booking_rules.php → jcSessionSlotError(), used
    // by the trainer's "schedule session", rescheduleSession() below and BA
    // rebooking. The old canBook()/bookSession() here were never called and
    // checked less (no time-off requests, date overrides or hours window).

    // ════════════════════════════════════════════════════════════
    // STATE TRANSITIONS — the actual consolidation. Every caller
    // (trainer/record_session.php, trainer/schedule_calendar.php's List
    // view, trainer/sessions.php) should call these instead of running its
    // own UPDATE sessions SET status=... . The BA calendar no longer changes
    // a session's status (that stays between the trainer and the member).
    //
    // $scope lets the caller bake its own authorization into the same
    // query that reads the session, instead of checking permission and
    // then separately trusting the session_id — pass ['branch_id' => X]
    // (brand ambassador — scoped via the member's branch) or
    // ['trainer_id' => Y] (trainer — only their own sessions). Omit it
    // only for actors with no meaningful scope restriction.
    // ════════════════════════════════════════════════════════════

    // Public (not just an internal helper) so a caller that already has its
    // own open transaction — trainer/record_session.php logs a session
    // inside one large transaction alongside exercise logging — can reuse
    // the same ownership/scope/status validation without going through a
    // wrapper method that would try to open a second, nested transaction
    // (PDO doesn't support that; it throws).
    public function fetchSessionForUpdate($session_id, array $allowed_from, array $scope) {
        $sql = "SELECT s.session_id, s.member_id, s.trainer_id, s.status,
                       s.session_date, s.start_time, s.end_time,
                       m.user_id AS member_user_id, u.branch_id AS branch_id
                FROM sessions s
                JOIN members m ON s.member_id = m.member_id
                JOIN users   u ON m.user_id   = u.user_id
                WHERE s.session_id = :sid";
        if (isset($scope['branch_id']))  $sql .= " AND u.branch_id = :branch_id";
        if (isset($scope['trainer_id'])) $sql .= " AND s.trainer_id = :trainer_id";
        $sql .= " FOR UPDATE";

        $q = $this->db->query($sql)->bind(':sid', $session_id);
        if (isset($scope['branch_id']))  $q->bind(':branch_id', $scope['branch_id']);
        if (isset($scope['trainer_id'])) $q->bind(':trainer_id', $scope['trainer_id']);
        $session = $q->single();

        if (!$session) return ['error' => 'Session not found, or not in your scope.'];
        if (!in_array($session['status'], $allowed_from, true)) {
            return ['error' => "Session is already {$session['status']}."];
        }
        return ['session' => $session];
    }

    private function decrementCapacityForSession(array $session) {
        $hours = max(1, round(
            (strtotime($session['end_time']) - strtotime($session['start_time'])) / 3600
        ));
        $week_start = date('Y-m-d', strtotime('monday this week', strtotime($session['session_date'])));
        $this->db->query(
            "UPDATE trainer_capacity
             SET current_booked_hours = GREATEST(0, current_booked_hours - :hrs)
             WHERE trainer_id = :tid AND week_start_date = :wk"
        )->bind(':hrs', $hours)->bind(':tid', $session['trainer_id'])->bind(':wk', $week_start)
         ->execute();
    }

    public function confirmSession($session_id, array $scope = []) {
        try {
            $this->db->beginTransaction();
            $res = $this->fetchSessionForUpdate($session_id, ['Scheduled'], $scope);
            if (isset($res['error'])) { $this->db->rollback(); return ['success' => false, 'message' => $res['error']]; }
            $session = $res['session'];

            $this->db->query("UPDATE sessions SET status = 'Confirmed' WHERE session_id = :sid")
                     ->bind(':sid', $session_id)->execute();

            logActivity('CONFIRM_SESSION', 'sessions', $session_id, ['status' => 'Scheduled'], ['status' => 'Confirmed']);
            $this->db->commit();
            return ['success' => true, 'message' => 'Session confirmed.'];
        } catch (Exception $e) {
            $this->db->rollback();
            error_log('SessionService::confirmSession error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not confirm session.'];
        }
    }

    // ── Completion — split into effects + wrapper ──
    // completeSessionEffects() does the actual work and manages no
    // transaction of its own, so trainer/record_session.php (which logs
    // exercises, body weight, and session completion as one big existing
    // transaction) can call it directly between its own beginTransaction()
    // and commit(). completeSession() is the standalone entry point for
    // callers with no transaction of their own (the brand-ambassador
    // calendar's quick actions).
    //
    // NOT covered here (stays specific to trainer/record_session.php's
    // exercise-logging flow, on purpose): trainers.total_sessions_completed
    // and the member_workout_cycles/member_workout_status weekly-completion
    // tracking. Those depend on knowing which exercises were actually
    // logged for the week, which only exists in that flow — a session
    // completed from the brand-ambassador calendar or a bare trainer
    // quick-action has no exercise log to evaluate a "week complete"
    // condition against. This is a real, separate progress-tracking system
    // from members.current_streak/total_workouts_completed below, and
    // unifying it would mean redesigning what "session completed" means
    // for a session with no logged exercises — a bigger, separate decision,
    // not folded into this pass.
    public function completeSessionEffects(array $session, $notes_suffix = null) {
        $sql = "UPDATE sessions SET status = 'Completed', completed_at = NOW()";
        if ($notes_suffix !== null) $sql .= ", notes = CONCAT(COALESCE(notes,''), :suffix)";
        $sql .= " WHERE session_id = :sid";
        $q = $this->db->query($sql)->bind(':sid', $session['session_id']);
        if ($notes_suffix !== null) $q->bind(':suffix', $notes_suffix);
        $q->execute();

        // PT package: this session uses one of the member's paid sessions (oldest active package,
        // this trainer's first) and tells them when they're running low. Old Premium-plan members
        // have no package, so nothing is used. Never throws (includes/pt_packages.php).
        $pt = jcPtUseSession($session);

        // Member progress — same streak/total-workouts logic previously
        // duplicated (inconsistently) across completion call sites.
        // MySQL evaluates SET left to right, so last_workout_date is assigned
        // last: set first, the streak CASE compared the new date with itself
        // and reset every streak to 1. A member's own workout (member/
        // workout_api.php complete_day) moves the same columns, so a session
        // on the same day — or one completed late, dated before their latest
        // workout — leaves the streak as it is.
        $this->db->query("
            UPDATE members
            SET total_workouts_completed = COALESCE(total_workouts_completed, 0) + 1,
                current_streak = CASE
                    WHEN last_workout_date >= :date2 THEN GREATEST(COALESCE(current_streak, 0), 1)
                    WHEN last_workout_date = DATE_SUB(:date3, INTERVAL 1 DAY) THEN COALESCE(current_streak, 0) + 1
                    ELSE 1
                END,
                longest_streak = GREATEST(COALESCE(longest_streak, 0), current_streak),
                last_workout_date = GREATEST(COALESCE(last_workout_date, :date4), :date)
            WHERE member_id = :mid
        ")->bind(':date',  $session['session_date'])
          ->bind(':date2', $session['session_date'])
          ->bind(':date3', $session['session_date'])
          ->bind(':date4', $session['session_date'])
          ->bind(':mid',   $session['member_id'])
          ->execute();

        // Best-effort: sync a linked workout_schedule row if one points at
        // this exact session. (record_session.php's own workout_day_id
        // fallback match stays there — it needs routine context this
        // generic call doesn't have; it decides whether to run that
        // fallback off the returned 'workout_schedule_synced' flag rather
        // than $db->rowCount(), since further queries below — the
        // notification INSERT — would otherwise overwrite that count.)
        $this->db->query("
            UPDATE workout_schedule
            SET status = 'Completed', completed_at = NOW()
            WHERE session_id = :sid AND status = 'Scheduled'
        ")->bind(':sid', $session['session_id'])->execute();
        $workout_schedule_synced = $this->db->rowCount() > 0;

        // Rating-request notification.
        $member_user_id = $session['member_user_id'] ?? $this->lookupMemberUserId($session['member_id']);
        $trainer_user = $this->db->query(
            "SELECT CONCAT(u.first_name, ' ', u.last_name) as full_name
             FROM trainers t JOIN users u ON t.user_id = u.user_id
             WHERE t.trainer_id = :tid"
        )->bind(':tid', $session['trainer_id'])->single();

        if ($trainer_user && $member_user_id) {
            $this->db->query("
                INSERT INTO notifications
                    (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                VALUES
                    (:uid, 'In-App', '⭐ Rate Your Session',
                     CONCAT('Your session with ', :tname, ' on ',
                            DATE_FORMAT(:sdate, '%M %d, %Y'),
                            ' is complete! Tap to rate your experience.'),
                     'session_rating', :sid, 'Pending', NOW())
            ")->bind(':uid',   $member_user_id)
              ->bind(':tname', $trainer_user['full_name'])
              ->bind(':sdate', $session['session_date'])
              ->bind(':sid',   $session['session_id'])
              ->execute();
        }

        return ['workout_schedule_synced' => $workout_schedule_synced, 'pt' => $pt];
    }

    private function lookupMemberUserId($member_id) {
        $row = $this->db->query("SELECT user_id FROM members WHERE member_id = :mid")
                         ->bind(':mid', $member_id)->single();
        return $row['user_id'] ?? null;
    }

    public function completeSession($session_id, array $scope = [], $notes_suffix = null) {
        try {
            $this->db->beginTransaction();
            $res = $this->fetchSessionForUpdate($session_id, ['Scheduled', 'Confirmed'], $scope);
            if (isset($res['error'])) { $this->db->rollback(); return ['success' => false, 'message' => $res['error']]; }
            $session = $res['session'];

            $this->completeSessionEffects($session, $notes_suffix);

            logActivity('COMPLETE_SESSION', 'sessions', $session_id, ['status' => $session['status']], ['status' => 'Completed']);
            $this->db->commit();
            return ['success' => true, 'message' => 'Session marked as Completed.'];
        } catch (Exception $e) {
            $this->db->rollback();
            error_log('SessionService::completeSession error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not complete session.'];
        }
    }

    // ── No-Show — same effects/wrapper split, for the same reason ──
    public function noShowEffects(array $session) {
        // Intentionally does NOT touch member streak/workout counts
        // (nothing happened) and does NOT decrement trainer_capacity (the
        // trainer's slot was still occupied — the client just didn't show).
        $this->db->query("UPDATE sessions SET status = 'No-Show', completed_at = NOW() WHERE session_id = :sid")
                 ->bind(':sid', $session['session_id'])->execute();
    }

    public function markNoShow($session_id, array $scope = []) {
        try {
            $this->db->beginTransaction();
            $res = $this->fetchSessionForUpdate($session_id, ['Scheduled', 'Confirmed'], $scope);
            if (isset($res['error'])) { $this->db->rollback(); return ['success' => false, 'message' => $res['error']]; }
            $session = $res['session'];

            $this->noShowEffects($session);

            logActivity('SESSION_NO_SHOW', 'sessions', $session_id, ['status' => $session['status']], ['status' => 'No-Show']);
            $this->db->commit();
            return ['success' => true, 'message' => 'Session marked as No-Show.'];
        } catch (Exception $e) {
            $this->db->rollback();
            error_log('SessionService::markNoShow error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not update session.'];
        }
    }

    // ── Cancellation — same effects/wrapper split ──
    // cancelSessionEffects() runs inside the caller's transaction (the
    // trainer-availability flows cancel several sessions in one).
    // $notify: 'member' (default true) tells the member why, in-app + email;
    // 'trainer' (default false) tells the trainer too, for when someone else
    // (branch staff) cancelled it.
    public function cancelSessionEffects(array $session, $reason = '', array $notify = []) {
        $this->db->query("
            UPDATE sessions SET
                status = 'Cancelled',
                cancellation_reason = :reason,
                updated_at = NOW()
            WHERE session_id = :sid
        ")->bind(':reason', $reason ?: 'No reason provided')
          ->bind(':sid', $session['session_id'])
          ->execute();

        // The gap this closes: cancel_member_trainer_sessions (the
        // stored procedure) only decrements trainer_capacity when a
        // whole assignment is being unwound. A single ad-hoc cancel
        // through any UI never touched it before, so a trainer's
        // booked-hours only ever went up. Same recompute math as
        // includes/TrainerAssignment.php::updateTrainerCapacity().
        $this->decrementCapacityForSession($session);

        // Members were never told about a cancellation before.
        $p    = $this->sessionParties($session);
        $why  = trim(html_entity_decode((string)$reason, ENT_QUOTES, 'UTF-8'));
        $when = jcSessionWhen($session['session_date'], $session['start_time']);
        $sid  = (int)$session['session_id'];
        if (($notify['member'] ?? true) && $p['member_user_id']) {
            jcSessionNotify($this->db, $p['member_user_id'], 'Session cancelled',
                'Your session' . ($p['trainer_name'] !== '' ? " with {$p['trainer_name']}" : '') . " on {$when} was cancelled." . ($why !== '' ? " Reason: {$why}" : ''),
                $sid,
                ['to' => $p['member_email'], 'first' => $p['member_first'], 'kind' => 'cancelled',
                 'subject'  => 'Your training session on ' . date('M j', strtotime($session['session_date'])) . ' was cancelled',
                 'headline' => 'Session cancelled',
                 'intro'    => 'your training session was cancelled.',
                 'rows'     => array_filter(['Date' => date('l, F j, Y', strtotime($session['session_date'])),
                                             'Time' => jcAvailRangeLabel(substr($session['start_time'], 0, 5), substr($session['end_time'], 0, 5)),
                                             'Trainer' => $p['trainer_name'], 'Reason' => $why]),
                 'note'     => 'Your trainer will book your next session. Questions? Send your trainer a message or ask at the front desk.']);
        }
        if (!empty($notify['trainer']) && $p['trainer_user_id']) {
            jcSessionNotify($this->db, $p['trainer_user_id'], 'Session cancelled',
                "Branch management cancelled your session with {$p['member_name']} on {$when}." . ($why !== '' ? " Reason: {$why}" : ''), $sid);
        }
    }

    public function cancelSession($session_id, array $scope = [], $reason = '') {
        try {
            $this->db->beginTransaction();
            $res = $this->fetchSessionForUpdate($session_id, ['Scheduled', 'Confirmed'], $scope);
            if (isset($res['error'])) { $this->db->rollback(); return ['success' => false, 'message' => $res['error']]; }
            $session = $res['session'];

            $this->cancelSessionEffects($session, $reason, ['member' => true, 'trainer' => !isset($scope['trainer_id'])]);

            logActivity('CANCEL_SESSION', 'sessions', $session_id, ['status' => $session['status']], ['status' => 'Cancelled', 'reason' => $reason]);
            $this->db->commit();
            return ['success' => true, 'message' => 'Session cancelled. The member was notified.'];
        } catch (Exception $e) {
            $this->db->rollback();
            error_log('SessionService::cancelSession error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not cancel session.'];
        }
    }

    // ── Move a session to another date/time (same member, same trainer) ──
    // The new slot runs the same checks as any booking
    // (includes/booking_rules.php → jcSessionSlotError: not passed, inside
    // the trainer's hours that date — time off and branch date changes
    // included — free for trainer and member, the trainer's daily maximum),
    // with the trainer locked so two moves can't take the same time. Resets
    // a Confirmed session to Scheduled, clears the availability flag (see
    // includes/session_alerts.php), keeps trainer_capacity and a linked
    // workout_schedule row in step, and tells the member — plus the trainer
    // when branch staff moved it. $scope as for the other transitions.
    public function rescheduleSession($session_id, array $scope, $date, $start, $end) {
        require_once __DIR__ . '/booking_rules.php';
        $fail = function ($msg) { return ['success' => false, 'message' => $msg]; };
        $byTrainer = isset($scope['trainer_id']);

        try {
            $this->db->beginTransaction();
            $res = $this->fetchSessionForUpdate($session_id, ['Scheduled', 'Confirmed'], $scope);
            if (isset($res['error'])) { $this->db->rollback(); return $fail($res['error']); }
            $old = $res['session'];
            $tid = (int)$old['trainer_id'];
            if (!$tid || !jcBookingLockTrainer($this->db, $tid)) { $this->db->rollback(); return $fail('This session has no trainer.'); }
            $newStart = jcBookingTime($start); $newEnd = jcBookingTime($end);
            if ($old['session_date'] === $date && $old['start_time'] === $newStart && $old['end_time'] === $newEnd) {
                $this->db->rollback(); return $fail('The session is already booked for that time.');
            }
            $p = $this->sessionParties($old);
            $err = jcSessionSlotError($this->db, [
                'trainer_id' => $tid, 'member_id' => (int)$old['member_id'], 'date' => (string)$date, 'start' => (string)$start, 'end' => (string)$end,
                'exclude' => (int)$session_id, 'trainer_first' => $p['trainer_first'], 'member_first' => $p['member_first'],
                'for' => $byTrainer ? 'trainer' : 'staff', 'lock' => true,
            ]);
            if ($err) { $this->db->rollback(); return $fail($err); }

            $this->db->query("UPDATE sessions SET session_date = :d, start_time = :s, end_time = :e, status = 'Scheduled'"
                             . (jcSessionFlagReady($this->db) ? ', availability_flagged_at = NULL' : '') . " WHERE session_id = :sid")
                     ->bind(':d', $date)->bind(':s', $newStart)->bind(':e', $newEnd)->bind(':sid', $session_id)->execute();
            $this->db->query("UPDATE workout_schedule SET scheduled_date = :d WHERE session_id = :sid AND status = 'Scheduled'")
                     ->bind(':d', $date)->bind(':sid', $session_id)->execute();

            $new = array_merge($old, ['session_date' => $date, 'start_time' => $newStart, 'end_time' => $newEnd]);
            $weekOf = function ($x) { return date('Y-m-d', strtotime('monday this week', strtotime($x['session_date']))); };
            $hrsOf  = function ($x) { return max(1, round((strtotime($x['end_time']) - strtotime($x['start_time'])) / 3600)); };
            if ($weekOf($old) !== $weekOf($new) || $hrsOf($old) != $hrsOf($new)) {
                $this->decrementCapacityForSession($old);
                $this->db->query("INSERT INTO trainer_capacity (trainer_id, week_start_date, max_hours_per_week, current_booked_hours)
                                  VALUES (:tid, :wk, 40, :hrs)
                                  ON DUPLICATE KEY UPDATE current_booked_hours = current_booked_hours + :hrs2")
                         ->bind(':tid', $tid)->bind(':wk', $weekOf($new))->bind(':hrs', $hrsOf($new))->bind(':hrs2', $hrsOf($new))->execute();
            }

            $was = jcSessionWhen($old['session_date'], $old['start_time']);
            $now = jcSessionWhen($date, $newStart);
            jcSessionNotify($this->db, $p['member_user_id'], 'Session moved',
                "Your session with {$p['trainer_name']} on {$was} was moved to {$now}.", (int)$session_id,
                ['to' => $p['member_email'], 'first' => $p['member_first'], 'kind' => 'moved',
                 'subject'  => 'Your training session was moved to ' . date('D, M j', strtotime($date)) . ' at ' . jcAvailLabel(substr($newStart, 0, 5)),
                 'headline' => 'Your session has a new time',
                 'intro'    => "your training session with {$p['trainer_name']} was moved.",
                 'rows'     => ['New date' => date('l, F j, Y', strtotime($date)), 'New time' => jcAvailRangeLabel(substr($newStart, 0, 5), substr($newEnd, 0, 5)),
                                'Was' => $was, 'Trainer' => $p['trainer_name']],
                 'note'     => "Can't make the new time? Send your trainer a message."]);
            if (!$byTrainer) {
                jcSessionNotify($this->db, $p['trainer_user_id'], 'Session moved',
                    "Branch management moved your session with {$p['member_name']} from {$was} to {$now}.", (int)$session_id);
            }

            logActivity('RESCHEDULE_SESSION', 'sessions', $session_id,
                        ['session_date' => $old['session_date'], 'start_time' => $old['start_time'], 'end_time' => $old['end_time'], 'status' => $old['status']],
                        ['session_date' => $date, 'start_time' => $newStart, 'end_time' => $newEnd, 'status' => 'Scheduled']);
            $this->db->commit();
            return ['success' => true, 'message' => "Moved to {$now}. {$p['member_first']} was notified.", 'date' => $date];
        } catch (Exception $ex) {
            $this->db->rollback();
            error_log('SessionService::rescheduleSession error: ' . $ex->getMessage());
            return $fail('Could not move the session. Please try again.');
        }
    }

    /** Names, emails and user ids of a session's member and trainer, for notices. */
    private function sessionParties(array $session) {
        $r = $this->db->query("SELECT mu.user_id AS m_uid, mu.first_name AS m_first, mu.last_name AS m_last, mu.email AS m_email,
                                      tu.user_id AS t_uid, tu.first_name AS t_first, tu.last_name AS t_last
                               FROM members m
                               JOIN users mu ON mu.user_id = m.user_id
                               LEFT JOIN trainers t ON t.trainer_id = :tid
                               LEFT JOIN users tu ON tu.user_id = t.user_id
                               WHERE m.member_id = :mid")
                      ->bind(':tid', (int)($session['trainer_id'] ?? 0))->bind(':mid', (int)$session['member_id'])->single() ?: [];
        $d = function ($k) use ($r) { return html_entity_decode(trim((string)($r[$k] ?? '')), ENT_QUOTES, 'UTF-8'); };
        return [
            'member_user_id' => (int)($r['m_uid'] ?? 0), 'member_first' => $d('m_first'), 'member_email' => (string)($r['m_email'] ?? ''),
            'member_name' => trim($d('m_first') . ' ' . $d('m_last')) ?: 'the member',
            'trainer_user_id' => (int)($r['t_uid'] ?? 0), 'trainer_first' => $d('t_first') ?: 'The trainer',
            'trainer_name' => trim($d('t_first') . ' ' . $d('t_last')),
        ];
    }
}
