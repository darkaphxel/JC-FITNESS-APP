<?php
// ============================================
// TRAINER – MY AVAILABILITY (READ-ONLY)
// Working hours are set by branch management on the BA Trainer
// Availability page; this page shows the trainer exactly what the system
// will book against (includes/trainer_availability.php): the weekly hours,
// the next 14 days with branch one-date changes and time off applied, and
// the trainer's own time-off requests (submitted via ajax_trainer_actions.php).
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/trainer_availability.php';

$auth->requireRole(['trainer']);

$user_id = $_SESSION['user_id'];
$db      = Database::getInstance();

$trainer = $db->query("SELECT trainer_id, trainer_code FROM trainers WHERE user_id = :uid")
    ->bind(':uid', $user_id)->single();

if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found</div>';
    exit();
}
$trainer_id = (int)$trainer['trainer_id'];

$week      = jcAvailWeekly($db, [$trainer_id])[$trainer_id] ?? [];
$week_sum  = jcAvailWeekSummary($week);
$today     = date('Y-m-d');
$horizon   = date('Y-m-d', strtotime('+13 days'));
$overrides = jcAvailOverrides($db, [$trainer_id], $today, $horizon)[$trainer_id] ?? [];
$timeoffs  = jcAvailTimeOff($db, [$trainer_id], $today, $horizon)[$trainer_id] ?? [];
$today_name = date('l');

