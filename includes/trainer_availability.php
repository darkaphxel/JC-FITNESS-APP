<?php
// ============================================================
// Trainer availability — the ONE place for its rules, reads and writes.
//
// Model (migrations/2026_10_trainer_availability_rules.sql):
//   trainer_availability   weekly hours: one window per trainer per weekday
//                          (no row = day off). Set by branch staff only.
//   trainer_special_hours  one date: custom hours, or unavailable (is_available 0)
//   trainer_timeoff_requests / trainer_leaves  time off (Approved blocks the date)
//
// What a trainer can be booked for on a date (jcAvailResolve):
//   approved time off  >  date override  >  weekly hours  >  day off
//
// Users: BA Trainer Availability page + its ajax, the PM's Add Trainer
// (initial hours, includes/trainer_add.php), trainer My Availability, the
// trainer's "schedule session" check and calendar hints.
// ============================================================

const JC_AVAIL_DAYS          = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const JC_AVAIL_EARLIEST      = '05:00';   // first start time offered
const JC_AVAIL_LATEST        = '24:00';   // last end time offered (midnight, stored as 24:00:00)
const JC_AVAIL_STEP_MIN      = 30;        // times move in 30-minute steps
const JC_AVAIL_MIN_SHIFT_MIN = 60;        // a window must fit at least one 1-hour session
const JC_AVAIL_MAX_SHIFT_MIN = 720;       // 12 hours per day at most

// ── Time helpers ─────────────────────────────────────────────────────────────
/** 'HH:MM' or 'HH:MM:SS' → minutes since midnight ('24:00' → 1440); null if malformed. */
function jcAvailMinutes($t): ?int {
    if (!is_string($t) || !preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($t), $m)) return null;
    $h = (int)$m[1]; $i = (int)$m[2];
    if ($i > 59 || $h > 24 || ($h === 24 && $i !== 0)) return null;
    return $h * 60 + $i;
}
/** minutes → 'HH:MM' (1440 → '24:00') */
function jcAvailHHMM(int $min): string {
    return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
}
/** 'HH:MM' → '8:00 AM' ('24:00' → '12:00 AM') */
function jcAvailLabel($t): string {
    $m = jcAvailMinutes((string)$t);
    if ($m === null) return '—';
    $h = intdiv($m, 60) % 24; $i = $m % 60;
    return (($h % 12) ?: 12) . ':' . sprintf('%02d', $i) . ' ' . ($h < 12 ? 'AM' : 'PM');
}
/** '8:00 AM – 5:00 PM' */
function jcAvailRangeLabel($start, $end): string {
    return jcAvailLabel($start) . ' – ' . jcAvailLabel($end);
}
/** Compact, for small cells: '8 AM–5 PM', '9 AM–1:30 PM', '8–11 AM' (same rule as jcAvailEditor.range(…, true)) */
function jcAvailRangeShort($start, $end): string {
    $a = str_replace(':00 ', ' ', jcAvailLabel($start)); $b = str_replace(':00 ', ' ', jcAvailLabel($end));
    return (substr($a, -2) === substr($b, -2) ? substr($a, 0, -3) : $a) . '–' . $b;
}
/** Window length in hours (8.5) */
function jcAvailHours($start, $end): float {
    $a = jcAvailMinutes((string)$start); $b = jcAvailMinutes((string)$end);
    return ($a === null || $b === null || $b <= $a) ? 0.0 : round(($b - $a) / 60, 2);
}
/** Every selectable time: ['05:00' => '5:00 AM', …, '24:00' => '12:00 AM (midnight)'] */
function jcAvailTimeOptions(): array {
    $out = [];
    for ($m = jcAvailMinutes(JC_AVAIL_EARLIEST); $m <= jcAvailMinutes(JC_AVAIL_LATEST); $m += JC_AVAIL_STEP_MIN) {
        $out[jcAvailHHMM($m)] = $m === 1440 ? '12:00 AM (midnight)' : jcAvailLabel(jcAvailHHMM($m));
    }
    return $out;
}
/** Rules for the browser (the same checks run again on the server). */
function jcAvailRulesForJs(): array {
    return [
        'days' => JC_AVAIL_DAYS, 'earliest' => JC_AVAIL_EARLIEST, 'latest' => JC_AVAIL_LATEST,
        'step' => JC_AVAIL_STEP_MIN, 'minShift' => JC_AVAIL_MIN_SHIFT_MIN, 'maxShift' => JC_AVAIL_MAX_SHIFT_MIN,
        'times' => jcAvailTimeOptions(),
    ];
}

