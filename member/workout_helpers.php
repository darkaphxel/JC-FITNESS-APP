<?php
// ============================================================================
// Shared workout helpers — My Workout (workout.php), workout_api.php, the
// inline session, the dashboard's Today card and My Progress all use these,
// so "what's up next", "is this counted in kg, reps or seconds" and "which
// muscle is this" give the same answer everywhere. Read-only: no output, no
// writes.
// ============================================================================

// Most of the exercise library has no category_id, which would dump the bulk
// of a member's sets into "Other" on the muscle-focus card. Until the library
// is categorised, fall back to inferring the group from the exercise name.
// Rules are ordered — first match wins (e.g. "Leg Curl" is legs, not biceps;
// "Overhead Triceps Extension" is triceps, not shoulders).
if (!function_exists('mp_infer_muscle_group')) {
    function mp_infer_muscle_group(?string $name): ?string {
        static $cache = [];
        if ($name === null || $name === '') return null;
        if (array_key_exists($name, $cache)) return $cache[$name];
        $rules = [
            'Mobility'  => '/stretch|foam roll|downward dog|spinal twist|thoracic|quadruped rock|banded distraction|world.?s greatest/',
            'Core'      => '/plank|crunch|sit-?ups?|ab wheel|leg raise|heel tap|dead bug|bird dog|flutter|scissor|v-ups?|l-sit|toes to bar|dragon flag|russian twist|pallof|windshield|hollow|press-out|mountain climber/',
            'Cardio'    => '/burpee|battle rope|bear crawl|duck walk|crab walk|jump|sprint|treadmill|bike|cycling|jacks|high knees|skipping/',
            'Full Body' => '/clean|\bsnatch\b(?! grip)|thruster|turkish get|medicine ball|sled|farmer|suitcase carry|waiter/',
            'Triceps'   => '/tricep|skull|pushdown|kickback|french press|jm press|close grip bench|diamond push|bench dip/',
            'Shoulders' => '/shoulder|overhead press|military|arnold|push press|lateral raise|front raise|rear delt|reverse fl|face pull|upright row|seated dumbbell press|\b(lu|plate|y|t|w) raises?/',
            'Legs'      => '/squat|lunge|leg press|leg curl|leg extension|calf|hip thrust|glute|nordic|good morning|romanian|adduct|abduct|tibialis|step-?up|hamstring/',
            'Biceps'    => '/curl/',
            'Back'      => '/row\b|rows\b|pull-?ups?|pulldown|chin-?ups?|deadlift|rack pull|back extension|pullover/',
            'Chest'     => '/bench|chest|pec|fly|flye|crossover|push-?ups?|dips?\b|floor press|svend|dumbbell press/',
        ];
        $n = strtolower($name);
        foreach ($rules as $group => $re) {
            if (preg_match($re, $n)) return $cache[$name] = $group;
        }
        return $cache[$name] = null;
    }
}

/** Muscle group for an exercise: its category, else inferred from the name. */
function wk_muscle_group(?string $category, ?string $name): string {
    if ($category) {
        return ['Warmup' => 'Mobility', 'Cooldown' => 'Mobility'][$category] ?? $category;
    }
    return mp_infer_muscle_group($name) ?? 'Other';
}

/** The dot colour each muscle group gets on tags, maps and lists. */
function wk_group_color(string $group): string {
    return [
        'Chest' => '#ef4444', 'Back' => '#3b82f6', 'Shoulders' => '#f59e0b', 'Biceps' => '#8b5cf6',
        'Triceps' => '#a855f7', 'Legs' => '#10b981', 'Core' => '#06b6d4', 'Full Body' => '#f97316',
        'Cardio' => '#ec4899', 'Mobility' => '#14b8a6',
    ][$group] ?? '#94a3b8';
}

/**
 * About a quarter of the library has no equipment_id. Infer it from the name
 * so the card can say "Barbell" / "Bodyweight" instead of nothing. Ordered —
 * first match wins ("Cable Kickback" is cable, "Dumbbell Lunge" is dumbbell).
 */
function wk_infer_equipment(?string $name): ?string {
    static $cache = [];
    if ($name === null || $name === '') return null;
    if (array_key_exists($name, $cache)) return $cache[$name];
    $rules = [
        'Kettlebell'      => '/kettlebell/',
        'Cable'           => '/cable|pushdown|face pull|pulldown|crossover|pallof|straight.?arm/',
        'Machine'         => '/machine|leg press|leg extension|leg curl|pec deck|smith|hack squat|assisted/',
        'Dumbbell'        => '/dumbbell|goblet|arnold|hammer curl|concentration curl|kickback|renegade/',
        'Resistance Band' => '/\bband/',
        'Medicine Ball'   => '/medicine ball|med ball|slam ball|wall ball/',
        'Barbell'         => '/barbell|rack pull|deadlift|bench press|close grip bench|box squat|back squat|front squat|good morning|hip thrust|jm press|skull|ez.?bar|preacher|power clean|snatch|push press|military|overhead press|upright row|bent.?over row|pendlay|landmine/',
        'Bodyweight'      => '/push-?ups?|pull-?ups?|chin-?ups?|\bdips?\b|plank|dead bug|flutter|crunch|sit-?ups?|leg raise|burpee|mountain climber|bird dog|heel tap|l-sit|hollow|v-ups?|jump|bear crawl|superman|glute bridge|air squat|bodyweight|lunge|inchworm|jacks|high knees|windshield|scissor|russian twist|toe touch|wall sit|stretch|pose|circles|swings|rotation|cat.?cow|child/',
    ];
    $n = strtolower($name);
    foreach ($rules as $eq => $re) {
        if (preg_match($re, $n)) return $cache[$name] = $eq;
    }
    return $cache[$name] = null;
}

