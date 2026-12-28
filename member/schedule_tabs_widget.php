<?php
// ============================================
// MEMBER - Schedule / Attendance tab header
// Place in: /JC/member/schedule_tabs_widget.php
//
// Shared page header for the two pages grouped under "My Schedule" in the
// dashboard sidebar (same pattern as Profile / Account Details). Self-
// contained: markup + CSS, no script — the links use an inline onclick so
// they survive the SPA's per-visit <script> re-injection.
//
// INTEGRATION (top of the AJAX fragment in my_schedule.php / attendance.php):
//     $sched_tab = 'sessions';   // or 'attendance'
//     include __DIR__ . '/schedule_tabs_widget.php';
//
// Inside the dashboard shell a tab swaps content via loadContent(); anywhere
// else it falls back to a normal page load. Set $sched_sessions_locked = true
// for members who never had personal training, to badge the Sessions tab (the
// page itself shows the PT card).
// ============================================

$sched_tab = $sched_tab ?? 'sessions';
$sched_sessions_locked = $sched_sessions_locked ?? false;
$sched_tabs = [
    'sessions' => [
        'href'  => 'my_schedule.php',
        'title' => 'My Schedule',
        'label' => 'Sessions',
        'icon'  => 'fa-calendar-days',
        'sub'   => 'Trainer sessions and your workout program',
    ],
    'attendance' => [
        'href'  => 'attendance.php',
        'title' => 'Attendance',
        'label' => 'Attendance',
        'icon'  => 'fa-door-open',
        'sub'   => 'Gym visits, check-ins and monthly trends',
    ],
];
?>
<header class="st-head">
    <div class="st-head-text">
        <div class="st-ico"><i class="fas fa-calendar-check"></i></div>
        <div>
            <h2 class="st-title">My Schedule</h2>
            <p class="st-sub"><?= htmlspecialchars($sched_tabs[$sched_tab]['sub'], ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </div>
    <nav class="st-seg" aria-label="Schedule sections">
        <?php foreach ($sched_tabs as $key => $t): $on = $key === $sched_tab; ?>
        <a href="<?= $t['href'] ?>" class="<?= $on ? 'active' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?>
           onclick="if(this.classList.contains('active'))return false;if(window.loadContent&&document.getElementById('content-area')){loadContent('<?= $t['href'] ?>','<?= $t['title'] ?>');return false;}">
            <i class="fas <?= $t['icon'] ?>"></i><?= $t['label'] ?>
            <?php if ($key === 'sessions' && $sched_sessions_locked): ?><span class="st-pro" title="Comes with a PT package"><i class="fas fa-dumbbell"></i></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>
</header>

<style>
.st-head {
    display: flex; align-items: center; justify-content: space-between;
    gap: var(--jc-space-4); flex-wrap: wrap;
    margin-bottom: var(--jc-space-6);
}
.st-head-text { display: flex; align-items: center; gap: 14px; min-width: 0; }
.st-ico {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--red-soft); color: var(--red); font-size: 18px;
}
.st-title {
    font-size: var(--jc-fs-h2); font-weight: 700; color: var(--text);
    line-height: 1.2; margin: 0 0 2px;
}
.st-sub { font-size: 13px; color: var(--text-muted); margin: 0; }

.st-seg {
    display: inline-flex; gap: 4px; padding: 4px;
    background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
    box-shadow: 0 1px 2px rgba(16,24,40,.04);
}
.st-seg a {
    display: inline-flex; align-items: center; gap: 8px;
    height: 38px; padding: 0 18px; border-radius: 10px;
    font-size: 13.5px; font-weight: 600; color: var(--text-muted); text-decoration: none;
    white-space: nowrap;
    transition: background .15s ease, color .15s ease, box-shadow .15s ease;
}
.st-seg a:hover { color: var(--text); background: var(--surface-2); }
.st-seg a.active { background: var(--red); color: #fff; box-shadow: 0 6px 14px -6px rgba(220,53,69,.7); cursor: default; }
.st-seg a i { font-size: 12px; }
.st-pro {
    display: inline-flex; align-items: center; justify-content: center;
    width: 20px; height: 20px; border-radius: 6px; margin-left: -2px;
    background: var(--red-soft); color: var(--red);
}
.st-seg a.active .st-pro { background: rgba(255,255,255,.22); color: #fff; }
.st-seg a .st-pro i { font-size: 9.5px; }
.st-seg a:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }

@media (max-width: 640px) {
    .st-head { margin-bottom: var(--jc-space-5); }
    .st-seg { display: flex; width: 100%; }
    .st-seg a { flex: 1; justify-content: center; padding: 0 10px; }
}
</style>
