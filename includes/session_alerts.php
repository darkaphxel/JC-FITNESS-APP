<?php
// ============================================================
// Session alerts: booked sessions the trainer can't keep.
//
// A Scheduled/Confirmed session coming up needs attention when its trainer
// won't be available for it any more:
//   timeoff  approved time off covers the date          always an alert
//   blocked  branch marked the trainer unavailable       always an alert
//   off      the date is no longer a working day         alert when flagged
//   outside  the session is outside that day's hours     alert when flagged
// "Flagged" = sessions.availability_flagged_at, set when branch staff saved
// an hours change that left the session outside and chose to keep it
// (migrations/2026_10_session_availability_alerts.sql). A trainer may book
// outside their hours on purpose (the schedule form warns and allows it);
// that alone is not an alert.
//
// Detection is live (same rules as includes/trainer_availability.php), so an
// alert clears by itself once the session is moved, cancelled, or the hours
// change back.
//
// Shown on: trainer dashboard + Schedule Calendar, member dashboard + My
// Schedule. Raised (in-app + member email) when the change is saved: BA
// hours/date changes (trainer_availability_ajax.php) and time-off approval
// (sessions_ajax.php); cancel and move notices come from SessionService.
// ============================================================

require_once __DIR__ . '/trainer_availability.php';

const JC_SESSION_ALERT_DAYS = 90; // how far ahead the alert panels look

/** true once migrations/2026_10_session_availability_alerts.sql has run on this database */
function jcSessionFlagReady($db): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)$db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sessions'
                                         AND COLUMN_NAME = 'availability_flagged_at'")->single();
        } catch (Exception $e) { $ready = false; }
    }
    return $ready;
}

/** timeoff | blocked | off | outside — or null when the session fits the trainer's day. */
function jcSessionConflictCode(array $resolved, $start, $end): ?string {
    if ($resolved['state'] === 'timeoff' || $resolved['state'] === 'blocked') return $resolved['state'];
    if ($resolved['start'] === null) return 'off';
    return jcAvailFits($resolved, $start, $end) ? null : 'outside';
}

/**
 * Upcoming sessions that need attention (see top), soonest first.
 * $scope, one of: ['trainer_id' => int] | ['member_id' => int] | ['branch_id' => int]
 *                 | ['session_ids' => int[]] (no look-ahead limit)
 * $opts: 'days' look-ahead (default JC_SESSION_ALERT_DAYS);
 *        'any' => true counts unflagged off/outside too (used right after a
 *        change, to describe the sessions it affected).
 * Row: session_id, date, start, end (HH:MM), status, code, hard, flagged,
 *      note (time-off / branch reason — staff and trainer only, never shown
 *      to members), hours (that day's hours label or null), member_id,
 *      member_user_id, member_name, member_first, member_email, trainer_id,
 *      trainer_user_id, trainer_name, trainer_first.
 */
