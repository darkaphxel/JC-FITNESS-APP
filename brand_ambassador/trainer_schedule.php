<?php
// ============================================
// BRAND AMBASSADOR – TRAINER SCHEDULE
// Content-only partial (loaded via AJAX / loadContent())
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador', 'project_manager']);

$trainer_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$branch_id  = $session->getBranchId();
$db         = Database::getInstance();

// ── Trainer info ──────────────────────────────────────────────────────────────
$trainer = $db->query(
    "SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number,
            b.branch_name
     FROM   trainers t
     JOIN   users    u  ON t.user_id   = u.user_id
     LEFT JOIN branches b ON t.branch_id = b.branch_id
     WHERE  t.trainer_id = :trainer_id
       AND  t.branch_id  = :branch_id"
)
->bind(':trainer_id', $trainer_id)
->bind(':branch_id',  $branch_id)
->single();

if (!$trainer) { ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>Trainer not found or access denied.</div></div>
<?php exit(); }

// ── Week range (Mon–Sun of current week) ─────────────────────────────────────
$week_offset = isset($_GET['week']) ? (int)$_GET['week'] : 0;
$monday      = date('Y-m-d', strtotime("monday this week +{$week_offset} week"));
$sunday      = date('Y-m-d', strtotime("sunday this week +{$week_offset} week"));

// ── Sessions this week ────────────────────────────────────────────────────────
$week_sessions = $db->query(
    "SELECT s.*,
            CONCAT(mu.first_name, ' ', mu.last_name) AS member_name,
            m.member_code
     FROM   sessions s
     JOIN   members  m  ON s.member_id = m.member_id
     JOIN   users    mu ON m.user_id   = mu.user_id
     WHERE  s.trainer_id   = :trainer_id
       AND  s.session_date BETWEEN :monday AND :sunday
     ORDER  BY s.session_date, s.start_time"
)
->bind(':trainer_id', $trainer_id)
->bind(':monday',     $monday)
->bind(':sunday',     $sunday)
->resultSet();

// Index by day-of-week (1=Mon … 7=Sun)
$by_day = [];
foreach ($week_sessions as $s) {
    $dow = (int)date('N', strtotime($s['session_date']));
    $by_day[$dow][] = $s;
}

// ── All upcoming sessions (list view) ────────────────────────────────────────
$upcoming = $db->query(
    "SELECT s.*,
            CONCAT(mu.first_name, ' ', mu.last_name) AS member_name,
            m.member_code
     FROM   sessions s
     JOIN   members  m  ON s.member_id = m.member_id
     JOIN   users    mu ON m.user_id   = mu.user_id
     WHERE  s.trainer_id   = :trainer_id
       AND  s.session_date >= CURDATE()
     ORDER  BY s.session_date, s.start_time
     LIMIT  30"
)
->bind(':trainer_id', $trainer_id)
->resultSet();

// ── Stats ─────────────────────────────────────────────────────────────────────
$stats = $db->query(
    "SELECT
        COUNT(*)                                          AS total_all,
        SUM(session_date >= CURDATE())                    AS total_upcoming,
        SUM(status = 'Completed')                         AS total_completed,
        SUM(session_date = CURDATE())                     AS today_count
     FROM sessions
     WHERE trainer_id = :trainer_id"
)
->bind(':trainer_id', $trainer_id)
->single();