$last_set = $db->query("SELECT a.created_at, CONCAT(u.first_name, ' ', u.last_name) AS by_name
                        FROM trainer_availability a LEFT JOIN users u ON u.user_id = a.updated_by
                        WHERE a.trainer_id = :tid ORDER BY a.created_at DESC LIMIT 1")->bind(':tid', $trainer_id)->single();

// Upcoming sessions (next 14 days) for the strip
$sess_by_date = [];
foreach ($db->query("SELECT session_date, start_time, end_time FROM sessions WHERE trainer_id = :tid AND status IN ('Scheduled','Confirmed')
                     AND session_date BETWEEN :f AND :t")
            ->bind(':tid', $trainer_id)->bind(':f', $today)->bind(':t', $horizon)->resultSet() as $r) {
    $sess_by_date[$r['session_date']][] = $r;
}

// Recent time-off requests (for the status panel) — submissions go through
// ajax_trainer_actions.php (action=timeoff), which has overlap/date validation.
$timeoff_requests = $db->query("
    SELECT request_id, start_date, end_date, reason, status, created_at
    FROM trainer_timeoff_requests
    WHERE trainer_id = :tid
    ORDER BY created_at DESC
    LIMIT 8
")->bind(':tid', $trainer_id)->resultSet();

$pending_timeoff = count(array_filter($timeoff_requests, fn($r) => $r['status'] === 'Pending'));
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>

<style>
.av-strip { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 8px; padding: 16px; }
@media (max-width: 767.98px) { .av-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.av-day { border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px; min-width: 0; background: var(--surface); border-left-width: 3px; }
.av-day.is-today { box-shadow: inset 0 0 0 1px var(--red); }
.av-day.is-working { border-left-color: #16a34a; }
.av-day.is-custom  { border-left-color: #2563eb; }
.av-day.is-timeoff { border-left-color: var(--red); background: var(--red-soft); }
.av-day.is-blocked, .av-day.is-off { border-left-color: var(--border); background: var(--surface-2); }
.av-day-date { font-size: 11px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; color: var(--text-muted); }
.av-day-hours { font-size: 13px; font-weight: 600; color: var(--text); margin-top: 4px; font-variant-numeric: tabular-nums; }
.av-day-note { font-size: 11px; color: var(--text-muted); margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.av-day-note.is-warn { color: #c2410c; }
</style>

<div class="page-title mb-4">
    <h2>
        <i class="fas fa-clock text-danger"></i> My Availability
        <span style="font-size:11px;font-weight:500;padding:2px 9px;border-radius:20px;background:var(--surface-2);color:var(--text-muted);border:1px solid var(--border);margin-left:2px;">Set by branch</span>
    </h2>
    <p>Your working hours — sessions are booked inside these hours</p>
</div>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    <div>
        <strong>Need a change?</strong>
        Request time off or ask your branch to adjust your hours.
    </div>
    <button type="button" class="btn btn-info" onclick="openTimeoffModal()">
        <i class="fas fa-umbrella-beach"></i> Request Time Off
    </button>
</div>

<?php if (!$week): ?>
<div class="alert alert-warning">
    <i class="fas fa-exclamation-triangle"></i>
    <div>No working hours set yet, so members can't be booked with you. Ask your branch to set your weekly hours.</div>
</div>
<?php endif; ?>

<!-- Next 14 days: what is actually bookable, date by date -->
<div class="card mb-4">
    <div class="card-header">
        <div class="card-header-title"><i class="fas fa-calendar-day"></i> Next 14 days</div>
    </div>
    <div class="av-strip">
        <?php for ($d = $today; $d <= $horizon; $d = date('Y-m-d', strtotime($d . ' +1 day'))):
            $r = jcAvailResolve($week, $overrides[$d] ?? null, $timeoffs, $d);
            $hours = $r['start'] !== null ? jcAvailRangeShort($r['start'], $r['end'])
                   : ['timeoff' => 'Time off', 'blocked' => 'Unavailable', 'off' => 'Day off'][$r['state']];
            $n = count($sess_by_date[$d] ?? []);
            $out = count(array_filter($sess_by_date[$d] ?? [], function ($s) use ($r) { return !jcAvailFits($r, $s['start_time'], $s['end_time']); }));
            if ($out)                           $note = ['is-warn', $out . ' session' . ($out === 1 ? '' : 's') . ' outside your hours'];
            elseif ($r['state'] === 'custom')   $note = ['', 'Changed by branch' . ($r['reason'] !== '' ? ' · ' . $r['reason'] : '')];
            elseif ($r['state'] === 'blocked')  $note = ['', $r['reason'] !== '' ? $r['reason'] : 'Set by branch'];
            elseif ($r['state'] === 'timeoff')  $note = ['', $r['reason'] !== '' ? $r['reason'] : 'Approved'];
            elseif ($r['pending'])              $note = ['is-warn', 'Time off pending'];
            elseif ($n)                         $note = ['', $n . ' session' . ($n === 1 ? '' : 's')];
            else                                $note = ['', ''];
        ?>
        <div class="av-day is-<?= $r['state'] ?><?= $d === $today ? ' is-today' : '' ?>" title="<?= $e($note[1]) ?>">
            <div class="av-day-date"><?= $d === $today ? 'Today' : date('D, M j', strtotime($d)) ?></div>
            <div class="av-day-hours"><?= $e($hours) ?></div>
            <div class="av-day-note <?= $note[0] ?>"><?= $e($note[1]) ?: '&nbsp;' ?></div>
        </div>
        <?php endfor; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <div class="card-header-title">
            <i class="fas fa-calendar-week"></i>
            Weekly hours
            <span style="font-size:11px;font-weight:500;padding:2px 8px;border-radius:20px;background:var(--red-soft);color:var(--red);border:1px solid var(--red-mid);">
                <?= $week_sum['days'] ?> day<?= $week_sum['days'] === 1 ? '' : 's' ?> · <?= rtrim(rtrim(number_format($week_sum['hours'], 1), '0'), '.') ?> h a week
            </span>
        </div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr><th>Day</th><th>Status</th><th>Hours</th><th>Length</th></tr>
                </thead>
                <tbody>
                    <?php foreach (JC_AVAIL_DAYS as $day):
                        $w = $week[$day] ?? null;
                        $is_today = ($day === $today_name);
                    ?>
                    <tr<?= $is_today ? ' style="background:var(--red-soft);"' : '' ?>>
                        <td style="font-weight:600">
                            <?= $day ?>
                            <?php if ($is_today): ?>
                                <span style="font-size:10px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;padding:2px 7px;border-radius:20px;background:var(--red);color:#fff;margin-left:6px;vertical-align:middle;">Today</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($w): ?>
                                <span class="badge badge-success"><i class="fas fa-check me-1"></i>Working</span>
                            <?php else: ?>
                                <span class="badge badge-secondary"><i class="fas fa-moon me-1"></i>Day off</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-variant-numeric:tabular-nums;<?= $w ? '' : 'color:var(--text-muted)' ?>"><?= $w ? $e(jcAvailRangeLabel($w['start'], $w['end'])) : '—' ?></td>
                        <td style="font-variant-numeric:tabular-nums;color:var(--text-muted)"><?= $w ? rtrim(rtrim(number_format(jcAvailHours($w['start'], $w['end']), 1), '0'), '.') . ' h' : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($last_set): ?>
    <div style="padding:10px 20px;border-top:1px solid var(--border);font-size:12px;color:var(--text-muted);">
        Last updated <?= date('M j, Y · g:i A', strtotime($last_set['created_at'])) ?><?= trim((string)$last_set['by_name']) !== '' ? ' by ' . $e(html_entity_decode($last_set['by_name'], ENT_QUOTES, 'UTF-8')) : '' ?>
    </div>
    <?php endif; ?>
</div>

<!-- My Time-Off Requests -->
<div class="card">
    <div class="card-header">
        <div class="card-header-title">
            <i class="fas fa-umbrella-beach"></i> My Time-Off Requests
            <?php if ($pending_timeoff > 0): ?>
            <span style="font-size:11px;font-weight:500;padding:2px 8px;border-radius:20px;background:var(--warning-soft);color:#c2410c;border:1px solid #fed7aa;">
                <?= $pending_timeoff ?> pending
            </span>
            <?php endif; ?>
        </div>
    </div>
    <?php if (count($timeoff_requests) > 0): ?>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Requested</th>
                        <th>Dates</th>
                        <th>Reason</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($timeoff_requests as $r): ?>
                    <tr>
                        <td style="font-size:12px;color:var(--text-muted);white-space:nowrap">
                            <?= date('M d, Y', strtotime($r['created_at'])) ?>
                        </td>
                        <td style="font-size:13px;white-space:nowrap">
                            <?= date('M d', strtotime($r['start_date'])) ?> – <?= date('M d, Y', strtotime($r['end_date'])) ?>
                        </td>
                        <td style="font-size:12px;color:var(--text-muted);max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                            <?= htmlspecialchars($r['reason'] ?: '—') ?>
                        </td>
                        <td>
                            <?php if ($r['status'] === 'Approved'): ?>
                                <span class="badge badge-success"><i class="fas fa-check me-1"></i>Approved</span>
                            <?php elseif ($r['status'] === 'Rejected'): ?>
                                <span class="badge badge-danger"><i class="fas fa-times me-1"></i>Rejected</span>
                            <?php else: ?>
                                <span class="badge badge-warning"><i class="fas fa-hourglass-half me-1"></i>Pending</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php else: ?>
    <div class="card-body">
        <div class="empty-state">
            <i class="fas fa-umbrella-beach"></i>
            <p>No time-off requests yet</p>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Request Time Off Modal -->
<div id="timeoffModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:1050; align-items:center; justify-content:center;">
    <div style="background:var(--surface); border-radius:16px; max-width:450px; width:90%;">
        <div style="background:linear-gradient(135deg,var(--red),#c82333); padding:18px 24px; border-radius:16px 16px 0 0; color:white;">
            <h3 style="margin:0; font-size:18px;"><i class="fas fa-calendar-times"></i> Request Time Off</h3>
        </div>
        <form id="timeoffForm" onsubmit="event.preventDefault(); submitTimeoffForm();">
            <div style="padding:24px;">
                <div class="mb-3">
                    <label class="form-label fw-medium">Start Date</label>
                    <input type="date" class="form-control" id="timeoff_start" required min="<?= date('Y-m-d') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-medium">End Date</label>
                    <input type="date" class="form-control" id="timeoff_end" required min="<?= date('Y-m-d') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-medium">Reason</label>
                    <textarea class="form-control" id="timeoff_reason" rows="3" placeholder="e.g. Vacation, Sick Leave, Personal…" required></textarea>
                </div>
                <div class="alert alert-info small mb-0">
                    <i class="fas fa-info-circle"></i> Your request will be sent to branch management for approval.
                </div>
            </div>
            <div style="padding:12px 24px 20px; display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-secondary" onclick="closeTimeoffModal()">Cancel</button>
                <button type="submit" class="btn btn-danger" id="timeoffSubmitBtn">Submit Request</button>
            </div>
        </form>
    </div>
</div>

<script>
function openTimeoffModal() {
    document.getElementById('timeoffModal').style.display = 'flex';
}
function closeTimeoffModal() {
    document.getElementById('timeoffModal').style.display = 'none';
}
document.getElementById('timeoffModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeTimeoffModal();
});
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeTimeoffModal(); });
// The end date can't be before the start date
document.getElementById('timeoff_start')?.addEventListener('change', function () {
    var end = document.getElementById('timeoff_end');
    end.min = this.value || '<?= date('Y-m-d') ?>';
    if (end.value && end.value < this.value) end.value = this.value;
});

function submitTimeoffForm() {
    const start  = document.getElementById('timeoff_start').value;
    const end    = document.getElementById('timeoff_end').value;
    const reason = document.getElementById('timeoff_reason').value.trim();

    if (!start || !end || !reason) {
        Swal.fire({ title: 'Missing information', text: 'Please fill in all fields.', icon: 'warning', confirmButtonColor: '#dc3545' });
        return;
    }
    if (new Date(end) < new Date(start)) {
        Swal.fire({ title: 'Invalid dates', text: 'End date must be on or after the start date.', icon: 'warning', confirmButtonColor: '#dc3545' });
        return;
    }

    const btn = document.getElementById('timeoffSubmitBtn');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';

    const formData = new FormData();
    formData.append('action', 'timeoff');
    formData.append('start_date', start);
    formData.append('end_date', end);
    formData.append('reason', reason);
    formData.append('csrf_token', '<?php echo csrf_token(); ?>');

    fetch('ajax_trainer_actions.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                closeTimeoffModal();
                Swal.fire({ title: 'Request Submitted', text: data.message || 'Your time-off request has been sent for review.', icon: 'success', confirmButtonColor: '#dc3545' })
                    .then(() => loadContent('availability.php', 'My Availability'));
            } else {
                Swal.fire({ title: 'Error', text: data.message || 'Failed to submit request.', icon: 'error', confirmButtonColor: '#dc3545' });
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        })
        .catch(() => {
            Swal.fire({ title: 'Error', text: 'Network error. Please try again.', icon: 'error', confirmButtonColor: '#dc3545' });
            btn.disabled = false;
            btn.innerHTML = originalText;
        });
}
</script>
