<?php
// ============================================
// BRAND AMBASSADOR – TRAINER AVAILABILITY
// One calendar for the branch's trainer hours:
//   Week  — roster: every trainer × 7 days (default)
//   Day   — timeline of each trainer's hours + booked sessions + coverage
//   Month — trainers on shift per day
// Edits: weekly hours (modal) and one-date changes (custom hours /
// unavailable). Data + writes: trainer_availability_ajax.php; rules:
// includes/trainer_availability.php. Deep link from Trainers:
// trainer_availability.php?trainer=ID&edit=1 opens that trainer's hours.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/trainer_availability_ui.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id = (int)$session->getBranchId();
$db = Database::getInstance();
if ($branch_id <= 0) { ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>Your account is not assigned to a branch.</div></div>
<?php exit(); }

$trainers = $db->query("SELECT t.trainer_id, t.is_active, u.first_name, u.last_name
                        FROM trainers t JOIN users u ON u.user_id = t.user_id
                        WHERE t.branch_id = :bid
                        ORDER BY t.is_active DESC, u.first_name, u.last_name")->bind(':bid', $branch_id)->resultSet();
$trainerIds = array_map('intval', array_column($trainers, 'trainer_id'));

$view  = in_array($_GET['view'] ?? '', ['month', 'week', 'day'], true) ? $_GET['view'] : 'week';
$date  = (string)($_GET['date'] ?? '');
$dt    = DateTime::createFromFormat('!Y-m-d', $date);
if (!$dt || $dt->format('Y-m-d') !== $date) $date = date('Y-m-d');
$focus = (int)($_GET['trainer'] ?? 0);
if (!in_array($focus, $trainerIds, true)) $focus = 0;
$openEdit = $focus && !empty($_GET['edit']);

$sum = jcAvailBranchSummary($db, $branch_id);
$weekLabel = date('M j', strtotime('monday this week')) . ' – ' . date('M j', strtotime('sunday this week'));
$tn = function ($t) { return html_entity_decode(trim($t['first_name'] . ' ' . $t['last_name']), ENT_QUOTES, 'UTF-8'); };
$times = jcAvailTimeOptions();
?>
<div class="jc-page" id="avPage">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Trainer availability</h2>
            <p class="jc-page-sub"><?= jcE(getBranchName($branch_id)) ?> · working hours, one-date changes and time off</p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" href="#" onclick="loadContent('trainers.php', 'Trainers'); return false;"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>Trainers</a>
            <?php if ($trainers): ?>
            <div class="jc-menu">
                <button type="button" class="jc-btn jc-btn--primary" data-jc-menu aria-haspopup="menu" aria-expanded="false"><i class="fa-solid fa-clock" aria-hidden="true"></i>Edit weekly hours</button>
                <div class="jc-menu-list" role="menu">
                    <?php foreach ($trainers as $t): ?>
                    <button type="button" role="menuitem" class="jc-menu-item" data-av-edit="<?= (int)$t['trainer_id'] ?>"><?= jcE($tn($t)) ?><?= (int)$t['is_active'] ? '' : ' (inactive)' ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="jc-stat-grid">
        <?= jcStat(['icon' => 'fa-user-check', 'label' => 'On shift today', 'id' => 'avStatToday', 'variant' => 'success',
                    'value' => number_format($sum['working_today']) . ' <small>/ ' . number_format($sum['active']) . '</small>', 'sub' => 'Active trainers working ' . date('D, M j')]) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Hours this week', 'id' => 'avStatHours', 'variant' => 'neutral',
                    'value' => number_format($sum['week_hours'], 1) . ' <small>h</small>', 'sub' => 'This week · ' . $weekLabel]) ?>
        <?= jcStat(array_merge(['icon' => 'fa-umbrella-beach', 'label' => 'Time off this week', 'id' => 'avStatTimeoff', 'variant' => $sum['pending'] ? 'warning' : 'neutral',
                    'value' => number_format($sum['timeoff_week']), 'sub' => $sum['pending'] ? $sum['pending'] . ' request' . ($sum['pending'] === 1 ? '' : 's') . ' to review' : 'No requests waiting'],
                    ['onclick' => "loadContent('sessions.php?focus=timeoff', 'Sessions'); return false;"])) ?>
        <?= jcStat(['icon' => 'fa-calendar-xmark', 'label' => 'No hours set', 'id' => 'avStatNoHours', 'variant' => $sum['no_hours'] ? 'warning' : 'neutral',
                    'value' => number_format($sum['no_hours']), 'sub' => $sum['no_hours'] ? 'Can’t be booked or auto-assigned' : 'Every active trainer has hours']) ?>
    </div>

    <section class="jc-card">
        <div class="jc-cal-toolbar">
            <div class="jc-cal-nav">
                <button type="button" class="jc-btn jc-btn--icon" data-av-nav="-1" aria-label="Previous" data-jc-tip="Previous"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>
                <h3 class="jc-cal-title" id="avTitle">Loading…</h3>
                <button type="button" class="jc-btn jc-btn--icon" data-av-nav="1" aria-label="Next" data-jc-tip="Next"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
                <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-av-nav="0">Today</button>
            </div>
            <div class="jc-cal-tools">
                <select class="jc-select jc-av-toolbar-select" id="avTrainer" aria-label="Trainer">
                    <option value="0">All trainers</option>
                    <?php foreach ($trainers as $t): ?>
                    <option value="<?= (int)$t['trainer_id'] ?>"<?= (int)$t['trainer_id'] === $focus ? ' selected' : '' ?>><?= jcE($tn($t)) ?><?= (int)$t['is_active'] ? '' : ' (inactive)' ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="jc-pills" role="group" aria-label="Calendar view">
                    <?php foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day'] as $k => $label): ?>
                    <button type="button" class="jc-pill" data-av-view="<?= $k ?>" aria-pressed="<?= $view === $k ? 'true' : 'false' ?>"><?= $label ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="jc-cal-scroll" id="avGrid" data-av-grid>
            <div class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>Loading availability…</div>
        </div>
        <div class="jc-card-footer">
            <div class="jc-cal-legend" aria-label="Legend">
                <span><span class="jc-av-swatch is-working"></span>Weekly hours</span>
                <span><span class="jc-av-swatch is-custom"></span>Changed for one date</span>
                <span><span class="jc-av-swatch is-blocked"></span>Unavailable</span>
                <span><span class="jc-av-swatch is-timeoff"></span>Approved time off</span>
                <span><span class="jc-dot is-warning"></span>Time off pending · session outside hours</span>
            </div>
        </div>
    </section>

    <!-- ═══ WEEKLY HOURS ═══ -->
    <div class="modal fade" id="avWeekModal" tabindex="-1" aria-hidden="true" aria-labelledby="avWeekTitle">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content jc-modal">
                <div class="jc-modal-header">
                    <h2 class="jc-modal-title" id="avWeekTitle">Weekly hours</h2>
                    <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
                <form id="avWeekForm" onsubmit="return false;">
                    <div class="jc-modal-body">
                        <div class="jc-av-trainer" data-av-who></div>
                        <div class="jc-alert-banner jc-alert-banner--error" data-av-banner hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div></div></div>
                        <?= jcAvailWeekEditorHtml('avw') ?>
                        <p class="jc-help" data-av-updated hidden></p>
                    </div>
                    <div class="jc-modal-footer">
                        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="jc-btn jc-btn--primary" data-av-save><i class="fa-solid fa-check" aria-hidden="true"></i>Save hours</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ═══ ONE DATE ═══ -->
    <div class="modal fade" id="avDayModal" tabindex="-1" aria-hidden="true" aria-labelledby="avDayTitle">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content jc-modal">
                <div class="jc-modal-header">
                    <h2 class="jc-modal-title" id="avDayTitle">Change one date</h2>
                    <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
                <form id="avDayForm" onsubmit="return false;">
                    <div class="jc-modal-body">
                        <div class="jc-av-trainer" data-av-who></div>
                        <div class="jc-alert-banner jc-alert-banner--error" data-av-banner hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div></div></div>
                        <div class="jc-alert jc-alert--danger" data-av-timeoff hidden><i class="fa-solid fa-umbrella-beach" aria-hidden="true"></i><div></div></div>
                        <div class="jc-alert jc-alert--warning" data-av-pending hidden><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i><div>A time-off request covering this date is waiting for review in Sessions.</div></div>
                        <div class="jc-stack">
                            <div class="jc-choices" role="radiogroup" aria-label="Hours for this date" style="grid-template-columns: 1fr;">
                                <label class="jc-choice jc-choice--compact"><input type="radio" name="mode" value="regular">
                                    <span class="jc-choice-icon"><i class="fa-solid fa-calendar-week" aria-hidden="true"></i></span>
                                    <span class="jc-choice-text"><span class="jc-choice-title">Regular hours</span><span class="jc-choice-sub" data-av-regular>—</span></span></label>
                                <label class="jc-choice jc-choice--compact"><input type="radio" name="mode" value="custom">
                                    <span class="jc-choice-icon"><i class="fa-solid fa-pen" aria-hidden="true"></i></span>
                                    <span class="jc-choice-text"><span class="jc-choice-title">Different hours</span><span class="jc-choice-sub">Only this date</span></span></label>
                                <label class="jc-choice jc-choice--compact"><input type="radio" name="mode" value="off">
                                    <span class="jc-choice-icon"><i class="fa-solid fa-ban" aria-hidden="true"></i></span>
                                    <span class="jc-choice-text"><span class="jc-choice-title">Unavailable</span><span class="jc-choice-sub">No sessions can be booked</span></span></label>
                            </div>
                            <div class="jc-form-grid" data-av-custom hidden>
                                <div class="jc-form-group"><label class="jc-label" for="avDayStart">Start</label>
                                    <select class="jc-input" id="avDayStart" name="start"><?php foreach ($times as $v => $l): if (jcAvailMinutes($v) > jcAvailMinutes(JC_AVAIL_LATEST) - JC_AVAIL_MIN_SHIFT_MIN) continue; ?><option value="<?= $v ?>"><?= jcE($l) ?></option><?php endforeach; ?></select></div>
                                <div class="jc-form-group"><label class="jc-label" for="avDayEnd">End</label>
                                    <select class="jc-input" id="avDayEnd" name="end"><?php foreach ($times as $v => $l): if (jcAvailMinutes($v) < jcAvailMinutes(JC_AVAIL_EARLIEST) + JC_AVAIL_MIN_SHIFT_MIN) continue; ?><option value="<?= $v ?>"><?= jcE($l) ?></option><?php endforeach; ?></select></div>
                            </div>
                            <div class="jc-form-group" data-av-reason-wrap hidden>
                                <label class="jc-label" for="avDayReason">Note for the trainer <span class="jc-required" data-av-reason-req hidden>*</span></label>
                                <input type="text" class="jc-input" id="avDayReason" name="reason" maxlength="200" placeholder="e.g. Branch event, covering at Annex">
                            </div>
                            <div data-av-sessions hidden></div>
                        </div>
                    </div>
                    <div class="jc-modal-footer">
                        <span class="jc-modal-footer-note" data-av-by></span>
                        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="jc-btn jc-btn--primary" data-av-save><i class="fa-solid fa-check" aria-hidden="true"></i>Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?= jcAvailEditorScript() ?>
