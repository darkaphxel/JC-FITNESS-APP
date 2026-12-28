<?php
// ============================================
// BRAND AMBASSADOR - SESSIONS CALENDAR
// Training sessions, venue bookings and trainer time-off for the BA's branch.
// One calendar, same toolbar / legend layout as Trainer Availability:
//   Month — chips per day (time · member), "+N more" opens that day
//   Week  — hour grid Mon–Sun, 5 AM – midnight; overlapping items sit side by side
//   Day   — one column per trainer with their working hours shaded (from
//           trainer_availability_ajax.php), plus Venue / No trainer columns
// Trainer filter applies to sessions + time-off. Data + writes: sessions_ajax.php.
// Stats + the time-off queue are live parts (refresh in place after a decision).
// Tabs: Calendar | Cancelled bookings — cancelled sessions + venue bookings
//   (server-mode table, live parts cx-*), each with Rebook when eligible
//   (includes/booking_rules.php: same checks as a new booking).
// Venue bookings carry a rental fee + payments (includes/rental_payments.php):
//   Book venue sets the fee, venue details record / refund payments through
//   the shared dialog includes/ui_modals/rental_payment.php.
// GET: focus=timeoff (scroll to the queue), book=1 (open Book venue),
//      view=month|week|day, date=Y-m-d, trainer=ID,
//      tab=cancelled (+ ctype=session|venue, cwhen=all, q, sort, dir, page, per_page).
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/session_alerts.php';
require_once '../includes/booking_rules.php';     // rebook eligibility + payloads
require_once '../includes/rental_payments.php';   // rental status of cancelled venue bookings

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);

$branch_id  = (int)$session->getBranchId();
$admin_id   = $session->getUserId();
$db         = Database::getInstance();

// AJAX actions (handle_timeoff, create_venue_booking,
// cancel_venue_booking, get_session, get_venue_booking, events) live in
// sessions_ajax.php — this file's page guard would redirect an expired
// session instead of answering JSON.

$focus = ($_GET['focus'] ?? '') === 'timeoff' ? 'timeoff' : '';
$openBook = !empty($_GET['book']);
unset($_GET['focus'], $_GET['book']);   // one-shot: kept out of the page's own URL

