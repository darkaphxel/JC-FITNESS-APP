<?php
// ============================================================================
// TRAINER — training flow helpers (no output)
//
// Shared by Sessions (schedule_calendar.php), the Workout Planner
// (create_routine.php), the Record Session logbook (record_session.php), the
// dashboard home, the session drawer (ajax_get_session_details.php) and
// training_api.php, so "what state is this session in", "what's its next
// step" and "how is a workout saved / a set logged" give one answer
// everywhere.
//
// Data shape (unchanged — member My Schedule / dashboard / player read it):
// one trainer workout per session = workout_programs (created_by 'trainer',
// 1 week, start = end = session date) → 1 workout_days row → workout_exercises,
// linked by workout_schedule.session_id and sessions.workout_day_id.
// Exercise logs mirror member/workout_api.php log_completion (set_data,
// "How did it feel?", records), dated to the session day.
// ============================================================================

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ui.php';               // jcE, jcRowMenu, jcStatusBadge
require_once __DIR__ . '/../member/workout_helpers.php';   // wk_* (read-only reuse: modes, targets, history)

const TR_OPEN_STATUSES = ['Scheduled', 'Confirmed', 'Rescheduled'];
const TR_GROUPS = ['Chest', 'Back', 'Legs', 'Shoulders', 'Biceps', 'Triceps', 'Core', 'Full Body', 'Cardio', 'Mobility', 'Other'];

// ── Small formatting helpers ────────────────────────────────────────────────
if (!function_exists('jcE')) {
    function jcE($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
}
/** Text saved through the legacy sanitize() is HTML-encoded: decode once, escape on output. */
function trDec($s): string { return html_entity_decode(trim((string)$s), ENT_QUOTES, 'UTF-8'); }
/** Plain text for a new write: no tags, single spaces (line breaks kept when $multi), at most $max characters. */
function trClean($s, int $max = 255, bool $multi = false): string {
    $s = strip_tags(trDec($s));
    $s = $multi ? preg_replace("/[ \t]+/", ' ', str_replace("\r", '', $s)) : preg_replace('/\s+/', ' ', $s);
    return mb_substr(trim((string)$s), 0, $max);
}
function trName(array $r): string { return trim(trDec($r['first_name'] ?? '') . ' ' . trDec($r['last_name'] ?? '')) ?: 'Member'; }
function trFirst(array $r): string { return trDec($r['first_name'] ?? '') ?: 'Member'; }
function trInitials(array $r): string {
    $i = mb_strtoupper(mb_substr(trDec($r['first_name'] ?? ''), 0, 1) . mb_substr(trDec($r['last_name'] ?? ''), 0, 1));
    return $i !== '' ? $i : '?';
}
function trPhoto($path): string { return $path ? BASE_PATH . '/' . ltrim((string)$path, '/') : ''; }
/** Round avatar: photo with an initials fallback. */
function trAvatar(array $r, int $size = 36): string {
    $photo = trPhoto($r['profile_photo'] ?? '');
    $ini = jcE(trInitials($r));
    return '<span class="tr-av" style="--tr-av:' . $size . 'px" aria-hidden="true">'
         . ($photo ? '<img src="' . jcE($photo) . '" alt="" data-initials="' . $ini . '" onerror="jcAvatarFallback(this)" loading="lazy">' : '<span>' . $ini . '</span>')
         . '</span>';
}
function trNum($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); }
function trGoalLabel($g): string { return $g ? ucwords(str_replace('_', ' ', (string)$g)) : ''; }
function trLevel($l): string { $l = strtolower(trim((string)$l)); return in_array($l, ['beginner', 'intermediate', 'advanced'], true) ? $l : 'beginner'; }
/** members.fitness_goal has 9 values; workout_programs.program_type (and the rep schemes) know 5. */
function trProgramType($goal): string {
    $g = strtolower(trim((string)$goal));
    if (in_array($g, ['weight_loss', 'muscle_gain', 'strength', 'endurance', 'toning'], true)) return $g;
    return $g === 'sports_training' ? 'endurance' : 'toning'; // general_fitness, flexibility, rehabilitation
}
/** 'Today' · 'Tomorrow' · 'Yesterday' · 'Wed, Oct 14' */
function trDayLabel(string $date, ?string $today = null): string {
    $today = $today ?? date('Y-m-d');
    if ($date === $today) return 'Today';
    if ($date === date('Y-m-d', strtotime($today . ' +1 day'))) return 'Tomorrow';
    if ($date === date('Y-m-d', strtotime($today . ' -1 day'))) return 'Yesterday';
    return date('D, M j', strtotime($date));
}
/** '9:00–10:00 AM' · '11:30 AM–1:00 PM' */
function trTimeRange($start, $end): string {
    $a = strtotime((string)$start); $b = $end ? strtotime((string)$end) : false;
    if (!$a) return '';
    if (!$b) return date('g:i A', $a);
    return date('g:i', $a) . (date('A', $a) !== date('A', $b) ? ' ' . date('A', $a) : '') . '–' . date('g:i A', $b);
}

