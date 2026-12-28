<?php
// ============================================================
// Booking rules — the checks a booking runs before it takes a slot, and
// rebooking a cancelled booking (BA Sessions → "Cancelled bookings" tab).
//
// Training session (trainer + member + date + start/end):
//   jcSessionSlotError()    the one validation, in this order:
//     valid date + times · 30 min – 4 h · start not passed · trainer active ·
//     inside the trainer's hours that date (includes/trainer_availability.php:
//     approved time off > branch "unavailable"/custom hours > weekly hours) ·
//     trainer free · member free (any session not Cancelled / No-Show
//     overlapping) · trainer's max sessions per day · the exact start not held
//     by another row (unique_booking = trainer, date, start — a Cancelled row
//     keeps holding its start time, and the INSERT/UPDATE would be refused).
//   jcBookingLockTrainer()  take it first inside the transaction: bookings of
//     one trainer then run one at a time, and with lock => true the overlap
//     reads are locking reads (latest data, gaps locked), so two requests
//     can't both pass the check for overlapping times.
// Venue booking (one venue per branch, 5 AM – midnight like the calendar):
//   jcVenueSlotError()      + jcBookingLockBranch()
//
// Rebooking — the cancelled row is reused, never copied: a new row at the
// same trainer/date/start would hit unique_booking, and a venue booking keeps
// its rental payments (includes/rental_payments.php). Eligible
// (jcRebookSessionBlock / jcRebookVenueBlock): cancelled, and booked for a
// date no more than JC_REBOOK_WINDOW_DAYS ago (or later). A session also
// needs the member's membership active and a trainer assigned and active —
// it is rebooked with the member's CURRENT trainer — and must not have been
// cancelled by a trainer change (cancel_member_trainer_sessions: the new
// trainer's sessions replace it). The new slot runs jcSessionSlotError /
// jcVenueSlotError, exactly like a new booking.
// ============================================================

require_once __DIR__ . '/trainer_availability.php';
require_once __DIR__ . '/session_alerts.php';   // jcSessionWhen(), jcSessionNotify(), jcSessionFlagReady()

const JC_REBOOK_WINDOW_DAYS = 30;
const JC_SESSION_MIN_MIN    = 30;    // shortest session, minutes
const JC_SESSION_MAX_MIN    = 240;   // longest session (4 h)
const JC_VENUE_EARLIEST     = '05:00';
const JC_VENUE_LATEST       = '24:00';
const JC_VENUE_MIN_MIN      = 30;
// Reasons the after_trainer_assignment trigger passes to cancel_member_trainer_sessions:
// the member's trainer was removed, or replaced (the new trainer's generated series replaces them)
const JC_REASSIGN_CANCEL    = ['Trainer unassigned from member', 'Member reassigned to a different trainer'];

// ── Small helpers ────────────────────────────────────────────────────────────
function jcBookingDec($s): string { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); }
function jcBookingValidDate($d): bool {
    $t = is_string($d) ? DateTime::createFromFormat('!Y-m-d', $d) : false;
    return $t && $t->format('Y-m-d') === $d;
}
/** 'HH:MM[:SS]' → 'HH:MM:SS' (24:00 allowed), or null. */
function jcBookingTime($t): ?string {
    $m = jcAvailMinutes((string)$t);
    return $m === null ? null : jcAvailHHMM($m) . ':00';
}
function jcBookingRollback($db): void {
    if ($db->getConnection()->inTransaction()) $db->rollback();
}
/** '9:00 AM – 10:00 AM' from two TIME values */
function jcBookingRange($start, $end): string {
    return jcAvailRangeLabel(substr((string)$start, 0, 5), substr((string)$end, 0, 5));
}

/** Serializes bookings of one trainer. Inside a transaction. Returns the trainer row, or null. */
function jcBookingLockTrainer($db, int $trainerId): ?array {
    $row = $db->query("SELECT trainer_id, user_id, branch_id, is_active, max_sessions_per_day FROM trainers WHERE trainer_id = :t FOR UPDATE")
              ->bind(':t', $trainerId)->single();
    return $row ?: null;
}
/** Serializes venue bookings of one branch. Inside a transaction. */
function jcBookingLockBranch($db, int $branchId): bool {
    return (bool)$db->query("SELECT branch_id FROM branches WHERE branch_id = :b FOR UPDATE")->bind(':b', $branchId)->single();
}

