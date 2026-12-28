<?php
// ============================================
// MEMBER - Sessions paywall (no personal training yet)
// Place in: /JC/member/schedule_locked_widget.php
//
// Trainer sessions come with a PT package (or an old Premium plan) — see
// $rs_is_premium in my_schedule.php — so everyone else gets this instead
// of the calendar: a blurred SAMPLE of the page (static placeholder data,
// never the member's own) under a card that points to the PT packages.
// Self-contained: markup + CSS, no script.
//
// INTEGRATION (my_schedule.php AJAX fragment, after the tabs header):
//     if (!$rs_is_premium) { include __DIR__ . '/schedule_locked_widget.php'; exit; }
// Expects $member and $rs_access (jcMemberTrainerAccess) in scope.
// ============================================

require_once __DIR__ . '/../includes/pt_packages.php';
$sl_pending = !empty($rs_access['pending']);   // a PT package bought online, waiting for the front desk
$sl_pkgs    = jcPtReady() ? jcPtPackagesOnSale() : [];
$sl_from    = $sl_pkgs ? min(array_column($sl_pkgs, 'per_session')) : 0;
$sl_go = function (string $href, string $title): string {
    return "if(window.loadContent&&document.getElementById('content-area')){loadContent('$href','$title');return false;}";
};
// Sample calendar: which cells get a placeholder session chip
$sl_chips = [2 => '7:00 AM', 5 => '6:30 PM', 9 => '7:00 AM', 12 => '5:00 PM', 16 => '7:00 AM', 19 => '6:30 PM', 23 => '7:00 AM', 26 => '5:00 PM', 30 => '7:00 AM'];
?>
<div class="sl-wrap">
    <div class="sl-preview" aria-hidden="true" inert>
        <div class="sl-stats">
            <div class="sl-stat"><b>3</b><span>Upcoming sessions</span></div>
            <div class="sl-stat red"><b>1</b><span>Today</span></div>
            <div class="sl-stat green"><b>4</b><span>Workouts ahead</span></div>
        </div>
        <div class="sl-banner">
            <span class="sl-av">PT</span>
            <div><small>Your trainer</small><b>Personal Trainer</b></div>
        </div>
        <div class="sl-cal">
            <div class="sl-cal-head"><b><?= date('F Y') ?></b><span></span></div>
            <div class="sl-cal-grid">
                <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $d): ?><div class="sl-dow"><?= $d ?></div><?php endforeach; ?>
                <?php for ($i = 1; $i <= 35; $i++): ?>
                <div class="sl-day"><span><?= (($i - 1) % 30) + 1 ?></span><?php if (isset($sl_chips[$i])): ?><i><?= $sl_chips[$i] ?></i><?php endif; ?></div>
                <?php endfor; ?>
            </div>
        </div>
    </div>

    <div class="sl-lock">
        <section class="sl-card" aria-labelledby="slTitle">
            <div class="sl-ico"><i class="fas fa-dumbbell"></i><span class="sl-ico-lock"><i class="fas fa-lock"></i></span></div>
            <div class="sl-eyebrow"><i class="fas fa-dumbbell"></i> Personal training</div>
            <h3 class="sl-title" id="slTitle">Train 1-on-1 with a personal trainer</h3>
            <p class="sl-sub">
                <?php if ($sl_pending): ?>
                    Your PT package is waiting for the front desk to verify the payment. Sessions opens as soon as it's active.
                <?php else: ?>
                    Sessions is where you book, track and rate your sessions with a coach.
                    Add a PT package<?= $sl_from > 0 ? ' — as low as <strong>₱' . number_format($sl_from) . '</strong> a session' : '' ?> — and your trainer books them with you.
                <?php endif; ?>
            </p>
            <ul class="sl-perks">
                <li><i class="fas fa-user-tie"></i>1-on-1 trainer sessions</li>
                <li><i class="fas fa-calendar-days"></i>Session calendar &amp; reminders</li>
                <li><i class="fas fa-dumbbell"></i>Trainer-built workout programs</li>
                <li><i class="fas fa-star"></i>Rate &amp; review your trainer</li>
            </ul>
            <div class="sl-actions">
                <?php if (!$sl_pending): ?>
                <a href="payments.php?pt=1" class="sl-btn gold" onclick="<?= $sl_go('payments.php?pt=1', 'My Payments') ?>">
                    <i class="fas fa-dumbbell"></i>See PT packages
                </a>
                <?php endif; ?>
                <a href="attendance.php" class="sl-btn ghost" onclick="<?= $sl_go('attendance.php', 'Attendance') ?>">
                    <i class="fas fa-door-open"></i>See my attendance
                </a>
            </div>
        </section>
    </div>
</div>

<style>
.sl-wrap { position: relative; border-radius: 20px; overflow: hidden; min-height: 620px; }

