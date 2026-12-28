<?php
// ============================================================================
// MY WORKOUT — member SPA fragment (dashboard.php?page=workout)
// Today-first layout: a hero for the selected day (defaults to "up next"),
// a 7-tile plan strip, the workout flow (warm-up → exercises → cool-down) and
// a rail with the muscle map + plan card. All seven days render once and
// switch client-side. Trainer programs are viewed in my_schedule.php.
// Shared rules (up next, bodyweight, muscle groups): workout_helpers.php.
// ============================================================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        $session = new Session();
    } else {
        $session = null;
    }
}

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
$auth->requireRole(['member']);
require_once __DIR__ . '/membership_gate.php';
jcGate('page', 'My Workout');
require_once __DIR__ . '/workout_helpers.php';

// Fragment only — a direct visit opens it inside the portal shell.
$is_ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
if (!$is_ajax) {
    header('Location: dashboard.php?page=workout');
    exit();
}

if (!function_exists('h')) {
    function h($str): string {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

/** A split template as a selectable card (onboarding + Adjust plan). */
function wk_split_card(array $tpl, bool $checked, ?string $badge = null, bool $badge_muted = false): string {
    $foci = $tpl['foci'] ?? [];
    ob_start(); ?>
    <button type="button" class="wk-split" role="radio" aria-checked="<?= $checked ? 'true' : 'false' ?>"
            data-action="split" data-key="<?= h($tpl['template_key']) ?>">
        <span class="wk-split-top">
            <span class="wk-split-name"><?= h($tpl['display_name']) ?></span>
            <?php if ($badge): ?><span class="wk-split-badge<?= $badge_muted ? ' wk-split-badge--muted' : '' ?>"><?= h($badge) ?></span><?php endif; ?>
            <span class="wk-check" aria-hidden="true"><i class="fas fa-check"></i></span>
        </span>
        <span class="wk-split-desc"><?= !empty($tpl['description']) ? h($tpl['description']) : count($foci) . ' workouts that repeat through your week.' ?></span>
        <span class="wk-split-days">
            <?php foreach ($foci as $i => $f): ?><span><b><?= $i + 1 ?></b><?= h($f) ?></span><?php endforeach; ?>
        </span>
    </button>
    <?php return ob_get_clean();
}

/** A compact split choice for the Adjust plan sheet; its day rotation shows in the live preview. */
function wk_split_option(array $tpl, bool $current): string {
    $n = count($tpl['foci'] ?? []);
    $desc = !empty($tpl['description']) ? $tpl['description'] : $n . ' workouts that repeat through your week.';
    return '<button type="button" class="wk-opt" role="radio" aria-checked="' . ($current ? 'true' : 'false') . '" data-action="adj-split" data-key="' . h($tpl['template_key']) . '">'
         . '<span class="wk-opt-top"><span class="wk-opt-radio" aria-hidden="true"></span><b>' . h($tpl['display_name']) . '</b></span>'
         . '<span class="wk-opt-desc">' . h($desc) . '</span>'
         . '<span class="wk-opt-meta">' . $n . '-workout rotation'
         . ($current ? '<em>Current</em>' : '<em class="wk-opt-rec" hidden>Recommended</em>') . '</span>'
         . '</button>';
}

/** Dialog / bottom-sheet shell shared by the demo, swap and Adjust plan views. */
function wk_sheet_markup(): string {
    return '<div class="wk-sheet" id="wkSheet" hidden role="dialog" aria-modal="true" aria-labelledby="wkSheetTitle">
        <div class="wk-sheet-bd" data-action="sheet-close"></div>
        <div class="wk-sheet-panel">
            <div class="wk-sheet-head">
                <div style="min-width:0;"><div class="wk-sheet-title" id="wkSheetTitle"></div><div class="wk-sheet-sub" id="wkSheetSub" hidden></div></div>
                <button type="button" class="wk-sheet-x" data-action="sheet-close" aria-label="Close"><i class="fas fa-xmark"></i></button>
            </div>
            <div class="wk-sheet-body"></div>
            <div class="wk-sheet-foot"></div>
        </div>
    </div>';
}

// wk_body_figures() (the front/back muscle map) lives in workout_helpers.php —
// My Progress draws the same figure.

// ─── Data ────────────────────────────────────────────────────────────────────
$user_id = $session->getUserId();
$db      = Database::getInstance();

$member = $db->query("SELECT m.*, u.first_name, u.last_name
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();

$member_id = (int)$member['member_id'];
$access    = jcMemberAccess($member);
$goal      = max(1, min(7, (int)($member['workout_days'] ?? 0) ?: 3));
$quota     = getWorkoutRegenQuota($member_id);
$templates = getWorkoutSplitTemplates();
$plan      = wk_load_plan($db, $member_id);
$today     = date('Y-m-d');
$LEVELS    = ['beginner', 'intermediate', 'advanced'];
$profile_level = in_array($member['fitness_level'] ?? '', $LEVELS, true) ? $member['fitness_level'] : 'beginner';
$goal_label    = ucfirst(str_replace('_', ' ', $member['fitness_goal'] ?: 'general fitness'));

$grace_note = null;
if (($access['state'] ?? '') === 'grace') {
    $gl = (int)$access['grace_left'];
    $grace_note = "Membership ended · {$gl} day" . ($gl !== 1 ? 's' : '') . ' of access left';
}

$WARMUP   = wk_warmup();   // shared with the session, which walks the member through them
$COOLDOWN = wk_cooldown();
$FOCI     = ['' => 'Balanced', 'Chest' => 'Chest', 'Back' => 'Back', 'Legs' => 'Legs', 'Shoulders' => 'Shoulders',
             'Arms' => 'Arms', 'Core' => 'Core', 'Full Body' => 'Full Body'];
$JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

if ($plan) {
    $program = $plan['program'];
    $days    = $plan['days'];
    $level   = in_array($program['difficulty_level'], $LEVELS, true) ? $program['difficulty_level'] : $profile_level;
    $week    = wk_week_state($db, $member_id, $days, $goal);

    $plan_exercises = [];
    foreach ($days as $d) foreach ($d['exercises'] as $e) $plan_exercises[] = $e;
    $exercise_ids = array_map(fn($e) => (int)$e['exercise_id'], $plan_exercises);
    $hist = wk_exercise_history($db, $member_id, $plan_exercises); // each in its own unit: kg, reps or seconds
    $feel = wk_exercise_feel($db, $member_id, $exercise_ids);

    // Recovery: days since each muscle group was last trained (10-day window)
    $recovery = [];
    $rows = $db->query("SELECT el.log_date, e.exercise_name, ec.category_name
                        FROM exercise_logs el
                        JOIN workout_exercises we ON we.workout_exercise_id = el.workout_exercise_id
                        JOIN exercises e ON e.exercise_id = we.exercise_id
                        LEFT JOIN exercise_categories ec ON ec.category_id = e.category_id
                        WHERE el.member_id = :mid
                          AND el.log_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 9 DAY) AND CURDATE()")
               ->bind(':mid', $member_id)->resultSet();
    foreach ($rows as $r) {
        $g   = wk_muscle_group($r['category_name'], $r['exercise_name']);
        $ago = (int)round((strtotime($today) - strtotime($r['log_date'])) / 86400);
        if (!isset($recovery[$g]) || $ago < $recovery[$g]) $recovery[$g] = $ago;
    }

    $last_workout = $db->query("SELECT MAX(log_date) AS d FROM exercise_logs WHERE member_id = :mid")
                       ->bind(':mid', $member_id)->single()['d'] ?? null;
    $days_since   = $last_workout ? (int)round((strtotime($today) - strtotime($last_workout)) / 86400) : null;

    $cycle = $db->query("SELECT cycle_id FROM member_workout_cycles
                         WHERE member_id = :mid AND status = 'active'
                         ORDER BY cycle_id DESC LIMIT 1")
                ->bind(':mid', $member_id)->single();

    $trainer_plan = null;
    if ($quota['is_premium']) {
        $trainer_plan = $db->query("SELECT wp.program_name, CONCAT(u.first_name, ' ', u.last_name) AS trainer_name
                                    FROM workout_programs wp
                                    LEFT JOIN trainers t ON t.trainer_id = wp.trainer_id
                                    LEFT JOIN users u ON u.user_id = t.user_id
                                    WHERE wp.member_id = :mid AND wp.is_active = 1 AND wp.created_by = 'trainer'
                                    ORDER BY wp.created_at DESC LIMIT 1")
                           ->bind(':mid', $member_id)->single() ?: null;
    }

    // ── Per-day view model ──
    $vm = [];
    $js_days = [];
    $total_days = count($days);
    foreach ($days as $d) {
        $id = (int)$d['day_id'];
        $st = $week['days'][$id];
        $groups = []; $equip = []; $sets_total = 0; $items = [];
        $clock = 5.0; // minutes in, after the warm-up
        foreach ($d['exercises'] as $e) {
            $eid  = (int)$e['exercise_id'];
            $grp  = wk_muscle_group($e['category_name'], $e['exercise_name']);
            $eq   = wk_equipment($e);
            $h    = $hist[$eid] ?? null;
            $mode = wk_track_mode($e);          // kg × reps, reps only, or seconds
            $tgt  = wk_target($e, $level);
            $sets = max(1, (int)$e['sets']);
            $rest = max(0, (int)$e['rest_seconds']);
            $media = $e['gif_url'] ?: ($e['image_url'] ?: '');
            $groups[$grp] = ($groups[$grp] ?? 0) + $sets;
            if ($eq && $eq !== 'Bodyweight') $equip[$eq] = true;
            $sets_total += $sets;
            $items[] = [
                'weid'     => (int)$e['workout_exercise_id'],
                'eid'      => $eid,
                'name'     => $e['exercise_name'],
                'group'    => $grp,
                'equip'    => $eq,
                'move'     => $e['movement_type'] ?? '',
                'mode'     => $mode,
                'sets'     => $sets,
                'reps'     => $tgt['text'],
                'unit'     => $tgt['unit'],
                'rest'     => $rest,
                'media'    => $media,
                'media_lg' => wk_media_url($media),
                'gif'      => !empty($e['gif_url']),
                'how'      => trim((string)$e['instructions']),
                'tips'     => trim((string)$e['tips']),
                'video'    => (string)$e['video_url'],
                'load'     => wk_load_hint($e, $h, $feel[$eid] ?? null, $level),
                'pr'       => ($h && $h['pr'] > 0) ? wk_fmt_metric($h['pr'], $mode) : null,
                'last'     => $h['last_label'] ?? '',
                'last_date' => $h['last_date'] ?? null,
                'series'   => $h['series'] ?? [],
                'sessions' => $h['sessions'] ?? 0,
                'start'    => (int)round($clock),
                'logged'   => isset($week['logged_today'][(int)$e['workout_exercise_id']]),
            ];
            $clock += $sets * (40 + $rest) / 60;
        }
        arsort($groups);
        $vm[$id] = [
            'day'        => $d,
            'st'         => $st,
            'items'      => $items,
            'groups'     => $groups,
            'equip'      => array_keys($equip),
            'sets'       => $sets_total,
            'est'        => wk_est_minutes($d['exercises']),
            'cool_at'    => (int)round($clock),
            'done_today' => $st['today_n'] > 0 && $st['today_n'] >= $st['ex_count'],
        ];
        $js_days[$id] = [
            'focus'     => $d['focus_area'] ?: $d['day_name'],
            'num'       => (int)$d['day_number'],
            'est'       => $vm[$id]['est'],
            'groups'    => $groups,
            'doneToday' => $vm[$id]['done_today'],
            'ex'        => $items,
        ];
    }

    $selected = (int)$week['selected'];
    $up_next  = $week['up_next'];

    // ── Coach line ──
    $trained  = $week['trained'];
    $left     = max(0, $goal - $trained);
    $days_left_in_week = 7 - (int)date('N') + (isset($week['trained_dates'][$today]) ? 0 : 1);
    $next_focus = $up_next ? ($vm[$up_next]['day']['focus_area'] ?: 'your next workout') : null;
    if ($week['resume_day']) {
        $rd = $vm[$week['resume_day']];
        $coach = "You've logged {$rd['st']['today_n']} of {$rd['st']['ex_count']} exercises today — pick up right where you left off.";
    } elseif ($week['done_today'] && $next_focus) {
        $coach = "Great session today! Recover well — {$next_focus} is next.";
    } elseif ($week['week_complete']) {
        $coach = 'Every day of your plan is done this week. Take a well-earned rest — it resets Monday.';
    } elseif ($trained >= $goal) {
        $coach = "Weekly goal reached — {$trained} of {$goal} days. Anything extra is a bonus.";
    } elseif (!$last_workout) {
        $coach = 'Your first workout starts here. Go light, learn the moves and log every exercise.';
    } elseif ($days_since !== null && $days_since > 7) {
        $coach = "Welcome back! It's been {$days_since} days — ease in with lighter weights today.";
    } elseif ($left === 1) {
        $coach = "One more workout hits your {$goal}-day goal this week.";
    } else {
        $coach = "{$left} workouts to go for your {$goal}-day goal · {$days_left_in_week} day" . ($days_left_in_week !== 1 ? 's' : '') . ' left this week.';
    }

    // ── Plan progress ──
    $plan_weeks = max(1, (int)$program['duration_weeks']);
    $elapsed    = max(0, (int)floor((strtotime($today) - strtotime(date('Y-m-d', strtotime($program['created_at'])))) / 86400));
    $plan_week  = intdiv($elapsed, 7) + 1;
    $plan_over  = $plan_week > $plan_weeks;
    $plan_pct   = min(100, (int)round(($elapsed + 1) / ($plan_weeks * 7) * 100));

    $cur_split = $program['split_key'] ?? null;
    if (!$cur_split && $templates) $cur_split = $templates[0]['template_key'];
    $split_name = $program['split_name'] ?? null;

    $ring_c   = 2 * M_PI * 40;
    $ring_off = $ring_c * (1 - min(1, $trained / $goal));

    // Adjust plan: what each level means for this member's goal — the same
    // rep scheme and rest regenerateWorkout() → buildWorkoutProgramFromTemplate() use
    $goal_key = $member['fitness_goal'] ?? 'muscle_gain';
    $schemes  = [];
    foreach ($LEVELS as $lv) {
        $sc = getRepSchemeFromConfig($goal_key, $lv);
        $schemes[$lv] = [
            'sets' => (int)$sc['sets'],
            'sub'  => max(2, (int)$sc['sets'] - 1),
            'reps' => str_replace('-', '–', (string)$sc['reps']),
            'rest' => (int)getRestTimeFromConfig($goal_key),
        ];
    }
    $split_data = [];
    foreach ($templates as $tpl) $split_data[$tpl['template_key']] = ['name' => $tpl['display_name'], 'foci' => $tpl['foci']];

    $group_names = ['Chest', 'Back', 'Shoulders', 'Biceps', 'Triceps', 'Legs', 'Core', 'Full Body', 'Cardio', 'Mobility'];
    $wk_data = [
        'days'      => $js_days,
        'selected'  => $selected,
        'upNext'    => $up_next,
        'programId' => (int)$program['program_id'],
        'cycleId'   => (int)($cycle['cycle_id'] ?? 0),
        'recovery'  => $recovery,
        'level'     => $level,
        'split'     => $cur_split,
        'quota'     => $quota,
        'colors'    => array_combine($group_names, array_map('wk_group_color', $group_names)),
        'adjust'    => [
            'cur'       => ['split' => $cur_split, 'level' => $level, 'days' => $goal, 'splitName' => $split_name ?: 'Custom'],
            'splits'    => $split_data,
            'schemes'   => $schemes,
            'recommend' => ['beginner' => 'full_body', 'intermediate' => 'upper_lower', 'advanced' => 'ppl'],
        ],
    ];
} else {
    $recommended = ['beginner' => 'full_body', 'intermediate' => 'upper_lower', 'advanced' => 'ppl'][$profile_level] ?? null;
    $keys = array_column($templates, 'template_key');
    if (!in_array($recommended, $keys, true)) $recommended = $keys[0] ?? null;
    $wk_data = ['days' => new stdClass(), 'quota' => $quota, 'colors' => new stdClass()];
}
?>
<style>
/* ============================================
   MY WORKOUT — today-first hero, plan strip,
   workout flow + muscle map / plan rail.
   .wk-page holds the tokens and the fixed-position
   sheet/dock; .wk is the container-query root
   (container-type would trap position:fixed children).
   ============================================ */
.wk-page {
    --wk-green: #15803d;  --wk-green-soft: rgba(34,197,94,.13);
    --wk-amber: #b45309;  --wk-amber-soft: rgba(245,158,11,.15);
    --wk-slate: #475569;  --wk-slate-soft: rgba(100,116,139,.12); /* neutral accent — brand is red/black/white, no blue */
    --wk-fig: #e7eaef;    --wk-fig-m: #d2d8e0;
    --wk-shadow: 0 1px 2px rgba(16,24,40,.04), 0 1px 3px rgba(16,24,40,.03);
    color: var(--text);
}
[data-theme="dark"] .wk-page {
    --wk-green: #4ade80;  --wk-green-soft: rgba(74,222,128,.13);
    --wk-amber: #fbbf24;  --wk-amber-soft: rgba(251,191,36,.13);
    --wk-slate: #cbd5e1;  --wk-slate-soft: rgba(148,163,184,.14);
    --wk-fig: #3a4046;    --wk-fig-m: #4b5259;
    --wk-shadow: none;
}
.wk { max-width: 1320px; margin: 0 auto; container-type: inline-size; }
/* The chat bubble sits above the session overlay and the sheets — out of the way while they're open */
body.ws-open .jcw-wrap, body.wk-sheet-open .jcw-wrap { display: none !important; }
.wk-page [hidden] { display: none !important; }
.wk-page h1, .wk-page h2, .wk-page h3, .wk-page h4, .wk-page h5, .wk-page p, .wk-page figure, .wk-page dl, .wk-page dd { margin: 0; }
.wk-page ol, .wk-page ul { margin: 0; padding: 0; list-style: none; }
.wk-page button { font-family: inherit; }
.wk-page :focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }
.wk-page .wk-hero :focus-visible { outline-color: #fff; }

/* ---------- Header ---------- */
.wk-head { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
.wk-head-l { display: flex; align-items: center; gap: 14px; min-width: 0; }
.wk-head-ico {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: grid; place-items: center; background: var(--red-soft); color: var(--red); font-size: 18px;
}
.wk-title { font-size: var(--jc-fs-h2, 21px); font-weight: 700; line-height: 1.2; color: var(--text); margin-bottom: 2px; }
.wk-sub { font-size: 13px; color: var(--text-muted); }
.wk-head-r { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.wk-chip {
    display: inline-flex; align-items: center; gap: 7px; height: 36px; padding: 0 14px;
    border-radius: 30px; background: var(--surface); border: 1px solid var(--border);
    font-size: 13px; font-weight: 600; color: var(--text); white-space: nowrap; box-shadow: var(--wk-shadow);
}
.wk-chip i { color: var(--red); font-size: 12px; }

/* ---------- Buttons ---------- */
.wk-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 38px; padding: 0 16px; border-radius: 30px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font-size: 13px; font-weight: 700; cursor: pointer; white-space: nowrap; text-decoration: none;
    transition: background .15s, border-color .15s, color .15s, transform .15s;
}
.wk-btn:hover { border-color: var(--red-mid); color: var(--red); background: var(--red-soft); }
.wk-btn:active { transform: scale(.97); }
.wk-btn i { font-size: 12px; }
.wk-btn--primary { background: var(--red); border-color: var(--red); color: #fff; box-shadow: 0 8px 18px -10px rgba(220,53,69,.85); }
.wk-btn--primary:hover { background: var(--red-dark); border-color: var(--red-dark); color: #fff; }
.wk-btn--lg { height: 48px; padding: 0 26px; font-size: 14.5px; }
.wk-btn--block { width: 100%; }
.wk-btn:disabled { opacity: .5; cursor: not-allowed; transform: none; }
.wk-btn:disabled:hover { background: var(--surface); color: var(--text); border-color: var(--border); }
.wk-btn--primary:disabled:hover { background: var(--red); color: #fff; border-color: var(--red); }

/* ---------- Hero ---------- */
.wk-hero {
    position: relative; overflow: hidden; isolation: isolate;
    display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 28px; align-items: stretch;
    border-radius: 22px; color: #fff; padding: 28px 30px; margin-bottom: 16px;
    background:
        radial-gradient(circle at 100% 0%, rgba(255,255,255,.18) 0, transparent 42%),
        radial-gradient(circle at 0% 130%, rgba(0,0,0,.28) 0, transparent 55%),
        linear-gradient(125deg, #ea4a58 0%, #dc3545 42%, #a51d2d 100%);
    box-shadow: 0 16px 34px -18px rgba(220,53,69,.65);
}
.wk-hero::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background-image: radial-gradient(rgba(255,255,255,.14) 1px, transparent 1.5px);
    background-size: 16px 16px;
    -webkit-mask-image: linear-gradient(100deg, #000 0%, transparent 45%);
            mask-image: linear-gradient(100deg, #000 0%, transparent 45%);
}
.wk-hero::after {
    content: ''; position: absolute; z-index: -1; pointer-events: none;
    right: 260px; bottom: -210px; width: 380px; height: 380px; border-radius: 50%;
    border: 48px solid rgba(255,255,255,.06);
}
.wk-hero-main { display: flex; flex-direction: column; justify-content: center; gap: 16px; min-width: 0; }
.wk-hero-day { display: flex; flex-direction: column; gap: 14px; }
.wk-eyebrow {
    display: inline-flex; align-items: center; gap: 8px;
    font-size: 11.5px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; opacity: .92;
}
.wk-pulse { width: 8px; height: 8px; border-radius: 50%; background: #fff; animation: wkPulse 2s infinite; }
@keyframes wkPulse {
    0%   { box-shadow: 0 0 0 0 rgba(255,255,255,.65); }
    70%  { box-shadow: 0 0 0 8px rgba(255,255,255,0); }
    100% { box-shadow: 0 0 0 0 rgba(255,255,255,0); }
}
.wk-hero-h { font-size: 36px; font-weight: 800; letter-spacing: -.9px; line-height: 1.08; color: #fff; margin-top: 6px; }
.wk-hero-meta { display: flex; flex-wrap: wrap; gap: 8px; }
.wk-gchip {
    display: inline-flex; align-items: center; gap: 7px; height: 32px; padding: 0 12px;
    border-radius: 30px; background: rgba(255,255,255,.14); border: 1px solid rgba(255,255,255,.24);
    font-size: 12.5px; font-weight: 600; white-space: nowrap; color: #fff;
    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
}
.wk-gchip i { font-size: 11px; opacity: .9; }
.wk-gchip--warn { background: rgba(255,209,102,.24); border-color: rgba(255,209,102,.55); cursor: pointer; }
.wk-hero-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.wk-cta {
    display: inline-flex; align-items: center; justify-content: center; gap: 10px;
    height: 50px; padding: 0 26px; border-radius: 30px; border: none;
    background: #fff; color: var(--red); font-size: 15px; font-weight: 800; cursor: pointer;
    box-shadow: 0 12px 24px -12px rgba(0,0,0,.6); transition: transform .15s ease, box-shadow .15s ease;
}
.wk-cta:hover { transform: translateY(-1px); box-shadow: 0 16px 28px -12px rgba(0,0,0,.65); }
.wk-cta:active { transform: scale(.98); }
.wk-cta i { font-size: 13px; }
.wk-cta-2 {
    display: inline-flex; align-items: center; gap: 8px; height: 44px; padding: 0 18px;
    border-radius: 30px; border: 1px solid rgba(255,255,255,.38); background: rgba(255,255,255,.12);
    color: #fff; font-size: 13.5px; font-weight: 700; cursor: pointer; transition: background .15s;
}
.wk-cta-2:hover { background: rgba(255,255,255,.22); }
.wk-hero-link {
    background: none; border: none; padding: 4px 2px; color: #fff; cursor: pointer;
    font-size: 13px; font-weight: 700; opacity: .88; text-decoration: underline; text-underline-offset: 3px;
}
.wk-hero-link:hover { opacity: 1; }
.wk-coach {
    display: flex; align-items: flex-start; gap: 10px; max-width: 580px;
    padding: 11px 14px; border-radius: 14px; background: rgba(0,0,0,.16);
    font-size: 13.5px; line-height: 1.5;
}
.wk-coach i { margin-top: 3px; color: #ffd166; }

.wk-hero-week {
    display: flex; flex-direction: column; justify-content: center; gap: 16px;
    padding: 18px 20px; border-radius: 18px; min-width: 318px;
    background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.18);
}
.wk-ring-row { display: flex; align-items: center; gap: 16px; }
.wk-ring { position: relative; width: 96px; height: 96px; flex-shrink: 0; }
.wk-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); display: block; }
.wk-ring circle { fill: none; stroke-width: 9; }
.wk-ring .trk { stroke: rgba(255,255,255,.22); }
.wk-ring .val { stroke: #fff; stroke-linecap: round; }
.wk-ring-c { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1; }
.wk-ring-c b { font-size: 27px; font-weight: 800; letter-spacing: -.5px; }
.wk-ring-c b small { font-size: 14px; font-weight: 600; opacity: .72; margin-left: 1px; }
.wk-ring-c span { font-size: 9.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; opacity: .75; margin-top: 5px; }
.wk-ring-txt b { display: block; font-size: 15px; font-weight: 800; margin-bottom: 3px; }
.wk-ring-txt span { display: block; font-size: 12px; opacity: .82; line-height: 1.45; }
.wk-cal { display: flex; justify-content: space-between; gap: 6px; }
.wk-cal-d { display: flex; flex-direction: column; align-items: center; gap: 5px; min-width: 32px; }
.wk-cal-dot {
    width: 32px; height: 32px; border-radius: 50%; display: grid; place-items: center;
    background: rgba(255,255,255,.13); border: 1.5px solid transparent;
    font-size: 11.5px; font-weight: 700; color: rgba(255,255,255,.9); font-variant-numeric: tabular-nums;
}
.wk-cal-d.is-done .wk-cal-dot { background: #fff; color: var(--red); box-shadow: 0 6px 14px -6px rgba(0,0,0,.45); }
.wk-cal-d.is-today:not(.is-done) .wk-cal-dot { background: rgba(255,255,255,.22); border-color: #fff; }
.wk-cal-d.is-future .wk-cal-dot { background: transparent; border-color: rgba(255,255,255,.28); color: rgba(255,255,255,.7); }
.wk-cal-lbl { font-size: 10.5px; font-weight: 700; opacity: .72; }
.wk-cal-d.is-today .wk-cal-lbl { opacity: 1; }

/* ---------- Plan strip ---------- */
.wk-strip { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 10px; margin-bottom: 22px; }
.wk-tile {
    position: relative; overflow: hidden; min-width: 0; text-align: left;
    display: flex; flex-direction: column; gap: 3px; padding: 12px 12px 14px;
    border-radius: 16px; border: 1.5px solid var(--border); background: var(--surface); color: var(--text);
    cursor: pointer; box-shadow: var(--wk-shadow);
    transition: border-color .15s, background .15s, transform .15s, box-shadow .15s;
}
.wk-tile:hover { border-color: var(--red-mid); transform: translateY(-1px); }
.wk-tile.is-selected { border-color: var(--red); background: var(--red-soft); box-shadow: 0 12px 24px -18px rgba(220,53,69,.9); }
.wk-tile.is-extra:not(.is-selected) { border-style: dashed; background: transparent; box-shadow: none; }
.wk-tile-top { display: flex; align-items: center; justify-content: space-between; gap: 6px; min-height: 20px; }
.wk-tile-num { font-size: 10.5px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }
.wk-tile.is-selected .wk-tile-num { color: var(--red); }
.wk-tile-st { display: grid; place-items: center; flex-shrink: 0; width: 20px; height: 20px; border-radius: 50%; font-size: 9.5px; }
.wk-tile-st--done { background: var(--wk-green); color: #fff; }
[data-theme="dark"] .wk-tile-st--done { color: #0b2913; }
.wk-tile-st--partial { background: var(--wk-amber-soft); color: var(--wk-amber); }
.wk-tile-st--pill { width: auto; padding: 0 8px; border-radius: 20px; font-size: 9.5px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
.wk-tile-st--next { background: var(--red); color: #fff; }
.wk-tile-st--extra { background: var(--surface-2); color: var(--text-muted); border: 1px solid var(--border); }
.wk-tile-focus {
    margin-top: 4px; font-size: 13.5px; font-weight: 700; line-height: 1.25; color: var(--text);
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.wk-tile-meta { font-size: 11.5px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-tile-bar { position: absolute; left: 0; bottom: 0; height: 3px; background: var(--wk-green); border-radius: 0 3px 3px 0; }
.wk-tile-bar--partial { background: var(--wk-amber); }

/* ---------- Layout ---------- */
.wk-grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 22px; align-items: start; }
.wk-rail { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
/* The window scrolls (not #content-area), under the portal's 60px sticky topbar */
@media (min-height: 880px) { .wk-rail { position: sticky; top: calc(var(--header-h, 60px) + 16px); } }
.wk-sec-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
.wk-sec-title { font-size: 15px; font-weight: 800; color: var(--text); display: flex; align-items: center; gap: 8px; }
.wk-sec-title i { color: var(--red); font-size: 13px; }
.wk-sec-meta { font-size: 12.5px; color: var(--text-muted); }

/* ---------- Workout flow (timeline) ---------- */
.wk-tl { position: relative; display: flex; flex-direction: column; gap: 10px; }
.wk-tl::before {
    content: ''; position: absolute; left: 22px; top: 22px; bottom: 22px; width: 2px;
    background: var(--border); border-radius: 2px;
}
.wk-tl-item { position: relative; display: grid; grid-template-columns: 46px minmax(0, 1fr); gap: 10px; align-items: start; }
.wk-tl-clock {
    position: relative; z-index: 1; justify-self: center; margin-top: 16px;
    min-width: 38px; height: 22px; padding: 0 6px; border-radius: 20px;
    display: grid; place-items: center; background: var(--bg); border: 1px solid var(--border);
    font-size: 10.5px; font-weight: 700; color: var(--text-muted); font-variant-numeric: tabular-nums;
}
.wk-tl-item.is-logged .wk-tl-clock { background: var(--wk-green); border-color: var(--wk-green); color: #fff; }
.wk-tl-end .wk-tl-clock { background: var(--text); border-color: var(--text); color: var(--surface); }

.wk-phase { border-radius: 16px; background: var(--surface); border: 1px solid var(--border); box-shadow: var(--wk-shadow); overflow: hidden; }
.wk-phase summary { list-style: none; display: flex; align-items: center; gap: 12px; padding: 12px 14px; cursor: pointer; }
.wk-phase summary::-webkit-details-marker { display: none; }
.wk-phase-ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; flex-shrink: 0; font-size: 15px; }
.wk-phase--warm .wk-phase-ico { background: var(--wk-amber-soft); color: var(--wk-amber); }
.wk-phase--cool .wk-phase-ico { background: var(--wk-slate-soft); color: var(--wk-slate); }
.wk-phase-t { flex: 1; min-width: 0; }
.wk-phase-t b { display: block; font-size: 14px; font-weight: 700; color: var(--text); }
.wk-phase-t span { font-size: 12px; color: var(--text-muted); }
.wk-phase-chev { color: var(--text-light); font-size: 12px; transition: transform .2s; }
.wk-phase[open] .wk-phase-chev { transform: rotate(180deg); }
.wk-phase-list { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; padding: 0 14px 14px; }
.wk-phase-list li {
    display: flex; justify-content: space-between; gap: 10px; padding: 9px 12px;
    border-radius: 10px; background: var(--surface-2); font-size: 12.5px; font-weight: 600; color: var(--text);
}
.wk-phase-list li span { color: var(--text-muted); font-weight: 500; white-space: nowrap; }

.wk-finish {
    display: flex; align-items: center; gap: 12px; padding: 13px 16px; border-radius: 16px;
    border: 1.5px dashed var(--border); color: var(--text-muted); font-size: 13px; line-height: 1.45;
}
.wk-finish i { font-size: 16px; color: var(--text-light); }
.wk-finish b { color: var(--text); }

/* Exercise card */
.wk-ex {
    display: grid; grid-template-columns: 108px minmax(0, 1fr); column-gap: 16px; row-gap: 10px;
    padding: 14px; border-radius: 18px; background: var(--surface); border: 1px solid var(--border);
    box-shadow: var(--wk-shadow); transition: border-color .15s, box-shadow .15s;
}
.wk-ex:hover { border-color: var(--border-strong, #d0d0d8); box-shadow: 0 10px 24px -16px rgba(16,24,40,.35); }
.wk-tl-item.is-logged .wk-ex { border-color: var(--wk-green-soft); }
.wk-ex-media {
    grid-row: 1 / span 3; align-self: start; position: relative; overflow: hidden;
    width: 108px; height: 108px; border-radius: 14px; border: none; padding: 0; cursor: pointer;
    background: var(--surface-2); display: block;
}
.wk-ex-media img { position: relative; z-index: 1; width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .35s ease; }
.wk-ex-media:hover img { transform: scale(1.06); }
.wk-ex-ph { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px; color: var(--text-light); font-size: 24px; }
.wk-ex-ph span { font-size: 10.5px; font-weight: 700; color: var(--text-muted); }
.wk-ex-no {
    position: absolute; z-index: 2; top: 7px; left: 7px; min-width: 22px; height: 22px; padding: 0 6px;
    border-radius: 11px; display: grid; place-items: center;
    background: rgba(17,24,39,.72); color: #fff; font-size: 11px; font-weight: 800;
}
.wk-ex-play {
    position: absolute; z-index: 2; right: 7px; bottom: 7px; width: 28px; height: 28px; border-radius: 50%;
    display: grid; place-items: center; background: rgba(255,255,255,.94); color: var(--red); font-size: 10px;
    box-shadow: 0 4px 10px rgba(0,0,0,.25);
}
.wk-ex-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; min-width: 0; }
.wk-ex-name { font-size: 15.5px; font-weight: 700; color: var(--text); line-height: 1.3; }
.wk-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
.wk-tag {
    display: inline-flex; align-items: center; gap: 6px; height: 22px; padding: 0 9px; border-radius: 20px;
    background: var(--surface-2); color: var(--text-muted); font-size: 11px; font-weight: 600; white-space: nowrap;
}
.wk-tag-dot { width: 7px; height: 7px; border-radius: 50%; flex-shrink: 0; display: inline-block; }
.wk-tag--pr { background: var(--wk-amber-soft); color: var(--wk-amber); }
.wk-tag--done { background: var(--wk-green-soft); color: var(--wk-green); }
.wk-ex-acts { display: flex; gap: 6px; flex-shrink: 0; }
.wk-icon-btn {
    width: 34px; height: 34px; border-radius: 10px; border: 1px solid var(--border); background: var(--surface);
    color: var(--text-muted); display: grid; place-items: center; cursor: pointer; font-size: 12px;
    transition: color .15s, border-color .15s, background .15s;
}
.wk-icon-btn:hover { color: var(--red); border-color: var(--red-mid); background: var(--red-soft); }

.wk-rx { display: grid; grid-template-columns: repeat(3, minmax(0, .8fr)) minmax(0, 1.35fr); gap: 6px; }
.wk-rx-c { padding: 8px 10px; border-radius: 12px; background: var(--surface-2); min-width: 0; }
.wk-rx-c b {
    display: block; font-size: 15px; font-weight: 800; color: var(--text); line-height: 1.15;
    font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.wk-rx-c span {
    display: block; margin-top: 2px; font-size: 10.5px; font-weight: 600; color: var(--text-muted);
    text-transform: uppercase; letter-spacing: .05em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.wk-rx-c.k-last { background: var(--wk-green-soft); }
.wk-rx-c.k-last b { color: var(--wk-green); }
.wk-rx-c.k-est { background: transparent; border: 1px dashed var(--border); }
.wk-rx-c.k-rec { background: var(--red-soft); }
.wk-ex-foot { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; min-width: 0; }
.wk-ex-how {
    flex: 1 1 220px; min-width: 0; padding: 0; border: none; background: none; text-align: left; cursor: pointer;
    font-size: 12.5px; color: var(--text-muted); line-height: 1.5;
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.wk-ex-how:hover { color: var(--text); }
.wk-ex-how i { color: var(--text-light); margin-right: 5px; font-size: 11px; }
.wk-ex-tip { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 20px; font-size: 11.5px; font-weight: 700; }
.wk-ex-tip--up { background: var(--wk-green-soft); color: var(--wk-green); }
.wk-ex-tip--hold { background: var(--wk-amber-soft); color: var(--wk-amber); }

.wk-empty-day { padding: 42px 20px; text-align: center; border-radius: 18px; border: 1.5px dashed var(--border); color: var(--text-muted); }
.wk-empty-day i { display: block; font-size: 28px; color: var(--text-light); margin-bottom: 10px; }
.wk-empty-day b { display: block; font-size: 16px; color: var(--text); margin-bottom: 4px; }

/* ---------- Rail cards ---------- */
.wk-card { background: var(--surface); border: 1px solid var(--border); border-radius: 18px; padding: 16px; box-shadow: var(--wk-shadow); min-width: 0; }
.wk-card-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 10px; }
.wk-card-title { font-size: 14px; font-weight: 800; color: var(--text); display: flex; align-items: center; gap: 8px; }
.wk-card-title i { color: var(--red); font-size: 12px; }
.wk-seg { display: inline-flex; padding: 3px; border-radius: 10px; background: var(--surface-2); border: 1px solid var(--border); }
.wk-seg button {
    height: 26px; padding: 0 10px; border: none; border-radius: 7px; background: transparent;
    color: var(--text-muted); font-size: 11.5px; font-weight: 700; cursor: pointer; white-space: nowrap;
}
.wk-seg button[aria-pressed="true"] { background: var(--surface); color: var(--text); box-shadow: 0 1px 3px rgba(0,0,0,.14); }

.wk-figs { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; padding: 4px 14px 0; }
.wk-fig-wrap { display: flex; flex-direction: column; align-items: center; gap: 4px; }
.wk-fig { width: 100%; max-width: 116px; height: auto; display: block; }
.wk-fig-cap { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .1em; color: var(--text-light); }
.wk-fig-base > * { fill: var(--wk-fig); }
.wk-fig [data-m] { fill: var(--wk-fig-m); stroke: var(--surface); stroke-width: .8; transition: fill .35s ease; }
.wk-fig-lines line { stroke: var(--surface); stroke-width: .9; opacity: .7; }
.wk-fig .lv1 { fill: rgba(220,53,69,.3); }
.wk-fig .lv2 { fill: rgba(220,53,69,.52); }
.wk-fig .lv3 { fill: rgba(220,53,69,.76); }
.wk-fig .lv4 { fill: #dc3545; }
.wk-fig .rc-hot   { fill: #ef4444; }
.wk-fig .rc-warm  { fill: #f59e0b; }
.wk-fig .rc-fresh { fill: rgba(34,197,94,.6); }
.wk-legend { display: flex; align-items: center; justify-content: center; gap: 12px; flex-wrap: wrap; margin: 10px 0 12px; font-size: 11px; color: var(--text-muted); }
.wk-ramp { display: inline-flex; gap: 3px; }
.wk-ramp i { width: 14px; height: 8px; border-radius: 3px; display: inline-block; }
.wk-lg { display: inline-flex; align-items: center; gap: 5px; }
.wk-lg i { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
.wk-ml { display: flex; flex-direction: column; gap: 8px; border-top: 1px solid var(--border); padding-top: 12px; }
.wk-ml-row { display: grid; grid-template-columns: 92px minmax(0, 1fr) auto; align-items: center; gap: 10px; font-size: 12.5px; }
.wk-ml-row--rec { grid-template-columns: 92px minmax(0, 1fr); }
.wk-ml-name { display: flex; align-items: center; gap: 7px; font-weight: 600; color: var(--text); min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-ml-bar { height: 6px; border-radius: 4px; background: var(--surface-2); overflow: hidden; }
.wk-ml-bar i { display: block; height: 100%; border-radius: 4px; background: var(--red); transition: width .4s ease; }
.wk-ml-val { font-size: 11.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
.wk-ml-row--rec .wk-ml-val { text-align: right; }
.wk-ml-val.is-hot { color: #ef4444; } .wk-ml-val.is-warm { color: var(--wk-amber); } .wk-ml-val.is-fresh { color: var(--wk-green); }
.wk-ml-empty { font-size: 12.5px; color: var(--text-muted); text-align: center; padding: 4px 0; }

.wk-plan-top { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; }
.wk-plan-ico {
    width: 44px; height: 44px; border-radius: 13px; flex-shrink: 0; display: grid; place-items: center;
    background: linear-gradient(135deg, #ea4a58, #a51d2d); color: #fff; font-size: 16px;
    box-shadow: 0 8px 16px -10px rgba(220,53,69,.85);
}
.wk-plan-eyebrow { font-size: 10.5px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-light); }
.wk-plan-name { font-size: 14px; font-weight: 800; color: var(--text); line-height: 1.3; }
.wk-facts { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 14px; }
.wk-fact { padding: 9px 11px; border-radius: 12px; background: var(--surface-2); min-width: 0; }
.wk-fact dt { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
.wk-fact dd { margin-top: 2px; font-size: 13px; font-weight: 700; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-fact dd button { background: none; border: none; padding: 0; margin-left: 6px; color: var(--red); font-size: 11.5px; font-weight: 700; cursor: pointer; }
.wk-meter { margin-bottom: 12px; }
.wk-meter-top { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: var(--text-muted); margin-bottom: 6px; }
.wk-meter-top b { color: var(--text); }
.wk-meter-bar { height: 8px; border-radius: 6px; background: var(--surface-2); overflow: hidden; }
.wk-meter-bar i { display: block; height: 100%; border-radius: 6px; background: linear-gradient(90deg, #ea4a58, #dc3545); }
.wk-quota {
    display: flex; align-items: center; gap: 10px; padding: 10px 12px; margin-bottom: 12px;
    border-radius: 12px; border: 1px solid var(--border); font-size: 12.5px; color: var(--text-muted); line-height: 1.4;
}
.wk-quota b { color: var(--text); }
.wk-quota > i { font-size: 14px; color: var(--red); }
.wk-quota--pt > i { color: var(--red); }
.wk-pips { display: flex; gap: 4px; margin-left: auto; flex-shrink: 0; }
.wk-pips i { width: 10px; height: 10px; border-radius: 50%; background: var(--red); display: block; }
.wk-pips i.is-used { background: var(--border); }
.wk-pips i.is-bonus:not(.is-used) { background: #d4a017; }
.wk-upsell {
    display: block; width: 100%; margin-top: 10px; padding: 0; border: none; background: none; cursor: pointer;
    font-size: 12px; font-weight: 700; color: var(--red); text-align: center;
}
.wk-coachplan { display: flex; align-items: center; gap: 12px; }
.wk-coachplan-ico { width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0; display: grid; place-items: center; background: var(--red-soft); color: var(--red); }
.wk-coachplan-t { flex: 1; min-width: 0; }
.wk-coachplan-t b { display: block; font-size: 13.5px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-coachplan-t span { font-size: 12px; color: var(--text-muted); }

/* ---------- Phone dock ---------- */
.wk-dock {
    position: fixed; left: 12px; right: 12px; bottom: 12px; z-index: 900;
    display: flex; align-items: center; gap: 12px; padding: 10px 10px 10px 16px;
    border-radius: 18px; background: var(--surface); border: 1px solid var(--border);
    box-shadow: 0 18px 40px -14px rgba(0,0,0,.4);
    transform: translateY(160%); transition: transform .25s ease;
}
.wk-dock.is-on { transform: none; }
.wk-dock-t { flex: 1; min-width: 0; }
.wk-dock-t b { display: block; font-size: 14px; font-weight: 800; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-dock-t span { font-size: 12px; color: var(--text-muted); }

/* ---------- Onboarding ---------- */
.wk-onb-hero { grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); margin-bottom: 24px; }
.wk-onb-hero .wk-hero-h { margin: 4px 0 2px; }
.wk-onb-hero p { font-size: 14px; line-height: 1.55; opacity: .92; max-width: 460px; }
.wk-onb-chips { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.wk-onb-chips .wk-hero-link { font-size: 12.5px; }
.wk-steps { display: flex; flex-direction: column; justify-content: center; gap: 10px; }
.wk-step {
    display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border-radius: 14px;
    background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.2);
}
.wk-step-n { width: 28px; height: 28px; border-radius: 50%; flex-shrink: 0; display: grid; place-items: center; background: #fff; color: var(--red); font-weight: 800; font-size: 13px; }
.wk-step strong { display: block; font-size: 13.5px; }
.wk-step small { display: block; font-size: 12.5px; opacity: .85; line-height: 1.45; margin-top: 1px; }
.wk-onb-splits { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.wk-onb-foot {
    display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;
    margin-top: 18px; padding: 16px 18px; border-radius: 18px; background: var(--surface); border: 1px solid var(--border);
}
.wk-onb-foot p { font-size: 13px; color: var(--text-muted); }
.wk-onb-foot p b { color: var(--text); }

/* Split card (onboarding + Adjust plan) */
.wk-splits { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.wk-split {
    position: relative; display: flex; flex-direction: column; gap: 8px; padding: 14px; text-align: left;
    border-radius: 16px; border: 1.5px solid var(--border); background: var(--surface); color: var(--text);
    cursor: pointer; transition: border-color .15s, background .15s, transform .15s;
}
.wk-split:hover { border-color: var(--red-mid); transform: translateY(-1px); }
.wk-split[aria-checked="true"] { border-color: var(--red); background: var(--red-soft); }
.wk-split-top { display: flex; align-items: center; gap: 8px; }
.wk-split-name { font-size: 14.5px; font-weight: 800; color: var(--text); }
.wk-split-badge { font-size: 9.5px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; padding: 3px 8px; border-radius: 20px; background: var(--red); color: #fff; white-space: nowrap; }
.wk-split-badge--muted { background: var(--surface-2); color: var(--text-muted); border: 1px solid var(--border); }
.wk-check {
    margin-left: auto; width: 20px; height: 20px; border-radius: 50%; flex-shrink: 0;
    display: grid; place-items: center; border: 1.5px solid var(--border); color: transparent; font-size: 9px;
}
.wk-split[aria-checked="true"] .wk-check, .wk-alt[aria-checked="true"] .wk-check { background: var(--red); border-color: var(--red); color: #fff; }
.wk-split-desc { font-size: 12.5px; color: var(--text-muted); line-height: 1.45; }
.wk-split-days { display: flex; flex-wrap: wrap; gap: 5px; }
.wk-split-days span {
    display: inline-flex; align-items: center; gap: 5px; height: 22px; padding: 0 8px 0 3px;
    border-radius: 20px; background: var(--surface-2); font-size: 11px; font-weight: 600; color: var(--text-muted);
}
.wk-split-days b { width: 16px; height: 16px; border-radius: 50%; display: grid; place-items: center; background: var(--surface); font-size: 9.5px; color: var(--text); }
.wk-split[aria-checked="true"] .wk-split-days span { background: var(--surface); }
.wk-split[aria-checked="true"] .wk-split-days b { background: var(--red-soft); color: var(--red); }

/* ---------- Sheet (dialog / bottom sheet) ---------- */
.wk-sheet { position: fixed; inset: 0; z-index: 1055; display: flex; align-items: center; justify-content: center; padding: 20px; }
.wk-sheet-bd { position: absolute; inset: 0; background: rgba(15,23,42,.5); -webkit-backdrop-filter: blur(4px); backdrop-filter: blur(4px); opacity: 0; transition: opacity .2s; }
.wk-sheet-panel {
    position: relative; width: min(560px, 100%); max-height: min(88vh, 780px);
    display: flex; flex-direction: column; overflow: hidden;
    background: var(--surface); color: var(--text); border-radius: 22px;
    box-shadow: 0 30px 70px -20px rgba(0,0,0,.5);
    opacity: 0; transform: translateY(14px) scale(.98);
    transition: transform .24s cubic-bezier(.2,.8,.2,1), opacity .18s;
}
.wk-sheet--wide .wk-sheet-panel { width: min(820px, 100%); }
.wk-sheet.is-open .wk-sheet-bd { opacity: 1; }
.wk-sheet.is-open .wk-sheet-panel { opacity: 1; transform: none; }
.wk-sheet-head { position: relative; display: flex; align-items: flex-start; gap: 12px; padding: 18px 18px 14px 22px; border-bottom: 1px solid var(--border); }
.wk-sheet-title { font-size: 17px; font-weight: 800; color: var(--text); line-height: 1.3; }
.wk-sheet-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }
.wk-sheet-x {
    margin-left: auto; width: 34px; height: 34px; border-radius: 50%; flex-shrink: 0; border: none; cursor: pointer;
    background: var(--surface-2); color: var(--text-muted); font-size: 13px;
}
.wk-sheet-x:hover { color: var(--red); background: var(--red-soft); }
.wk-sheet-body { flex: 1; overflow-y: auto; padding: 18px 22px 22px; overscroll-behavior: contain; }
.wk-sheet-foot { display: flex; align-items: center; gap: 10px; padding: 14px 18px; border-top: 1px solid var(--border); }
.wk-sheet-foot:empty { display: none; }
.wk-spacer { flex: 1; font-size: 12.5px; color: var(--text-muted); text-align: center; }
@media (max-width: 640px) {
    .wk-sheet { align-items: flex-end; padding: 0; }
    .wk-sheet-panel, .wk-sheet--wide .wk-sheet-panel, .wk-sheet--xl .wk-sheet-panel { width: 100%; max-height: 92vh; border-radius: 22px 22px 0 0; transform: translateY(100%); }
    .wk-sheet-head { padding-top: 24px; }
    .wk-sheet-head::before { content: ''; position: absolute; top: 9px; left: 50%; width: 40px; height: 4px; margin-left: -20px; border-radius: 4px; background: var(--border); }
}

/* Demo — the photo/GIF shown whole over a blurred copy of itself, so
   portrait and landscape media both fill the box without being cropped */
.wk-demo { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 22px; align-items: start; }
.wk-demo-media { position: relative; border-radius: 16px; overflow: hidden; background: #15171b; aspect-ratio: 1 / 1; }
.wk-demo-media[data-orient="landscape"] { aspect-ratio: 4 / 3; }
.wk-demo-bg { position: absolute; inset: -24px; background-position: center; background-size: cover; filter: blur(22px) brightness(.62) saturate(1.15); }
.wk-demo-media img { position: relative; z-index: 1; width: 100%; height: 100%; object-fit: contain; display: block; }
.wk-demo-media .wk-ex-ph, .wk-demo-media .wk-ex-ph span { color: rgba(255,255,255,.6); }
.wk-demo-badge {
    position: absolute; z-index: 2; left: 10px; bottom: 10px; display: inline-flex; align-items: center; gap: 6px;
    padding: 4px 10px; border-radius: 20px; background: rgba(17,24,39,.66); color: #fff; font-size: 11px; font-weight: 700;
}
.wk-demo-info { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.wk-demo-info .wk-rx { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.wk-demo-info .wk-tags { margin: 0; }
.wk-demo h5 { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; color: var(--text-light); margin-bottom: 6px; }
.wk-demo p { font-size: 13.5px; line-height: 1.6; color: var(--text); }
.wk-demo p span { color: var(--text-muted); }
.wk-demo-tip { display: flex; gap: 10px; padding: 11px 13px; border-radius: 12px; background: var(--wk-amber-soft); font-size: 13px; line-height: 1.5; color: var(--text); }
.wk-demo-tip i { color: var(--wk-amber); margin-top: 3px; }
.wk-demo-video { align-self: flex-start; }
.wk-spark-card { padding: 12px 14px; border-radius: 14px; border: 1px solid var(--border); }
.wk-spark-top { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: var(--text-muted); margin-bottom: 8px; }
.wk-spark-top b { color: var(--text); font-size: 12.5px; }
.wk-spark { width: 100%; height: auto; display: block; overflow: visible; }
.wk-spark-axis { display: flex; justify-content: space-between; font-size: 11px; color: var(--text-muted); margin-top: 6px; }
.wk-demo p.wk-spark-empty { font-size: 12.5px; color: var(--text-muted); }
@media (max-width: 640px) {
    .wk-demo { grid-template-columns: 1fr; }
    .wk-demo-media { aspect-ratio: 16 / 11; }
}

/* Swap */
.wk-alts { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.wk-alt {
    position: relative; display: flex; align-items: center; gap: 12px; padding: 10px 38px 10px 10px; text-align: left;
    border-radius: 14px; border: 1.5px solid var(--border); background: var(--surface); color: var(--text); cursor: pointer;
    transition: border-color .15s, background .15s;
}
.wk-alt:hover { border-color: var(--red-mid); }
.wk-alt[aria-checked="true"] { border-color: var(--red); background: var(--red-soft); }
.wk-alt .wk-check { position: absolute; top: 50%; right: 10px; margin: -10px 0 0; }
.wk-alt-img { position: relative; width: 58px; height: 58px; border-radius: 10px; overflow: hidden; flex-shrink: 0; display: grid; place-items: center; background: var(--surface-2); color: var(--text-light); }
.wk-alt-img img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; display: block; }
.wk-alt-name { display: block; font-size: 13px; font-weight: 700; line-height: 1.3; }
.wk-alt-meta { display: block; font-size: 11.5px; color: var(--text-muted); margin-top: 3px; }
.wk-skel { height: 80px; border-radius: 14px; background: linear-gradient(90deg, var(--surface-2) 25%, var(--surface-3, #efeff2) 50%, var(--surface-2) 75%); background-size: 200% 100%; animation: wkShimmer 1.2s infinite linear; }
@keyframes wkShimmer { from { background-position: 200% 0; } to { background-position: -200% 0; } }
.wk-sheet-empty { text-align: center; padding: 30px 10px; color: var(--text-muted); font-size: 13px; }
.wk-sheet-empty i { display: block; font-size: 26px; color: var(--text-light); margin-bottom: 10px; }
@media (max-width: 640px) { .wk-alts, .wk-sheet .wk-splits { grid-template-columns: 1fr; } }

/* Adjust plan — choices on the left, a live preview of the new week on the right */
.wk-sheet--xl .wk-sheet-panel { width: min(980px, 100%); max-height: min(90vh, 840px); }
.wk-adj { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); gap: 26px; align-items: start; }
.wk-adj-form { display: flex; flex-direction: column; gap: 22px; min-width: 0; }
.wk-adj-label { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin-bottom: 10px; font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; color: var(--text-muted); }
.wk-adj-label span { font-size: 12px; font-weight: 600; text-transform: none; letter-spacing: 0; }
.wk-adj-hint { margin-top: 8px; font-size: 12px; color: var(--text-muted); }

.wk-days { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 4px; padding: 4px; border-radius: 14px; background: var(--surface-2); border: 1px solid var(--border); }
.wk-days button { height: 40px; border: none; border-radius: 10px; background: transparent; color: var(--text-muted); font-size: 15px; font-weight: 800; cursor: pointer; transition: background .15s, color .15s; }
.wk-days button:hover { color: var(--text); }
.wk-days button[aria-checked="true"] { background: var(--surface); color: var(--red); box-shadow: 0 1px 3px rgba(0,0,0,.16); }

.wk-opts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.wk-opt {
    display: flex; flex-direction: column; gap: 6px; padding: 13px 14px; text-align: left; min-width: 0;
    border-radius: 16px; border: 1.5px solid var(--border); background: var(--surface); color: var(--text); cursor: pointer;
    transition: border-color .15s, background .15s;
}
.wk-opt:hover { border-color: var(--red-mid); }
.wk-opt[aria-checked="true"] { border-color: var(--red); background: var(--red-soft); }
.wk-opt-top { display: flex; align-items: center; gap: 9px; min-width: 0; }
.wk-opt-radio { width: 18px; height: 18px; border-radius: 50%; flex-shrink: 0; border: 1.5px solid var(--border-strong, #c4c7cf); background: var(--surface); }
.wk-opt[aria-checked="true"] .wk-opt-radio { border-color: var(--red); background: var(--red); box-shadow: inset 0 0 0 3.5px var(--surface); }
.wk-opt-top b { font-size: 14px; font-weight: 800; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-opt-desc { font-size: 12.5px; color: var(--text-muted); line-height: 1.45; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.wk-opt-meta { margin-top: auto; padding-top: 2px; display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 20px; font-size: 11.5px; font-weight: 700; color: var(--text-light); }
.wk-opt-meta em {
    flex-shrink: 0; font-style: normal; font-size: 9.5px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase;
    padding: 3px 8px; border-radius: 20px; background: var(--surface-2); color: var(--text-muted); border: 1px solid var(--border); white-space: nowrap;
}
.wk-opt-meta em.wk-opt-rec { background: var(--wk-green-soft); color: var(--wk-green); border-color: transparent; }

.wk-levels { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.wk-levels button {
    position: relative; display: flex; flex-direction: column; align-items: flex-start; gap: 2px; padding: 12px 13px; min-width: 0;
    border-radius: 14px; border: 1.5px solid var(--border); background: var(--surface); color: var(--text); text-align: left; cursor: pointer;
    transition: border-color .15s, background .15s;
}
.wk-levels button:hover { border-color: var(--red-mid); }
.wk-levels button[aria-checked="true"] { border-color: var(--red); background: var(--red-soft); }
.wk-levels b { font-size: 13.5px; font-weight: 800; }
.wk-levels small { font-size: 11.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; }
.wk-levels em { position: absolute; top: 11px; right: 11px; font-style: normal; font-size: 9px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: var(--text-light); }
.wk-lv-bars { display: inline-flex; align-items: flex-end; gap: 2px; height: 14px; margin-bottom: 6px; }
.wk-lv-bars i { width: 4px; border-radius: 2px; background: var(--border); }
.wk-lv-bars i:nth-child(1) { height: 6px; } .wk-lv-bars i:nth-child(2) { height: 10px; } .wk-lv-bars i:nth-child(3) { height: 14px; }
.wk-lv-bars i.on { background: var(--red); }

.wk-adj-more { border-top: 1px solid var(--border); padding-top: 14px; }
.wk-adj-more summary { list-style: none; cursor: pointer; display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 700; color: var(--text); }
.wk-adj-more summary::-webkit-details-marker { display: none; }
.wk-adj-more summary span { font-weight: 600; color: var(--text-muted); }
.wk-adj-more summary i { font-size: 10px; color: var(--text-light); transition: transform .2s; }
.wk-adj-more[open] summary i { transform: rotate(90deg); }
.wk-adj-more .wk-focus { margin-top: 12px; }
.wk-focus { display: flex; flex-wrap: wrap; gap: 8px; }
.wk-focus button {
    height: 34px; padding: 0 14px; border-radius: 30px; border: 1.5px solid var(--border); background: var(--surface);
    color: var(--text); font-size: 12.5px; font-weight: 700; cursor: pointer;
}
.wk-focus button[aria-pressed="true"] { border-color: var(--red); background: var(--red); color: #fff; }

.wk-adj-prev { position: sticky; top: 0; display: flex; flex-direction: column; gap: 14px; min-width: 0; }
.wk-prev {
    padding: 18px; border-radius: 18px; color: #fff;
    background: radial-gradient(circle at 100% 0%, rgba(255,255,255,.18) 0, transparent 45%), linear-gradient(125deg, #ea4a58 0%, #dc3545 42%, #a51d2d 100%);
    box-shadow: 0 16px 30px -20px rgba(220,53,69,.8);
}
.wk-prev-eyebrow { font-size: 11px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; opacity: .85; }
.wk-prev-title { margin-top: 4px; font-size: 19px; font-weight: 800; letter-spacing: -.3px; line-height: 1.25; }
.wk-prev-sub { margin-top: 3px; font-size: 12.5px; opacity: .9; }
.wk-prev-days { margin-top: 14px; display: flex; flex-direction: column; gap: 5px; }
.wk-prev-days li { display: flex; align-items: center; gap: 10px; height: 32px; padding: 0 10px; border-radius: 10px; background: rgba(255,255,255,.14); font-size: 13px; font-weight: 700; }
.wk-prev-days li b { width: 42px; flex-shrink: 0; font-size: 10.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; opacity: .8; }
.wk-prev-days li span { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wk-prev-days li em { font-style: normal; font-size: 9.5px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; padding: 2px 7px; border-radius: 20px; background: rgba(0,0,0,.2); }
.wk-prev-days li.is-extra { background: transparent; border: 1px dashed rgba(255,255,255,.4); }
.wk-prev-chg { padding: 14px 16px; border-radius: 16px; border: 1px solid var(--border); }
.wk-prev-chg .wk-adj-label { margin-bottom: 8px; }
.wk-prev-chg li { display: flex; gap: 10px; padding: 8px 0; border-top: 1px solid var(--border); font-size: 12.5px; line-height: 1.45; color: var(--text); }
.wk-prev-chg li:first-child { border-top: none; padding-top: 0; }
.wk-prev-chg li > i { width: 16px; flex-shrink: 0; text-align: center; color: var(--red); margin-top: 2px; font-size: 12px; }
.wk-prev-chg li.is-keep > i { color: var(--wk-green); }
.wk-prev-chg s { color: var(--text-muted); }
.wk-adj-quota { display: inline-flex; align-items: center; gap: 8px; font-size: 12.5px; color: var(--text-muted); }
.wk-adj-quota b { color: var(--text); }
.wk-adj-quota .fa-dumbbell { color: var(--red); }
.wk-adj-quota.is-out { color: var(--wk-amber); }
@media (max-width: 780px) {
    .wk-adj { grid-template-columns: 1fr; }
    .wk-adj-prev { position: static; }
}
@media (max-width: 480px) {
    .wk-opts { grid-template-columns: 1fr; }
    .wk-levels button { padding: 11px 10px; }
    .wk-levels em { display: none; }
    .wk-adj-quota span { display: none; }
}

/* ---------- Responsive (container) ---------- */
@container (max-width: 1120px) {
    .wk-grid { grid-template-columns: minmax(0, 1fr) 300px; }
    .wk-onb-splits { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@container (max-width: 980px) {
    .wk-grid { grid-template-columns: 1fr; }
    .wk-rail { position: static; display: grid; grid-template-columns: 1fr 1fr; align-items: start; }
    .wk-strip { gap: 8px; }
    .wk-tile { padding: 11px 10px 13px; }
    .wk-hero { grid-template-columns: 1fr; }
    .wk-hero::after { right: -120px; }
    .wk-hero-week { min-width: 0; flex-direction: row; align-items: center; justify-content: space-between; flex-wrap: wrap; }
    .wk-onb-hero { grid-template-columns: 1fr; }
}
@container (max-width: 820px) {
    .wk-strip { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; padding: 2px 2px 6px; margin: 0 -2px 16px; scrollbar-width: none; }
    .wk-strip::-webkit-scrollbar { display: none; }
    .wk-tile { flex: 0 0 142px; scroll-snap-align: start; }
}
@container (max-width: 680px) {
    .wk-rail { grid-template-columns: 1fr; }
    .wk-head { flex-wrap: nowrap; margin-bottom: 16px; }
    .wk-head-l { flex: 1; }
    .wk-head-l > div { min-width: 0; }
    .wk-head-ico { width: 40px; height: 40px; font-size: 16px; }
    .wk-sub { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .wk-head .wk-btn { height: 36px; padding: 0 12px; }
    .wk-head .wk-btn-long { display: none; }
    .wk-tag--move { display: none; }
    .wk-hero { padding: 22px 18px; border-radius: 20px; gap: 20px; }
    .wk-hero-h { font-size: 27px; }
    .wk-hero-week { flex-direction: column; align-items: stretch; padding: 16px; }
    .wk-cta { flex: 1 1 100%; }
    .wk-cta-2 { flex: 1; justify-content: center; }
    .wk-tl::before, .wk-tl-clock { display: none; }
    .wk-tl-item { grid-template-columns: 1fr; }
    .wk-ex { grid-template-columns: 78px minmax(0, 1fr); column-gap: 12px; padding: 12px; }
    .wk-ex-media { grid-row: 1; width: 78px; height: 78px; }
    .wk-rx, .wk-ex-foot { grid-column: 1 / -1; }
    .wk-rx { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .wk-rx-c--load { grid-column: 1 / -1; display: flex; align-items: baseline; justify-content: space-between; gap: 10px; }
    .wk-phase-list { grid-template-columns: 1fr; }
    .wk-onb-splits { grid-template-columns: 1fr; }
    .wk-tile { flex-basis: 128px; }
}
@media (prefers-reduced-motion: reduce) {
    .wk-page *, .wk-page *::before { transition: none !important; animation: none !important; }
}
</style>

<?php if ($plan): ?>
<div class="wk-page" id="wkRoot" data-selected="<?= $selected ?>">
<div class="wk">

    <!-- Header -->
    <header class="wk-head">
        <div class="wk-head-l">
            <div class="wk-head-ico"><i class="fas fa-dumbbell"></i></div>
            <div style="min-width:0;">
                <h1 class="wk-title">My Workout</h1>
                <p class="wk-sub"><?= h(wk_clean_program_name($program['program_name'])) ?> · built <?= date('M j', strtotime($program['created_at'])) ?></p>
            </div>
        </div>
        <div class="wk-head-r">
            <button type="button" class="wk-btn" data-action="adjust"><i class="fas fa-sliders"></i> <span>Adjust<span class="wk-btn-long"> plan</span></span></button>
        </div>
    </header>

    <!-- Hero: the selected day + this week -->
    <section class="wk-hero" id="wkHero" aria-label="Selected workout">
        <div class="wk-hero-main">
            <?php foreach ($vm as $id => $v):
                $d = $v['day']; $st = $v['st']; $num = (int)$d['day_number'];
                $is_resume = $id === $week['resume_day'];
                if ($is_resume) {
                    $eyebrow = "Resume · {$st['today_n']} of {$st['ex_count']} logged today"; $pulse = true;
                } elseif ($v['done_today']) {
                    $eyebrow = 'Done today'; $pulse = false;
                } elseif ($id === $up_next) {
                    $eyebrow = "Up next · Day {$num} of {$total_days}"; $pulse = true;
                } elseif ($st['status'] !== 'todo') {
                    $eyebrow = 'Done ' . date('l', strtotime($st['last'])) . " · Day {$num}"; $pulse = false;
                } elseif ($st['extra']) {
                    $eyebrow = "Day {$num} · Extra session"; $pulse = false;
                } else {
                    $eyebrow = "Day {$num} of {$total_days}"; $pulse = false;
                }
                $equip_txt = $v['equip'] ? implode(' · ', array_slice($v['equip'], 0, 3)) : 'No equipment';
            ?>
            <div class="wk-hero-day" data-day-panel="<?= $id ?>" <?= $id === $selected ? '' : 'hidden' ?>>
                <div>
                    <div class="wk-eyebrow">
                        <?php if ($pulse): ?><span class="wk-pulse"></span><?php elseif ($v['done_today']): ?><i class="fas fa-circle-check"></i><?php endif; ?>
                        <?= h($eyebrow) ?>
                    </div>
                    <h2 class="wk-hero-h"><?= h($d['focus_area'] ?: $d['day_name']) ?></h2>
                </div>
                <?php if ($st['rest']): ?>
                <div class="wk-hero-meta"><span class="wk-gchip"><i class="fas fa-moon"></i> Rest &amp; recover</span></div>
                <?php else: ?>
                <div class="wk-hero-meta">
                    <span class="wk-gchip"><i class="fas fa-list-ol"></i> <?= count($v['items']) ?> exercises</span>
                    <span class="wk-gchip"><i class="fas fa-layer-group"></i> <?= $v['sets'] ?> sets</span>
                    <span class="wk-gchip"><i class="fas fa-clock"></i> ~<?= $v['est'] ?> min</span>
                    <span class="wk-gchip"><i class="fas fa-dumbbell"></i> <?= h($equip_txt) ?></span>
                    <?php if ($grace_note): ?>
                    <button type="button" class="wk-gchip wk-gchip--warn" data-action="renew"><i class="fas fa-hourglass-half"></i> <?= h($grace_note) ?></button>
                    <?php endif; ?>
                </div>
                <div class="wk-hero-actions">
                    <?php if ($is_resume): ?>
                    <button type="button" class="wk-cta" data-action="start" data-day="<?= $id ?>" data-idx="<?= (int)$week['resume_index'] ?>"><i class="fas fa-play"></i> Resume workout</button>
                    <?php elseif ($v['done_today']): ?>
                    <button type="button" class="wk-cta" data-action="start" data-day="<?= $id ?>" data-idx="0"><i class="fas fa-clipboard-check"></i> View today's session</button>
                    <?php else: ?>
                    <button type="button" class="wk-cta" data-action="start" data-day="<?= $id ?>" data-idx="0"><i class="fas fa-play"></i> Start workout</button>
                    <?php endif; ?>
                    <button type="button" class="wk-cta-2" data-action="demo" data-day="<?= $id ?>" data-idx="0"><i class="fas fa-circle-play"></i> Preview moves</button>
                    <?php if ($id !== $selected): ?>
                    <button type="button" class="wk-hero-link" data-action="select" data-day="<?= $selected ?>">Back to <?= $week['resume_day'] ? 'today' : 'up next' ?></button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <p class="wk-coach"><i class="fas fa-bolt"></i><span><?= h($coach) ?></span></p>
        </div>

        <aside class="wk-hero-week" aria-label="This week">
            <div class="wk-ring-row">
                <div class="wk-ring" role="img" aria-label="<?= $trained ?> of <?= $goal ?> workout days this week">
                    <svg viewBox="0 0 100 100">
                        <circle class="trk" cx="50" cy="50" r="40"/>
                        <circle class="val" cx="50" cy="50" r="40"
                                stroke-dasharray="<?= round($ring_c, 2) ?>" stroke-dashoffset="<?= round($ring_off, 2) ?>"
                                <?= $trained ? '' : 'visibility="hidden"' ?>/>
                    </svg>
                    <div class="wk-ring-c"><b><?= $trained ?><small>/<?= $goal ?></small></b><span>days</span></div>
                </div>
                <div class="wk-ring-txt">
                    <b><?= $trained >= $goal ? 'Weekly goal hit' : 'This week' ?></b>
                    <span><?= $trained ?> of <?= $goal ?> training days<br>Resets Monday</span>
                </div>
            </div>
            <div class="wk-cal">
                <?php for ($i = 0; $i < 7; $i++):
                    $ts = strtotime($week['week_start'] . " +$i day"); $ds = date('Y-m-d', $ts);
                    $trained_on = isset($week['trained_dates'][$ds]);
                    $cls = $trained_on ? 'is-done' : ($ds > $today ? 'is-future' : '');
                    if ($ds === $today) $cls .= ' is-today';
                ?>
                <div class="wk-cal-d <?= $cls ?>" title="<?= date('l, M j', $ts) ?><?= $trained_on ? ' · trained' : '' ?>">
                    <span class="wk-cal-dot"><?= $trained_on ? '<i class="fas fa-check"></i>' : date('j', $ts) ?></span>
                    <span class="wk-cal-lbl"><?= date('D', $ts) ?></span>
                </div>
                <?php endfor; ?>
            </div>
        </aside>
    </section>

    <!-- Plan strip -->
    <nav class="wk-strip" role="tablist" aria-label="Plan days">
        <?php foreach ($vm as $id => $v):
            $d = $v['day']; $st = $v['st'];
            $is_next = $id === $up_next || $id === $week['resume_day'];
            if ($st['rest'])                          $meta = 'Rest day';
            elseif ($id === $week['resume_day'])      $meta = "{$st['today_n']}/{$st['ex_count']} logged today";
            elseif ($st['status'] === 'done')         $meta = 'Done ' . date('D', strtotime($st['last']));
            elseif ($st['status'] === 'partial')      $meta = 'Part done ' . date('D', strtotime($st['last']));
            else                                      $meta = count($v['items']) . ' exercises · ~' . $v['est'] . 'm';
            $bar = $st['ex_count'] ? (int)round(min($st['ex_count'], $st['best']) / $st['ex_count'] * 100) : 0;
        ?>
        <button type="button" role="tab" id="wkTile<?= $id ?>"
                class="wk-tile<?= $id === $selected ? ' is-selected' : '' ?><?= $st['extra'] ? ' is-extra' : '' ?>"
                aria-selected="<?= $id === $selected ? 'true' : 'false' ?>" tabindex="<?= $id === $selected ? '0' : '-1' ?>"
                data-action="select" data-day="<?= $id ?>">
            <span class="wk-tile-top">
                <span class="wk-tile-num">Day <?= (int)$d['day_number'] ?></span>
                <?php if ($st['status'] === 'done'): ?>
                    <span class="wk-tile-st wk-tile-st--done" title="Done this week"><i class="fas fa-check"></i></span>
                <?php elseif ($is_next): ?>
                    <span class="wk-tile-st wk-tile-st--pill wk-tile-st--next"><?= $id === $week['resume_day'] ? 'Resume' : 'Next' ?></span>
                <?php elseif ($st['status'] === 'partial'): ?>
                    <span class="wk-tile-st wk-tile-st--partial" title="Partly done"><i class="fas fa-circle-half-stroke"></i></span>
                <?php elseif ($st['extra']): ?>
                    <span class="wk-tile-st wk-tile-st--pill wk-tile-st--extra" title="Beyond your <?= $goal ?>-day goal">Extra</span>
                <?php endif; ?>
            </span>
            <span class="wk-tile-focus"><?= h($d['focus_area'] ?: $d['day_name']) ?></span>
            <span class="wk-tile-meta"><?= h($meta) ?></span>
            <?php if ($bar > 0): ?><span class="wk-tile-bar<?= $st['status'] === 'done' ? '' : ' wk-tile-bar--partial' ?>" style="width:<?= $bar ?>%"></span><?php endif; ?>
        </button>
        <?php endforeach; ?>
    </nav>

    <div class="wk-grid">
        <!-- Workout flow -->
        <div class="wk-flow-col">
            <?php foreach ($vm as $id => $v): ?>
            <section class="wk-flow" data-day-panel="<?= $id ?>" <?= $id === $selected ? '' : 'hidden' ?> aria-labelledby="wkTile<?= $id ?>">
                <div class="wk-sec-head">
                    <h3 class="wk-sec-title"><i class="fas fa-route"></i> Workout flow</h3>
                    <?php if ($v['items']): ?><span class="wk-sec-meta"><?= count($v['items']) ?> exercises · <?= $v['sets'] ?> sets · ~<?= $v['est'] ?> min</span><?php endif; ?>
                </div>

                <?php if (!$v['items']): ?>
                <div class="wk-empty-day"><i class="fas fa-moon"></i><b>Rest day</b>Recovery is where the progress happens.</div>
                <?php else: ?>
                <ol class="wk-tl">
                    <li class="wk-tl-item">
                        <span class="wk-tl-clock">0m</span>
                        <details class="wk-phase wk-phase--warm">
                            <summary>
                                <span class="wk-phase-ico"><i class="fas fa-fire"></i></span>
                                <span class="wk-phase-t"><b>Warm-up</b><span>5 min · <?= count($WARMUP) ?> moves to get loose</span></span>
                                <i class="fas fa-chevron-down wk-phase-chev"></i>
                            </summary>
                            <ul class="wk-phase-list">
                                <?php foreach ($WARMUP as [$wn, $wt]): ?><li><?= h($wn) ?><span><?= h($wt) ?></span></li><?php endforeach; ?>
                            </ul>
                        </details>
                    </li>

                    <?php foreach ($v['items'] as $i => $ex):
                        $load  = $ex['load'];
                        $color = wk_group_color($ex['group']);
                    ?>
                    <li class="wk-tl-item<?= $ex['logged'] ? ' is-logged' : '' ?>">
                        <span class="wk-tl-clock"><?= $ex['logged'] ? '<i class="fas fa-check"></i>' : $ex['start'] . 'm' ?></span>
                        <article class="wk-ex">
                            <button type="button" class="wk-ex-media" data-action="demo" data-day="<?= $id ?>" data-idx="<?= $i ?>" aria-label="Show how to do <?= h($ex['name']) ?>">
                                <span class="wk-ex-ph"><i class="fas fa-dumbbell"></i><span><?= h($ex['group']) ?></span></span>
                                <?php if ($ex['media']): ?>
                                <img src="<?= h($ex['media']) ?>" alt="" loading="lazy" onerror="this.remove()">
                                <?php endif; ?>
                                <span class="wk-ex-no"><?= $i + 1 ?></span>
                                <?php if ($ex['gif']): ?><span class="wk-ex-play"><i class="fas fa-play"></i></span><?php endif; ?>
                            </button>

                            <div class="wk-ex-top">
                                <div style="min-width:0;">
                                    <h4 class="wk-ex-name"><?= h($ex['name']) ?></h4>
                                    <div class="wk-tags">
                                        <span class="wk-tag"><i class="wk-tag-dot" style="background:<?= $color ?>"></i><?= h($ex['group']) ?></span>
                                        <?php if ($ex['equip']): ?><span class="wk-tag"><?= h($ex['equip']) ?></span><?php endif; ?>
                                        <?php if (in_array($ex['move'], ['compound', 'isolation'], true)): ?><span class="wk-tag wk-tag--move"><?= ucfirst($ex['move']) ?></span><?php endif; ?>
                                        <?php if ($ex['pr']): ?><span class="wk-tag wk-tag--pr"><i class="fas fa-trophy"></i> Best <?= h($ex['pr']) ?></span><?php endif; ?>
                                        <?php if ($ex['logged']): ?><span class="wk-tag wk-tag--done"><i class="fas fa-check"></i> Logged today</span><?php endif; ?>
                                    </div>
                                </div>
                                <div class="wk-ex-acts">
                                    <button type="button" class="wk-icon-btn" data-action="demo" data-day="<?= $id ?>" data-idx="<?= $i ?>" title="How to do it" aria-label="How to do <?= h($ex['name']) ?>"><i class="fas fa-circle-info"></i></button>
                                    <button type="button" class="wk-icon-btn" data-action="swap" data-day="<?= $id ?>" data-idx="<?= $i ?>" title="Swap exercise" aria-label="Swap <?= h($ex['name']) ?>"><i class="fas fa-shuffle"></i></button>
                                </div>
                            </div>

                            <div class="wk-rx">
                                <div class="wk-rx-c"><b><?= $ex['sets'] ?></b><span>sets</span></div>
                                <div class="wk-rx-c"><b><?= h($ex['reps']) ?></b><span><?= $ex['unit'] === 'sec' ? 'sec hold' : 'reps' ?></span></div>
                                <div class="wk-rx-c"><b><?= $ex['rest'] ?>s</b><span>rest</span></div>
                                <div class="wk-rx-c wk-rx-c--load k-<?= h($load['kind']) ?>"><b><?= h($load['value']) ?></b><span><?= h($load['label']) ?></span></div>
                            </div>

                            <?php if ($ex['how'] || $load['tip']): ?>
                            <div class="wk-ex-foot">
                                <?php if ($ex['how']): ?>
                                <button type="button" class="wk-ex-how" data-action="demo" data-day="<?= $id ?>" data-idx="<?= $i ?>"><i class="fas fa-circle-question"></i><?= h($ex['how']) ?></button>
                                <?php endif; ?>
                                <?php if ($load['tip']): ?>
                                <span class="wk-ex-tip wk-ex-tip--<?= h($load['tip'][0]) ?>"><i class="fas <?= $load['tip'][0] === 'up' ? 'fa-arrow-trend-up' : 'fa-hand' ?>"></i><?= h($load['tip'][1]) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </article>
                    </li>
                    <?php endforeach; ?>

                    <li class="wk-tl-item">
                        <span class="wk-tl-clock"><?= $v['cool_at'] ?>m</span>
                        <details class="wk-phase wk-phase--cool">
                            <summary>
                                <span class="wk-phase-ico"><i class="fas fa-snowflake"></i></span>
                                <span class="wk-phase-t"><b>Cool-down</b><span>5 min · stretch it out</span></span>
                                <i class="fas fa-chevron-down wk-phase-chev"></i>
                            </summary>
                            <ul class="wk-phase-list">
                                <?php foreach ($COOLDOWN as [$cn, $ct]): ?><li><?= h($cn) ?><span><?= h($ct) ?></span></li><?php endforeach; ?>
                            </ul>
                        </details>
                    </li>
                    <li class="wk-tl-item wk-tl-end">
                        <span class="wk-tl-clock"><i class="fas fa-flag-checkered"></i></span>
                        <div class="wk-finish"><i class="fas fa-circle-check"></i><span><b>Finish &amp; log</b> — every set you tick in the workout is saved to My Progress as you go.</span></div>
                    </li>
                </ol>
                <?php endif; ?>
            </section>
            <?php endforeach; ?>
        </div>

        <!-- Rail -->
        <aside class="wk-rail">
            <section class="wk-card" aria-label="Muscles worked">
                <div class="wk-card-head">
                    <h3 class="wk-card-title"><i class="fas fa-person"></i> Muscles</h3>
                    <div class="wk-seg" role="group" aria-label="Muscle map view">
                        <button type="button" data-action="map-mode" data-mode="target" aria-pressed="true">This workout</button>
                        <button type="button" data-action="map-mode" data-mode="recovery" aria-pressed="false">Recovery</button>
                    </div>
                </div>
                <?= wk_body_figures() ?>
                <div class="wk-legend" id="wkLegendTarget">
                    <span>Light</span>
                    <span class="wk-ramp"><i style="background:rgba(220,53,69,.3)"></i><i style="background:rgba(220,53,69,.52)"></i><i style="background:rgba(220,53,69,.76)"></i><i style="background:#dc3545"></i></span>
                    <span>Most sets</span>
                </div>
                <div class="wk-legend" id="wkLegendRecovery" hidden>
                    <span class="wk-lg"><i style="background:#ef4444"></i>Recovering</span>
                    <span class="wk-lg"><i style="background:#f59e0b"></i>Almost ready</span>
                    <span class="wk-lg"><i style="background:rgba(34,197,94,.6)"></i>Ready</span>
                </div>
                <ul class="wk-ml" id="wkMapList"></ul>
            </section>

            <section class="wk-card" aria-label="Your plan">
                <div class="wk-plan-top">
                    <div class="wk-plan-ico"><i class="fas fa-clipboard-list"></i></div>
                    <div style="min-width:0;">
                        <div class="wk-plan-eyebrow">Your plan</div>
                        <div class="wk-plan-name"><?= h(wk_clean_program_name($program['program_name'])) ?></div>
                    </div>
                </div>
                <dl class="wk-facts">
                    <div class="wk-fact"><dt>Split</dt><dd><?= h($split_name ?: 'Custom') ?></dd></div>
                    <div class="wk-fact"><dt>Level</dt><dd><?= h(ucfirst($level)) ?></dd></div>
                    <div class="wk-fact"><dt>Goal</dt><dd><?= h(ucfirst(str_replace('_', ' ', $program['program_type'] ?: ($member['fitness_goal'] ?? 'fitness')))) ?></dd></div>
                    <div class="wk-fact"><dt>Weekly goal</dt><dd><?= $goal ?> days<button type="button" data-action="profile" title="Change it in your profile">Edit</button></dd></div>
                </dl>
                <div class="wk-meter">
                    <div class="wk-meter-top">
                        <span><?= $plan_over ? '<b>Plan cycle finished</b>' : '<b>Week ' . $plan_week . '</b> of ' . $plan_weeks ?></span>
                        <span><?= $plan_over ? 'Ready for a fresh plan?' : $plan_pct . '%' ?></span>
                    </div>
                    <div class="wk-meter-bar"><i style="width:<?= $plan_over ? 100 : $plan_pct ?>%"></i></div>
                </div>
                <?php if ($quota['is_premium']): ?>
                <div class="wk-quota wk-quota--pt"><i class="fas fa-dumbbell"></i><span><b>Unlimited</b> plan refreshes with personal training</span></div>
                <?php else: ?>
                <div class="wk-quota">
                    <i class="fas fa-rotate"></i>
                    <span><b><?= (int)$quota['remaining'] ?> of <?= (int)$quota['limit'] ?></b> refreshes left<br>Resets Monday</span>
                    <span class="wk-pips" aria-hidden="true">
                        <?php for ($p = 0; $p < $quota['limit']; $p++): ?>
                        <i class="<?= $p < $quota['used'] ? 'is-used' : '' ?><?= $p >= $quota['base_limit'] ? ' is-bonus' : '' ?>"></i>
                        <?php endfor; ?>
                    </span>
                </div>
                <?php endif; ?>
                <button type="button" class="wk-btn wk-btn--block" data-action="adjust"><i class="fas fa-sliders"></i> Adjust plan</button>
                <?php if (!$quota['is_premium']): ?>
                <button type="button" class="wk-upsell" data-action="upgrade"><i class="fas fa-dumbbell"></i> Unlimited refreshes + your own coach with a PT package</button>
                <?php endif; ?>
            </section>

            <?php if ($trainer_plan): ?>
            <section class="wk-card wk-coachplan" aria-label="Trainer plan">
                <div class="wk-coachplan-ico"><i class="fas fa-user-tie"></i></div>
                <div class="wk-coachplan-t">
                    <b><?= h($trainer_plan['program_name']) ?></b>
                    <span>Coach plan<?= $trainer_plan['trainer_name'] ? ' · ' . h($trainer_plan['trainer_name']) : '' ?></span>
                </div>
                <button type="button" class="wk-icon-btn" data-action="sessions" title="Open in My Schedule" aria-label="Open coach plan"><i class="fas fa-arrow-right"></i></button>
            </section>
            <?php endif; ?>
        </aside>
    </div>

    <!-- Adjust plan (cloned into the sheet; the preview is painted by paintAdjust()) -->
    <template id="wkTplAdjust">
        <div class="wk-adj">
            <div class="wk-adj-form">
                <section>
                    <div class="wk-adj-label">Training days per week <span>Your weekly goal</span></div>
                    <div class="wk-days" role="radiogroup" aria-label="Training days per week">
                        <?php for ($d = 1; $d <= 7; $d++): ?>
                        <button type="button" role="radio" data-action="adj-days" data-val="<?= $d ?>" aria-checked="<?= $d === $goal ? 'true' : 'false' ?>" aria-label="<?= $d ?> day<?= $d > 1 ? 's' : '' ?> a week"><?= $d ?></button>
                        <?php endfor; ?>
                    </div>
                    <p class="wk-adj-hint" data-days-hint></p>
                </section>

                <section>
                    <div class="wk-adj-label">Training split <span>How your days are organised</span></div>
                    <div class="wk-opts" role="radiogroup" aria-label="Training split">
                        <?php foreach ($templates as $tpl): ?>
                        <?= wk_split_option($tpl, $tpl['template_key'] === $cur_split) ?>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section>
                    <div class="wk-adj-label">Level <span>Sets × reps for your goal</span></div>
                    <div class="wk-levels" role="radiogroup" aria-label="Level">
                        <?php foreach ($LEVELS as $li => $lv): $sc = $schemes[$lv]; ?>
                        <button type="button" role="radio" data-action="adj-level" data-val="<?= $lv ?>" aria-checked="<?= $lv === $level ? 'true' : 'false' ?>">
                            <span class="wk-lv-bars" aria-hidden="true"><?php for ($b = 0; $b < 3; $b++): ?><i<?= $b <= $li ? ' class="on"' : '' ?>></i><?php endfor; ?></span>
                            <b><?= ucfirst($lv) ?></b>
                            <small><?= $sc['sets'] ?> × <?= h($sc['reps']) ?></small>
                            <?php if ($lv === $level): ?><em>Current</em><?php endif; ?>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </section>

                <details class="wk-adj-more">
                    <summary><i class="fas fa-chevron-right"></i> More options <span>· Day 1 focus</span></summary>
                    <div class="wk-focus" role="group" aria-label="Day 1 focus">
                        <?php foreach ($FOCI as $val => $label): ?>
                        <button type="button" data-action="focus" data-val="<?= h($val) ?>" aria-pressed="<?= $val === '' ? 'true' : 'false' ?>"><?= h($label) ?></button>
                        <?php endforeach; ?>
                    </div>
                </details>
            </div>

            <aside class="wk-adj-prev" aria-label="Preview" aria-live="polite">
                <div class="wk-prev">
                    <div class="wk-prev-eyebrow">Your new week</div>
                    <div class="wk-prev-title" data-prev-title></div>
                    <div class="wk-prev-sub" data-prev-sub></div>
                    <ol class="wk-prev-days" data-prev-days></ol>
                </div>
                <div class="wk-prev-chg">
                    <div class="wk-adj-label">What changes</div>
                    <ul data-prev-chg></ul>
                </div>
            </aside>
        </div>
    </template>

</div><!-- .wk -->

    <!-- Phone: sticky start bar once the hero button scrolls away -->
    <div class="wk-dock" id="wkDock" aria-hidden="true">
        <div class="wk-dock-t"><b></b><span></span></div>
        <button type="button" class="wk-btn wk-btn--primary" data-action="start" data-day="" data-idx="0" tabindex="-1"><i class="fas fa-play"></i> <span>Start</span></button>
    </div>
    <?= wk_sheet_markup() ?>
    <div id="wkData" hidden data-json="<?= h(json_encode($wk_data, $JSON_FLAGS)) ?>"></div>
</div><!-- .wk-page -->

<?php else: ?>
<!-- ═══ No plan yet: onboarding ═══ -->
<div class="wk-page" id="wkRoot">
<div class="wk">
    <header class="wk-head">
        <div class="wk-head-l">
            <div class="wk-head-ico"><i class="fas fa-dumbbell"></i></div>
            <div>
                <h1 class="wk-title">My Workout</h1>
                <p class="wk-sub">Let's build your personal training plan</p>
            </div>
        </div>
    </header>

    <section class="wk-hero wk-onb-hero" aria-label="Build your plan">
        <div class="wk-hero-main">
            <div class="wk-eyebrow"><span class="wk-pulse"></span> Let's get you moving</div>
            <h2 class="wk-hero-h">Build your training plan</h2>
            <p>Pick how you like to split your training. We'll fill a full week with exercises matched to your level and goal — and you can adjust it anytime.</p>
            <div class="wk-onb-chips">
                <span class="wk-gchip"><i class="fas fa-signal"></i> <?= h(ucfirst($profile_level)) ?></span>
                <span class="wk-gchip"><i class="fas fa-bullseye"></i> <?= h($goal_label) ?></span>
                <span class="wk-gchip"><i class="fas fa-calendar-week"></i> <?= $goal ?> days a week</span>
                <button type="button" class="wk-hero-link" data-action="profile">Edit in profile</button>
            </div>
        </div>
        <div class="wk-steps">
            <div class="wk-step"><span class="wk-step-n">1</span><div><strong>Pick a split</strong><small>Full body, upper/lower, push-pull-legs or a classic bro split.</small></div></div>
            <div class="wk-step"><span class="wk-step-n">2</span><div><strong>Train in order</strong><small>Whenever you come in, do the next day — no missed-day guilt.</small></div></div>
            <div class="wk-step"><span class="wk-step-n">3</span><div><strong>Log &amp; progress</strong><small>Every set you log shapes your next weights and your progress page.</small></div></div>
        </div>
    </section>

    <div class="wk-sec-head">
        <h3 class="wk-sec-title"><i class="fas fa-layer-group"></i> Choose your split</h3>
        <span class="wk-sec-meta">You can switch later from Adjust plan</span>
    </div>
    <div class="wk-onb-splits" role="radiogroup" aria-label="Training split">
        <?php foreach ($templates as $tpl): $is_rec = $tpl['template_key'] === $recommended; ?>
        <?= wk_split_card($tpl, $is_rec, $is_rec ? 'Recommended' : null) ?>
        <?php endforeach; ?>
    </div>
    <div class="wk-onb-foot">
        <p>Matched to your level (<b><?= h(ucfirst($profile_level)) ?></b>) and goal (<b><?= h($goal_label) ?></b>). Takes about a second.</p>
        <button type="button" class="wk-btn wk-btn--primary wk-btn--lg" data-action="generate" <?= $templates ? '' : 'disabled' ?>><i class="fas fa-wand-magic-sparkles"></i> Build my plan</button>
    </div>
</div><!-- .wk -->
    <?= wk_sheet_markup() ?>
    <div id="wkData" hidden data-json="<?= h(json_encode($wk_data, $JSON_FLAGS)) ?>"></div>
</div><!-- .wk-page -->
<?php endif; ?>

<!-- Workout session overlay (workout_session_inline.php) -->
<div id="workoutSessionOverlay" style="display:none;position:fixed;inset:0;background:var(--bg);z-index:1000;overflow-y:auto;">
    <div id="workoutSessionContent"></div>
</div>

<script>
(function () {
    'use strict';
    const root = document.getElementById('wkRoot');
    if (!root) return;

    let DATA = {};
    try { DATA = JSON.parse(document.getElementById('wkData').dataset.json || '{}'); } catch (e) {}
    const sheet    = document.getElementById('wkSheet');
    const $  = (sel, el) => (el || root).querySelector(sel);
    const $$ = (sel, el) => Array.from((el || root).querySelectorAll(sel));
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const swal  = o => Swal.fire(Object.assign({ confirmButtonColor: '#dc3545', background: 'var(--surface)', color: 'var(--text)' }, o));
    const toast = (icon, title) => Swal.fire({ toast: true, position: 'top-end', icon, title, timer: 2600, timerProgressBar: true, showConfirmButton: false, background: 'var(--surface)', color: 'var(--text)' });
    const fmtDate = d => new Date(d + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    const kg  = w => (+w).toFixed(2).replace(/\.?0+$/, '') + ' kg';
    const cap = s => s.charAt(0).toUpperCase() + s.slice(1);

    // ── Navigation helpers ─────────────────────────────────────────────────
    function nav(url, title) {
        if (typeof window.loadContent === 'function') window.loadContent(url, title);
        else location.href = 'dashboard.php?page=' + url.replace(/\.php.*$/, '');
    }
    const goPayments = renew => nav(renew ? 'payments.php?renew=1' : 'payments.php', 'My Payments');
    const goPt = () => nav('payments.php?pt=1', 'My Payments');   // the Personal training side of My Payments

    // Re-render this fragment in place (after a swap / rebuild / session)
    // without pushing another history entry.
    function reloadPage() {
        const wrap = document.getElementById('dynamic-content');
        if (!wrap) { location.reload(); return; }
        fetch('workout.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(r => { if (r.redirected || !r.ok) throw new Error(); return r.text(); })
            .then(html => {
                const top = window.scrollY; // the window scrolls, not #content-area
                document.body.style.overflow = '';
                wrap.innerHTML = html;
                wrap.querySelectorAll('script').forEach(old => {
                    const s = document.createElement('script');
                    if (old.src) { s.src = old.src; s.async = false; } else { s.textContent = old.textContent; }
                    document.head.appendChild(s);
                    setTimeout(() => s.remove(), 0);
                });
                window.scrollTo(0, top);
            })
            .catch(() => location.reload());
    }

    function api(action, opts) {
        opts = opts || {};
        const init = { headers: { 'X-Requested-With': 'XMLHttpRequest' } };
        if (opts.body) { init.method = 'POST'; init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opts.body); }
        return fetch('workout_api.php?action=' + action + (opts.qs || ''), init)
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response.' })))
            .then(d => {
                if (d && d.locked) {
                    swal({ icon: 'info', iconHtml: window.JC_CONFIRM_ICON, title: 'Membership inactive', text: d.message, confirmButtonText: 'See how to unlock' })
                        .then(r => { if (r.isConfirmed) { if (window.jcShowAccessModal) window.jcShowAccessModal(); else goPayments(true); } });
                    throw new Error('locked');
                }
                return d;
            });
    }

    // ── Sheet (dialog on desktop, bottom sheet on phones) ─────────────────
    let sheetOpener = null, sheetState = null;
    function openSheet(o) {
        sheetOpener = document.activeElement;
        sheetState = o.state || null;
        sheet.classList.toggle('wk-sheet--wide', !!o.wide);
        sheet.classList.toggle('wk-sheet--xl', !!o.xl);
        $('#wkSheetTitle', sheet).textContent = o.title || '';
        const sub = $('#wkSheetSub', sheet);
        sub.textContent = o.sub || '';
        sub.hidden = !o.sub;
        const body = $('.wk-sheet-body', sheet);
        body.innerHTML = '';
        if (typeof o.body === 'string') body.innerHTML = o.body; else if (o.body) body.appendChild(o.body);
        body.scrollTop = 0;
        $('.wk-sheet-foot', sheet).innerHTML = o.foot || '';
        sheet.hidden = false;
        document.body.style.overflow = 'hidden';
        document.body.classList.add('wk-sheet-open');
        requestAnimationFrame(() => {
            sheet.classList.add('is-open');
            $('.wk-sheet-x', sheet).focus({ preventScroll: true });
        });
    }
    function closeSheet() {
        if (sheet.hidden) return;
        sheet.classList.remove('is-open');
        sheetState = null;
        document.body.style.overflow = '';
        document.body.classList.remove('wk-sheet-open');
        setTimeout(() => {
            if (!sheet.classList.contains('is-open')) { sheet.hidden = true; $('.wk-sheet-body', sheet).innerHTML = ''; }
        }, 230);
        if (sheetOpener && document.body.contains(sheetOpener)) sheetOpener.focus({ preventScroll: true });
    }
    function onKey(e) {
        if (!document.body.contains(root)) { document.removeEventListener('keydown', onKey); return; }
        if (sheet.hidden || document.querySelector('.swal2-container')) return;
        if (e.key === 'Escape') { e.preventDefault(); closeSheet(); return; }
        if (sheetState && sheetState.type === 'demo' && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
            stepDemo(e.key === 'ArrowRight' ? 1 : -1);
            return;
        }
        if (e.key === 'Tab') { // keep focus inside the sheet
            const f = $$('button:not([disabled]), a[href]', $('.wk-sheet-panel', sheet));
            if (!f.length) return;
            if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
            else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
        }
    }
    document.addEventListener('keydown', onKey);

    // ── Radio cards (splits, swap alternatives) ─────────────────────────
    function pickRadio(el) {
        const group = el.closest('[role="radiogroup"]');
        if (!group) return;
        group.querySelectorAll('[role="radio"]').forEach(r => r.setAttribute('aria-checked', r === el ? 'true' : 'false'));
    }

    // ── Onboarding: build the first plan ─────────────────────────────────
    function generatePlan(btn) {
        const pick = $('.wk-onb-splits [aria-checked="true"]');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Building your plan…';
        api('generate', { body: { action: 'generate', split_key: pick ? pick.dataset.key : null } })
            .then(d => {
                if (d.success) { toast('success', 'Your plan is ready!'); reloadPage(); return; }
                throw new Error(d.message || 'Could not build your plan.');
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-wand-magic-sparkles"></i> Build my plan';
                if (err.message !== 'locked') swal({ icon: 'error', title: 'Something went wrong', text: err.message || 'Please try again.' });
            });
    }

    if (!DATA.days || !Object.keys(DATA.days).length) {
        root.addEventListener('click', e => {
            const el = e.target.closest('[data-action]');
            if (!el || el.disabled) return;
            const a = el.dataset.action;
            if (a === 'split') pickRadio(el);
            else if (a === 'generate') generatePlan(el);
            else if (a === 'profile') nav('profile.php', 'My Profile');
            else if (a === 'sheet-close') closeSheet();
        });
        return;
    }

    // ── Day selection ─────────────────────────────────────────────────────
    function selectDay(id, opts) {
        id = String(id);
        if (!DATA.days[id]) return;
        opts = opts || {};
        root.dataset.selected = id;
        $$('[data-day-panel]').forEach(p => { p.hidden = p.dataset.dayPanel !== id; });
        $$('.wk-tile').forEach(t => {
            const on = t.dataset.day === id;
            t.classList.toggle('is-selected', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
            if (on && opts.focus) t.focus({ preventScroll: true });
            if (on && !opts.initial) t.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
        });
        paintMap();
        syncDock();
    }
    const strip = $('.wk-strip');
    if (strip) strip.addEventListener('keydown', e => {
        const tiles = $$('.wk-tile');
        const i = tiles.findIndex(t => t.classList.contains('is-selected'));
        const j = { ArrowRight: (i + 1) % tiles.length, ArrowLeft: (i - 1 + tiles.length) % tiles.length, Home: 0, End: tiles.length - 1 }[e.key];
        if (j === undefined) return;
        e.preventDefault();
        selectDay(tiles[j].dataset.day, { focus: true });
    });

    // ── Muscle map ────────────────────────────────────────────────────────
    const REGIONS = {
        Chest: ['chest'], Back: ['lats', 'traps', 'lowerback'], Shoulders: ['delts'],
        Biceps: ['biceps', 'forearms'], Triceps: ['triceps'], Arms: ['biceps', 'triceps', 'forearms'],
        Core: ['abs', 'obliques'], Legs: ['quads', 'hamstrings', 'glutes', 'calves'],
        'Full Body': ['chest', 'lats', 'delts', 'quads', 'glutes', 'hamstrings', 'abs'], Cardio: ['quads', 'hamstrings', 'calves']
    };
    const RECOVERY_GROUPS = ['Chest', 'Back', 'Shoulders', 'Biceps', 'Triceps', 'Core', 'Legs'];
    const colorOf = g => (DATA.colors && DATA.colors[g]) || '#94a3b8';
    let mapMode = 'target';

    function paintMap() {
        const regs = $$('.wk-fig [data-m]');
        const list = $('#wkMapList');
        const day  = DATA.days[root.dataset.selected];
        regs.forEach(r => r.removeAttribute('class'));
        $('#wkLegendTarget').hidden = mapMode !== 'target';
        $('#wkLegendRecovery').hidden = mapMode !== 'recovery';

        if (mapMode === 'target') {
            const groups = Object.entries(day ? day.groups : {});
            const score = {};
            groups.forEach(([g, sets]) => (REGIONS[g] || []).forEach(m => {
                score[m] = (score[m] || 0) + sets * (g === 'Full Body' || g === 'Cardio' ? 0.5 : 1);
            }));
            const max = Math.max(1, ...Object.values(score));
            regs.forEach(r => {
                const s = score[r.dataset.m];
                if (s) r.setAttribute('class', 'lv' + Math.min(4, Math.max(1, Math.ceil(s / max * 4))));
            });
            groups.sort((a, b) => b[1] - a[1]);
            const top = groups.length ? groups[0][1] : 1;
            list.innerHTML = groups.length ? groups.map(([g, s]) =>
                `<li class="wk-ml-row"><span class="wk-ml-name"><i class="wk-tag-dot" style="background:${colorOf(g)}"></i>${esc(g)}</span>` +
                `<span class="wk-ml-bar"><i style="width:${Math.round(s / top * 100)}%"></i></span><span class="wk-ml-val">${s} set${s === 1 ? '' : 's'}</span></li>`
            ).join('') : '<li class="wk-ml-empty">Rest day — nothing targeted.</li>';
        } else {
            const rec = DATA.recovery || {};
            const agoOf = g => {
                const vals = [rec[g], rec['Full Body']].filter(v => v !== undefined);
                return vals.length ? Math.min(...vals) : undefined;
            };
            const regionAgo = {};
            Object.entries(rec).forEach(([g, ago]) => (REGIONS[g] || []).forEach(m => {
                if (regionAgo[m] === undefined || ago < regionAgo[m]) regionAgo[m] = ago;
            }));
            regs.forEach(r => {
                const a = regionAgo[r.dataset.m];
                r.setAttribute('class', a === undefined || a >= 3 ? 'rc-fresh' : (a <= 1 ? 'rc-hot' : 'rc-warm'));
            });
            list.innerHTML = RECOVERY_GROUPS.map(g => {
                const a = agoOf(g);
                const [txt, cls] = a === undefined ? ['Ready · not trained lately', 'is-fresh']
                    : a === 0 ? ['Trained today', 'is-hot'] : a === 1 ? ['Yesterday', 'is-hot']
                    : a === 2 ? ['2 days ago', 'is-warm'] : [a + ' days ago · ready', 'is-fresh'];
                return `<li class="wk-ml-row wk-ml-row--rec"><span class="wk-ml-name"><i class="wk-tag-dot" style="background:${colorOf(g)}"></i>${esc(g)}</span>` +
                       `<span class="wk-ml-val ${cls}">${txt}</span></li>`;
            }).join('');
        }
    }

    // ── Phone dock: appears once the hero's Start button has scrolled up
    //    under the portal's sticky topbar (the window is the scroller) ───────
    const dock = document.getElementById('wkDock');
    const TOPBAR = 64;
    function syncDock() {
        if (!dock) return;
        const id  = root.dataset.selected;
        const cta = $('.wk-hero-day[data-day-panel="' + id + '"] .wk-cta');
        const day = DATA.days[id];
        const btn = dock.querySelector('button');
        if (cta && day) {
            dock.querySelector('b').textContent = day.focus;
            dock.querySelector('.wk-dock-t span').textContent = day.ex.length + ' exercises · ~' + day.est + ' min';
            btn.dataset.day = cta.dataset.day;
            btn.dataset.idx = cta.dataset.idx;
            btn.querySelector('span').textContent = /Resume/.test(cta.textContent) ? 'Resume' : (/View/.test(cta.textContent) ? 'View' : 'Start');
        }
        const on = !!cta && root.clientWidth < 760 && cta.getBoundingClientRect().bottom < TOPBAR;
        dock.classList.toggle('is-on', on);
        dock.setAttribute('aria-hidden', on ? 'false' : 'true');
        btn.tabIndex = on ? 0 : -1;
    }
    function onScroll() {
        if (!document.body.contains(root)) { window.removeEventListener('scroll', onScroll); return; }
        syncDock(); // one getBoundingClientRect — cheap enough to run per scroll event
    }
    window.addEventListener('scroll', onScroll, { passive: true });

    // ── Start a session ──────────────────────────────────────────────────
    // The session decides where to open: the warm-up screen on a fresh day,
    // the next unfinished exercise on a resume, the summary for a day already
    // finished today (its sets stay editable — there is one log per exercise
    // per day, so "doing it again" would only overwrite the first).
    function startWorkout(dayId) {
        if (DATA.days[dayId]) openSession(dayId);
    }
    let sessionOpen = false;
    const WS_STATE = { page: 'workout', url: 'workout.php', ws: 1 };
    function sessionShut() {
        const overlay = document.getElementById('workoutSessionOverlay');
        if (overlay) overlay.style.display = 'none';
        document.body.style.overflow = '';
        document.body.classList.remove('ws-open');
        sessionOpen = false;
    }
    function openSession(dayId) {
        const overlay = document.getElementById('workoutSessionOverlay');
        const content = document.getElementById('workoutSessionContent');
        content.innerHTML = '<div style="display:flex;align-items:center;justify-content:center;height:100vh;"><div style="text-align:center;color:var(--text-muted);"><div style="width:36px;height:36px;border:3px solid var(--border);border-top-color:var(--red);border-radius:50%;animation:spin .7s linear infinite;margin:0 auto 14px;"></div><p style="font-size:13px;">Loading session…</p></div></div>';
        overlay.style.display = 'block';
        document.body.style.overflow = 'hidden';
        document.body.classList.add('ws-open'); // hides the chat bubble, which sits above the overlay
        sessionOpen = true;
        // Browser Back asks before leaving a workout instead of dropping it:
        // the session gets its own history entry and the shell's popstate hook
        // (dashboard.php) hands Back to it. A shell loaded before that hook
        // existed has no JC_SPA_POPGUARD — there, Back just reloads this page.
        if (window.JC_SPA_POPGUARD) {
            history.pushState(WS_STATE, '', location.href);
            window.jcPopGuard = function () {
                if (!sessionOpen || !document.body.contains(root)) return false;
                history.pushState(WS_STATE, '', location.href);
                if (window.wsSession) window.wsSession.askLeave();
                return true;
            };
        }
        fetch('workout_session_inline.php?day_id=' + dayId, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(r => { if (!r.ok) throw new Error(); return r.text(); })
            .then(html => {
                content.innerHTML = html;
                content.querySelectorAll('script').forEach(s => {
                    const ns = document.createElement('script');
                    ns.textContent = s.textContent;
                    s.parentNode.replaceChild(ns, s);
                });
            })
            .catch(() => {
                window.closeWorkoutSession({ stay: true });
                swal({ icon: 'error', title: "Couldn't open the session", text: 'Please check your connection and try again.' });
            });
    }
    // Called by workout_session_inline.php when the session closes.
    // opts.go 'progress' → My Progress; opts.stay → don't re-render this page.
    window.closeWorkoutSession = function (opts) {
        opts = opts || {};
        if (window.wsSession) window.wsSession.destroy();
        sessionShut();
        const content = document.getElementById('workoutSessionContent');
        if (content) content.innerHTML = '';
        let went = false;
        const after = () => {
            if (went) return;
            went = true;
            if (opts.go === 'progress') nav('workout_summary.php', 'My Progress');
            else if (!opts.stay) reloadPage();
        };
        // Drop the session's history entry first; the hook swallows that one Back
        if (window.JC_SPA_POPGUARD && history.state && history.state.ws) {
            window.jcPopGuard = function () { window.jcPopGuard = null; after(); return true; };
            history.back();
            setTimeout(() => { if (!went) { window.jcPopGuard = null; after(); } }, 700);
        } else {
            window.jcPopGuard = null;
            after();
        }
    };

    // ── Demo sheet ────────────────────────────────────────────────────────
    const rxCell = (val, label) => `<div class="wk-rx-c"><b>${esc(val)}</b><span>${esc(label)}</span></div>`;
    // Each exercise is counted in its own unit: kg for loaded lifts, reps for
    // bodyweight moves, seconds for holds (wk_track_mode() in workout_helpers.php)
    const unitFmt = (v, mode) => mode === 'time' ? Math.round(v) + 's' : mode === 'reps' ? Math.round(v) + ' reps' : kg(v);
    function sparkHtml(ex) {
        const pts = (ex.series || []).filter(p => +p[1] > 0);
        const sessions = ex.sessions ? `<span>${ex.sessions} session${ex.sessions === 1 ? '' : 's'}</span>` : '';
        if (!pts.length) {
            const msg = ex.sessions && ex.mode === 'time'
                ? 'Hold times are tracked from your next session — time each set in the workout player.'
                : 'Nothing logged yet — your first session shows up here.';
            return `<div class="wk-spark-card"><div class="wk-spark-top"><b>Your history</b>${sessions}</div><p class="wk-spark-empty">${msg}</p></div>`;
        }
        const W = 280, H = 64, P = 7;
        const ws = pts.map(p => +p[1]);
        const min = Math.min(...ws), max = Math.max(...ws), span = (max - min) || 1;
        const xy = pts.map((p, i) => [
            pts.length === 1 ? W / 2 : P + i * (W - 2 * P) / (pts.length - 1),
            max === min ? H / 2 : H - P - ((+p[1] - min) / span) * (H - 2 * P)
        ]);
        const line = xy.map(q => q[0].toFixed(1) + ',' + q[1].toFixed(1)).join(' ');
        const area = 'M' + xy[0][0].toFixed(1) + ',' + H + ' L' + line.split(' ').join(' L') + ' L' + xy[xy.length - 1][0].toFixed(1) + ',' + H + ' Z';
        const dots = xy.map((q, i) => `<circle cx="${q[0].toFixed(1)}" cy="${q[1].toFixed(1)}" r="${i === xy.length - 1 ? 4 : 2.6}" fill="${i === xy.length - 1 ? '#dc3545' : 'var(--surface)'}" stroke="#dc3545" stroke-width="1.8"/>`).join('');
        const last = pts[pts.length - 1];
        return `<div class="wk-spark-card">
            <div class="wk-spark-top"><b>Your history</b><span>Best ${esc(ex.pr || unitFmt(max, ex.mode))} · ${ex.sessions} session${ex.sessions === 1 ? '' : 's'}</span></div>
            <svg class="wk-spark" viewBox="0 0 ${W} ${H}" aria-hidden="true">
                <path d="${area}" fill="rgba(220,53,69,.1)"/>
                <polyline points="${line}" fill="none" stroke="#dc3545" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>${dots}
            </svg>
            <div class="wk-spark-axis"><span>${fmtDate(pts[0][0])}</span><span>${fmtDate(last[0])} · ${esc(unitFmt(last[1], ex.mode))}</span></div>
        </div>`;
    }
    function renderDemo() {
        const st = sheetState, day = DATA.days[st.dayId], ex = day.ex[st.idx], n = day.ex.length;
        $('#wkSheetTitle', sheet).textContent = ex.name;
        const sub = $('#wkSheetSub', sheet);
        sub.textContent = day.focus + ' · exercise ' + (st.idx + 1) + ' of ' + n;
        sub.hidden = false;
        const tags = `<span class="wk-tag"><i class="wk-tag-dot" style="background:${colorOf(ex.group)}"></i>${esc(ex.group)}</span>` +
            (ex.equip ? `<span class="wk-tag">${esc(ex.equip)}</span>` : '') +
            (ex.pr ? `<span class="wk-tag wk-tag--pr"><i class="fas fa-trophy"></i> Best ${esc(ex.pr)}</span>` : '');
        const src = ex.media_lg || ex.media;
        const lastBlock = ex.load.kind === 'last'
            ? `<div><h5>Last time</h5><p><b>${esc(ex.last || ex.load.value)}</b> <span>· ${esc(ex.last_date ? fmtDate(ex.last_date) : ex.load.label)}</span></p></div>`
            : `<div><h5>Starting point</h5><p><b>${esc(ex.load.value)}</b> <span>· ${esc(ex.load.label)}</span></p></div>`;
        const body = $('.wk-sheet-body', sheet);
        body.innerHTML = `<div class="wk-demo">
            <div class="wk-demo-media" data-orient="square">
                ${src ? `<span class="wk-demo-bg" style="background-image:url('${esc(src)}')"></span>` : ''}
                <div class="wk-ex-ph"><i class="fas fa-dumbbell"></i><span>${src ? '' : 'No demo yet'}</span></div>
                ${src ? `<img src="${esc(src)}" alt="${esc(ex.name)} demonstration">
                <span class="wk-demo-badge"><i class="fas ${ex.gif ? 'fa-circle-play' : 'fa-image'}"></i> ${ex.gif ? 'Animated demo' : 'Photo'}</span>` : ''}
            </div>
            <div class="wk-demo-info">
                <div class="wk-tags">${tags}</div>
                <div class="wk-rx">${rxCell(ex.sets, 'sets')}${rxCell(ex.reps, ex.unit === 'sec' ? 'sec hold' : 'reps')}${rxCell(ex.rest + 's', 'rest')}</div>
                ${lastBlock}
                ${ex.how ? `<div><h5>How to do it</h5><p>${esc(ex.how)}</p></div>` : ''}
                ${ex.tips ? `<div class="wk-demo-tip"><i class="fas fa-lightbulb"></i><span>${esc(ex.tips)}</span></div>` : ''}
                ${sparkHtml(ex)}
                ${ex.video ? `<a class="wk-btn wk-demo-video" href="${esc(ex.video)}" target="_blank" rel="noopener"><i class="fab fa-youtube"></i> Find a video guide</a>` : ''}
            </div>
        </div>`;
        const img = $('.wk-demo-media img', body);
        if (img) {
            const fit = () => { if (img.naturalWidth) img.parentNode.dataset.orient = img.naturalWidth / img.naturalHeight > 1.15 ? 'landscape' : 'square'; };
            img.addEventListener('load', fit);
            img.addEventListener('error', () => {
                const box = img.parentNode;
                box.querySelectorAll('.wk-demo-bg, .wk-demo-badge, img').forEach(x => x.remove());
                box.querySelector('.wk-ex-ph span').textContent = 'Demo unavailable';
            });
            if (img.complete) fit();
        }
        body.scrollTop = 0;
        const foot = $('.wk-sheet-foot', sheet);
        foot.querySelector('[data-dir="-1"]').disabled = st.idx === 0;
        foot.querySelector('[data-dir="1"]').disabled = st.idx === n - 1;
        foot.querySelector('.wk-spacer').textContent = (st.idx + 1) + ' / ' + n;
    }

    function openDemo(dayId, idx) {
        if (!DATA.days[dayId] || !DATA.days[dayId].ex.length) return;
        openSheet({
            wide: true, state: { type: 'demo', dayId: String(dayId), idx: idx },
            foot: '<button type="button" class="wk-btn" data-action="demo-step" data-dir="-1"><i class="fas fa-chevron-left"></i> Prev</button>' +
                  '<span class="wk-spacer"></span>' +
                  '<button type="button" class="wk-btn" data-action="demo-step" data-dir="1">Next <i class="fas fa-chevron-right"></i></button>'
        });
        renderDemo();
    }
    function stepDemo(dir) {
        if (!sheetState || sheetState.type !== 'demo') return;
        const n = DATA.days[sheetState.dayId].ex.length;
        const next = sheetState.idx + dir;
        if (next < 0 || next >= n) return;
        sheetState.idx = next;
        renderDemo();
    }

    // ── Swap sheet ───────────────────────────────────────────────────────
    function openSwap(dayId, idx) {
        const ex = DATA.days[dayId].ex[idx];
        openSheet({
            title: 'Swap ' + ex.name, sub: 'Pick a ' + ex.group.toLowerCase() + ' alternative for this slot',
            state: { type: 'swap', dayId: String(dayId), idx: idx, pick: null },
            body: '<div class="wk-alts">' + '<div class="wk-skel"></div>'.repeat(6) + '</div>',
            foot: '<span class="wk-spacer"></span><button type="button" class="wk-btn" data-action="sheet-close">Cancel</button>' +
                  '<button type="button" class="wk-btn wk-btn--primary" data-action="swap-confirm" disabled><i class="fas fa-shuffle"></i> Swap exercise</button>'
        });
        const st = sheetState;
        api('get_alternative_exercises', { qs: '&exercise_id=' + ex.eid + '&day_id=' + dayId })
            .then(d => {
                if (sheetState !== st) return;
                const list = (d && d.exercises) || [];
                const body = $('.wk-sheet-body', sheet);
                if (!list.length) {
                    body.innerHTML = '<div class="wk-sheet-empty"><i class="fas fa-magnifying-glass"></i>No close alternatives in the library for this one yet.</div>';
                    return;
                }
                body.innerHTML = '<div class="wk-alts" role="radiogroup" aria-label="Alternatives">' + list.map(a =>
                    `<button type="button" class="wk-alt" role="radio" aria-checked="false" data-action="alt" data-id="${+a.exercise_id}" data-name="${esc(a.exercise_name)}">
                        <span class="wk-alt-img"><i class="fas fa-dumbbell"></i>${a.media ? `<img src="${esc(a.media)}" alt="" loading="lazy" onerror="this.remove()">` : ''}</span>
                        <span style="min-width:0"><span class="wk-alt-name">${esc(a.exercise_name)}</span>
                        <span class="wk-alt-meta">${esc([a.equipment || 'Any equipment', a.difficulty ? cap(a.difficulty) : ''].filter(Boolean).join(' · '))}</span></span>
                        <span class="wk-check" aria-hidden="true"><i class="fas fa-check"></i></span>
                    </button>`).join('') + '</div>';
            })
            .catch(err => {
                if (err.message !== 'locked' && sheetState === st) {
                    $('.wk-sheet-body', sheet).innerHTML = '<div class="wk-sheet-empty"><i class="fas fa-triangle-exclamation"></i>Couldn\'t load alternatives. Please try again.</div>';
                }
            });
    }
    function confirmSwap(btn) {
        const st = sheetState;
        if (!st || !st.pick) return;
        const ex = DATA.days[st.dayId].ex[st.idx];
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Swapping…';
        api('replace_exercise', { body: { workout_exercise_id: ex.weid, new_exercise_id: st.pick.id } })
            .then(d => {
                if (!d.success) throw new Error(d.message || 'Could not swap this exercise.');
                closeSheet();
                toast('success', st.pick.name + ' is in');
                reloadPage();
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-shuffle"></i> Swap exercise';
                if (err.message !== 'locked') swal({ icon: 'error', title: "Couldn't swap", text: err.message });
            });
    }

    // ── Adjust plan sheet ────────────────────────────────────────────────
    // Choices on the left; the right column previews the new week as you go.
    // Changing only the weekly goal saves it straight away (no refresh used);
    // anything else rebuilds all 7 days through regenerate.
    function adjustPlan() {
        const st = sheetState, A = DATA.adjust || {}, cur = A.cur || {};
        const changed = {
            split: st.split !== cur.split,
            level: st.level !== cur.level,
            days:  st.days !== cur.days,
            focus: !!st.focus
        };
        const rebuild = changed.split || changed.level || changed.focus || !changed.days; // nothing changed = fresh exercises
        return { A, cur, changed, rebuild };
    }
    function adjustQuota(needsRefresh) {
        const q = DATA.quota || {};
        if (q.is_premium) return { can: true, html: '<span class="wk-adj-quota"><i class="fas fa-dumbbell"></i><span><b>Unlimited</b> rebuilds with personal training</span></span>' };
        if (!needsRefresh) return { can: true, html: '<span class="wk-adj-quota"><i class="fas fa-circle-check"></i><span>Saving your goal doesn\'t use a refresh</span></span>' };
        if (q.allowed) return { can: true, html: `<span class="wk-adj-quota"><i class="fas fa-rotate"></i><span><b>${q.remaining} of ${q.limit}</b> refreshes left · resets Monday</span></span>` };
        return { can: false, html: '<span class="wk-adj-quota is-out"><i class="fas fa-lock"></i><span>No refreshes left · resets Monday</span></span>' +
                                    '<button type="button" class="wk-btn" data-action="upgrade"><i class="fas fa-dumbbell"></i> See PT packages</button>' };
    }
    function paintAdjust() {
        const st = sheetState;
        if (!st || st.type !== 'adjust') return;
        const { A, cur, changed, rebuild } = adjustPlan();
        const body = $('.wk-sheet-body', sheet);
        const check = (sel, fn) => $$(sel, body).forEach(b => b.setAttribute('aria-checked', fn(b) ? 'true' : 'false'));
        check('[data-action="adj-days"]', b => +b.dataset.val === st.days);
        check('[data-action="adj-split"]', b => b.dataset.key === st.split);
        check('[data-action="adj-level"]', b => b.dataset.val === st.level);
        // "Recommended" follows the level being picked
        const rec = (A.recommend || {})[st.level];
        $$('.wk-opt', body).forEach(o => { const em = o.querySelector('.wk-opt-rec'); if (em) em.hidden = o.dataset.key !== rec; });

        $('[data-days-hint]', body).textContent = st.days >= 7 ? 'Every day of your plan counts toward your goal.'
            : st.days === 6 ? 'Day 7 becomes an optional extra session.'
            : 'Days ' + (st.days + 1) + '–7 become optional extra sessions.';

        const sp = (A.splits || {})[st.split] || { name: cur.splitName || 'Custom', foci: [] };
        const foci = (sp.foci || []).slice();
        if (st.focus && foci.length) foci[0] = st.focus; // regenerate replaces the first focus in the rotation
        const sc = (A.schemes || {})[st.level] || { sets: 3, sub: 2, reps: '10–12', rest: 60 };
        $('[data-prev-title]', body).textContent = sp.name + ' · ' + cap(st.level);
        $('[data-prev-sub]', body).textContent = (sc.sub === sc.sets ? sc.sets : sc.sub + '–' + sc.sets) + ' sets · ' + sc.reps + ' reps · ' + sc.rest + '–' + (sc.rest + 20) + 's rest';
        $('[data-prev-days]', body).innerHTML = foci.length ? [1, 2, 3, 4, 5, 6, 7].map(d => {
            const extra = d > st.days;
            return `<li class="${extra ? 'is-extra' : ''}"><b>Day ${d}</b><span>${esc(foci[(d - 1) % foci.length])}</span>${extra ? '<em>Extra</em>' : ''}</li>`;
        }).join('') : '';

        const rows = [];
        const from = (a, b) => `<s>${esc(a)}</s> → <b>${esc(b)}</b>`;
        if (changed.split) rows.push(['fa-layer-group', 'Split ' + from(cur.splitName || 'Custom', sp.name)]);
        if (changed.level) rows.push(['fa-signal', 'Level ' + from(cap(cur.level), cap(st.level))]);
        if (changed.days)  rows.push(['fa-calendar-week', 'Weekly goal ' + from(cur.days + ' days', st.days + ' days')]);
        if (changed.focus) rows.push(['fa-crosshairs', 'Day 1 focus <b>' + esc(st.focus) + '</b>']);
        if (rebuild) rows.push(['fa-wand-magic-sparkles', (changed.split || changed.level || changed.focus ? 'All 7 days are rebuilt with new exercises' : '<b>Same settings</b> — all 7 days get fresh exercises')]);
        else rows.push(['fa-dumbbell', 'Your exercises stay exactly as they are']);
        rows.push(['fa-shield-heart', 'Your logged history and records are kept', 'is-keep']);
        $('[data-prev-chg]', body).innerHTML = rows.map(r => `<li class="${r[2] || ''}"><i class="fas ${r[0]}"></i><span>${r[1]}</span></li>`).join('');

        const quota = adjustQuota(rebuild);
        const label = rebuild ? (changed.split || changed.level || changed.focus ? 'Rebuild plan' : 'Refresh exercises') : 'Save weekly goal';
        const icon = rebuild ? 'fa-wand-magic-sparkles' : 'fa-check';
        $('.wk-sheet-foot', sheet).innerHTML = quota.html + '<span class="wk-spacer"></span>' +
            '<button type="button" class="wk-btn" data-action="sheet-close">Cancel</button>' +
            `<button type="button" class="wk-btn wk-btn--primary" data-action="rebuild" ${quota.can ? '' : 'disabled'}><i class="fas ${icon}"></i> ${label}</button>`;
    }
    function openAdjust() {
        const cur = (DATA.adjust || {}).cur || {};
        openSheet({
            xl: true, title: 'Adjust your plan', sub: 'Pick your days, split and level — the preview shows your new week',
            state: { type: 'adjust', split: cur.split || DATA.split, level: cur.level || DATA.level, days: cur.days || 3, focus: '' },
            body: document.getElementById('wkTplAdjust').content.cloneNode(true),
            foot: ' '
        });
        paintAdjust();
    }
    function rebuild() {
        const st = sheetState;
        if (!st || st.type !== 'adjust') return;
        const { A, cur, changed, rebuild: needsRebuild } = adjustPlan();
        const btn = $('.wk-sheet-foot [data-action="rebuild"]', sheet);
        const saveGoal = () => !changed.days ? Promise.resolve() :
            api('set_weekly_goal', { body: { days: st.days } }).then(d => { if (!d.success) throw new Error(d.message || 'Could not save your weekly goal.'); });

        if (!needsRebuild) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving…';
            saveGoal()
                .then(() => { closeSheet(); toast('success', 'Weekly goal set to ' + st.days + ' days'); reloadPage(); })
                .catch(err => {
                    paintAdjust();
                    if (err.message !== 'locked') swal({ icon: 'error', title: "Couldn't save", text: err.message || 'Please try again.' });
                });
            return;
        }

        const q = DATA.quota || {};
        const sp = (A.splits || {})[st.split] || { name: cur.splitName };
        const parts = [];
        if (changed.split) parts.push('the <b>' + esc(sp.name) + '</b> split');
        if (changed.level) parts.push('<b>' + cap(st.level) + '</b> level');
        if (changed.focus) parts.push('a <b>' + esc(st.focus) + '</b> Day 1');
        swal({
            title: changed.split || changed.level || changed.focus ? 'Rebuild your plan?' : 'Get fresh exercises?',
            html: '<p style="font-size:14px;color:var(--text-muted);margin:0;">All 7 days get new exercises' + (parts.length ? ' with ' + parts.join(', ') : '') + '.' +
                  (changed.days ? ' Your weekly goal becomes <b>' + st.days + ' days</b>.' : '') +
                  ' Your logged history and records stay.' +
                  (q.is_premium ? '' : '<br>This uses <b>1 of your ' + q.remaining + '</b> refresh' + (q.remaining === 1 ? '' : 'es') + ' this week.') + '</p>',
            icon: 'question', iconHtml: window.JC_CONFIRM_ICON, showCancelButton: true,
            confirmButtonText: changed.split || changed.level || changed.focus ? 'Rebuild plan' : 'Refresh exercises', cancelButtonText: 'Not now'
        }).then(r => {
            if (!r.isConfirmed) return;
            closeSheet();
            swal({ title: 'Building your plan…', allowOutsideClick: false, showConfirmButton: false, didOpen: () => Swal.showLoading() });
            saveGoal()
                .then(() => api('regenerate', { body: { cycle_id: DATA.cycleId, level: st.level, split_key: st.split, focus: st.focus || null } }))
                .then(d => {
                    if (d.success) {
                        swal({ icon: 'success', title: 'Your new plan is ready', timer: 1500, showConfirmButton: false }).then(reloadPage);
                    } else if (d.limit_hit) {
                        swal({ icon: 'info', iconHtml: window.JC_CONFIRM_ICON, title: 'No refreshes left', text: d.message, showCancelButton: true, confirmButtonText: 'See PT packages', cancelButtonText: 'Maybe later' })
                            .then(x => { if (x.isConfirmed) goPt(); else if (changed.days) reloadPage(); });
                    } else {
                        swal({ icon: 'error', title: "Couldn't rebuild", text: d.message || 'Please try again.' }).then(() => { if (changed.days) reloadPage(); });
                    }
                })
                .catch(err => { if (err.message !== 'locked') swal({ icon: 'error', title: "Couldn't rebuild", text: err.message && err.message !== 'Failed to fetch' ? err.message : 'Network error. Please try again.' }); });
        });
    }

    // ── One click handler for the whole page (and its sheet) ─────────────
    root.addEventListener('click', e => {
        const el = e.target.closest('[data-action]');
        if (!el || !root.contains(el) || el.disabled) return;
        const a = el.dataset.action;
        const day = el.dataset.day, idx = parseInt(el.dataset.idx || '0', 10);
        switch (a) {
            case 'select':       selectDay(day); break;
            case 'start':        startWorkout(day); break;
            case 'demo':         openDemo(day, idx); break;
            case 'demo-step':    stepDemo(parseInt(el.dataset.dir, 10)); break;
            case 'swap':         openSwap(day, idx); break;
            case 'alt': {
                pickRadio(el);
                if (sheetState) sheetState.pick = { id: +el.dataset.id, name: el.dataset.name };
                const go = sheet.querySelector('[data-action="swap-confirm"]');
                if (go) go.disabled = false;
                break;
            }
            case 'swap-confirm': confirmSwap(el); break;
            case 'adjust':       openAdjust(); break;
            case 'adj-days':     if (sheetState) { sheetState.days = +el.dataset.val; paintAdjust(); } break;
            case 'adj-split':    if (sheetState) { sheetState.split = el.dataset.key; paintAdjust(); } break;
            case 'adj-level':    if (sheetState) { sheetState.level = el.dataset.val; paintAdjust(); } break;
            case 'focus':
                $$('.wk-focus button', sheet).forEach(b => b.setAttribute('aria-pressed', b === el ? 'true' : 'false'));
                if (sheetState) { sheetState.focus = el.dataset.val; paintAdjust(); }
                break;
            case 'rebuild':      rebuild(); break;
            case 'map-mode':
                mapMode = el.dataset.mode;
                $$('[data-action="map-mode"]').forEach(b => b.setAttribute('aria-pressed', b === el ? 'true' : 'false'));
                paintMap();
                break;
            case 'sheet-close':  closeSheet(); break;
            case 'upgrade':      closeSheet(); goPt(); break;
            case 'renew':        closeSheet(); goPayments(true); break;
            case 'profile':      nav('profile.php', 'My Profile'); break;
            case 'sessions':     nav('my_schedule.php', 'My Schedule'); break;
        }
    });

    selectDay(root.dataset.selected, { initial: true });
})();
</script>