// ── Validation ───────────────────────────────────────────────────────────────
/** null when the window is allowed, otherwise the message to show. $what: "Monday", "Oct 6"… */
function jcAvailValidateWindow($start, $end, string $what = ''): ?string {
    $p = $what !== '' ? $what . ': ' : '';
    $a = jcAvailMinutes((string)$start); $b = jcAvailMinutes((string)$end);
    if ($a === null || $b === null)                         return $p . 'choose a start and end time.';
    $lo = jcAvailMinutes(JC_AVAIL_EARLIEST); $hi = jcAvailMinutes(JC_AVAIL_LATEST);
    if ($a < $lo || $b > $hi)                              return $p . 'hours must be between ' . jcAvailLabel(JC_AVAIL_EARLIEST) . ' and 12:00 AM (midnight).';
    if ($a % JC_AVAIL_STEP_MIN || $b % JC_AVAIL_STEP_MIN)  return $p . 'times must be on the hour or half hour.';
    if ($b <= $a)                                           return $p . 'end time must be after the start time.';
    if ($b - $a < JC_AVAIL_MIN_SHIFT_MIN)                   return $p . 'a shift must be at least 1 hour (one session).';
    if ($b - $a > JC_AVAIL_MAX_SHIFT_MIN)                   return $p . 'a shift can be at most 12 hours.';
    return null;
}

/**
 * Posted week → clean days. Input: $in[Day] = ['on' => '1', 'start' => 'HH:MM', 'end' => 'HH:MM'].
 * Returns ['ok', 'message', 'days' => [Day => ['start','end']]] — days off are left out.
 */
function jcAvailParseWeek($in, bool $requireOne = true): array {
    $days = [];
    $in = is_array($in) ? $in : [];
    foreach (JC_AVAIL_DAYS as $day) {
        $row = $in[$day] ?? null;
        if (!is_array($row) || empty($row['on'])) continue;
        $start = (string)($row['start'] ?? ''); $end = (string)($row['end'] ?? '');
        if ($err = jcAvailValidateWindow($start, $end, $day)) return ['ok' => false, 'message' => $err, 'days' => []];
        $days[$day] = ['start' => jcAvailHHMM(jcAvailMinutes($start)), 'end' => jcAvailHHMM(jcAvailMinutes($end))];
    }
    if ($requireOne && !$days) return ['ok' => false, 'message' => 'Set at least one working day.', 'days' => []];
    return ['ok' => true, 'message' => '', 'days' => $days];
}

/** Readable week, consecutive days with the same hours grouped: ['Mon–Fri 8:00 AM – 5:00 PM', 'Sat 9:00 AM – 1:30 PM'] */
function jcAvailWeekText(array $days): array {
    $runs = []; $run = null;
    foreach (JC_AVAIL_DAYS as $i => $day) {
        $w = $days[$day] ?? null;
        $key = $w ? $w['start'] . '-' . $w['end'] : null;
        if ($run !== null && $key === $run['key']) { $run['to'] = $i; continue; }
        if ($run !== null && $run['key'] !== null) $runs[] = $run;
        $run = ['key' => $key, 'from' => $i, 'to' => $i, 'w' => $w];
    }
    if ($run !== null && $run['key'] !== null) $runs[] = $run;
    return array_map(function ($r) {
        $a = substr(JC_AVAIL_DAYS[$r['from']], 0, 3); $b = substr(JC_AVAIL_DAYS[$r['to']], 0, 3);
        $span = $r['from'] === $r['to'] ? $a : ($r['to'] - $r['from'] === 1 ? "{$a} & {$b}" : "{$a}–{$b}");
        return $span . ' ' . jcAvailRangeLabel($r['w']['start'], $r['w']['end']);
    }, $runs);
}