function wk_equipment(array $ex): ?string {
    return ($ex['equipment_name'] ?? null) ?: wk_infer_equipment($ex['exercise_name'] ?? null);
}

/**
 * Isometric holds (plank, L-sit, wall sit…) are stored with a rep range but
 * are done for time. "Plank with Arm Reach" / "Plank Jacks" are rep-based.
 */
function wk_is_hold(?string $name): bool {
    return (bool)preg_match(
        '/\bplank\b(?!.*\b(reach|jacks?|taps?|walks?|ups?|rows?|drags?)\b)|l-sit|\bhold\b|wall sit|dead hang|hollow body|isometric/i',
        (string)$name
    );
}

/**
 * How an exercise is counted — the one answer every page uses for inputs,
 * history, records and charts:
 *   'load'  kg × reps   barbell, dumbbell, cable, machine… and anything "Weighted"
 *   'reps'  reps only   bodyweight moves (push-ups, pull-ups, dips, crunches)
 *   'time'  seconds     holds, stretches, and cardio done by the clock
 * $ex: exercise_name + (optional) equipment_name, movement_type, category_name.
 */
function wk_track_mode(array $ex): string {
    static $cache = [];
    $name = (string)($ex['exercise_name'] ?? '');
    $move = (string)($ex['movement_type'] ?? '');
    $key  = $name . '|' . ($ex['equipment_name'] ?? '') . '|' . $move . '|' . ($ex['category_name'] ?? '');
    if (isset($cache[$key])) return $cache[$key];

    $n  = strtolower($name);
    $eq = wk_equipment($ex);

    if (wk_is_hold($name) || $move === 'stretch' || $eq === 'Foam Roller'
        || preg_match('/stretch|foam roll|\bpose\b|downward dog|spinal twist|cat.?c(ow|amel)|quadruped rock|thoracic|banded distraction/', $n)) {
        return $cache[$key] = 'time';
    }
    if ($move === 'cardio' || $eq === 'Battle Ropes'
        || preg_match('/treadmill|\bbike\b|cycling|rowing machine|jump rope|skipping|elliptical|stair ?climb|sprint|bear crawl|crab walk|duck walk|battle rope/', $n)) {
        // Counted cardio stays in reps; the rest runs on the clock
        return $cache[$key] = preg_match('/burpee|mountain climber|jumping jack|high knees|box jump/', $n) ? 'reps' : 'time';
    }
    if (strpos($n, 'weighted') !== false) return $cache[$key] = 'load';
    if ($eq !== null) {
        $no_load = ['Bodyweight', 'Pull-up Bar', 'Dip Station', 'Ab Wheel', 'GHD', 'Resistance Band'];
        return $cache[$key] = in_array($eq, $no_load, true) ? 'reps' : 'load';
    }
    $group = wk_muscle_group($ex['category_name'] ?? null, $name);
    return $cache[$key] = in_array($group, ['Core', 'Mobility', 'Cardio'], true) ? 'reps' : 'load';
}

/** True when the move needs no load — the card shows reps or seconds, not kg. */
function wk_is_bodyweight(array $ex): bool {
    return wk_track_mode($ex) !== 'load';
}

function wk_unit(string $mode): string {
    return ['load' => 'kg', 'reps' => 'reps', 'time' => 'sec'][$mode] ?? 'reps';
}

function wk_fmt_kg($w): string {
    $s = rtrim(rtrim(number_format((float)$w, 2, '.', ''), '0'), '.');
    return $s . ' kg';
}

function wk_fmt_secs(int $s): string {
    if ($s < 60) return $s . 's';
    $m = intdiv($s, 60);
    $r = $s % 60;
    return $r ? "{$m}m {$r}s" : "{$m} min";
}

/** A value in the exercise's own unit: "62.5 kg", "18 reps", "45s". */
function wk_fmt_metric($v, string $mode): string {
    if ($mode === 'load') return wk_fmt_kg($v);
    if ($mode === 'time') return wk_fmt_secs((int)round((float)$v));
    $n = (int)round((float)$v);
    return $n . ' rep' . ($n === 1 ? '' : 's');
}

/** "8-12" → [8, 12], "5" → [5, 5], "12,10,8" → [8, 12], "" → [0, 0]. */
function wk_parse_range(string $s): array {
    preg_match_all('/\d+/', $s, $m);
    $nums = array_map('intval', $m[0]);
    return $nums ? [min($nums), max($nums)] : [0, 0];
}

/**
 * What to aim for on each set, in the exercise's own unit. Plans store one
 * rep range for every exercise; read as seconds, "12-15" is a 12-second
 * plank. So timed moves get a hold time for the plan's level instead.
 */