<script>
(function () {
'use strict';
if (window._pageInit_trainerAvailability) return;
window._pageInit_trainerAvailability = true;

var CSRF  = <?= json_encode(csrf_token()) ?>;
var E     = window.jcAvailEditor, esc = jcEsc;
var root  = document.getElementById('avPage');
var grid  = root.querySelector('#avGrid');
var state = { view: <?= json_encode($view) ?>, date: <?= json_encode($date) ?>, trainer: <?= (int)$focus ?> };
var data  = null, seq = 0;
var DAYS  = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
var DOW   = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
var MON   = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
var H0 = 5, H1 = 24; // day timeline: 5 AM – midnight

// This visit's modals; copies left in <body> by an earlier visit are dropped.
function ownModal(id) {
    var m = root.querySelector('#' + id);
    Array.prototype.forEach.call(document.querySelectorAll('[id="' + id + '"]'), function (x) { if (x !== m && !x.classList.contains('show')) x.remove(); });
    return m;
}
var weekModal = ownModal('avWeekModal'), dayModal = ownModal('avDayModal');
var weekEditor = weekModal.querySelector('[data-av-editor]');
E.init(weekEditor);

// ── Dates ───────────────────────────────────────────────────
function pad(n) { return (n < 10 ? '0' : '') + n; }
function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
function parse(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
function addDays(s, n) { var d = parse(s); d.setDate(d.getDate() + n); return ymd(d); }
function dowIdx(s) { return (parse(s).getDay() + 6) % 7; }
function mondayOf(s) { return addDays(s, -dowIdx(s)); }
function longDate(s) { var d = parse(s); return DOW[dowIdx(s)] + ', ' + MON[d.getMonth()].slice(0, 3) + ' ' + d.getDate() + ', ' + d.getFullYear(); }
function shortDate(s) { var d = parse(s); return MON[d.getMonth()].slice(0, 3) + ' ' + d.getDate(); }
function todayStr() { return data ? data.today : ymd(new Date()); }

function range() {
    if (state.view === 'day') return [state.date, state.date];
    if (state.view === 'week') { var m = mondayOf(state.date); return [m, addDays(m, 6)]; }
    var d = parse(state.date);
    return [mondayOf(ymd(new Date(d.getFullYear(), d.getMonth(), 1))), addDays(mondayOf(ymd(new Date(d.getFullYear(), d.getMonth() + 1, 0))), 6)];
}
function setTitle() {
    var r = range(), t;
    if (state.view === 'day') t = longDate(state.date);
    else if (state.view === 'week') t = shortDate(r[0]) + ' – ' + shortDate(r[1]) + ', ' + parse(r[1]).getFullYear();
    else { var d = parse(state.date); t = MON[d.getMonth()] + ' ' + d.getFullYear(); }
    root.querySelector('#avTitle').textContent = t;
}

// ── Load + render ───────────────────────────────────────────
function load() {
    var r = range(), my = ++seq;
    setTitle();
    root.querySelectorAll('[data-av-view]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-av-view') === state.view ? 'true' : 'false'); });
    grid.setAttribute('aria-busy', 'true');
    if (!data) grid.innerHTML = '<div class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>Loading availability…</div>';
    return fetch('trainer_availability_ajax.php?ajax=range&from=' + r[0] + '&to=' + r[1] + (state.trainer ? '&trainer=' + state.trainer : ''))
        .then(function (res) { return res.json(); })
        .then(function (d) {
            if (my !== seq) return;
            grid.removeAttribute('aria-busy');
            if (!d.success) { grid.innerHTML = jcDetail.error(d.message || 'Could not load availability.'); return; }
            data = d; render();
        })
        .catch(function () { if (my === seq) { grid.removeAttribute('aria-busy'); grid.innerHTML = jcDetail.error('Could not load availability. Check your connection and try again.'); } });
}
function render() {
    if (!data.trainers.length) {
        grid.innerHTML = '<div class="jc-empty"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i><p class="jc-empty-title">No active trainers</p><p class="jc-empty-text">A Project Manager adds trainers to this branch — their hours appear here.</p></div>';
        return;
    }
    if (state.view === 'week') renderWeek(); else if (state.view === 'day') renderDay(); else renderMonth();
}
function cell(tid, date) { var d = data.days[date]; return d ? d[tid] : null; }
function who(t, withEdit) {
    var pic = t.photo ? '<img src="' + esc(t.photo) + '" alt="" data-initials="' + esc(t.initials) + '" onerror="jcAvatarFallback(this)">' : esc(t.initials);
    return '<div class="jc-av-who"><span class="jc-avatar">' + pic + '</span><div class="jc-cell-text"><div class="jc-cell-name jc-truncate">' + esc(t.name) + '</div>'
         + '<div class="jc-cell-sub">' + esc(t.code) + (t.active ? '' : ' · inactive') + '</div></div></div>'
         + (withEdit ? '<button type="button" class="jc-btn jc-btn--icon" data-av-edit="' + t.id + '" data-jc-tip="Edit weekly hours" aria-label="Edit weekly hours for ' + esc(t.name) + '"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i></button>' : '');
}
var STATE_TEXT = { working: 'Working', custom: 'Changed hours', blocked: 'Unavailable', timeoff: 'Time off', off: 'Day off' };
function timeText(c) {
    if (c.state === 'working' || c.state === 'custom') return E.range(c.start, c.end, true);
    return { blocked: 'Unavailable', timeoff: 'Time off', off: 'Off' }[c.state];
}
function metaHtml(c) {
    if (c.out) return '<span class="jc-av-meta is-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>' + (c.out > 1 ? c.out + ' outside hours' : 'Outside hours') + '</span>';
    if (c.pending) return '<span class="jc-av-meta is-pending"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i>Time off pending</span>';
    if (c.state === 'custom') return '<span class="jc-av-meta"><i class="fa-solid fa-pen" aria-hidden="true"></i>This date only</span>';
    if ((c.state === 'blocked' || c.state === 'timeoff') && c.reason) return '<span class="jc-av-meta">' + esc(c.reason) + '</span>';
    if (c.n) return '<span class="jc-av-meta"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i>' + c.n + ' session' + (c.n === 1 ? '' : 's') + '</span>';
    return '';
}
function slotHtml(t, date) {
    var c = cell(t.id, date); if (!c) return '';
    var past = date < todayStr();
    var label = t.name + ', ' + longDate(date) + ': ' + STATE_TEXT[c.state] + (c.start ? ' ' + E.range(c.start, c.end) : '') + (c.n ? ', ' + c.n + ' session(s)' : '') + (c.out ? ', ' + c.out + ' outside hours' : '');
    return '<button type="button" class="jc-av-slot is-' + c.state + '" data-av-day="' + date + '" data-av-tid="' + t.id + '"' + (past ? ' disabled' : '')
         + ' aria-label="' + esc(label) + '"' + (c.reason ? ' title="' + esc(c.reason) + '"' : '') + '>'
         + '<span class="jc-av-time">' + esc(timeText(c)) + '</span>' + metaHtml(c) + '</button>';
}

