<?php
// ============================================================================
// WORKOUT SESSION — the full-screen player My Workout opens (workout.php →
// openSession()). One exercise per screen: the photo/GIF on the left, shown
// whole whatever its shape, and a per-set tracker on the right.
// Flow: ready (warm-up) → exercises → cool-down → summary.
// Every ticked set is saved straight away (workout_api.php?action=
// log_completion), so leaving at any point loses nothing and reopening the day
// picks up where it stopped. Counting rules (kg × reps, reps only, seconds),
// targets and history come from workout_helpers.php.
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
jcGate('page', 'Workout session');
require_once __DIR__ . '/workout_helpers.php';

$is_ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
if (!$is_ajax) {
    header('HTTP/1.0 403 Forbidden');
    exit();
}

if (!function_exists('h')) {
    function h($str): string {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

$user_id = $session->getUserId();
$db = Database::getInstance();

$member = $db->query("SELECT member_id FROM members WHERE user_id = :user_id")
             ->bind(':user_id', $user_id)->single();
$member_id = (int)($member['member_id'] ?? 0);
$day_id    = (int)($_GET['day_id'] ?? 0);

$day = $db->query("SELECT wd.*, wp.difficulty_level,
                          (SELECT COUNT(*) FROM workout_days x WHERE x.program_id = wd.program_id) AS total_days
                   FROM workout_days wd
                   JOIN workout_programs wp ON wd.program_id = wp.program_id
                   WHERE wd.day_id = :day_id AND wp.member_id = :member_id AND wp.is_active = 1")
          ->bind(':day_id', $day_id)->bind(':member_id', $member_id)->single();

$exercises = $day ? $db->query("SELECT we.workout_exercise_id, we.exercise_id, we.sets, we.reps, we.rest_seconds,
                                       we.weight_recommended, e.exercise_name, e.instructions, e.tips,
                                       e.gif_url, e.image_url, e.video_url, e.movement_type,
                                       ec.category_name, eq.equipment_name
                                FROM workout_exercises we
                                JOIN exercises e ON we.exercise_id = e.exercise_id
                                LEFT JOIN exercise_categories ec ON e.category_id = ec.category_id
                                LEFT JOIN equipment_types eq ON e.equipment_id = eq.equipment_id
                                WHERE we.day_id = :day_id
                                ORDER BY we.order_number, we.workout_exercise_id")
                           ->bind(':day_id', $day_id)->resultSet() : [];

if (!$day || !$exercises) {
    echo '<div style="display:grid;place-items:center;height:100vh;text-align:center;color:var(--text-muted);padding:24px;">
            <div><p style="font-size:15px;font-weight:700;color:var(--text);margin:0 0 6px;">This workout isn\'t in your plan any more.</p>
            <p style="font-size:13px;margin:0 0 16px;">Your plan may have been rebuilt in another tab.</p>
            <button type="button" onclick="window.closeWorkoutSession && window.closeWorkoutSession()"
                    style="height:40px;padding:0 20px;border-radius:30px;border:none;background:var(--red);color:#fff;font-weight:700;cursor:pointer;">Back to My Workout</button></div>
          </div>';
    exit();
}

$today = $db->query("SELECT CURDATE() AS d")->single()['d'];
$level = in_array($day['difficulty_level'], ['beginner', 'intermediate', 'advanced'], true) ? $day['difficulty_level'] : 'beginner';
$focus = $day['focus_area'] ?: $day['day_name'];

// "Last time" and the best to beat come from earlier days; what's already
// logged today is loaded back into the set rows instead.
$hist  = wk_exercise_history($db, $member_id, $exercises, $today);
$feel  = wk_exercise_feel($db, $member_id, array_column($exercises, 'exercise_id'));
$modes = [];
foreach ($exercises as $e) $modes[(int)$e['workout_exercise_id']] = wk_track_mode($e);
$saved = wk_today_logs($db, $member_id, $modes);

$items = []; $equip = []; $total_sets = 0;
foreach ($exercises as $e) {
    $weid  = (int)$e['workout_exercise_id'];
    $eid   = (int)$e['exercise_id'];
    $mode  = $modes[$weid];
    $tgt   = wk_target($e, $level);
    $h     = $hist[$eid] ?? null;
    $grp   = wk_muscle_group($e['category_name'], $e['exercise_name']);
    $eq    = wk_equipment($e);
    $hint  = wk_load_hint($e, $h, $feel[$eid] ?? null, $level);
    $media = $e['gif_url'] ?: ($e['image_url'] ?: '');
    $sets  = max(1, min(10, (int)$e['sets']));
    if ($eq && $eq !== 'Bodyweight') $equip[$eq] = true;
    $total_sets += $sets;
    $items[] = [
        'weid'    => $weid,
        'name'    => $e['exercise_name'],
        'group'   => $grp,
        'color'   => wk_group_color($grp),
        'equip'   => $eq,
        'mode'    => $mode,
        'sets'    => $sets,
        'lo'      => $tgt['lo'],
        'hi'      => $tgt['hi'],
        'target'  => $tgt['text'],
        'rest'    => max(0, (int)$e['rest_seconds']),
        'media'   => $media,
        'mediaLg' => wk_media_url($media),
        'gif'     => !empty($e['gif_url']),
        'how'     => trim((string)$e['instructions']),
        'tips'    => trim((string)$e['tips']),
        'video'   => (string)$e['video_url'],
        'last'    => ($h && $h['last_date'])
            ? ['date' => date('M j', strtotime($h['last_date'])), 'label' => $h['last_label'], 'sets' => $h['last_sets']]
            : null,
        'best'    => ($h && $h['pr'] > 0) ? wk_fmt_metric($h['pr'], $mode) : null,
        'tip'     => $hint['tip'],
        'start'   => in_array($hint['kind'], ['est', 'rec'], true) ? $hint['label'] . ': ' . $hint['value'] : null,
        'saved'   => $saved[$weid] ?? null,
    ];
}

$ws_data = [
    'memberId'  => $member_id,
    'dayId'     => $day_id,
    'today'     => $today,
    'title'     => $focus,
    'dayNo'     => (int)$day['day_number'],
    'totalDays' => (int)$day['total_days'],
    'estMin'    => wk_est_minutes($exercises),
    'totalSets' => $total_sets,
    'equip'     => array_keys($equip),
    'warmup'    => wk_warmup(),
    'cooldown'  => wk_cooldown(),
    'ex'        => $items,
];
?>
<style>
/* ============================================
   WORKOUT SESSION — split focus player.
   Colours come from the portal's own tokens, so
   it follows the light / dark theme.
   ============================================ */
.ws {
    --ws-green: #15803d;  --ws-green-soft: rgba(34,197,94,.13);  --ws-green-line: rgba(34,197,94,.45);
    --ws-amber: #b45309;  --ws-amber-soft: rgba(245,158,11,.15);
    --ws-gold: #a16207;   --ws-gold-soft: rgba(234,179,8,.16);
    --ws-shadow: 0 1px 2px rgba(16,24,40,.04), 0 8px 24px -16px rgba(16,24,40,.25);
    position: fixed; inset: 0; z-index: 1000;
    display: flex; flex-direction: column;
    background: var(--bg); color: var(--text);
}
[data-theme="dark"] .ws {
    --ws-green: #4ade80;  --ws-green-soft: rgba(74,222,128,.13);  --ws-green-line: rgba(74,222,128,.4);
    --ws-amber: #fbbf24;  --ws-amber-soft: rgba(251,191,36,.13);
    --ws-gold: #facc15;   --ws-gold-soft: rgba(250,204,21,.13);
    --ws-shadow: none;
}
.ws [hidden] { display: none !important; }
.ws h2, .ws h3, .ws h4, .ws p, .ws ol, .ws ul { margin: 0; padding: 0; }
.ws ol, .ws ul { list-style: none; }
.ws button { font-family: inherit; }
.ws :focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }

/* ---------- Top bar ---------- */
.ws-top {
    flex-shrink: 0; display: flex; align-items: center; gap: 12px;
    padding: 10px 18px; background: var(--surface); border-bottom: 1px solid var(--border);
}
.ws-x, .ws-topbtn {
    flex-shrink: 0; height: 38px; min-width: 38px; padding: 0 12px; border-radius: 12px;
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text-muted);
    font-size: 13px; font-weight: 700; cursor: pointer; transition: background .15s, color .15s, border-color .15s;
}
.ws-x { padding: 0; }
.ws-x:hover, .ws-topbtn:hover { color: var(--red); border-color: var(--red-mid); background: var(--red-soft); }
.ws-top-t { flex: 1; min-width: 0; }
.ws-top-t b { display: block; font-size: 15px; font-weight: 800; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-top-t span { display: block; font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-clock, .ws-count {
    flex-shrink: 0; height: 38px; padding: 0 13px; border-radius: 12px; display: inline-flex; align-items: center; gap: 8px;
    background: var(--surface-2); font-size: 13.5px; font-weight: 800; font-variant-numeric: tabular-nums; color: var(--text);
}
.ws-clock i { color: var(--red); font-size: 12px; }
.ws-clock.is-idle { color: var(--text-muted); }
.ws-clock.is-idle i { color: var(--text-light); }

/* One segment per exercise */
.ws-segs { flex-shrink: 0; display: flex; gap: 5px; padding: 0 18px 10px; background: var(--surface); border-bottom: 1px solid var(--border); margin-top: -1px; }
.ws-seg { flex: 1; height: 14px; padding: 5px 0; border: none; background: none; cursor: pointer; }
.ws-seg i { display: block; height: 4px; border-radius: 4px; background: var(--border); transition: background .2s, height .15s; }
.ws-seg.is-partial i { background: linear-gradient(90deg, var(--ws-green) 50%, var(--border) 50%); }
.ws-seg.is-done i { background: var(--ws-green); }
.ws-seg.is-cur i { background: var(--red); }
.ws-seg.is-cur.is-done i { background: var(--ws-green); box-shadow: 0 0 0 2px var(--red-mid); }
.ws-seg.is-skip i { background: repeating-linear-gradient(90deg, var(--text-light) 0 4px, transparent 4px 8px); }
.ws-seg:hover i { height: 6px; margin-top: -1px; }

/* ---------- Body ---------- */
.ws-main { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; padding: 22px 24px 28px; }
.ws-wrap { max-width: 1240px; margin: 0 auto; }
.ws-card { background: var(--surface); border: 1px solid var(--border); border-radius: 22px; box-shadow: var(--ws-shadow); }
.ws-eyebrow { font-size: 11.5px; font-weight: 800; letter-spacing: .09em; text-transform: uppercase; color: var(--red); }
.ws-h1 { font-size: 28px; font-weight: 800; letter-spacing: -.5px; line-height: 1.15; color: var(--text); }
.ws-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.ws-tag {
    display: inline-flex; align-items: center; gap: 6px; height: 24px; padding: 0 10px; border-radius: 20px;
    background: var(--surface-2); color: var(--text-muted); font-size: 11.5px; font-weight: 600; white-space: nowrap;
}
.ws-tag i.dot { width: 7px; height: 7px; border-radius: 50%; display: inline-block; }
.ws-tag--gold { background: var(--ws-gold-soft); color: var(--ws-gold); }

/* ---------- Exercise stage ---------- */
.ws-stage { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.04fr); gap: 26px; align-items: start; }
.ws-left { display: flex; flex-direction: column; gap: 16px; min-width: 0; position: sticky; top: 0; }

/* The photo/GIF, shown whole over a blurred copy of itself: portrait, square
   and landscape media all fill the box without being cropped or stretched. */
.ws-media {
    position: relative; display: block; width: 100%; padding: 0; border: none; cursor: zoom-in; overflow: hidden;
    border-radius: 22px; background: #15171b; aspect-ratio: 4 / 3; max-height: min(56vh, 540px);
}
.ws-media[data-orient="portrait"] { aspect-ratio: 5 / 6; }
.ws-media[data-orient="square"] { aspect-ratio: 6 / 5; }
.ws-media-bg { position: absolute; inset: -30px; background-position: center; background-size: cover; filter: blur(26px) brightness(.62) saturate(1.15); }
.ws-media img { position: relative; z-index: 1; width: 100%; height: 100%; object-fit: contain; display: block; }
.ws-media-ph { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; color: rgba(255,255,255,.55); font-size: 34px; }
.ws-media-ph span { font-size: 12px; font-weight: 700; }
.ws-media-badge, .ws-media-zoom {
    position: absolute; z-index: 2; bottom: 12px; display: inline-flex; align-items: center; gap: 6px; height: 28px; padding: 0 11px;
    border-radius: 20px; background: rgba(17,24,39,.66); color: #fff; font-size: 11.5px; font-weight: 700;
    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
}
.ws-media-badge { left: 12px; }
.ws-media-zoom { right: 12px; padding: 0; width: 28px; justify-content: center; }
.ws-how { padding: 16px 18px; display: flex; flex-direction: column; gap: 10px; }
.ws-how h4 { font-size: 11px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-light); }
.ws-how p { font-size: 13.5px; line-height: 1.6; color: var(--text); }
.ws-howtip { display: flex; gap: 10px; padding: 10px 12px; border-radius: 12px; background: var(--ws-amber-soft); font-size: 13px; line-height: 1.5; }
.ws-howtip i { color: var(--ws-amber); margin-top: 3px; }
.ws-video { align-self: flex-start; display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; font-weight: 700; color: var(--red); text-decoration: none; }

.ws-track { padding: 22px; display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.ws-track-head { display: flex; flex-direction: column; gap: 8px; }
.ws-name { font-size: 26px; font-weight: 800; letter-spacing: -.5px; line-height: 1.15; }
.ws-facts { display: grid; grid-template-columns: repeat(3, minmax(0, .7fr)) minmax(0, 1.5fr); gap: 8px; }
.ws-fact { padding: 9px 12px; border-radius: 13px; background: var(--surface-2); min-width: 0; }
.ws-fact b { display: block; font-size: 16px; font-weight: 800; line-height: 1.15; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-fact span { display: block; margin-top: 2px; font-size: 10.5px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-fact--last { background: var(--ws-green-soft); }
.ws-fact--last b { color: var(--ws-green); font-size: 14.5px; }
.ws-fact--none { background: transparent; border: 1px dashed var(--border); }
.ws-coach { display: inline-flex; align-items: center; gap: 8px; align-self: flex-start; padding: 6px 12px; border-radius: 20px; font-size: 12.5px; font-weight: 700; }
.ws-coach--up { background: var(--ws-green-soft); color: var(--ws-green); }
.ws-coach--hold { background: var(--ws-amber-soft); color: var(--ws-amber); }
.ws-pr {
    display: flex; align-items: center; gap: 12px; padding: 11px 14px; border-radius: 14px;
    background: var(--ws-gold-soft); color: var(--ws-gold); font-size: 13.5px; font-weight: 700; animation: wsPop .35s ease;
}
.ws-pr i { font-size: 16px; }
.ws-pr b { color: var(--text); font-weight: 800; }
@keyframes wsPop { from { transform: scale(.96); opacity: 0; } to { transform: none; opacity: 1; } }

/* Set rows */
.ws-sets { display: flex; flex-direction: column; gap: 8px; }
.ws-sets-head, .ws-set { display: grid; grid-template-columns: 34px minmax(0, 1fr) minmax(0, 1fr) 50px; gap: 10px; align-items: center; }
.ws-sets.is-single .ws-sets-head, .ws-sets.is-single .ws-set { grid-template-columns: 34px minmax(0, 1fr) 50px; }
.ws-sets-head { padding: 0 10px; font-size: 10.5px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-light); }
.ws-sets-head span:nth-child(n+2) { text-align: center; }
.ws-set { padding: 8px 10px; border-radius: 16px; border: 1.5px solid var(--border); background: var(--surface); transition: border-color .15s, background .15s; }
.ws-set.is-next { border-color: var(--red); box-shadow: 0 0 0 3px var(--red-soft); }
.ws-set.is-done { border-color: var(--ws-green-line); background: var(--ws-green-soft); }
.ws-set-n { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; background: var(--surface-2); font-size: 13px; font-weight: 800; color: var(--text-muted); }
.ws-set.is-next .ws-set-n { background: var(--red); color: #fff; }
.ws-set.is-done .ws-set-n { background: var(--ws-green); color: #fff; }
[data-theme="dark"] .ws-set.is-done .ws-set-n { color: #0b2913; }
.ws-step { display: flex; align-items: center; height: 42px; border-radius: 12px; background: var(--surface-2); min-width: 0; }
.ws-set.is-done .ws-step { background: transparent; }
.ws-step button { flex-shrink: 0; width: 36px; height: 42px; border: none; background: none; color: var(--text-muted); font-size: 12px; cursor: pointer; border-radius: 12px; }
.ws-step button:hover { color: var(--red); }
.ws-step label { flex: 1; min-width: 0; display: flex; align-items: baseline; justify-content: center; gap: 5px; cursor: text; }
/* Sized to its digits (field-sizing), so "8 reps" reads as one unit */
.ws-in {
    field-sizing: content; min-width: 1.6ch; max-width: 6ch; border: none; background: transparent; color: var(--text); text-align: center; padding: 0;
    font-family: inherit; font-size: 18px; font-weight: 800; font-variant-numeric: tabular-nums; outline: none;
}
.ws-in:focus { box-shadow: 0 2px 0 var(--red); }
.ws-sets.is-single .ws-step { width: 100%; max-width: 280px; justify-self: center; }
.ws-in::placeholder { color: var(--text-light); font-weight: 600; }
.ws-step small { font-size: 11px; font-weight: 700; color: var(--text-muted); }
.ws-tick {
    width: 46px; height: 42px; border-radius: 12px; border: 1.5px solid var(--border); background: var(--surface); color: var(--text-light);
    font-size: 15px; cursor: pointer; justify-self: end; transition: background .15s, color .15s, border-color .15s, transform .1s;
}
.ws-tick:hover { border-color: var(--ws-green); color: var(--ws-green); }
.ws-tick:active { transform: scale(.94); }
.ws-set.is-done .ws-tick { background: var(--ws-green); border-color: var(--ws-green); color: #fff; }
[data-theme="dark"] .ws-set.is-done .ws-tick { color: #0b2913; }
.ws-hold { display: flex; align-items: center; justify-content: center; gap: 10px; height: 42px; border-radius: 12px; background: var(--surface-2); font-size: 18px; font-weight: 800; font-variant-numeric: tabular-nums; }
.ws-hold small { font-size: 11px; font-weight: 700; color: var(--text-muted); }
.ws-set.is-holding { border-color: var(--red); background: var(--red-soft); }
.ws-set.is-holding .ws-hold { background: transparent; color: var(--red); }
.ws-sets-foot { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; padding: 2px 4px 0; }
.ws-link { border: none; background: none; padding: 4px 0; font-size: 12.5px; font-weight: 700; color: var(--text-muted); cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
.ws-link:hover { color: var(--red); }
.ws-link--push { margin-left: auto; }

.ws-feel { display: flex; flex-direction: column; gap: 9px; padding: 14px; border-radius: 16px; background: var(--surface-2); }
.ws-feel b { font-size: 13px; font-weight: 800; }
.ws-feel-row { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
.ws-feel button {
    display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 10px 4px; border-radius: 12px;
    border: 1.5px solid var(--border); background: var(--surface); color: var(--text); font-size: 12px; font-weight: 700; cursor: pointer;
}
.ws-feel button i { font-size: 15px; color: var(--text-muted); }
.ws-feel button[aria-pressed="true"] { border-color: var(--red); background: var(--red-soft); }
.ws-feel button[aria-pressed="true"] i { color: var(--red); }
.ws-savestate { min-height: 18px; font-size: 12px; font-weight: 600; color: var(--text-muted); display: flex; align-items: center; gap: 7px; }
.ws-savestate.is-saved { color: var(--ws-green); }
.ws-savestate.is-failed { color: var(--ws-amber); }
.ws-savestate button { border: 1.5px solid var(--red); background: var(--red-soft); color: var(--red); border-radius: 20px; padding: 3px 11px; font-size: 11.5px; font-weight: 700; cursor: pointer; }

/* ---------- Footer ---------- */
.ws-foot {
    flex-shrink: 0; display: flex; flex-direction: column; align-items: center; gap: 10px;
    padding: 12px 24px calc(12px + env(safe-area-inset-bottom, 0px)); background: var(--surface); border-top: 1px solid var(--border);
}
.ws-foot-in { width: 100%; max-width: 620px; display: flex; align-items: center; gap: 10px; }
/* While exercising the footer lines up with the stage: Prev / Next under the
   media, the main button under the tracker. */
.ws-foot-in.is-work { max-width: 1240px; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.04fr); gap: 26px; }
.ws-foot-nav { display: flex; justify-content: space-between; gap: 10px; }
.ws-foot-in:empty { display: none; }
.ws-nav {
    flex-shrink: 0; height: 50px; padding: 0 18px; border-radius: 16px; border: 1px solid var(--border); background: var(--surface);
    color: var(--text); font-size: 13.5px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 8px;
}
.ws-nav:hover:not(:disabled) { border-color: var(--red-mid); color: var(--red); background: var(--red-soft); }
.ws-nav:disabled { opacity: .4; cursor: not-allowed; }
.ws-nav--next { min-width: 0; max-width: 70%; }
.ws-nav--next span { min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 600; color: var(--text-muted); }
.ws-nav--next span b { font-weight: 800; color: var(--text); }
.ws-go {
    flex: 1; height: 52px; border-radius: 16px; border: none; background: var(--red); color: #fff; cursor: pointer;
    font-size: 15.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; gap: 10px;
    box-shadow: 0 10px 22px -12px rgba(220,53,69,.9); transition: background .15s, transform .1s;
}
.ws-go:hover { background: var(--red-dark); }
.ws-go:active { transform: scale(.99); }
.ws-go:disabled { opacity: .6; cursor: wait; }
.ws-go--ghost { background: var(--surface); color: var(--text); border: 1px solid var(--border); box-shadow: none; }
.ws-go--ghost:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }
.ws-go--stop { background: var(--text); color: var(--surface); box-shadow: none; }
.ws-go--stop:hover { background: var(--text); opacity: .9; }

/* ---------- Rest timer: a bar on top of the footer, so it never covers the sets ---------- */
.ws-rest {
    position: relative; width: 100%; max-width: 1240px; overflow: hidden;
    display: flex; align-items: center; gap: 10px; padding: 9px 12px 12px 18px; border-radius: 16px;
    background: var(--text); color: var(--surface); animation: wsRise .22s ease;
}
@keyframes wsRise { from { transform: translateY(10px); opacity: 0; } to { transform: none; opacity: 1; } }
.ws-rest-t { flex: 1; min-width: 0; }
.ws-rest-t b { display: block; font-size: 22px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
.ws-rest-t span { display: block; font-size: 12px; opacity: .75; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-rest button {
    flex-shrink: 0; height: 36px; padding: 0 12px; border-radius: 11px; border: 1px solid rgba(128,128,128,.4); background: transparent;
    color: inherit; font-size: 12.5px; font-weight: 800; cursor: pointer;
}
.ws-rest button:hover { background: rgba(128,128,128,.25); }
.ws-rest-bar { position: absolute; left: 0; bottom: 0; height: 4px; background: var(--red); border-radius: 0 4px 4px 0; transition: width .25s linear; }
.ws-rest.is-go { background: var(--ws-green); color: #fff; }
[data-theme="dark"] .ws-rest.is-go { color: #0b2913; }
.ws-rest.is-go .ws-rest-bar { background: rgba(255,255,255,.6); }

/* ---------- Ready / cool-down / summary ---------- */
.ws-two { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); gap: 22px; align-items: start; max-width: 1080px; margin: 0 auto; }
.ws-pad { padding: 24px; display: flex; flex-direction: column; gap: 16px; }
.ws-plan { display: flex; flex-direction: column; gap: 8px; }
.ws-plan li { display: grid; grid-template-columns: 26px 48px minmax(0, 1fr) auto; gap: 12px; align-items: center; padding: 8px 10px; border-radius: 14px; background: var(--surface-2); }
.ws-plan .ws-plan-n { font-size: 12px; font-weight: 800; color: var(--text-muted); text-align: center; }
.ws-plan .ws-plan-img { position: relative; width: 48px; height: 48px; border-radius: 11px; overflow: hidden; background: var(--border); display: grid; place-items: center; color: var(--text-light); font-size: 15px; }
.ws-plan-img img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.ws-plan-t b { display: block; font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-plan-t span { display: block; font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-plan em { font-style: normal; font-size: 12px; font-weight: 700; color: var(--text-muted); white-space: nowrap; }
.ws-plan li.is-done em { color: var(--ws-green); }
.ws-check-head { display: flex; align-items: center; gap: 12px; }
.ws-ico { width: 44px; height: 44px; border-radius: 13px; flex-shrink: 0; display: grid; place-items: center; font-size: 17px; }
.ws-ico--warm { background: var(--ws-amber-soft); color: var(--ws-amber); }
.ws-ico--cool { background: var(--surface-2); color: var(--text-muted); }
.ws-check-head div b { display: block; font-size: 16px; font-weight: 800; }
.ws-check-head div span { display: block; font-size: 12.5px; color: var(--text-muted); }
.ws-checks { display: flex; flex-direction: column; gap: 8px; }
.ws-checks button {
    display: flex; align-items: center; gap: 12px; width: 100%; padding: 12px 14px; border-radius: 14px; text-align: left;
    border: 1.5px solid var(--border); background: var(--surface); color: var(--text); font-size: 14px; font-weight: 700; cursor: pointer;
}
.ws-checks button span { margin-left: auto; font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
.ws-checks button i { width: 22px; height: 22px; border-radius: 50%; border: 1.5px solid var(--border); display: grid; place-items: center; font-size: 10px; color: transparent; flex-shrink: 0; }
.ws-checks button[aria-pressed="true"] { border-color: var(--ws-green-line); background: var(--ws-green-soft); }
.ws-checks button[aria-pressed="true"] i { background: var(--ws-green); border-color: var(--ws-green); color: #fff; }
.ws-hint { font-size: 12.5px; line-height: 1.55; color: var(--text-muted); }

.ws-done { max-width: 980px; margin: 0 auto; display: flex; flex-direction: column; gap: 18px; }
.ws-done-hero {
    position: relative; overflow: hidden; text-align: center; padding: 30px 24px 26px; border-radius: 24px; color: #fff;
    background: radial-gradient(circle at 100% 0%, rgba(255,255,255,.18) 0, transparent 42%), linear-gradient(125deg, #ea4a58 0%, #dc3545 42%, #a51d2d 100%);
    box-shadow: 0 16px 34px -18px rgba(220,53,69,.65);
}
.ws-done-ico { width: 60px; height: 60px; margin: 0 auto 12px; border-radius: 50%; display: grid; place-items: center; background: #fff; color: var(--red); font-size: 24px; animation: wsPop .4s ease; }
.ws-done-hero .ws-eyebrow { color: rgba(255,255,255,.85); }
.ws-done-hero h2 { font-size: 30px; font-weight: 800; letter-spacing: -.6px; margin: 4px 0 6px; color: #fff; }
.ws-done-hero p { font-size: 14px; opacity: .92; }
.ws-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.ws-stat { padding: 16px; text-align: center; }
.ws-stat b { display: block; font-size: 26px; font-weight: 800; letter-spacing: -.5px; font-variant-numeric: tabular-nums; }
.ws-stat b small { font-size: 13px; font-weight: 700; color: var(--text-muted); margin-left: 3px; }
.ws-stat span { display: block; margin-top: 2px; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); }
.ws-done-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; align-items: start; }
.ws-sec { padding: 18px 20px; display: flex; flex-direction: column; gap: 12px; }
.ws-sec h3 { font-size: 11.5px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--text-light); display: flex; align-items: center; gap: 8px; }
.ws-sec h3 i { color: var(--red); }
.ws-prs li { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border-radius: 13px; background: var(--ws-gold-soft); }
.ws-prs li + li { margin-top: 8px; }
.ws-prs li > i { color: var(--ws-gold); font-size: 15px; }
.ws-prs b { flex: 1; min-width: 0; font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-prs span { font-size: 14px; font-weight: 800; white-space: nowrap; }
.ws-prs em { font-style: normal; font-size: 12px; font-weight: 700; color: var(--ws-green); white-space: nowrap; }
.ws-week { display: flex; align-items: center; gap: 16px; }
.ws-ring { position: relative; width: 78px; height: 78px; flex-shrink: 0; }
.ws-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); display: block; }
.ws-ring circle { fill: none; stroke-width: 9; }
.ws-ring .trk { stroke: var(--surface-2); }
.ws-ring .val { stroke: var(--red); stroke-linecap: round; }
.ws-ring-c { position: absolute; inset: 0; display: grid; place-items: center; font-size: 18px; font-weight: 800; }
.ws-ring-c small { font-size: 12px; font-weight: 600; color: var(--text-muted); }
.ws-week b { display: block; font-size: 15px; font-weight: 800; margin-bottom: 3px; }
.ws-week span { display: block; font-size: 12.5px; color: var(--text-muted); line-height: 1.5; }
.ws-log li { display: flex; justify-content: space-between; gap: 14px; padding: 9px 0; border-top: 1px solid var(--border); font-size: 13px; }
.ws-log li:first-child { border-top: none; padding-top: 0; }
.ws-log b { font-weight: 700; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ws-log span { color: var(--text-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }

/* ---------- Exercise list drawer ---------- */
.ws-layer { position: absolute; inset: 0; z-index: 10; }
.ws-layer-bd { position: absolute; inset: 0; background: rgba(15,23,42,.5); -webkit-backdrop-filter: blur(3px); backdrop-filter: blur(3px); }
.ws-queue {
    position: absolute; top: 0; right: 0; bottom: 0; width: min(400px, 100%); display: flex; flex-direction: column;
    background: var(--surface); box-shadow: -20px 0 50px -20px rgba(0,0,0,.45); animation: wsSlide .22s ease;
}
@keyframes wsSlide { from { transform: translateX(30px); opacity: 0; } to { transform: none; opacity: 1; } }
.ws-queue-head { display: flex; align-items: center; gap: 12px; padding: 16px 18px; border-bottom: 1px solid var(--border); }
.ws-queue-head b { flex: 1; font-size: 16px; font-weight: 800; }
.ws-queue-body { flex: 1; overflow-y: auto; padding: 12px; display: flex; flex-direction: column; gap: 6px; }
.ws-q {
    display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; gap: 12px; align-items: center; width: 100%; text-align: left;
    padding: 10px 12px; border-radius: 14px; border: 1.5px solid transparent; background: none; color: var(--text); cursor: pointer;
}
.ws-q:hover { background: var(--surface-2); }
.ws-q.is-cur { border-color: var(--red); background: var(--red-soft); }
.ws-q .ws-q-ico { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; background: var(--surface-2); font-size: 12px; font-weight: 800; color: var(--text-muted); }
.ws-q.is-done .ws-q-ico { background: var(--ws-green); color: #fff; }
[data-theme="dark"] .ws-q.is-done .ws-q-ico { color: #0b2913; }
.ws-q.is-partial .ws-q-ico { background: var(--ws-amber-soft); color: var(--ws-amber); }
.ws-q-t b { display: block; font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-q-t span { display: block; font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ws-q em { font-style: normal; font-size: 11.5px; font-weight: 700; color: var(--text-muted); white-space: nowrap; }
.ws-q .fa-trophy { color: var(--ws-gold); }
.ws-queue-foot { padding: 14px 16px calc(14px + env(safe-area-inset-bottom, 0px)); border-top: 1px solid var(--border); }

/* Enlarged media */
.ws-zoom { position: absolute; inset: 0; z-index: 12; display: grid; place-items: center; padding: 24px; background: rgba(8,10,14,.9); cursor: zoom-out; }
.ws-zoom img { max-width: 100%; max-height: 100%; object-fit: contain; border-radius: 14px; }
.ws-zoom button { position: absolute; top: 16px; right: 16px; width: 40px; height: 40px; border-radius: 50%; border: none; background: rgba(255,255,255,.16); color: #fff; font-size: 15px; cursor: pointer; }

/* ---------- Phones ---------- */
@media (max-width: 900px) {
    .ws-main { padding: 14px 14px 22px; }
    .ws-stage { grid-template-columns: 1fr; gap: 14px; }
    .ws-left { display: contents; }
    .ws-media { order: 1; aspect-ratio: auto !important; height: clamp(190px, 34vh, 320px); max-height: none; border-radius: 18px; }
    .ws-track { order: 2; padding: 16px; border-radius: 18px; }
    .ws-how { order: 3; border-radius: 18px; }
    .ws-name { font-size: 22px; }
    .ws-two, .ws-done-grid { grid-template-columns: 1fr; }
    .ws-pad { padding: 18px; }
    .ws-h1 { font-size: 24px; }
    .ws-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .ws-top { padding: 8px 12px; gap: 8px; }
    .ws-segs { padding: 0 12px 8px; }
    .ws-topbtn span, .ws-count { display: none; }
    .ws-foot { padding-left: 12px; padding-right: 12px; }
    .ws-foot-in.is-work { display: flex; gap: 10px; }
    .ws-foot-nav { display: contents; }
    .ws-foot-nav .ws-nav:first-child { order: 1; }
    .ws-foot-in.is-work .ws-go { order: 2; }
    .ws-foot-nav .ws-nav:last-child { order: 3; }
    .ws-nav { padding: 0; width: 50px; justify-content: center; }
    .ws-nav span { display: none; }
    .ws-rest { padding-left: 14px; gap: 6px; }
    .ws-rest button { padding: 0 9px; }
}
@media (max-width: 420px) {
    .ws-facts { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .ws-fact--last, .ws-fact--none { grid-column: 1 / -1; }
    .ws-sets-head, .ws-set { grid-template-columns: 28px minmax(0, 1fr) minmax(0, 1fr) 42px; gap: 6px; }
    .ws-set { padding: 7px 8px; }
    .ws-set-n { width: 26px; height: 26px; font-size: 12px; }
    .ws-step button { width: 26px; }
    /* Two steppers side by side: the column headers carry the units */
    .ws-sets:not(.is-single) .ws-step small { display: none; }
    .ws-tick { width: 42px; }
    .ws-feel-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (prefers-reduced-motion: reduce) {
    .ws *, .ws *::before { transition: none !important; animation: none !important; }
}
</style>

<div class="ws" id="wsRoot" role="dialog" aria-modal="true" aria-label="Workout session: <?= h($focus) ?>">
    <header class="ws-top">
        <button type="button" class="ws-x" data-ws="close" aria-label="Leave workout"><i class="fas fa-xmark"></i></button>
        <div class="ws-top-t">
            <b><?= h($focus) ?></b>
            <span id="wsSub">Day <?= (int)$day['day_number'] ?> of <?= (int)$day['total_days'] ?> · <?= count($items) ?> exercises</span>
        </div>
        <div class="ws-clock is-idle" id="wsClock" title="Time in this workout"><i class="fas fa-stopwatch"></i><span>00:00</span></div>
        <div class="ws-count" id="wsCount"></div>
        <button type="button" class="ws-topbtn" data-ws="queue" aria-label="Show all exercises"><i class="fas fa-list-ul"></i><span>List</span></button>
    </header>
    <nav class="ws-segs" id="wsSegs" aria-label="Exercises"></nav>

    <main class="ws-main" id="wsMain"></main>

    <footer class="ws-foot">
        <div class="ws-rest" id="wsRest" hidden role="timer" aria-live="off">
            <div class="ws-rest-t"><b id="wsRestTime">0:00</b><span id="wsRestLabel"></span></div>
            <button type="button" data-ws="rest-sub" aria-label="15 seconds less">−15s</button>
            <button type="button" data-ws="rest-add" aria-label="15 seconds more">+15s</button>
            <button type="button" data-ws="sound" id="wsSound" aria-label="Sound on or off"><i class="fas fa-volume-high"></i></button>
            <button type="button" data-ws="rest-skip">Skip</button>
            <i class="ws-rest-bar" id="wsRestBar"></i>
        </div>
        <div class="ws-foot-in" id="wsFoot"></div>
    </footer>

    <div class="ws-layer" id="wsQueue" hidden>
        <div class="ws-layer-bd" data-ws="queue-close"></div>
        <aside class="ws-queue" aria-label="All exercises">
            <div class="ws-queue-head"><b>This workout</b><button type="button" class="ws-x" data-ws="queue-close" aria-label="Close list"><i class="fas fa-xmark"></i></button></div>
            <div class="ws-queue-body" id="wsQueueBody"></div>
            <div class="ws-queue-foot"><button type="button" class="ws-go ws-go--ghost" data-ws="finish" style="width:100%;height:46px;font-size:14px;"><i class="fas fa-flag-checkered"></i> Finish workout</button></div>
        </aside>
    </div>

    <div class="ws-zoom" id="wsZoom" hidden data-ws="zoom-close">
        <button type="button" data-ws="zoom-close" aria-label="Close"><i class="fas fa-xmark"></i></button>
        <img alt="">
    </div>

    <div id="wsData" hidden data-json="<?= h(json_encode($ws_data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"></div>
</div>

<script>
// Wrapped in an IIFE: the host page re-runs this script every time a session
// opens. One delegated click handler; window.wsSession is the only export
// (the host calls it for the browser Back button and when it closes the overlay).
(function () {
    'use strict';
    const root = document.getElementById('wsRoot');
    if (!root) return;
    if (window.wsSession && window.wsSession.destroy) window.wsSession.destroy(); // a previous session's timers

    let D = {};
    try { D = JSON.parse(document.getElementById('wsData').dataset.json || '{}'); } catch (e) {}
    const EX = D.ex || [], N = EX.length;
    const $  = (s, el) => (el || root).querySelector(s);
    const $$ = (s, el) => Array.from((el || root).querySelectorAll(s));
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const pad = n => String(n).padStart(2, '0');
    const clock = ms => {
        const s = Math.max(0, Math.floor(ms / 1000));
        return (s >= 3600 ? Math.floor(s / 3600) + ':' + pad(Math.floor(s % 3600 / 60)) : pad(Math.floor(s / 60))) + ':' + pad(s % 60);
    };
    const mmss = s => Math.floor(Math.max(0, s) / 60) + ':' + pad(Math.max(0, s) % 60);
    const num = v => (+v || 0).toFixed(2).replace(/\.?0+$/, '');
    const swal = o => Swal.fire(Object.assign({ confirmButtonColor: '#dc3545', background: 'var(--surface)', color: 'var(--text)' }, o));
    const UNIT = { load: 'reps', reps: 'reps', time: 'sec' };

    const main = $('#wsMain'), foot = $('#wsFoot');

    // ── State ────────────────────────────────────────────────────────────
    // What's saved today comes from the server; the browser only remembers
    // the clock and anything typed but not ticked yet, so a refresh or a
    // closed tab brings the session back as it was.
    const KEY = 'jcf-ws:' + D.memberId + ':' + D.dayId + ':' + D.today;
    let draft = null;
    try {
        draft = JSON.parse(localStorage.getItem(KEY) || 'null');
        Object.keys(localStorage).forEach(k => { if (k.indexOf('jcf-ws:') === 0 && k !== KEY) localStorage.removeItem(k); });
    } catch (e) {}

    function defaultRow(ex, i) {
        const prev = ex.last && ex.last.sets && ex.last.sets.length ? ex.last.sets[Math.min(i, ex.last.sets.length - 1)] : null;
        if (ex.mode === 'time') return { r: 0, w: 0, t: (prev && prev.t) || ex.lo || 30, done: false };
        return { r: (prev && prev.r) || ex.lo || 10, w: (prev && prev.w) || 0, t: 0, done: false };
    }
    const S = {
        phase: 'ready', idx: 0,
        elapsed: draft ? +draft.elapsed || 0 : 0, runningSince: null,
        started: !!(draft && draft.started), finished: !!(draft && draft.finished),
        warm: (D.warmup || []).map((_, i) => !!(draft && draft.warm && draft.warm[i])),
        cool: (D.cooldown || []).map((_, i) => !!(draft && draft.cool && draft.cool[i])),
        rest: null, hold: null, summary: null, busy: false,
        sound: (() => { try { return localStorage.getItem('jcf-ws-sound') !== '0'; } catch (e) { return true; } })(),
        ex: EX.map((ex, i) => {
            const saved = ex.saved && ex.saved.sets ? ex.saved.sets : [];
            const d = draft && draft.ex && draft.ex[i] ? draft.ex[i] : null;
            const ds = d && Array.isArray(d.sets) ? d.sets : [];
            const count = Math.min(10, Math.max(ex.sets, saved.length, ds.length));
            const rows = [];
            let unsaved = false;
            for (let k = 0; k < count; k++) {
                if (k < saved.length) rows.push({ r: saved[k].r, w: saved[k].w, t: saved[k].t, done: true });
                else if (ds[k]) {
                    rows.push({ r: +ds[k].r || 0, w: +ds[k].w || 0, t: +ds[k].t || 0, done: !!ds[k].done });
                    if (ds[k].done) unsaved = true; // ticked, but the save never reached the server
                } else rows.push(defaultRow(ex, k));
            }
            return {
                sets: rows,
                feel: (ex.saved && ex.saved.feel && saved.length >= ex.sets ? ex.saved.feel : null) || (d && d.feel) || null,
                skipped: !!(d && d.skipped),
                addW: ex.mode === 'reps' && rows.some(r => r.w > 0),
                save: saved.length ? 'saved' : 'idle', err: '', final: saved.length > 0, dirty: unsaved, pr: null
            };
        })
    };

    const ticked  = i => S.ex[i].sets.filter(s => s.done).length;
    const isDone  = i => ticked(i) >= EX[i].sets;
    const status  = i => isDone(i) ? 'done' : ticked(i) ? 'partial' : S.ex[i].skipped ? 'skipped' : 'todo';
    const nextRow = i => S.ex[i].sets.findIndex(s => !s.done);
    const doneExercises = () => EX.filter((_, i) => isDone(i)).length;
    const totalTicked = () => EX.reduce((n, _, i) => n + ticked(i), 0);
    function firstOpen(from) {
        for (let k = 0; k < N; k++) { const i = ((from || 0) + k) % N; if (!isDone(i) && !S.ex[i].skipped) return i; }
        for (let i = 0; i < N; i++) if (!isDone(i)) return i;
        return -1;
    }

    let persistT = null;
    function persist() {
        clearTimeout(persistT);
        persistT = setTimeout(() => {
            try {
                localStorage.setItem(KEY, JSON.stringify({
                    elapsed: elapsedMs(), started: S.started, finished: S.finished, warm: S.warm, cool: S.cool,
                    ex: S.ex.map(e => ({ sets: e.sets.map(s => ({ r: s.r, w: s.w, t: s.t, done: s.done })), feel: e.feel, skipped: e.skipped }))
                }));
            } catch (e) {}
        }, 250);
    }

    // ── Clock: counts while the player is open and the workout is running ─
    const elapsedMs = () => S.elapsed + (S.runningSince ? Date.now() - S.runningSince : 0);
    function clockOn()  { if (!S.runningSince && !S.finished) { S.runningSince = Date.now(); S.started = true; wakeOn(); persist(); } }
    function clockOff() { if (S.runningSince) { S.elapsed += Date.now() - S.runningSince; S.runningSince = null; persist(); } wakeOff(); }

    // Keep a phone's screen on mid-workout (where the browser allows it)
    let wake = null;
    function wakeOn() {
        try {
            if (!('wakeLock' in navigator) || wake) return;
            navigator.wakeLock.request('screen').then(w => { wake = w; w.addEventListener('release', () => { wake = null; }); }).catch(() => {});
        } catch (e) {}
    }
    function wakeOff() { try { if (wake) wake.release(); } catch (e) {} wake = null; }
    function onVisible() { if (document.visibilityState === 'visible' && S.runningSince) wakeOn(); }
    document.addEventListener('visibilitychange', onVisible);

    // Short beep for "rest is over" / "hold target reached"
    let actx = null;
    function primeAudio() { try { if (!actx) actx = new (window.AudioContext || window.webkitAudioContext)(); if (actx.state === 'suspended') actx.resume(); } catch (e) {} }
    function beep(times) {
        if (!S.sound || !actx) return;
        try {
            const t0 = actx.currentTime;
            for (let i = 0; i < (times || 2); i++) {
                const o = actx.createOscillator(), g = actx.createGain(), at = t0 + i * 0.24;
                o.type = 'sine'; o.frequency.value = 880;
                g.gain.setValueAtTime(0.0001, at);
                g.gain.exponentialRampToValueAtTime(0.22, at + 0.02);
                g.gain.exponentialRampToValueAtTime(0.0001, at + 0.19);
                o.connect(g); g.connect(actx.destination); o.start(at); o.stop(at + 0.2);
            }
        } catch (e) {}
    }
    const buzz = p => { try { if ('vibrate' in navigator) navigator.vibrate(p); } catch (e) {} };

    // ── Saving: one request per exercise at a time, the latest state wins ─
    const pending = {};
    function save(i, final) {
        const e = S.ex[i], ex = EX[i];
        if (pending[i]) { e.again = { final: !!final || !!(e.again && e.again.final) }; return pending[i]; }
        const sets = e.sets.filter(s => s.done).map(s => ex.mode === 'time' ? { t: s.t } : (s.w > 0 ? { r: s.r, w: s.w } : { r: s.r }));
        const body = { workout_exercise_id: ex.weid, sets: sets, final: !!final };
        if (e.feel) body.difficulty = e.feel;
        e.save = 'saving'; paintSave();
        pending[i] = fetch('workout_api.php?action=log_completion', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response.' })))
            .then(d => {
                if (!d || !d.success) throw new Error((d && d.message) || 'The server did not accept this log.');
                const hadPr = !!e.pr;
                e.save = sets.length ? 'saved' : 'idle'; e.err = ''; e.final = !!final && sets.length > 0; e.dirty = false;
                e.pr = d.is_pr ? d.pr : null;
                if (e.pr && !hadPr) { buzz([80, 60, 160]); if (i === S.idx && S.phase === 'work') paintTracker(); }
                else if (!e.pr && hadPr && i === S.idx && S.phase === 'work') paintTracker();
            })
            .catch(err => {
                e.save = 'failed';
                e.err = err && err.message && err.message !== 'Failed to fetch' ? err.message : 'No connection.';
            })
            .finally(() => {
                delete pending[i];
                if (e.again) { const a = e.again; e.again = null; save(i, a.final); }
                paintSave(); paintSegs(); persist();
            });
        return pending[i];
    }
    async function settle() { while (Object.keys(pending).length) await Promise.allSettled(Object.values(pending)); }
    // Leaving an exercise with sets ticked makes the log final (records are stored)
    function finalize(i) {
        const e = S.ex[i];
        if (ticked(i) > 0 && (!e.final || e.dirty || e.save === 'failed')) save(i, true);
    }

    // ── Paint: top bar, segments, footer ────────────────────────────────
    function paintTop() {
        $('#wsCount').textContent = S.phase === 'work' ? (S.idx + 1) + ' / ' + N : doneExercises() + ' / ' + N + ' done';
        const c = $('#wsClock');
        c.classList.toggle('is-idle', !S.runningSince);
        c.querySelector('span').textContent = clock(elapsedMs());
    }
    function paintSegs() {
        $('#wsSegs').innerHTML = EX.map((ex, i) => {
            const st = status(i);
            return `<button type="button" class="ws-seg is-${st === 'skipped' ? 'skip' : st}${S.phase === 'work' && i === S.idx ? ' is-cur' : ''}" data-ws="jump" data-i="${i}" title="${esc(ex.name)}" aria-label="${esc(ex.name)}"><i></i></button>`;
        }).join('');
    }
    function paintFoot() {
        let html = '';
        if (S.phase === 'ready') {
            html = `<button type="button" class="ws-go" data-ws="start"><i class="fas fa-play"></i> ${totalTicked() ? 'Resume workout' : 'Start workout'}</button>`;
        } else if (S.phase === 'work') {
            const i = S.idx, n = nextRow(i), ex = EX[i];
            let label, cls = '';
            if (S.hold) { label = '<i class="fas fa-stop"></i> Stop hold'; cls = ' ws-go--stop'; }
            else if (n !== -1) {
                label = ex.mode === 'time' ? `<i class="fas fa-play"></i> Start hold · set ${n + 1}` : `<i class="fas fa-check"></i> Log set ${n + 1}`;
            }
            else if (firstOpen(i + 1) !== -1 || i < N - 1) label = 'Next exercise <i class="fas fa-arrow-right"></i>';
            else label = '<i class="fas fa-snowflake"></i> Cool down';
            const nextName = i < N - 1 ? EX[i + 1].name : '';
            html = `<div class="ws-foot-nav">
                        <button type="button" class="ws-nav" data-ws="prev" ${i === 0 ? 'disabled' : ''} aria-label="Previous exercise"><i class="fas fa-chevron-left"></i><span>Prev</span></button>
                        <button type="button" class="ws-nav ws-nav--next" data-ws="next" aria-label="${i === N - 1 ? 'Cool-down' : 'Next exercise: ' + esc(nextName)}"><span>${i === N - 1 ? 'Cool down' : 'Next · <b>' + esc(nextName) + '</b>'}</span><i class="fas fa-chevron-right"></i></button>
                    </div>
                    <button type="button" class="ws-go${cls}" data-ws="main">${label}</button>`;
        } else if (S.phase === 'cool') {
            html = `<button type="button" class="ws-nav" data-ws="back-to-work" aria-label="Back to exercises"><i class="fas fa-chevron-left"></i><span>Exercises</span></button>
                    <button type="button" class="ws-go" data-ws="finish" ${S.busy ? 'disabled' : ''}><i class="fas fa-flag-checkered"></i> ${S.busy ? 'Saving…' : 'Finish workout'}</button>`;
        } else if (S.phase === 'done') {
            html = `<button type="button" class="ws-go ws-go--ghost" data-ws="progress"><i class="fas fa-chart-line"></i> See my progress</button>
                    <button type="button" class="ws-go" data-ws="done"><i class="fas fa-check"></i> Done</button>`;
        }
        foot.classList.toggle('is-work', S.phase === 'work');
        foot.innerHTML = html;
    }

    // ── Ready screen ────────────────────────────────────────────────────
    const targetText = ex => ex.sets + ' × ' + ex.target + (ex.mode === 'time' ? 's' : ' reps');
    function checksHtml(list, flags, kind) {
        return '<ul class="ws-checks">' + list.map((m, i) =>
            `<li><button type="button" data-ws="${kind}" data-i="${i}" aria-pressed="${flags[i] ? 'true' : 'false'}"><i class="fas fa-check"></i>${esc(m[0])}<span>${esc(m[1])}</span></button></li>`
        ).join('') + '</ul>';
    }
    function planHtml() {
        return '<ol class="ws-plan">' + EX.map((ex, i) => {
            const st = status(i);
            return `<li class="${st === 'done' ? 'is-done' : ''}">
                <span class="ws-plan-n">${i + 1}</span>
                <span class="ws-plan-img"><i class="fas fa-dumbbell"></i>${ex.media ? `<img src="${esc(ex.media)}" alt="" loading="lazy" onerror="this.remove()">` : ''}</span>
                <span class="ws-plan-t" style="min-width:0"><b>${esc(ex.name)}</b><span>${esc(targetText(ex))}${ex.last ? ' · last ' + esc(ex.last.label) : ''}</span></span>
                <em>${st === 'done' ? '<i class="fas fa-check"></i> Done' : st === 'partial' ? ticked(i) + '/' + ex.sets + ' sets' : esc(ex.group)}</em>
            </li>`;
        }).join('') + '</ol>';
    }
    function paintReady() {
        const logged = doneExercises();
        const chips = [N + ' exercises', D.totalSets + ' sets', '~' + D.estMin + ' min'].concat((D.equip || []).slice(0, 3));
        main.innerHTML = `<div class="ws-two">
            <section class="ws-card ws-pad">
                <div>
                    <div class="ws-eyebrow">${totalTicked() ? 'Resume · ' + logged + ' of ' + N + ' exercises done today' : 'Day ' + D.dayNo + ' of ' + D.totalDays}</div>
                    <h2 class="ws-h1">${esc(D.title)}</h2>
                </div>
                <div class="ws-tags">${chips.map(c => `<span class="ws-tag">${esc(c)}</span>`).join('')}</div>
                ${planHtml()}
            </section>
            <section class="ws-card ws-pad">
                <div class="ws-check-head"><span class="ws-ico ws-ico--warm"><i class="fas fa-fire"></i></span>
                    <div><b>Warm-up</b><span>About 5 minutes · tick them off as you go</span></div></div>
                ${checksHtml(D.warmup || [], S.warm, 'warm')}
                <p class="ws-hint">Warm muscles lift better and get hurt less. Short on time? You can start straight away.</p>
            </section>
        </div>`;
    }

    // ── Exercise stage ──────────────────────────────────────────────────
    function paintStage() {
        const ex = EX[S.idx];
        const src = ex.mediaLg || ex.media;
        main.innerHTML = `<div class="ws-wrap ws-stage">
            <div class="ws-left">
                <button type="button" class="ws-media" data-ws="zoom" aria-label="Enlarge the demonstration"${src ? '' : ' disabled'}>
                    ${src ? `<span class="ws-media-bg" style="background-image:url('${esc(src)}')"></span>` : ''}
                    <span class="ws-media-ph"><i class="fas fa-dumbbell"></i><span>${src ? '' : 'No demo yet'}</span></span>
                    ${src ? `<img src="${esc(src)}" alt="${esc(ex.name)} demonstration">
                    <span class="ws-media-badge"><i class="fas ${ex.gif ? 'fa-circle-play' : 'fa-image'}"></i> ${ex.gif ? 'Animated demo' : 'Photo'}</span>
                    <span class="ws-media-zoom"><i class="fas fa-expand"></i></span>` : ''}
                </button>
                ${ex.how || ex.tips || ex.video ? `<div class="ws-card ws-how">
                    ${ex.how ? `<h4>How to do it</h4><p>${esc(ex.how)}</p>` : ''}
                    ${ex.tips ? `<div class="ws-howtip"><i class="fas fa-lightbulb"></i><span>${esc(ex.tips)}</span></div>` : ''}
                    ${ex.video ? `<a class="ws-video" href="${esc(ex.video)}" target="_blank" rel="noopener"><i class="fab fa-youtube"></i> Find a video guide</a>` : ''}
                </div>` : ''}
            </div>
            <section class="ws-card ws-track" id="wsTrack"></section>
        </div>`;
        const img = $('.ws-media img');
        if (img) {
            const fit = () => {
                if (!img.naturalWidth) return;
                const r = img.naturalWidth / img.naturalHeight;
                img.closest('.ws-media').dataset.orient = r > 1.15 ? 'landscape' : r < 0.87 ? 'portrait' : 'square';
            };
            img.addEventListener('load', fit);
            img.addEventListener('error', () => {
                $$('.ws-media-bg, .ws-media-badge, .ws-media-zoom, .ws-media img').forEach(n => n.remove());
                $('.ws-media-ph span').textContent = 'Demo unavailable';
                $('.ws-media').disabled = true;
            });
            if (img.complete) fit();
        }
        paintTracker();
        main.scrollTop = 0;
    }

    function stepHtml(k, f, val, unit, ph) {
        return `<div class="ws-step">
            <button type="button" data-ws="step" data-i="${k}" data-f="${f}" data-d="-1" aria-label="Less" tabindex="-1"><i class="fas fa-minus"></i></button>
            <label><input class="ws-in" type="text" inputmode="${f === 'w' ? 'decimal' : 'numeric'}" data-i="${k}" data-f="${f}" value="${val}" placeholder="${ph || '0'}" aria-label="Set ${k + 1} ${unit}" autocomplete="off"><small>${unit}</small></label>
            <button type="button" data-ws="step" data-i="${k}" data-f="${f}" data-d="1" aria-label="More" tabindex="-1"><i class="fas fa-plus"></i></button>
        </div>`;
    }
    function paintTracker() {
        const box = $('#wsTrack');
        if (!box) return;
        const i = S.idx, ex = EX[i], e = S.ex[i];
        const next = nextRow(i);
        const two = ex.mode === 'load' || (ex.mode === 'reps' && e.addW);
        const rows = e.sets.map((s, k) => {
            const holding = S.hold && S.hold.k === k;
            let cells;
            if (ex.mode === 'time') {
                cells = holding ? `<div class="ws-hold" id="wsHoldNow">0s <small>of ${ex.lo}–${ex.hi}s</small></div>`
                                : stepHtml(k, 't', s.t || '', 'sec', String(ex.lo));
            } else {
                cells = stepHtml(k, 'r', s.r || '', 'reps', String(ex.lo)) + (two ? stepHtml(k, 'w', s.w ? num(s.w) : '', 'kg', ex.mode === 'reps' ? '+0' : 'kg') : '');
            }
            return `<div class="ws-set${s.done ? ' is-done' : (k === next ? ' is-next' : '')}${holding ? ' is-holding' : ''}">
                <span class="ws-set-n">${k + 1}</span>${cells}
                <button type="button" class="ws-tick" data-ws="tick" data-i="${k}" aria-pressed="${s.done ? 'true' : 'false'}" aria-label="${s.done ? 'Set ' + (k + 1) + ' done — tap to undo' : 'Mark set ' + (k + 1) + ' done'}"><i class="fas fa-check"></i></button>
            </div>`;
        }).join('');
        const feels = [['easy', 'fa-face-smile', 'Easy'], ['moderate', 'fa-thumbs-up', 'Just right'], ['hard', 'fa-fire', 'Hard'], ['failed', 'fa-face-tired', "Couldn't finish"]];
        const lastCell = ex.last
            ? `<div class="ws-fact ws-fact--last"><b>${esc(ex.last.label)}</b><span>Last time · ${esc(ex.last.date)}</span></div>`
            : `<div class="ws-fact ws-fact--none"><b>${esc(ex.start ? ex.start.split(': ')[1] : 'First time')}</b><span>${esc(ex.start ? ex.start.split(': ')[0] : 'No history yet')}</span></div>`;
        box.innerHTML = `
            <div class="ws-track-head">
                <div class="ws-eyebrow">Exercise ${i + 1} of ${N}${e.skipped && !ticked(i) ? ' · skipped' : ''}</div>
                <h2 class="ws-name">${esc(ex.name)}</h2>
                <div class="ws-tags">
                    <span class="ws-tag"><i class="dot" style="background:${esc(ex.color)}"></i>${esc(ex.group)}</span>
                    ${ex.equip ? `<span class="ws-tag">${esc(ex.equip)}</span>` : ''}
                    ${ex.best ? `<span class="ws-tag ws-tag--gold"><i class="fas fa-trophy"></i> Best ${esc(ex.best)}</span>` : ''}
                </div>
            </div>
            <div class="ws-facts">
                <div class="ws-fact"><b>${ex.sets}</b><span>sets</span></div>
                <div class="ws-fact"><b>${esc(ex.target)}</b><span>${ex.mode === 'time' ? 'sec hold' : 'reps'}</span></div>
                <div class="ws-fact"><b>${ex.rest}s</b><span>rest</span></div>
                ${lastCell}
            </div>
            ${ex.tip ? `<span class="ws-coach ws-coach--${esc(ex.tip[0])}"><i class="fas ${ex.tip[0] === 'up' ? 'fa-arrow-trend-up' : 'fa-hand'}"></i>${esc(ex.tip[1])}</span>` : ''}
            ${e.pr ? `<div class="ws-pr"><i class="fas fa-trophy"></i><span>New personal best — <b>${esc(e.pr.value)}</b> (${esc(e.pr.gain)} on ${esc(e.pr.prev)})</span></div>` : ''}
            <div class="ws-sets${two ? '' : ' is-single'}">
                <div class="ws-sets-head"><span>Set</span><span>${ex.mode === 'time' ? 'Seconds held' : 'Reps'}</span>${two ? `<span>${ex.mode === 'reps' ? 'Added kg' : 'Weight'}</span>` : ''}<span></span></div>
                ${rows}
                <div class="ws-sets-foot">
                    ${e.sets.length < 10 ? '<button type="button" class="ws-link" data-ws="add-set"><i class="fas fa-plus"></i> Add set</button>' : ''}
                    ${e.sets.length > ex.sets && !e.sets[e.sets.length - 1].done ? '<button type="button" class="ws-link" data-ws="rm-set"><i class="fas fa-minus"></i> Remove set</button>' : ''}
                    ${ex.mode === 'reps' && !e.addW ? '<button type="button" class="ws-link" data-ws="add-weight"><i class="fas fa-weight-hanging"></i> Add weight</button>' : ''}
                    ${next !== -1 && ex.mode !== 'time' ? '<button type="button" class="ws-link ws-link--push" data-ws="all-done"><i class="fas fa-check-double"></i> Mark all sets done</button>' : ''}
                    ${!ticked(i) ? `<button type="button" class="ws-link${next !== -1 && ex.mode !== 'time' ? '' : ' ws-link--push'}" data-ws="skip"><i class="fas fa-forward"></i> ${e.skipped ? 'Skipped' : 'Skip exercise'}</button>` : ''}
                </div>
            </div>
            ${isDone(i) ? `<div class="ws-feel"><b>How did it feel?</b><div class="ws-feel-row">${feels.map(f =>
                `<button type="button" data-ws="feel" data-v="${f[0]}" aria-pressed="${e.feel === f[0] ? 'true' : 'false'}"><i class="fas ${f[1]}"></i>${f[2]}</button>`).join('')}</div></div>` : ''}
            <div class="ws-savestate" id="wsSave"></div>`;
        paintSave();
    }
    function paintSave() {
        const el = $('#wsSave');
        if (!el || S.phase !== 'work') return;
        const e = S.ex[S.idx];
        el.className = 'ws-savestate' + (e.save === 'saved' ? ' is-saved' : e.save === 'failed' ? ' is-failed' : '');
        el.innerHTML = e.save === 'saving' ? '<i class="fas fa-spinner fa-spin"></i> Saving…'
            : e.save === 'saved' ? '<i class="fas fa-circle-check"></i> Saved to My Progress'
            : e.save === 'failed' ? '<i class="fas fa-triangle-exclamation"></i> Not saved — ' + esc(e.err) + ' <button type="button" data-ws="retry">Retry</button>'
            : '';
    }

    // ── Cool-down + summary ─────────────────────────────────────────────
    function paintCool() {
        const left = N - doneExercises();
        main.innerHTML = `<div class="ws-two">
            <section class="ws-card ws-pad">
                <div>
                    <div class="ws-eyebrow">${left ? left + ' exercise' + (left > 1 ? 's' : '') + ' not finished' : 'All ' + N + ' exercises done'}</div>
                    <h2 class="ws-h1">${left ? 'Wrapping up' : 'Nice work — cool down'}</h2>
                </div>
                ${planHtml()}
            </section>
            <section class="ws-card ws-pad">
                <div class="ws-check-head"><span class="ws-ico ws-ico--cool"><i class="fas fa-snowflake"></i></span>
                    <div><b>Cool-down</b><span>About 5 minutes · stretch it out</span></div></div>
                ${checksHtml(D.cooldown || [], S.cool, 'cool')}
                <p class="ws-hint">A few easy stretches bring your heart rate down and help tomorrow's soreness. Finish whenever you're ready.</p>
            </section>
        </div>`;
    }
    function paintDone() {
        const s = S.summary || {};
        const week = s.week || { trained: 0, goal: 1 };
        const C = 2 * Math.PI * 34, pct = Math.min(1, week.trained / Math.max(1, week.goal));
        const left = Math.max(0, week.goal - week.trained);
        const stat = (v, l) => `<div class="ws-card ws-stat"><b>${v}</b><span>${l}</span></div>`;
        const big = s.volume > 0 ? stat(Number(s.volume).toLocaleString() + '<small>kg</small>', 'Lifted')
                  : s.reps > 0 ? stat(s.reps, 'Total reps') : stat(mmss(s.hold_secs || 0), 'Time held');
        main.innerHTML = `<div class="ws-done">
            <div class="ws-done-hero">
                <div class="ws-done-ico"><i class="fas fa-check"></i></div>
                <div class="ws-eyebrow">Workout complete</div>
                <h2>${esc(s.title || D.title)}</h2>
                <p>${s.exercises_done >= s.exercises_total ? 'Every exercise done' : s.exercises_done + ' of ' + s.exercises_total + ' exercises done'} — it's all saved to My Progress.</p>
            </div>
            <div class="ws-stats">
                ${stat(clock((s.duration || 0) * 1000), 'Time')}
                ${stat((s.exercises_done || 0) + '<small>/ ' + (s.exercises_total || N) + '</small>', 'Exercises')}
                ${stat(s.sets || 0, 'Sets')}
                ${big}
            </div>
            <div class="ws-done-grid">
                <section class="ws-card ws-sec">
                    <h3><i class="fas fa-trophy"></i> New records</h3>
                    ${(s.prs || []).length ? '<ul class="ws-prs">' + s.prs.map(p =>
                        `<li><i class="fas fa-trophy"></i><b>${esc(p.name)}</b><span>${esc(p.value)}</span><em>${esc(p.gain)}</em></li>`).join('') + '</ul>'
                      : '<p class="ws-hint">No new records this time. Match today next session, then add a little — that is how records fall.</p>'}
                </section>
                <section class="ws-card ws-sec">
                    <h3><i class="fas fa-calendar-week"></i> This week</h3>
                    <div class="ws-week">
                        <div class="ws-ring"><svg viewBox="0 0 80 80"><circle class="trk" cx="40" cy="40" r="34"/><circle class="val" cx="40" cy="40" r="34" stroke-dasharray="${C.toFixed(1)}" stroke-dashoffset="${(C * (1 - pct)).toFixed(1)}"/></svg>
                            <div class="ws-ring-c"><span>${week.trained}<small>/${week.goal}</small></span></div></div>
                        <div><b>${left ? left + ' more to hit your ' + week.goal + '-day goal' : 'Weekly goal reached'}</b>
                            <span>${s.streak > 1 ? s.streak + ' weeks in a row on goal. ' : ''}${s.next ? 'Next up: Day ' + s.next.day + ' · ' + esc(s.next.focus) : 'Every day of your plan is done this week.'}</span></div>
                    </div>
                </section>
                <section class="ws-card ws-sec" style="grid-column:1 / -1;">
                    <h3><i class="fas fa-list-check"></i> What you did</h3>
                    <ul class="ws-log">${(s.items || []).map(it => `<li><b>${esc(it.name)}</b><span>${esc(it.label)}</span></li>`).join('')}</ul>
                    <button type="button" class="ws-link" data-ws="edit"><i class="fas fa-pen"></i> Edit today's sets</button>
                </section>
            </div>
        </div>`;
    }

    // ── Exercise list drawer ────────────────────────────────────────────
    function paintQueue() {
        const row = (cls, ico, title, sub, right, attrs) =>
            `<button type="button" class="ws-q ${cls}" ${attrs}><span class="ws-q-ico">${ico}</span><span class="ws-q-t" style="min-width:0"><b>${esc(title)}</b><span>${esc(sub)}</span></span><em>${right}</em></button>`;
        const warmN = S.warm.filter(Boolean).length, coolN = S.cool.filter(Boolean).length;
        $('#wsQueueBody').innerHTML =
            row(S.phase === 'ready' ? 'is-cur' : '', '<i class="fas fa-fire"></i>', 'Warm-up', 'About 5 minutes', warmN + '/' + S.warm.length, 'data-ws="jump-phase" data-p="ready"') +
            EX.map((ex, i) => {
                const st = status(i), e = S.ex[i];
                const ico = st === 'done' ? '<i class="fas fa-check"></i>' : st === 'partial' ? '<i class="fas fa-circle-half-stroke"></i>' : st === 'skipped' ? '<i class="fas fa-forward"></i>' : String(i + 1);
                const right = (e.pr ? '<i class="fas fa-trophy"></i> ' : '') + (st === 'done' ? 'Done' : st === 'partial' ? ticked(i) + '/' + ex.sets : st === 'skipped' ? 'Skipped' : '');
                return row('is-' + st + (S.phase === 'work' && i === S.idx ? ' is-cur' : ''), ico, ex.name, targetText(ex), right, 'data-ws="jump" data-i="' + i + '"');
            }).join('') +
            row(S.phase === 'cool' ? 'is-cur' : '', '<i class="fas fa-snowflake"></i>', 'Cool-down', 'About 5 minutes', coolN + '/' + S.cool.length, 'data-ws="jump-phase" data-p="cool"');
    }

    // ── Rest timer + hold timer (driven by one ticker) ──────────────────
    function startRest(secs, label) {
        if (!secs) return;
        S.rest = { endsAt: Date.now() + secs * 1000, total: secs, label: label, over: 0, idx: S.idx };
        paintRest();
    }
    function paintRest() {
        const el = $('#wsRest');
        if (!S.rest || S.phase !== 'work') { el.hidden = true; return; }
        const left = Math.ceil((S.rest.endsAt - Date.now()) / 1000);
        el.hidden = false;
        el.classList.toggle('is-go', left <= 0);
        // The label names the next set of the exercise the rest started on
        const label = S.rest.idx === S.idx ? S.rest.label : 'back to ' + EX[S.idx].name;
        $('#wsRestTime').textContent = left > 0 ? mmss(left) : 'Go!';
        $('#wsRestLabel').textContent = left > 0 ? 'Rest · ' + label : label;
        $('#wsRestBar').style.width = Math.max(0, Math.min(100, left / S.rest.total * 100)) + '%';
        $('#wsSound').innerHTML = '<i class="fas ' + (S.sound ? 'fa-volume-high' : 'fa-volume-xmark') + '"></i>';
    }
    function tick() {
        if (!document.body.contains(root)) { destroy(); return; }
        const now = Date.now();
        if (S.runningSince) $('#wsClock span').textContent = clock(elapsedMs());
        if (S.rest) {
            if (now >= S.rest.endsAt && !S.rest.over) { S.rest.over = now; beep(2); buzz([200, 100, 200]); }
            if (S.rest.over && now - S.rest.over > 3500) S.rest = null;
            paintRest();
        }
        if (S.hold) {
            const el = $('#wsHoldNow'), ex = EX[S.idx];
            const lead = Math.ceil((S.hold.startsAt - now) / 1000);
            if (lead > 0) { if (el) el.innerHTML = 'Get ready… ' + lead; }
            else {
                const held = Math.floor((now - S.hold.startsAt) / 1000);
                if (!S.hold.go) { S.hold.go = true; beep(1); }
                if (held >= ex.lo && !S.hold.hit) { S.hold.hit = true; beep(2); buzz([200, 100, 200]); }
                if (el) el.innerHTML = held + 's <small>of ' + ex.lo + '–' + ex.hi + 's</small>';
            }
        }
    }
    const ticker = setInterval(tick, 250);

    // ── Actions ─────────────────────────────────────────────────────────
    function render() {
        paintTop(); paintSegs();
        if (S.phase === 'ready') paintReady();
        else if (S.phase === 'work') paintStage();
        else if (S.phase === 'cool') paintCool();
        else if (S.phase === 'load') main.innerHTML = '<div style="display:grid;place-items:center;height:100%;color:var(--text-muted);font-size:13px;"><span><i class="fas fa-spinner fa-spin"></i> Loading today\'s session…</span></div>';
        else paintDone();
        paintFoot(); paintRest();
        if (!$('#wsQueue').hidden) paintQueue();
    }
    function goTo(i) {
        if (i < 0 || i >= N) return;
        if (S.phase === 'work' && i !== S.idx) finalize(S.idx);
        S.hold = null;
        S.phase = 'work'; S.idx = i;
        clockOn();
        render();
    }
    function toPhase(p) {
        if (S.phase === 'work') finalize(S.idx);
        S.hold = null; S.rest = null;
        S.phase = p;
        if (p === 'cool') clockOn();
        render();
        main.scrollTop = 0;
    }
    // After a set is ticked (or unticked): save, rest, repaint
    function afterChange(i, justTicked) {
        const ex = EX[i];
        const complete = isDone(i);
        if (S.ex[i].sets.some(s => s.done)) S.ex[i].skipped = false;
        save(i, complete);
        if (justTicked) {
            const n = nextRow(i), nxt = firstOpen(i + 1);
            const lastOfAll = complete && (nxt === -1 || nxt === i);
            if (!lastOfAll) startRest(ex.rest, !complete && n !== -1 ? 'set ' + (n + 1) + ' is next' : (nxt !== -1 && nxt !== i ? 'next: ' + EX[nxt].name : 'next set'));
            else { S.rest = null; }
        }
        persist(); paintTracker(); paintSegs(); paintFoot(); paintTop(); paintRest();
    }
    function tickRow(k) {
        const i = S.idx, ex = EX[i], s = S.ex[i].sets[k];
        if (!s) return;
        if (s.done) { s.done = false; afterChange(i, false); return; }
        if (ex.mode === 'time') { if (!(s.t > 0)) s.t = ex.lo; }
        else if (!(s.r > 0)) s.r = ex.lo || 1;
        s.done = true;
        afterChange(i, true);
    }
    function startHold(k) {
        S.rest = null;
        S.hold = { k: k, startsAt: Date.now() + 3000, go: false, hit: false };
        paintTracker(); paintFoot(); paintRest();
    }
    function stopHold() {
        const h = S.hold; if (!h) return;
        const held = Math.floor((Date.now() - h.startsAt) / 1000);
        S.hold = null;
        if (held < 1) { paintTracker(); paintFoot(); return; } // stopped during "get ready"
        const s = S.ex[S.idx].sets[h.k];
        s.t = Math.min(3600, held); s.done = true;
        afterChange(S.idx, true);
    }
    function mainAction() {
        const i = S.idx, n = nextRow(i);
        if (S.hold) return stopHold();
        if (n !== -1) return EX[i].mode === 'time' ? startHold(n) : tickRow(n);
        advance();
    }
    function advance() {
        const nxt = firstOpen(S.idx + 1);
        if (nxt !== -1 && nxt !== S.idx) goTo(nxt);
        else if (S.idx < N - 1 && !isDone(S.idx + 1)) goTo(S.idx + 1);
        else toPhase('cool');
    }
    // A changed value carries forward to the later sets that still held the
    // old one (raise set 1 to 62.5 kg and sets 2–4 follow), never to ticked sets.
    function setField(k, f, raw) {
        const rows = S.ex[S.idx].sets, s = rows[k]; if (!s) return;
        let v = parseFloat(String(raw).replace(',', '.'));
        if (!isFinite(v) || v < 0) v = 0;
        if (f === 'w') v = Math.min(999, Math.round(v * 4) / 4);
        else v = Math.min(f === 't' ? 3600 : 500, Math.round(v));
        const old = s[f];
        s[f] = v;
        if (v > 0 && old !== v) {
            for (let j = k + 1; j < rows.length; j++) {
                if (rows[j].done || rows[j][f] !== old) continue;
                rows[j][f] = v;
                const inp = $('.ws-in[data-i="' + j + '"][data-f="' + f + '"]');
                if (inp && inp !== document.activeElement) inp.value = f === 'w' ? num(v) : v;
            }
        }
        persist();
        if (s.done) { clearTimeout(setField.t); setField.t = setTimeout(() => save(S.idx, isDone(S.idx)), 700); }
    }

    async function finish() {
        if (S.busy) return;
        if (!totalTicked()) {
            swal({ icon: 'info', iconHtml: window.JC_CONFIRM_ICON, title: 'Nothing logged yet', text: 'Tick at least one set to finish a workout — or leave and come back later.', confirmButtonText: 'OK' });
            return;
        }
        $('#wsQueue').hidden = true;
        S.hold = null; S.rest = null;
        S.busy = true; paintFoot(); paintRest();
        EX.forEach((_, i) => finalize(i));
        await settle();
        const failed = EX.map((_, i) => S.ex[i].save === 'failed' ? i : -1).filter(i => i >= 0);
        if (failed.length) {
            S.busy = false; paintFoot();
            const r = await swal({
                icon: 'warning', iconHtml: window.JC_CONFIRM_ICON,
                title: failed.length + ' exercise' + (failed.length > 1 ? 's' : '') + " didn't save",
                text: (S.ex[failed[0]].err || 'Something went wrong.') + ' Retry now, or finish without them.',
                showCancelButton: true, confirmButtonText: 'Retry saving', cancelButtonText: 'Finish anyway'
            });
            if (r.isConfirmed) { failed.forEach(i => save(i, true)); return finish(); }
            if (r.dismiss !== Swal.DismissReason.cancel) return;
            S.busy = true; paintFoot();
        }
        clockOff();
        let d;
        try {
            const r = await fetch('workout_api.php?action=complete_day', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ day_id: D.dayId, elapsed: Math.round(elapsedMs() / 1000) })
            });
            d = await r.json();
        } catch (e) { d = null; }
        S.busy = false;
        if (d && d.success) {
            S.summary = d.summary; S.finished = true; S.phase = 'done';
            persist(); render(); main.scrollTop = 0;
            if ((d.summary.prs || []).length) buzz([80, 60, 160]);
        } else {
            if (S.phase === 'load') { S.phase = 'cool'; S.finished = false; render(); } else paintFoot();
            swal({ icon: d ? 'info' : 'warning', iconHtml: window.JC_CONFIRM_ICON, title: d && d.empty ? 'Nothing logged yet' : "Couldn't finish",
                   text: (d && d.message) || 'Check your connection and try again. Your sets are saved.' });
        }
    }

    function closeNow(opts) {
        EX.forEach((_, i) => finalize(i));
        clockOff();
        try { localStorage.setItem(KEY, JSON.stringify({ elapsed: S.elapsed, started: S.started, finished: S.finished, warm: S.warm, cool: S.cool,
            ex: S.ex.map(e => ({ sets: e.sets.map(s => ({ r: s.r, w: s.w, t: s.t, done: s.done })), feel: e.feel, skipped: e.skipped })) })); } catch (e) {}
        const go = () => { destroy(); if (window.closeWorkoutSession) window.closeWorkoutSession(opts || {}); };
        // Give in-flight saves a moment, but never trap the member here
        Promise.race([settle(), new Promise(r => setTimeout(r, 2500))]).then(go);
    }
    function askLeave() {
        if (document.querySelector('.swal2-container')) return;
        if (!$('#wsZoom').hidden) { $('#wsZoom').hidden = true; return; }
        if (!$('#wsQueue').hidden) { $('#wsQueue').hidden = true; return; }
        const sets = totalTicked();
        if (S.phase === 'done' || (!sets && !S.runningSince)) { closeNow(); return; }
        const unsaved = EX.filter((_, i) => S.ex[i].save === 'failed').length;
        swal({
            title: 'Leave this workout?',
            html: '<p style="font-size:14px;color:var(--text-muted);margin:0;">' +
                  (sets ? 'Your <b>' + sets + ' logged set' + (sets > 1 ? 's' : '') + '</b> ' + (sets > 1 ? 'are' : 'is') + ' saved. You can pick up where you left off any time today.'
                        : 'Nothing is logged yet.') +
                  (unsaved ? '<br><b>' + unsaved + ' exercise' + (unsaved > 1 ? 's' : '') + '</b> did not save and will be lost.' : '') + '</p>',
            icon: 'question', iconHtml: window.JC_CONFIRM_ICON,
            showCancelButton: true, showDenyButton: sets > 0,
            confirmButtonText: 'Keep going', denyButtonText: 'Finish workout', cancelButtonText: 'Leave for now', denyButtonColor: '#343a40'
        }).then(r => {
            if (r.isDenied) finish();
            else if (r.dismiss === Swal.DismissReason.cancel) closeNow();
        });
    }

    function onClick(ev) {
        const el = ev.target.closest('[data-ws]');
        if (!el || !root.contains(el) || el.disabled) return;
        primeAudio();
        const a = el.dataset.ws, k = parseInt(el.dataset.i || '0', 10);
        const i = S.idx, e = S.ex[i], ex = EX[i];
        switch (a) {
            case 'close':        askLeave(); break;
            case 'queue':        paintQueue(); $('#wsQueue').hidden = false; break;
            case 'queue-close':  $('#wsQueue').hidden = true; break;
            case 'zoom': {
                const img = $('.ws-media img'); if (!img) break;
                $('#wsZoom img').src = img.src; $('#wsZoom').hidden = false; break;
            }
            case 'zoom-close':   $('#wsZoom').hidden = true; break;
            case 'start':        { const f = firstOpen(0); goTo(f === -1 ? 0 : f); break; }
            case 'warm':         S.warm[k] = !S.warm[k]; el.setAttribute('aria-pressed', S.warm[k] ? 'true' : 'false'); persist(); break;
            case 'cool':         S.cool[k] = !S.cool[k]; el.setAttribute('aria-pressed', S.cool[k] ? 'true' : 'false'); persist(); break;
            case 'jump':         $('#wsQueue').hidden = true; goTo(k); break;
            case 'jump-phase':   $('#wsQueue').hidden = true; toPhase(el.dataset.p); break;
            case 'back-to-work': { const f = firstOpen(0); goTo(f === -1 ? N - 1 : f); break; }
            case 'prev':         goTo(i - 1); break;
            case 'next':         if (i < N - 1) goTo(i + 1); else toPhase('cool'); break;
            case 'main':         mainAction(); break;
            case 'tick':
                if (ex.mode === 'time' && !e.sets[k].done && !(S.hold && S.hold.k === k) && !(e.sets[k].t > 0)) startHold(k);
                else if (S.hold && S.hold.k === k) stopHold();
                else tickRow(k);
                break;
            case 'step': {
                const f = el.dataset.f, s = e.sets[k], d = parseInt(el.dataset.d, 10);
                const stepBy = f === 'w' ? 2.5 : f === 't' ? 5 : 1;
                setField(k, f, Math.max(0, (+s[f] || 0) + d * stepBy));
                const inp = $('.ws-in[data-i="' + k + '"][data-f="' + f + '"]');
                if (inp) inp.value = f === 'w' ? (s.w ? num(s.w) : '') : (s[f] || '');
                break;
            }
            case 'add-set': {
                const lastRow = e.sets[e.sets.length - 1];
                e.sets.push({ r: lastRow.r, w: lastRow.w, t: lastRow.t, done: false });
                persist(); paintTracker(); paintFoot(); break;
            }
            case 'rm-set':       e.sets.pop(); persist(); paintTracker(); paintFoot(); break;
            case 'add-weight':   e.addW = true; paintTracker(); break;
            case 'all-done':
                e.sets.forEach(s => { if (!s.done) { if (!(s.r > 0)) s.r = ex.lo || 1; s.done = true; } });
                afterChange(i, false);
                break;
            case 'skip':
                e.skipped = true; persist(); advance(); break;
            case 'feel':
                e.feel = el.dataset.v;
                $$('.ws-feel button').forEach(b => b.setAttribute('aria-pressed', b === el ? 'true' : 'false'));
                save(i, true); persist();
                setTimeout(() => { if (S.phase === 'work' && S.idx === i) advance(); }, 450);
                break;
            case 'retry':        save(i, isDone(i)); break;
            case 'rest-add':     if (S.rest) { S.rest.endsAt += 15000; S.rest.total += 15; S.rest.over = 0; paintRest(); } break;
            case 'rest-sub':     if (S.rest) { S.rest.endsAt -= 15000; paintRest(); } break;
            case 'rest-skip':    S.rest = null; paintRest(); break;
            case 'sound':
                S.sound = !S.sound;
                try { localStorage.setItem('jcf-ws-sound', S.sound ? '1' : '0'); } catch (err) {}
                paintRest(); break;
            case 'finish':       finish(); break;
            case 'edit':         S.finished = false; { const f = firstOpen(0); goTo(f === -1 ? 0 : f); } break;
            case 'done':         closeNow(); break;
            case 'progress':     closeNow({ go: 'progress' }); break;
        }
    }
    function onInput(ev) {
        const el = ev.target;
        if (!el.classList || !el.classList.contains('ws-in')) return;
        setField(parseInt(el.dataset.i, 10), el.dataset.f, el.value);
    }
    function onFocusIn(ev) { if (ev.target.classList && ev.target.classList.contains('ws-in')) ev.target.select(); }
    function onKey(ev) {
        if (!document.body.contains(root)) { destroy(); return; }
        if (document.querySelector('.swal2-container')) return;
        const typing = ev.target && ev.target.classList && ev.target.classList.contains('ws-in');
        if (ev.key === 'Escape') { ev.preventDefault(); askLeave(); return; }
        if (S.phase !== 'work') return;
        if (ev.key === 'Enter') { ev.preventDefault(); if (typing) ev.target.blur(); mainAction(); }
        else if (!typing && ev.key === 'ArrowRight') { if (S.idx < N - 1) goTo(S.idx + 1); else toPhase('cool'); }
        else if (!typing && ev.key === 'ArrowLeft') goTo(S.idx - 1);
    }
    root.addEventListener('click', onClick);
    root.addEventListener('input', onInput);
    root.addEventListener('focusin', onFocusIn);
    document.addEventListener('keydown', onKey);

    let dead = false;
    function destroy() {
        if (dead) return;
        dead = true;
        clearInterval(ticker); clearTimeout(persistT);
        document.removeEventListener('keydown', onKey);
        document.removeEventListener('visibilitychange', onVisible);
        wakeOff();
        try { if (actx) actx.close(); } catch (e) {}
        if (window.wsSession && window.wsSession.root === root) window.wsSession = null;
    }
    window.wsSession = { root: root, askLeave: askLeave, destroy: destroy };

    // ── Open on the right screen ────────────────────────────────────────
    const allDone = N > 0 && doneExercises() === N;
    if (allDone) {
        // Already finished today: straight to the summary (finishing again is safe)
        S.phase = 'load'; S.finished = true;
        render();
        finish();
    } else if (totalTicked() > 0) {
        const f = firstOpen(0);
        S.phase = 'work'; S.idx = f === -1 ? 0 : f; S.finished = false;
        clockOn();
        render();
        EX.forEach((_, i) => { if (S.ex[i].dirty) save(i, isDone(i)); });
    } else {
        S.finished = false;
        render();
    }
})();
</script>
