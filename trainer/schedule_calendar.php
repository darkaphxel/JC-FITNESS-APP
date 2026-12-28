<?php
// ============================================
// TRAINER - SESSIONS (was "Schedule Calendar")
// Content only - loads into the trainer shell.
//   view=agenda (default)  needs attention · today · to record · next 7 days
//   view=month|week|day    the calendar (date=Y-m-d)
//   view=list              every session, filterable (partial refresh for X-Requested-With)
// Deep links: move=SID (Move picker) · book=1 [member_id, date] (Book picker) ·
//             session=SID (drawer) · member_id outside the list (Book picker for that member)
// Every session offers ONE next step (trainer/training_helpers.php trNextAction):
// Plan workout → Edit plan → Start session → Record session → View summary.
// No-show / cancel / book / move are shared (training.js, book_session.js →
// ajax_trainer_actions.php → SessionService).
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/SessionService.php';
require_once '../includes/ui.php';
require_once '../includes/trainer_availability.php';
require_once __DIR__ . '/training_helpers.php';

$auth->requireRole(['trainer']);

$user_id = (int)$_SESSION['user_id'];
$db = Database::getInstance();
$trainer = trTrainer($db, $user_id);
if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer profile not found. Please contact support.</div>';
    exit();
}
$trainer_id = (int)$trainer['trainer_id'];
$today = date('Y-m-d');
$views = ['agenda', 'month', 'week', 'day', 'list'];
$view = in_array($_GET['view'] ?? '', $views, true) ? $_GET['view'] : 'agenda';
$selected_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? $_GET['date'] : $today;
$is_list_ajax = $view === 'list' && strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

function h(string $str): string { return htmlspecialchars($str, ENT_QUOTES, 'UTF-8'); }

// Kept for older open tabs: cancel used to post here (the shared dialog now uses ajax_trainer_actions.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_session'])) {
    header('Content-Type: application/json');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh the page and try again.']);
        exit();
    }
    echo json_encode((new SessionService())->cancelSession((int)$_POST['session_id'], ['trainer_id' => $trainer_id], trim(strip_tags((string)($_POST['cancel_reason'] ?? '')))));
    exit();
}

// ── Shared: booked sessions that need a new time (includes/session_alerts.php) ──
require_once '../includes/session_alerts.php';
$sc_alerts = jcSessionAlerts($db, ['trainer_id' => $trainer_id]);
$sc_alert_why = [];
foreach ($sc_alerts as $a) $sc_alert_why[(int)$a['session_id']] = jcSessionAlertWhy($a, 'trainer');
$flag = function ($s) use ($sc_alert_why) { return $sc_alert_why[(int)$s['session_id']] ?? null; };

// Event chip class for the calendar: planned · needs a plan · done · missed
$evClass = function (array $s) use ($today, $flag) {
    $st = trSessionState($s, $today);
    $c = ['done' => 'done', 'no_show' => 'miss', 'cancelled' => 'miss', 'planned' => 'plan', 'needs_plan' => 'need'][$st]
       ?? (trHasPlan($s) ? 'plan' : 'need');
    return 'sc-ev sc-ev--' . $c . ($flag($s) ? ' sc-ev--flag' : '');
};