function renderWeek() {
    var r = range(), dates = [], i, today = todayStr();
    for (i = 0; i < 7; i++) dates.push(addDays(r[0], i));
    var h = '<div class="jc-av-roster" role="grid" aria-label="Trainer hours, week of ' + esc(shortDate(r[0])) + '">';
    h += '<div class="jc-av-row jc-av-head" role="row"><div role="columnheader">Trainer</div>';
    dates.forEach(function (d, k) {
        h += '<div role="columnheader"' + (d === today ? ' class="is-today"' : '') + '><button type="button" class="jc-av-dayhead" data-av-goto="' + d + '" data-jc-tip="Open ' + esc(longDate(d)) + '">'
           + DOW[k] + '<b>' + parse(d).getDate() + '</b></button></div>';
    });
    h += '<div role="columnheader" style="padding:10px 16px;text-align:right">Week</div></div>';
    data.trainers.forEach(function (t) {
        h += '<div class="jc-av-row" role="row"><div role="rowheader">' + who(t, true) + '</div>';
        dates.forEach(function (d) { h += '<div role="gridcell"' + (d === today ? ' class="is-today"' : '') + '>' + slotHtml(t, d) + '</div>'; });
        var wh = 0; dates.forEach(function (d) { var c = cell(t.id, d); if (c && c.start) wh += E.hours(c.start, c.end); });
        h += '<div class="jc-av-total" role="gridcell" title="This week ' + esc(E.fmtH(wh)) + ' h · usual ' + esc(E.fmtH(t.week_hours)) + ' h">' + E.fmtH(wh) + ' h'
           + (Math.abs(wh - t.week_hours) > 0.01 ? '<small>usual ' + E.fmtH(t.week_hours) + '</small>' : '') + '</div></div>';
    });
    if (data.trainers.length > 1) {
        h += '<div class="jc-av-row jc-av-foot" role="row"><div role="rowheader">On shift</div>';
        dates.forEach(function (d) {
            var n = 0; data.trainers.forEach(function (t) { var c = cell(t.id, d); if (c && c.start) n++; });
            h += '<div role="gridcell"><b>' + n + '</b> / ' + data.trainers.length + '</div>';
        });
        h += '<div></div></div>';
    }
    grid.innerHTML = h + '</div>';
}