/* Blurred sample of the real page — decoration only */
.sl-preview {
    display: flex; flex-direction: column; gap: 20px;
    filter: blur(5px) saturate(.9); opacity: .55;
    pointer-events: none; user-select: none;
}
.sl-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.sl-stat { background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 20px; display: flex; flex-direction: column; gap: 4px; }
.sl-stat b { font-size: 32px; font-weight: 800; color: var(--text); line-height: 1; }
.sl-stat span { font-size: 12px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; letter-spacing: .05em; }
.sl-stat.red { border-color: var(--red); background: var(--red-soft); } .sl-stat.red b { color: var(--red); }
.sl-stat.green { border-color: rgba(34,197,94,.3); background: rgba(34,197,94,.05); } .sl-stat.green b { color: #16a34a; }
.sl-banner { display: flex; align-items: center; gap: 16px; padding: 16px 22px; border-radius: 14px; color: #fff; background: linear-gradient(135deg, var(--red) 0%, #c82333 100%); }
.sl-av { width: 46px; height: 46px; border-radius: 50%; background: rgba(255,255,255,.2); display: flex; align-items: center; justify-content: center; font-weight: 800; }
.sl-banner small { display: block; font-size: 10.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; opacity: .8; }
.sl-banner b { font-size: 17px; }
.sl-cal { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; overflow: hidden; }
.sl-cal-head { padding: 18px 22px; border-bottom: 1px solid var(--border); font-size: 17px; color: var(--text); }
.sl-cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
.sl-dow { padding: 10px; text-align: center; font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; border-bottom: 1px solid var(--border); }
.sl-day { min-height: 78px; padding: 8px; border-right: 1px solid var(--border); border-bottom: 1px solid var(--border); font-size: 13px; font-weight: 600; color: var(--text); }
.sl-day i { display: block; margin-top: 6px; padding: 3px 6px; border-radius: 6px; font-style: normal; font-size: 10.5px; background: var(--red); color: #fff; white-space: nowrap; overflow: hidden; }

/* Upgrade card */
.sl-lock {
    position: absolute; inset: 0; display: flex; align-items: flex-start; justify-content: center;
    padding: 72px 20px 20px;
    background: linear-gradient(180deg, rgba(0,0,0,0) 0%, var(--bg, #f8f9fa) 92%);
}
.sl-card {
    position: relative; overflow: hidden; isolation: isolate;
    width: 100%; max-width: 540px; text-align: center; color: #fff;
    padding: 34px 32px 30px; border-radius: 24px;
    background:
        radial-gradient(80% 120% at 100% 0%, rgba(212,168,67,.32) 0, transparent 55%),
        radial-gradient(60% 120% at 0% 100%, rgba(220,53,69,.25) 0, transparent 60%),
        linear-gradient(135deg, #23262c 0%, #111316 100%);
    box-shadow: 0 30px 60px -28px rgba(0,0,0,.75);
}
.sl-card::before {
    content: ''; position: absolute; inset: 0; z-index: -1; pointer-events: none;
    background: repeating-linear-gradient(115deg, rgba(255,255,255,.03) 0 2px, transparent 2px 14px);
}
.sl-ico {
    position: relative; width: 64px; height: 64px; margin: 0 auto 16px; border-radius: 20px;
    display: flex; align-items: center; justify-content: center; font-size: 25px;
    background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); color: #4a3200;
    box-shadow: 0 12px 26px -10px rgba(212,168,67,.95);
}
.sl-ico-lock {
    position: absolute; right: -6px; bottom: -6px; width: 26px; height: 26px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center; font-size: 11px;
    background: #111316; color: #f7dc8f; border: 2px solid #23262c;
}
.sl-eyebrow {
    display: inline-flex; align-items: center; gap: 7px; padding: 5px 12px; border-radius: 30px;
    font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase;
    color: #f7dc8f; background: rgba(212,168,67,.12); border: 1px solid rgba(212,168,67,.3);
}
.sl-title { font-size: 22px; font-weight: 800; letter-spacing: -.3px; margin: 14px 0 8px; color: #fff; }
.sl-sub { font-size: 13.5px; line-height: 1.55; color: rgba(255,255,255,.72); margin: 0 auto; max-width: 420px; }
.sl-sub strong { color: #fff; }
.sl-perks { list-style: none; margin: 20px 0 0; padding: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; text-align: left; }
.sl-perks li {
    display: flex; align-items: center; gap: 9px; padding: 10px 12px; border-radius: 12px;
    font-size: 12.5px; font-weight: 600; background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.12);
}
.sl-perks i { color: #e9c46a; font-size: 12px; width: 14px; text-align: center; flex-shrink: 0; }
.sl-actions { display: flex; gap: 10px; justify-content: center; margin-top: 22px; flex-wrap: wrap; }
.sl-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 44px; padding: 0 20px; border-radius: 12px;
    font-size: 13.5px; font-weight: 700; text-decoration: none; white-space: nowrap;
    transition: transform .15s ease, filter .15s ease, background .15s ease;
}
.sl-btn.gold { background: linear-gradient(135deg, #f7dc8f 0%, #d4a843 100%); color: #3d2900; box-shadow: 0 10px 20px -10px rgba(212,168,67,.95); }
.sl-btn.gold:hover { color: #3d2900; filter: brightness(1.05); transform: translateY(-1px); }
.sl-btn.ghost { color: #fff; background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.18); }
.sl-btn.ghost:hover { color: #fff; background: rgba(255,255,255,.14); }
.sl-btn:focus-visible { outline: 2px solid #f7dc8f; outline-offset: 2px; }

@media (max-width: 640px) {
    .sl-wrap { min-height: 700px; }
    .sl-lock { padding: 24px 0 0; }
    .sl-card { padding: 28px 20px 22px; border-radius: 20px; }
    .sl-title { font-size: 19px; }
    .sl-perks { grid-template-columns: minmax(0, 1fr); }
    .sl-btn { width: 100%; }
}
</style>