// ── Training sessions ────────────────────────────────────────────────────────
/**
 * null = the slot can be booked, else the reason to show.
 * $s: trainer_id, member_id (0 = skip the member check), date 'Y-m-d', start, end ('HH:MM'),
 *     exclude        session_id being moved / rebooked (its own row never conflicts)
 *     trainer_first, member_first   names for the wording
 *     for            'staff' (default: "Juan is …") | 'trainer' ("You are …")
 *     allow_outside  true = a day off / outside the hours is not an error (the trainer's own
 *                    scheduling warns instead); approved time off and a branch "unavailable"
 *                    date always are
 *     lock           true inside a transaction (after jcBookingLockTrainer): locking reads
 */
function jcSessionSlotError($db, array $s): ?string {
    $date = (string)($s['date'] ?? '');
    if (!jcBookingValidDate($date)) return 'Choose a valid date.';
    $a = jcAvailMinutes((string)($s['start'] ?? '')); $b = jcAvailMinutes((string)($s['end'] ?? ''));
    if ($a === null || $b === null) return 'Choose a start and end time.';
    if ($b <= $a)                   return 'The end time must be after the start time.';
    if ($b - $a < JC_SESSION_MIN_MIN || $b - $a > JC_SESSION_MAX_MIN) return 'A session can be 30 minutes to 4 hours long.';
    $start = jcAvailHHMM($a) . ':00'; $end = jcAvailHHMM($b) . ':00';
    if (strtotime("$date $start") < time()) return 'That time has already passed. Pick a later time.';

    $tid  = (int)($s['trainer_id'] ?? 0); $mid = (int)($s['member_id'] ?? 0); $ex = (int)($s['exclude'] ?? 0);
    $lock = !empty($s['lock']) ? ' FOR UPDATE' : '';
    $you  = ($s['for'] ?? 'staff') === 'trainer';
    $tn   = trim((string)($s['trainer_first'] ?? '')) ?: 'The trainer';
    $mn   = trim((string)($s['member_first'] ?? '')) ?: 'The member';
    $day  = date('D, M j', strtotime($date));
    $isT  = $you ? 'You are' : "{$tn} is";
    $hasT = $you ? 'You already have' : "{$tn} already has";
    $their = $you ? 'your' : "{$tn}'s";

    $t = $db->query("SELECT is_active, max_sessions_per_day FROM trainers WHERE trainer_id = :t")->bind(':t', $tid)->single();
    if (!$t)                    return 'Trainer not found.';
    if (!(int)$t['is_active'])  return $you ? 'Your trainer account is inactive.' : "{$tn} is no longer active.";

    // inside the trainer's hours that date
    $h = jcAvailForDate($db, $tid, $date);
    $why = $h['reason'] !== '' ? " ({$h['reason']})" : '';
    if ($h['state'] === 'timeoff') return "{$isT} on approved time off on {$day}.";
    if ($h['state'] === 'blocked') return ($you ? "Branch management marked you unavailable on {$day}" : "{$tn} is marked unavailable on {$day}") . $why . '.';
    if (empty($s['allow_outside'])) {
        if ($h['start'] === null)      return date('l', strtotime($date)) . " is {$their} day off. Pick a working day.";
        if (!jcAvailFits($h, $start, $end)) return "Pick a time inside {$their} hours on {$day}: " . jcAvailRangeLabel($h['start'], $h['end']) . '.';
    }

    // free for the trainer and the member
    $overlap = function (string $col, int $id) use ($db, $date, $start, $end, $ex, $lock) {
        return $db->query("SELECT start_time, end_time FROM sessions
                           WHERE $col = :id AND session_date = :d AND session_id <> :ex
                             AND status NOT IN ('Cancelled', 'No-Show')
                             AND start_time < :e AND end_time > :s
                           ORDER BY start_time LIMIT 1$lock")
                  ->bind(':id', $id)->bind(':d', $date)->bind(':ex', $ex)->bind(':s', $start)->bind(':e', $end)->single();
    };
    if ($o = $overlap('trainer_id', $tid))       return "{$hasT} a session from " . jcBookingRange($o['start_time'], $o['end_time']) . " on {$day}.";
    if ($mid && ($o = $overlap('member_id', $mid))) return "{$mn} already has a session from " . jcBookingRange($o['start_time'], $o['end_time']) . " on {$day}.";

    // the trainer's daily maximum
    $max = (int)($t['max_sessions_per_day'] ?? 0);
    if ($max > 0) {
        $n = (int)$db->query("SELECT COUNT(*) AS c FROM sessions
                              WHERE trainer_id = :t AND session_date = :d AND session_id <> :ex AND status NOT IN ('Cancelled', 'No-Show')$lock")
                     ->bind(':t', $tid)->bind(':d', $date)->bind(':ex', $ex)->single()['c'];
        if ($n >= $max) return "{$hasT} {$n} sessions on {$day}, " . ($you ? 'your' : 'their') . ' most in a day. Pick another date.';
    }

    // unique_booking (trainer, date, start) also counts cancelled / no-show rows
    $held = $db->query("SELECT status FROM sessions WHERE trainer_id = :t AND session_date = :d AND start_time = :s AND session_id <> :ex LIMIT 1$lock")
               ->bind(':t', $tid)->bind(':d', $date)->bind(':s', $start)->bind(':ex', $ex)->single();
    if ($held) {
        return 'An old ' . strtolower($held['status']) . " session still holds " . jcAvailLabel(jcAvailHHMM($a)) . " on {$day}, so that exact start time can't be reused. "
             . 'Try ' . jcAvailLabel(jcAvailHHMM($a + 15)) . '.';
    }
    return null;
}

/** The trainer's day for the rebook dialog: hours label + what is already booked (trainer and member). */
function jcSessionDayInfo($db, int $trainerId, int $memberId, string $date, int $exclude = 0): array {
    $h = jcAvailForDate($db, $trainerId, $date);
    $label = $h['state'] === 'timeoff' ? 'On approved time off'
           : ($h['state'] === 'blocked' ? 'Marked unavailable' . ($h['reason'] !== '' ? ' (' . $h['reason'] . ')' : '')
           : ($h['start'] === null ? 'Day off' : jcAvailRangeLabel($h['start'], $h['end']) . ($h['state'] === 'custom' ? ' (this date only)' : '')));
    $rows = $db->query("SELECT s.start_time, s.end_time, s.trainer_id, s.member_id, CONCAT(u.first_name, ' ', u.last_name) AS member_name
                        FROM sessions s
                        LEFT JOIN members m ON m.member_id = s.member_id
                        LEFT JOIN users u ON u.user_id = m.user_id
                        WHERE s.session_date = :d AND s.session_id <> :ex AND s.status NOT IN ('Cancelled', 'No-Show')
                          AND (s.trainer_id = :t OR s.member_id = :m)
                        ORDER BY s.start_time")
               ->bind(':d', $date)->bind(':ex', $exclude)->bind(':t', $trainerId)->bind(':m', $memberId)->resultSet();
    $busy = array_map(function ($r) use ($trainerId) {
        return ['start' => substr($r['start_time'], 0, 5), 'end' => substr($r['end_time'], 0, 5),
                'label' => jcBookingRange($r['start_time'], $r['end_time']),
                'who' => (int)$r['trainer_id'] === $trainerId ? jcBookingDec($r['member_name']) : 'member, other trainer'];
    }, $rows);
    return ['state' => $h['state'], 'start' => $h['start'], 'end' => $h['end'], 'hours' => $label,
            'bookable' => $h['start'] !== null && !in_array($h['state'], ['timeoff', 'blocked'], true), 'busy' => $busy];
}

// ── Venue bookings ───────────────────────────────────────────────────────────
/** null = the venue is free, else the reason. $lock inside a transaction (after jcBookingLockBranch). */
function jcVenueSlotError($db, int $branchId, string $date, string $start, string $end, int $exclude = 0, bool $lock = false): ?string {
    if (!jcBookingValidDate($date)) return 'Choose a valid date.';
    $a = jcAvailMinutes($start); $b = jcAvailMinutes($end);
    if ($a === null || $b === null) return 'Choose a start and end time.';
    if ($b <= $a) return 'End time must be after start time.';
    if ($a < jcAvailMinutes(JC_VENUE_EARLIEST) || $b > jcAvailMinutes(JC_VENUE_LATEST)) return 'Venue bookings run between 5:00 AM and midnight.';
    if ($b - $a < JC_VENUE_MIN_MIN) return 'A venue booking must be at least 30 minutes long.';
    $s = jcAvailHHMM($a) . ':00'; $e = jcAvailHHMM($b) . ':00';
    if (strtotime("$date $s") < time()) return 'That time has already passed. Pick a later date or time.';
    $o = $db->query("SELECT title, start_time, end_time FROM venue_bookings
                     WHERE branch_id = :b AND booking_date = :d AND status <> 'Cancelled' AND booking_id <> :ex
                       AND start_time < :e AND end_time > :s
                     ORDER BY start_time LIMIT 1" . ($lock ? ' FOR UPDATE' : ''))
            ->bind(':b', $branchId)->bind(':d', $date)->bind(':ex', $exclude)->bind(':s', $s)->bind(':e', $e)->single();
    if ($o) return 'The venue is already booked for "' . jcBookingDec($o['title']) . '" from ' . jcBookingRange($o['start_time'], $o['end_time'])
                 . ' on ' . date('D, M j', strtotime($date)) . '.';
    return null;
}

/** Active venue bookings of the branch on a date (the rebook dialog's "already booked" list). */
function jcVenueDayInfo($db, int $branchId, string $date, int $exclude = 0): array {
    $rows = $db->query("SELECT title, start_time, end_time FROM venue_bookings
                        WHERE branch_id = :b AND booking_date = :d AND status <> 'Cancelled' AND booking_id <> :ex ORDER BY start_time")
               ->bind(':b', $branchId)->bind(':d', $date)->bind(':ex', $exclude)->resultSet();
    return ['busy' => array_map(function ($r) {
        return ['start' => substr($r['start_time'], 0, 5), 'end' => substr($r['end_time'], 0, 5),
                'label' => jcBookingRange($r['start_time'], $r['end_time']), 'who' => jcBookingDec($r['title'])];
    }, $rows)];
}

// ── Rebooking: eligibility ───────────────────────────────────────────────────
function jcRebookCutoff(): string { return date('Y-m-d', strtotime('-' . JC_REBOOK_WINDOW_DAYS . ' days')); }

/**
 * SELECT list + joins for a cancelled-session row with what the rebook rules read (alias s;
 * scope by mu.branch_id like the calendar). Columns: session fields, member (m_first, m_last,
 * member_code, membership_status, membership_end_date, member_user_id, m_email), the session's
 * trainer (ot_*), the member's current trainer (cur_trainer_id, cur_trainer_active, ct_*).
 */
function jcRebookSessionSelect(): string {
    return "SELECT s.session_id, s.member_id, s.trainer_id, s.session_date, s.start_time, s.end_time, s.status, s.session_type,
                   s.cancellation_reason, s.notes, s.updated_at,
                   m.member_code, m.membership_status, m.membership_end_date,
                   mu.user_id AS member_user_id, mu.first_name AS m_first, mu.last_name AS m_last, mu.email AS m_email, mu.profile_photo AS m_photo,
                   ot.trainer_id AS ot_id, otu.first_name AS ot_first, otu.last_name AS ot_last,
                   m.primary_trainer_id AS cur_trainer_id, ct.is_active AS cur_trainer_active, ct.user_id AS ct_user_id,
                   ctu.first_name AS ct_first, ctu.last_name AS ct_last
            FROM sessions s
            JOIN members m   ON m.member_id = s.member_id
            JOIN users   mu  ON mu.user_id  = m.user_id
            LEFT JOIN trainers ot  ON ot.trainer_id = s.trainer_id
            LEFT JOIN users    otu ON otu.user_id   = ot.user_id
            LEFT JOIN trainers ct  ON ct.trainer_id = m.primary_trainer_id
            LEFT JOIN users    ctu ON ctu.user_id   = ct.user_id";
}

/** null when this cancelled session can be rebooked, else why not. $r: a jcRebookSessionSelect() row. */
function jcRebookSessionBlock(array $r): ?string {
    $first = jcBookingDec($r['m_first'] ?? '') ?: 'The member';
    if (($r['status'] ?? '') !== 'Cancelled') return 'Only a cancelled session can be rebooked.';
    if (in_array(jcBookingDec($r['cancellation_reason'] ?? ''), JC_REASSIGN_CANCEL, true)) return "Cancelled when {$first} changed trainers. The new trainer's sessions replace it.";
    if ($r['session_date'] < jcRebookCutoff()) return 'It was booked more than ' . JC_REBOOK_WINDOW_DAYS . ' days ago, too long to rebook.';
    $end = $r['membership_end_date'] ?? null;
    if (($r['membership_status'] ?? '') !== 'Active' || ($end && $end < date('Y-m-d'))) return "{$first}'s membership isn't active.";
    if (empty($r['cur_trainer_id'])) return "{$first} has no trainer assigned. Assign one first.";
    if (!(int)$r['cur_trainer_active']) return trim(jcBookingDec($r['ct_first']) . ' ' . jcBookingDec($r['ct_last'])) . ' is inactive. Assign another trainer first.';
    return null;
}

/** null when this cancelled venue booking can be rebooked, else why not. */
function jcRebookVenueBlock(array $b): ?string {
    if (($b['status'] ?? '') !== 'Cancelled') return 'Only a cancelled booking can be rebooked.';
    if ($b['booking_date'] < jcRebookCutoff()) return 'It was booked for more than ' . JC_REBOOK_WINDOW_DAYS . ' days ago, too long to rebook.';
    return null;
}

/** A date to offer in the rebook dialog: the original date if it is still ahead, else the same weekday next time round. */
function jcRebookSuggestDate(string $orig): string {
    $today = date('Y-m-d');
    if ($orig >= $today) return $orig;
    $d = date('Y-m-d', strtotime('next ' . date('l', strtotime($orig))));
    return $d > $today ? $d : date('Y-m-d', strtotime($today . ' +1 day'));
}

/** What the rebook dialog shows for a cancelled session (a jcRebookSessionSelect() row). */
function jcRebookSessionPayload(array $r): array {
    $cur  = trim(jcBookingDec($r['ct_first'] ?? '') . ' ' . jcBookingDec($r['ct_last'] ?? ''));
    $orig = trim(jcBookingDec($r['ot_first'] ?? '') . ' ' . jcBookingDec($r['ot_last'] ?? ''));
    return ['kind' => 'session', 'id' => (int)$r['session_id'],
            'name' => trim(jcBookingDec($r['m_first']) . ' ' . jcBookingDec($r['m_last'])), 'code' => jcBookingDec($r['member_code'] ?? ''),
            'was' => jcSessionWhen($r['session_date'], $r['start_time']) . ' – ' . jcAvailLabel(substr((string)$r['end_time'], 0, 5)),
            'date' => jcRebookSuggestDate($r['session_date']), 'start' => substr((string)$r['start_time'], 0, 5), 'end' => substr((string)$r['end_time'], 0, 5),
            'trainer' => $cur, 'was_trainer' => (int)($r['ot_id'] ?? 0) !== (int)($r['cur_trainer_id'] ?? 0) && $orig !== '' ? $orig : '',
            'reason' => jcBookingDec($r['cancellation_reason'] ?? '')];
}

/** What the rebook dialog shows for a cancelled venue booking. */
function jcRebookVenuePayload(array $b): array {
    return ['kind' => 'venue', 'id' => (int)$b['booking_id'], 'name' => jcBookingDec($b['title']), 'code' => jcBookingDec($b['booking_type']),
            'was' => jcSessionWhen($b['booking_date'], $b['start_time']) . ' – ' . jcAvailLabel(substr((string)$b['end_time'], 0, 5)),
            'date' => jcRebookSuggestDate($b['booking_date']), 'start' => substr((string)$b['start_time'], 0, 5), 'end' => substr((string)$b['end_time'], 0, 5),
            'organizer' => jcBookingDec($b['organizer'] ?? ''), 'reason' => jcBookingDec($b['cancel_reason'] ?? '')];
}

/** One cancelled session of the branch (member's branch), or null. FOR UPDATE locks only the session row. */
function jcRebookSessionRow($db, int $sessionId, int $branchId, bool $lock = false): ?array {
    if ($lock) {
        $own = $db->query("SELECT session_id FROM sessions WHERE session_id = :sid FOR UPDATE")->bind(':sid', $sessionId)->single();
        if (!$own) return null;
    }
    $row = $db->query(jcRebookSessionSelect() . " WHERE s.session_id = :sid AND mu.branch_id = :b")
              ->bind(':sid', $sessionId)->bind(':b', $branchId)->single();
    return $row ?: null;
}

// ── Rebooking: writes ────────────────────────────────────────────────────────
/**
 * Rebooks a cancelled session of the branch at a new slot with the member's current
 * trainer. Same checks as any booking (jcSessionSlotError, strict hours). The member is
 * told (in-app + email), and the trainer (in-app). Returns success, message, date.
 */
function jcRebookSession($db, int $sessionId, int $branchId, string $date, string $start, string $end, int $actorId, string $actorName): array {
    $fail = function ($m) { return ['success' => false, 'message' => $m]; };
    try {
        $db->beginTransaction();
        $r = jcRebookSessionRow($db, $sessionId, $branchId, true);
        if (!$r) { jcBookingRollback($db); return $fail('Session not found in your branch.'); }
        if ($why = jcRebookSessionBlock($r)) { jcBookingRollback($db); return $fail($why); }

        $tid = (int)$r['cur_trainer_id'];
        if (!jcBookingLockTrainer($db, $tid)) { jcBookingRollback($db); return $fail('Trainer not found.'); }
        $tFirst = jcBookingDec($r['ct_first']); $tName = trim($tFirst . ' ' . jcBookingDec($r['ct_last']));
        $mFirst = jcBookingDec($r['m_first']);  $mName = trim($mFirst . ' ' . jcBookingDec($r['m_last']));
        $err = jcSessionSlotError($db, ['trainer_id' => $tid, 'member_id' => (int)$r['member_id'], 'date' => $date, 'start' => $start, 'end' => $end,
                                        'exclude' => $sessionId, 'trainer_first' => $tFirst, 'member_first' => $mFirst, 'lock' => true]);
        if ($err) { jcBookingRollback($db); return $fail($err); }

        $newStart = jcBookingTime($start); $newEnd = jcBookingTime($end);
        $was    = jcSessionWhen($r['session_date'], $r['start_time']);
        $now    = jcSessionWhen($date, $newStart);
        $reason = jcBookingDec($r['cancellation_reason']);
        $line   = 'Rebooked ' . date('M j, Y') . ($actorName !== '' ? " by {$actorName}" : '') . " (was {$was}"
                . ($reason !== '' ? "; cancelled: {$reason}" : '') . ').';
        $db->query("UPDATE sessions SET trainer_id = :t, session_date = :d, start_time = :s, end_time = :e, status = 'Scheduled',
                           cancellation_reason = NULL, notes = CONCAT_WS('\n', NULLIF(notes, ''), :line)"
                   . (jcSessionFlagReady($db) ? ', availability_flagged_at = NULL' : '') . "
                    WHERE session_id = :sid AND status = 'Cancelled'")
           ->bind(':t', $tid)->bind(':d', $date)->bind(':s', $newStart)->bind(':e', $newEnd)->bind(':line', $line)->bind(':sid', $sessionId)->execute();
        if ($db->rowCount() !== 1) { jcBookingRollback($db); return $fail('This session was changed by someone else. Reload and try again.'); }
        $db->query("UPDATE workout_schedule SET scheduled_date = :d WHERE session_id = :sid AND status = 'Scheduled'")
           ->bind(':d', $date)->bind(':sid', $sessionId)->execute();

        // trainer_capacity: the cancel took these hours off; the rebooked week gets them back
        $hrs = max(1, round((strtotime($newEnd) - strtotime($newStart)) / 3600));
        $wk  = date('Y-m-d', strtotime('monday this week', strtotime($date)));
        $db->query("INSERT INTO trainer_capacity (trainer_id, week_start_date, max_hours_per_week, current_booked_hours)
                    VALUES (:t, :wk, 40, :h) ON DUPLICATE KEY UPDATE current_booked_hours = current_booked_hours + :h2")
           ->bind(':t', $tid)->bind(':wk', $wk)->bind(':h', $hrs)->bind(':h2', $hrs)->execute();

        $changed = (int)$r['trainer_id'] !== $tid && !empty($r['ot_id']);
        jcSessionNotify($db, (int)$r['member_user_id'], 'Session rebooked',
            "Your cancelled session ({$was}) is back on: {$now} with {$tName}.", $sessionId,
            ['to' => (string)$r['m_email'], 'first' => $mFirst, 'kind' => 'rebooked',
             'subject'  => 'Your training session is back on: ' . date('D, M j', strtotime($date)) . ' at ' . jcAvailLabel(substr($newStart, 0, 5)),
             'headline' => 'Your session is back on',
             'intro'    => "your cancelled training session was rebooked with {$tName}.",
             'rows'     => ['Date' => date('l, F j, Y', strtotime($date)), 'Time' => jcBookingRange($newStart, $newEnd),
                            'Trainer' => $tName, 'Was' => $was],
             'note'     => "Can't make it? Send your trainer a message or ask at the front desk."]);
        jcSessionNotify($db, (int)$r['ct_user_id'], 'Session rebooked',
            "Branch management rebooked a cancelled session with {$mName}: {$now}." . ($changed ? ' It was with another trainer before.' : ''), $sessionId);

        logActivity('REBOOK_SESSION', 'sessions', $sessionId,
                    ['status' => 'Cancelled', 'trainer_id' => (int)$r['trainer_id'], 'session_date' => $r['session_date'],
                     'start_time' => $r['start_time'], 'end_time' => $r['end_time'], 'cancellation_reason' => $reason],
                    ['status' => 'Scheduled', 'trainer_id' => $tid, 'session_date' => $date, 'start_time' => $newStart, 'end_time' => $newEnd]);
        $db->commit();
        return ['success' => true, 'date' => $date, 'message' => "Rebooked for {$now} with {$tFirst}. {$mFirst} was notified."];
    } catch (Exception $e) {
        jcBookingRollback($db);
        error_log('jcRebookSession error: ' . $e->getMessage());
        return $fail('Could not rebook the session. Please try again.');
    }
}

/** Rebooks a cancelled venue booking of the branch at a new slot. Payments stay with it. */
function jcRebookVenue($db, int $bookingId, int $branchId, string $date, string $start, string $end, int $actorId): array {
    $fail = function ($m) { return ['success' => false, 'message' => $m]; };
    try {
        $db->beginTransaction();
        jcBookingLockBranch($db, $branchId);
        $b = $db->query("SELECT * FROM venue_bookings WHERE booking_id = :id AND branch_id = :b FOR UPDATE")
                ->bind(':id', $bookingId)->bind(':b', $branchId)->single();
        if (!$b) { jcBookingRollback($db); return $fail('Booking not found in your branch.'); }
        if ($why = jcRebookVenueBlock($b)) { jcBookingRollback($db); return $fail($why); }
        if ($err = jcVenueSlotError($db, $branchId, $date, $start, $end, $bookingId, true)) { jcBookingRollback($db); return $fail($err); }

        $s = jcBookingTime($start); $e = jcBookingTime($end);
        $db->query("UPDATE venue_bookings SET status = 'Scheduled', booking_date = :d, start_time = :s, end_time = :e, rebooked_at = NOW(), rebooked_by = :u
                    WHERE booking_id = :id AND status = 'Cancelled'")
           ->bind(':d', $date)->bind(':s', $s)->bind(':e', $e)->bind(':u', $actorId)->bind(':id', $bookingId)->execute();
        if ($db->rowCount() !== 1) { jcBookingRollback($db); return $fail('This booking was changed by someone else. Reload and try again.'); }
        logActivity('REBOOK_VENUE_BOOKING', 'venue_bookings', $bookingId,
                    ['status' => 'Cancelled', 'booking_date' => $b['booking_date'], 'start_time' => $b['start_time'], 'end_time' => $b['end_time']],
                    ['status' => 'Scheduled', 'booking_date' => $date, 'start_time' => $s, 'end_time' => $e]);
        $db->commit();
        return ['success' => true, 'date' => $date,
                'message' => '"' . jcBookingDec($b['title']) . '" is rebooked for ' . date('D, M j', strtotime($date)) . ', ' . jcBookingRange($s, $e) . '.'];
    } catch (Exception $e) {
        jcBookingRollback($db);
        error_log('jcRebookVenue error: ' . $e->getMessage());
        return $fail('Could not rebook this booking. Please try again.');
    }
}