function jcSessionAlerts($db, array $scope, array $opts = []): array {
    $today = date('Y-m-d');
    $where = ["s.status IN ('Scheduled','Confirmed')", 's.trainer_id IS NOT NULL',
              '(s.session_date > :today OR (s.session_date = :today2 AND s.end_time > :now))'];
    $bind  = [':today' => $today, ':today2' => $today, ':now' => date('H:i:s')];
    if (isset($scope['session_ids'])) {
        $where[] = 's.session_id IN (' . jcAvailIdList((array)$scope['session_ids']) . ')';
    } else {
        $where[] = 's.session_date <= :until';
        $bind[':until'] = date('Y-m-d', strtotime('+' . (int)($opts['days'] ?? JC_SESSION_ALERT_DAYS) . ' days'));
        if (isset($scope['trainer_id']))    { $where[] = 's.trainer_id = :sc'; $bind[':sc'] = (int)$scope['trainer_id']; }
        elseif (isset($scope['member_id'])) { $where[] = 's.member_id = :sc';  $bind[':sc'] = (int)$scope['member_id']; }
        elseif (isset($scope['branch_id'])) { $where[] = 't.branch_id = :sc';  $bind[':sc'] = (int)$scope['branch_id']; }
        else return [];
    }
    $flag = jcSessionFlagReady($db) ? 's.availability_flagged_at' : 'NULL';
    $q = $db->query("SELECT s.session_id, s.session_date, s.start_time, s.end_time, s.status, s.member_id, s.trainer_id,
                            $flag AS flagged_at,
                            mu.user_id AS member_user_id, mu.first_name AS m_first, mu.last_name AS m_last, mu.email AS m_email,
                            tu.user_id AS trainer_user_id, tu.first_name AS t_first, tu.last_name AS t_last
                     FROM sessions s
                     JOIN members  m  ON m.member_id = s.member_id
                     JOIN users    mu ON mu.user_id  = m.user_id
                     JOIN trainers t  ON t.trainer_id = s.trainer_id
                     JOIN users    tu ON tu.user_id  = t.user_id
                     WHERE " . implode(' AND ', $where) . "
                     ORDER BY s.session_date, s.start_time");
    foreach ($bind as $k => $v) $q->bind($k, $v);
    $rows = $q->resultSet();
    if (!$rows) return [];

    $tids = array_values(array_unique(array_map('intval', array_column($rows, 'trainer_id'))));
    $from = $rows[0]['session_date']; $to = end($rows)['session_date'];
    $week = jcAvailWeekly($db, $tids);
    $ovs  = jcAvailOverrides($db, $tids, $from, $to);
    $tos  = jcAvailTimeOff($db, $tids, $from, $to);
    $dec  = function ($s) { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); };

    $out = [];
    foreach ($rows as $r) {
        $tid = (int)$r['trainer_id']; $d = $r['session_date'];
        $res  = jcAvailResolve($week[$tid] ?? [], $ovs[$tid][$d] ?? null, $tos[$tid] ?? [], $d);
        $code = jcSessionConflictCode($res, $r['start_time'], $r['end_time']);
        if ($code === null) continue;
        $hard = $code === 'timeoff' || $code === 'blocked';
        $flagged = $r['flagged_at'] !== null;
        if (!$hard && !$flagged && empty($opts['any'])) continue;
        $out[] = [
            'session_id' => (int)$r['session_id'], 'date' => $d,
            'start' => substr($r['start_time'], 0, 5), 'end' => substr($r['end_time'], 0, 5), 'status' => $r['status'],
            'code' => $code, 'hard' => $hard, 'flagged' => $flagged,
            'note'  => (string)$res['reason'],
            'hours' => $res['start'] !== null ? jcAvailRangeLabel($res['start'], $res['end']) : null,
            'member_id' => (int)$r['member_id'], 'member_user_id' => (int)$r['member_user_id'],
            'member_name' => trim($dec($r['m_first']) . ' ' . $dec($r['m_last'])) ?: 'Member',
            'member_first' => $dec($r['m_first']), 'member_email' => (string)$r['m_email'],
            'trainer_id' => $tid, 'trainer_user_id' => (int)$r['trainer_user_id'],
            'trainer_name' => trim($dec($r['t_first']) . ' ' . $dec($r['t_last'])) ?: 'your trainer',
            'trainer_first' => $dec($r['t_first']) ?: 'Your trainer',
        ];
    }
    return $out;
}