function pct(min) { return Math.max(0, Math.min(100, (min - H0 * 60) / ((H1 - H0) * 60) * 100)); }
function gridLines() { var g = '<div class="jc-av-grid" aria-hidden="true">'; for (var i = H0; i < H1; i++) g += '<span></span>'; return g + '</div>'; }
function renderDay() {
    var d = state.date, today = todayStr(), past = d < today, now = new Date();
    var nowLine = d === today ? '<div class="jc-av-now" style="left:' + pct(now.getHours() * 60 + now.getMinutes()) + '%" aria-hidden="true"></div>' : '';
    var h = '<div class="jc-av-tl">';
    h += '<div class="jc-av-tl-row jc-av-tl-axis"><div>Trainer</div><div class="jc-av-track">' + gridLines();
    for (var x = H0 + 1; x < H1; x += 2) h += '<span class="jc-av-hour" style="left:' + pct(x * 60) + '%">' + (x === 12 ? '12 PM' : x > 12 ? (x - 12) + ' PM' : x + ' AM') + '</span>';
    h += '</div></div>';
    data.trainers.forEach(function (t) {
        var c = cell(t.id, d); if (!c) return;
        var dis = past ? ' disabled' : '';
        h += '<div class="jc-av-tl-row"><div>' + who(t, true) + '</div><div class="jc-av-track">' + gridLines() + nowLine;
        if (c.start) {
            var a = E.mins(c.start), b = E.mins(c.end);
            h += '<button type="button" class="jc-av-bar' + (c.state === 'custom' ? ' is-custom' : '') + '" data-av-day="' + d + '" data-av-tid="' + t.id + '"' + dis
               + ' style="left:' + pct(a) + '%;width:' + (pct(b) - pct(a)) + '%" aria-label="' + esc(t.name + ': ' + E.range(c.start, c.end) + (c.state === 'custom' ? ' (this date only)' : '')) + '">'
               + esc(E.range(c.start, c.end, true)) + (c.state === 'custom' ? ' · this date only' : '') + (c.pending ? ' · time off pending' : '') + '</button>';
        } else {
            var icon = { timeoff: 'fa-umbrella-beach', blocked: 'fa-ban', off: 'fa-moon' }[c.state];
            h += '<button type="button" class="jc-av-tl-note is-' + c.state + '" data-av-day="' + d + '" data-av-tid="' + t.id + '"' + dis + '><i class="fa-solid ' + icon + '" aria-hidden="true"></i>'
               + esc({ timeoff: 'Time off', blocked: 'Unavailable', off: 'Day off' }[c.state]) + (c.reason ? ' · ' + esc(c.reason) : '') + (c.pending ? ' · time off pending' : '') + '</button>';
        }
        (c.sess || []).forEach(function (s) {
            var a = E.mins(s.s), b = s.e ? E.mins(s.e) : a + 60;
            h += '<span class="jc-av-sess' + (s.out ? ' is-out' : '') + '" style="left:' + pct(a) + '%;width:' + Math.max(0.8, pct(b) - pct(a)) + '%" title="' + esc(E.label(s.s) + ' · ' + s.m + ' · ' + s.st + (s.out ? ' · outside hours' : '')) + '"></span>';
        });
        h += '</div></div>';
    });
    // Coverage: trainers on shift for each full hour (6 AM–midnight empty = gap)
    if (data.trainers.length > 1) {
        var total = data.trainers.length;
        h += '<div class="jc-av-tl-row"><div><div class="jc-cell-text"><div class="jc-cell-name">Coverage</div><div class="jc-cell-sub">Trainers on shift each hour</div></div></div><div class="jc-av-track"><div class="jc-av-cov">';
        for (var hr = H0; hr < H1; hr++) {
            var n = 0;
            data.trainers.forEach(function (t) { var c = cell(t.id, d); if (c && c.start && E.mins(c.start) <= hr * 60 && E.mins(c.end) >= hr * 60 + 60) n++; });
            var lv = n === 0 ? (hr >= 6 ? 'is-gap' : '') : 'is-l' + Math.min(4, Math.ceil(n / total * 4));
            h += '<span class="' + lv + '" title="' + esc((hr % 12 || 12) + (hr < 12 ? ' AM' : ' PM') + ': ' + n + ' of ' + total + ' on shift') + '">' + n + '</span>';
        }
        h += '</div></div></div>';
    }
    grid.innerHTML = h + '</div>';
}