// ============================================
// LIST VIEW data (partial refresh returns just #listResultsContainer)
// ============================================
if ($view === 'list') {
    $list_date_from     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_from'] ?? '')) ? $_GET['date_from'] : date('Y-m-01');
    $list_date_to       = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_to'] ?? '')) ? $_GET['date_to'] : date('Y-m-t');
    $list_status        = in_array($_GET['status'] ?? '', ['Scheduled', 'Confirmed', 'Completed', 'Cancelled', 'No-Show', 'Rescheduled'], true) ? $_GET['status'] : '';
    $list_member_search = trim(strip_tags((string)($_GET['member'] ?? '')));
    $list_member_id     = (int)($_GET['member_id'] ?? 0);
    $list_routine       = in_array($_GET['routine'] ?? '', ['has', 'none'], true) ? $_GET['routine'] : '';
    $list_page          = max(1, (int)($_GET['page'] ?? 1));
    $list_limit         = (int)($_GET['per_page'] ?? 10);
    if (!in_array($list_limit, [10, 25, 50], true)) $list_limit = 10;
    $list_sorts = ['date'   => 's.session_date %1$s, s.start_time %1$s',
                   'member' => 'u.first_name %1$s, u.last_name %1$s, s.session_date DESC, s.start_time DESC',
                   'status' => 's.status %1$s, s.session_date DESC, s.start_time DESC'];
    $list_sort = isset($list_sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'date';
    $list_dir  = strtolower((string)($_GET['dir'] ?? ($list_sort === 'date' ? 'desc' : 'asc'))) === 'asc' ? 'asc' : 'desc';

    $where  = "WHERE s.trainer_id = :tid AND s.session_date BETWEEN :df AND :dt";
    $params = [':tid' => $trainer_id, ':df' => $list_date_from, ':dt' => $list_date_to];
    if ($list_status) { $where .= " AND s.status = :st"; $params[':st'] = $list_status; }
    if ($list_member_id) { $where .= " AND s.member_id = :mid"; $params[':mid'] = $list_member_id; }
    elseif ($list_member_search !== '') {
        $where .= " AND (CONCAT(u.first_name,' ',u.last_name) LIKE :ms OR m.member_code LIKE :ms2)";
        $params[':ms'] = "%$list_member_search%"; $params[':ms2'] = "%$list_member_search%";
    }
    $planned_sql = "(wp.created_by = 'trainer' AND s.workout_day_id IS NOT NULL)";
    if ($list_routine === 'has')  $where .= " AND $planned_sql";
    if ($list_routine === 'none') $where .= " AND NOT $planned_sql";

    $countQ = $db->query("SELECT COUNT(*) AS c FROM sessions s JOIN members m ON m.member_id = s.member_id JOIN users u ON u.user_id = m.user_id
                          LEFT JOIN workout_days wd ON wd.day_id = s.workout_day_id LEFT JOIN workout_programs wp ON wp.program_id = wd.program_id $where");
    foreach ($params as $k => $v) $countQ->bind($k, $v);
    $list_total = (int)$countQ->single()['c'];
    $list_total_pages = max(1, (int)ceil($list_total / $list_limit));
    if ($list_page > $list_total_pages) $list_page = $list_total_pages;
    $list_offset = ($list_page - 1) * $list_limit;
    $list_select = trSessionSelect() . " $where ORDER BY " . sprintf($list_sorts[$list_sort], strtoupper($list_dir));

    if (($_GET['export'] ?? '') === 'csv') {
        $q = $db->query($list_select);
        foreach ($params as $k => $v) $q->bind($k, $v);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sessions_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Date', 'Start', 'End', 'Member', 'Member code', 'Workout', 'Status', 'Notes']);
        foreach ($q->resultSet() as $s) {
            fputcsv($out, [$s['session_date'], date('g:i A', strtotime($s['start_time'])), date('g:i A', strtotime($s['end_time'])), trName($s), $s['member_code'],
                           trHasPlan($s) ? trPlanLabel($s) : '', $s['status'], trDec($s['notes'] ?? '')]);
        }
        fclose($out);
        exit();
    }
    $q = $db->query("$list_select LIMIT :off, :lim");
    foreach ($params as $k => $v) $q->bind($k, $v);
    $q->bind(':off', $list_offset, PDO::PARAM_INT)->bind(':lim', $list_limit, PDO::PARAM_INT);
    $list_sessions = $q->resultSet();

    $sumQ = $db->query("SELECT COUNT(*) AS total,
                               COUNT(CASE WHEN status = 'Completed' THEN 1 END) AS completed,
                               COUNT(CASE WHEN status IN ('Scheduled','Confirmed') THEN 1 END) AS upcoming,
                               COUNT(CASE WHEN status = 'No-Show' THEN 1 END) AS noshow
                        FROM sessions WHERE trainer_id = :tid AND session_date BETWEEN :df AND :dt")
               ->bind(':tid', $trainer_id)->bind(':df', $list_date_from)->bind(':dt', $list_date_to);
    $list_summary = $sumQ->single();

    $my_members = $db->query("SELECT m.member_id, CONCAT(u.first_name, ' ', u.last_name) AS member_name, m.member_code
                              FROM members m JOIN users u ON u.user_id = m.user_id
                              WHERE m.primary_trainer_id = :tid AND m.membership_status = 'Active' ORDER BY member_name")
                     ->bind(':tid', $trainer_id)->resultSet();
    $list_member_name = '';
    if ($list_member_id) {
        foreach ($my_members as $mm) if ((int)$mm['member_id'] === $list_member_id) $list_member_name = trDec($mm['member_name']);
        if ($list_member_name === '') {
            $lm = $db->query("SELECT CONCAT(u.first_name,' ',u.last_name) AS n FROM members m JOIN users u ON u.user_id = m.user_id
                              WHERE m.member_id = :mid AND m.primary_trainer_id = :tid")->bind(':mid', $list_member_id)->bind(':tid', $trainer_id)->single();
            $list_member_name = trDec($lm['n'] ?? '');
        }
    }
}

// ── Partial refresh of the list: the results container only ──
if ($is_list_ajax) {
    goto render_list;
}

// ============================================
// Calendar data (month / week / day)
// ============================================
if (in_array($view, ['month', 'week', 'day'], true)) {
    if ($view === 'month') {
        $first = date('Y-m-01', strtotime($selected_date));
        $grid_from = date('Y-m-d', strtotime('monday this week', strtotime($first)));
        $grid_to   = date('Y-m-d', strtotime('sunday this week', strtotime(date('Y-m-t', strtotime($first)))));
    } elseif ($view === 'week') {
        $grid_from = date('Y-m-d', strtotime('monday this week', strtotime($selected_date)));
        $grid_to   = date('Y-m-d', strtotime($grid_from . ' +6 days'));
    } else {
        $grid_from = $grid_to = $selected_date;
    }
    $cal_rows = trSessions($db, $trainer_id, ['from' => $grid_from, 'to' => $grid_to, 'not_statuses' => ['Cancelled']]);
    $by_date = [];
    foreach ($cal_rows as $r) $by_date[$r['session_date']][] = $r;
    $avail_week = jcAvailWeekly($db, [$trainer_id])[$trainer_id] ?? [];
    $overrides  = jcAvailOverrides($db, [$trainer_id], $grid_from, $grid_to)[$trainer_id] ?? [];
    $timeoffs   = jcAvailTimeOff($db, [$trainer_id], $grid_from, $grid_to)[$trainer_id] ?? [];
    $hours_on = function ($d) use ($avail_week, $overrides, $timeoffs) { return jcAvailResolve($avail_week, $overrides[$d] ?? null, $timeoffs, $d); };
}

// ── Header counts ──
$tab_today = (int)$db->query("SELECT COUNT(*) AS c FROM sessions WHERE trainer_id = :tid AND session_date = CURDATE() AND status NOT IN ('Cancelled')")
                     ->bind(':tid', $trainer_id)->single()['c'];
?>
<style>
/* Sessions hub — calendar views (tokens only, light + dark). Rows/cards: trainer/training.css */
.sc-cal { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 1px; background: var(--jc-border); }
.sc-cal-h { background: var(--jc-surface-2); padding: 9px 6px; text-align: center; font-size: 11.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--jc-muted); }
.sc-cell { background: var(--jc-surface); min-height: 116px; padding: 8px; display: flex; flex-direction: column; gap: 4px; min-width: 0; cursor: pointer; transition: box-shadow .15s ease; }
.sc-cell:hover { box-shadow: inset 0 0 0 2px rgba(var(--jc-brand-rgb), .3); }
.sc-cell.is-out { background: var(--jc-surface-2); opacity: .6; }
.sc-cell.is-past .sc-num { color: var(--jc-muted); }
.sc-cell.is-today { box-shadow: inset 0 0 0 2px var(--jc-brand); }
.sc-cell.is-timeoff { background: var(--jc-brand-tint); }
.sc-cell.is-pending { background: var(--jc-warning-tint); }
.sc-cell-top { display: flex; align-items: center; justify-content: space-between; gap: 4px; }
.sc-num { font-weight: 700; font-size: 13px; color: var(--jc-text); font-variant-numeric: tabular-nums; }
.sc-cell.is-today .sc-num { display: inline-grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: var(--jc-brand); color: var(--jc-on-color); }
.sc-tag { font-size: 10px; font-weight: 600; color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sc-tag.is-away { color: var(--jc-brand-text); }
.sc-tag.is-pending { color: var(--jc-warning-text); }
.sc-ev { display: flex; align-items: center; gap: 5px; width: 100%; padding: 2px 6px; border: 0; border-radius: 6px; background: var(--jc-surface-2); color: var(--jc-text);
         font: 500 11px/1.45 var(--jc-font); text-align: left; cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sc-ev::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--c, var(--jc-faint)); flex-shrink: 0; }
.sc-ev:hover { background: var(--jc-brand-tint); }
.sc-ev--plan { --c: var(--jc-success); }
.sc-ev--need { --c: var(--jc-warning); }
.sc-ev--done { --c: var(--jc-faint); color: var(--jc-muted); }
.sc-ev--miss { --c: var(--jc-brand); color: var(--jc-muted); text-decoration: line-through; }
.sc-ev--flag { box-shadow: inset 2px 0 0 var(--jc-warning); }
.sc-ev b { font-weight: 600; font-variant-numeric: tabular-nums; }
.sc-more { font-size: 11px; color: var(--jc-muted); padding-left: 6px; }
.sc-legend { display: flex; flex-wrap: wrap; gap: 6px 14px; padding: 10px 20px; border-bottom: 1px solid var(--jc-border); font-size: 12px; color: var(--jc-muted); }
.sc-legend span { display: inline-flex; align-items: center; gap: 6px; }
.sc-legend i.dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
.sc-nav { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.sc-week { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 1px; background: var(--jc-border); }
.sc-wcol { background: var(--jc-surface); min-height: 220px; display: flex; flex-direction: column; min-width: 0; }
.sc-wcol.is-today .sc-whead { box-shadow: inset 0 -2px 0 var(--jc-brand); }
.sc-wcol.is-past { background: var(--jc-surface-2); }
.sc-whead { padding: 10px 6px 8px; text-align: center; border-bottom: 1px solid var(--jc-border); cursor: pointer; }
.sc-whead small { display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--jc-muted); }
.sc-whead b { font-size: 18px; color: var(--jc-text); font-variant-numeric: tabular-nums; }
.sc-whead .sc-tag { display: block; margin-top: 2px; }
.sc-wbody { padding: 6px; display: flex; flex-direction: column; gap: 6px; }
.sc-tile { display: block; width: 100%; padding: 7px 8px; border: 1px solid var(--jc-border); border-left: 3px solid var(--c, var(--jc-faint)); border-radius: 8px;
           background: var(--jc-surface); color: var(--jc-text); text-align: left; cursor: pointer; font: inherit; min-width: 0; }
.sc-tile:hover { border-color: var(--jc-faint); background: var(--jc-surface-2); }
.sc-tile b { display: block; font-size: 11.5px; font-variant-numeric: tabular-nums; }
.sc-tile span { display: block; font-size: 12px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sc-tile small { display: block; font-size: 10.5px; color: var(--jc-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sc-tile.sc-ev--done span, .sc-tile.sc-ev--miss span { color: var(--jc-muted); }
.sc-day-hours { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 12px 20px; border-bottom: 1px solid var(--jc-border); font-size: 13px; color: var(--jc-muted); }
.sc-day-hours b { color: var(--jc-text); }
@media (max-width: 767.98px) {
    .sc-cell { min-height: 58px; padding: 4px; }
    .sc-cell .sc-ev, .sc-cell .sc-more, .sc-cell .sc-tag { display: none; }
    .sc-dots { display: flex !important; }
    .sc-week { grid-template-columns: minmax(0, 1fr); }
    .sc-wcol { min-height: 0; }
}
.sc-dots { display: none; gap: 3px; flex-wrap: wrap; }
.sc-dots i { width: 6px; height: 6px; border-radius: 50%; background: var(--c, var(--jc-faint)); }
/* list view */
#listResultsContainer { transition: opacity .12s ease; }
.sc-filters { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; padding: 16px 20px; }
.sc-filters label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; font-weight: 600; color: var(--jc-muted); }
.sc-filters .jc-field, .sc-filters .jc-select { height: 36px; }
.sc-pills { display: flex; flex-wrap: wrap; gap: 6px; padding: 0 20px 14px; }
.sc-pills .jc-chip { font-size: 12px; padding: 3px 11px; }
.sc-summary { display: flex; gap: 16px; flex-wrap: wrap; padding: 10px 20px; border-bottom: 1px solid var(--jc-border); font-size: 12.5px; color: var(--jc-muted); }
.sc-summary b { color: var(--jc-text); font-variant-numeric: tabular-nums; }
.sc-chip-x { border: 0; background: none; padding: 0 0 0 2px; color: inherit; cursor: pointer; line-height: 1; }
#listSessionsCard .jc-badge i { font-size: 10px; }
.sc-notes { display: block; max-width: 180px; }
/* booked sessions that need a new time */
.sc-alert-head { display: flex; gap: 12px; align-items: flex-start; padding: 14px 20px; background: var(--jc-warning-tint); border-bottom: 1px solid var(--jc-border); }
.sc-alert-head > i { color: var(--jc-warning-text); font-size: 18px; margin-top: 2px; }
.sc-alert-head strong { display: block; font-size: 14px; color: var(--jc-text); }
.sc-alert-head span { display: block; font-size: 12.5px; color: var(--jc-muted); }
</style>

<div class="tr-page jc-staff" id="scRoot">

<div class="tr-head">
    <div>
        <h2 class="tr-title"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i>Sessions</h2>
        <p class="tr-sub">What's on today, what still needs a plan, and everything you've booked.</p>
    </div>
    <div class="tr-actions">
        <button type="button" class="jc-btn jc-btn--secondary" onclick="scTimeOff()"><i class="fa-solid fa-umbrella-beach" aria-hidden="true"></i>Request time off</button>
        <button type="button" class="jc-btn jc-btn--primary" onclick="TR.book({})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book session</button>
    </div>
</div>

<nav class="jc-tabbar tr-tabs" aria-label="Sessions views">
    <a href="#" class="jc-tabbar-item<?= $view === 'agenda' ? ' is-active' : '' ?>" <?= $view === 'agenda' ? 'aria-current="page"' : '' ?> onclick="TR.go('schedule_calendar.php?view=agenda', 'Sessions'); return false;"><i class="fa-solid fa-list-check" aria-hidden="true"></i>Agenda<?php if ($tab_today): ?> <span class="jc-tabbar-count"><?= $tab_today ?> today</span><?php endif; ?></a>
    <a href="#" class="jc-tabbar-item<?= in_array($view, ['month', 'week', 'day'], true) ? ' is-active' : '' ?>" onclick="TR.go('schedule_calendar.php?view=month&date=<?= h($selected_date) ?>', 'Sessions'); return false;"><i class="fa-regular fa-calendar" aria-hidden="true"></i>Calendar</a>
    <a href="#" class="jc-tabbar-item<?= $view === 'list' ? ' is-active' : '' ?>" onclick="TR.go('schedule_calendar.php?view=list', 'Sessions'); return false;"><i class="fa-solid fa-table-list" aria-hidden="true"></i>All sessions</a>
</nav>

<?php if ($view === 'agenda'):
    // ══════════════ AGENDA ══════════════
    $today_rows = trSessions($db, $trainer_id, ['from' => $today, 'to' => $today, 'not_statuses' => ['Cancelled']]);
    $overdue    = trSessions($db, $trainer_id, ['from' => date('Y-m-d', strtotime('-14 days')), 'to' => date('Y-m-d', strtotime('-1 day')), 'statuses' => TR_OPEN_STATUSES, 'order' => 'desc']);
    $next7      = trSessions($db, $trainer_id, ['from' => date('Y-m-d', strtotime('+1 day')), 'to' => date('Y-m-d', strtotime('+7 days')), 'statuses' => TR_OPEN_STATUSES]);
    $marks = trNowMarks($today_rows);
    $need_plan = count(array_filter($next7, fn($r) => !trHasPlan($r)))
               + count(array_filter($today_rows, fn($r) => in_array($r['status'], TR_OPEN_STATUSES, true) && !trHasPlan($r)));
    $by_day = [];
    foreach ($next7 as $r) $by_day[$r['session_date']][] = $r;
    $open_today = count(array_filter($today_rows, fn($r) => in_array($r['status'], TR_OPEN_STATUSES, true)));
?>
<div data-jc-live="tr-sessions" data-jc-url="schedule_calendar.php?view=agenda" style="display:flex;flex-direction:column;gap:20px">
<div data-jc-part="agenda" style="display:flex;flex-direction:column;gap:20px">

    <div class="tr-attn" role="list" aria-label="Needs attention">
        <?php if ($overdue): ?><a href="#scOverdue" class="tr-attn-chip tr-attn-chip--warn" role="listitem" onclick="document.getElementById('scOverdue').scrollIntoView({behavior:'smooth', block:'start'}); return false;"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><b><?= count($overdue) ?></b> to record</a><?php endif; ?>
        <?php if ($need_plan): ?><a href="#scNext" class="tr-attn-chip tr-attn-chip--warn" role="listitem" onclick="TR.go('create_routine.php', 'Workout Planner'); return false;"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><b><?= $need_plan ?></b> need<?= $need_plan === 1 ? 's' : '' ?> a plan</a><?php endif; ?>
        <?php if ($sc_alerts): ?><a href="#scAlerts" class="tr-attn-chip tr-attn-chip--brand" role="listitem" onclick="document.getElementById('scAlerts').scrollIntoView({behavior:'smooth', block:'start'}); return false;"><i class="fa-solid fa-calendar-xmark" aria-hidden="true"></i><b><?= count($sc_alerts) ?></b> need<?= count($sc_alerts) === 1 ? 's' : '' ?> a new time</a><?php endif; ?>
        <?php if (!$overdue && !$need_plan && !$sc_alerts): ?><span class="tr-attn-chip tr-attn-chip--ok" role="listitem"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>All caught up — every session is planned and recorded</span><?php endif; ?>
    </div>

    <?php if ($sc_alerts): $n_alerts = count($sc_alerts); ?>
    <section class="tr-card tr-card--warn" id="scAlerts" aria-labelledby="scAlertTitle">
        <div class="sc-alert-head">
            <i class="fa-solid fa-calendar-xmark" aria-hidden="true"></i>
            <div><strong id="scAlertTitle"><?= $n_alerts ?> booked session<?= $n_alerts === 1 ? ' needs' : 's need' ?> a new time</strong>
                 <span>You're not available for <?= $n_alerts === 1 ? 'it' : 'these' ?> any more, and your member<?= $n_alerts === 1 ? ' sees' : 's see' ?> this alert too. Move each one, or cancel it.</span></div>
        </div>
        <div class="tr-rows">
            <?php foreach (trSessions($db, $trainer_id, ['ids' => array_map(fn($a) => (int)$a['session_id'], $sc_alerts)]) as $r) echo trRowHtml($r, ['today' => $today, 'show_date' => true, 'flag' => $flag($r)]); ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="tr-card" aria-labelledby="scTodayTitle">
        <div class="tr-card-head">
            <h3 class="tr-card-title" id="scTodayTitle"><i class="fa-solid fa-sun" aria-hidden="true"></i>Today · <?= h(date('l, M j')) ?></h3>
            <span class="tr-card-count"><?= count($today_rows) ? count($today_rows) . ' session' . (count($today_rows) === 1 ? '' : 's') . ($open_today ? ' · ' . $open_today . ' to go' : ' · all done') : 'nothing booked' ?></span>
        </div>
        <?php if ($today_rows): ?>
        <div class="tr-rows"><?php foreach ($today_rows as $r) echo trRowHtml($r, ['today' => $today, 'now' => $marks[(int)$r['session_id']] ?? null, 'flag' => $flag($r)]); ?></div>
        <?php else: ?>
        <div class="tr-empty"><i class="fa-solid fa-mug-hot"></i><b>No sessions today</b><p>Use the time to plan the week ahead, or book someone in.</p>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="TR.book({date: '<?= h($today) ?>'})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book a session</button></div>
        <?php endif; ?>
    </section>

    <?php if ($overdue): ?>
    <section class="tr-card tr-card--warn" id="scOverdue" aria-labelledby="scOverdueTitle">
        <div class="tr-card-head">
            <h3 class="tr-card-title" id="scOverdueTitle"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>To record</h3>
            <span class="tr-card-count">past sessions still open · record what was done, or mark a no-show</span>
        </div>
        <div class="tr-rows"><?php foreach ($overdue as $r) echo trRowHtml($r, ['today' => $today, 'show_date' => true]); ?></div>
    </section>
    <?php endif; ?>

    <section class="tr-card" id="scNext" aria-labelledby="scNextTitle">
        <div class="tr-card-head">
            <h3 class="tr-card-title" id="scNextTitle"><i class="fa-solid fa-calendar-week" aria-hidden="true"></i>Next 7 days</h3>
            <span class="tr-card-count"><?= count($next7) ?> booked<?= $next7 ? ' · ' . count(array_filter($next7, fn($r) => !trHasPlan($r))) . ' without a plan' : '' ?></span>
        </div>
        <?php if ($next7): ?>
        <div class="tr-rows">
            <?php foreach ($by_day as $d => $rows): ?>
            <div class="tr-day"><span><b><?= h(trDayLabel($d, $today)) ?></b><?= trDayLabel($d, $today) === 'Tomorrow' ? ' · ' . h(date('D, M j', strtotime($d))) : '' ?></span><span><?= count($rows) ?> session<?= count($rows) === 1 ? '' : 's' ?></span></div>
            <?php foreach ($rows as $r) echo trRowHtml($r, ['today' => $today, 'flag' => $flag($r)]); ?>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="tr-empty"><i class="fa-regular fa-calendar"></i><b>Nothing booked for the next 7 days</b><p>Book your members in — then plan each workout.</p>
            <button type="button" class="jc-btn jc-btn--primary" onclick="TR.book({})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book a session</button></div>
        <?php endif; ?>
    </section>

</div>
</div>

<?php elseif (in_array($view, ['month', 'week', 'day'], true)):
    // ══════════════ CALENDAR ══════════════
    if ($view === 'month') {
        $title = date('F Y', strtotime($selected_date));
        $prev = date('Y-m-d', strtotime('first day of last month', strtotime($selected_date)));
        $next = date('Y-m-d', strtotime('first day of next month', strtotime($selected_date)));
    } elseif ($view === 'week') {
        $title = date('M j', strtotime($grid_from)) . ' – ' . date('M j, Y', strtotime($grid_to));
        $prev = date('Y-m-d', strtotime($selected_date . ' -7 days'));
        $next = date('Y-m-d', strtotime($selected_date . ' +7 days'));
    } else {
        $title = date('l, F j, Y', strtotime($selected_date));
        $prev = date('Y-m-d', strtotime($selected_date . ' -1 day'));
        $next = date('Y-m-d', strtotime($selected_date . ' +1 day'));
    }
    $go = function ($v, $d) { return "TR.go('schedule_calendar.php?view=$v&date=$d', 'Sessions')"; };
    $dayTag = function ($d) use ($hours_on) {
        $hr = $hours_on($d);
        if ($hr['state'] === 'timeoff') return ['Time off', 'is-away', 'is-timeoff'];
        if ($hr['state'] === 'blocked') return ['Unavailable', 'is-away', 'is-timeoff'];
        if (!empty($hr['pending'])) return ['Time off pending', 'is-pending', 'is-pending'];
        if ($hr['start'] === null) return ['Day off', '', ''];
        return [jcAvailRangeShort($hr['start'], $hr['end']) . ($hr['state'] === 'custom' ? ' *' : ''), '', ''];
    };
?>
<section class="tr-card">
    <div class="tr-card-head">
        <h3 class="tr-card-title"><i class="fa-regular fa-calendar" aria-hidden="true"></i><?= h($title) ?></h3>
        <div class="sc-nav">
            <nav class="jc-pills" aria-label="Calendar view">
                <?php foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day'] as $k => $l): ?>
                <button type="button" class="jc-pill" aria-pressed="<?= $view === $k ? 'true' : 'false' ?>" onclick="<?= $go($k, h($selected_date)) ?>"><?= $l ?></button>
                <?php endforeach; ?>
            </nav>
            <button type="button" class="jc-btn jc-btn--icon" aria-label="Previous" onclick="<?= $go($view, $prev) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>
            <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="<?= $go($view, $today) ?>">Today</button>
            <button type="button" class="jc-btn jc-btn--icon" aria-label="Next" onclick="<?= $go($view, $next) ?>"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="sc-legend">
        <span><i class="dot" style="background:var(--jc-success)"></i>Planned</span>
        <span><i class="dot" style="background:var(--jc-warning)"></i>No plan yet</span>
        <span><i class="dot" style="background:var(--jc-faint)"></i>Done</span>
        <span><i class="dot" style="background:var(--jc-brand)"></i>No-show</span>
        <span><i class="fa-solid fa-umbrella-beach" style="color:var(--jc-brand-text)"></i>Time off</span>
        <span>* hours changed by the branch</span>
    </div>

    <?php if ($view === 'month'): ?>
    <div class="sc-cal" role="grid" aria-label="<?= h($title) ?>">
        <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $wd): ?><div class="sc-cal-h" role="columnheader"><?= $wd ?></div><?php endforeach; ?>
        <?php for ($d = $grid_from; $d <= $grid_to; $d = date('Y-m-d', strtotime($d . ' +1 day'))):
            $rows = $by_date[$d] ?? []; [$tag, $tagCls, $cellCls] = $dayTag($d);
            $cls = 'sc-cell' . (date('m', strtotime($d)) !== date('m', strtotime($selected_date)) ? ' is-out' : '') . ($d < $today ? ' is-past' : '') . ($d === $today ? ' is-today' : '') . ($cellCls ? ' ' . $cellCls : ''); ?>
        <div class="<?= $cls ?>" role="gridcell" tabindex="0" onclick="<?= $go('day', $d) ?>" onkeydown="if(event.key==='Enter'){<?= $go('day', $d) ?>}" aria-label="<?= h(date('l, M j', strtotime($d)) . ' · ' . count($rows) . ' session' . (count($rows) === 1 ? '' : 's')) ?>">
            <div class="sc-cell-top"><span class="sc-num"><?= (int)date('j', strtotime($d)) ?></span><span class="sc-tag <?= $tagCls ?>"><?= h($tag) ?></span></div>
            <?php foreach (array_slice($rows, 0, 3) as $r): ?>
            <button type="button" class="<?= $evClass($r) ?>" onclick="event.stopPropagation(); TR.session(<?= (int)$r['session_id'] ?>)" title="<?= h(trName($r) . ' · ' . trTimeRange($r['start_time'], $r['end_time'])) ?>"><b><?= h(date('g:i', strtotime($r['start_time']))) ?></b><span class="sc-ev-name"><?= h(trFirst($r)) ?></span></button>
            <?php endforeach; ?>
            <?php if (count($rows) > 3): ?><span class="sc-more">+<?= count($rows) - 3 ?> more</span><?php endif; ?>
            <span class="sc-dots" aria-hidden="true"><?php foreach ($rows as $r): ?><i style="--c:var(--jc-<?= ['plan' => 'success', 'need' => 'warning', 'done' => 'faint', 'miss' => 'brand'][preg_replace('/^sc-ev sc-ev--(\w+).*$/', '$1', $evClass($r))] ?? 'faint' ?>)"></i><?php endforeach; ?></span>
        </div>
        <?php endfor; ?>
    </div>

    <?php elseif ($view === 'week'): ?>
    <div class="sc-week">
        <?php for ($d = $grid_from; $d <= $grid_to; $d = date('Y-m-d', strtotime($d . ' +1 day'))):
            $rows = $by_date[$d] ?? []; [$tag, $tagCls] = $dayTag($d); ?>
        <div class="sc-wcol<?= $d === $today ? ' is-today' : '' ?><?= $d < $today ? ' is-past' : '' ?>">
            <div class="sc-whead" onclick="<?= $go('day', $d) ?>" title="Open the day"><small><?= h(date('D', strtotime($d))) ?></small><b><?= (int)date('j', strtotime($d)) ?></b><span class="sc-tag <?= $tagCls ?>"><?= h($tag) ?></span></div>
            <div class="sc-wbody">
                <?php foreach ($rows as $r): $cls = $evClass($r); ?>
                <button type="button" class="sc-tile <?= h(str_replace('sc-ev ', '', $cls)) ?>" style="--c:var(--jc-<?= strpos($cls, '--plan') ? 'success' : (strpos($cls, '--need') ? 'warning' : (strpos($cls, '--miss') ? 'brand' : 'faint')) ?>)" onclick="TR.session(<?= (int)$r['session_id'] ?>)">
                    <b><?= h(date('g:i A', strtotime($r['start_time']))) ?></b><span><?= h(trName($r)) ?></span>
                    <small><?= h(trHasPlan($r) ? (trDec($r['plan_focus'] ?: $r['plan_name']) ?: 'Planned') : ($r['status'] === 'Completed' ? 'Done' : ($r['status'] === 'No-Show' ? 'No-show' : 'No plan yet'))) ?><?= $flag($r) ? ' · needs a new time' : '' ?></small>
                </button>
                <?php endforeach; ?>
                <?php if (!$rows && $d >= $today): ?><button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" style="width:100%" onclick="TR.book({date: '<?= h($d) ?>'})"><i class="fa-solid fa-plus" aria-hidden="true"></i>Book</button><?php endif; ?>
            </div>
        </div>
        <?php endfor; ?>
    </div>

    <?php else: // day
        $rows = $by_date[$selected_date] ?? []; $hr = $hours_on($selected_date); ?>
    <div class="sc-day-hours">
        <i class="fa-regular fa-clock" aria-hidden="true"></i>
        <?php if ($hr['state'] === 'timeoff'): ?><b style="color:var(--jc-brand-text)">Approved time off</b><?= $hr['reason'] !== '' ? ' · ' . h($hr['reason']) : '' ?>
        <?php elseif ($hr['state'] === 'blocked'): ?><b style="color:var(--jc-brand-text)">Marked unavailable by the branch</b><?= $hr['reason'] !== '' ? ' · ' . h($hr['reason']) : '' ?>
        <?php elseif ($hr['start'] === null): ?>Your hours: <b>Day off</b>
        <?php else: ?>Your hours: <b><?= h(jcAvailRangeLabel($hr['start'], $hr['end'])) ?></b><?= $hr['state'] === 'custom' ? ' · changed by the branch for this date' . ($hr['reason'] !== '' ? ' (' . h($hr['reason']) . ')' : '') : '' ?><?php endif; ?>
        <?php if (!empty($hr['pending'])): ?><span class="jc-badge jc-badge--warning">Time-off request pending</span><?php endif; ?>
    </div>
    <?php if ($rows): ?>
    <div class="tr-rows"><?php $mk = $selected_date === $today ? trNowMarks($rows) : []; foreach ($rows as $r) echo trRowHtml($r, ['today' => $today, 'now' => $mk[(int)$r['session_id']] ?? null, 'flag' => $flag($r)]); ?></div>
    <?php else: ?>
    <div class="tr-empty"><i class="fa-regular fa-calendar"></i><b>No sessions on this day</b>
        <?php if ($selected_date >= $today && !in_array($hr['state'], ['timeoff', 'blocked'], true)): ?>
        <button type="button" class="jc-btn jc-btn--secondary" onclick="TR.book({date: '<?= h($selected_date) ?>'})"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book a session</button>
        <?php endif; ?></div>
    <?php endif; ?>
    <?php endif; ?>
</section>

<?php else:
    // ══════════════ ALL SESSIONS (list) ══════════════ ?>
<section class="tr-card">
    <div class="sc-filters" role="search">
        <label>From<input type="date" class="jc-field" id="lf_date_from" value="<?= h($list_date_from) ?>" onchange="applyListFilters()"></label>
        <label>To<input type="date" class="jc-field" id="lf_date_to" value="<?= h($list_date_to) ?>" onchange="applyListFilters()"></label>
        <label style="flex:1 1 200px">Member
            <span class="jc-search" style="width:100%"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="lf_member" placeholder="Name or code…" value="<?= h($list_member_search) ?>" autocomplete="off"
                       oninput="_listMemberId = 0; setActiveQuickPill(0); debouncedListFilter();"
                       onkeydown="if(event.key==='Enter') applyListFilters(); else if(event.key==='Escape' && this.value){ event.preventDefault(); clearMemberFilter(); }"></span></label>
        <label>Status<select class="jc-select" id="lf_status" onchange="applyListFilters()">
            <option value="">All</option>
            <?php foreach (['Scheduled', 'Confirmed', 'Completed', 'Cancelled', 'No-Show'] as $st): ?><option value="<?= $st ?>"<?= $list_status === $st ? ' selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
        </select></label>
        <label>Workout<select class="jc-select" id="lf_routine" onchange="applyListFilters()">
            <option value=""<?= $list_routine === '' ? ' selected' : '' ?>>All</option>
            <option value="has"<?= $list_routine === 'has' ? ' selected' : '' ?>>Planned</option>
            <option value="none"<?= $list_routine === 'none' ? ' selected' : '' ?>>No plan</option>
        </select></label>
        <button type="button" class="jc-btn jc-btn--ghost" onclick="resetListFilters()"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Reset</button>
    </div>
    <?php if ($my_members): ?>
    <div class="sc-pills" id="quickFilterPills" role="group" aria-label="Quick member filter">
        <button type="button" class="jc-chip" data-member-id="0" aria-pressed="<?= !$list_member_id ? 'true' : 'false' ?>" onclick="filterByMemberId(0)">All members</button>
        <?php foreach ($my_members as $ml): ?>
        <button type="button" class="jc-chip" data-member-id="<?= (int)$ml['member_id'] ?>" aria-pressed="<?= $list_member_id === (int)$ml['member_id'] ? 'true' : 'false' ?>" onclick="filterByMemberId(<?= (int)$ml['member_id'] ?>)" title="<?= h($ml['member_code']) ?>"><?= h(trDec($ml['member_name'])) ?></button>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<div id="listResultsContainer">
<?php render_list: ?>
<?php if ($view === 'list'):
    $listSortTh = function (string $label, string $key) use ($list_sort, $list_dir) {
        $on = $list_sort === $key;
        $icon = $on ? ($list_dir === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down') : 'fa-sort';
        return '<th class="is-sortable' . ($on ? ' is-sorted' : '') . '" aria-sort="' . ($on ? ($list_dir === 'asc' ? 'ascending' : 'descending') : 'none') . '">'
             . '<button type="button" class="jc-sort" data-list-sort="' . $key . '">' . jcE($label) . '<i class="fa-solid ' . $icon . ' jc-sort-icon" aria-hidden="true"></i></button></th>';
    };
    $listFrom = $list_total ? $list_offset + 1 : 0;
    $listTo   = min($list_total, $list_offset + $list_limit);
    $listFiltered = $list_status || $list_member_id || $list_member_search !== '' || $list_routine !== '';
?>
<section class="jc-card jc-table-card" id="listSessionsCard">
    <div class="jc-table-toolbar">
        <div class="jc-table-heading">
            <h3 class="jc-table-title">Sessions</h3>
            <span class="jc-table-count"><?= number_format($list_total) ?> session<?= $list_total === 1 ? '' : 's' ?></span>
            <?php if (($list_member_id && $list_member_name) || $list_member_search !== ''): ?>
            <span class="jc-chip" aria-pressed="true"><i class="fa-solid fa-user" aria-hidden="true"></i><?= h($list_member_id && $list_member_name ? $list_member_name : $list_member_search) ?>
                <button type="button" class="sc-chip-x" onclick="clearMemberFilter()" aria-label="Clear member filter"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>
            <?php endif; ?>
        </div>
        <div class="jc-table-tools"><div class="jc-table-filters">
            <button type="button" class="jc-btn jc-btn--icon" onclick="exportListTable()" title="Export to CSV"><i class="fa-solid fa-download" aria-hidden="true"></i></button>
        </div></div>
    </div>
    <div class="sc-summary">
        <span><b><?= (int)$list_summary['total'] ?></b> in this range</span>
        <span><i class="fa-solid fa-circle-check" style="color:var(--jc-success)" aria-hidden="true"></i> <b><?= (int)$list_summary['completed'] ?></b> completed</span>
        <span><i class="fa-regular fa-clock" aria-hidden="true"></i> <b><?= (int)$list_summary['upcoming'] ?></b> open</span>
        <span><i class="fa-solid fa-user-slash" style="color:var(--jc-brand-text)" aria-hidden="true"></i> <b><?= (int)$list_summary['noshow'] ?></b> no-show</span>
    </div>
    <div class="jc-table-wrap">
        <table class="jc-table" id="listSessionsTable" style="--jc-table-min: 980px">
            <thead><tr>
                <?= $listSortTh('Date', 'date') ?>
                <th>Time</th>
                <?= $listSortTh('Member', 'member') ?>
                <th>Workout</th>
                <?= $listSortTh('Status', 'status') ?>
                <th>Notes</th>
                <th><span class="jc-sr-only">Actions</span></th>
            </tr></thead>
            <tbody>
            <?php if (!$list_sessions):
                echo jcEmptyRow(7, $listFiltered ? 'No sessions found' : 'No sessions in this range',
                    $listFiltered ? 'Try a different search or filter.' : 'Pick other dates, or book a session.', 'fa-calendar-xmark',
                    $listFiltered ? '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="resetListFilters()">Clear filters</button>' : '');
            else: foreach ($list_sessions as $s):
                $state = trSessionState($s, $today); $act = trNextAction($s, $state); $why = $flag($s); ?>
                <tr>
                    <td class="jc-nowrap"><?= h(jcDate($s['session_date'])) ?><?php if ($s['session_date'] === $today): ?><div class="jc-cell-sub">Today</div><?php endif; ?></td>
                    <td class="jc-nowrap"><?= h(trTimeRange($s['start_time'], $s['end_time'])) ?></td>
                    <td><div class="jc-cell-primary"><?= trAvatar($s, 32) ?><div class="jc-cell-text"><button type="button" class="tr-row-name" onclick="TR.session(<?= (int)$s['session_id'] ?>)"><?= h(trName($s)) ?></button><div class="jc-cell-sub"><?= h($s['member_code']) ?></div></div></div></td>
                    <td><?php if (trHasPlan($s)): ?><span class="tr-plan"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><?= h(trPlanLabel($s)) ?></span>
                        <?php elseif (in_array($state, ['needs_plan', 'today', 'overdue'], true)): ?><span class="tr-plan tr-plan--none"><i class="fa-regular fa-circle" aria-hidden="true"></i>No plan yet</span>
                        <?php else: ?><span class="jc-text-muted">—</span><?php endif; ?></td>
                    <td><?php [$bl, $bv] = trStateBadge($state, $s); ?><span class="jc-badge jc-badge--<?= h($bv) ?>"><?= h($bl) ?></span>
                        <?php if ($why): ?><div class="jc-cell-sub"><span class="jc-badge jc-badge--warning jc-badge--nodot" title="<?= h($why) ?>"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>Needs a new time</span></div><?php endif; ?></td>
                    <td><?php $nt = trDec($s['notes'] ?? ''); ?><span class="jc-truncate sc-notes" title="<?= h($nt) ?>"><?= $nt !== '' ? h($nt) : '<span class="jc-text-muted">—</span>' ?></span></td>
                    <td class="jc-nowrap"><div class="tr-row-acts"><?= trActionButton($s, $act) ?><?= jcRowMenu(trSessionMenuItems($s, $state), 'More for ' . trName($s)) ?></div></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <div class="jc-table-footer">
        <div class="jc-table-info">Showing <?= number_format($listFrom) ?>–<?= number_format($listTo) ?> of <?= number_format($list_total) ?></div>
        <div class="jc-table-nav">
            <label class="jc-rows">Rows <select class="jc-select" data-list-per>
                <?php foreach ([10, 25, 50] as $n): ?><option value="<?= $n ?>"<?= $n === $list_limit ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?>
            </select></label>
            <nav class="jc-pager" aria-label="Pagination">
                <?php
                $pg = function (int $n, string $label, string $cls, string $aria = '') use ($list_total_pages) {
                    if ($n < 1 || $n > $list_total_pages) return '<span class="jc-pg ' . $cls . ' is-disabled" aria-hidden="true">' . $label . '</span>';
                    return '<button type="button" class="jc-pg ' . $cls . '" data-list-page="' . $n . '"' . ($aria ? ' aria-label="' . $aria . '"' : '') . '>' . $label . '</button>';
                };
                echo $pg($list_page - 1, '<i class="fa-solid fa-chevron-left"></i>', 'jc-pg-prev', 'Previous page');
                foreach (jcPageList($list_page, $list_total_pages) as $n) {
                    if ($n === '…') echo '<span class="jc-pg-gap">…</span>';
                    elseif ($n === $list_page) echo '<span class="jc-pg jc-pg-num is-current" aria-current="page">' . $n . '</span>';
                    else echo $pg($n, (string)$n, 'jc-pg-num', 'Page ' . $n);
                }
                echo '<span class="jc-pager-compact">Page ' . $list_page . ' of ' . $list_total_pages . '</span>';
                echo $pg($list_page + 1, '<i class="fa-solid fa-chevron-right"></i>', 'jc-pg-next', 'Next page');
                ?>
            </nav>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if ($is_list_ajax) exit(); ?>
</div><!-- /#listResultsContainer -->

<script>
// ── All sessions: filters refresh the table in place ──
var _listFilterTimer = null, _listMemberId = <?= (int)$list_member_id ?>, LIST_CURRENT_PAGE = <?= (int)$list_page ?>;
var LIST_SORT = <?= json_encode($list_sort) ?>, LIST_DIR = <?= json_encode($list_dir) ?>, LIST_PER = <?= (int)$list_limit ?>;
var LIST_DEFAULT_FROM = '<?= date('Y-m-01') ?>', LIST_DEFAULT_TO = '<?= date('Y-m-t') ?>';
var _listSeq = 0, _listAbort = null;
function debouncedListFilter() { clearTimeout(_listFilterTimer); _listFilterTimer = setTimeout(applyListFilters, 300); }
function getListFilterParams(page) {
    var p = { view: 'list', date_from: document.getElementById('lf_date_from').value, date_to: document.getElementById('lf_date_to').value,
              member: document.getElementById('lf_member').value.trim(), status: document.getElementById('lf_status').value,
              routine: document.getElementById('lf_routine').value, sort: LIST_SORT, dir: LIST_DIR, per_page: LIST_PER, page: page || '1' };
    if (_listMemberId) p.member_id = _listMemberId;
    return new URLSearchParams(p);
}
function fetchListResults(page) {
    clearTimeout(_listFilterTimer);
    var c = document.getElementById('listResultsContainer'); if (!c) return;
    LIST_CURRENT_PAGE = page || 1;
    var seq = ++_listSeq;
    if (_listAbort) _listAbort.abort();
    _listAbort = window.AbortController ? new AbortController() : null;
    c.style.opacity = '0.5';
    fetch('schedule_calendar.php?' + getListFilterParams(LIST_CURRENT_PAGE).toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: _listAbort ? _listAbort.signal : undefined })
        .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
        .then(function (html) { if (seq !== _listSeq) return; c.innerHTML = html; c.style.opacity = ''; if (window.jcInit) window.jcInit(c); })
        .catch(function (e) { if ((e && e.name === 'AbortError') || seq !== _listSeq) return; c.style.opacity = ''; TR.toast('Could not refresh the list. Please try again.', 'error'); });
}
(function () {
    var c = document.getElementById('listResultsContainer'); if (!c) return;
    c.addEventListener('click', function (e) {
        var s = e.target.closest('[data-list-sort]');
        if (s) { var k = s.getAttribute('data-list-sort'); LIST_DIR = LIST_SORT === k ? (LIST_DIR === 'asc' ? 'desc' : 'asc') : (k === 'date' ? 'desc' : 'asc'); LIST_SORT = k; fetchListResults(1); return; }
        var p = e.target.closest('[data-list-page]');
        if (p) fetchListResults(parseInt(p.getAttribute('data-list-page'), 10) || 1);
    });
    c.addEventListener('change', function (e) { if (e.target.matches('[data-list-per]')) { LIST_PER = parseInt(e.target.value, 10) || 10; fetchListResults(1); } });
})();
function applyListFilters() { fetchListResults(1); }
function resetListFilters() {
    document.getElementById('lf_date_from').value = LIST_DEFAULT_FROM; document.getElementById('lf_date_to').value = LIST_DEFAULT_TO;
    document.getElementById('lf_member').value = ''; document.getElementById('lf_status').value = ''; document.getElementById('lf_routine').value = '';
    _listMemberId = 0; LIST_SORT = 'date'; LIST_DIR = 'desc'; setActiveQuickPill(0); fetchListResults(1);
}
function filterByMemberId(id) { _listMemberId = id || 0; document.getElementById('lf_member').value = ''; setActiveQuickPill(_listMemberId); applyListFilters(); }
function clearMemberFilter() { _listMemberId = 0; document.getElementById('lf_member').value = ''; setActiveQuickPill(0); applyListFilters(); }
function setActiveQuickPill(id) { document.querySelectorAll('#quickFilterPills [data-member-id]').forEach(function (b) { b.setAttribute('aria-pressed', +b.getAttribute('data-member-id') === +id ? 'true' : 'false'); }); }
function exportListTable() {
    var p = getListFilterParams(1); p.delete('page'); p.delete('per_page'); p.set('export', 'csv');
    var a = document.createElement('a'); a.href = 'schedule_calendar.php?' + p.toString(); a.download = '';
    document.body.appendChild(a); a.click(); document.body.removeChild(a);
}
// after a no-show / cancel / move / booking: just the table refreshes
window.trAfterChange = function () { fetchListResults(LIST_CURRENT_PAGE); return true; };
</script>
<?php endif; ?>

</div><!-- /#scRoot -->

<script>
(function () {
    // Request time off (branch management approves; booked sessions in those dates are listed)
    window.scTimeOff = function () {
        var today = '<?= $today ?>';
        var m = TR.modal({
            title: 'Request time off', size: 'sm',
            body: '<div class="tp-meta" style="grid-template-columns:1fr 1fr">' +
                  '<div><label class="tr-label" for="toFrom">From</label><input type="date" id="toFrom" class="jc-input" min="' + today + '"></div>' +
                  '<div><label class="tr-label" for="toTo">To</label><input type="date" id="toTo" class="jc-input" min="' + today + '"></div>' +
                  '<div class="full"><label class="tr-label" for="toWhy">Reason <span class="tr-muted" style="font-weight:400">(optional)</span></label><input id="toWhy" class="jc-input" maxlength="200" placeholder="e.g. Vacation, sick leave"></div></div>' +
                  '<p class="tr-help"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>Branch management approves it. Sessions already booked in those dates are listed after you send it.</p>',
            foot: '<button type="button" class="jc-btn jc-btn--secondary" data-tr-close>Cancel</button><button type="button" class="jc-btn jc-btn--primary" data-ok><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send request</button>'
        });
        var f = m.el.querySelector('#toFrom'), t = m.el.querySelector('#toTo'), ok = m.el.querySelector('[data-ok]');
        f.addEventListener('change', function () { if (!t.value || t.value < f.value) t.value = f.value; t.min = f.value || today; });
        ok.addEventListener('click', function () {
            if (!f.value || !t.value) { TR.toast('Pick the first and last day.', 'warning'); return; }
            if (window.jcBtnLoading) window.jcBtnLoading(ok, true);
            TR.post('ajax_trainer_actions.php', { action: 'timeoff', start_date: f.value, end_date: t.value, reason: m.el.querySelector('#toWhy').value.trim() })
                .then(function (d) {
                    if (!d.success) throw new Error(d.message || 'Could not send the request.');
                    m.close();
                    var booked = d.booked || [];
                    if (booked.length) {
                        TR.modal({ title: 'Request sent', size: 'sm',
                            body: '<p style="margin:0 0 10px;font-size:13.5px">' + TR.esc(d.message) + '</p><div class="tb-note"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>You have ' + booked.length + ' booked session' + (booked.length === 1 ? '' : 's') + ' in these dates:</div>' +
                                  '<ul class="tr-exlist" style="margin-top:8px">' + booked.slice(0, 8).map(function (b) { return '<li><span class="tr-exlist-name">' + TR.esc(b.member) + '</span><span class="tr-exlist-val">' + TR.esc(b.label) + '</span></li>'; }).join('') + '</ul>' +
                                  '<p class="tr-help">If it\'s approved, your members are alerted and you move or cancel these from Sessions.</p>',
                            foot: '<button type="button" class="jc-btn jc-btn--primary" data-tr-close>Got it</button>' });
                    } else TR.toast(d.message);
                    TR.changed('timeoff', 0);
                })
                .catch(function (e) { if (window.jcBtnLoading) window.jcBtnLoading(ok, false); TR.toast(e.message, 'error'); });
        });
    };

    <?php
    // Deep links: ?move=SID · ?book=1[&member_id&date] · ?member_id= outside the list (old "Schedule session" links) · ?session=SID
    $open = '';
    if (!empty($_GET['move'])) $open = 'TR.move(' . (int)$_GET['move'] . ');';
    elseif (!empty($_GET['book']) || ($view !== 'list' && !empty($_GET['member_id']))) {
        $o = [];
        if (!empty($_GET['member_id'])) $o[] = 'member_id: ' . (int)$_GET['member_id'];
        if (!empty($_GET['date']) && $_GET['date'] >= $today) $o[] = 'date: ' . json_encode((string)$selected_date);
        $open = 'TR.book({' . implode(', ', $o) . '});';
    } elseif (!empty($_GET['session'])) $open = 'TR.session(' . (int)$_GET['session'] . ');';
    if ($open): ?>
    setTimeout(function () { <?= $open ?> }, 120);
    <?php endif; ?>
    <?php if ($view !== 'list'): ?>
    // after a change: the agenda refreshes in place, the calendar reloads its view
    window.trAfterChange = function () {
        var live = document.querySelector('#scRoot [data-jc-live]');
        if (live && window.jcLiveRefresh && window.jcLiveRefresh(live)) return true;
        TR.go('schedule_calendar.php?view=<?= h($view) ?>&date=<?= h($selected_date) ?>', 'Sessions');
        return true;
    };
    <?php endif; ?>
})();
</script>