/** ['days' => 5, 'hours' => 52.0, 'rest_day' => bool] */
function jcAvailWeekSummary(array $days): array {
    $h = 0.0;
    foreach ($days as $w) $h += jcAvailHours($w['start'], $w['end']);
    return ['days' => count($days), 'hours' => round($h, 1), 'rest_day' => count($days) < 7];
}

// ── Reads ────────────────────────────────────────────────────────────────────
function jcAvailIdList(array $ids): string {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    return $ids ? implode(',', $ids) : '0';
}

/** [trainer_id => [Day => ['start' => 'HH:MM', 'end' => 'HH:MM']]] in weekday order. */
function jcAvailWeekly($db, array $trainerIds): array {
    $rows = $db->query("SELECT trainer_id, day_of_week, MIN(start_time) AS s, MAX(end_time) AS e
                        FROM trainer_availability
                        WHERE trainer_id IN (" . jcAvailIdList($trainerIds) . ") AND is_available = 1
                        GROUP BY trainer_id, day_of_week")->resultSet();
    $out = [];
    foreach ($rows as $r) $out[(int)$r['trainer_id']][$r['day_of_week']] = ['start' => substr($r['s'], 0, 5), 'end' => substr($r['e'], 0, 5)];
    foreach ($out as $tid => $days) {
        uksort($days, function ($a, $b) { return array_search($a, JC_AVAIL_DAYS) <=> array_search($b, JC_AVAIL_DAYS); });
        $out[$tid] = $days;
    }
    return $out;
}

/** [trainer_id => [Y-m-d => ['available' => bool, 'start', 'end', 'reason', 'by']]] */
function jcAvailOverrides($db, array $trainerIds, string $from, string $to): array {
    $rows = $db->query("SELECT sh.trainer_id, sh.special_date, sh.start_time, sh.end_time, sh.is_available, sh.reason,
                               CONCAT(u.first_name, ' ', u.last_name) AS by_name
                        FROM trainer_special_hours sh
                        LEFT JOIN users u ON u.user_id = sh.created_by
                        WHERE sh.trainer_id IN (" . jcAvailIdList($trainerIds) . ")
                          AND sh.special_date BETWEEN :f AND :t")
               ->bind(':f', $from)->bind(':t', $to)->resultSet();
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['trainer_id']][$r['special_date']] = [
            'available' => (int)$r['is_available'] === 1 && $r['start_time'] !== null && $r['end_time'] !== null,
            'start'     => $r['start_time'] !== null ? substr($r['start_time'], 0, 5) : null,
            'end'       => $r['end_time'] !== null ? substr($r['end_time'], 0, 5) : null,
            'reason'    => html_entity_decode((string)($r['reason'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'by'        => html_entity_decode(trim((string)($r['by_name'] ?? '')), ENT_QUOTES, 'UTF-8'),
        ];
    }
    return $out;
}

/** [trainer_id => [['from','to','status' (Approved|Pending),'reason']]] — requests + leaves overlapping the range. */
function jcAvailTimeOff($db, array $trainerIds, string $from, string $to): array {
    $in = jcAvailIdList($trainerIds);
    $out = [];
    $rows = $db->query("SELECT trainer_id, start_date, end_date, status, reason FROM trainer_timeoff_requests
                        WHERE trainer_id IN ($in) AND status IN ('Approved','Pending')
                          AND end_date >= :f AND start_date <= :t")
               ->bind(':f', $from)->bind(':t', $to)->resultSet();
    foreach ($rows as $r) $out[(int)$r['trainer_id']][] = ['from' => $r['start_date'], 'to' => $r['end_date'], 'status' => $r['status'],
                                                            'reason' => html_entity_decode((string)($r['reason'] ?? ''), ENT_QUOTES, 'UTF-8')];
    try {
        $rows = $db->query("SELECT trainer_id, start_date, end_date, status, leave_type, notes FROM trainer_leaves
                            WHERE trainer_id IN ($in) AND status IN ('Approved','Pending')
                              AND end_date >= :f AND start_date <= :t")
                   ->bind(':f', $from)->bind(':t', $to)->resultSet();
        foreach ($rows as $r) $out[(int)$r['trainer_id']][] = ['from' => $r['start_date'], 'to' => $r['end_date'], 'status' => $r['status'],
                                                                'reason' => trim($r['leave_type'] . ($r['notes'] ? ' · ' . $r['notes'] : ''))];
    } catch (Exception $e) { /* trainer_leaves missing on an old copy */ }
    return $out;
}

/**
 * What the trainer can be booked for on $date.
 * state: timeoff (approved) | blocked (BA: unavailable this date) | custom (BA: other hours) | working | off
 * + start/end when bookable, reason, pending (a pending time-off request covers the date).
 */
function jcAvailResolve(array $weekDays, ?array $override, array $timeoffs, string $date): array {
    $out = ['state' => 'off', 'start' => null, 'end' => null, 'reason' => '', 'pending' => false];
    foreach ($timeoffs as $t) {
        if ($date < $t['from'] || $date > $t['to']) continue;
        if ($t['status'] === 'Approved') return ['state' => 'timeoff', 'start' => null, 'end' => null, 'reason' => $t['reason'], 'pending' => false];
        $out['pending'] = true;
    }
    if ($override !== null) {
        if (!$override['available']) return array_merge($out, ['state' => 'blocked', 'reason' => $override['reason']]);
        return array_merge($out, ['state' => 'custom', 'start' => $override['start'], 'end' => $override['end'], 'reason' => $override['reason']]);
    }
    $day = date('l', strtotime($date));
    if (isset($weekDays[$day])) return array_merge($out, ['state' => 'working', 'start' => $weekDays[$day]['start'], 'end' => $weekDays[$day]['end']]);
    return $out;
}

/**
 * Branch headline numbers for the availability page (active trainers only):
 * working today, scheduled hours this week (Mon–Sun, overrides + time off applied),
 * trainers with approved time off this week, pending time-off requests, trainers with no weekly hours.
 */
function jcAvailBranchSummary($db, int $branchId): array {
    $ids = array_map('intval', array_column($db->query("SELECT trainer_id FROM trainers WHERE branch_id = :b AND is_active = 1")
                                               ->bind(':b', $branchId)->resultSet(), 'trainer_id'));
    $today = date('Y-m-d');
    $mon = date('Y-m-d', strtotime('monday this week')); $sun = date('Y-m-d', strtotime('sunday this week'));
    $week = jcAvailWeekly($db, $ids); $ovs = jcAvailOverrides($db, $ids, $mon, $sun); $tos = jcAvailTimeOff($db, $ids, $mon, $sun);
    $out = ['active' => count($ids), 'working_today' => 0, 'week_hours' => 0.0, 'timeoff_week' => 0, 'pending' => 0, 'no_hours' => 0];
    foreach ($ids as $tid) {
        if (empty($week[$tid])) $out['no_hours']++;
        $away = false;
        for ($d = $mon; $d <= $sun; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $r = jcAvailResolve($week[$tid] ?? [], $ovs[$tid][$d] ?? null, $tos[$tid] ?? [], $d);
            if ($r['state'] === 'timeoff') $away = true;
            if ($r['start'] !== null) {
                $out['week_hours'] += jcAvailHours($r['start'], $r['end']);
                if ($d === $today) $out['working_today']++;
            }
        }
        if ($away) $out['timeoff_week']++;
    }
    $out['week_hours'] = round($out['week_hours'], 1);
    $out['pending'] = (int)($db->query("SELECT COUNT(*) AS c FROM trainer_timeoff_requests r JOIN trainers t ON t.trainer_id = r.trainer_id
                                        WHERE t.branch_id = :b AND r.status = 'Pending'")->bind(':b', $branchId)->single()['c'] ?? 0);
    return $out;
}

/** One trainer, one date — the same answer the calendars show. */
function jcAvailForDate($db, int $trainerId, string $date): array {
    $week = jcAvailWeekly($db, [$trainerId])[$trainerId] ?? [];
    $ov   = jcAvailOverrides($db, [$trainerId], $date, $date)[$trainerId][$date] ?? null;
    $to   = jcAvailTimeOff($db, [$trainerId], $date, $date)[$trainerId] ?? [];
    return jcAvailResolve($week, $ov, $to, $date);
}

/** true when a session (HH:MM[:SS] start/end) fits inside a resolved day. */
function jcAvailFits(array $resolved, $start, $end): bool {
    if ($resolved['start'] === null || $resolved['end'] === null) return false;
    $s = jcAvailMinutes((string)$start); $e = jcAvailMinutes((string)$end);
    if ($s === null) return false;
    if ($e === null || $e <= $s) $e = $s + 60;
    return $s >= jcAvailMinutes($resolved['start']) && $e <= jcAvailMinutes($resolved['end']);
}

// ── Change impact ────────────────────────────────────────────────────────────
/**
 * Upcoming Scheduled/Confirmed sessions that fit the CURRENT hours but would
 * fall outside them after the change. $newWeek: full replacement week (or null
 * = unchanged); $newOverride: [date => override|null(removed)] (or null).
 * Returns [['session_id','date','start','end','member']] sorted by date/time.
 */
function jcAvailAffectedSessions($db, int $trainerId, ?array $newWeek, ?array $newOverride = null): array {
    $today = date('Y-m-d');
    // still to come: a session earlier today that already ended isn't affected
    $where = "s.trainer_id = :tid AND s.status IN ('Scheduled','Confirmed')
              AND (s.session_date > :today OR (s.session_date = :today2 AND s.end_time > :now))";
    if ($newWeek === null && $newOverride !== null) {
        $dates = array_map(function ($d) { return "'" . preg_replace('/[^0-9-]/', '', $d) . "'"; }, array_keys($newOverride));
        $where .= ' AND s.session_date IN (' . ($dates ? implode(',', $dates) : "'0000-00-00'") . ')';
    }
    $rows = $db->query("SELECT s.session_id, s.session_date, s.start_time, s.end_time,
                               CONCAT(u.first_name, ' ', u.last_name) AS member_name
                        FROM sessions s
                        LEFT JOIN members m ON m.member_id = s.member_id
                        LEFT JOIN users u ON u.user_id = m.user_id
                        WHERE $where
                        ORDER BY s.session_date, s.start_time")
               ->bind(':tid', $trainerId)->bind(':today', $today)->bind(':today2', $today)->bind(':now', date('H:i:s'))->resultSet();
    if (!$rows) return [];
    $last = end($rows)['session_date'];
    $oldWeek = jcAvailWeekly($db, [$trainerId])[$trainerId] ?? [];
    $ovs     = jcAvailOverrides($db, [$trainerId], $today, $last)[$trainerId] ?? [];
    $tos     = jcAvailTimeOff($db, [$trainerId], $today, $last)[$trainerId] ?? [];
    $out = [];
    foreach ($rows as $r) {
        $d = $r['session_date'];
        $before = jcAvailResolve($oldWeek, $ovs[$d] ?? null, $tos, $d);
        $afterOv = ($newOverride !== null && array_key_exists($d, $newOverride)) ? $newOverride[$d] : ($ovs[$d] ?? null);
        $after  = jcAvailResolve($newWeek ?? $oldWeek, $afterOv, $tos, $d);
        if (jcAvailFits($before, $r['start_time'], $r['end_time']) && !jcAvailFits($after, $r['start_time'], $r['end_time'])) {
            $out[] = ['session_id' => (int)$r['session_id'], 'date' => $d, 'start' => substr($r['start_time'], 0, 5),
                      'end' => $r['end_time'] ? substr($r['end_time'], 0, 5) : null,
                      'member' => html_entity_decode(trim((string)$r['member_name']), ENT_QUOTES, 'UTF-8') ?: 'Member'];
        }
    }
    return $out;
}

/** Human summary of a weekly change: ["Monday: 8:00 AM – 8:00 PM → 9:00 AM – 5:00 PM", "Sunday: now a day off"] */
function jcAvailDiff(array $old, array $new): array {
    $lines = [];
    foreach (JC_AVAIL_DAYS as $day) {
        $o = $old[$day] ?? null; $n = $new[$day] ?? null;
        if ($o === $n) continue;
        if (!$n)      $lines[] = "$day: now a day off";
        elseif (!$o)  $lines[] = "$day: now working " . jcAvailRangeLabel($n['start'], $n['end']);
        else          $lines[] = "$day: " . jcAvailRangeLabel($o['start'], $o['end']) . ' → ' . jcAvailRangeLabel($n['start'], $n['end']);
    }
    return $lines;
}

// ── Writes (caller checks permission + branch) ───────────────────────────────
/** Replace the trainer's weekly hours. Runs inside the caller's transaction if one is open. */
function jcAvailSaveWeek($db, int $trainerId, array $days, ?int $actorId): void {
    $db->query("DELETE FROM trainer_availability WHERE trainer_id = :tid")->bind(':tid', $trainerId)->execute();
    foreach (JC_AVAIL_DAYS as $day) {
        if (!isset($days[$day])) continue;
        $db->query("INSERT INTO trainer_availability (trainer_id, day_of_week, start_time, end_time, is_available, updated_by)
                    VALUES (:tid, :day, :s, :e, 1, :by)")
           ->bind(':tid', $trainerId)->bind(':day', $day)
           ->bind(':s', $days[$day]['start'] . ':00')->bind(':e', $days[$day]['end'] . ':00')
           ->bind(':by', $actorId)->execute();
    }
}

/** Set (or clear, with $mode 'regular') one date. $mode: regular | custom | off */
function jcAvailSaveOverride($db, int $trainerId, string $date, string $mode, ?string $start, ?string $end, string $reason, ?int $actorId): void {
    $db->query("DELETE FROM trainer_special_hours WHERE trainer_id = :tid AND special_date = :d")
       ->bind(':tid', $trainerId)->bind(':d', $date)->execute();
    if ($mode === 'regular') return;
    $db->query("INSERT INTO trainer_special_hours (trainer_id, special_date, start_time, end_time, is_available, reason, created_by)
                VALUES (:tid, :d, :s, :e, :av, :r, :by)")
       ->bind(':tid', $trainerId)->bind(':d', $date)
       ->bind(':s', $mode === 'custom' ? $start . ':00' : null)->bind(':e', $mode === 'custom' ? $end . ':00' : null)
       ->bind(':av', $mode === 'custom' ? 1 : 0)->bind(':r', $reason !== '' ? $reason : null)->bind(':by', $actorId)->execute();
}

/** In-app notice to the trainer (reference_type 'availability' → trainer bell/page "My availability"). */
function jcAvailNotifyTrainer($db, int $trainerId, string $subject, string $message): void {
    $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                SELECT user_id, 'In-App', :subj, :msg, 'availability', trainer_id, 'Pending', NOW()
                FROM trainers WHERE trainer_id = :tid")
       ->bind(':subj', $subject)->bind(':msg', $message)->bind(':tid', $trainerId)->execute();
}