function wk_target(array $ex, string $level): array {
    $mode = wk_track_mode($ex);
    if ($mode !== 'time') {
        [$lo, $hi] = wk_parse_range((string)($ex['reps'] ?? ''));
    } else {
        $name = strtolower((string)($ex['exercise_name'] ?? ''));
        if (wk_is_hold($name)) {
            [$lo, $hi] = ['beginner' => [20, 30], 'intermediate' => [30, 45], 'advanced' => [45, 60]][$level] ?? [20, 30];
        } elseif (($ex['movement_type'] ?? '') === 'cardio' || preg_match('/bike|rowing|rope|treadmill|crawl|walk|sprint/', $name)) {
            [$lo, $hi] = ['beginner' => [30, 45], 'intermediate' => [45, 60], 'advanced' => [60, 90]][$level] ?? [30, 45];
        } else {
            [$lo, $hi] = [20, 30]; // stretches and mobility
        }
    }
    return [
        'mode' => $mode,
        'unit' => $mode === 'time' ? 'sec' : 'reps',
        'lo'   => $lo,
        'hi'   => $hi,
        'text' => $hi > $lo ? "{$lo}–{$hi}" : (string)$lo,
    ];
}

/** Pexels photos are stored 350px tall; ask for a wider one where the photo is shown large. */
function wk_media_url(?string $url, int $width = 900): string {
    $url = (string)$url;
    if ($url === '' || strpos($url, 'images.pexels.com') === false) return $url;
    return strtok($url, '?') . '?auto=compress&cs=tinysrgb&w=' . $width;
}

/** Honest session estimate: ~40s of work per set plus its rest, + 10 min warm-up/cool-down. */
function wk_est_minutes(array $exercises): int {
    $sec = 600;
    foreach ($exercises as $e) {
        $sets = max(1, (int)($e['sets'] ?? 1));
        $sec += $sets * (40 + max(0, (int)($e['rest_seconds'] ?? 60)));
    }
    return max(10, (int)(round($sec / 60 / 5) * 5));
}

/** Older regenerated programs carry an internal "Regenerated: " prefix. */
function wk_clean_program_name(?string $name): string {
    $name = trim(preg_replace('/^Regenerated:\s*/i', '', (string)$name));
    return $name !== '' ? $name : 'My Workout Plan';
}

function wk_warmup(): array {
    return [['Arm circles', '30s each way'], ['Leg swings', '30s each leg'], ['Hip circles', '30s'], ['Jumping jacks', '45s']];
}

function wk_cooldown(): array {
    return [['Hamstring stretch', '30s each'], ['Quad stretch', '30s each'], ['Chest stretch', '30s'], ["Child's pose", '45s']];
}

/** Trains with a personal trainer: PT sessions left, or an old Premium plan (includes/pt_packages.php). */
function wk_is_premium($db, int $member_id): bool {
    require_once __DIR__ . '/../includes/pt_packages.php';
    return jcMemberHasTrainerAccess($member_id);
}

/**
 * Whether migrations/2026_10_workout_set_logging.sql has run on this database
 * (checked once per request). Until it has, logging falls back to the old
 * columns: no per-set detail, no rep/hold records, no workout durations.
 */