// ── Who is signed in ────────────────────────────────────────────────────────
function trTrainer($db, int $user_id): ?array {
    $t = $db->query("SELECT t.trainer_id, t.trainer_code, t.branch_id, t.user_id, u.first_name, u.last_name
                     FROM trainers t JOIN users u ON u.user_id = t.user_id WHERE t.user_id = :uid")
            ->bind(':uid', $user_id)->single();
    return $t ?: null;
}

/** One of this trainer's own members (primary_trainer_id) — null when not theirs. */
function trMember($db, int $trainer_id, int $member_id): ?array {
    if ($member_id <= 0) return null;
    $m = $db->query("SELECT m.member_id, m.user_id, m.member_code, m.fitness_goal, m.fitness_level, m.health_conditions,
                            m.membership_status, m.membership_end_date, m.weight, m.workout_days, m.preferred_workout_time,
                            u.first_name, u.last_name, u.profile_photo, u.email
                     FROM members m JOIN users u ON u.user_id = m.user_id
                     WHERE m.member_id = :mid AND m.primary_trainer_id = :tid")
            ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single();
    return $m ?: null;
}

// ── Sessions ────────────────────────────────────────────────────────────────
function trSessionSelect(): string {
    return "SELECT s.session_id, s.member_id, s.trainer_id, s.session_date, s.start_time, s.end_time, s.status,
                   s.notes, s.session_type, s.workout_day_id, s.completed_at,
                   u.first_name, u.last_name, u.profile_photo, m.member_code, m.user_id AS member_user_id,
                   m.health_conditions, m.fitness_goal, m.fitness_level, m.membership_status,
                   wd.day_id AS plan_day_id, wd.focus_area AS plan_focus, wd.day_name AS plan_day_name,
                   wp.program_id AS plan_program_id, wp.program_name AS plan_name, wp.created_by AS plan_source,
                   (SELECT COUNT(*) FROM workout_exercises we WHERE we.day_id = s.workout_day_id) AS plan_ex_count
            FROM sessions s
            JOIN members m ON m.member_id = s.member_id
            JOIN users u ON u.user_id = m.user_id
            LEFT JOIN workout_days wd ON wd.day_id = s.workout_day_id
            LEFT JOIN workout_programs wp ON wp.program_id = wd.program_id";
}

/**
 * This trainer's sessions with member + plan info.
 * $o: from, to (Y-m-d, inclusive), statuses (array), not_statuses (array), member_id, ids (array),
 *     order ('asc'|'desc'), limit
 */
function trSessions($db, int $trainer_id, array $o = []): array {
    $where = ['s.trainer_id = :tid']; $p = [':tid' => $trainer_id];
    if (!empty($o['from'])) { $where[] = 's.session_date >= :from'; $p[':from'] = $o['from']; }
    if (!empty($o['to']))   { $where[] = 's.session_date <= :to';   $p[':to']   = $o['to']; }
    if (!empty($o['member_id'])) { $where[] = 's.member_id = :mid'; $p[':mid'] = (int)$o['member_id']; }
    if (!empty($o['statuses'])) {
        $in = [];
        foreach (array_values($o['statuses']) as $i => $st) { $in[] = ":st$i"; $p[":st$i"] = $st; }
        $where[] = 's.status IN (' . implode(',', $in) . ')';
    }
    if (!empty($o['not_statuses'])) {
        $in = [];
        foreach (array_values($o['not_statuses']) as $i => $st) { $in[] = ":nst$i"; $p[":nst$i"] = $st; }
        $where[] = 's.status NOT IN (' . implode(',', $in) . ')';
    }
    if (isset($o['ids'])) {
        $ids = array_values(array_filter(array_map('intval', (array)$o['ids'])));
        if (!$ids) return [];
        $where[] = 's.session_id IN (' . implode(',', $ids) . ')';
    }
    $dir = ($o['order'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
    $sql = trSessionSelect() . ' WHERE ' . implode(' AND ', $where) . " ORDER BY s.session_date $dir, s.start_time $dir"
         . (!empty($o['limit']) ? ' LIMIT ' . (int)$o['limit'] : '');
    $q = $db->query($sql);
    foreach ($p as $k => $v) $q->bind($k, $v);
    return $q->resultSet();
}

function trSessionRow($db, int $trainer_id, int $session_id): ?array {
    $rows = trSessions($db, $trainer_id, ['ids' => [$session_id]]);
    return $rows[0] ?? null;
}

/** A plan = the session's workout day belongs to a trainer-made workout (a member's own plan day doesn't count). */
function trHasPlan(array $s): bool {
    return !empty($s['plan_day_id']) && ($s['plan_source'] ?? '') === 'trainer' && (int)($s['plan_ex_count'] ?? 1) > 0;
}

/** needs_plan · planned · today · overdue · done · no_show · cancelled */
function trSessionState(array $s, ?string $today = null): string {
    $today = $today ?? date('Y-m-d');
    switch ((string)($s['status'] ?? '')) {
        case 'Completed': return 'done';
        case 'No-Show':   return 'no_show';
        case 'Cancelled': return 'cancelled';
    }
    $d = (string)$s['session_date'];
    if ($d < $today)   return 'overdue';
    if ($d === $today) return 'today';
    return trHasPlan($s) ? 'planned' : 'needs_plan';
}

/** The ONE next step a session offers — the same button on every page. */
function trNextAction(array $s, ?string $state = null): array {
    $state = $state ?? trSessionState($s);
    $id = (int)$s['session_id'];
    switch ($state) {
        case 'needs_plan': return ['key' => 'plan',    'label' => 'Plan workout',   'icon' => 'fa-plus',            'url' => "create_routine.php?session_id=$id", 'tone' => 'primary',   'title' => 'Workout Planner'];
        case 'planned':    return ['key' => 'edit',    'label' => 'Edit plan',      'icon' => 'fa-pen',             'url' => "create_routine.php?session_id=$id", 'tone' => 'secondary', 'title' => 'Workout Planner'];
        case 'today':      return ['key' => 'start',   'label' => 'Start session',  'icon' => 'fa-play',            'url' => "record_session.php?session_id=$id", 'tone' => 'primary',   'title' => 'Record Session'];
        case 'overdue':    return ['key' => 'record',  'label' => 'Record session', 'icon' => 'fa-clipboard-check', 'url' => "record_session.php?session_id=$id", 'tone' => 'warning',   'title' => 'Record Session'];
        case 'done':       return ['key' => 'summary', 'label' => 'View summary',   'icon' => 'fa-list-check',      'url' => "record_session.php?session_id=$id", 'tone' => 'secondary', 'title' => 'Session summary'];
        default:           return ['key' => 'details', 'label' => 'Details',        'icon' => 'fa-circle-info',     'url' => null,                                'tone' => 'ghost',     'title' => ''];
    }
}

/** Badge for the state: [label, jc-badge variant]. */
function trStateBadge(string $state, array $s = []): array {
    switch ($state) {
        case 'needs_plan': return ['No plan yet', 'warning'];
        case 'planned':    return ['Planned', 'success'];
        case 'today':      return [trHasPlan($s) ? 'Ready' : 'No plan yet', trHasPlan($s) ? 'success' : 'warning'];
        case 'overdue':    return ['To record', 'warning'];
        case 'done':       return ['Completed', 'completed'];
        case 'no_show':    return ['No-show', 'danger'];
        case 'cancelled':  return ['Cancelled', 'neutral'];
    }
    return [(string)($s['status'] ?? ''), 'neutral'];
}

/** "Upper Body · 6 exercises" for a planned session, '' otherwise. */
function trPlanLabel(array $s): string {
    if (!trHasPlan($s)) return '';
    $name = trDec($s['plan_focus'] ?? '') ?: (trDec($s['plan_name'] ?? '') ?: 'Workout');
    $n = (int)($s['plan_ex_count'] ?? 0);
    return $name . ' · ' . $n . ' exercise' . ($n === 1 ? '' : 's');
}

/** ⋯ menu items for a session (jcRowMenu shape). */
function trSessionMenuItems(array $s, string $state): array {
    $id = (int)$s['session_id']; $mid = (int)$s['member_id'];
    $name = jcE(json_encode(trName($s), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP));
    $date = jcE(json_encode((string)$s['session_date']));
    $open = in_array($state, ['needs_plan', 'planned', 'today', 'overdue'], true);
    $items = [['label' => 'Session details', 'icon' => 'fa-circle-info', 'attrs' => 'onclick="TR.session(' . $id . ')"']];
    if ($state === 'today' || $state === 'overdue') {
        $items[] = ['label' => trHasPlan($s) ? 'Edit plan' : 'Plan workout', 'icon' => trHasPlan($s) ? 'fa-pen' : 'fa-dumbbell',
                    'attrs' => 'onclick="TR.go(\'create_routine.php?session_id=' . $id . '\', \'Workout Planner\')"'];
    }
    if ($open && $state !== 'overdue') $items[] = ['label' => 'Move to another time', 'icon' => 'fa-calendar-day', 'attrs' => 'onclick="TR.move(' . $id . ')"'];
    if ($state === 'today' || $state === 'overdue') $items[] = ['label' => 'Mark as no-show', 'icon' => 'fa-user-slash', 'attrs' => 'onclick="TR.noShow(' . $id . ', ' . $name . ')"'];
    if ($open && $state !== 'overdue') $items[] = ['label' => 'Cancel session', 'icon' => 'fa-xmark', 'danger' => true, 'attrs' => 'onclick="TR.cancel(' . $id . ', ' . $name . ', ' . $date . ')"'];
    $items[] = 'divider';
    $items[] = ['label' => 'Message', 'icon' => 'fa-comment', 'attrs' => 'onclick="TR.go(\'messages.php?member_id=' . $mid . '\', \'Messages\')"'];
    $items[] = ['label' => 'Member progress', 'icon' => 'fa-chart-line', 'attrs' => 'onclick="TR.go(\'member_progress.php?id=' . $mid . '\', \'Member Progress\')"'];
    $items[] = ['label' => 'Book another session', 'icon' => 'fa-calendar-plus', 'attrs' => 'onclick="TR.book({member_id: ' . $mid . '})"'];
    return $items;
}

/** onclick for a next-step button: SPA navigation, or the drawer when there is nowhere to go. */
function trActionAttr(array $act, int $session_id): string {
    if (!$act['url']) return 'onclick="TR.session(' . $session_id . ')"';
    return 'onclick="TR.go(' . jcE(json_encode($act['url'])) . ', ' . jcE(json_encode($act['title'])) . ')"';
}
function trActionButton(array $s, array $act, string $size = 'jc-btn--sm'): string {
    return '<button type="button" class="jc-btn ' . $size . ' jc-btn--' . jcE($act['tone']) . '" ' . trActionAttr($act, (int)$s['session_id']) . '>'
         . '<i class="fa-solid ' . jcE($act['icon']) . '" aria-hidden="true"></i>' . jcE($act['label']) . '</button>';
}

/**
 * One session row — the same everywhere (Sessions agenda, dashboard home,
 * Record Session picker): time · member (opens the drawer) · state, plan,
 * health note · the ONE next-step button · ⋯ menu.
 * $o: today, show_date (bool: date under the time instead of the end time), now ('Now' | 'Next up'), flag (alert text)
 */
function trRowHtml(array $s, array $o = []): string {
    $today = $o['today'] ?? date('Y-m-d');
    $id    = (int)$s['session_id'];
    $state = trSessionState($s, $today);
    $act   = trNextAction($s, $state);
    [$bl, $bv] = trStateBadge($state, $s);
    $quiet = in_array($state, ['done', 'no_show', 'cancelled'], true);
    $cls = 'tr-row' . (!empty($o['now']) ? ' is-now' : '') . ($quiet ? ' is-quiet' : '') . ($state === 'cancelled' ? ' is-cancelled' : '');

    $sub = !empty($o['show_date']) ? trDayLabel((string)$s['session_date'], $today) : 'to ' . date('g:i A', strtotime((string)$s['end_time']));
    $time = '<div class="tr-row-time">' . date('g:i A', strtotime((string)$s['start_time'])) . '<small>' . jcE($sub) . '</small>'
          . (!empty($o['now']) ? '<span class="tr-now-tag' . ($o['now'] === 'Now' ? '' : ' tr-now-tag--next') . '">' . jcE($o['now']) . '</span>' : '') . '</div>';

    $meta = '<span class="jc-badge jc-badge--' . jcE($bv) . '">' . jcE($bl) . '</span>';
    if (trHasPlan($s)) {
        $meta .= '<span class="tr-plan"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>' . jcE(trPlanLabel($s)) . '</span>';
    }
    $health = trDec($s['health_conditions'] ?? '');
    if ($health !== '' && !in_array(strtolower($health), ['none', 'n/a', 'na', 'no'], true)) {
        $meta .= '<span class="tr-health" data-jc-tip="' . jcE('Health note: ' . $health) . '"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i>Health note</span>';
    }
    if (!empty($o['flag'])) $meta .= '<span class="tr-row-flag"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>' . jcE($o['flag']) . '</span>';

    $who = '<div class="tr-row-who">' . trAvatar($s, 40) . '<div class="tr-row-text">'
         . '<button type="button" class="tr-row-name" onclick="TR.session(' . $id . ')" title="Session details">' . jcE(trName($s)) . '</button>'
         . '<div class="tr-row-meta">' . $meta . '</div></div></div>';

    return '<div class="' . $cls . '" data-sid="' . $id . '">' . $time . $who
         . '<div class="tr-row-acts">' . trActionButton($s, $act) . jcRowMenu(trSessionMenuItems($s, $state), 'More for ' . trName($s)) . '</div></div>';
}

/** 'Now' for the session happening, 'Next up' for the next open one today — keyed by session_id. */
function trNowMarks(array $todayRows): array {
    $now = date('H:i:s'); $marks = []; $next = null;
    foreach ($todayRows as $s) {
        if (!in_array($s['status'], TR_OPEN_STATUSES, true)) continue;
        if ($s['start_time'] <= $now && $s['end_time'] > $now) $marks[(int)$s['session_id']] = 'Now';
        elseif ($s['start_time'] > $now && $next === null) $next = (int)$s['session_id'];
    }
    if ($next !== null) $marks[$next] = 'Next up';
    return $marks;
}

// ── Exercises ───────────────────────────────────────────────────────────────
function trExerciseCols(): string {
    return "e.exercise_id, e.exercise_name, e.difficulty, e.movement_type, e.gif_url, e.image_url, e.video_url,
            e.instructions, e.tips, e.category_id, e.equipment_id, ec.category_name, eq.equipment_name";
}
function trExerciseJoins(): string {
    return "LEFT JOIN exercise_categories ec ON ec.category_id = e.category_id
            LEFT JOIN equipment_types eq ON eq.equipment_id = e.equipment_id";
}

/** Exercise rows by id (keyed by exercise_id). */
function trExerciseRows($db, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $rows = $db->query("SELECT " . trExerciseCols() . " FROM exercises e " . trExerciseJoins() . "
                        WHERE e.exercise_id IN (" . implode(',', $ids) . ")")->resultSet();
    $out = [];
    foreach ($rows as $r) $out[(int)$r['exercise_id']] = $r;
    return $out;
}

/** A workout day's exercises in order, with exercise info. */
function trPlanItems($db, int $day_id): array {
    if ($day_id <= 0) return [];
    return $db->query("SELECT we.workout_exercise_id, we.sets, we.reps, we.rest_seconds, we.weight_recommended, we.order_number,
                              " . trExerciseCols() . "
                       FROM workout_exercises we
                       JOIN exercises e ON e.exercise_id = we.exercise_id
                       " . trExerciseJoins() . "
                       WHERE we.day_id = :d ORDER BY we.order_number, we.workout_exercise_id")
              ->bind(':d', $day_id)->resultSet();
}

/** The picture for a row: a still image for list thumbnails, the GIF where it's shown large. */
function trThumb(array $r): string {
    $src = $r['image_url'] ?: ($r['gif_url'] ?: '');
    return $src ? wk_media_url($src, 240) : '';
}
function trMedia(array $r): string {
    $src = $r['gif_url'] ?: ($r['image_url'] ?: '');
    return $src ? wk_media_url($src, 900) : '';
}

/**
 * A planned target in the exercise's own unit. Timed moves keep the seconds a
 * trainer typed ("30-45s"); older plans only stored a rep range there, so
 * those get the member side's hold time for the level (wk_target).
 */
function trTargetText(array $r, string $level): string {
    $mode = wk_track_mode($r);
    $reps = trim((string)($r['reps'] ?? ''));
    if ($mode === 'time') {
        if ($reps !== '' && preg_match('/s\s*$/i', $reps)) return preg_replace('/\s*s\s*$/i', '', $reps);
        return wk_target($r, $level)['text'];
    }
    return $reps !== '' ? $reps : wk_target($r, $level)['text'];
}

/** What the planner / logbook works with for one exercise. */
function trItem(array $r, string $level, array $over = []): array {
    $mode = wk_track_mode($r);
    $group = wk_muscle_group($r['category_name'] ?? null, $r['exercise_name'] ?? '');
    $item = [
        'eid'    => (int)$r['exercise_id'],
        'weid'   => (int)($r['workout_exercise_id'] ?? 0),
        'name'   => trDec($r['exercise_name']),
        'group'  => $group,
        'color'  => wk_group_color($group),
        'equip'  => (string)(wk_equipment($r) ?? ''),
        'mode'   => $mode,
        'diff'   => (string)($r['difficulty'] ?? ''),
        'thumb'  => trThumb($r),
        'media'  => trMedia($r),
        'how'    => trDec($r['instructions'] ?? ''),
        'sets'   => max(1, min(10, (int)($r['sets'] ?? 3))),
        'target' => trTargetText($r, $level),
        'rest'   => max(0, (int)($r['rest_seconds'] ?? 60)),
        'weight' => $mode === 'load' ? trim((string)($r['weight_recommended'] ?? '')) : '',
    ];
    return array_merge($item, $over);
}

/** Last time / best / tip per exercise, measured in each exercise's own unit. Keyed by exercise_id. */
function trHints($db, int $member_id, array $rows, string $before, string $level): array {
    if (!$rows || $member_id <= 0) return [];
    $hist = wk_exercise_history($db, $member_id, $rows, $before);
    $feel = wk_exercise_feel($db, $member_id, array_map(fn($r) => (int)$r['exercise_id'], $rows));
    $out = [];
    foreach ($rows as $r) {
        $eid = (int)$r['exercise_id'];
        $h = $hist[$eid] ?? null;
        $mode = wk_track_mode($r);
        $hint = wk_load_hint($r, $h, $feel[$eid] ?? null, $level);
        $lastTop = 0.0;
        foreach (($h['last_sets'] ?? []) as $s) $lastTop = max($lastTop, $mode === 'load' ? $s['w'] : ($mode === 'time' ? $s['t'] : $s['r']));
        $out[$eid] = [
            'last'      => $h ? $h['last_label'] : '',
            'last_date' => $h['last_date'] ?? null,
            'last_sets' => $h['last_sets'] ?? [],
            'best'      => $h ? (float)$h['pr'] : 0.0,
            'best_text' => $h && $h['pr'] > 0 ? wk_fmt_metric($h['pr'], $mode) : '',
            'hint'      => ['kind' => $hint['kind'], 'value' => $hint['value'], 'label' => $hint['label'], 'tip' => $hint['tip'][1] ?? ''],
            // a load to start from: what was lifted last time, else the coach target
            'suggest'   => $mode === 'load' ? ($lastTop > 0 ? trNum($lastTop) : '') : '',
        ];
    }
    return $out;
}

/**
 * The exercise library for the picker: every exercise with its muscle group,
 * equipment and unit (inferred where the row has none), and how often this
 * member has done it.
 */
function trLibrary($db, int $member_id = 0): array {
    $rows = $db->query("SELECT " . trExerciseCols() . " FROM exercises e " . trExerciseJoins() . " ORDER BY e.exercise_name")->resultSet();
    $used = [];
    if ($member_id > 0) {
        $u = $db->query("SELECT we.exercise_id, MAX(el.log_date) AS last_date, COUNT(DISTINCT el.log_date) AS n
                         FROM exercise_logs el JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                         WHERE el.member_id = :mid GROUP BY we.exercise_id")->bind(':mid', $member_id)->resultSet();
        foreach ($u as $x) $used[(int)$x['exercise_id']] = [(string)$x['last_date'], (int)$x['n']];
    }
    $items = [];
    foreach ($rows as $r) {
        $eid = (int)$r['exercise_id'];
        $group = wk_muscle_group($r['category_name'] ?? null, $r['exercise_name']);
        $items[] = [
            'eid'   => $eid,
            'name'  => trDec($r['exercise_name']),
            'group' => $group,
            'color' => wk_group_color($group),
            'equip' => (string)(wk_equipment($r) ?? ''),
            'mode'  => wk_track_mode($r),
            'move'  => (string)($r['movement_type'] ?? ''),
            'diff'  => (string)($r['difficulty'] ?? ''),
            'thumb' => trThumb($r),
            'used'  => $used[$eid][1] ?? 0,
            'last'  => $used[$eid][0] ?? null,
        ];
    }
    return $items;
}

// ── Starting points ─────────────────────────────────────────────────────────
function trTemplateKinds(): array {
    return [
        'full_body' => ['Full body', 'fa-person-running'],
        'upper'     => ['Upper body', 'fa-hand-fist'],
        'lower'     => ['Lower body', 'fa-person-walking'],
        'push'      => ['Push', 'fa-arrow-up-from-bracket'],
        'pull'      => ['Pull', 'fa-arrow-down-to-bracket'],
        'core'      => ['Core & conditioning', 'fa-fire'],
    ];
}
/** Slots per template: [muscle group, prefer compound?] */
function trTemplateRecipe(string $kind): array {
    $r = [
        'full_body' => [['Legs', true], ['Chest', true], ['Back', true], ['Shoulders', false], ['Legs', false], ['Core', false]],
        'upper'     => [['Chest', true], ['Back', true], ['Shoulders', true], ['Chest', false], ['Back', false], ['Biceps', false], ['Triceps', false]],
        'lower'     => [['Legs', true], ['Legs', true], ['Legs', false], ['Legs', false], ['Legs', false], ['Core', false]],
        'push'      => [['Chest', true], ['Shoulders', true], ['Chest', false], ['Shoulders', false], ['Triceps', false], ['Core', false]],
        'pull'      => [['Back', true], ['Back', true], ['Back', false], ['Biceps', false], ['Biceps', false], ['Core', false]],
        'core'      => [['Core', false], ['Core', false], ['Cardio', false], ['Core', false], ['Cardio', false], ['Mobility', false]],
    ];
    return $r[$kind] ?? $r['full_body'];
}

/**
 * A ready-to-edit workout from the library: one exercise per slot of the
 * template, at the member's level, preferring moves they already know (their
 * loads are on record), then ones with a picture. $seed varies the picks
 * ("Shuffle"); the same seed gives the same workout.
 */
function trTemplate($db, string $kind, array $member, int $seed = 0): array {
    $kinds = trTemplateKinds();
    if (!isset($kinds[$kind])) $kind = 'full_body';
    $level = trLevel($member['fitness_level'] ?? '');
    $goal  = trProgramType($member['fitness_goal'] ?? '');
    $scheme = getRepSchemeFromConfig($goal, $level);
    $rest   = getRestTimeFromConfig($goal);
    $allowed = ['beginner' => ['beginner', ''], 'intermediate' => ['beginner', 'intermediate', ''], 'advanced' => ['beginner', 'intermediate', 'advanced', '']][$level];

    $lib = trLibrary($db, (int)$member['member_id']);
    $picked = []; $ids = [];
    foreach (trTemplateRecipe($kind) as $i => [$group, $compound]) {
        $best = null; $bestScore = null;
        foreach ($lib as $x) {
            if ($x['group'] !== $group || isset($ids[$x['eid']]) || !in_array($x['diff'], $allowed, true)) continue;
            $isCompound = in_array($x['move'], ['compound', 'power', 'unilateral'], true);
            $score = [
                $compound ? (int)$isCompound : 0,
                min(3, $x['used']),                       // moves they know first
                $x['thumb'] !== '' ? 1 : 0,               // then ones with a picture
                crc32($seed . ':' . $x['eid'] . ':' . $i) // then a stable shuffle
            ];
            if ($bestScore === null || $score > $bestScore) { $best = $x; $bestScore = $score; }
        }
        if ($best) { $picked[] = $best['eid']; $ids[$best['eid']] = true; }
    }
    $rows = trExerciseRows($db, $picked);
    $items = [];
    foreach ($picked as $n => $eid) {
        if (!isset($rows[$eid])) continue;
        $r = $rows[$eid];
        $mode = wk_track_mode($r);
        $r['sets'] = $n < 2 ? $scheme['sets'] : max(2, $scheme['sets'] - 1);
        $r['rest_seconds'] = $n < 2 ? $rest + 20 : $rest;
        $r['reps'] = $mode === 'time' ? wk_target($r, $level)['text'] . 's' : $scheme['reps'];
        $items[] = trItem($r, $level);
    }
    return ['items' => $items, 'name' => $kinds[$kind][0], 'focus' => $kinds[$kind][0]];
}

/** The member's most recent trainer workout (a completed session first — what they actually did). */
function trLastWorkout($db, int $member_id, int $exclude_session = 0): ?array {
    $r = $db->query("SELECT s.session_id, s.session_date, s.status, wd.day_id, wd.focus_area, wd.day_name, wp.program_name,
                            (SELECT COUNT(*) FROM workout_exercises we WHERE we.day_id = wd.day_id) AS n
                     FROM sessions s
                     JOIN workout_days wd ON wd.day_id = s.workout_day_id
                     JOIN workout_programs wp ON wp.program_id = wd.program_id AND wp.created_by = 'trainer'
                     WHERE s.member_id = :mid AND s.session_id <> :ex AND s.status IN ('Completed', 'Scheduled', 'Confirmed')
                     HAVING n > 0
                     ORDER BY (s.status = 'Completed') DESC, s.session_date DESC, s.start_time DESC
                     LIMIT 1")
            ->bind(':mid', $member_id)->bind(':ex', $exclude_session)->single();
    if (!$r) return null;
    $r['label'] = (trDec($r['focus_area']) ?: (trDec($r['program_name']) ?: 'Workout')) . ' · ' . date('M j', strtotime($r['session_date']));
    return $r;
}

/** Days of the member's own (self-generated) plan that have exercises. */
function trMemberPlanDays($db, int $member_id): array {
    $plan = wk_load_plan($db, $member_id);
    if (!$plan) return [];
    $out = [];
    foreach ($plan['days'] as $d) {
        if (!$d['exercises']) continue;
        $out[] = ['day_id' => (int)$d['day_id'], 'n' => count($d['exercises']),
                  'label' => 'Day ' . (int)$d['day_number'] . ' · ' . (trDec($d['focus_area'] ?: $d['day_name']) ?: 'Workout')];
    }
    return $out;
}

/** A day of this member's own programs (trainer or system) — null when it isn't theirs. */
function trMemberDay($db, int $member_id, int $day_id): ?array {
    $d = $db->query("SELECT wd.day_id, wd.day_name, wd.focus_area, wp.program_name, wp.created_by
                     FROM workout_days wd JOIN workout_programs wp ON wp.program_id = wd.program_id
                     WHERE wd.day_id = :d AND wp.member_id = :mid")
            ->bind(':d', $day_id)->bind(':mid', $member_id)->single();
    return $d ?: null;
}

/**
 * Exercises to start a workout from.
 * $from: last | template (kind, seed) | plan_day (day_id) | session (src_session) | blank
 * Returns ['items' => [...], 'name' => '', 'focus' => ''] or ['error' => '...'].
 */
function trStartItems($db, int $trainer_id, array $member, string $from, array $o = []): array {
    $level = trLevel($member['fitness_level'] ?? '');
    $mid = (int)$member['member_id'];
    $fromDay = function (int $day_id, string $name) use ($db, $level) {
        $items = array_map(fn($r) => trItem($r, $level, ['weid' => 0]), trPlanItems($db, $day_id));
        return ['items' => $items, 'name' => $name, 'focus' => $name];
    };
    switch ($from) {
        case 'last':
            $last = trLastWorkout($db, $mid, (int)($o['exclude'] ?? 0));
            if (!$last) return ['error' => 'No earlier workout to repeat yet.'];
            return $fromDay((int)$last['day_id'], trDec($last['focus_area']) ?: (trDec($last['program_name']) ?: 'Workout'));
        case 'session':
            $src = (int)($o['src_session'] ?? 0);
            $s = $src ? trSessionRow($db, $trainer_id, $src) : null;
            if (!$s || (int)$s['member_id'] !== $mid || empty($s['plan_day_id'])) return ['error' => 'That workout is not available.'];
            return $fromDay((int)$s['plan_day_id'], trDec($s['plan_focus']) ?: (trDec($s['plan_name']) ?: 'Workout'));
        case 'plan_day':
            $day = trMemberDay($db, $mid, (int)($o['day_id'] ?? 0));
            if (!$day) return ['error' => 'That plan day is not available.'];
            return $fromDay((int)$day['day_id'], trDec($day['focus_area']) ?: (trDec($day['day_name']) ?: 'Workout'));
        case 'template':
            return trTemplate($db, (string)($o['kind'] ?? 'full_body'), $member, (int)($o['seed'] ?? 0));
        default:
            return ['items' => [], 'name' => '', 'focus' => ''];
    }
}

// ── Writers (run inside the caller's transaction) ───────────────────────────
/**
 * Saves the workout for one session — the same rows the old Create Routine
 * wrote, so member My Schedule / dashboard / player keep reading it:
 * the session's previous trainer workout is retired (rows kept, link moved),
 * then a 1-day trainer program + its exercises + the workout_schedule link,
 * and sessions.workout_day_id. A member's own (system) plan is never touched.
 *
 * $items: [['eid', 'sets', 'target', 'rest', 'weight', 'mode'], …] in order
 * $meta:  name, focus, note (shown to the member with the workout)
 * Returns ['program_id', 'day_id', 'map' => [index => workout_exercise_id]].
 */
function trSaveSessionWorkout($db, int $trainer_id, array $member, array $session, array $items, array $meta): array {
    $sid = (int)$session['session_id'];
    $mid = (int)$member['member_id'];
    $old_day = (int)($session['workout_day_id'] ?? 0);

    $db->query("UPDATE workout_programs wp JOIN workout_schedule ws ON ws.program_id = wp.program_id
                SET wp.is_active = 0
                WHERE ws.session_id = :sid AND wp.is_active = 1 AND wp.created_by = 'trainer'")->bind(':sid', $sid)->execute();
    if ($old_day > 0) {
        $db->query("UPDATE workout_programs wp JOIN workout_days wd ON wd.program_id = wp.program_id
                    SET wp.is_active = 0
                    WHERE wd.day_id = :d AND wp.member_id = :mid AND wp.created_by = 'trainer'")
           ->bind(':d', $old_day)->bind(':mid', $mid)->execute();
    }
    $db->query("DELETE FROM workout_schedule WHERE session_id = :sid2")->bind(':sid2', $sid)->execute();

    $name  = trClean($meta['name'] ?? '', 100) ?: (trFirst($member) . "'s workout");
    $focus = trClean($meta['focus'] ?? '', 100);
    $note  = trClean($meta['note'] ?? '', 1000, true);
    $date  = (string)$session['session_date'];

    $db->query("INSERT INTO workout_programs
                    (member_id, trainer_id, program_name, program_type, difficulty_level, duration_weeks, frequency_per_week,
                     is_active, start_date, end_date, notes, created_by, created_at)
                VALUES (:mid, :tid, :name, :type, :lvl, 1, 1, 1, :sd, :ed, :notes, 'trainer', NOW())")
       ->bind(':mid', $mid)->bind(':tid', $trainer_id)->bind(':name', $name)
       ->bind(':type', trProgramType($member['fitness_goal'] ?? ''))->bind(':lvl', trLevel($member['fitness_level'] ?? ''))
       ->bind(':sd', $date)->bind(':ed', $date)->bind(':notes', $note !== '' ? $note : null)->execute();
    $program_id = (int)$db->lastInsertId();

    $est = wk_est_minutes(array_map(fn($i) => ['sets' => $i['sets'] ?? 3, 'rest_seconds' => $i['rest'] ?? 60], $items));
    $db->query("INSERT INTO workout_days (program_id, day_number, day_name, focus_area, duration_minutes, scheduled_dow, created_at)
                VALUES (:pid, 1, :dn, :focus, :dur, :dow, NOW())")
       ->bind(':pid', $program_id)->bind(':dn', $name)->bind(':focus', $focus !== '' ? $focus : null)
       ->bind(':dur', $est)->bind(':dow', date('l', strtotime($date)))->execute();
    $day_id = (int)$db->lastInsertId();

    $map = trInsertExercises($db, $day_id, $items, 1);

    $db->query("INSERT INTO workout_schedule (member_id, trainer_id, program_id, workout_day_id, session_id, scheduled_date, status, created_at)
                VALUES (:mid, :tid, :pid, :did, :sid, :d, 'Scheduled', NOW())")
       ->bind(':mid', $mid)->bind(':tid', $trainer_id)->bind(':pid', $program_id)->bind(':did', $day_id)
       ->bind(':sid', $sid)->bind(':d', $date)->execute();
    $db->query("UPDATE sessions SET workout_day_id = :did WHERE session_id = :sid")->bind(':did', $day_id)->bind(':sid', $sid)->execute();

    return ['program_id' => $program_id, 'day_id' => $day_id, 'map' => $map];
}

/** Exercises onto a day from order $from. Returns [index => workout_exercise_id]. */
function trInsertExercises($db, int $day_id, array $items, int $from): array {
    $map = [];
    $order = $from;
    foreach ($items as $i => $it) {
        $eid = (int)($it['eid'] ?? 0);
        if ($eid <= 0) continue;
        $mode = (string)($it['mode'] ?? 'load');
        $target = trClean($it['target'] ?? '', 40);
        $reps = $mode === 'time' ? ($target !== '' ? preg_replace('/\s*s$/i', '', $target) . 's' : '') : $target;
        $weight = $mode === 'load' ? trClean($it['weight'] ?? '', 20) : '';
        $db->query("INSERT INTO workout_exercises (day_id, exercise_id, sets, reps, rest_seconds, weight_recommended, order_number, created_at)
                    VALUES (:d, :e, :sets, :reps, :rest, :w, :ord, NOW())")
           ->bind(':d', $day_id)->bind(':e', $eid)
           ->bind(':sets', max(1, min(10, (int)($it['sets'] ?? 3))))->bind(':reps', $reps !== '' ? $reps : '10-12')
           ->bind(':rest', max(0, min(600, (int)($it['rest'] ?? 60))))->bind(':w', $weight !== '' ? $weight : null)
           ->bind(':ord', $order++)->execute();
        $map[$i] = (int)$db->lastInsertId();
    }
    return $map;
}

/** Extra exercises added during a session go on the end of its workout. */
function trAppendExercises($db, int $day_id, array $items): array {
    $max = (int)($db->query("SELECT COALESCE(MAX(order_number), 0) AS m FROM workout_exercises WHERE day_id = :d")
                    ->bind(':d', $day_id)->single()['m'] ?? 0);
    return trInsertExercises($db, $day_id, $items, $max + 1);
}

/**
 * One exercise's sets for a session — the shape the member's own player
 * writes (member/workout_api.php log_completion), dated to the session day:
 * exercise_logs' trigger sets log_date = DATE(created_at), so the row is
 * created at the session's date and start time.
 * $ctx:  member_id, member_user_id, session_date, session_dt ('Y-m-d H:i:s')
 * $ex:   workout_exercise_id, exercise_id, exercise_name, equipment_name, movement_type, category_name, sets (planned)
 * $raw:  [['r' => reps, 'w' => kg, 't' => seconds], …] — the sets that were done
 * $feel: easy | moderate | hard | null
 * Returns null when no set counts, else the line for the summary.
 */
function trLogExercise($db, array $ctx, array $ex, array $raw, ?string $feel, string $note): ?array {
    $mode = wk_track_mode($ex);
    $schema = wk_schema($db);
    $sets = [];
    foreach (array_slice($raw, 0, 12) as $s) {
        if (!is_array($s)) continue;
        $r = max(0, min(500, (int)($s['r'] ?? 0)));
        $w = max(0.0, min(999.0, round((float)($s['w'] ?? 0), 2)));
        $t = max(0, min(3600, (int)($s['t'] ?? 0)));
        if ($mode === 'time') { if ($t > 0) $sets[] = ['r' => 0, 'w' => 0.0, 't' => $t]; }
        elseif ($r > 0)       { $sets[] = ['r' => $r, 'w' => $mode === 'load' ? $w : 0.0, 't' => 0]; }
    }
    if (!$sets) return null;

    $member_id = (int)$ctx['member_id'];
    $weid = (int)$ex['workout_exercise_id'];
    $date = (string)$ctx['session_date'];
    $n = count($sets);
    $reps_completed = implode(',', array_map(fn($s) => $mode === 'time' ? $s['t'] : $s['r'], $sets));
    $weight_used = max(array_column($sets, 'w'));
    $set_json = json_encode(array_map(function ($s) use ($mode) {
        if ($mode === 'time') return ['t' => $s['t']];
        return $s['w'] > 0 ? ['r' => $s['r'], 'w' => $s['w']] : ['r' => $s['r']];
    }, $sets));
    $stats  = wk_log_stats($sets, $mode);
    $before = wk_best_before($db, $member_id, $ex, $date);
    $is_pr  = $stats['top'] > 0 && $before > 0 && $stats['top'] > $before;
    $feel   = in_array($feel, ['easy', 'moderate', 'hard', 'failed'], true) ? $feel : null;
    $note   = trClean($note, 500, true);

    $existing = $db->query("SELECT log_id FROM exercise_logs WHERE member_id = :mid AND workout_exercise_id = :weid AND log_date = :d")
                   ->bind(':mid', $member_id)->bind(':weid', $weid)->bind(':d', $date)->single();
    if ($existing) {
        $q = $db->query("UPDATE exercise_logs SET sets_completed = :sets, reps_completed = :reps, weight_used = :w, notes = :notes"
                        . ($schema['sets'] ? ', set_data = :sd' : '') . " WHERE log_id = :id")
                ->bind(':id', $existing['log_id']);
    } else {
        $q = $db->query("INSERT INTO exercise_logs (workout_exercise_id, member_id, log_date, sets_completed, reps_completed, weight_used, notes"
                        . ($schema['sets'] ? ', set_data' : '') . ", created_at)
                         VALUES (:weid, :mid, :d, :sets, :reps, :w, :notes" . ($schema['sets'] ? ', :sd' : '') . ", :created)")
                ->bind(':weid', $weid)->bind(':mid', $member_id)->bind(':d', $date)->bind(':created', $ctx['session_dt']);
    }
    $q->bind(':sets', $n)->bind(':reps', $reps_completed)->bind(':w', $weight_used)->bind(':notes', $note !== '' ? $note : null);
    if ($schema['sets']) $q->bind(':sd', $set_json);
    $q->execute();

    $db->query("INSERT INTO exercise_performance_history
                    (member_id, exercise_id, workout_exercise_id, completed_date, sets_completed, reps_completed, weight_used,
                     all_sets_completed, perceived_difficulty, notes)
                VALUES (:mid, :eid, :weid, :d, :sets, :reps, :w, :all, :diff, :notes)
                ON DUPLICATE KEY UPDATE
                    sets_completed = VALUES(sets_completed), reps_completed = VALUES(reps_completed),
                    weight_used = VALUES(weight_used), all_sets_completed = VALUES(all_sets_completed),
                    perceived_difficulty = IF(:has_diff = 1, VALUES(perceived_difficulty), perceived_difficulty),
                    notes = VALUES(notes)")
       ->bind(':mid', $member_id)->bind(':eid', (int)$ex['exercise_id'])->bind(':weid', $weid)->bind(':d', $date)
       ->bind(':sets', $n)->bind(':reps', $reps_completed)->bind(':w', $weight_used)
       ->bind(':all', $n >= max(1, (int)($ex['sets'] ?? 1)) ? 1 : 0)
       ->bind(':diff', $feel ?? 'moderate')->bind(':has_diff', $feel !== null ? 1 : 0)
       ->bind(':notes', $note !== '' ? $note : null)->execute();

    // Records: kg for loaded lifts, reps for bodyweight moves, seconds for holds (member's rules)
    $type = ['load' => 'weight_pr', 'reps' => 'reps_pr', 'time' => 'time_pr'][$mode];
    if ($type === 'weight_pr' || $schema['milestones']) {
        $mine = $db->query("SELECT milestone_id FROM progress_milestones
                            WHERE member_id = :mid AND exercise_name = :name AND achieved_date = :d
                              AND milestone_type IN ('weight_pr','reps_pr','time_pr') LIMIT 1")
                   ->bind(':mid', $member_id)->bind(':name', $ex['exercise_name'])->bind(':d', $date)->single();
        if ($is_pr && $mine) {
            $db->query("UPDATE progress_milestones SET milestone_type = :type, milestone_value = :val WHERE milestone_id = :id")
               ->bind(':type', $type)->bind(':val', trNum($stats['top']))->bind(':id', $mine['milestone_id'])->execute();
        } elseif ($is_pr) {
            $db->query("INSERT INTO progress_milestones (member_id, exercise_name, milestone_type, milestone_value, achieved_date)
                        VALUES (:mid, :name, :type, :val, :d)")
               ->bind(':mid', $member_id)->bind(':name', $ex['exercise_name'])->bind(':type', $type)
               ->bind(':val', trNum($stats['top']))->bind(':d', $date)->execute();
            if (!empty($ctx['member_user_id'])) {
                createMilestoneNotification($db, (int)$ctx['member_user_id'], $type, trDec($ex['exercise_name']), trNum($stats['top']));
            }
        } elseif ($mine) {
            $db->query("DELETE FROM progress_milestones WHERE milestone_id = :id")->bind(':id', $mine['milestone_id'])->execute();
        }
    }

    return [
        'name'   => trDec($ex['exercise_name']),
        'mode'   => $mode,
        'label'  => $stats['label'],
        'sets'   => $n,
        'volume' => $stats['volume'],
        'is_pr'  => $is_pr,
        'pr'     => $is_pr ? ['value' => wk_fmt_metric($stats['top'], $mode), 'prev' => wk_fmt_metric($before, $mode)] : null,
    ];
}

/**
 * What was logged for a session (summary view, drawer): the session workout's
 * exercises logged on the session day. Sessions recorded before logs were
 * dated to the session fall back to the day they were recorded.
 */
function trSessionLog($db, array $s): array {
    $day = (int)($s['plan_day_id'] ?? $s['workout_day_id'] ?? 0);
    if ($day <= 0) return [];
    $dates = [(string)$s['session_date']];
    if (!empty($s['completed_at'])) $dates[] = date('Y-m-d', strtotime($s['completed_at']));
    foreach (array_unique($dates) as $d) {
        $rows = $db->query("SELECT el.workout_exercise_id, el.sets_completed, el.reps_completed, el.weight_used, el.notes, " . wk_set_col($db) . ",
                                   we.order_number, we.sets AS planned_sets, " . trExerciseCols() . ",
                                   (SELECT ph.perceived_difficulty FROM exercise_performance_history ph
                                     WHERE ph.member_id = el.member_id AND ph.workout_exercise_id = el.workout_exercise_id
                                       AND ph.completed_date_only = el.log_date ORDER BY ph.history_id DESC LIMIT 1) AS feel
                            FROM exercise_logs el
                            JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                            JOIN exercises e ON e.exercise_id = we.exercise_id
                            " . trExerciseJoins() . "
                            WHERE el.member_id = :mid AND el.log_date = :d AND we.day_id = :day
                            ORDER BY we.order_number, we.workout_exercise_id")
                   ->bind(':mid', (int)$s['member_id'])->bind(':d', $d)->bind(':day', $day)->resultSet();
        if (!$rows) continue;
        $out = [];
        foreach ($rows as $r) {
            $mode = wk_track_mode($r);
            $sets = wk_log_sets($r, $mode);
            $st = wk_log_stats($sets, $mode);
            $group = wk_muscle_group($r['category_name'] ?? null, $r['exercise_name']);
            $out[] = ['name' => trDec($r['exercise_name']), 'mode' => $mode, 'group' => $group, 'color' => wk_group_color($group),
                      'thumb' => trThumb($r), 'label' => $st['label'], 'sets' => count($sets), 'volume' => $st['volume'],
                      'note' => trDec($r['notes'] ?? ''), 'feel' => (string)($r['feel'] ?? '')];
        }
        return ['date' => $d, 'items' => $out];
    }
    return [];
}
