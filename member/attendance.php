<?php
// ============================================
// MY ATTENDANCE - SPA COMPATIBLE
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        // fallback: instantiate if no singleton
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
$session = Session::getInstance();
$auth->requireRole(['member']);
require_once __DIR__ . '/membership_gate.php';
jcGate('page', 'Attendance');

// Check if this is an AJAX request
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
// Fragment only — a direct visit (bookmark, email link) opens it inside the portal shell.
if (!$is_ajax) {
    header('Location: dashboard.php?page=attendance');
    exit();
}

$user_id = $session->getUserId();
$db = Database::getInstance();

$member = $db->query("SELECT m.*, u.first_name, u.last_name, mp.features AS plan_features
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();
// Trains with a personal trainer: PT sessions left, or an old Premium plan (same rule as my_schedule.php)
require_once '../includes/pt_packages.php';
$is_premium = jcMemberHasTrainerAccess((int)$member['member_id']);

// ── Attendance analytics ─────────────────────────────────────
// A "visit" is a Granted Entry, paired with the next Granted Exit on the
// same day to get time spent. A member has a few hundred log rows a year,
// so everything below is computed in PHP from one query.
$logs = $db->query("SELECT access_type, access_time, status, reason_denied, gate
                    FROM attendance_logs
                    WHERE member_id = :member_id
                    ORDER BY access_time ASC, log_id ASC")
           ->bind(':member_id', $member['member_id'])
           ->resultSet();

$visits = [];   // ['in' => ts, 'out' => ts|null, 'gate' => string]
$denied = [];   // ['at' => ts, 'reason' => string, 'gate' => string]
$open   = null;
foreach ($logs as $l) {
    $ts = strtotime($l['access_time']);
    if ($l['status'] !== 'Granted') {
        $denied[] = ['at' => $ts, 'reason' => $l['reason_denied'] ?: 'Access denied', 'gate' => $l['gate']];
        continue;
    }
    if ($l['access_type'] === 'Entry') {
        if ($open) $visits[] = $open;              // previous entry never checked out
        $open = ['in' => $ts, 'out' => null, 'gate' => $l['gate']];
    } elseif ($open && date('Y-m-d', $ts) === date('Y-m-d', $open['in']) && $ts - $open['in'] <= 8 * 3600) {
        $open['out'] = $ts;
        $visits[] = $open;
        $open = null;
    }
}
if ($open) $visits[] = $open;

function at_minutes(array $v): ?int { return $v['out'] ? intdiv($v['out'] - $v['in'], 60) : null; }
function at_fmt_dur(?int $m): string {
    if ($m === null) return '—';
    if ($m < 60) return $m . 'm';
    return intdiv($m, 60) . 'h' . ($m % 60 ? ' ' . ($m % 60) . 'm' : '');
}
function at_fmt_hour_range(int $h): string {
    $a = date('g A', mktime($h, 0));
    $b = date('g A', mktime(($h + 1) % 24, 0));
    return substr($a, -2) === substr($b, -2) ? substr($a, 0, -3) . '–' . $b : $a . '–' . $b;
}

$today      = new DateTimeImmutable('today');
$now_ts     = time();
$week_start = $today->modify('monday this week');
$month_start = $today->modify('first day of this month');
// "Last 12 months" window: 53 full Mon–Sun weeks ending this week.
$win_start    = $week_start->modify('-52 weeks');
$win_start_ts = $win_start->getTimestamp();

$win_visits = array_values(array_filter($visits, fn($v) => $v['in'] >= $win_start_ts));
$win_denied = array_values(array_filter($denied, fn($d) => $d['at'] >= $win_start_ts));
$has_data   = count($visits) > 0 || count($denied) > 0;

// Per-day totals (calendar, week strip) and per-day detail (visit list)
$by_day = [];
$day_detail = [];   // 'Y-m-d' => ['visits' => [...], 'denied' => [...]]
foreach ($win_visits as $v) {
    $k = date('Y-m-d', $v['in']);
    $d = $by_day[$k] ?? ['n' => 0, 'min' => null, 'in' => $v['in']];
    $d['n']++;
    $m = at_minutes($v);
    if ($m !== null) $d['min'] = ($d['min'] ?? 0) + $m;
    $by_day[$k] = $d;
    $day_detail[$k]['visits'][] = $v;
}
foreach ($win_denied as $dn) $day_detail[date('Y-m-d', $dn['at'])]['denied'][] = $dn;
krsort($day_detail);
// Shade = time spent: <45m, 45m–1h, 1–1.5h, 1.5h+ (no check-out → lightest)
function at_level(array $d): int {
    $m = $d['min'];
    if ($m === null || $m < 45) return 1;
    return $m < 60 ? 2 : ($m < 90 ? 3 : 4);
}

// This week vs the member's own weekly target (members.workout_days)
$week_goal = max(1, min(7, (int)($member['workout_days'] ?? 3)));
$week_days = [];
for ($i = 0; $i < 7; $i++) {
    $d = $week_start->modify("+$i days");
    $k = $d->format('Y-m-d');
    $week_days[] = [
        'label'   => $d->format('D'),
        'date'    => $d,
        'visited' => isset($by_day[$k]),
        'min'     => $by_day[$k]['min'] ?? null,
        'today'   => $k === $today->format('Y-m-d'),
        'future'  => $d > $today,
    ];
}
$week_count = count(array_filter($week_days, fn($d) => $d['visited']));
$week_pct   = min(100, round($week_count / $week_goal * 100));

// Weekly streak: consecutive Mon–Sun weeks with at least one visit. This
// week only counts once it has a visit, so the streak isn't "broken" early.
$weeks_hit = [];
foreach ($visits as $v) $weeks_hit[date('Y-m-d', strtotime('monday this week', $v['in']))] = true;
$streak = 0;
$w = $week_start;
if (!isset($weeks_hit[$w->format('Y-m-d')])) $w = $w->modify('-1 week');
while (isset($weeks_hit[$w->format('Y-m-d')])) { $streak++; $w = $w->modify('-1 week'); }
$best_streak = 0; $run = 0; $prev = null;
$wk_keys = array_keys($weeks_hit);
sort($wk_keys);
foreach ($wk_keys as $k) {
    $run = ($prev && (new DateTimeImmutable($prev))->modify('+1 week')->format('Y-m-d') === $k) ? $run + 1 : 1;
    $best_streak = max($best_streak, $run);
    $prev = $k;
}

// This month vs the same stretch of last month
$pm_start  = $today->modify('first day of last month');
$pm_cut    = $pm_start->modify('+' . min((int)$today->format('j'), (int)$pm_start->format('t')) . ' days');
$month_count = count(array_filter($visits, fn($v) => $v['in'] >= $month_start->getTimestamp()));
$pm_count    = count(array_filter($visits, fn($v) => $v['in'] >= $pm_start->getTimestamp() && $v['in'] < $pm_cut->getTimestamp()));
$month_delta = $month_count - $pm_count;

// Time in the gym (visits with a recorded check-out, last 12 months)
$durations = array_values(array_filter(array_map('at_minutes', $win_visits), fn($m) => $m !== null));
$avg_stay  = $durations ? (int)round(array_sum($durations) / count($durations)) : null;
$sorted    = $durations; sort($sorted);
$median_stay = $sorted ? $sorted[intdiv(count($sorted), 2)] : null;
$longest = null;
foreach ($win_visits as $v) {
    $m = at_minutes($v);
    if ($m !== null && ($longest === null || $m > $longest['min'])) $longest = ['min' => $m, 'in' => $v['in']];
}

$total_visits = count($visits);
$first_visit  = $visits[0]['in'] ?? null;
$last_visit   = $visits ? end($visits)['in'] : null;

// "Last visit" footnote
$last_visit_note = 'Tap in to get started';
if ($last_visit) {
    $ago = (int)$today->diff(new DateTimeImmutable(date('Y-m-d', $last_visit)))->days;
    if ($ago === 0)       $last_visit_note = 'Today, ' . date('g:i A', $last_visit);
    elseif ($ago === 1)   $last_visit_note = 'Yesterday, ' . date('g:i A', $last_visit);
    elseif ($ago < 30)    $last_visit_note = $ago . ' days ago';
    elseif ($ago < 365)   $last_visit_note = ($n = intdiv($ago, 30)) . ($n === 1 ? ' month ago' : ' months ago');
    else                  $last_visit_note = 'Over a year ago';
}

// Monthly visits, current month last. Spans back to the first visit
// (6–12 months) so a newer member's chart isn't mostly empty columns.
$month_span = 12;
if ($first_visit) {
    $fv = new DateTimeImmutable(date('Y-m-01', $first_visit));
    $since = ((int)$month_start->format('Y') - (int)$fv->format('Y')) * 12 + (int)$month_start->format('n') - (int)$fv->format('n');
    $month_span = max(6, min(12, $since + 1));
}
$months = [];
for ($i = $month_span - 1; $i >= 0; $i--) $months[$month_start->modify("-$i months")->format('Y-m')] = 0;
foreach ($visits as $v) {
    $k = date('Y-m', $v['in']);
    if (isset($months[$k])) $months[$k]++;
}
// Average over complete months since the member's first visit
$avg_months = array_filter($months, fn($n, $k) => $k < $month_start->format('Y-m') && $first_visit && $k >= date('Y-m', $first_visit), ARRAY_FILTER_USE_BOTH);
$month_avg  = count($avg_months) >= 2 ? array_sum($avg_months) / count($avg_months) : null;

// Rhythm: weekday + check-in hour, last 12 months
$dow = array_fill(1, 7, 0);
$hours = [];
foreach ($win_visits as $v) {
    $dow[(int)date('N', $v['in'])]++;
    $hr = (int)date('G', $v['in']);
    $hours[$hr] = ($hours[$hr] ?? 0) + 1;
}
ksort($hours);   // ties for "busiest hour" go to the earliest
$hour_lo = $hours ? min(5, min(array_keys($hours))) : 5;
$hour_hi = $hours ? max(22, max(array_keys($hours))) : 22;
$fav_dow   = $win_visits ? array_search(max($dow), $dow) : null;
$peak_hour = $hours ? array_search(max($hours), $hours) : null;

// Visits per week since the first visit in the window
$per_week = null;
if ($win_visits) {
    $span_weeks = max(1, (int)ceil(($now_ts - max($win_visits[0]['in'], $win_start_ts)) / (7 * 86400)));
    $per_week = count($win_visits) / $span_weeks;
}

// Calendar months: current month back to the first activity (max 12)
$first_act = min($win_visits[0]['in'] ?? PHP_INT_MAX, $win_denied[0]['at'] ?? PHP_INT_MAX);
$first_act_month = $first_act === PHP_INT_MAX ? $month_start->format('Y-m') : date('Y-m', $first_act);
$cal_months = [];
for ($i = 0; $i < 12; $i++) {
    $cm = $month_start->modify("-$i months");
    $key = $cm->format('Y-m');
    $sum = ['visits' => 0, 'min' => 0, 'days' => 0, 'denied' => 0];
    foreach ($day_detail as $dk => $dd) {
        if (strncmp($dk, $key, 7) !== 0) continue;
        $sum['visits'] += count($dd['visits'] ?? []);
        $sum['days']   += !empty($dd['visits']) ? 1 : 0;
        $sum['denied'] += count($dd['denied'] ?? []);
        $sum['min']    += $by_day[$dk]['min'] ?? 0;
    }
    $cal_months[$key] = ['start' => $cm] + $sum;
    if ($key <= $first_act_month) break;
}
$cal_months = array_reverse($cal_months, true);

// Day-track axis for the visit list (whole hours), wide enough for every
// check-in, check-out and denied tap in the window
$track_lo = $hour_lo;
$track_hi = $hour_hi + 1;
foreach ($win_visits as $v) if ($v['out']) $track_hi = max($track_hi, (int)date('G', $v['out']) + 1);
foreach ($win_denied as $dn) {
    $track_lo = min($track_lo, (int)date('G', $dn['at']));
    $track_hi = max($track_hi, (int)date('G', $dn['at']) + 1);
}
$track_hi = min(24, $track_hi);
function at_track_pct(int $ts, int $lo, int $hi): float {
    $min = (int)date('G', $ts) * 60 + (int)date('i', $ts);
    return round(max(0, min(100, ($min - $lo * 60) / (($hi - $lo) * 60) * 100)), 2);
}

$unread_count = getUnreadCount($user_id);

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

// If AJAX request, only return content area
if ($is_ajax) {
    $sched_tab = 'attendance';
    $sched_sessions_locked = !$is_premium && !jcMemberHadPt((int)$member['member_id']);   // same rule as my_schedule.php
    include __DIR__ . '/schedule_tabs_widget.php';
?>
<?php
$plural = fn(int $n, string $w) => $n . ' ' . $w . ($n === 1 ? '' : 's');
$dow_names = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$today_key = $today->format('Y-m-d');

// Column chart (trends row). HTML bars so they pick up the page's theme
// tokens; each column is a focusable hover target, and a table twin sits
// next to it for exact numbers.
function at_nice_scale(int $max): array {
    foreach ([1, 2, 5, 10, 20, 25, 50, 100, 200, 500, 1000] as $step) {
        if ($max / $step <= 4) break;
    }
    return [max($step, (int)ceil($max / $step) * $step), $step];
}
function at_columns(array $items, string $aria, string $col, ?float $avg = null, int $height = 150): void {
    [$top, $step] = at_nice_scale(max(1, max(array_column($items, 'value'))));
    $n = count($items);
    ?>
    <div class="at-chart" data-at-view="chart">
        <div class="at-plot" style="height:<?= $height ?>px">
            <div class="at-area">
                <?php for ($t = 0; $t <= $top; $t += $step): ?>
                <div class="at-gl" style="bottom:<?= round($t / $top * 100, 2) ?>%"><span><?= $t ?></span></div>
                <?php endfor; ?>
                <div class="at-cols" role="list" aria-label="<?= h($aria) ?>" style="grid-template-columns:repeat(<?= $n ?>,minmax(0,1fr))">
                    <?php foreach ($items as $it): ?>
                    <div class="at-col<?= !empty($it['hi']) ? ' hi' : '' ?>" role="listitem" tabindex="0"
                         data-tip-v="<?= h($it['tip_v']) ?>" data-tip-l="<?= h($it['tip_l']) ?>"
                         aria-label="<?= h($it['tip_l'] . ': ' . $it['tip_v']) ?>">
                        <div class="at-bar" style="height:<?= round($it['value'] / $top * 100, 2) ?>%">
                            <?php if (!empty($it['cap'])): ?><span class="at-cap"><?= (int)$it['value'] ?></span><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($avg !== null && $avg > 0): ?>
                <div class="at-avg" style="bottom:<?= round($avg / $top * 100, 2) ?>%" aria-hidden="true"></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="at-xaxis" aria-hidden="true" style="grid-template-columns:repeat(<?= $n ?>,minmax(0,1fr))">
            <?php foreach ($items as $it): ?><span><?= h($it['axis']) ?></span><?php endforeach; ?>
        </div>
    </div>
    <div class="at-table-wrap" data-at-view="table" hidden>
        <table class="at-table">
            <thead><tr><th scope="col"><?= h($col) ?></th><th scope="col">Visits</th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr<?= !empty($it['hi']) ? ' class="hi"' : '' ?>><td><?= h($it['tip_l']) ?></td><td><?= (int)$it['value'] ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}
function at_view_toggle(): void { ?>
    <button type="button" class="at-iconbtn" data-at-toggle aria-pressed="false" title="Show as table" aria-label="Show as table">
        <i class="fas fa-table-list"></i>
    </button>
<?php }
function at_time_range(array $v): string {
    return date('g:i A', $v['in']) . ' – ' . ($v['out'] ? date('g:i A', $v['out']) : 'no check-out');
}

// ── Hero copy ──
$week_left = max(0, $week_goal - $week_count);
if ($week_count >= $week_goal)  { $hero_title = 'Weekly goal reached — nice work!'; }
elseif ($week_count === 0)      { $hero_title = 'No gym visits yet this week'; }
else                            { $hero_title = $plural($week_left, 'more visit') . ' to hit your weekly goal'; }
$ring_r = 52; $ring_c = 2 * M_PI * $ring_r;
$month_sub = function (array $cm) use ($plural): string {
    if (!$cm['visits'] && !$cm['denied']) return 'No gym visits this month';
    $s = $plural($cm['visits'], 'visit');
    if ($cm['min']) $s .= ' · ' . at_fmt_dur($cm['min']) . ' in the gym';
    if ($cm['denied']) $s .= ' · ' . $plural($cm['denied'], 'denied tap');
    return $s;
};
?>
<div class="at-root" id="atRoot">

    <!-- ===== This week (hero) ===== -->
    <section class="at-hero" aria-label="This week">
        <div class="at-ring" role="img" aria-label="<?= $week_count ?> of <?= $week_goal ?> visit days this week">
            <svg viewBox="0 0 120 120" aria-hidden="true">
                <circle class="trk" cx="60" cy="60" r="<?= $ring_r ?>"/>
                <circle class="val" cx="60" cy="60" r="<?= $ring_r ?>"
                        stroke-dasharray="<?= round($ring_c, 2) ?>"
                        stroke-dashoffset="<?= round($ring_c * (1 - $week_pct / 100), 2) ?>"/>
            </svg>
            <div class="at-ring-txt"><b><?= $week_count ?></b><span>of <?= $week_goal ?> days</span></div>
        </div>

        <div class="at-hero-main">
            <div class="at-eyebrow">This week · <?= $week_start->format('M j') ?> – <?= $week_start->modify('+6 days')->format('M j') ?></div>
            <h3 class="at-hero-title"><?= h($hero_title) ?></h3>
            <div class="at-hero-sub">
                Goal: <?= $plural($week_goal, 'day') ?> a week
                <a href="profile.php" class="at-hero-link" onclick="if(window.loadContent&&document.getElementById('content-area')){loadContent('profile.php','My Profile');return false;}">Change</a>
            </div>
        </div>

        <div class="at-week" role="list" aria-label="Visits this week">
            <?php foreach ($week_days as $d):
                $cls = ($d['visited'] ? ' on' : '') . ($d['today'] ? ' today' : '') . ($d['future'] ? ' fut' : '');
                $note = $d['visited'] ? ($d['min'] !== null ? at_fmt_dur($d['min']) : 'Visited') : ($d['today'] ? 'Today' : ($d['future'] ? '' : '—')); ?>
            <div role="listitem" class="at-day<?= $cls ?>"
                 aria-label="<?= h($d['date']->format('l, M j') . ($d['visited'] ? ': visited' : ($d['future'] ? '' : ': no visit'))) ?>">
                <span class="dn"><?= h($d['label']) ?></span>
                <span class="dot"><?= $d['date']->format('j') ?><?php if ($d['visited']): ?><i class="fas fa-check chk"></i><?php endif; ?></span>
                <span class="dm"><?= h($note) ?></span>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="at-streak">
            <div class="at-streak-ico"><i class="fas fa-fire-flame-curved"></i></div>
            <div class="at-streak-v"><?= $streak ?><small><?= $streak === 1 ? 'week' : 'weeks' ?></small></div>
            <div class="at-streak-l">Weekly streak</div>
            <div class="at-streak-best"><i class="fas fa-trophy"></i> Best <?= $plural($best_streak, 'week') ?></div>
        </div>
    </section>

<?php if (!$has_data): ?>
    <section class="at-card at-empty">
        <div class="at-empty-ico"><i class="fas fa-id-card"></i></div>
        <h3>No gym visits yet</h3>
        <p>Tap your RFID card at the gate and your visits, streaks and training patterns will show up here.</p>
    </section>
<?php else: ?>

    <!-- ===== KPI tiles ===== -->
    <div class="at-kpis">
        <div class="at-kpi">
            <div class="at-kpi-top"><span>Visits this month</span><i class="fas fa-calendar-check"></i></div>
            <div class="at-kpi-v"><?= $month_count ?></div>
            <div class="at-kpi-foot">
                <?php if ($month_delta > 0): ?>
                    <span class="at-delta up"><i class="fas fa-arrow-up"></i><?= $month_delta ?></span>
                <?php elseif ($month_delta < 0): ?>
                    <span class="at-delta down"><i class="fas fa-arrow-down"></i><?= abs($month_delta) ?></span>
                <?php else: ?>
                    <span class="at-delta flat"><i class="fas fa-equals"></i>0</span>
                <?php endif; ?>
                vs same time last month
            </div>
        </div>
        <div class="at-kpi">
            <div class="at-kpi-top"><span>Avg. time per visit</span><i class="fas fa-stopwatch"></i></div>
            <div class="at-kpi-v"><?= h(at_fmt_dur($avg_stay)) ?></div>
            <div class="at-kpi-foot"><?= $durations ? 'From ' . $plural(count($durations), 'check-out') : 'No check-outs recorded yet' ?></div>
        </div>
        <div class="at-kpi">
            <div class="at-kpi-top"><span>Total visits</span><i class="fas fa-dumbbell"></i></div>
            <div class="at-kpi-v"><?= number_format($total_visits) ?></div>
            <div class="at-kpi-foot"><?= $first_visit ? 'Since ' . date('M Y', $first_visit) : 'No visits yet' ?></div>
        </div>
        <div class="at-kpi">
            <div class="at-kpi-top"><span>Last visit</span><i class="fas fa-clock-rotate-left"></i></div>
            <div class="at-kpi-v"><?= $last_visit ? date('M j', $last_visit) : '—' ?></div>
            <div class="at-kpi-foot"><?= h($last_visit_note) ?></div>
        </div>
    </div>

    <div class="at-bento">
        <!-- ===== Month calendar ===== -->
        <section class="at-card at-s8 at-cal" data-at-cal>
            <div class="at-card-head">
                <div>
                    <h3 class="at-card-title" data-at-cal-title></h3>
                    <p class="at-card-sub" data-at-cal-sub></p>
                </div>
                <div class="at-calnav">
                    <button type="button" class="at-iconbtn" data-at-cal-go="-1" aria-label="Previous month"><i class="fas fa-chevron-left"></i></button>
                    <button type="button" class="at-textbtn" data-at-cal-go="last">This month</button>
                    <button type="button" class="at-iconbtn" data-at-cal-go="1" aria-label="Next month"><i class="fas fa-chevron-right"></i></button>
                </div>
            </div>
            <div class="at-cal-dow" aria-hidden="true"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div>
            <?php $last_key = array_key_last($cal_months);
            foreach ($cal_months as $mk => $cm):
                $m0 = $cm['start'];
                $grid_start = $m0->modify('monday this week');
                $m_end = $m0->modify('last day of this month');
                $grid_end = $m_end->modify('sunday this week'); ?>
            <div class="at-cal-grid" data-at-month="<?= $mk ?>" data-title="<?= $m0->format('F Y') ?>" data-sub="<?= h($month_sub($cm)) ?>"<?= $mk === $last_key ? '' : ' hidden' ?>>
                <?php for ($d = $grid_start; $d <= $grid_end; $d = $d->modify('+1 day')):
                    if ($d->format('m') !== $m0->format('m')) { echo '<span class="at-cd out" aria-hidden="true"></span>'; continue; }
                    $k = $d->format('Y-m-d');
                    $dd = $day_detail[$k] ?? [];
                    $vs = $dd['visits'] ?? []; $dn = $dd['denied'] ?? [];
                    $fut = $d > $today;
                    $lvl = $vs ? at_level($by_day[$k]) : 0;
                    if ($vs) {
                        $bd = $by_day[$k];
                        $tv = ($bd['n'] > 1 ? $bd['n'] . ' visits · ' : '') . ($bd['min'] !== null ? at_fmt_dur($bd['min']) . ' at the gym' : 'Visited · no check-out');
                        $tl = $d->format('D, M j') . ' · ' . implode(', ', array_map('at_time_range', $vs));
                    } else {
                        $tv = $dn ? 'Entry denied' : ($fut ? '' : 'No visit');
                        $tl = $d->format('D, M j');
                    }
                    if ($dn) $tl .= ' · denied ' . date('g:i A', $dn[0]['at']);
                    $clickable = $vs || $dn; ?>
                <div class="at-cd l<?= $lvl ?><?= $k === $today_key ? ' today' : '' ?><?= $fut ? ' fut' : '' ?>"
                     <?php if (!$fut): ?>data-tip-v="<?= h($tv) ?>" data-tip-l="<?= h($tl) ?>"<?php endif; ?>
                     <?php if ($clickable): ?>role="button" tabindex="0" data-at-goto="<?= $k ?>" aria-label="<?= h($tl . ': ' . $tv) ?>"<?php endif; ?>>
                    <span class="n"><?= $d->format('j') ?></span>
                    <?php if ($vs): ?><span class="m"><?= $by_day[$k]['min'] !== null ? h(at_fmt_dur($by_day[$k]['min'])) : '—' ?></span><?php endif; ?>
                    <?php if ($dn): ?><span class="x" title="Denied tap"><i class="fas fa-xmark"></i></span><?php endif; ?>
                </div>
                <?php endfor; ?>
            </div>
            <?php endforeach; ?>
            <div class="at-legend" aria-label="Legend">
                <span class="at-key"><i class="sw at-cd l1"></i>Under 45m</span>
                <span class="at-key"><i class="sw at-cd l2"></i>45m–1h</span>
                <span class="at-key"><i class="sw at-cd l3"></i>1h–1.5h</span>
                <span class="at-key"><i class="sw at-cd l4"></i>1.5h+</span>
                <span class="at-key"><span class="x-key"><i class="fas fa-xmark"></i></span>Denied tap</span>
            </div>
        </section>

        <!-- ===== Rhythm ===== -->
        <section class="at-card at-s4 at-rhythm">
            <div class="at-card-head">
                <div>
                    <h3 class="at-card-title">Your rhythm</h3>
                    <p class="at-card-sub">Patterns from the last 12 months</p>
                </div>
            </div>
            <ul class="at-facts">
                <li>
                    <span class="at-fact-ico"><i class="fas fa-star"></i></span>
                    <span class="at-fact-l">Favorite day</span>
                    <span class="at-fact-v"><?= $fav_dow ? $dow_names[$fav_dow] : '—' ?><small><?= $fav_dow ? $plural($dow[$fav_dow], 'visit') : 'Not enough data' ?></small></span>
                </li>
                <li>
                    <span class="at-fact-ico"><i class="fas fa-sun"></i></span>
                    <span class="at-fact-l">Usual check-in</span>
                    <span class="at-fact-v"><?= $peak_hour !== null ? at_fmt_hour_range($peak_hour) : '—' ?><small><?= $peak_hour !== null ? $plural($hours[$peak_hour], 'check-in') : 'Not enough data' ?></small></span>
                </li>
                <li>
                    <span class="at-fact-ico"><i class="fas fa-hourglass-half"></i></span>
                    <span class="at-fact-l">Typical stay</span>
                    <span class="at-fact-v"><?= h(at_fmt_dur($median_stay)) ?><small>Median visit</small></span>
                </li>
                <li>
                    <span class="at-fact-ico"><i class="fas fa-chart-simple"></i></span>
                    <span class="at-fact-l">Visits per week</span>
                    <span class="at-fact-v"><?= $per_week !== null ? rtrim(rtrim(number_format($per_week, 1), '0'), '.') : '—' ?><small>Goal: <?= $week_goal ?></small></span>
                </li>
                <li>
                    <span class="at-fact-ico"><i class="fas fa-medal"></i></span>
                    <span class="at-fact-l">Longest session</span>
                    <span class="at-fact-v"><?= $longest ? h(at_fmt_dur($longest['min'])) : '—' ?><small><?= $longest ? date('M j, Y', $longest['in']) : 'No check-outs yet' ?></small></span>
                </li>
                <li>
                    <?php $dcount = count($win_denied); ?>
                    <span class="at-fact-ico <?= $dcount ? 'bad' : 'good' ?>"><i class="fas <?= $dcount ? 'fa-ban' : 'fa-shield-halved' ?>"></i></span>
                    <span class="at-fact-l">Denied taps</span>
                    <span class="at-fact-v"><?= $dcount ?: 'None' ?><small><?= $dcount ? h(end($win_denied)['reason']) : 'All taps went through' ?></small></span>
                </li>
            </ul>
        </section>
    </div>

    <!-- ===== Visits for the selected month (day tracks) ===== -->
    <section class="at-card">
        <div class="at-card-head">
            <div>
                <h3 class="at-card-title">Visits</h3>
                <p class="at-card-sub" data-at-list-sub></p>
            </div>
        </div>
        <div class="at-vl-axis" aria-hidden="true">
            <span></span><span></span>
            <div class="at-axis">
                <?php for ($hh = (int)ceil($track_lo / 3) * 3; $hh <= $track_hi; $hh += 3): ?>
                <span style="left:<?= round(($hh - $track_lo) / ($track_hi - $track_lo) * 100, 2) ?>%"><?= date('ga', mktime($hh % 24, 0)) ?></span>
                <?php endfor; ?>
            </div>
            <span></span>
        </div>
        <?php foreach ($cal_months as $mk => $cm):
            $mdays = array_filter($day_detail, fn($k) => strncmp($k, $mk, 7) === 0, ARRAY_FILTER_USE_KEY); ?>
        <div class="at-vl" data-at-hmonth="<?= $mk ?>" data-sub="<?= h($cm['start']->format('F Y') . ' · ' . $plural($cm['visits'], 'visit')) ?>"<?= $mk === $last_key ? '' : ' hidden' ?>>
            <?php if (!$mdays):
                // Nearest earlier month that has activity, to jump back to
                $jump = null;
                foreach (array_reverse($cal_months, true) as $jk => $jm) {
                    if ($jk < $mk && ($jm['visits'] || $jm['denied'])) { $jump = $jm['start']; break; }
                } ?>
                <div class="at-vl-empty">
                    <span><i class="fas fa-calendar-xmark"></i>No gym visits in <?= $cm['start']->format('F') ?></span>
                    <?php if ($jump): ?>
                    <button type="button" class="at-textbtn" data-at-cal-jump="<?= $jump->format('Y-m') ?>">
                        <i class="fas fa-arrow-left" style="margin-right:6px"></i>Go to <?= $jump->format('F Y') ?>
                    </button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php foreach ($mdays as $k => $dd):
                $dt = new DateTimeImmutable($k);
                $vs = $dd['visits'] ?? []; $dn = $dd['denied'] ?? [];
                $mins = $by_day[$k]['min'] ?? null;
                $open = array_filter($vs, fn($v) => !$v['out']); ?>
            <div class="at-vr<?= $vs ? '' : ' denied' ?>" data-at-day="<?= $k ?>">
                <div class="at-date<?= $k === $today_key ? ' today' : '' ?>"><span><?= strtoupper($dt->format('D')) ?></span><b><?= $dt->format('j') ?></b></div>
                <div class="at-vinfo">
                    <?php if ($vs): ?>
                        <div class="at-vtime"><?= h(implode(', ', array_map('at_time_range', $vs))) ?></div>
                        <div class="at-vmeta">
                            <span><i class="fas fa-location-dot"></i><?= h($vs[0]['gate'] ?: 'Gym entrance') ?></span>
                            <?php if ($open): ?><span class="warn"><i class="fas fa-circle-exclamation"></i>Check-out not recorded</span><?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="at-vtime bad">Entry denied</div>
                    <?php endif; ?>
                    <?php foreach ($dn as $x): ?>
                        <div class="at-vmeta bad"><span><i class="fas fa-circle-xmark"></i>Denied at <?= date('g:i A', $x['at']) ?> · <?= h($x['reason']) ?></span></div>
                    <?php endforeach; ?>
                </div>
                <div class="at-track" aria-hidden="true">
                    <?php for ($hh = (int)ceil($track_lo / 3) * 3; $hh < $track_hi; $hh += 3): if ($hh === $track_lo) continue; ?>
                        <i class="tk" style="left:<?= round(($hh - $track_lo) / ($track_hi - $track_lo) * 100, 2) ?>%"></i>
                    <?php endfor; ?>
                    <?php foreach ($vs as $v):
                        $a = at_track_pct($v['in'], $track_lo, $track_hi);
                        if ($v['out']): $b = at_track_pct($v['out'], $track_lo, $track_hi); ?>
                        <span class="seg" style="left:<?= $a ?>%;width:<?= max(1.2, $b - $a) ?>%"></span>
                        <?php else: ?>
                        <span class="seg open" style="left:<?= $a ?>%"></span>
                    <?php endif; endforeach; ?>
                    <?php foreach ($dn as $x): ?>
                        <span class="dn" style="left:<?= at_track_pct($x['at'], $track_lo, $track_hi) ?>%"><i class="fas fa-xmark"></i></span>
                    <?php endforeach; ?>
                </div>
                <div class="at-vdur">
                    <?php if ($vs && $mins !== null): ?><b><?= h(at_fmt_dur($mins)) ?></b><small><?= count($vs) > 1 ? count($vs) . ' visits' : 'in the gym' ?></small>
                    <?php elseif ($vs): ?><b class="muted">—</b><small>no check-out</small>
                    <?php else: ?><span class="at-pill bad">Denied</span><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </section>

    <!-- ===== Trends ===== -->
    <div class="at-bento at-trends">
        <section class="at-card at-s4">
            <div class="at-card-head">
                <div>
                    <h3 class="at-card-title">Visits per month</h3>
                    <div class="at-keys">
                        <span class="at-key"><i class="sw accent"></i>This month</span>
                        <?php if ($month_avg !== null): ?><span class="at-key"><i class="sw line"></i>Avg <?= round($month_avg, 1) ?></span><?php endif; ?>
                    </div>
                </div>
                <?php at_view_toggle(); ?>
            </div>
            <?php
            $month_items = [];
            $cur_key  = $month_start->format('Y-m');
            $best_key = array_search(max($months), $months);   // label the best month once
            foreach ($months as $k => $n) {
                $dt = DateTimeImmutable::createFromFormat('!Y-m', $k);
                $is_cur = $k === $cur_key;
                $month_items[] = [
                    'value' => $n, 'axis' => $dt->format('M'),
                    'tip_v' => $plural($n, 'visit') . ($is_cur ? ' so far' : ''),
                    'tip_l' => $dt->format('F Y'),
                    'hi' => $is_cur, 'cap' => $is_cur || ($k === $best_key && $n > 0),
                ];
            }
            at_columns($month_items, 'Visits per month, last ' . count($months) . ' months', 'Month', $month_avg);
            ?>
        </section>

        <section class="at-card at-s4">
            <div class="at-card-head">
                <div>
                    <h3 class="at-card-title">Busiest days</h3>
                    <div class="at-keys"><span class="at-key"><i class="sw accent"></i>Your top day</span></div>
                </div>
                <?php at_view_toggle(); ?>
            </div>
            <?php
            $dow_items = [];
            foreach ($dow as $i => $n) {
                $name = $dow_names[$i];
                $dow_items[] = ['value' => $n, 'axis' => substr($name, 0, 3), 'tip_v' => $plural($n, 'visit'), 'tip_l' => $name . 's', 'hi' => $i === $fav_dow, 'cap' => $i === $fav_dow];
            }
            at_columns($dow_items, 'Visits per day of the week, last 12 months', 'Day');
            ?>
        </section>

        <section class="at-card at-s4">
            <div class="at-card-head">
                <div>
                    <h3 class="at-card-title">Check-in times</h3>
                    <div class="at-keys"><span class="at-key"><i class="sw accent"></i>Your busiest hour</span></div>
                </div>
                <?php at_view_toggle(); ?>
            </div>
            <?php
            $hour_items = [];
            for ($hh = $hour_lo; $hh <= $hour_hi; $hh++) {
                $n = $hours[$hh] ?? 0;
                $hour_items[] = ['value' => $n, 'axis' => $hh % 6 === 0 ? date('ga', mktime($hh, 0)) : '', 'tip_v' => $plural($n, 'check-in'), 'tip_l' => at_fmt_hour_range($hh), 'hi' => $hh === $peak_hour, 'cap' => $hh === $peak_hour];
            }
            at_columns($hour_items, 'Check-ins by hour of day, last 12 months', 'Time');
            ?>
        </section>
    </div>
<?php endif; ?>
</div>

<style>
.at-root {
    /* Calendar shade ramp (validated one-hue ramp) + the text ink that reads on each step */
    --at-l1: #f68a96; --at-l2: #e8505f; --at-l3: #c9283a; --at-l4: #8f1524;
    --at-ink1: #6b0f1a; --at-ink2: #fff; --at-ink3: #fff; --at-ink4: #fff;
    --at-accent: #dc3545; --at-muted-bar: #9aa2ab;
    display: flex; flex-direction: column; gap: 20px;
}
[data-theme="dark"] .at-root {
    --at-l1: #aa3441; --at-l2: #d63c4b; --at-l3: #f2616d; --at-l4: #ff9aa3;
    --at-ink1: #fff; --at-ink2: #fff; --at-ink3: #3d0a10; --at-ink4: #3d0a10;
    --at-accent: #e8505f; --at-muted-bar: #6b7480;
}

/* ---------- Hero ---------- */
.at-hero {
    position: relative; overflow: hidden; isolation: isolate;
    display: grid; grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "ring main streak" "ring week streak";
    align-items: center; column-gap: 28px; row-gap: 16px;
    padding: 24px 28px; border-radius: 20px; color: #fff;
    background: radial-gradient(120% 140% at 100% 0%, #ff6b7a 0%, rgba(255,107,122,0) 45%),
                linear-gradient(135deg, #dc3545 0%, #b81f30 60%, #8f1524 100%);
    box-shadow: 0 14px 32px -14px rgba(220,53,69,.55);
}
.at-hero::after {
    content: ''; position: absolute; right: -60px; bottom: -90px; width: 260px; height: 260px; z-index: -1;
    border-radius: 50%; border: 38px solid rgba(255,255,255,.06); pointer-events: none;
}
.at-ring { grid-area: ring; position: relative; width: 124px; height: 124px; }
.at-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
.at-ring circle { fill: none; stroke-width: 10; }
.at-ring .trk { stroke: rgba(255,255,255,.22); }
.at-ring .val { stroke: #fff; stroke-linecap: round; transition: stroke-dashoffset .8s ease; }
.at-ring-txt { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1; }
.at-ring-txt b { font-size: 36px; font-weight: 800; letter-spacing: -1px; }
.at-ring-txt span { font-size: 11.5px; font-weight: 600; opacity: .85; margin-top: 4px; }
.at-hero-main { grid-area: main; min-width: 0; align-self: end; }
.at-eyebrow { font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; opacity: .8; }
.at-hero-title { font-size: 22px; font-weight: 800; margin: 4px 0 2px; line-height: 1.25; color: #fff; }
.at-hero-sub { font-size: 13px; opacity: .9; }
.at-hero-link { color: #fff; font-weight: 700; margin-left: 6px; text-decoration: underline; text-underline-offset: 3px; }
.at-hero-link:hover { color: #fff; opacity: .85; }

.at-week { grid-area: week; align-self: start; display: grid; grid-template-columns: repeat(7, minmax(0, 52px)); gap: 6px; }
.at-day { display: flex; flex-direction: column; align-items: center; gap: 5px; min-width: 0; }
.at-day .dn { font-size: 10.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; opacity: .75; }
.at-day .dot {
    position: relative; width: 38px; height: 38px; border-radius: 12px;
    display: flex; align-items: center; justify-content: center;
    font-size: 14px; font-weight: 800; color: rgba(255,255,255,.8);
    background: rgba(255,255,255,.12); border: 1.5px solid transparent;
    transition: transform .15s ease;
}
.at-day.on .dot { background: #fff; color: #c82333; box-shadow: 0 6px 14px -6px rgba(0,0,0,.4); }
.at-day .chk {
    position: absolute; top: -5px; right: -5px; width: 16px; height: 16px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center; font-size: 8px;
    background: #16a34a; color: #fff; box-shadow: 0 0 0 2px #c82333;
}
.at-day.today .dot { border-color: #fff; color: #fff; }
.at-day.today.on .dot { color: #c82333; }
.at-day.fut .dot { background: transparent; border: 1.5px dashed rgba(255,255,255,.3); color: rgba(255,255,255,.45); }
.at-day .dm { font-size: 10.5px; font-weight: 600; opacity: .85; white-space: nowrap; min-height: 13px; }
.at-day.today .dn, .at-day.today .dm { opacity: 1; }
.at-streak {
    grid-area: streak; min-width: 160px;
    padding: 16px 18px; border-radius: 16px;
    background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.2);
    backdrop-filter: blur(6px);
}
.at-streak-ico { width: 34px; height: 34px; border-radius: 10px; background: #fff; color: #f97316; display: flex; align-items: center; justify-content: center; font-size: 15px; margin-bottom: 10px; }
.at-streak-v { font-size: 30px; font-weight: 800; line-height: 1; letter-spacing: -.5px; }
.at-streak-v small { font-size: 13px; font-weight: 700; margin-left: 5px; opacity: .85; letter-spacing: 0; }
.at-streak-l { font-size: 12px; font-weight: 600; opacity: .85; margin-top: 4px; }
.at-streak-best { font-size: 11.5px; margin-top: 10px; padding-top: 10px; border-top: 1px solid rgba(255,255,255,.2); opacity: .9; white-space: nowrap; }
.at-streak-best i { margin-right: 4px; color: #fde68a; }

/* ---------- KPI tiles ---------- */
.at-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.at-kpi {
    background: var(--surface); border: 1px solid var(--border); border-radius: 16px;
    padding: 18px 20px; box-shadow: 0 1px 2px rgba(16,24,40,.04);
    transition: transform .15s ease, box-shadow .15s ease;
}
.at-kpi:hover { transform: translateY(-2px); box-shadow: 0 8px 20px -10px rgba(0,0,0,.18); }
.at-kpi-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
.at-kpi-top i { width: 32px; height: 32px; border-radius: 10px; display: flex; align-items: center; justify-content: center; background: var(--red-soft); color: var(--red); font-size: 13px; flex-shrink: 0; }
.at-kpi-v { font-size: 30px; font-weight: 800; color: var(--text); line-height: 1.1; margin: 8px 0 6px; letter-spacing: -.5px; }
.at-kpi-foot { font-size: 12px; color: var(--text-muted); display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.at-delta { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 20px; font-weight: 700; font-size: 11.5px; }
.at-delta i { font-size: 9.5px; }
.at-delta.up   { background: var(--success-soft, #f0fdf4); color: var(--success, #198754); }
.at-delta.down { background: var(--red-soft); color: var(--red); }
.at-delta.flat { background: var(--surface-2); color: var(--text-muted); }

/* ---------- Cards ---------- */
.at-bento { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 20px; }
.at-s8 { grid-column: span 8; } .at-s4 { grid-column: span 4; }
.at-card {
    background: var(--surface); border: 1px solid var(--border); border-radius: 18px;
    padding: 20px 22px 22px; box-shadow: 0 1px 2px rgba(16,24,40,.04); min-width: 0;
}
.at-card-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
.at-card-head > div:first-child { flex: 1 1 0; min-width: 0; }
.at-card-title { font-size: 15.5px; font-weight: 700; color: var(--text); margin: 0 0 3px; }
.at-card-sub { font-size: 12.5px; color: var(--text-muted); margin: 0; }
.at-keys { display: flex; flex-wrap: wrap; gap: 4px 14px; margin-top: 4px; }
.at-key { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--text-muted); white-space: nowrap; }
.at-key .sw { display: inline-block; width: 10px; height: 10px; border-radius: 3px; }
.at-key .sw.accent { background: var(--at-accent); }
.at-key .sw.line   { height: 0; width: 14px; border-radius: 0; border-top: 2px solid var(--text-muted); }
.at-iconbtn, .at-textbtn {
    height: 34px; border-radius: 10px; flex-shrink: 0;
    border: 1px solid var(--border); background: var(--surface); color: var(--text-muted);
    display: inline-flex; align-items: center; justify-content: center; cursor: pointer;
    font-size: 12.5px; font-weight: 600; font-family: inherit;
    transition: background .15s ease, color .15s ease, opacity .15s ease;
}
.at-iconbtn { width: 34px; }
.at-textbtn { padding: 0 12px; }
.at-iconbtn:hover:not(:disabled), .at-textbtn:hover:not(:disabled) { background: var(--surface-2); color: var(--text); }
.at-iconbtn:disabled { opacity: .35; cursor: default; }
.at-iconbtn[aria-pressed="true"] { background: var(--red-soft); color: var(--red); border-color: transparent; }
.at-iconbtn:focus-visible, .at-textbtn:focus-visible, .at-col:focus-visible, .at-cd:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }

/* ---------- Month calendar ---------- */
.at-calnav { display: flex; gap: 6px; }
.at-cal-dow, .at-cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 6px; }
.at-cal-dow { margin-bottom: 6px; }
.at-cal-dow span { font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .06em; padding-left: 4px; }
.at-cd {
    position: relative; height: 60px; border-radius: 12px; padding: 8px 10px;
    display: flex; flex-direction: column; justify-content: space-between;
    background: var(--surface-2); color: var(--text-muted);
    transition: transform .15s ease, box-shadow .15s ease;
}
.at-cd .n { font-size: 13px; font-weight: 700; line-height: 1; }
.at-cd .m { font-size: 11.5px; font-weight: 700; line-height: 1; white-space: nowrap; font-variant-numeric: tabular-nums; }
.at-cd.l1 { background: var(--at-l1); color: var(--at-ink1); }
.at-cd.l2 { background: var(--at-l2); color: var(--at-ink2); }
.at-cd.l3 { background: var(--at-l3); color: var(--at-ink3); }
.at-cd.l4 { background: var(--at-l4); color: var(--at-ink4); }
.at-cd.out { visibility: hidden; }
.at-cd.fut { background: transparent; box-shadow: inset 0 0 0 1px var(--border); color: var(--text-light); }
.at-cd.today { box-shadow: 0 0 0 2px var(--surface), 0 0 0 4px var(--text); }
.at-cd[data-at-goto] { cursor: pointer; }
.at-cd[data-at-goto]:hover { transform: translateY(-2px); box-shadow: 0 8px 16px -8px rgba(0,0,0,.3); }
.at-cd.today[data-at-goto]:hover { box-shadow: 0 0 0 2px var(--surface), 0 0 0 4px var(--text), 0 8px 16px -8px rgba(0,0,0,.3); }
.at-cd .x, .x-key {
    display: inline-flex; align-items: center; justify-content: center;
    width: 16px; height: 16px; border-radius: 50%; font-size: 8.5px;
    background: #fff; color: #dc3545; box-shadow: 0 0 0 1.5px #dc3545;
}
.at-cd .x { position: absolute; top: 7px; right: 7px; }
.at-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; margin-top: 16px; }
.at-legend .sw.at-cd { width: 12px; height: 12px; padding: 0; border-radius: 4px; display: inline-block; }

/* ---------- Rhythm facts ---------- */
.at-rhythm { display: flex; flex-direction: column; }
.at-facts { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; justify-content: space-between; flex: 1; }
.at-facts li { display: grid; grid-template-columns: 36px minmax(0, 1fr) auto; align-items: center; gap: 12px; padding: 9px 0; border-top: 1px solid var(--border); }
.at-facts li:first-child { border-top: 0; padding-top: 0; }
.at-fact-ico { width: 36px; height: 36px; border-radius: 11px; display: flex; align-items: center; justify-content: center; background: var(--red-soft); color: var(--red); font-size: 14px; }
.at-fact-ico.good { background: var(--success-soft, #f0fdf4); color: var(--success, #198754); }
.at-fact-ico.bad  { background: var(--red-soft); color: var(--red); }
.at-fact-l { font-size: 13px; color: var(--text-muted); font-weight: 500; }
.at-fact-v { text-align: right; font-size: 14.5px; font-weight: 700; color: var(--text); line-height: 1.2; }
.at-fact-v small { display: block; font-size: 11.5px; font-weight: 500; color: var(--text-muted); margin-top: 2px; max-width: 160px; overflow-wrap: anywhere; }

/* ---------- Visits (day tracks) ---------- */
.at-vr, .at-vl-axis {
    display: grid; grid-template-columns: 48px minmax(170px, 1fr) minmax(0, 1.7fr) 92px;
    align-items: center; column-gap: 18px;
}
.at-vl-axis { padding: 0 12px 6px; }
.at-vl-axis[hidden] { display: none; }
.at-axis { position: relative; height: 14px; }
.at-axis span { position: absolute; top: 0; transform: translateX(-50%); font-size: 10.5px; color: var(--text-muted); white-space: nowrap; }
.at-vr { padding: 10px 12px; border-radius: 14px; transition: background .15s ease, box-shadow .3s ease; }
.at-vr + .at-vr { margin-top: 2px; }
.at-vr:hover { background: var(--surface-2); }
.at-vr.flash { background: var(--red-soft); box-shadow: inset 0 0 0 1.5px var(--red); }
.at-date {
    width: 48px; height: 50px; border-radius: 12px; background: var(--surface-2);
    display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1;
}
.at-date span { font-size: 10px; font-weight: 700; color: var(--red); letter-spacing: .06em; }
.at-date b { font-size: 18px; font-weight: 800; color: var(--text); margin-top: 3px; }
.at-date.today { background: var(--red); } .at-date.today span, .at-date.today b { color: #fff; }
.at-vr:hover .at-date:not(.today) { background: var(--surface); }
.at-vr.denied .at-date span { color: var(--text-muted); }
.at-vtime { font-size: 14px; font-weight: 700; color: var(--text); font-variant-numeric: tabular-nums; }
.at-vtime.bad { color: var(--red); }
.at-vmeta { display: flex; flex-wrap: wrap; gap: 2px 12px; font-size: 12px; color: var(--text-muted); margin-top: 3px; }
.at-vmeta i { font-size: 10.5px; margin-right: 5px; }
.at-vmeta .warn { color: var(--warning, #fd7e14); }
.at-vmeta.bad { color: var(--red); }
.at-track { position: relative; height: 8px; border-radius: 8px; background: var(--surface-2); }
.at-vr:hover .at-track { background: var(--surface); }
.at-track .tk { position: absolute; top: -3px; bottom: -3px; width: 1px; background: var(--border); }
.at-track .seg { position: absolute; top: -2px; bottom: -2px; border-radius: 8px; background: var(--at-accent); min-width: 6px; box-shadow: 0 2px 6px -2px rgba(220,53,69,.6); }
.at-track .seg.open { width: 26px; background: linear-gradient(90deg, var(--at-accent), rgba(220,53,69,0)); box-shadow: none; }
.at-track .dn {
    position: absolute; top: 50%; transform: translate(-50%, -50%);
    width: 18px; height: 18px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center; font-size: 9px;
    background: var(--surface); color: #dc3545; box-shadow: 0 0 0 1.5px #dc3545;
}
.at-vdur { text-align: right; line-height: 1.15; }
.at-vdur b { display: block; font-size: 15px; font-weight: 800; color: var(--text); font-variant-numeric: tabular-nums; }
.at-vdur b.muted { color: var(--text-light); }
.at-vdur small { font-size: 11px; color: var(--text-muted); }
.at-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 700; white-space: nowrap; }
.at-pill.bad { background: var(--red-soft); color: var(--red); }
.at-vl-empty { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; padding: 32px 16px; border-radius: 14px; background: var(--surface-2); color: var(--text-muted); font-size: 13.5px; font-weight: 500; text-align: center; }
.at-vl-empty > span i { font-size: 15px; opacity: .7; margin-right: 8px; }

/* ---------- Column charts ---------- */
.at-plot { position: relative; margin-left: 26px; padding-top: 20px; }
.at-area { position: relative; height: 100%; }
.at-gl { position: absolute; left: 0; right: 0; height: 0; border-top: 1px solid var(--border); }
.at-gl span {
    position: absolute; right: calc(100% + 7px); top: 0; transform: translateY(-50%);
    font-size: 10.5px; color: var(--text-muted); font-variant-numeric: tabular-nums; line-height: 1;
}
.at-cols { position: absolute; inset: 0; display: grid; }
.at-col { position: relative; height: 100%; display: flex; align-items: flex-end; justify-content: center; border-radius: 6px 6px 0 0; outline: none; }
.at-col:hover, .at-col:focus-visible { background: rgba(127,127,127,.08); }
.at-bar { position: relative; width: min(20px, 64%); border-radius: 4px 4px 0 0; background: var(--at-muted-bar); transition: filter .15s ease; }
.at-col.hi .at-bar { background: var(--at-accent); }
.at-col:hover .at-bar { filter: brightness(1.12); }
.at-cap { position: absolute; bottom: 100%; left: 50%; transform: translateX(-50%); margin-bottom: 4px; font-size: 11.5px; font-weight: 700; color: var(--text); white-space: nowrap; }
.at-avg { position: absolute; left: 0; right: 0; height: 0; border-top: 2px solid var(--text-muted); opacity: .5; pointer-events: none; z-index: 1; }
.at-xaxis { display: grid; margin: 7px 0 0 26px; font-size: 10.5px; color: var(--text-muted); text-align: center; font-variant-numeric: tabular-nums; white-space: nowrap; }
.at-table-wrap { max-height: 210px; overflow: auto; border: 1px solid var(--border); border-radius: 12px; }
.at-table { width: 100%; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums; }
.at-table th { position: sticky; top: 0; background: var(--surface-2); color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; text-align: left; padding: 8px 12px; }
.at-table td { padding: 8px 12px; border-top: 1px solid var(--border); color: var(--text); }
.at-table th:last-child, .at-table td:last-child { text-align: right; }
.at-table tr.hi td { font-weight: 700; color: var(--red); }

/* ---------- Empty ---------- */
.at-empty { text-align: center; padding: 48px 24px; }
.at-empty-ico { width: 64px; height: 64px; border-radius: 20px; margin: 0 auto 16px; display: flex; align-items: center; justify-content: center; background: var(--red-soft); color: var(--red); font-size: 26px; }
.at-empty h3 { font-size: 17px; font-weight: 700; color: var(--text); margin: 0 0 6px; }
.at-empty p { font-size: 13.5px; color: var(--text-muted); margin: 0 auto; max-width: 380px; }

/* ---------- Tooltip (lives on <body>) ---------- */
.at-tip {
    position: fixed; top: 0; left: 0; z-index: 3000; pointer-events: none;
    display: flex; flex-direction: column; gap: 2px;
    padding: 8px 11px; border-radius: 10px; max-width: 260px;
    background: #1f2328; color: #fff; box-shadow: 0 10px 24px -8px rgba(0,0,0,.4);
    opacity: 0; transition: opacity .12s ease;
}
[data-theme="dark"] .at-tip { background: #f0f0f4; color: #1f2328; }
.at-tip.show { opacity: 1; }
.at-tip strong { font-size: 13px; font-weight: 700; }
.at-tip span { font-size: 11.5px; opacity: .75; }

/* ---------- Responsive ---------- */
@media (max-width: 1200px) {
    .at-hero { grid-template-columns: auto minmax(0, 1fr); grid-template-areas: "ring main" "ring week" "streak streak"; }
    .at-streak {
        display: grid; align-items: center; column-gap: 14px; row-gap: 2px;
        grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "ico v best" "ico l best";
    }
    .at-streak-ico { grid-area: ico; margin: 0; }
    .at-streak-v { grid-area: v; }
    .at-streak-l { grid-area: l; margin: 0; }
    .at-streak-best { grid-area: best; margin: 0; padding: 0; border: 0; }
    .at-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .at-s8, .at-s4 { grid-column: span 12; }
    .at-rhythm .at-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 24px; }
    .at-rhythm .at-facts li:nth-child(2) { border-top: 0; padding-top: 0; }
    .at-trends .at-s4 { grid-column: span 6; }
    .at-trends .at-s4:last-child { grid-column: span 12; }
}
@media (max-width: 768px) {
    .at-trends .at-s4 { grid-column: span 12; }
    .at-rhythm .at-facts { display: flex; }
    .at-rhythm .at-facts li:nth-child(2) { border-top: 1px solid var(--border); padding-top: 9px; }
    .at-vl-axis { display: none; }
    .at-vr { grid-template-columns: 44px minmax(0, 1fr) auto; grid-template-areas: "d i u" "d t t"; row-gap: 10px; column-gap: 14px; }
    .at-vr .at-date { grid-area: d; align-self: start; width: 44px; }
    .at-vinfo { grid-area: i; min-width: 0; }
    .at-vdur { grid-area: u; align-self: start; }
    .at-track { grid-area: t; }
    .at-cd { height: 52px; padding: 7px 8px; }
}
@media (max-width: 560px) {
    .at-root { gap: 16px; }
    .at-hero { grid-template-columns: minmax(0, 1fr); grid-template-areas: "main" "week" "streak"; padding: 22px 18px; row-gap: 18px; }
    .at-ring { position: absolute; top: 18px; right: 16px; width: 80px; height: 80px; }
    .at-ring-txt b { font-size: 23px; }
    .at-ring-txt span { font-size: 9.5px; }
    .at-hero-main { padding-right: 92px; }
    .at-hero-title { font-size: 18px; }
    .at-week { grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 4px; }
    .at-day .dot { width: 100%; max-width: 38px; height: 36px; font-size: 13px; }
    .at-day .dm { font-size: 9.5px; }
    .at-kpis { gap: 12px; }
    .at-kpi { padding: 14px 16px; }
    .at-kpi-v { font-size: 24px; }
    .at-card { padding: 18px 14px; border-radius: 16px; }
    .at-calnav { gap: 4px; }
    .at-cal-dow, .at-cal-grid { gap: 4px; }
    .at-cal-dow span { padding: 0; text-align: center; font-size: 10px; }
    .at-cd { height: 44px; padding: 5px; border-radius: 10px; align-items: center; justify-content: center; }
    .at-cd .n { font-size: 12.5px; }
    .at-cd .m { display: none; }
    .at-cd .x { top: -4px; right: -4px; width: 14px; height: 14px; font-size: 7.5px; }
    .at-vr { padding: 10px 6px; }
}
</style>

<script>
(function () {
    var root = document.getElementById('atRoot');
    if (!root) return;

    /* Tooltip — one element on <body> so no transformed ancestor can offset it.
       It outlives this page's <style>, so the rules that keep it out of the
       layout are inline, and data-spa-temp lets the shell drop it on leaving. */
    var stale = document.getElementById('atTip');
    if (stale) stale.remove();
    var tip = document.createElement('div');
    tip.id = 'atTip'; tip.className = 'at-tip'; tip.setAttribute('role', 'tooltip');
    tip.setAttribute('data-spa-temp', '');
    tip.style.cssText = 'position:fixed;top:0;left:0;pointer-events:none;opacity:0;';
    var tipV = document.createElement('strong'), tipL = document.createElement('span');
    tip.appendChild(tipV); tip.appendChild(tipL);
    document.body.appendChild(tip);

    function show(el) {
        if (!el.dataset.tipV) return hide();
        tipV.textContent = el.dataset.tipV;
        tipL.textContent = el.dataset.tipL;
        tip.classList.add('show');
        tip.style.opacity = '1';
        var anchor = el.querySelector('.at-bar') || el;
        var r = anchor.getBoundingClientRect(), t = tip.getBoundingClientRect();
        var x = Math.min(Math.max(8, r.left + r.width / 2 - t.width / 2), window.innerWidth - t.width - 8);
        var y = r.top - t.height - 10;
        if (y < 8) y = r.bottom + 10;
        tip.style.transform = 'translate(' + Math.round(x) + 'px,' + Math.round(y) + 'px)';
    }
    function hide() { tip.classList.remove('show'); tip.style.opacity = '0'; }
    function target(e) { var el = e.target.closest && e.target.closest('[data-tip-v]'); return el && root.contains(el) ? el : null; }

    root.addEventListener('pointerover', function (e) { var el = target(e); if (el) show(el); else hide(); });
    root.addEventListener('pointerleave', hide);
    root.addEventListener('focusin', function (e) { var el = target(e); if (el) show(el); });
    root.addEventListener('focusout', hide);
    // The SPA re-runs this script on every visit — swap, don't stack, the scroll hook
    var scroller = document.getElementById('content-area') || window;
    if (window.__atTipScroll) scroller.removeEventListener('scroll', window.__atTipScroll);
    window.__atTipScroll = hide;
    scroller.addEventListener('scroll', hide, { passive: true });

    /* Month calendar ⇄ visit list: one selected month drives both */
    var cal = root.querySelector('[data-at-cal]');
    if (cal) {
        var panes = Array.prototype.slice.call(cal.querySelectorAll('[data-at-month]'));
        var lists = root.querySelectorAll('[data-at-hmonth]');
        var title = cal.querySelector('[data-at-cal-title]'), sub = cal.querySelector('[data-at-cal-sub]');
        var listSub = root.querySelector('[data-at-list-sub]');
        var prev = cal.querySelector('[data-at-cal-go="-1"]'), next = cal.querySelector('[data-at-cal-go="1"]');
        var thisMonth = cal.querySelector('[data-at-cal-go="last"]');
        var axis = root.querySelector('.at-vl-axis');
        var idx = panes.length - 1;
        function showMonth(i) {
            idx = Math.max(0, Math.min(panes.length - 1, i));
            var key = panes[idx].dataset.atMonth;
            panes.forEach(function (p, j) { p.hidden = j !== idx; });
            lists.forEach(function (l) {
                l.hidden = l.dataset.atHmonth !== key;
                if (l.hidden) return;
                if (listSub) listSub.textContent = l.dataset.sub;
                if (axis) axis.hidden = !l.querySelector('.at-vr');
            });
            title.textContent = panes[idx].dataset.title;
            sub.textContent = panes[idx].dataset.sub;
            prev.disabled = idx === 0;
            next.disabled = idx === panes.length - 1;
            thisMonth.hidden = idx === panes.length - 1;
            hide();
        }
        cal.querySelectorAll('[data-at-cal-go]').forEach(function (b) {
            b.addEventListener('click', function () {
                var go = b.dataset.atCalGo;
                showMonth(go === 'last' ? panes.length - 1 : idx + parseInt(go, 10));
            });
        });
        showMonth(idx);

        /* "Go to <month>" from an empty month */
        root.querySelectorAll('[data-at-cal-jump]').forEach(function (b) {
            b.addEventListener('click', function () {
                var j = panes.findIndex(function (p) { return p.dataset.atMonth === b.dataset.atCalJump; });
                if (j < 0) return;
                showMonth(j);
                cal.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });

        /* Tap a day → jump to it in the visit list */
        function gotoDay(el) {
            var row = root.querySelector('[data-at-day="' + el.dataset.atGoto + '"]');
            if (!row) return;
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
            row.classList.remove('flash'); void row.offsetWidth; row.classList.add('flash');
            setTimeout(function () { row.classList.remove('flash'); }, 1600);
        }
        cal.addEventListener('click', function (e) { var el = e.target.closest('[data-at-goto]'); if (el) gotoDay(el); });
        cal.addEventListener('keydown', function (e) {
            var el = e.target.closest('[data-at-goto]');
            if (el && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); gotoDay(el); }
        });
    }

    /* Chart ⇄ table toggle */
    root.querySelectorAll('[data-at-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var card = btn.closest('.at-card');
            var toTable = btn.getAttribute('aria-pressed') !== 'true';
            card.querySelector('[data-at-view="chart"]').hidden = toTable;
            card.querySelector('[data-at-view="table"]').hidden = !toTable;
            btn.setAttribute('aria-pressed', toTable ? 'true' : 'false');
            var label = toTable ? 'Show as chart' : 'Show as table';
            btn.title = label; btn.setAttribute('aria-label', label);
            btn.querySelector('i').className = 'fas ' + (toTable ? 'fa-chart-column' : 'fa-table-list');
            hide();
        });
    });
})();
</script>

<?php
    exit();
}