function renderMonth() {
    var r = range(), today = todayStr(), cur = parse(state.date).getMonth(), single = state.trainer && data.trainers.length === 1 ? data.trainers[0] : null;
    var h = '<div class="jc-cal-dow">' + DOW.map(function (x) { return '<div>' + x + '</div>'; }).join('') + '</div><div class="jc-cal-month jc-av-month">';
    for (var d = r[0]; d <= r[1]; d = addDays(d, 1)) {
        var other = parse(d).getMonth() !== cur, inner = '';
        if (single) {
            var c = cell(single.id, d);
            if (c) {
                inner = '<span class="jc-av-time">' + esc(timeText(c)) + '</span><span class="jc-av-tags">'
                      + (c.state !== 'working' && c.state !== 'off' ? '<span class="jc-av-tag is-' + c.state + '">' + esc(STATE_TEXT[c.state]) + '</span>' : '')
                      + (c.pending ? '<span class="jc-av-tag is-pending">Time off pending</span>' : '')
                      + (c.out ? '<span class="jc-av-tag is-warn">' + c.out + ' outside hours</span>' : '')
                      + (c.n && !c.out ? '<span class="jc-av-tag">' + c.n + ' session' + (c.n === 1 ? '' : 's') + '</span>' : '') + '</span>';
            }
        } else {
            var on = 0, off = 0, changed = 0, pend = 0, out = 0;
            data.trainers.forEach(function (t) {
                var c = cell(t.id, d); if (!c) return;
                if (c.start) on++;
                if (c.state === 'timeoff') off++;
                if (c.state === 'custom' || c.state === 'blocked') changed++;
                if (c.pending) pend++;
                out += c.out;
            });
            inner = '<span class="jc-av-mstat' + (on === 0 ? ' is-low' : '') + '"><b>' + on + '</b> / ' + data.trainers.length + ' on shift</span><span class="jc-av-tags">'
                  + (off ? '<span class="jc-av-tag is-timeoff">' + off + ' time off</span>' : '')
                  + (changed ? '<span class="jc-av-tag is-custom">' + changed + ' changed</span>' : '')
                  + (pend ? '<span class="jc-av-tag is-pending">' + pend + ' pending</span>' : '')
                  + (out ? '<span class="jc-av-tag is-warn">' + out + ' outside hours</span>' : '') + '</span>';
        }
        h += '<button type="button" class="jc-cal-day' + (other ? ' is-other' : '') + (d === today ? ' is-today' : '') + '" data-av-goto="' + d + '" aria-label="' + esc(longDate(d)) + '">'
           + '<span class="jc-cal-daynum">' + parse(d).getDate() + '</span>' + inner + '</button>';
    }
    grid.innerHTML = h + '</div>';
}