$days_labels = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
$tsName = html_entity_decode($trainer['first_name'] . ' ' . $trainer['last_name'], ENT_QUOTES);
$tsVariant = function ($status) {
    $s = strtolower((string)$status);
    if ($s === 'completed') return 'success';
    if ($s === 'cancelled') return 'danger';
    if ($s === 'no-show' || $s === 'in progress') return 'warning';
    return 'info';
};
$tsWeekUrl = function ($off) use ($trainer_id) { return 'trainer_schedule.php?' . http_build_query(array_filter(['id' => $trainer_id, 'week' => $off ?: null])); };
?>
<?php /* Live page: the week arrows swap the stats + week card in place (assets/js/jc-ui.js) */ ?>
<div class="jc-page" data-jc-live="ba-trainer-schedule" data-jc-url="<?= jcE(jcUrl()) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Trainer schedule</h2>
            <p class="jc-page-sub"><?= jcE($tsName) ?> · weekly sessions and upcoming appointments</p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" href="trainers.php" data-jc-nav>Back to trainers</a>
            <button type="button" class="jc-btn jc-btn--secondary" onclick="openViewTrainerModal(<?= (int)$trainer_id ?>)"><i class="fa-solid fa-eye" aria-hidden="true"></i>View profile</button>
            <a class="jc-btn jc-btn--secondary" href="trainer_availability.php?trainer=<?= (int)$trainer_id ?>&amp;edit=1" data-jc-nav><i class="fa-solid fa-clock" aria-hidden="true"></i>Working hours</a>
        </div>
    </div>

    <div class="jc-stat-grid jc-stat-grid--5" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-calendar-check', 'label' => "Today's sessions", 'value' => number_format((int)$stats['today_count']), 'variant' => 'info', 'sub' => 'Scheduled for today']) ?>
        <?= jcStat(['icon' => 'fa-calendar-days', 'label' => 'This week', 'value' => number_format(count($week_sessions)), 'variant' => 'neutral', 'sub' => date('M j', strtotime($monday)) . ' – ' . date('M j', strtotime($sunday))]) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Upcoming', 'value' => number_format((int)$stats['total_upcoming']), 'variant' => 'neutral', 'sub' => 'From today onward']) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Completed', 'value' => number_format((int)$stats['total_completed']), 'variant' => 'success', 'sub' => 'All time']) ?>
        <?= jcStat(['icon' => 'fa-dumbbell', 'label' => 'Max per day', 'value' => jcE($trainer['max_sessions_per_day'] ?? '—'), 'variant' => 'neutral', 'sub' => 'Daily capacity']) ?>
    </div>

    <section class="jc-card" data-jc-part="week">
        <div class="jc-card-header">
            <div class="jc-card-heading"><h3 class="jc-card-title">Week of <?= jcE(date('M j', strtotime($monday))) ?> – <?= jcE(date('M j, Y', strtotime($sunday))) ?></h3>
                <p class="jc-card-sub"><?= count($week_sessions) ?> session<?= count($week_sessions) === 1 ? '' : 's' ?></p></div>
            <div class="jc-card-actions">
                <?php if ($week_offset !== 0): ?><a class="jc-btn jc-btn--secondary jc-btn--sm" href="<?= jcE($tsWeekUrl(0)) ?>" data-jc-nav>This week</a><?php endif; ?>
                <a class="jc-btn jc-btn--icon" href="<?= jcE($tsWeekUrl($week_offset - 1)) ?>" data-jc-nav aria-label="Previous week" data-jc-tip="Previous week"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></a>
                <a class="jc-btn jc-btn--icon" href="<?= jcE($tsWeekUrl($week_offset + 1)) ?>" data-jc-nav aria-label="Next week" data-jc-tip="Next week"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
            </div>
        </div>
        <div class="jc-week">
            <?php for ($d = 1; $d <= 7; $d++):
                $date_str     = date('Y-m-d', strtotime($monday . ' +' . ($d - 1) . ' days'));
                $is_today     = $date_str === date('Y-m-d');
                $day_sessions = $by_day[$d] ?? [];
            ?>
            <div class="jc-week-day<?= $is_today ? ' is-today' : '' ?>">
                <div class="jc-week-head">
                    <span class="jc-week-name"><?= $days_labels[$d - 1] ?></span>
                    <span class="jc-week-date"><?= date('j', strtotime($date_str)) ?></span>
                    <?php if ($day_sessions): ?><span class="jc-badge jc-badge--neutral jc-badge--nodot"><?= count($day_sessions) ?></span><?php endif; ?>
                </div>
                <div class="jc-week-body">
                    <?php if (!$day_sessions): ?><span class="jc-week-empty">No sessions</span>
                    <?php else: foreach ($day_sessions as $s): ?>
                    <div class="jc-week-item is-<?= $tsVariant($s['status'] ?? 'Scheduled') ?>" title="<?= jcE(($s['status'] ?? 'Scheduled') . ' · ' . ($s['session_type'] ?? '')) ?>">
                        <span class="jc-week-time"><?= jcE(date('g:i A', strtotime($s['start_time']))) ?></span>
                        <span class="jc-week-who"><?= jcE(html_entity_decode($s['member_name'], ENT_QUOTES)) ?></span>
                        <?php if (!empty($s['session_type'])): ?><span class="jc-week-type"><?= jcE($s['session_type']) ?></span><?php endif; ?>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
            <?php endfor; ?>
        </div>
    </section>

    <section class="jc-card jc-table-card">
        <?= jcTableToolbar(['title' => 'Upcoming sessions', 'count' => count($upcoming), 'noun' => 'session', 'placeholder' => 'Search member or type…']) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" data-jc-table id="tsUpcomingTable" data-empty-title="No upcoming sessions" data-empty-text="Nothing is scheduled from today on." data-empty-icon="fa-calendar-days" style="--jc-table-min: 820px">
                <thead><tr><th class="jc-col-date">Date</th><th data-priority="low" style="width:116px">Day</th><th style="width:196px">Time</th><th style="width:100%">Member</th><th data-priority="mid" style="width:184px">Code</th><th data-priority="low" style="width:70%">Type</th><th class="jc-col-status">Status</th></tr></thead>
                <tbody>
                <?php foreach ($upcoming as $s): $is_today = $s['session_date'] === date('Y-m-d'); ?>
                    <tr>
                        <td class="jc-nowrap" data-sort="<?= jcE($s['session_date']) ?>"><?= $is_today ? '<span class="jc-badge jc-badge--info">Today</span>' : jcE(jcDate($s['session_date'])) ?></td>
                        <td data-priority="low"><?= jcE(date('l', strtotime($s['session_date']))) ?></td>
                        <td class="jc-nowrap" data-sort="<?= jcE($s['start_time']) ?>"><?= jcE(date('g:i A', strtotime($s['start_time']))) ?><?= !empty($s['end_time']) ? ' – ' . jcE(date('g:i A', strtotime($s['end_time']))) : '' ?></td>
                        <td><?= jcE(html_entity_decode($s['member_name'], ENT_QUOTES)) ?></td>
                        <td data-priority="mid" class="jc-nowrap"><?= jcE($s['member_code']) ?></td>
                        <td data-priority="low"><?= jcE($s['session_type'] ?? 'N/A') ?></td>
                        <td><?= jcStatusBadge($s['status'] ?? 'Scheduled') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