function wk_schema($db): array {
    static $s = null;
    if ($s !== null) return $s;
    $s = ['sets' => false, 'sessions' => false, 'milestones' => false];
    try {
        $s['sets'] = (bool)$db->query("SELECT 1 AS ok FROM information_schema.COLUMNS
                                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercise_logs'
                                         AND COLUMN_NAME = 'set_data'")->single();
        $s['sessions'] = (bool)$db->query("SELECT 1 AS ok FROM information_schema.TABLES
                                           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'workout_session_logs'")->single();
        $col = $db->query("SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS
                           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'progress_milestones'
                             AND COLUMN_NAME = 'milestone_type'")->single();
        $s['milestones'] = $col && strpos((string)$col['t'], 'reps_pr') !== false;
    } catch (Exception $e) {
        error_log('wk_schema: ' . $e->getMessage());
    }
    return $s;
}

/** SELECT fragment for exercise_logs.set_data that also works before the migration. */
function wk_set_col($db, string $alias = 'el'): string {
    return wk_schema($db)['sets'] ? "{$alias}.set_data" : 'NULL AS set_data';
}

/**
 * The sets behind one exercise_logs row: [['r' => reps, 'w' => kg, 't' => seconds], …].
 * Rows logged from the player carry set_data. Older rows (and trainer-recorded
 * ones) only have sets × a rep range × one weight, so:
 *   - every set counts the low end of the range ("8-12" → 8 reps);
 *   - the weight only counts for exercises that are actually loaded — seed
 *     data put a "weight" on push-ups, planks and stretches;
 *   - timed moves were never timed, so they carry no seconds.
 */
function wk_log_sets(array $row, string $mode): array {
    $raw = $row['set_data'] ?? null;
    if (is_string($raw) && $raw !== '') {
        $data = json_decode($raw, true);
        if (is_array($data)) {
            $out = [];
            foreach ($data as $s) {
                if (!is_array($s)) continue;
                $out[] = [
                    'r' => max(0, (int)($s['r'] ?? 0)),
                    'w' => max(0.0, (float)($s['w'] ?? 0)),
                    't' => max(0, (int)($s['t'] ?? 0)),
                ];
            }
            if ($out) return $out;
        }
    }

    $n = min(20, max(0, (int)($row['sets_completed'] ?? 0)));
    if ($n === 0) return [];
    $reps = (string)($row['reps_completed'] ?? '');
    $per  = strpos($reps, ',') !== false ? array_map('intval', explode(',', $reps)) : [];
    $base = $per ? 0 : wk_parse_range($reps)[0];
    $w    = $mode === 'load' ? max(0.0, (float)($row['weight_used'] ?? 0)) : 0.0;
    $out  = [];
    for ($i = 0; $i < $n; $i++) {
        $v = $per ? ($per[$i] ?? $per[count($per) - 1]) : $base;
        $out[] = $mode === 'time' ? ['r' => 0, 'w' => 0.0, 't' => 0] : ['r' => $v, 'w' => $w, 't' => 0];
    }
    return $out;
}

/** "3 × 12 @ 40 kg", "12, 10, 8 reps", "2 × 45s" — how a logged exercise reads in a list. */
function wk_sets_label(array $sets, string $mode): string {
    if (!$sets) return '';
    $n = count($sets);
    $same = function (string $k) use ($sets): bool {
        foreach ($sets as $s) if ($s[$k] != $sets[0][$k]) return false;
        return true;
    };
    $num = fn($w) => rtrim(rtrim(number_format((float)$w, 2, '.', ''), '0'), '.');

    if ($mode === 'time') {
        if (!array_sum(array_column($sets, 't'))) return $n . ' set' . ($n === 1 ? '' : 's');
        return $same('t') ? $n . ' × ' . wk_fmt_secs($sets[0]['t'])
                          : implode(', ', array_map(fn($s) => wk_fmt_secs($s['t']), $sets));
    }
    $reps = $same('r') ? $n . ' × ' . $sets[0]['r'] : implode(', ', array_column($sets, 'r'));
    $top_w = max(array_column($sets, 'w'));
    if ($mode === 'reps') {
        return $reps . ' reps' . ($top_w > 0 ? ' · +' . $num($top_w) . ' kg' : '');
    }
    if ($top_w <= 0) return $reps . ' reps';
    if ($same('w')) return $reps . ' @ ' . $num($top_w) . ' kg';
    return implode(', ', array_map(fn($s) => $s['r'] . '×' . $num($s['w']), $sets)) . ' kg';
}

/**
 * Totals for one logged exercise. 'top' is the number a record is measured
 * on: heaviest set (kg), most reps in a set, or longest hold (seconds).
 */
function wk_log_stats(array $sets, string $mode): array {
    $top = 0.0; $reps = 0; $secs = 0; $vol = 0.0; $top_w = 0.0;
    foreach ($sets as $s) {
        $reps  += $s['r'];
        $secs  += $s['t'];
        $top_w  = max($top_w, $s['w']);
        if ($mode === 'load')     { $top = max($top, $s['w']); $vol += $s['r'] * $s['w']; }
        elseif ($mode === 'time') { $top = max($top, (float)$s['t']); }
        else                      { $top = max($top, (float)$s['r']); }
    }
    return [
        'top'        => $top,
        'sets'       => count($sets),
        'reps'       => $reps,
        'secs'       => $secs,
        'volume'     => $vol,
        'top_weight' => $top_w,
        'label'      => wk_sets_label($sets, $mode),
    ];
}

function wk_week_start(): string {
    return date('Y-m-d', strtotime('monday this week'));
}

/**
 * Dates (Y-m-d => true) the member trained between $from and $to — any
 * exercise log or completed trainer session, the same definition My Progress
 * uses for its week ring, so both pages show the same count.
 */
function wk_trained_dates($db, int $member_id, string $from, string $to): array {
    $rows = $db->query("SELECT DISTINCT log_date AS d FROM exercise_logs
                        WHERE member_id = :mid AND log_date BETWEEN :f AND :t
                        UNION
                        SELECT DISTINCT session_date AS d FROM sessions
                        WHERE member_id = :mid2 AND status = 'Completed' AND session_date BETWEEN :f2 AND :t2")
               ->bind(':mid', $member_id)->bind(':f', $from)->bind(':t', $to)
               ->bind(':mid2', $member_id)->bind(':f2', $from)->bind(':t2', $to)
               ->resultSet();
    $out = [];
    foreach ($rows as $r) $out[$r['d']] = true;
    ksort($out);
    return $out;
}

/**
 * Weekly-goal streak: weeks in a row (Mon–Sun) with at least $goal training
 * days. A day streak is the wrong measure for a 3-to-5-days-a-week plan — it
 * breaks on every rest day. The week in progress extends the streak once the
 * goal is hit and never breaks it before then.
 * $dates: Y-m-d => anything, the days the member trained.
 */
function wk_streaks(array $dates, int $goal): array {
    $goal  = max(1, $goal);
    $weeks = [];
    foreach ($dates as $d => $_) {
        $wk = date('Y-m-d', strtotime('monday this week', strtotime((string)$d)));
        $weeks[$wk] = ($weeks[$wk] ?? 0) + 1;
    }
    $this_week = wk_week_start();
    $hit_now   = ($weeks[$this_week] ?? 0) >= $goal;
    if (!$weeks) return ['current' => 0, 'best' => 0, 'this_week_hit' => false];

    ksort($weeks);
    $best = 0; $run = 0;
    $ts   = strtotime((string)array_key_first($weeks));
    $end  = strtotime($this_week);
    for ($guard = 0; $ts <= $end && $guard < 1040; $guard++, $ts = strtotime('+7 day', $ts)) {
        $wk = date('Y-m-d', $ts);
        if (($weeks[$wk] ?? 0) >= $goal) {
            $run++;
            $best = max($best, $run);
        } elseif ($wk !== $this_week) {
            $run = 0; // a finished week that missed the goal breaks the run
        }
    }
    return ['current' => $run, 'best' => $best, 'this_week_hit' => $hit_now];
}

/**
 * Where the member is in their plan this week (Mon–Sun). Plans are done in
 * order whenever the member trains: "up next" is the first day after the most
 * recently trained one that hasn't been done this week (wrapping), Day 1 on a
 * fresh week. A day half-logged today is offered as "resume".
 *
 * $days: [['day_id','day_number','focus_area','ex_ids' => [workout_exercise_id…]], …] in order.
 */
function wk_week_state($db, int $member_id, array $days, int $goal): array {
    $mon   = wk_week_start();
    $sun   = date('Y-m-d', strtotime($mon . ' +6 day'));
    $today = date('Y-m-d');
    $ids   = array_map('intval', array_column($days, 'day_id'));

    $per = [];          // day_id => [log_date => distinct exercises logged]
    $logged_today = []; // workout_exercise_id => true
    if ($ids) {
        $in = implode(',', $ids); // ints only
        $rows = $db->query("SELECT we.day_id, el.log_date, COUNT(DISTINCT el.workout_exercise_id) AS logged
                            FROM exercise_logs el
                            JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                            WHERE el.member_id = :mid AND el.log_date BETWEEN :mon AND :sun
                              AND we.day_id IN ($in)
                            GROUP BY we.day_id, el.log_date")
                   ->bind(':mid', $member_id)->bind(':mon', $mon)->bind(':sun', $sun)
                   ->resultSet();
        foreach ($rows as $r) $per[(int)$r['day_id']][$r['log_date']] = (int)$r['logged'];

        $rows = $db->query("SELECT DISTINCT el.workout_exercise_id
                            FROM exercise_logs el
                            JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                            WHERE el.member_id = :mid AND el.log_date = CURDATE() AND we.day_id IN ($in)")
                   ->bind(':mid', $member_id)->resultSet();
        foreach ($rows as $r) $logged_today[(int)$r['workout_exercise_id']] = true;
    }

    $state = [];
    $position = 0;
    $resume = null; $resume_index = 0; $resume_logged = 0;
    $done_today = null;
    $latest = null; // [date, day_number, day_id] of the most recent training this week
    foreach ($days as $d) {
        $id  = (int)$d['day_id'];
        $n   = count($d['ex_ids'] ?? []);
        $log = $per[$id] ?? [];
        if ($n > 0) $position++;
        $best  = $log ? max($log) : 0;
        $last  = $log ? max(array_keys($log)) : null;
        $t_n   = $log[$today] ?? 0;
        $state[$id] = [
            'status'   => !$log ? 'todo' : ($best >= $n ? 'done' : 'partial'),
            'best'     => $best,
            'last'     => $last,
            'today_n'  => $t_n,
            'ex_count' => $n,
            'position' => $n > 0 ? $position : 0,
            'extra'    => $n > 0 && $goal < 7 && $position > $goal,
            'rest'     => $n === 0,
        ];
        if ($t_n > 0 && $t_n < $n && $resume === null) {
            $resume = $id; $resume_logged = $t_n;
            foreach (array_values($d['ex_ids']) as $i => $weid) {
                if (!isset($logged_today[(int)$weid])) { $resume_index = $i; break; }
            }
        } elseif ($t_n > 0 && $t_n >= $n) {
            $done_today = $id;
        }
        if ($last !== null && ($latest === null || [$last, (int)$d['day_number']] > [$latest[0], $latest[1]])) {
            $latest = [$last, (int)$d['day_number'], $id];
        }
    }

    // Up next: walk forward (wrapping) from the most recently trained day
    $up_next = null;
    $count = count($days);
    if ($count) {
        $start = 0;
        if ($latest !== null) {
            foreach ($days as $i => $d) {
                if ((int)$d['day_id'] === $latest[2]) { $start = $i + 1; break; }
            }
        }
        for ($k = 0; $k < $count; $k++) {
            $d  = $days[($start + $k) % $count];
            $st = $state[(int)$d['day_id']];
            if (!$st['rest'] && $st['status'] === 'todo') { $up_next = (int)$d['day_id']; break; }
        }
    }

    $trained_dates = wk_trained_dates($db, $member_id, $mon, $today);
    $first_day = null;
    foreach ($days as $d) {
        if (!$state[(int)$d['day_id']]['rest']) { $first_day = (int)$d['day_id']; break; }
    }

    return [
        'days'          => $state,
        'resume_day'    => $resume,
        'resume_index'  => $resume_index,
        'resume_logged' => $resume_logged,
        'logged_today'  => $logged_today,
        'done_today'    => $done_today,
        'up_next'       => $up_next,
        'selected'      => $resume ?? $up_next ?? $first_day ?? ($ids[0] ?? 0),
        'week_complete' => $count > 0 && $up_next === null && $resume === null,
        'trained_dates' => $trained_dates,
        'trained'       => count($trained_dates),
        'goal'          => $goal,
        'week_start'    => $mon,
    ];
}

/**
 * What the load cell on an exercise card says, in priority order: what the
 * member did last time (by exercise, so it survives plan rebuilds, and in the
 * exercise's own unit), "Bodyweight" / "Timed", a coach target, then a
 * movement-aware starting range.
 */
function wk_load_hint(array $ex, ?array $hist, ?array $perf, string $level): array {
    $mode = wk_track_mode($ex);
    if ($hist && $hist['last'] > 0) {
        $tip  = null;
        $feel = $perf['perceived_difficulty'] ?? null;
        if ($feel === 'easy' && !empty($perf['all_sets_completed'])) {
            $tip = ['up', [
                'load' => 'Felt easy last time — try ' . wk_fmt_kg($hist['last'] + 2.5),
                'reps' => 'Felt easy last time — add a rep or two',
                'time' => 'Felt easy last time — hold 5s longer',
            ][$mode]];
        } elseif ($feel === 'hard' || $feel === 'failed') {
            $tip = ['hold', [
                'load' => 'Felt tough last time — stay at this weight',
                'reps' => 'Felt tough last time — match your reps first',
                'time' => 'Felt tough last time — match your time first',
            ][$mode]];
        }
        return [
            'kind'  => 'last',
            'value' => wk_fmt_metric($hist['last'], $mode),
            'label' => 'Last · ' . date('M j', strtotime($hist['last_date'])),
            'tip'   => $tip,
        ];
    }
    if ($mode === 'time') {
        return ['kind' => 'bw', 'value' => 'Timed', 'label' => 'By the clock', 'tip' => null];
    }
    if ($mode === 'reps') {
        return ['kind' => 'bw', 'value' => 'Bodyweight', 'label' => 'No weights', 'tip' => null];
    }
    if (!empty($ex['weight_recommended'])) {
        return ['kind' => 'rec', 'value' => (string)$ex['weight_recommended'], 'label' => 'Coach target', 'tip' => null];
    }
    $isolation = ($ex['movement_type'] ?? '') === 'isolation';
    $ranges = $isolation
        ? ['beginner' => '4–8',   'intermediate' => '8–14',  'advanced' => '12–20']
        : ['beginner' => '10–20', 'intermediate' => '20–40', 'advanced' => '40–60'];
    return ['kind' => 'est', 'value' => ($ranges[$level] ?? $ranges['beginner']) . ' kg', 'label' => 'Suggested start', 'tip' => null];
}

/**
 * The member's history for a set of exercises, keyed by exercise_id and
 * measured in each exercise's own unit (kg, reps or seconds): the last
 * session (its best set, its sets, a label), the all-time best and the date
 * it was first reached, and the last 8 sessions for a sparkline.
 * Matched by exercise (not workout_exercise_id), so it survives rebuilds.
 *
 * $exercises: rows with exercise_id, exercise_name and (optionally)
 * equipment_name, movement_type, category_name — what wk_track_mode() reads.
 * $before (Y-m-d): only sessions before that day — the session passes today,
 * so "last time" and the best to beat don't include the workout in progress.
 */
function wk_exercise_history($db, int $member_id, array $exercises, ?string $before = null): array {
    $modes = [];
    foreach ($exercises as $e) {
        $eid = (int)($e['exercise_id'] ?? 0);
        if ($eid && !isset($modes[$eid])) $modes[$eid] = wk_track_mode($e);
    }
    if (!$modes) return [];
    $in   = implode(',', array_keys($modes)); // ints only
    $rows = $db->query("SELECT we.exercise_id, el.log_date, el.sets_completed, el.reps_completed,
                               el.weight_used, " . wk_set_col($db) . "
                        FROM exercise_logs el
                        JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                        WHERE el.member_id = :mid AND we.exercise_id IN ($in) AND el.log_date < :before
                        ORDER BY el.log_date DESC, el.log_id DESC")
               ->bind(':mid', $member_id)->bind(':before', $before ?: '9999-12-31')->resultSet();

    // exercise => date => sets (an exercise can sit on two days of a plan)
    $by = [];
    foreach ($rows as $r) {
        $eid = (int)$r['exercise_id'];
        foreach (wk_log_sets($r, $modes[$eid]) as $s) $by[$eid][$r['log_date']][] = $s;
    }

    $out = [];
    foreach ($by as $eid => $dates) {            // dates run newest first
        $mode = $modes[$eid];
        $h = ['mode' => $mode, 'unit' => wk_unit($mode), 'last' => 0, 'last_date' => null, 'last_sets' => [],
              'last_label' => '', 'pr' => 0, 'pr_date' => null, 'sessions' => 0, 'series' => []];
        foreach ($dates as $d => $sets) {
            $st = wk_log_stats($sets, $mode);
            if ($h['last_date'] === null) {
                $h['last'] = $st['top']; $h['last_date'] = $d;
                $h['last_sets'] = $sets; $h['last_label'] = $st['label'];
            }
            // >= so the record is dated to the earliest session that reached it
            if ($st['top'] > 0 && $st['top'] >= $h['pr']) { $h['pr'] = $st['top']; $h['pr_date'] = $d; }
            $h['sessions']++;
            if (count($h['series']) < 8) $h['series'][] = [$d, $st['top']];
        }
        $h['series'] = array_reverse($h['series']);
        $out[$eid] = $h;
    }
    return $out;
}

/** Latest perceived difficulty per exercise_id (from the session's "How did it feel?"). */
function wk_exercise_feel($db, int $member_id, array $exercise_ids): array {
    $exercise_ids = array_values(array_unique(array_filter(array_map('intval', $exercise_ids))));
    if (!$exercise_ids) return [];
    $in = implode(',', $exercise_ids);
    $rows = $db->query("SELECT exercise_id, perceived_difficulty, all_sets_completed, completed_date
                        FROM exercise_performance_history
                        WHERE member_id = :mid AND exercise_id IN ($in)
                        ORDER BY completed_date DESC, history_id DESC")
               ->bind(':mid', $member_id)->resultSet();
    $out = [];
    foreach ($rows as $r) {
        $eid = (int)$r['exercise_id'];
        if (!isset($out[$eid])) $out[$eid] = $r;
    }
    return $out;
}

/**
 * What the member has already logged today for these plan exercises, keyed by
 * workout_exercise_id: the sets and how it felt. The session opens with these
 * filled in, so a resumed (or reopened) workout shows what was really done.
 * $modes: workout_exercise_id => 'load' | 'reps' | 'time'.
 */
function wk_today_logs($db, int $member_id, array $modes): array {
    $ids = array_values(array_filter(array_map('intval', array_keys($modes))));
    if (!$ids) return [];
    $in   = implode(',', $ids);
    $rows = $db->query("SELECT el.workout_exercise_id, el.sets_completed, el.reps_completed, el.weight_used,
                               " . wk_set_col($db) . ",
                               (SELECT ph.perceived_difficulty FROM exercise_performance_history ph
                                 WHERE ph.member_id = el.member_id AND ph.workout_exercise_id = el.workout_exercise_id
                                   AND ph.completed_date_only = el.log_date
                                 ORDER BY ph.history_id DESC LIMIT 1) AS feel
                        FROM exercise_logs el
                        WHERE el.member_id = :mid AND el.log_date = CURDATE() AND el.workout_exercise_id IN ($in)")
               ->bind(':mid', $member_id)->resultSet();
    $out = [];
    foreach ($rows as $r) {
        $weid = (int)$r['workout_exercise_id'];
        $out[$weid] = ['sets' => wk_log_sets($r, $modes[$weid] ?? 'load'), 'feel' => $r['feel'] ?: null];
    }
    return $out;
}

/**
 * The best the member had reached on an exercise before $before (Y-m-d), in
 * the exercise's unit — what a new log has to beat to be a personal record.
 */
function wk_best_before($db, int $member_id, array $ex, string $before): float {
    $mode = wk_track_mode($ex);
    $rows = $db->query("SELECT el.sets_completed, el.reps_completed, el.weight_used, " . wk_set_col($db) . "
                        FROM exercise_logs el
                        JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                        WHERE el.member_id = :mid AND we.exercise_id = :eid AND el.log_date < :before")
               ->bind(':mid', $member_id)->bind(':eid', (int)$ex['exercise_id'])->bind(':before', $before)
               ->resultSet();
    $best = 0.0;
    foreach ($rows as $r) {
        $best = max($best, wk_log_stats(wk_log_sets($r, $mode), $mode)['top']);
    }
    return $best;
}

/**
 * The member's active self-generated plan, its days in order (with exercise
 * ids) and their exercise rows — one query for the whole plan instead of
 * one per day. Returns null when there's no active plan.
 */
function wk_load_plan($db, int $member_id): ?array {
    $program = $db->query("SELECT wp.*, wst.display_name AS split_name, wst.template_key AS split_key
                           FROM workout_programs wp
                           LEFT JOIN workout_split_templates wst ON wst.template_id = wp.split_template_id
                           WHERE wp.member_id = :mid AND wp.is_active = 1 AND wp.created_by = 'system'
                           ORDER BY wp.created_at DESC LIMIT 1")
                  ->bind(':mid', $member_id)->single();
    if (!$program) return null;

    $days = $db->query("SELECT * FROM workout_days WHERE program_id = :pid ORDER BY day_number, day_id")
               ->bind(':pid', $program['program_id'])->resultSet();

    $rows = $db->query("SELECT we.workout_exercise_id, we.day_id, we.exercise_id, we.sets, we.reps,
                               we.rest_seconds, we.weight_recommended, we.order_number,
                               e.exercise_name, e.instructions, e.tips, e.gif_url, e.image_url,
                               e.video_url, e.movement_type, e.difficulty, e.equipment_id,
                               ec.category_name, eq.equipment_name
                        FROM workout_exercises we
                        JOIN workout_days wd ON wd.day_id = we.day_id
                        JOIN exercises e ON e.exercise_id = we.exercise_id
                        LEFT JOIN exercise_categories ec ON ec.category_id = e.category_id
                        LEFT JOIN equipment_types eq ON eq.equipment_id = e.equipment_id
                        WHERE wd.program_id = :pid
                        ORDER BY wd.day_number, we.order_number, we.workout_exercise_id")
               ->bind(':pid', $program['program_id'])->resultSet();

    $by_day = [];
    foreach ($rows as $r) $by_day[(int)$r['day_id']][] = $r;
    foreach ($days as &$d) {
        $d['exercises'] = $by_day[(int)$d['day_id']] ?? [];
        $d['ex_ids']    = array_map(fn($e) => (int)$e['workout_exercise_id'], $d['exercises']);
    }
    unset($d);

    return ['program' => $program, 'days' => $days];
}

/** Stylised front + back body used by the muscle maps (regions keyed by data-m). */
function wk_body_figures(): string {
    $base = '<g class="wk-fig-base">
        <circle cx="50" cy="14" r="10"/><rect x="45" y="22" width="10" height="10" rx="3"/>
        <path d="M33,33 Q50,27 67,33 L66,62 Q63.5,90 66,108 L34,108 Q36.5,90 34,62 Z"/>
        <rect x="19.5" y="35" width="11" height="33" rx="5.5"/><rect x="69.5" y="35" width="11" height="33" rx="5.5"/>
        <rect x="16.5" y="66" width="10" height="38" rx="5"/><rect x="73.5" y="66" width="10" height="38" rx="5"/>
        <circle cx="21.5" cy="108" r="4.5"/><circle cx="78.5" cy="108" r="4.5"/>
        <rect x="35" y="104" width="14.5" height="58" rx="7"/><rect x="50.5" y="104" width="14.5" height="58" rx="7"/>
        <rect x="36" y="159" width="12" height="46" rx="6"/><rect x="52" y="159" width="12" height="46" rx="6"/>
        <ellipse cx="42" cy="207" rx="6.5" ry="3.2"/><ellipse cx="58" cy="207" rx="6.5" ry="3.2"/>
    </g>';
    $front = '<svg class="wk-fig" viewBox="0 0 100 214" aria-hidden="true">' . $base . '
        <ellipse data-m="delts" cx="29" cy="39.5" rx="6.8" ry="6.2"/><ellipse data-m="delts" cx="71" cy="39.5" rx="6.8" ry="6.2"/>
        <path data-m="chest" d="M49,37.5 C43,35.5 36.5,36.5 35,41.5 C34,47.5 37.5,53 43.5,54 C47,54.5 49,52.5 49,50 Z"/>
        <path data-m="chest" d="M51,37.5 C57,35.5 63.5,36.5 65,41.5 C66,47.5 62.5,53 56.5,54 C53,54.5 51,52.5 51,50 Z"/>
        <ellipse data-m="biceps" cx="25" cy="54" rx="4.3" ry="9"/><ellipse data-m="biceps" cx="75" cy="54" rx="4.3" ry="9"/>
        <ellipse data-m="forearms" cx="21.5" cy="84" rx="3.8" ry="13"/><ellipse data-m="forearms" cx="78.5" cy="84" rx="3.8" ry="13"/>
        <rect data-m="abs" x="43.5" y="57" width="13" height="35" rx="4.5"/>
        <ellipse data-m="obliques" cx="38.6" cy="76" rx="3.4" ry="13"/><ellipse data-m="obliques" cx="61.4" cy="76" rx="3.4" ry="13"/>
        <ellipse data-m="quads" cx="42.2" cy="130" rx="6.2" ry="20"/><ellipse data-m="quads" cx="57.8" cy="130" rx="6.2" ry="20"/>
        <ellipse data-m="calves" cx="42" cy="180" rx="4.2" ry="14"/><ellipse data-m="calves" cx="58" cy="180" rx="4.2" ry="14"/>
        <g class="wk-fig-lines"><line x1="50" y1="58" x2="50" y2="91"/><line x1="44" y1="66" x2="56" y2="66"/><line x1="44" y1="74.5" x2="56" y2="74.5"/><line x1="44" y1="83" x2="56" y2="83"/></g>
    </svg>';
    $back = '<svg class="wk-fig" viewBox="0 0 100 214" aria-hidden="true">' . $base . '
        <path data-m="traps" d="M50,27.5 L61.5,34.5 L55.5,45 L50,49 L44.5,45 L38.5,34.5 Z"/>
        <ellipse data-m="delts" cx="29" cy="39.5" rx="6.8" ry="6.2"/><ellipse data-m="delts" cx="71" cy="39.5" rx="6.8" ry="6.2"/>
        <path data-m="lats" d="M45.5,46.5 C40,47.5 35.5,52.5 35.5,60 C35.5,70 38.5,79.5 44.5,86 L48.5,86 L48.5,50.5 Z"/>
        <path data-m="lats" d="M54.5,46.5 C60,47.5 64.5,52.5 64.5,60 C64.5,70 61.5,79.5 55.5,86 L51.5,86 L51.5,50.5 Z"/>
        <ellipse data-m="triceps" cx="25" cy="55" rx="4.3" ry="9.5"/><ellipse data-m="triceps" cx="75" cy="55" rx="4.3" ry="9.5"/>
        <ellipse data-m="forearms" cx="21.5" cy="84" rx="3.8" ry="13"/><ellipse data-m="forearms" cx="78.5" cy="84" rx="3.8" ry="13"/>
        <rect data-m="lowerback" x="44.5" y="86.5" width="11" height="14" rx="4"/>
        <ellipse data-m="glutes" cx="43.2" cy="113.5" rx="7" ry="8.2"/><ellipse data-m="glutes" cx="56.8" cy="113.5" rx="7" ry="8.2"/>
        <ellipse data-m="hamstrings" cx="42.2" cy="140" rx="6" ry="17"/><ellipse data-m="hamstrings" cx="57.8" cy="140" rx="6" ry="17"/>
        <ellipse data-m="calves" cx="42" cy="178" rx="5" ry="14"/><ellipse data-m="calves" cx="58" cy="178" rx="5" ry="14"/>
        <g class="wk-fig-lines"><line x1="50" y1="50" x2="50" y2="86"/></g>
    </svg>';
    return '<div class="wk-figs">
        <figure class="wk-fig-wrap">' . $front . '<figcaption class="wk-fig-cap">Front</figcaption></figure>
        <figure class="wk-fig-wrap">' . $back . '<figcaption class="wk-fig-cap">Back</figcaption></figure>
    </div>';
}