// ── Headline tiles ──────────────────────────────────────────
function loadSummary() {
    fetch('trainer_availability_ajax.php?ajax=summary').then(function (r) { return r.json(); }).then(function (d) {
        if (!d.success) return;
        var s = d.summary;
        function tile(id, valueHtml, sub, variant) {
            var el = document.getElementById(id); if (!el) return;
            el.querySelector('.jc-stat-value').innerHTML = valueHtml;
            var f = el.querySelector('.jc-stat-foot span'); if (f && sub != null) f.textContent = sub;
            if (variant) { el.classList.remove('jc-stat--warning', 'jc-stat--neutral'); el.classList.add('jc-stat--' + variant); }
        }
        tile('avStatToday', s.working_today + ' <small>/ ' + s.active + '</small>', null);
        tile('avStatHours', jcFormat.number(s.week_hours, 1) + ' <small>h</small>', null);
        tile('avStatTimeoff', String(s.timeoff_week), s.pending ? s.pending + ' request' + (s.pending === 1 ? '' : 's') + ' to review' : 'No requests waiting', s.pending ? 'warning' : 'neutral');
        tile('avStatNoHours', String(s.no_hours), s.no_hours ? 'Can’t be booked or auto-assigned' : 'Every active trainer has hours', s.no_hours ? 'warning' : 'neutral');
    }).catch(function () {});
}
function refreshAll() { load(); loadSummary(); }

// ── Saving (shared) ─────────────────────────────────────────
function banner(m, msg) {
    var b = m.querySelector('[data-av-banner]');
    b.hidden = !msg; b.querySelector('div').innerHTML = msg || '';
    if (msg) m.querySelector('.jc-modal-body').scrollTop = 0;
}
// Booked sessions the change would leave outside the hours: list them and let the BA
// choose — keep (trainer + members alerted, trainer picks new times) or cancel them.
// The choice rides along as resolve=keep|cancel (includes/session_alerts.php).
// (one document listener for the whole SPA visit — this script re-runs on every page load)
if (!window._jcAvResolveBound) {
    window._jcAvResolveBound = true;
    document.addEventListener('change', function (e) { if (e.target.name === 'avResolve') window._jcAvResolve = e.target.value; });
}
function confirmAffected(d) {
    var items = (d.affected || []).slice(0, 8).map(function (a) { return '<li><span>' + esc(a.label) + '</span>' + esc(a.member) + '</li>'; }).join('');
    var more = (d.affected || []).length > 8 ? '<li><span>…</span>and ' + (d.affected.length - 8) + ' more</li>' : '';
    window._jcAvResolve = 'keep';
    return jcConfirm({
        title: 'Booked sessions are affected', variant: 'warning', icon: 'fa-calendar-xmark', confirmText: 'Save change', cancelText: 'Go back',
        html: '<p class="jc-dialog-text">' + esc(d.message) + '</p><ul class="jc-av-affected">' + items + more + '</ul>'
            + '<fieldset class="jc-av-resolve"><legend class="jc-sr-only">What happens to these sessions</legend>'
            + '<label><input type="radio" name="avResolve" value="keep" checked><span><strong>Keep them booked</strong><small>The trainer and members get an alert. The trainer picks new times.</small></span></label>'
            + '<label><input type="radio" name="avResolve" value="cancel"><span><strong>Cancel them</strong><small>Each member is told why. The trainer books new sessions.</small></span></label>'
            + '</fieldset>'
    });
}
function post(fields, btn, m, after) {
    var fd = fields instanceof FormData ? fields : new FormData();
    if (!(fields instanceof FormData)) Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    fd.append('csrf_token', CSRF);
    jcBtnLoading(btn, true);
    return fetch('trainer_availability_ajax.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            jcBtnLoading(btn, false);
            if (d.needs_confirm) {
                return confirmAffected(d).then(function (ok) {
                    if (!ok) return;
                    fd.set('confirm', '1'); fd.set('resolve', window._jcAvResolve || 'keep'); fd.delete('csrf_token');
                    return post(fd, btn, m, after);
                });
            }
            if (!d.success) { banner(m, esc(d.message || 'Could not save. Please try again.')); return; }
            m._jcSubmitted = true;
            bootstrap.Modal.getOrCreateInstance(m).hide();
            jcToast(d.unchanged || d.affected ? d.message : d.message + ' The trainer was notified.', d.unchanged ? 'info' : (d.affected ? 'warning' : 'success'));
            if (!d.unchanged) { refreshAll(); if (after) after(d); }
        })
        .catch(function () { jcBtnLoading(btn, false); banner(m, 'Network error. Please try again.'); });
}