/** Upcoming Scheduled/Confirmed sessions of one trainer between two dates: [['session_id','date','start','end','member']] */
function jcSessionsBooked($db, int $trainerId, string $from, string $to): array {
    $today = date('Y-m-d');
    $rows = $db->query("SELECT s.session_id, s.session_date, s.start_time, s.end_time,
                               CONCAT(u.first_name, ' ', u.last_name) AS member_name
                        FROM sessions s
                        JOIN members m ON m.member_id = s.member_id
                        JOIN users   u ON u.user_id   = m.user_id
                        WHERE s.trainer_id = :tid AND s.status IN ('Scheduled','Confirmed')
                          AND s.session_date BETWEEN :f AND :t
                          AND (s.session_date > :today OR (s.session_date = :today2 AND s.end_time > :now))
                        ORDER BY s.session_date, s.start_time")
               ->bind(':tid', $trainerId)->bind(':f', $from)->bind(':t', $to)
               ->bind(':today', $today)->bind(':today2', $today)->bind(':now', date('H:i:s'))->resultSet();
    return array_map(function ($r) {
        return ['session_id' => (int)$r['session_id'], 'date' => $r['session_date'], 'start' => substr($r['start_time'], 0, 5),
                'end' => substr($r['end_time'], 0, 5), 'member' => html_entity_decode(trim((string)$r['member_name']), ENT_QUOTES, 'UTF-8') ?: 'Member'];
    }, $rows);
}

// ── Wording ──────────────────────────────────────────────────────────────────
/** 'Mon, Oct 6 · 9:00 AM' */
function jcSessionWhen(string $date, $start): string {
    return date('D, M j', strtotime($date)) . ' · ' . jcAvailLabel(substr((string)$start, 0, 5));
}

/** 'Oct 6', 'Oct 6–8', 'Oct 30 – Nov 2' (', 2027' added when it isn't this year) */
function jcSessionDateRange(string $from, string $to): string {
    $a = strtotime($from); $b = strtotime($to);
    $y = date('Y', $b) !== date('Y') ? ', ' . date('Y', $b) : '';
    if ($from === $to) return date('M j', $a) . $y;
    if (date('Y-m', $a) === date('Y-m', $b)) return date('M j', $a) . '–' . date('j', $b) . $y;
    return date('M j', $a) . ' – ' . date('M j', $b) . $y;
}

/** Why the session can't go ahead as booked. $for: 'trainer' (you…) | 'member' | 'staff'. */
function jcSessionAlertWhy(array $a, string $for): string {
    $name = $for === 'member' ? $a['trainer_first'] : $a['trainer_name'];
    $note = $a['note'] !== '' ? " ({$a['note']})" : '';
    $day  = date('l', strtotime($a['date']));
    switch ($a['code']) {
        case 'timeoff':
            if ($for === 'trainer') return "You're on approved time off";
            return $for === 'member' ? "{$name} is on leave that day" : "{$name} is on approved time off";
        case 'blocked':
            if ($for === 'trainer') return "Branch marked you unavailable{$note}";
            return $for === 'member' ? "{$name} isn't available that day" : "{$name} is marked unavailable{$note}";
        case 'off':
            if ($for === 'trainer') return "{$day} is no longer one of your working days";
            return $for === 'member' ? "{$name} no longer works on {$day}s" : "{$day} is now {$name}'s day off";
        default: // outside
            if ($for === 'trainer') return "Outside your hours that day ({$a['hours']})";
            return $for === 'member' ? "It's outside {$name}'s hours that day ({$a['hours']})" : "Outside {$name}'s hours ({$a['hours']})";
    }
}

// ── Notices ──────────────────────────────────────────────────────────────────
/**
 * One notice about one session: in-app (reference_type 'session' — "View
 * schedule" for members, "Open calendar" for trainers), plus an email when
 * $email is given and email is on in Settings.
 * $email: to, first, kind (attention|moved|cancelled), subject, headline, intro, rows, note
 */
function jcSessionNotify($db, int $userId, string $subject, string $message, int $sessionId, ?array $email = null): void {
    if ($userId <= 0) return;
    $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                VALUES (:u, 'In-App', :s, :m, 'session', :r, 'Pending', NOW())")
       ->bind(':u', $userId)->bind(':s', $subject)->bind(':m', $message)->bind(':r', $sessionId)->execute();
    if (!$email || empty($email['to']) || !function_exists('queueEmail')) return;
    try {
        queueEmail($email['to'], $email['subject'] ?? $subject,
            renderSessionAlertEmail($email['first'] ?? '', $email['kind'] ?? '', $email['headline'] ?? $subject,
                                    $email['intro'] ?? $message, $email['rows'] ?? [], $email['note'] ?? ''));
    } catch (Exception $e) {
        error_log('jcSessionNotify email: ' . $e->getMessage());
    }
}

/** The trainer's one-line list of sessions for a summary notice: "Mon, Oct 6 · 9:00 AM with Ana Cruz; …" */
function jcSessionListText(array $alerts, int $max = 6): string {
    $lines = array_map(function ($a) { return jcSessionWhen($a['date'], $a['start']) . ' with ' . $a['member_name']; }, array_slice($alerts, 0, $max));
    return implode('; ', $lines) . (count($alerts) > $max ? ' and ' . (count($alerts) - $max) . ' more' : '');
}

/**
 * Tell each member (in-app + email) that their trainer can't make a booked
 * session and will pick a new time, and give each trainer one summary.
 * $alerts: jcSessionAlerts(…, ['any' => true]) rows. $trainerCause: what
 * changed, for the trainer ("Your time off Oct 6–8 was approved").
 */
function jcSessionAlertsAnnounce($db, array $alerts, string $trainerCause): void {
    $byTrainer = [];
    foreach ($alerts as $a) {
        $why = jcSessionAlertWhy($a, 'member');
        jcSessionNotify($db, $a['member_user_id'], 'Your session needs a new time',
            "Your session with {$a['trainer_name']} on " . jcSessionWhen($a['date'], $a['start']) . " can't go ahead as booked. {$why}. "
            . "Your trainer will pick a new time and you'll be notified.",
            $a['session_id'],
            ['to' => $a['member_email'], 'first' => $a['member_first'], 'kind' => 'attention',
             'subject'  => 'Your training session on ' . date('M j', strtotime($a['date'])) . ' needs a new time',
             'headline' => 'Your session needs a new time',
             'intro'    => "your training session with {$a['trainer_name']} can't go ahead as booked.",
             'rows'     => ['Date' => date('l, F j, Y', strtotime($a['date'])), 'Time' => jcAvailRangeLabel($a['start'], $a['end']),
                            'Trainer' => $a['trainer_name'], 'Why' => $why],
             'note'     => "Your trainer will pick a new time and you'll get a notification. If a particular time suits you, send your trainer a message."]);
        $byTrainer[$a['trainer_id']][] = $a;
    }
    foreach ($byTrainer as $list) {
        $n = count($list);
        jcSessionNotify($db, $list[0]['trainer_user_id'], $n === 1 ? '1 booked session needs a new time' : "{$n} booked sessions need a new time",
            "{$trainerCause}. Affected: " . jcSessionListText($list) . '. Your members were notified. Move or cancel these from your Schedule Calendar.',
            $list[0]['session_id']);
    }
}

/**
 * After a change is saved (inside the caller's transaction): handle the booked
 * sessions it affected.
 *   'keep'   they stay booked: flag the ones now outside the hours, tell the
 *            members and the trainer (the alert panels show them until the
 *            trainer moves or cancels them)
 *   'cancel' cancel them; each member is told why, the trainer gets a summary
 * Returns how many sessions were handled.
 */
function jcSessionResolveAffected($db, array $sessionIds, string $resolution, string $trainerCause): int {
    $alerts = $sessionIds ? jcSessionAlerts($db, ['session_ids' => $sessionIds], ['any' => true]) : [];
    if (!$alerts) return 0;
    if ($resolution !== 'cancel') {
        $soft = array_filter($alerts, function ($a) { return !$a['hard']; });
        if ($soft && jcSessionFlagReady($db)) {
            $db->query("UPDATE sessions SET availability_flagged_at = NOW() WHERE session_id IN (" . jcAvailIdList(array_column($soft, 'session_id')) . ")")->execute();
        }
        jcSessionAlertsAnnounce($db, $alerts, $trainerCause);
        return count($alerts);
    }

    require_once __DIR__ . '/SessionService.php';
    $svc = new SessionService();
    $byTrainer = [];
    foreach ($alerts as $a) {
        $svc->cancelSessionEffects([
            'session_id' => $a['session_id'], 'member_id' => $a['member_id'], 'trainer_id' => $a['trainer_id'], 'status' => $a['status'],
            'session_date' => $a['date'], 'start_time' => $a['start'] . ':00', 'end_time' => $a['end'] . ':00',
        ], jcSessionAlertWhy($a, 'member'), ['member' => true, 'trainer' => false]);
        $byTrainer[$a['trainer_id']][] = $a;
    }
    foreach ($byTrainer as $list) {
        $n = count($list);
        jcSessionNotify($db, $list[0]['trainer_user_id'], $n === 1 ? '1 booked session was cancelled' : "{$n} booked sessions were cancelled",
            "{$trainerCause}. Cancelled: " . jcSessionListText($list) . '. Your members were told why.',
            $list[0]['session_id']);
    }
    return count($alerts);
}