// ── Pending time-off count (for badge) ───────
$pending_timeoff = (int)($db->query("
    SELECT COUNT(*) AS cnt
    FROM   trainer_timeoff_requests ttr
    JOIN   trainers t ON ttr.trainer_id = t.trainer_id
    WHERE  t.branch_id = :bid AND ttr.status = 'Pending'
")->bind(':bid', $branch_id)->single()['cnt'] ?? 0);

// ── Summary stats ─────────────────────────────
$summary = $db->query("
    SELECT
        COUNT(CASE WHEN s.session_date = CURDATE() THEN 1 END)                            AS today_total,
        COUNT(CASE WHEN s.session_date = CURDATE() AND s.status IN ('Scheduled','Confirmed') THEN 1 END) AS today_scheduled,
        COUNT(CASE WHEN s.session_date >= CURDATE() AND s.status IN ('Scheduled','Confirmed') THEN 1 END) AS upcoming_total,
        COUNT(CASE WHEN s.status='Completed'
                    AND MONTH(s.session_date)=MONTH(CURDATE())
                    AND YEAR(s.session_date)=YEAR(CURDATE()) THEN 1 END)                  AS monthly_completed
    FROM   sessions s
    JOIN   members  m  ON s.member_id = m.member_id
    JOIN   users    mu ON m.user_id   = mu.user_id
    WHERE  mu.branch_id = :bid
")->bind(':bid', $branch_id)->single();

// ── Trainers (filter) ─────────────────────────
$trainers = $db->query("
    SELECT t.trainer_id, t.is_active, CONCAT(u.first_name,' ',u.last_name) AS trainer_name
    FROM   trainers t
    JOIN   users    u ON t.user_id = u.user_id
    WHERE  t.branch_id = :bid
    ORDER  BY t.is_active DESC, trainer_name
")->bind(':bid', $branch_id)->resultSet();
$trainerIds = array_map('intval', array_column($trainers, 'trainer_id'));

// ── Pending time-off requests list ────────────
$pending_requests = $db->query("
    SELECT ttr.*,
           CONCAT(u.first_name,' ',u.last_name) AS trainer_name,
           t.trainer_code,
           u.profile_photo AS trainer_photo
    FROM   trainer_timeoff_requests ttr
    JOIN   trainers t ON ttr.trainer_id = t.trainer_id
    JOIN   users    u ON t.user_id       = u.user_id
    WHERE  t.branch_id = :bid AND ttr.status = 'Pending'
    ORDER  BY ttr.created_at DESC
")->bind(':bid', $branch_id)->resultSet();

// Calendar start state (deep links)
$view = in_array($_GET['view'] ?? '', ['month', 'week', 'day'], true) ? $_GET['view'] : '';
$date = (string)($_GET['date'] ?? '');
$dt   = DateTime::createFromFormat('!Y-m-d', $date);
if (!$dt || $dt->format('Y-m-d') !== $date) $date = date('Y-m-d');
$trainerFocus = (int)($_GET['trainer'] ?? 0);
if (!in_array($trainerFocus, $trainerIds, true)) $trainerFocus = 0;

$dx = function ($s) { return jcE(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8')); };
$venueTypes = [
    'Fitness classes' => ['Yoga Class' => 'Yoga Class', 'Pilates' => 'Pilates', 'Zumba' => 'Zumba / Dance', 'HIIT Class' => 'HIIT Class',
                          'Spin Class' => 'Spin Class', 'Boxing Class' => 'Boxing / Muay Thai', 'Group Training' => 'Group Training'],
    'Facility rental' => ['School Event' => 'School / Academic Event', 'Corporate Event' => 'Corporate Event', 'Sports Event' => 'Sports Event',
                          'Birthday / Party' => 'Birthday / Party', 'Photo / Video Shoot' => 'Photo / Video Shoot',
                          'Seminar / Workshop' => 'Seminar / Workshop', 'Other Rental' => 'Other Rental'],
];

// ── Cancelled bookings tab ────────────────────
// Cancelled sessions (member's branch, like the calendar) + cancelled venue bookings, one list.
// cwhen: recent = booked for the last JC_REBOOK_WINDOW_DAYS days or later (the rebook window) | all.
// "Cancelled" time: venue cancelled_at; a session's updated_at (set when it was cancelled).
$tab   = ($_GET['tab'] ?? '') === 'cancelled' ? 'cancelled' : 'calendar';
$cxTp  = jcTableParams(['cancelled' => 'x.cancelled_at', 'date' => 'x.bdate'], 'cancelled', 'desc', 10);
$ctype = in_array($_GET['ctype'] ?? '', ['session', 'venue'], true) ? $_GET['ctype'] : '';
$cwhen = ($_GET['cwhen'] ?? '') === 'all' ? 'all' : 'recent';
$cxCut = jcRebookCutoff();
$cxUnion = "SELECT 'session' AS kind, s.session_id AS id, s.session_date AS bdate, s.start_time AS bstart, s.end_time AS bend,
                   CONCAT(mu.first_name, ' ', mu.last_name) AS title, m.member_code AS sub,
                   CONCAT(tu.first_name, ' ', tu.last_name) AS who, s.cancellation_reason AS reason, s.updated_at AS cancelled_at
            FROM sessions s
            JOIN members m  ON m.member_id = s.member_id
            JOIN users   mu ON mu.user_id  = m.user_id
            LEFT JOIN trainers t  ON t.trainer_id = s.trainer_id
            LEFT JOIN users    tu ON tu.user_id   = t.user_id
            WHERE s.status = 'Cancelled' AND mu.branch_id = :b1" . ($cwhen === 'recent' ? ' AND s.session_date >= :c1' : '') . "
            UNION ALL
            SELECT 'venue', vb.booking_id, vb.booking_date, vb.start_time, vb.end_time, vb.title, vb.booking_type, vb.organizer,
                   vb.cancel_reason, vb.cancelled_at
            FROM venue_bookings vb
            WHERE vb.status = 'Cancelled' AND vb.branch_id = :b2" . ($cwhen === 'recent' ? ' AND vb.booking_date >= :c2' : '');
$cxBind = [':b1' => $branch_id, ':b2' => $branch_id] + ($cwhen === 'recent' ? [':c1' => $cxCut, ':c2' => $cxCut] : []);
$cxWhere = '';
if ($ctype !== '')     { $cxWhere .= ' AND x.kind = :k'; $cxBind[':k'] = $ctype; }
if ($cxTp['q'] !== '') { $cxWhere .= ' AND (x.title LIKE :q1 OR x.sub LIKE :q2 OR x.who LIKE :q3 OR x.reason LIKE :q4)';
                         $cxBind[':q1'] = $cxBind[':q2'] = $cxBind[':q3'] = $cxBind[':q4'] = '%' . $cxTp['q'] . '%'; }
$cxRun = function (string $sql, array $extra = []) use ($db, $cxBind) {
    $q = $db->query($sql);
    foreach ($cxBind + $extra as $k => $v) $q->bind($k, $v);
    return $q;
};
$cxTotal = (int)$cxRun("SELECT COUNT(*) AS c FROM ($cxUnion) x WHERE 1=1 $cxWhere")->single()['c'];
jcTableClamp($cxTp, $cxTotal);
$cxRows = $cxRun("SELECT x.* FROM ($cxUnion) x WHERE 1=1 $cxWhere ORDER BY {$cxTp['order_sql']}, x.bdate DESC, x.id DESC LIMIT :lim OFFSET :off",
                 [':lim' => (int)$cxTp['per_page'], ':off' => (int)$cxTp['offset']])->resultSet();
// The tab's count: everything still inside the rebook window
$cxBadge = (int)($db->query("SELECT
        (SELECT COUNT(*) FROM sessions s JOIN members m ON m.member_id = s.member_id JOIN users mu ON mu.user_id = m.user_id
          WHERE s.status = 'Cancelled' AND mu.branch_id = :b1 AND s.session_date >= :c1)
      + (SELECT COUNT(*) FROM venue_bookings WHERE status = 'Cancelled' AND branch_id = :b2 AND booking_date >= :c2) AS c")
    ->bind(':b1', $branch_id)->bind(':c1', $cxCut)->bind(':b2', $branch_id)->bind(':c2', $cxCut)->single()['c'] ?? 0);
// What the rebook rules need, for this page's rows only
$cxSess = []; $cxVen = [];
$cxIds = function (string $kind) use ($cxRows) { return array_map('intval', array_column(array_filter($cxRows, function ($r) use ($kind) { return $r['kind'] === $kind; }), 'id')); };
if ($ids = $cxIds('session')) {
    foreach ($db->query(jcRebookSessionSelect() . ' WHERE s.session_id IN (' . jcAvailIdList($ids) . ')')->resultSet() as $r) $cxSess[(int)$r['session_id']] = $r;
}
if ($ids = $cxIds('venue')) {
    $sumCol = function ($status) { return "(SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.venue_booking_id = vb.booking_id AND p.payment_category = 'Rental' AND p.payment_status = '$status')"; };
    $paidSql = jcRentalReady() ? ', ' . $sumCol('Completed') . ' AS paid, ' . $sumCol('Refunded') . ' AS refunded' : ', 0 AS paid, 0 AS refunded';
    foreach ($db->query("SELECT vb.* $paidSql FROM venue_bookings vb WHERE vb.booking_id IN (" . jcAvailIdList($ids) . ")")->resultSet() as $r) $cxVen[(int)$r['booking_id']] = $r;
}
$cxFiltered = $ctype !== '' || $cxTp['q'] !== '';
?>
<div class="jc-page" id="scPage" data-jc-live="ba-sessions" data-jc-url="<?= jcE(jcUrl(['view' => null, 'date' => null, 'trainer' => null])) ?>">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Sessions &amp; schedule</h2>
            <p class="jc-page-sub">Training sessions, venue bookings and trainer time-off · <?= $dx(getBranchName($branch_id)) ?></p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" href="trainer_availability.php" data-jc-nav><i class="fa-solid fa-calendar-week" aria-hidden="true"></i>Trainer availability</a>
            <button type="button" class="jc-btn jc-btn--primary" onclick="openVenueModal()"><i class="fa-solid fa-plus" aria-hidden="true"></i>Book venue</button>
        </div>
    </div>

    <div class="jc-stat-grid" data-jc-part="stats">
        <?= jcStat(['icon' => 'fa-calendar-check', 'label' => "Today's sessions", 'value' => number_format((int)($summary['today_total'] ?? 0)), 'variant' => 'info',
                    'sub' => number_format((int)($summary['today_scheduled'] ?? 0)) . ' still to run', 'onclick' => "scGoto('day', null); return false;"]) ?>
        <?= jcStat(['icon' => 'fa-clock', 'label' => 'Upcoming', 'value' => number_format((int)($summary['upcoming_total'] ?? 0)), 'variant' => 'neutral', 'sub' => 'Scheduled or confirmed, from today',
                    'onclick' => "scGoto('week', null); return false;"]) ?>
        <?= jcStat(['icon' => 'fa-circle-check', 'label' => 'Completed this month', 'value' => number_format((int)($summary['monthly_completed'] ?? 0)), 'variant' => 'success', 'sub' => 'Sessions done']) ?>
        <?= jcStat(array_merge(['icon' => 'fa-hourglass-half', 'label' => 'Pending time-off', 'value' => number_format($pending_timeoff), 'variant' => $pending_timeoff > 0 ? 'warning' : 'neutral',
                    'sub' => $pending_timeoff > 0 ? 'Needs review' : 'All reviewed', 'id' => 'scStatTimeoff'],
                    $pending_timeoff > 0 ? ['onclick' => "document.getElementById('scTimeoffCard').scrollIntoView({behavior:'smooth', block:'start'}); return false;"] : [])) ?>
    </div>

    <div data-jc-part="timeoff"><?php if (count($pending_requests) > 0): ?>
    <section class="jc-card jc-table-card" id="scTimeoffCard">
        <?= jcTableToolbar(['title' => 'Time-off requests', 'count' => count($pending_requests), 'noun' => 'pending request', 'search' => false]) ?>
        <div class="jc-table-wrap">
            <table class="jc-table jc-table--fixed" data-jc-table id="scTimeoffTable" data-no-footer data-per-page="50" data-empty-title="All caught up" data-empty-text="No time-off requests are waiting for review." data-empty-icon="fa-circle-check" style="--jc-table-min: 720px">
                <thead><tr><th style="width:70%">Trainer</th><th style="width:240px">Dates</th><th style="width:100%">Reason</th><th class="jc-col-actions" style="width:200px"><span class="jc-sr-only">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($pending_requests as $req):
                    $rid = (int)$req['request_id'];
                    $tn  = html_entity_decode((string)$req['trainer_name'], ENT_QUOTES, 'UTF-8');
                    $parts = preg_split('/\s+/', trim($tn));
                    $ini = jcInitials($parts[0] ?? '', count($parts) > 1 ? end($parts) : '');
                    $days = (int)((strtotime($req['end_date']) - strtotime($req['start_date'])) / 86400) + 1;
                    $booked = count(jcSessionsBooked($db, (int)$req['trainer_id'], $req['start_date'], $req['end_date']));
                ?>
                    <tr id="to-item-<?= $rid ?>">
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar"><?php if (!empty($req['trainer_photo'])): ?><img src="<?= jcE(BASE_PATH . '/' . $req['trainer_photo']) ?>" alt="" data-initials="<?= jcE($ini) ?>" onerror="jcAvatarFallback(this)"><?php else: ?><?= jcE($ini) ?><?php endif; ?></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= jcE($tn) ?></div><div class="jc-cell-sub"><?= jcE($req['trainer_code'] ?? '') ?></div></div>
                        </div></td>
                        <td data-sort="<?= jcE($req['start_date']) ?>"><div><?= jcE(jcDate($req['start_date'])) ?><?php if ($req['start_date'] !== $req['end_date']): ?> – <?= jcE(jcDate($req['end_date'])) ?><?php endif; ?></div><div class="jc-cell-sub"><?= $days ?> day<?= $days === 1 ? '' : 's' ?> · requested <?= jcE(timeAgo($req['created_at'])) ?></div>
                            <?php if ($booked): ?><div class="jc-cell-sub"><span class="jc-badge jc-badge--warning jc-badge--nodot" title="Approving asks what happens to them"><i class="fa-solid fa-calendar-xmark" aria-hidden="true"></i><?= $booked ?> session<?= $booked === 1 ? '' : 's' ?> booked</span></div><?php endif; ?></td>
                        <td><?php if ($req['reason']): ?><span title="<?= $dx($req['reason']) ?>"><?= $dx($req['reason']) ?></span><?php else: ?><span class="jc-text-muted">—</span><?php endif; ?></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" onclick="handleTimeoff(<?= $rid ?>, 'reject')">Reject</button>
                            <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="handleTimeoff(<?= $rid ?>, 'approve')"><i class="fa-solid fa-check" aria-hidden="true"></i>Approve</button>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?></div>

    <nav class="jc-tabbar sc-tabs" role="tablist" aria-label="Schedule views">
        <button type="button" class="jc-tabbar-item" role="tab" id="scTab-calendar" aria-controls="scPanel-calendar" data-sc-tab="calendar" aria-selected="<?= $tab === 'calendar' ? 'true' : 'false' ?>"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i>Calendar</button>
        <button type="button" class="jc-tabbar-item" role="tab" id="scTab-cancelled" aria-controls="scPanel-cancelled" data-sc-tab="cancelled" aria-selected="<?= $tab === 'cancelled' ? 'true' : 'false' ?>"><i class="fa-solid fa-calendar-xmark" aria-hidden="true"></i>Cancelled bookings <span class="jc-tabbar-count" data-jc-part="cx-badge" title="Booked for the last <?= JC_REBOOK_WINDOW_DAYS ?> days or later"><?= number_format($cxBadge) ?></span></button>
    </nav>

    <div id="scPanel-calendar" role="tabpanel" aria-labelledby="scTab-calendar"<?= $tab === 'calendar' ? '' : ' hidden' ?>>
    <section class="jc-card jc-cal-card" id="scCalCard">
        <div class="jc-cal-toolbar">
            <div class="jc-cal-nav">
                <button type="button" class="jc-btn jc-btn--icon" data-sc-nav="-1" aria-label="Previous" data-jc-tip="Previous"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>
                <h3 class="jc-cal-title" id="sc-cal-title" aria-live="polite">Loading…</h3>
                <button type="button" class="jc-btn jc-btn--icon" data-sc-nav="1" aria-label="Next" data-jc-tip="Next"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
                <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-sc-nav="0">Today</button>
            </div>
            <div class="jc-cal-tools">
                <label class="jc-sr-only" for="scTrainer">Trainer</label>
                <select class="jc-select jc-av-toolbar-select" id="scTrainer">
                    <option value="0">All trainers</option>
                    <?php foreach ($trainers as $t): ?>
                    <option value="<?= (int)$t['trainer_id'] ?>"<?= (int)$t['trainer_id'] === $trainerFocus ? ' selected' : '' ?>><?= $dx($t['trainer_name']) ?><?= (int)$t['is_active'] ? '' : ' (inactive)' ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="jc-pills" role="group" aria-label="Calendar view">
                    <?php foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day'] as $k => $label): ?>
                    <button type="button" class="jc-pill" data-sc-view="<?= $k ?>" aria-pressed="false"><?= $label ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="jc-cal-scroll" id="sc-cal-grid" data-sc-grid>
            <div class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>Loading calendar…</div>
        </div>
        <div class="jc-card-footer">
            <div class="jc-cal-legend" aria-label="Legend">
                <span><span class="jc-av-swatch is-info"></span>Scheduled</span>
                <span><span class="jc-av-swatch is-working"></span>Confirmed / completed</span>
                <span><span class="jc-av-swatch is-warn"></span>No-show · time off pending</span>
                <span><span class="jc-av-swatch is-timeoff"></span>Time off</span>
                <span><span class="jc-av-swatch is-accent"></span>Venue booking</span>
                <span><span class="jc-av-swatch is-blocked"></span>Outside working hours (Day)</span>
            </div>
        </div>
    </section>
    </div>

    <div id="scPanel-cancelled" role="tabpanel" aria-labelledby="scTab-cancelled"<?= $tab === 'cancelled' ? '' : ' hidden' ?>>
    <?php
    $_GET['tab'] = 'cancelled';   // the table's sort / page / filter links stay on this tab
    $cxOpt = function ($value, $label, $cur) { return '<option value="' . jcE($value) . '"' . ((string)$value === (string)$cur ? ' selected' : '') . '>' . jcE($label) . '</option>'; };
    $cxFilters = '<select class="jc-select" name="ctype" aria-label="Booking type">' . $cxOpt('', 'All bookings', $ctype) . $cxOpt('session', 'Training sessions', $ctype) . $cxOpt('venue', 'Venue bookings', $ctype) . '</select>'
               . '<select class="jc-select" name="cwhen" aria-label="Booked for">' . $cxOpt('recent', 'Last ' . JC_REBOOK_WINDOW_DAYS . ' days & upcoming', $cwhen) . $cxOpt('all', 'All time', $cwhen) . '</select>';
    ?>
    <section class="jc-card jc-table-card" id="scCancelledCard">
        <?= jcTableToolbar(['title' => 'Cancelled bookings', 'count' => $cxTotal, 'noun' => 'booking', 'server' => true, 'q' => $cxTp['q'],
                            'placeholder' => 'Search member, event, trainer…', 'filters' => $cxFilters, 'keep' => ['tab'], 'view' => 'cancelled']) ?>
        <div class="jc-table-wrap">
            <?php /* Fixed columns (jc-ui.css .jc-table--fixed): px = set size, % = share of the rest */ ?>
            <table class="jc-table jc-table--fixed" style="--jc-table-min: 920px">
                <thead data-jc-part="cx-thead"><tr>
                    <th style="width:100%">Booking</th>
                    <th data-priority="mid" style="width:172px">Type</th>
                    <?= jcSortTh('Was booked for', 'date', $cxTp, '', 'style="width:190px"') ?>
                    <th data-priority="mid" style="width:80%">With</th>
                    <?= jcSortTh('Cancelled', 'cancelled', $cxTp, '', 'data-priority="low" style="width:90%"') ?>
                    <th class="jc-col-actions" style="width:170px"><span class="jc-sr-only">Actions</span></th>
                </tr></thead>
                <tbody data-jc-part="cx-rows">
                <?php if (!$cxRows):
                    if ($cxFiltered)             echo jcEmptyRow(6, 'No cancelled bookings found', 'Try a different search or filter.', 'fa-magnifying-glass',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE(jcUrl(['q' => null, 'ctype' => null, 'page' => null])) . '" data-jc-nav>Clear filters</a>');
                    elseif ($cwhen === 'recent') echo jcEmptyRow(6, 'Nothing cancelled lately', 'No cancelled sessions or venue bookings for the last ' . JC_REBOOK_WINDOW_DAYS . ' days or coming up.', 'fa-calendar-check',
                        '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' . jcE(jcUrl(['cwhen' => 'all', 'page' => null])) . '" data-jc-nav>Show all time</a>');
                    else                         echo jcEmptyRow(6, 'No cancelled bookings', 'Cancelled sessions and venue bookings appear here.', 'fa-calendar-check');
                else: foreach ($cxRows as $r):
                    $isS = $r['kind'] === 'session'; $id = (int)$r['id'];
                    $d   = $isS ? ($cxSess[$id] ?? null) : ($cxVen[$id] ?? null);
                    if (!$d) continue;
                    $why  = $isS ? jcRebookSessionBlock($d) : jcRebookVenueBlock($d);
                    $load = $why === null ? ($isS ? jcRebookSessionPayload($d) : jcRebookVenuePayload($d)) : null;
                    $sub2 = '';
                    if ($isS && $load && $load['was_trainer'] !== '') $sub2 = 'Rebooks with ' . $load['trainer'];
                    if (!$isS) {
                        $rent = jcRentalStatus($d['rental_fee'] ?? null, (float)$d['paid'], (float)$d['refunded'], 'Cancelled');
                        if ($rent['status'] !== 'none') $sub2 = $rent['label'] . ' · ' . jcMoney($rent['status'] === 'kept' ? $rent['paid'] : $rent['refunded']);
                    }
                    $open = $isS ? "showSessionDetail($id)" : "showVenueDetail($id)";
                ?>
                    <tr>
                        <td><div class="jc-cell-primary">
                            <span class="jc-avatar sc-cx-icon<?= $isS ? '' : ' is-venue' ?>" aria-hidden="true"><i class="fa-solid <?= $isS ? 'fa-dumbbell' : 'fa-building' ?>"></i></span>
                            <div class="jc-cell-text"><div class="jc-cell-name"><?= $dx($r['title']) ?: '—' ?></div><div class="jc-cell-sub"><?= $dx($r['sub']) ?></div></div>
                        </div></td>
                        <td data-priority="mid"><span class="jc-badge jc-badge--<?= $isS ? 'info' : 'accent' ?>"><?= $isS ? 'Training session' : 'Venue booking' ?></span></td>
                        <td><div><?= jcE(jcDate($r['bdate'])) ?></div><div class="jc-cell-sub"><?= jcE(jcBookingRange($r['bstart'], $r['bend'])) ?></div></td>
                        <td data-priority="mid"><div class="jc-cell-text"><div class="jc-truncate"><?= $dx($r['who']) ?: '<span class="jc-text-muted">' . ($isS ? 'No trainer' : 'No organizer') . '</span>' ?></div><?php if ($sub2 !== ''): ?><div class="jc-cell-sub"><?= jcE($sub2) ?></div><?php endif; ?></div></td>
                        <td data-priority="low"><div class="jc-cell-text"><div class="jc-truncate" title="<?= $dx($r['reason']) ?>"><?= trim((string)$r['reason']) !== '' ? $dx($r['reason']) : '<span class="jc-text-muted">No reason given</span>' ?></div>
                            <?php if (!empty($r['cancelled_at'])): ?><div class="jc-cell-sub"><?= jcE(timeAgo($r['cancelled_at'])) ?></div><?php endif; ?></div></td>
                        <td class="jc-col-actions"><div class="jc-row-actions">
                            <?= jcIconBtn('fa-eye', 'View details', 'onclick="' . $open . '"') ?>
                            <?php if ($load): ?>
                            <button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick='scRebook(<?= json_encode($load, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Rebook</button>
                            <?php else: ?>
                            <button type="button" class="sc-cx-locked" data-jc-tip="<?= jcE($why) ?>" onclick="jcToast(<?= jcE(json_encode($why)) ?>, 'info')"><i class="fa-solid fa-lock" aria-hidden="true"></i>Not eligible<span class="jc-sr-only">: <?= jcE($why) ?></span></button>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?= jcPagination($cxTotal, $cxTp, 'data-jc-part="cx-footer"') ?>
    </section>
    <p class="jc-help sc-cx-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>Rebooking runs the same checks as a new booking: the trainer's hours, time off and dates marked unavailable, and no overlap for the trainer, the member or the venue. A session is rebooked with the member's current trainer. Bookings for the last <?= JC_REBOOK_WINDOW_DAYS ?> days or later can be rebooked.</p>
    </div>
</div>

<!-- Session / time-off / venue details -->
<div class="modal fade" id="scDetailModal" tabindex="-1" aria-hidden="true" aria-labelledby="scDetailTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="scDetailTitle">Session details</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body" id="scDetailBody"></div>
            <div class="jc-modal-footer" id="scDetailFooter"></div>
        </div>
    </div>
</div>

<!-- Book venue -->
<div class="modal fade" id="scVenueModal" tabindex="-1" aria-hidden="true" aria-labelledby="scVenueTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="scVenueTitle">Book venue</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body">
                <div class="jc-stack">
                    <div class="jc-alert jc-alert--danger" id="vnError" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div id="vnErrorText"></div></div>
                    <form id="venueForm" class="jc-stack" onsubmit="return false;">
                        <div class="jc-form-grid">
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_title">Event / class name <span class="jc-required">*</span></label>
                                <input type="text" class="jc-input" id="vn_title" placeholder="e.g. Yoga for beginners" required>
                            </div>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_type">Booking type <span class="jc-required">*</span></label>
                                <select class="jc-input" id="vn_type" required>
                                    <option value="">Select a type</option>
                                    <?php foreach ($venueTypes as $group => $opts): ?>
                                    <optgroup label="<?= jcE($group) ?>">
                                        <?php foreach ($opts as $val => $label): ?><option value="<?= jcE($val) ?>"><?= jcE($label) ?></option><?php endforeach; ?>
                                    </optgroup>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_date">Date <span class="jc-required">*</span></label>
                                <input type="date" class="jc-input" id="vn_date" min="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_capacity">Expected capacity</label>
                                <input type="number" class="jc-input" id="vn_capacity" min="1" placeholder="e.g. 30">
                            </div>
                            <?php /* hour · minutes · AM|PM pickers (jc-ui.js timePicker); the venue runs 5 AM – midnight */ ?>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_start">Start <span class="jc-required">*</span></label>
                                <input type="time" class="jc-input" id="vn_start" step="900" data-jc-time data-jc-time-min="05:00" data-jc-time-max="23:30" required>
                            </div>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_end">End <span class="jc-required">*</span></label>
                                <input type="time" class="jc-input" id="vn_end" step="900" data-jc-time data-jc-time-end data-jc-time-min="05:30" data-jc-time-max="24:00" required>
                                <p class="jc-help" id="vn_dur">The venue is open 5:00 AM to midnight.</p>
                            </div>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_organizer">Organizer / client <span class="jc-required" id="vn_org_req" hidden>*</span></label>
                                <input type="text" class="jc-input" id="vn_organizer" maxlength="150" placeholder="e.g. ABC School, John Santos">
                            </div>
                            <div class="jc-form-group">
                                <label class="jc-label" for="vn_fee">Rental fee</label>
                                <div class="jc-input-prefix"><span aria-hidden="true">₱</span><input type="number" class="jc-input" id="vn_fee" min="0" step="0.01" inputmode="decimal" placeholder="0.00"></div>
                                <p class="jc-help">Leave blank for an in-house class or a free event.</p>
                            </div>
                        </div>

                        <!-- The fee's payment, saved with the booking (sessions_ajax.php create_venue_booking, pay_now=1):
                             same rules as "Record rental payment" — proof required for GCash / Bank Transfer -->
                        <section class="sc-vn-pay" id="vn_pay" data-when="now" hidden aria-labelledby="vnPayTitle">
                            <div class="sc-vn-pay-head">
                                <div class="sc-vn-pay-title" id="vnPayTitle"><i class="fa-solid fa-receipt" aria-hidden="true"></i>Payment</div>
                                <div class="jc-pills" role="group" aria-label="When the client pays">
                                    <button type="button" class="jc-pill" data-vn-when="now" aria-pressed="true">Paid now</button>
                                    <button type="button" class="jc-pill" data-vn-when="later" aria-pressed="false">Collect later</button>
                                </div>
                            </div>
                            <div class="jc-alert jc-alert--danger" id="vn_pay_error" role="alert" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div id="vn_pay_error_text"></div></div>
                            <div class="sc-vn-pay-body jc-form-grid" id="vn_pay_fields">
                                <div class="jc-form-group">
                                    <label class="jc-label" for="vn_pay_amount">Amount received <span class="jc-required">*</span></label>
                                    <div class="jc-input-prefix"><span aria-hidden="true">₱</span><input type="number" class="jc-input" id="vn_pay_amount" min="0.01" step="0.01" inputmode="decimal"></div>
                                    <p class="jc-help" id="vn_pay_amount_help">The full fee, or less for a deposit.</p>
                                </div>
                                <div class="jc-form-group">
                                    <label class="jc-label" for="vn_pay_date">Payment date <span class="jc-required">*</span></label>
                                    <input type="date" class="jc-input" id="vn_pay_date" max="<?= date('Y-m-d') ?>">
                                </div>
                                <div class="jc-form-group jc-full-width">
                                    <span class="jc-label" id="vn_pay_method_label">Payment method <span class="jc-required">*</span></span>
                                    <input type="hidden" id="vn_pay_method" value="">
                                    <div class="jc-pills sc-vn-methods" role="group" aria-labelledby="vn_pay_method_label">
                                        <?php $vnMethodIcons = ['GCash' => 'fa-solid fa-mobile-screen-button', 'Bank Transfer' => 'fa-solid fa-building-columns',
                                                                'Credit Card' => 'fa-solid fa-credit-card', 'Debit Card' => 'fa-regular fa-credit-card'];
                                        foreach (JC_RENTAL_METHODS as $m): ?>
                                        <button type="button" class="jc-pill" data-vn-method="<?= jcE($m) ?>" aria-pressed="false"><i class="<?= $vnMethodIcons[$m] ?? 'fa-solid fa-wallet' ?>" aria-hidden="true"></i><?= jcE($m) ?></button>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="jc-form-group jc-full-width">
                                    <label class="jc-label" for="vn_pay_ref"><span id="vn_pay_ref_label">Reference number</span> <span class="jc-required">*</span></label>
                                    <input type="text" class="jc-input" id="vn_pay_ref" maxlength="100" autocomplete="off" placeholder="e.g. 1009 223 4471">
                                </div>
                                <div class="jc-form-group jc-full-width">
                                    <span class="jc-label" id="vn_proof_label">Proof of payment <span class="jc-required" id="vn_proof_req">*</span></span>
                                    <input type="file" id="vn_proof" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" hidden>
                                    <div class="jc-drop sc-vn-drop" id="vn_proof_drop" role="button" tabindex="0" aria-labelledby="vn_proof_label" aria-describedby="vn_proof_help">
                                        <i class="fa-solid fa-upload" aria-hidden="true"></i>
                                        <div><strong>Click or drag the receipt here</strong></div>
                                        <div class="jc-help" id="vn_proof_help">GCash / bank screenshot or PDF, up to 5 MB</div>
                                    </div>
                                    <div class="jc-file-chip sc-vn-proof" id="vn_proof_file" hidden>
                                        <span class="jc-file-chip-icon"><img id="vn_proof_thumb" src="" alt="" hidden><i class="fa-solid fa-file-pdf" id="vn_proof_pdf" aria-hidden="true" hidden></i></span>
                                        <span class="jc-file-chip-text"><span class="jc-truncate" id="vn_proof_name"></span><span class="jc-help" id="vn_proof_size"></span></span>
                                        <button type="button" class="jc-btn jc-btn--icon" data-vn-proof-clear aria-label="Remove proof" data-jc-tip="Remove"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <label class="jc-check jc-full-width"><input type="checkbox" id="vn_pay_checked" class="form-check-input">
                                    <span><strong id="vn_pay_checked_text">I checked this payment in the GCash / bank account.</strong><br><span class="jc-help">It counts as completed revenue right away, paid by the organizer / client above.</span></span></label>
                            </div>
                            <p class="sc-vn-pay-later" id="vn_pay_later" hidden><i class="fa-regular fa-clock" aria-hidden="true"></i>Saved as Unpaid. Record the payment from the booking's details when the client pays.</p>
                        </section>
                        <div class="jc-form-group">
                            <label class="jc-label" for="vn_notes">Notes / requirements</label>
                            <textarea class="jc-input" id="vn_notes" rows="3" placeholder="Equipment needed, special setup, deposit info…"></textarea>
                        </div>
                    </form>
                </div>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="vnSubmitBtn" onclick="submitVenueBooking(this)">Create booking</button>
            </div>
        </div>
    </div>
</div>

<!-- Rebook a cancelled session / venue booking (sessions_ajax.php action=rebook) -->
<div class="modal fade" id="scRebookModal" tabindex="-1" aria-hidden="true" aria-labelledby="scRbTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="scRbTitle">Rebook</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body">
                <div class="jc-alert jc-alert--danger" id="scRbError" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div id="scRbErrorText"></div></div>
                <div class="sc-rb-head">
                    <span class="jc-avatar sc-cx-icon" id="scRbIcon" aria-hidden="true"><i class="fa-solid fa-dumbbell"></i></span>
                    <div class="jc-cell-text"><div class="jc-cell-name" id="scRbName"></div><div class="jc-cell-sub" id="scRbSub"></div></div>
                </div>
                <dl class="jc-kv sc-rb-kv">
                    <div><dt>Was booked for</dt><dd id="scRbWas"></dd></div>
                    <div><dt id="scRbWhoLabel">Trainer</dt><dd id="scRbWho"></dd></div>
                    <div class="sc-rb-full"><dt>Cancelled because</dt><dd id="scRbReason"></dd></div>
                </dl>
                <form id="scRbForm" class="jc-form-grid sc-rb-form" onsubmit="return false;">
                    <div class="jc-form-group jc-full-width">
                        <label class="jc-label" for="scRbDate">New date <span class="jc-required">*</span></label>
                        <input type="date" class="jc-input" id="scRbDate" min="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="scRbStart">Start <span class="jc-required">*</span></label>
                        <input type="time" class="jc-input" id="scRbStart" step="900" data-jc-time data-jc-time-min="05:00" data-jc-time-max="23:30" required>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="scRbEnd">End <span class="jc-required">*</span></label>
                        <input type="time" class="jc-input" id="scRbEnd" step="900" data-jc-time data-jc-time-end data-jc-time-min="05:30" data-jc-time-max="24:00" required>
                    </div>
                </form>
                <div class="sc-rb-day" id="scRbDay" aria-live="polite"></div>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="scRbSubmit" onclick="scRebookSubmit(this)"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Rebook</button>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/ui_modals/rental_payment.php'; ?>

<script>
(function () {
    'use strict';
    if (window._pageInit_sessions) return;
    window._pageInit_sessions = true;

    var page = document.getElementById('scPage');
    var grid = document.getElementById('sc-cal-grid');
    var TODAY = <?= json_encode(date('Y-m-d')) ?>;
    var TRAINERS = <?= json_encode(array_map(function ($t) { return ['id' => (int)$t['trainer_id'], 'name' => html_entity_decode((string)$t['trainer_name'], ENT_QUOTES, 'UTF-8'), 'active' => (int)$t['is_active'] === 1]; }, $trainers)) ?>;
    var D = window.jcDetail, escH = jcEsc;
    var H0 = 5, H1 = 24, HOUR = 52;   // hour grid: 5 AM – midnight, px per hour (a 1-hour block fits 3 lines)
    var MON = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    var DOW = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];

    // View: deep link > this visit's last choice > month
    var savedView = null; try { savedView = sessionStorage.getItem('jc-sc-view'); } catch (e) {}
    var state = {
        view: <?= json_encode($view) ?> || (['month', 'week', 'day'].indexOf(savedView) > -1 ? savedView : 'month'),
        date: <?= json_encode($date) ?>,
        trainer: <?= (int)$trainerFocus ?>
    };
    var evCache = {}, avCache = {}, allEvents = [], seq = 0;

    // ── Dates ───────────────────────────────────────────────────
    function $(id) { return document.getElementById(id); }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    function parse(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
    function addDays(s, n) { var d = parse(s); d.setDate(d.getDate() + n); return ymd(d); }
    function dowIdx(s) { return (parse(s).getDay() + 6) % 7; }   // Mon = 0
    function mondayOf(s) { return addDays(s, -dowIdx(s)); }
    function shortDate(s) { var d = parse(s); return MON[d.getMonth()].slice(0, 3) + ' ' + d.getDate(); }
    function longDate(s) { var d = parse(s); return DOW[dowIdx(s)] + ', ' + MON[d.getMonth()].slice(0, 3) + ' ' + d.getDate() + ', ' + d.getFullYear(); }
    function mins(t) { if (!t) return null; var p = String(t).split(':'); return (+p[0]) * 60 + (+p[1] || 0); }
    function fmtTime(t) {
        if (!t) return '';
        var p = String(t).split(':'), h = +p[0], m = +p[1] || 0;
        if (h === 24) return '12:00 AM';
        return (h % 12 || 12) + ':' + pad(m) + ' ' + (h >= 12 ? 'PM' : 'AM');
    }
    function fmtShort(t) {   // "9 AM", "9:30 AM"
        if (!t) return '';
        var p = String(t).split(':'), h = +p[0], m = +p[1] || 0;
        return (h % 12 || 12) + (m ? ':' + pad(m) : '') + ' ' + (h >= 12 && h < 24 ? 'PM' : 'AM');
    }
    function fmtDate(s) { return s ? jcFormat.date(s) : '—'; }
    function range() {
        if (state.view === 'day') return [state.date, state.date];
        if (state.view === 'week') { var m = mondayOf(state.date); return [m, addDays(m, 6)]; }
        var d = parse(state.date);
        var first = ymd(new Date(d.getFullYear(), d.getMonth(), 1)), last = ymd(new Date(d.getFullYear(), d.getMonth() + 1, 0));
        return [mondayOf(first), addDays(mondayOf(last), 6)];
    }
    function setTitle() {
        var r = range(), t;
        if (state.view === 'day') t = longDate(state.date);
        else if (state.view === 'week') t = shortDate(r[0]) + ' – ' + shortDate(r[1]) + ', ' + parse(r[1]).getFullYear();
        else { var d = parse(state.date); t = MON[d.getMonth()] + ' ' + d.getFullYear(); }
        $('sc-cal-title').textContent = t;
        document.querySelectorAll('#scCalCard [data-sc-view]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-sc-view') === state.view ? 'true' : 'false'); });
    }

    // ── Events ──────────────────────────────────────────────────
    function evTitle(ev) { return ev.type === 'session' ? (ev.member || ev.title) : String(ev.title || '').replace(/^(?:\u{1F3DF}|⛔)️?\s*/u, ''); }
    function evClass(ev) {
        if (ev.type === 'venue') return 'is-accent';
        if (ev.type === 'timeoff') return ev.status === 'Approved' ? 'is-danger' : 'is-warning';
        return { Scheduled: 'is-info', Confirmed: 'is-success', Completed: 'is-success', Cancelled: 'is-neutral is-cancelled', 'No-Show': 'is-warning', Rescheduled: 'is-neutral' }[ev.status] || 'is-neutral';
    }
    function evOpen(ev) {
        return ev.type === 'timeoff' ? 'showTimeoffDetail(' + ev.rid + ')'
             : ev.type === 'venue'   ? 'showVenueDetail(' + ev.bid + ')'
             : 'showSessionDetail(' + ev.sid + ')';
    }
    function evLabel(ev) {
        if (ev.type === 'timeoff') return (ev.trainer || 'Trainer') + ' · time off ' + (ev.status === 'Pending' ? '(pending)' : '');
        if (ev.type === 'venue') return evTitle(ev) + ' · ' + fmtTime(ev.start) + '–' + fmtTime(ev.end) + (ev.sub ? ' · ' + ev.sub : '') + (ev.pay ? ' · ' + ev.pay : '');
        return fmtTime(ev.start) + (ev.end ? '–' + fmtTime(ev.end) : '') + ' · ' + evTitle(ev) + ' · ' + (ev.trainer || 'No trainer') + (ev.stype ? ' · ' + ev.stype : '') + ' · ' + ev.status;
    }
    function visible(ev) {
        if (!state.trainer) return true;
        if (ev.type === 'venue') return false;
        return +ev.tid === state.trainer;
    }
    function byDate(events) {
        var map = {};
        events.forEach(function (ev) {
            if (ev.type === 'timeoff') {
                for (var d = ev.date; d <= ev.dateEnd; d = addDays(d, 1)) (map[d] = map[d] || []).push(ev);
            } else (map[ev.date] = map[ev.date] || []).push(ev);
        });
        return map;
    }
    function fetchJson(url) {
        return fetch(url, { credentials: 'same-origin' }).then(function (r) {
            if (r.status === 401 || r.redirected) { if (window.jcSessionExpired) jcSessionExpired('../login.php'); throw new Error('expired'); }
            return r.json();
        });
    }
    function getEvents(from, to) {
        var key = from + '/' + to;
        if (evCache[key]) return Promise.resolve(evCache[key]);
        return fetchJson('sessions_ajax.php?ajax=events&from=' + from + '&to=' + to).then(function (d) { evCache[key] = Array.isArray(d) ? d : []; return evCache[key]; });
    }
    function getAvail(day) {
        var key = day + '/' + state.trainer;
        if (avCache[key]) return Promise.resolve(avCache[key]);
        return fetchJson('trainer_availability_ajax.php?ajax=range&from=' + day + '&to=' + day + (state.trainer ? '&trainer=' + state.trainer : ''))
            .then(function (d) { if (d && d.success) avCache[key] = d; return d; })
            .catch(function () { return null; });
    }

    // ── Render ──────────────────────────────────────────────────
    function render() {
        var my = ++seq, r = range();
        setTitle();
        try { sessionStorage.setItem('jc-sc-view', state.view); } catch (e) {}
        grid.setAttribute('aria-busy', 'true');
        if (!grid.firstElementChild || grid.querySelector('.jc-loading')) grid.innerHTML = '<div class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>Loading calendar…</div>';
        var jobs = [getEvents(r[0], r[1])];
        if (state.view === 'day') jobs.push(getAvail(state.date));
        Promise.all(jobs).then(function (res) {
            if (my !== seq) return;
            grid.removeAttribute('aria-busy');
            allEvents = res[0];
            var events = res[0].filter(visible);
            if (state.view === 'month') renderMonth(events);
            else if (state.view === 'week') renderWeek(events);
            else renderDay(events, res[1]);
        }).catch(function (err) {
            if (my !== seq || (err && err.message === 'expired')) return;
            grid.removeAttribute('aria-busy');
            grid.innerHTML = D.error('Could not load the calendar. Check your connection and try again.');
        });
    }

    function chip(ev) {
        var t = ev.type === 'session' ? '<b>' + escH(fmtShort(ev.start)) + '</b>' : (ev.type === 'venue' ? '<i class="fa-solid fa-building" aria-hidden="true"></i>' : '<i class="fa-solid fa-umbrella-beach" aria-hidden="true"></i>');
        var name = ev.type === 'timeoff' ? (ev.trainer || 'Trainer') : evTitle(ev);
        return '<button type="button" class="jc-cal-ev ' + evClass(ev) + '" onclick="' + evOpen(ev) + '" title="' + escH(evLabel(ev)) + '">' + t + '<span>' + escH(name) + '</span></button>';
    }
    function sortDay(evs) {
        var order = { timeoff: 0, session: 1, venue: 1 };
        return evs.slice().sort(function (a, b) { return (order[a.type] - order[b.type]) || String(a.start || '').localeCompare(String(b.start || '')); });
    }

    function renderMonth(events) {
        var r = range(), map = byDate(events), cur = parse(state.date).getMonth();
        var h = '<div class="jc-cal-dow">' + DOW.map(function (x, i) { return '<div' + (i > 4 ? ' class="is-weekend"' : '') + '>' + x + '</div>'; }).join('') + '</div><div class="jc-cal-month jc-sc-month">';
        for (var d = r[0]; d <= r[1]; d = addDays(d, 1)) {
            var other = parse(d).getMonth() !== cur, evs = sortDay(map[d] || []), max = 3, inner = '';
            for (var i = 0; i < evs.length && i < max; i++) inner += chip(evs[i]);
            if (evs.length > max) inner += '<button type="button" class="jc-cal-more" data-sc-goto="' + d + '">+' + (evs.length - max) + '<span class="jc-cal-more-word"> more</span></button>';
            var add = other || d < TODAY ? '' : '<button type="button" class="jc-cal-add" onclick="openVenueModalDate(\'' + d + '\')" aria-label="Book venue on ' + escH(longDate(d)) + '" data-jc-tip="Book venue"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>';
            h += '<div class="jc-cal-day' + (other ? ' is-other' : '') + (d === TODAY ? ' is-today' : '') + (dowIdx(d) > 4 ? ' is-weekend' : '') + '" data-date="' + d + '">'
               + add + '<button type="button" class="jc-cal-daynum" data-sc-goto="' + d + '" aria-label="Open ' + escH(longDate(d)) + '">' + parse(d).getDate() + '</button>' + inner + '</div>';
        }
        grid.innerHTML = h + '</div>';
    }

    // Overlapping items share their time slot side by side (col / ncol); grp = their cluster
    function layoutCols(list) {
        list.sort(function (a, b) { return a.s - b.s || b.e - a.e; });
        var group = [], end = -1, g = 0;
        function flush() {
            var cols = [];
            group.forEach(function (ev) { var c = 0; while (cols[c] !== undefined && cols[c] > ev.s) c++; cols[c] = ev.e; ev.col = c; ev.grp = g; });
            group.forEach(function (ev) { ev.ncol = cols.length; });
            group = []; end = -1; g++;
        }
        list.forEach(function (ev) { if (group.length && ev.s >= end) flush(); group.push(ev); end = Math.max(end, ev.e); });
        if (group.length) flush();
        return list;
    }
    function timed(evs) {
        return evs.filter(function (ev) { return ev.type !== 'timeoff' && ev.start; }).map(function (ev) {
            var s = Math.max(H0 * 60, mins(ev.start)), e = mins(ev.end);
            if (e === null || e <= s) e = s + 60;
            return { ev: ev, s: s, e: Math.min(H1 * 60, e) };
        });
    }
    function block(it, showTrainer) {
        var ev = it.ev, top = (it.s - H0 * 60) / 60 * HOUR, hgt = Math.max(22, (it.e - it.s) / 60 * HOUR - 2);
        var w = 100 / it.ncol, left = it.col * w, compact = hgt < 30, twoLine = hgt < 48;   // one line · time + name · + trainer / type
        var line2 = ev.type === 'venue' ? (ev.sub || 'Venue') : (showTrainer ? (ev.trainer || 'No trainer') : (ev.stype || ev.status));
        return '<button type="button" class="jc-tg-ev ' + evClass(ev) + (compact ? ' is-compact' : '') + '" onclick="' + evOpen(ev) + '" title="' + escH(evLabel(ev)) + '"'
             + ' style="top:' + top + 'px;height:' + hgt + 'px;left:calc(' + left + '% + 2px);width:calc(' + w + '% - 4px)">'
             + '<span class="jc-tg-ev-time">' + escH(fmtShort(ev.start)) + (compact ? '' : (ev.end ? ' – ' + escH(fmtShort(ev.end)) : '')) + '</span>'
             + '<span class="jc-tg-ev-title">' + escH(evTitle(ev)) + '</span>'
             + (twoLine ? '' : '<span class="jc-tg-ev-sub">' + escH(line2) + '</span>') + '</button>';
    }
    function hm(m) { return pad(Math.floor(m / 60)) + ':' + pad(m % 60); }
    // Week columns are narrow: 3+ items at once become one block ("9 AM · 4 sessions") that opens the day
    function placeWeek(items, day) {
        var groups = {}, out = '';
        items.forEach(function (it) { (groups[it.grp] = groups[it.grp] || []).push(it); });
        Object.keys(groups).forEach(function (k) {
            var list = groups[k];
            if (list[0].ncol <= 2) { list.forEach(function (it) { out += block(it, true); }); return; }
            var s = Math.min.apply(null, list.map(function (x) { return x.s; })), e = Math.max.apply(null, list.map(function (x) { return x.e; }));
            var top = (s - H0 * 60) / 60 * HOUR, hgt = Math.max(36, (e - s) / 60 * HOUR - 2);
            var names = list.map(function (it) { return evTitle(it.ev); });
            out += '<button type="button" class="jc-tg-ev jc-tg-ev--stack" data-sc-goto="' + day + '" title="' + escH(list.length + ' at ' + fmtShort(hm(s)) + ': ' + names.join(', ')) + '"'
                 + ' style="top:' + top + 'px;height:' + hgt + 'px;left:2px;width:calc(100% - 4px)">'
                 + '<span class="jc-tg-ev-time">' + escH(fmtShort(hm(s))) + ' · ' + list.length + ' bookings</span>'
                 + '<span class="jc-tg-ev-title">' + escH(names.join(', ')) + '</span></button>';
        });
        return out;
    }
    function hoursCol() {
        var h = '<div class="jc-tg-hours" aria-hidden="true">';
        for (var x = H0; x < H1; x++) h += '<div><span>' + (x === 12 ? '12 PM' : x > 12 ? (x - 12) + ' PM' : x + ' AM') + '</span></div>';
        return h + '</div>';
    }
    function nowLine(d) {
        if (d !== TODAY) return '';
        var n = new Date(), m = n.getHours() * 60 + n.getMinutes();
        if (m < H0 * 60 || m > H1 * 60) return '';
        return '<div class="jc-tg-now" style="top:' + ((m - H0 * 60) / 60 * HOUR) + 'px" aria-hidden="true"></div>';
    }
    function gridStyle(cols, minCol) {
        return 'style="--cols:' + cols + ';--hour-h:' + HOUR + 'px;--tg-h:' + ((H1 - H0) * HOUR) + 'px;min-width:' + (64 + cols * minCol) + 'px"';
    }

    function renderWeek(events) {
        var r = range(), map = byDate(events), dates = [];
        for (var i = 0; i < 7; i++) dates.push(addDays(r[0], i));
        var head = '', allday = '', cols = '', anyAllDay = false;
        dates.forEach(function (d, k) {
            var evs = map[d] || [], offs = evs.filter(function (ev) { return ev.type === 'timeoff'; });
            if (offs.length) anyAllDay = true;
            head += '<div class="' + (d === TODAY ? 'is-today' : '') + (k > 4 ? ' is-weekend' : '') + '"><button type="button" class="jc-tg-dayhead" data-sc-goto="' + d + '" aria-label="Open ' + escH(longDate(d)) + '">'
                  + DOW[k] + '<b>' + parse(d).getDate() + '</b></button></div>';
            allday += '<div>' + offs.map(chip).join('') + '</div>';
            var items = layoutCols(timed(evs));
            cols += '<div class="jc-tg-col' + (d === TODAY ? ' is-today' : '') + (k > 4 ? ' is-weekend' : '') + '">' + placeWeek(items, d) + nowLine(d) + '</div>';
        });
        grid.innerHTML = '<div class="jc-tg" ' + gridStyle(7, 96) + '>'
            + '<div class="jc-tg-row jc-tg-head"><div></div>' + head + '</div>'
            + (anyAllDay ? '<div class="jc-tg-row jc-tg-allday"><div>Time off</div>' + allday + '</div>' : '')
            + '<div class="jc-tg-row jc-tg-body">' + hoursCol() + cols + '</div></div>';
    }

    // Day: one column per trainer (working hours shaded), then Venue / No trainer when needed
    function renderDay(events, av) {
        var d = state.date, evs = events.filter(function (ev) { return ev.type === 'timeoff' ? (d >= ev.date && d <= ev.dateEnd) : ev.date === d; });
        var avDay = av && av.days ? av.days[d] || {} : {};
        var list = (av && av.trainers ? av.trainers : TRAINERS.filter(function (t) { return t.active && (!state.trainer || t.id === state.trainer); })).map(function (t) {
            return { id: t.id, name: t.name, initials: t.initials || (t.name || '?').split(/\s+/).map(function (w) { return w.charAt(0); }).join('').slice(0, 2).toUpperCase(), photo: t.photo || '', cell: avDay[t.id] || null };
        });
        if (state.trainer && !list.some(function (t) { return t.id === state.trainer; })) {
            var tt = TRAINERS.filter(function (t) { return t.id === state.trainer; })[0];
            if (tt) list.push({ id: tt.id, name: tt.name, initials: tt.name.split(/\s+/).map(function (w) { return w.charAt(0); }).join('').slice(0, 2).toUpperCase(), photo: '', cell: null });
        }
        var columns = list.map(function (t) {
            return { key: 't' + t.id, t: t, items: evs.filter(function (ev) { return ev.type === 'session' && +ev.tid === t.id; }),
                     off: evs.filter(function (ev) { return ev.type === 'timeoff' && +ev.tid === t.id; }) };
        });
        var venue = evs.filter(function (ev) { return ev.type === 'venue'; });
        var orphan = evs.filter(function (ev) { return ev.type === 'session' && (!ev.tid || !list.some(function (t) { return t.id === +ev.tid; })); });
        if (venue.length) columns.push({ key: 'venue', label: 'Venue', icon: 'fa-building', items: venue, off: [] });
        if (orphan.length && !state.trainer) columns.push({ key: 'none', label: 'No trainer', icon: 'fa-user-slash', items: orphan, off: [] });
        if (!columns.length) {
            grid.innerHTML = '<div class="jc-empty"><i class="fa-solid fa-calendar-day" aria-hidden="true"></i><p class="jc-empty-title">Nothing on ' + escH(longDate(d)) + '</p><p class="jc-empty-text">No trainers on the roster and no bookings this day.</p></div>';
            return;
        }
        var head = '', body = '';
        columns.forEach(function (c) {
            var sub = '', shade = '';
            if (c.t) {
                var cell = c.t.cell, approvedOff = c.off.some(function (o) { return o.status === 'Approved'; });
                var pic = c.t.photo ? '<img src="' + escH(c.t.photo) + '" alt="" data-initials="' + escH(c.t.initials) + '" onerror="jcAvatarFallback(this)">' : escH(c.t.initials);
                if (approvedOff || (cell && cell.state === 'timeoff')) sub = '<span class="jc-tg-tag is-timeoff">Time off</span>';
                else if (cell && cell.state === 'blocked') sub = '<span class="jc-tg-tag">Unavailable</span>';
                else if (cell && cell.state === 'off') sub = '<span class="jc-tg-tag">Day off</span>';
                else if (cell && cell.start) sub = escH(fmtShort(cell.start) + ' – ' + fmtShort(cell.end)) + (cell.state === 'custom' ? ' <span class="jc-tg-tag is-custom">this date</span>' : '');
                else sub = '<span class="jc-tg-tag">No hours set</span>';
                if (c.off.some(function (o) { return o.status === 'Pending'; })) sub += ' <span class="jc-tg-tag is-pending">time off pending</span>';
                var np = String(c.t.name || '').trim().split(/\s+/), shortName = np.length > 1 ? np[0] + ' ' + np[np.length - 1].charAt(0) + '.' : np[0];
                head += '<div title="' + escH(c.t.name) + '"><div class="jc-tg-who"><span class="jc-avatar">' + pic + '</span><span class="jc-cell-text"><span class="jc-cell-name">' + escH(shortName) + '</span><span class="jc-cell-sub">' + sub + '</span></span></div></div>';
                // shade the hours this trainer isn't working
                var a = cell && cell.start ? mins(cell.start) : null, b = cell && cell.end ? mins(cell.end) : null;
                if (a === null || approvedOff) shade = '<div class="jc-tg-off" style="top:0;height:100%"></div>';
                else {
                    if (a > H0 * 60) shade += '<div class="jc-tg-off" style="top:0;height:' + ((a - H0 * 60) / 60 * HOUR) + 'px"></div>';
                    if (b < H1 * 60) shade += '<div class="jc-tg-off" style="top:' + ((b - H0 * 60) / 60 * HOUR) + 'px;bottom:0"></div>';
                }
            } else {
                head += '<div><div class="jc-tg-who"><span class="jc-avatar"><i class="fa-solid ' + c.icon + '" aria-hidden="true"></i></span><span class="jc-cell-text"><span class="jc-cell-name">' + escH(c.label) + '</span><span class="jc-cell-sub">' + c.items.length + ' booking' + (c.items.length === 1 ? '' : 's') + '</span></span></div></div>';
            }
            var items = layoutCols(timed(c.items));
            body += '<div class="jc-tg-col">' + shade + items.map(function (it) { return block(it, false); }).join('') + nowLine(d) + '</div>';
        });
        grid.innerHTML = '<div class="jc-tg jc-tg--day" ' + gridStyle(columns.length, 128) + '>'
            + '<div class="jc-tg-row jc-tg-head"><div></div>' + head + '</div>'
            + '<div class="jc-tg-row jc-tg-body">' + hoursCol() + body + '</div></div>';
    }

    // ── Toolbar + clicks ────────────────────────────────────────
    window.scGoto = function (view, date) { state.view = view; state.date = date || TODAY; render(); $('scCalCard').scrollIntoView({ behavior: 'smooth', block: 'start' }); };
    $('scCalCard').addEventListener('click', function (e) {
        var b;
        if ((b = e.target.closest('[data-sc-goto]'))) { state.view = 'day'; state.date = b.getAttribute('data-sc-goto'); render(); return; }
        if ((b = e.target.closest('[data-sc-view]'))) { state.view = b.getAttribute('data-sc-view'); render(); return; }
        if ((b = e.target.closest('[data-sc-nav]'))) {
            var step = parseInt(b.getAttribute('data-sc-nav'), 10);
            if (!step) state.date = TODAY;
            else if (state.view === 'day') state.date = addDays(state.date, step);
            else if (state.view === 'week') state.date = addDays(state.date, 7 * step);
            else { var d = parse(state.date); state.date = ymd(new Date(d.getFullYear(), d.getMonth() + step, 1)); }
            render();
            return;
        }
        // phones: month chips are colour bars — tapping a day opens it
        if (window.matchMedia('(max-width: 575.98px)').matches) {
            var day = e.target.closest('.jc-sc-month .jc-cal-day[data-date]');
            if (day && !e.target.closest('.jc-cal-add')) { state.view = 'day'; state.date = day.getAttribute('data-date'); render(); }
        }
    });
    $('scTrainer').addEventListener('change', function () { state.trainer = parseInt(this.value, 10) || 0; render(); });
    // The title opens a year · month · day picker (jc-ui.js jcCalJump), so a far date is one pick, not many Next clicks
    if (window.jcCalJump) jcCalJump($('sc-cal-title'), { get: function () { return { date: state.date, view: state.view }; },
                                                         pick: function (d) { state.date = d; render(); } });
    // keep the week/day "now" line moving
    if (window._scNowTimer) clearInterval(window._scNowTimer);
    window._scNowTimer = setInterval(function () {
        if (!grid.isConnected) { clearInterval(window._scNowTimer); return; }
        if (state.view !== 'month' && grid.querySelector('.jc-tg-now')) render();
    }, 5 * 60 * 1000);

    // ── Detail modal ────────────────────────────────────────────
    var detailSeq = 0; // a late session fetch must not overwrite a newer detail view
    function showDetail(title, bodyHtml, footerHtml) {
        detailSeq++;
        $('scDetailTitle').textContent = title;
        $('scDetailBody').innerHTML = bodyHtml;
        $('scDetailFooter').innerHTML = (footerHtml || '') + '<button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>';
        bootstrap.Modal.getOrCreateInstance($('scDetailModal')).show();
    }
    window.closeDetailModal = function () { var m = bootstrap.Modal.getInstance($('scDetailModal')); if (m) m.hide(); };
    function statusBadge(status) {
        var v = { Scheduled: 'info', Confirmed: 'success', Completed: 'success', Cancelled: 'neutral', 'No-Show': 'warning', Rescheduled: 'neutral',
                  Pending: 'warning', Approved: 'danger', Rejected: 'neutral' }[status] || 'neutral';
        return '<span class="jc-badge jc-badge--' + v + '">' + escH(status || '—') + '</span>';
    }
    function initials(name) { return (name || '?').trim().split(/\s+/).map(function (w) { return (w[0] || '').toUpperCase(); }).join('').slice(0, 2) || '?'; }
    function actBtn(label, icon, onclick, cls) {
        return '<button type="button" class="jc-btn ' + (cls || 'jc-btn--secondary') + '" onclick="' + onclick + '">' + (icon ? '<i class="fa-solid ' + icon + '" aria-hidden="true"></i>' : '') + label + '</button>';
    }
    // every write carries the CSRF token (sessions_ajax.php refuses a POST without it)
    var SC_CSRF = <?= json_encode(csrf_token()) ?>;
    function postTo(url, fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        fd.append('csrf_token', SC_CSRF);
        return fetch(url, { method: 'POST', body: fd }).then(function (r) {
            if (r.status === 401) { if (window.jcSessionExpired) jcSessionExpired('../login.php'); throw new Error('expired'); }
            return r.json();
        });
    }
    function post(fields) { return postTo('sessions_ajax.php', fields); }
    // run fn once a modal has finished hiding (opening another modal mid-transition leaves a stuck backdrop)
    function afterHidden(id, fn) {
        var el = $(id);
        if (el && el.style.display === 'block') { el.addEventListener('hidden.bs.modal', function () { fn(); }, { once: true }); var m = bootstrap.Modal.getInstance(el); if (m) m.hide(); }
        else fn();
    }
    function fail(title, message) { jcAlert({ title: title, text: message || 'Something went wrong. Please try again.', variant: 'danger' }); }
    // after any change: the calendar re-reads its data, the stats + time-off queue refresh in place
    function refreshAll() { evCache = {}; avCache = {}; render(); if (window.jcLiveRefresh) jcLiveRefresh('ba-sessions'); }

    window.showSessionDetail = function (sid) {
        showDetail('Session details', D.loading('Loading…'));
        var mySeq = detailSeq;
        fetchJson('sessions_ajax.php?ajax=get_session&id=' + sid)
            .then(function (res) {
                if (mySeq !== detailSeq) return;
                if (!res.success) { $('scDetailBody').innerHTML = D.error('Could not load this session.'); return; }
                var s = res.session;
                $('scDetailBody').innerHTML =
                    D.head({ initials: initials(jcDecode(s.member_name || 'M')), name: s.member_name || '—', code: s.member_code, badges: statusBadge(s.status) }) +
                    D.section('Session', 'fa-calendar-check', D.grid([
                        { label: 'Date', value: fmtDate(s.session_date) },
                        { label: 'Time', value: fmtTime(s.start_time) + (s.end_time ? ' – ' + fmtTime(s.end_time) : '') },
                        { label: 'Trainer', value: s.trainer_name, empty: 'Not assigned' },
                        { label: 'Type', value: s.session_type, empty: '—' },
                        { label: 'Branch', value: s.branch_name, empty: '—' },
                        { label: 'Goal', value: s.fitness_goal, empty: '—' },
                        s.status === 'Cancelled' ? { label: 'Cancelled because', value: s.cancellation_reason, empty: 'No reason given', full: true, wrap: true } : null,
                        s.notes ? { label: 'Notes', value: s.notes, full: true, wrap: true } : null
                    ])) +
                    (s.rebook && !s.rebook.ok ? '<p class="jc-detail-note sc-rb-no"><i class="fa-solid fa-lock" aria-hidden="true"></i> Can\'t rebook: ' + escH(s.rebook.why) + '</p>' : '');
                // view only: confirming / cancelling / closing out a session is between the trainer and the member
                var acts = '';
                if (s.rebook && s.rebook.ok) { rbStore['session' + sid] = s.rebook.data; acts += actBtn('Rebook', 'fa-calendar-plus', 'scRebookKey(\'session' + sid + '\')', 'jc-btn--primary'); }
                $('scDetailFooter').innerHTML = acts + '<button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>';
            })
            .catch(function () { if (mySeq === detailSeq) $('scDetailBody').innerHTML = D.error('Could not load this session.'); });
    };

    window.showTimeoffDetail = function (rid) {
        var ev = allEvents.filter(function (e) { return e.type === 'timeoff' && e.rid === rid; })[0];
        if (!ev) return;
        showDetail('Time-off request',
            D.head({ initials: initials(jcDecode(ev.trainer || 'T')), name: ev.trainer || 'Trainer', code: 'Time-off request', badges: statusBadge(ev.status) }) +
            D.section('Request', 'fa-calendar-days', D.grid([
                { label: 'From', value: fmtDate(ev.date) },
                { label: 'To', value: fmtDate(ev.dateEnd) },
                { label: 'Reason', value: ev.reason, empty: '—', full: true, wrap: true }
            ])),
            ev.status === 'Pending'
                ? actBtn('Reject', '', 'handleTimeoff(' + rid + ',\'reject\')', 'jc-btn--ghost') + actBtn('Approve', 'fa-check', 'handleTimeoff(' + rid + ',\'approve\')', 'jc-btn--primary')
                : '');
    };

    // ── Venue booking details: the booking, its rental fee + payments, and what can be done ──
    // (sessions_ajax.php?ajax=get_venue_booking; payments through rental_payments_ajax.php)
    var venue = null;   // the booking on screen
    function money(n) { return jcFormat.money(Number(n) || 0); }
    window.showVenueDetail = function (bid, quiet) {
        if (!quiet) showDetail('Venue booking', D.loading('Loading…'));
        var mySeq = detailSeq;
        fetchJson('sessions_ajax.php?ajax=get_venue_booking&id=' + bid)
            .then(function (res) {
                if (mySeq !== detailSeq) return;
                if (!res.success) { $('scDetailBody').innerHTML = D.error(res.message || 'Could not load this booking.'); return; }
                renderVenue(res.booking);
            })
            .catch(function (e) { if (mySeq === detailSeq && e.message !== 'expired') $('scDetailBody').innerHTML = D.error('Could not load this booking.'); });
    };
    function renderVenue(b) {
        venue = b;
        var r = b.rental, cancelled = b.status === 'Cancelled', id = b.booking_id;
        var badges = statusBadge(b.status) + (r.status !== 'none' ? '<span class="jc-badge jc-badge--' + escH(r.variant) + '">' + escH(r.label) + '</span>' : '');
        $('scDetailBody').innerHTML =
            '<div class="jc-detail-head"><div class="jc-detail-name">' + escH(b.title) + '</div><div class="jc-detail-code">' + escH(b.type || 'Venue booking') + '</div>'
            + '<div class="jc-detail-badges">' + badges + '</div></div>'
            + D.section('Booking', 'fa-building', D.grid([
                { label: 'Date', value: fmtDate(b.date) },
                { label: 'Time', value: fmtTime(b.start) + ' – ' + fmtTime(b.end) },
                { label: 'Organizer / client', value: b.organizer, empty: '—' },
                { label: 'Expected capacity', value: b.capacity ? String(b.capacity) : '', empty: '—' },
                cancelled ? { label: 'Cancelled', value: b.cancelled_at ? jcFormat.dateTime(b.cancelled_at) : '', empty: '—' } : null,
                cancelled ? { label: 'Reason', value: b.cancel_reason, empty: 'No reason given' } : null,
                !cancelled && b.rebooked_at ? { label: 'Rebooked', value: jcFormat.dateTime(b.rebooked_at), full: true } : null,
                b.notes ? { label: 'Notes', value: b.notes, full: true, wrap: true } : null
              ]))
            + D.section('Rental & payments', 'fa-receipt', rentalBlock(b))
            + (b.rebook && !b.rebook.ok ? '<p class="jc-detail-note sc-rb-no"><i class="fa-solid fa-lock" aria-hidden="true"></i> Can\'t rebook: ' + escH(b.rebook.why) + '</p>' : '');
        var acts = '';
        if (b.can_cancel) acts += actBtn('Cancel booking', 'fa-ban', 'cancelVenueBooking(' + id + ')', 'jc-btn--ghost');
        if (!cancelled && (r.fee === null || r.balance > 0)) acts += actBtn('Record payment', 'fa-receipt', 'scRecordPayment(' + id + ')', 'jc-btn--primary');
        if (b.rebook && b.rebook.ok) { rbStore['venue' + id] = b.rebook.data; acts += actBtn('Rebook', 'fa-calendar-plus', 'scRebookKey(\'venue' + id + '\')', 'jc-btn--primary'); }
        $('scDetailFooter').innerHTML = acts + '<button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>';
    }
    function rentalBlock(b) {
        var r = b.rental, cancelled = b.status === 'Cancelled';
        var third = cancelled ? { label: r.status === 'refunded' ? 'Refunded' : 'Balance', value: r.status === 'refunded' ? money(r.refunded) : '—' }
                              : { label: 'Balance due', value: r.fee === null ? '—' : money(r.balance) };
        var h = D.metrics([{ label: 'Rental fee', value: r.fee === null ? 'No charge' : money(r.fee) }, { label: 'Paid', value: money(r.paid) }, third]);
        if (!cancelled) {
            h += '<div class="sc-fee-row" data-sc-fee>'
               + '<span class="jc-help">' + (r.fee === null ? 'No rental fee set — add one to take payments.' : 'Agreed fee for this booking.') + '</span>'
               + '<button type="button" class="sc-link" data-sc-act="fee-edit">' + (r.fee === null ? 'Set fee' : 'Edit fee') + '</button>'
               + '<div class="sc-fee-edit" hidden><label class="jc-sr-only" for="scFeeInput">Rental fee</label>'
               + '<input type="number" class="jc-input" id="scFeeInput" min="0" step="0.01" placeholder="e.g. 2500" value="' + (r.fee === null ? '' : r.fee) + '">'
               + '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-sc-act="fee-save">Save</button>'
               + '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-sc-act="fee-cancel">Cancel</button></div></div>';
        }
        if (!b.payments.length) return h + '<p class="jc-detail-note sc-pay-empty">' + (r.fee === null ? 'Nothing to collect.' : 'No payments recorded yet.') + '</p>';
        return h + D.list(b.payments.map(function (p) {
            var meta = [p.receipt, jcFormat.date(p.date), p.recorded_by ? 'by ' + p.recorded_by : ''].filter(Boolean).join(' · ');
            return '<div class="jc-detail-list-item sc-pay-row' + (p.status !== 'Completed' ? ' is-void' : '') + '">'
                 + '<div class="sc-pay-main"><div><strong>' + escH(money(p.amount)) + '</strong> · ' + escH(p.method) + (p.reference ? ' · Ref ' + escH(p.reference) : '') + '</div>'
                 + '<div class="jc-cell-sub">' + escH(meta) + (p.payer ? ' · paid by ' + escH(p.payer) : '') + '</div></div>'
                 + '<div class="sc-pay-actions">' + jcStatusBadge(p.status)
                 + (p.proof ? '<a class="jc-btn jc-btn--icon" href="' + escH(p.proof) + '" target="_blank" rel="noopener" data-jc-tip="Open proof" aria-label="Open proof of payment"><i class="fa-solid fa-paperclip" aria-hidden="true"></i></a>' : '')
                 + (p.status === 'Completed' ? '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-sc-act="refund" data-pid="' + p.id + '" data-amt="' + p.amount + '">Refund</button>' : '')
                 + '</div></div>';
        }));
    }
    // fee edit / save, refund — delegated, so a re-render needs no rebinding
    $('scDetailBody').addEventListener('click', function (e) {
        var a = e.target.closest('[data-sc-act]'); if (!a || !venue) return;
        var act = a.getAttribute('data-sc-act'), row = a.closest('[data-sc-fee]');
        if (act === 'fee-edit' || act === 'fee-cancel') {
            row.querySelector('.sc-fee-edit').hidden = act === 'fee-cancel';
            row.querySelector('[data-sc-act="fee-edit"]').hidden = act === 'fee-edit';
            if (act === 'fee-edit') $('scFeeInput').focus();
            return;
        }
        if (act === 'fee-save') {
            var bid = venue.booking_id;
            jcBtnLoading(a, true);
            postTo('rental_payments_ajax.php', { action: 'set_fee', booking_id: bid, rental_fee: $('scFeeInput').value.trim() })
                .then(function (res) {
                    jcBtnLoading(a, false);
                    if (!res.success) { fail('Fee not saved', res.message); return; }
                    jcToast(res.message, 'success');
                    showVenueDetail(bid, true); refreshAll();
                })
                .catch(function () { jcBtnLoading(a, false); fail('Fee not saved'); });
            return;
        }
        if (act === 'refund') scRefundPayment(+a.getAttribute('data-pid'), +a.getAttribute('data-amt'));
    });
    window.scRecordPayment = function (bid) {
        afterHidden('scDetailModal', function () {
            jcRentalPayOpen({ bookingId: bid,
                onDone: function () { refreshAll(); afterHidden('rpModal', function () { showVenueDetail(bid); }); },
                onClose: function (x) { if (x.feeChanged) refreshAll(); } });
        });
    };
    // Dialog fields (jcConfirm removes its markup before resolving): keep their values as they change
    if (!window._scDlgBound) {
        window._scDlgBound = true;
        document.addEventListener('input', function (e) {
            if (!e.target) return;
            if (e.target.id === 'scRefundReason') window._scRefundReason = e.target.value;
            if (e.target.id === 'scCancelReason') window._scCancelReason = e.target.value;
        });
        document.addEventListener('change', function (e) { if (e.target && e.target.name === 'scCancelRefund') window._scCancelRefund = e.target.value; });
    }
    // refund one payment
    window.scRefundPayment = function (pid, amount) {
        var bid = venue && venue.booking_id;
        window._scRefundReason = '';
        jcConfirm({ title: 'Refund ' + money(amount) + '?', variant: 'warning', icon: 'fa-rotate-left', confirmText: 'Mark refunded', cancelText: 'Back',
            html: '<p class="jc-dialog-text">The payment is marked refunded and leaves revenue. Hand the money back the same way it was paid.</p>'
                + '<label class="jc-label sc-dialog-label" for="scRefundReason">Reason <span class="jc-help">(optional)</span></label>'
                + '<input type="text" class="jc-input" id="scRefundReason" maxlength="255" placeholder="e.g. Event postponed by the client">' })
            .then(function (ok) {
                if (!ok) return;
                postTo('rental_payments_ajax.php', { action: 'refund', payment_id: pid, reason: (window._scRefundReason || '').trim() })
                    .then(function (res) {
                        if (!res.success) { fail('Not refunded', res.message); return; }
                        jcToast(res.message, 'success');
                        if (bid) showVenueDetail(bid, true);
                        refreshAll();
                    })
                    .catch(function () { fail('Not refunded'); });
            });
    };

    // ── Confirmed actions (same endpoints and fields) ───────────
    // Cancel a venue booking: a reason, and — when money was collected — keep it or mark it refunded
    window.cancelVenueBooking = function (bid) {
        var paid = venue && venue.booking_id === bid ? venue.rental.paid : 0;
        window._scCancelReason = ''; window._scCancelRefund = 'keep';
        var html = '<p class="jc-dialog-text">The venue slot is freed on the calendar. You can rebook it later from Cancelled bookings.</p>'
            + '<label class="jc-label sc-dialog-label" for="scCancelReason">Reason <span class="jc-help">(optional)</span></label>'
            + '<input type="text" class="jc-input" id="scCancelReason" maxlength="255" placeholder="e.g. Client postponed the event">';
        if (paid > 0) {
            html += '<fieldset class="jc-av-resolve"><legend class="jc-sr-only">The ' + escH(money(paid)) + ' already paid</legend>'
                  + '<label><input type="radio" name="scCancelRefund" value="keep" checked><span><strong>Keep the ' + escH(money(paid)) + ' paid</strong><small>For a non-refundable deposit. It stays in revenue and carries over if the booking is rebooked.</small></span></label>'
                  + '<label><input type="radio" name="scCancelRefund" value="refund"><span><strong>Refund it</strong><small>The payments are marked refunded and leave revenue.</small></span></label></fieldset>';
        }
        jcConfirm({ title: 'Cancel this booking?', html: html, confirmText: 'Cancel booking', cancelText: 'Keep it', variant: 'danger' })
            .then(function (ok) {
                if (!ok) return;
                post({ action: 'cancel_venue_booking', booking_id: bid, reason: (window._scCancelReason || '').trim(), refund: window._scCancelRefund === 'refund' ? '1' : '0' })
                    .then(function (res) {
                        if (!res.success) { fail('Could not cancel', res.message); return; }
                        jcToast(res.message || 'Booking cancelled.', 'success');
                        closeDetailModal(); refreshAll();
                    })
                    .catch(function () { fail('Could not cancel'); });
            });
    };

    // Approving over booked sessions: one dialog lists them and asks what happens to them —
    // keep (trainer + members alerted, trainer picks new times) or cancel (members told why).
    // Same choice as Trainer Availability (trainer_availability.php), sent as resolve=keep|cancel.
    if (!window._jcAvResolveBound) {
        window._jcAvResolveBound = true;
        document.addEventListener('change', function (e) { if (e.target.name === 'avResolve') window._jcAvResolve = e.target.value; });
    }
    function bookedDialog(list, message) {
        var items = list.slice(0, 8).map(function (a) { return '<li><span>' + escH(a.label) + '</span>' + escH(a.member) + '</li>'; }).join('');
        var more = list.length > 8 ? '<li><span>…</span>and ' + (list.length - 8) + ' more</li>' : '';
        window._jcAvResolve = 'keep';
        return jcConfirm({
            title: 'Approve time-off?', variant: 'warning', icon: 'fa-calendar-xmark', confirmText: 'Approve', cancelText: 'Back',
            html: '<p class="jc-dialog-text">' + escH(message) + '</p><ul class="jc-av-affected">' + items + more + '</ul>'
                + '<fieldset class="jc-av-resolve"><legend class="jc-sr-only">What happens to these sessions</legend>'
                + '<label><input type="radio" name="avResolve" value="keep" checked><span><strong>Keep them booked</strong><small>The trainer and members get an alert. The trainer picks new times.</small></span></label>'
                + '<label><input type="radio" name="avResolve" value="cancel"><span><strong>Cancel them</strong><small>Each member is told why. The trainer books new sessions.</small></span></label>'
                + '</fieldset>'
        });
    }
    window.handleTimeoff = function (rid, decision) {
        var approve = decision === 'approve';
        var fields = { action: 'handle_timeoff', request_id: rid, decision: decision };
        function send(extra) {
            post(Object.assign({}, fields, extra))
                .then(function (res) {
                    if (res.needs_confirm) {   // a session was booked since the check
                        return bookedDialog(res.affected || [], res.message).then(function (ok) { if (ok) send({ confirm: '1', resolve: window._jcAvResolve || 'keep' }); });
                    }
                    if (!res.success) { fail('Could not update the request', res.message); return; }
                    jcToast(res.message || (approve ? 'Time-off approved.' : 'Time-off rejected.'), res.affected ? 'warning' : 'success');
                    closeDetailModal();
                    refreshAll();
                })
                .catch(function () { fail('Could not update the request'); });
        }
        if (!approve) {
            jcConfirm({ title: 'Reject time-off?', text: 'The trainer will be notified of the rejection.', confirmText: 'Reject', variant: 'danger' })
                .then(function (ok) { if (ok) send({}); });
            return;
        }
        post(Object.assign({}, fields, { check: '1' }))
            .then(function (res) {
                if (!res.success) { fail('Could not update the request', res.message); return; }
                var booked = res.booked || [];
                (booked.length
                    ? bookedDialog(booked, booked.length + ' booked session' + (booked.length === 1 ? ' falls' : 's fall') + ' within these dates.')
                    : jcConfirm({ title: 'Approve time-off?', text: 'This trainer will be marked unavailable for those dates.', confirmText: 'Approve', variant: 'info' })
                ).then(function (ok) { if (ok) send({ confirm: '1', resolve: booked.length ? (window._jcAvResolve || 'keep') : 'keep' }); });
            })
            .catch(function () { fail('Could not update the request'); });
    };

    // ── Venue booking modal ─────────────────────────────────────
    function vnError(msg) { $('vnErrorText').textContent = msg; $('vnError').hidden = !msg; if (msg) $('vnError').scrollIntoView({ block: 'nearest' }); }
    // payment problems show inside the Payment section, next to the fields
    function vnPayError(msg) { $('vn_pay_error_text').textContent = msg; $('vn_pay_error').hidden = !msg; }
    var VN_CARD = ['Credit Card', 'Debit Card'], VN_PROOF_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];
    var vnAmountTouched = false;   // the amount follows the fee until the BA types a deposit
    var vnEndAuto = true, vnEndSetting = false;   // End follows Start (+1 h) until the BA picks an end
    function hm(v) { var m = /^(\d{1,2}):(\d{2})/.exec(v || ''); return m ? (+m[1]) * 60 + (+m[2]) : null; }
    function hmStr(n) { return (n < 600 ? '0' : '') + Math.floor(n / 60) + ':' + (n % 60 < 10 ? '0' : '') + (n % 60); }
    // Start / End are hour · minutes · AM|PM pickers (jc-ui.js) over the time fields; "change" updates them
    function vnTimesSync() {
        var s = hm($('vn_start').value), e = hm($('vn_end').value);
        var len = s === null || e === null ? null : e - s;
        $('vn_dur').textContent = len === null ? 'The venue is open 5:00 AM to midnight.'
            : len <= 0 ? 'The end must be after the start.'
            : (len >= 60 ? Math.floor(len / 60) + (len >= 120 ? ' hours' : ' hour') : '') + (len % 60 ? (len >= 60 ? ' ' : '') + (len % 60) + ' min' : '');
    }
    $('vn_start').addEventListener('change', function () {
        var s = hm(this.value);
        if ((vnEndAuto || !$('vn_end').value) && s !== null) {   // an empty End is always filled in
            vnEndSetting = true;
            $('vn_end').value = hmStr(Math.min(s + 60, 1440));
            $('vn_end').dispatchEvent(new Event('change', { bubbles: true }));
            vnEndSetting = false;
        }
        vnTimesSync();
    });
    $('vn_end').addEventListener('change', function () { if (!vnEndSetting) vnEndAuto = false; vnTimesSync(); });

    function vnPayNow() { return $('vn_pay').getAttribute('data-when') !== 'later'; }
    function vnSetWhen(w) {
        $('vn_pay').setAttribute('data-when', w);
        $('vn_pay').querySelectorAll('[data-vn-when]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-vn-when') === w ? 'true' : 'false'); });
        vnPaySync();
    }
    function vnSetMethod(m) {
        $('vn_pay_method').value = m;
        $('vn_pay').querySelectorAll('[data-vn-method]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-vn-method') === m ? 'true' : 'false'); });
        vnPaySync();
    }
    // the amount: the full fee, or a deposit and what's still due
    function vnAmountSync() {
        var fee = parseFloat($('vn_fee').value) || 0, amt = parseFloat($('vn_pay_amount').value) || 0;
        $('vn_pay_amount_help').textContent = !fee || !amt ? 'The full fee, or less for a deposit.'
            : amt > fee + 0.001 ? 'More than the rental fee (' + jcFormat.money(fee) + ').'
            : amt >= fee ? 'The full fee.' : 'Deposit · ' + jcFormat.money(fee - amt) + ' still due.';
    }
    // a fee makes the organizer required and opens the Payment section (paid now + proof, or collect later)
    function vnFeeSync() {
        var fee = parseFloat($('vn_fee').value), has = fee > 0;
        $('vn_org_req').hidden = !has;
        $('vn_pay').hidden = !has;
        if (has) {
            $('vn_pay_amount').max = fee.toFixed(2);
            if (!vnAmountTouched) $('vn_pay_amount').value = fee.toFixed(2);
        }
        vnAmountSync();
        vnPaySync();
    }
    // paid now / later, and what the method asks for (cards: approval code, proof optional)
    function vnPaySync() {
        var now = vnPayNow(), card = VN_CARD.indexOf($('vn_pay_method').value) > -1;
        $('vn_pay_fields').hidden = !now;
        $('vn_pay_later').hidden = now;
        $('vn_pay_ref_label').textContent = card ? 'Approval code' : 'Reference number';
        $('vn_pay_ref').placeholder = card ? 'Code on the terminal slip' : 'e.g. 1009 223 4471';
        $('vn_proof_req').hidden = card;
        $('vn_proof_help').textContent = card ? 'Optional for cards: a photo of the terminal slip, up to 5 MB' : 'GCash / bank screenshot or PDF, up to 5 MB';
        $('vn_pay_checked_text').textContent = card ? 'I checked this payment on the card terminal.' : 'I checked this payment in the GCash / bank account.';
        if (!now) vnPayError('');
    }
    // Proof of payment: picker or drop, JPG / PNG / PDF up to 5 MB (includes/payment_proofs.php checks again)
    function vnProofSet(file) {
        if (!file) return;
        if (VN_PROOF_TYPES.indexOf(file.type) === -1) { vnPayError('Proof of payment must be a JPG, PNG or PDF file.'); return; }
        if (file.size > 5 * 1024 * 1024) { vnPayError('Proof of payment must be 5 MB or smaller.'); return; }
        vnPayError('');
        var dt = new DataTransfer(); dt.items.add(file); $('vn_proof').files = dt.files;   // a dropped file goes into the input too
        // the chosen file as one row: thumbnail (or PDF icon) · name · size · remove
        var pdf = file.type === 'application/pdf';
        $('vn_proof_drop').hidden = true;
        $('vn_proof_file').hidden = false;
        $('vn_proof_name').textContent = file.name;
        $('vn_proof_size').textContent = file.size < 1048576 ? Math.max(1, Math.round(file.size / 1024)) + ' KB' : (file.size / 1048576).toFixed(1) + ' MB';
        $('vn_proof_pdf').hidden = !pdf;
        $('vn_proof_thumb').hidden = pdf;
        if (!pdf) {
            var reader = new FileReader();
            reader.onload = function (e) { $('vn_proof_thumb').src = e.target.result; };
            reader.readAsDataURL(file);
        }
    }
    function vnProofClear() {
        $('vn_proof').value = '';
        $('vn_proof_thumb').src = '';
        $('vn_proof_file').hidden = true;
        $('vn_proof_drop').hidden = false;
    }
    $('vn_fee').addEventListener('input', vnFeeSync);
    $('vn_pay_amount').addEventListener('input', function () { vnAmountTouched = true; vnAmountSync(); });
    $('vn_proof').addEventListener('change', function () { vnProofSet(this.files && this.files[0]); });
    (function (drop) {
        drop.addEventListener('click', function (e) { if (!e.target.closest('[data-vn-proof-clear]')) $('vn_proof').click(); });
        drop.addEventListener('keydown', function (e) { if (e.target === drop && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); $('vn_proof').click(); } });
        ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
        ['dragleave', 'dragend', 'drop'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
        drop.addEventListener('drop', function (e) { var f = e.dataTransfer.files && e.dataTransfer.files[0]; if (f) vnProofSet(f); });
    })($('vn_proof_drop'));
    $('vn_pay').addEventListener('click', function (e) {
        var w = e.target.closest('[data-vn-when]');
        if (w) { vnSetWhen(w.getAttribute('data-vn-when')); return; }
        var m = e.target.closest('[data-vn-method]');
        if (m) { vnSetMethod(m.getAttribute('data-vn-method')); vnPayError(''); return; }
        if (e.target.closest('[data-vn-proof-clear]')) vnProofClear();
    });
    window.openVenueModal = function () {
        $('venueForm').reset();
        vnAmountTouched = false;
        vnEndAuto = true;
        $('vn_pay_date').value = TODAY;
        vnSetWhen('now');
        vnSetMethod('');
        vnProofClear();
        vnFeeSync();
        vnTimesSync();
        vnError(''); vnPayError('');
        bootstrap.Modal.getOrCreateInstance($('scVenueModal')).show();
    };
    window.openVenueModalDate = function (date) {
        window.openVenueModal();
        $('vn_date').value = date;
    };
    window.closeVenueModal = function () { var m = bootstrap.Modal.getInstance($('scVenueModal')); if (m) m.hide(); };
    window.submitVenueBooking = function (btn) {
        var title = $('vn_title').value.trim(), type = $('vn_type').value, date = $('vn_date').value,
            start = $('vn_start').value, end = $('vn_end').value, fee = $('vn_fee').value.trim(), org = $('vn_organizer').value.trim();
        var missing = [[title, 'vn_title', 'Enter the event or class name.'], [type, 'vn_type', 'Choose the booking type.'], [date, 'vn_date', 'Choose the date.'],
                       [start, 'vn_start', 'Choose the start time.'], [end, 'vn_end', 'Choose the end time.']].filter(function (f) { return !f[0]; })[0];
        if (missing) { vnError(missing[2]); $(missing[1]).focus(); return; }
        if (end <= start) { vnError('The end time must be after the start time.'); $('vn_end').focus(); return; }
        if (fee !== '' && !(parseFloat(fee) >= 0)) { vnError('Enter the rental fee as an amount, e.g. 2500.'); $('vn_fee').focus(); return; }
        if (parseFloat(fee) > 0 && !org) { vnError('Enter the organizer / client who pays the rental fee.'); $('vn_organizer').focus(); return; }
        vnError(''); vnPayError('');
        var fields = {
            action: 'create_venue_booking', title: title, booking_type: type, booking_date: date,
            start_time: start, end_time: end, rental_fee: fee,
            organizer: org, capacity: $('vn_capacity').value, notes: $('vn_notes').value.trim()
        };
        // Paid now: the payment + its proof go with the booking (same checks as Record rental payment)
        if (parseFloat(fee) > 0 && vnPayNow()) {
            var amt = $('vn_pay_amount').value, m = $('vn_pay_method').value, ref = $('vn_pay_ref').value.trim(),
                file = $('vn_proof').files[0], card = VN_CARD.indexOf(m) > -1;
            var payFail = function (msg, el) { vnPayError(msg); if (el) el.focus(); };
            if (!amt || +amt <= 0) return payFail('Enter the amount received.', $('vn_pay_amount'));
            if (+amt > parseFloat(fee) + 0.001) return payFail('The amount received is more than the rental fee (' + jcFormat.money(parseFloat(fee)) + ').', $('vn_pay_amount'));
            if (!$('vn_pay_date').value) return payFail('Choose the payment date.', $('vn_pay_date'));
            if (!m) return payFail('Choose the payment method.', $('vn_pay').querySelector('[data-vn-method]'));
            if (!ref) return payFail(card ? 'Enter the card terminal approval code.' : 'Enter the payment reference number.', $('vn_pay_ref'));
            if (!card && !file) return payFail('Attach the proof of payment for ' + m + '.', $('vn_proof_drop'));
            if (!$('vn_pay_checked').checked) return payFail('Tick "' + $('vn_pay_checked_text').textContent + '" first.', $('vn_pay_checked'));
            fields.pay_now = '1';
            fields.amount = amt;
            fields.payment_method = m;
            fields.reference_number = ref;
            fields.payment_date = $('vn_pay_date').value;
            fields.payment_confirmed = '1';
            if (file) fields.proof = file;
        }
        jcBtnLoading(btn, true);
        post(fields)
            .then(function (res) {
                jcBtnLoading(btn, false);
                if (!res.success) { vnError(res.message || 'Failed to create the booking.'); return; }
                $('scVenueModal')._jcSubmitted = true;
                jcToast(res.message || 'Venue booking added to the calendar.', 'success');
                state.date = date;   // the calendar moves to the booked date so the new booking is on screen
                refreshAll();
                closeVenueModal();
            })
            .catch(function () { jcBtnLoading(btn, false); vnError('Network error. Please try again.'); });
    };

    // ── Tabs: Calendar | Cancelled bookings ─────────────────────
    function setTab(t) {
        document.querySelectorAll('#scPage [data-sc-tab]').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-sc-tab') === t ? 'true' : 'false'); });
        $('scPanel-calendar').hidden = t !== 'calendar';
        $('scPanel-cancelled').hidden = t !== 'cancelled';
        if (t === 'calendar') render();
    }
    page.querySelector('.sc-tabs').addEventListener('click', function (e) {
        var b = e.target.closest('[data-sc-tab]'); if (b) setTab(b.getAttribute('data-sc-tab'));
    });
    page.querySelector('.sc-tabs').addEventListener('keydown', function (e) {   // ← → between tabs
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
        var tabs = [].slice.call(page.querySelectorAll('[data-sc-tab]')), i = tabs.indexOf(document.activeElement);
        if (i < 0) return;
        var n = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
        n.focus(); setTab(n.getAttribute('data-sc-tab'));
    });

    // ── Rebook a cancelled booking ──────────────────────────────
    // Same checks as a new booking run on the server (includes/booking_rules.php). The dialog
    // shows that day — the trainer's hours and what is already booked — as the date changes.
    var rbStore = {}, rb = null, rbSeq = 0;
    function rbError(msg) { $('scRbErrorText').textContent = msg || ''; $('scRbError').hidden = !msg; }
    window.scRebookKey = function (key) { if (rbStore[key]) window.scRebook(rbStore[key]); };
    window.scRebook = function (p) {
        rb = p;
        var s = p.kind === 'session';
        $('scRbTitle').textContent = s ? 'Rebook session' : 'Rebook venue booking';
        $('scRbIcon').innerHTML = '<i class="fa-solid ' + (s ? 'fa-dumbbell' : 'fa-building') + '"></i>';
        $('scRbIcon').classList.toggle('is-venue', !s);
        $('scRbName').textContent = p.name || '—';
        $('scRbSub').textContent = p.code || '';
        $('scRbWas').textContent = p.was || '—';
        $('scRbWhoLabel').textContent = s ? 'Trainer' : 'Organizer / client';
        $('scRbWho').textContent = s ? (p.trainer + (p.was_trainer ? ' (was ' + p.was_trainer + ')' : '')) : (p.organizer || '—');
        $('scRbReason').textContent = p.reason || 'No reason given';
        $('scRbDate').value = p.date; $('scRbStart').value = p.start; $('scRbEnd').value = p.end;
        if (window.jcTimeSync) { jcTimeSync($('scRbStart')); jcTimeSync($('scRbEnd')); }   // the hour · minutes · AM|PM pickers
        rbError('');
        rbDay();
        afterHidden('scDetailModal', function () { bootstrap.Modal.getOrCreateInstance($('scRebookModal')).show(); });
    };
    function rbDay() {
        var my = ++rbSeq, box = $('scRbDay'), d = $('scRbDate').value;
        if (!rb || !d) { box.innerHTML = ''; return; }
        box.innerHTML = '<span class="jc-help">Checking ' + escH(longDate(d)) + '…</span>';
        fetchJson('sessions_ajax.php?ajax=rebook_slots&kind=' + rb.kind + '&id=' + rb.id + '&date=' + d).then(function (res) {
            if (my !== rbSeq) return;
            if (!res.success) { box.innerHTML = '<span class="jc-help">' + escH(res.message || '') + '</span>'; return; }
            var busy = (res.busy || []).map(function (x) { return '<li><span>' + escH(x.label) + '</span>' + escH(x.who) + '</li>'; }).join('');
            var head = rb.kind === 'session'
                ? '<div class="sc-rb-hours' + (res.bookable ? '' : ' is-off') + '"><i class="fa-solid ' + (res.bookable ? 'fa-clock' : 'fa-ban') + '" aria-hidden="true"></i>'
                  + '<span><strong>' + escH((rb.trainer || 'Trainer').split(' ')[0]) + '\'s hours, ' + escH(shortDate(d)) + ':</strong> ' + escH(res.hours) + '</span></div>'
                : '';
            box.innerHTML = head + (busy ? '<p class="sc-rb-busy-title">Already booked that day</p><ul class="jc-av-affected">' + busy + '</ul>'
                                         : '<p class="sc-rb-free"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>' + (rb.kind === 'session' ? 'Nothing else booked for the trainer or the member that day.' : 'The venue is free all day.') + '</p>');
        }).catch(function () { if (my === rbSeq) box.innerHTML = ''; });
    }
    $('scRbDate').addEventListener('change', rbDay);
    window.scRebookSubmit = function (btn) {
        if (!rb) return;
        var d = $('scRbDate').value, s = $('scRbStart').value, e = $('scRbEnd').value;
        if (!d || !s || !e) { rbError('Choose the new date, start and end.'); return; }
        if (e <= s) { rbError('The end time must be after the start time.'); $('scRbEnd').focus(); return; }
        rbError('');
        jcBtnLoading(btn, true);
        post({ action: 'rebook', kind: rb.kind, id: rb.id, date: d, start_time: s, end_time: e })
            .then(function (res) {
                jcBtnLoading(btn, false);
                if (!res.success) { rbError(res.message || 'Could not rebook.'); rbDay(); return; }
                $('scRebookModal')._jcSubmitted = true;
                bootstrap.Modal.getOrCreateInstance($('scRebookModal')).hide();
                jcToast(res.message || 'Rebooked.', 'success');
                if (res.date) state.date = res.date;   // the calendar opens on the new date
                refreshAll();
            })
            .catch(function () { jcBtnLoading(btn, false); rbError('Network error. Please try again.'); });
    };

    // ── Initial render (+ one-shot deep links) ──────────────────
    render();
    <?php if ($focus === 'timeoff'): ?>setTimeout(function () { var c = document.getElementById('scTimeoffCard') || document.getElementById('scCalCard'); if (c) c.scrollIntoView({ block: 'start' }); }, 80);<?php endif; ?>
    <?php if ($openBook): ?>setTimeout(function () { window.openVenueModal(); }, 60);<?php endif; ?>
})();
</script>