// ── Weekly hours editor ─────────────────────────────────────
var weekTid = 0, weekActive = true;
function trainerHead(t, extra) {
    var pic = t.photo ? '<img src="' + esc(t.photo) + '" alt="" data-initials="' + esc(t.initials) + '" onerror="jcAvatarFallback(this)">' : esc(t.initials);
    return '<span class="jc-avatar">' + pic + '</span><div class="jc-cell-text"><div class="jc-cell-name">' + esc(t.name) + '</div><div class="jc-cell-sub">' + esc(extra || t.code) + '</div></div>'
         + (t.active ? '' : '<span class="jc-badge jc-badge--inactive" style="margin-left:auto">Inactive</span>');
}
function openWeek(tid) {
    weekTid = tid;
    banner(weekModal, '');
    weekModal.querySelector('[data-av-who]').innerHTML = '<div class="jc-loading"><span class="jc-spinner" aria-hidden="true"></span>Loading…</div>';
    weekModal.querySelector('[data-av-updated]').hidden = true;
    E.set(weekEditor, {});
    var save = weekModal.querySelector('[data-av-save]'); save.disabled = true;
    bootstrap.Modal.getOrCreateInstance(weekModal).show();
    fetch('trainer_availability_ajax.php?ajax=week&trainer_id=' + encodeURIComponent(tid))
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (tid !== weekTid) return;
            if (!d.success) { weekModal.querySelector('[data-av-who]').innerHTML = ''; banner(weekModal, esc(d.message || 'Trainer not found.')); return; }
            weekActive = d.trainer.active;
            weekModal.querySelector('[data-av-who]').innerHTML = trainerHead(d.trainer);
            E.set(weekEditor, d.week);
            weekModal._jcDirty = false;
            var u = weekModal.querySelector('[data-av-updated]');
            if (d.updated) { u.textContent = 'Last set ' + jcFormat.dateTime(d.updated.at) + (d.updated.by ? ' by ' + d.updated.by : ''); u.hidden = false; }
            save.disabled = false;
        })
        .catch(function () { banner(weekModal, 'Could not load this trainer’s hours.'); });
}
weekModal.querySelector('#avWeekForm').addEventListener('submit', function () {
    var errs = E.validate(weekEditor, weekActive);
    if (errs.length) { banner(weekModal, '<strong>Please fix the following:</strong><ul>' + errs.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>'); return; }
    banner(weekModal, '');
    var fd = new FormData(this);
    fd.append('action', 'save_week'); fd.append('trainer_id', weekTid);
    post(fd, weekModal.querySelector('[data-av-save]'), weekModal);
});

// ── One date editor ─────────────────────────────────────────
var dayCtx = null;
function dayMode() { var r = dayModal.querySelector('input[name=mode]:checked'); return r ? r.value : 'regular'; }
function syncDayMode() {
    var m = dayMode();
    dayModal.querySelector('[data-av-custom]').hidden = m !== 'custom';
    dayModal.querySelector('[data-av-reason-wrap]').hidden = m === 'regular';
    dayModal.querySelector('[data-av-reason-req]').hidden = m !== 'off';
}
dayModal.querySelectorAll('input[name=mode]').forEach(function (r) { r.addEventListener('change', syncDayMode); });
function openDay(tid, date) {
    var t = data.trainers.filter(function (x) { return x.id === tid; })[0], c = cell(tid, date);
    if (!t || !c || date < todayStr()) return;
    dayCtx = { tid: tid, date: date };
    var dn = DAYS[dowIdx(date)], wk = t.week[dn];
    banner(dayModal, '');
    dayModal.querySelector('[data-av-who]').innerHTML = trainerHead(t, longDate(date));
    dayModal.querySelector('[data-av-regular]').textContent = wk ? dn + 's ' + E.range(wk.start, wk.end) : dn + 's are a day off';
    var to = dayModal.querySelector('[data-av-timeoff]'), onLeave = c.state === 'timeoff';
    to.hidden = !onLeave;
    if (onLeave) to.querySelector('div').innerHTML = '<strong>On approved time off.</strong> ' + (c.reason ? esc(c.reason) + ' — ' : '') + 'change the request in Sessions to make this date bookable.';
    dayModal.querySelector('[data-av-pending]').hidden = !c.pending || onLeave;
    var mode = c.state === 'custom' ? 'custom' : c.state === 'blocked' ? 'off' : 'regular';
    dayModal.querySelectorAll('input[name=mode]').forEach(function (r) {
        r.checked = r.value === mode;
        r.disabled = onLeave && r.value !== 'regular';
    });
    var base = c.state === 'custom' ? c : (wk || { start: '08:00', end: '17:00' });
    dayModal.querySelector('#avDayStart').value = base.start;
    dayModal.querySelector('#avDayEnd').value = base.end;
    dayModal.querySelector('#avDayReason').value = (c.state === 'custom' || c.state === 'blocked') ? (c.reason || '') : '';
    dayModal.querySelector('[data-av-by]').textContent = c.by ? 'Last changed by ' + c.by : '';
    var sl = dayModal.querySelector('[data-av-sessions]');
    if (c.sess && c.sess.length) {
        sl.innerHTML = '<div class="jc-section-title">Booked that day</div>' + jcDetail.list(c.sess.map(function (s) {
            var end = s.e || pad(Math.floor((E.mins(s.s) + 60) / 60)) + ':' + pad(E.mins(s.s) % 60);
            return '<div class="jc-detail-list-item"><span class="jc-dot ' + (s.out ? 'is-warning' : 'is-success') + '"></span><span>' + esc(E.range(s.s, end)) + ' · ' + esc(s.m) + '</span>'
                 + '<span class="jc-cell-sub">' + esc(s.out ? 'Outside hours' : s.st) + '</span></div>';
        }));
        sl.hidden = false;
    } else if (c.n) {
        sl.innerHTML = '<p class="jc-help">' + c.n + ' session' + (c.n === 1 ? '' : 's') + ' booked — open the Week or Day view for details.</p>'; sl.hidden = false;
    } else { sl.innerHTML = ''; sl.hidden = true; }
    dayModal.querySelector('[data-av-save]').disabled = onLeave && mode === 'regular' && c.state === 'timeoff' && !c.by;
    syncDayMode();
    bootstrap.Modal.getOrCreateInstance(dayModal).show();
}
dayModal.querySelector('#avDayForm').addEventListener('submit', function () {
    if (!dayCtx) return;
    var m = dayMode(), s = dayModal.querySelector('#avDayStart').value, e = dayModal.querySelector('#avDayEnd').value, reason = dayModal.querySelector('#avDayReason').value.trim();
    if (m === 'custom') { var err = E.check(s, e); if (err) { banner(dayModal, esc(err.charAt(0).toUpperCase() + err.slice(1))); return; } }
    if (m === 'off' && !reason) { banner(dayModal, 'Add a short reason so the trainer knows why.'); dayModal.querySelector('#avDayReason').focus(); return; }
    banner(dayModal, '');
    post({ action: 'save_date', trainer_id: dayCtx.tid, date: dayCtx.date, mode: m, start: s, end: e, reason: m === 'regular' ? '' : reason },
         dayModal.querySelector('[data-av-save]'), dayModal);
});

// ── Toolbar + clicks ────────────────────────────────────────
root.addEventListener('click', function (e) {
    var b;
    if ((b = e.target.closest('[data-av-edit]'))) { e.preventDefault(); openWeek(parseInt(b.getAttribute('data-av-edit'), 10)); return; }
    if ((b = e.target.closest('[data-av-day]'))) { openDay(parseInt(b.getAttribute('data-av-tid'), 10), b.getAttribute('data-av-day')); return; }
    if ((b = e.target.closest('[data-av-goto]'))) { state.view = 'day'; state.date = b.getAttribute('data-av-goto'); load(); return; }
    if ((b = e.target.closest('[data-av-view]'))) { state.view = b.getAttribute('data-av-view'); load(); return; }
    if ((b = e.target.closest('[data-av-nav]'))) {
        var step = parseInt(b.getAttribute('data-av-nav'), 10);
        if (!step) state.date = todayStr();
        else if (state.view === 'day') state.date = addDays(state.date, step);
        else if (state.view === 'week') state.date = addDays(state.date, 7 * step);
        else { var d = parse(state.date); state.date = ymd(new Date(d.getFullYear(), d.getMonth() + step, 1)); }
        load();
    }
});
root.querySelector('#avTrainer').addEventListener('change', function () { state.trainer = parseInt(this.value, 10) || 0; load(); });
// The title opens a year · month · day picker (jc-ui.js jcCalJump) — same as Sessions
if (window.jcCalJump) jcCalJump(root.querySelector('#avTitle'), { get: function () { return { date: state.date, view: state.view }; },
                                                                  pick: function (d) { state.date = d; load(); } });

load().then(function () { <?php if ($openEdit): ?>openWeek(<?= (int)$focus ?>);<?php endif; ?> });
})();
</script>
