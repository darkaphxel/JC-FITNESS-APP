<?php
// ============================================
// MEMBERSHIP ACCESS GATE
// ============================================
// The one place that decides how much of the member portal a member can use,
// from their membership status + end date (membership_end_date is the LAST
// paid day — same reading as isMembershipActive()):
//
//   active   — full access
//   expiring — full access; plan ends within JC_WARN_DAYS, so the dashboard
//              shows the full-screen countdown modal once per reminder step
//   grace    — plan ended up to JC_GRACE_DAYS ago; still full access, the
//              modal counts down to the lock every day ("pardon" period)
//   locked   — ended longer ago, or status Pending/Inactive/Suspended/
//              Terminated. Only the dashboard lock screen plus the pages in
//              JC_UNLOCKED_PAGES (so they can still pay, read notices and
//              manage their profile) are reachable.
//
// Pages call jcGate() right after requireRole(); dashboard.php reads
// jcMemberAccess() to render the modal/banner/lock screen. The reminder
// emails (cron/membership_expiry_notices.php) follow the same windows through
// jcNoticeStep().

const JC_WARN_DAYS  = 7;
const JC_GRACE_DAYS = 4;
// SPA page keys a locked member can still open (see PAGE_TITLES in dashboard.php)
const JC_UNLOCKED_PAGES = ['payments', 'notifications', 'profile', 'account'];

// $today (Y-m-d) is only for the cron's dry runs and tests; pages never pass it.
function jcMemberAccess(array $member, ?string $today = null): array {
    $status = $member['membership_status'] ?? '';
    $end    = $member['membership_end_date'] ?? null;
    $access = [
        'state'       => 'active',
        'reason'      => null,     // locked: expired | pending | inactive | suspended | terminated
        'end_date'    => $end,
        'days_left'   => null,     // expiring/active: days until the last paid day (0 = today)
        'grace_left'  => null,     // grace: days of access left, including today
        'locks_on'    => null,     // first locked day (Y-m-d)
        'locked_days' => null,     // locked after the grace period: days since locks_on (0 = first locked day)
        'can_renew'   => true,
    ];

    if (in_array($status, ['Pending', 'Suspended', 'Terminated'], true)) {
        return array_merge($access, ['state' => 'locked', 'reason' => strtolower($status), 'can_renew' => false]);
    }
    if ($status === 'Inactive' || (!$end && $status !== 'Active')) {
        return array_merge($access, ['state' => 'locked', 'reason' => 'inactive']);
    }
    if (!$end) return $access; // Active with no end date

    // Active/Expired: the dates decide (status 'Expired' is often set on the
    // end date itself, so it must still get the grace period).
    $today    = new DateTime($today ?: 'today');
    $endDay   = new DateTime(date('Y-m-d', strtotime($end)));
    $diff     = (int)$today->diff($endDay)->format('%r%a');
    $locks_on = (clone $endDay)->modify('+' . (JC_GRACE_DAYS + 1) . ' days')->format('Y-m-d');
    $access['locks_on'] = $locks_on;

    if ($diff >= 0) {
        $access['days_left'] = $diff;
        if ($diff <= JC_WARN_DAYS) $access['state'] = 'expiring';
        return $access;
    }
    if (-$diff <= JC_GRACE_DAYS) {
        $access['state']      = 'grace';
        $access['grace_left'] = JC_GRACE_DAYS + $diff + 1;
        return $access;
    }
    return array_merge($access, ['state' => 'locked', 'reason' => 'expired', 'locked_days' => -$diff - JC_GRACE_DAYS - 1]);
}

// Today's reminder step for a member, or null when there's nothing to say.
// The countdown modal shows once per step and the expiry cron emails once per
// step per term, so the portal and the inbox follow one schedule:
//   warn_7   7 to 4 days left        warn_3   3 or 2 days left
//   warn_1   ends tomorrow           warn_0   last paid day
//   grace_N  N grace days left (a new step every day)
//   locked   the first three locked days after the grace period
function jcNoticeStep(array $access): ?string {
    if ($access['state'] === 'expiring') {
        $d = (int)$access['days_left'];
        return $d >= 4 ? 'warn_7' : ($d >= 2 ? 'warn_3' : 'warn_' . $d);
    }
    if ($access['state'] === 'grace') return 'grace_' . (int)$access['grace_left'];
    if ($access['reason'] === 'expired' && $access['locked_days'] <= 2) return 'locked';
    return null;
}

// Latest payment still waiting for staff approval — shown instead of a
// "renew" nag so members who already paid aren't asked to pay twice.
function jcPendingRenewal(int $member_id): ?array {
    $row = Database::getInstance()->query("
        SELECT p.amount, p.payment_date, p.receipt_number, mp.plan_name
        FROM payments p
        LEFT JOIN membership_plans mp ON mp.plan_id = p.plan_id
        WHERE p.member_id = :mid AND p.payment_status = 'Pending'
        ORDER BY p.payment_date DESC, p.payment_id DESC
        LIMIT 1
    ")->bind(':mid', $member_id)->single();
    return $row ?: null;
}

// Blocks a locked member from a gated endpoint.
//   $kind 'page' — AJAX: prints a "locked" fragment (200, so SPA loaders
//                  render it); direct hit: back to the dashboard lock screen.
//   $kind 'json' — 403 + {success:false, locked:true, message}
function jcGate(string $kind = 'page', string $label = 'This page'): void {
    $member = Database::getInstance()->query("
        SELECT member_id, membership_status, membership_end_date
        FROM members WHERE user_id = :uid
    ")->bind(':uid', Session::getInstance()->getUserId())->single();
    if (!$member || jcMemberAccess($member)['state'] !== 'locked') return;

    if ($kind === 'json') {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'locked'  => true,
            'message' => 'Your membership is not active. Renew to unlock this feature.',
        ]);
        exit();
    }

    $is_ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    if (!$is_ajax) {
        header('Location: dashboard.php');
        exit();
    }
    $label = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    // Inline styles: this can also land in a standalone page shell that
    // doesn't carry dashboard.php's CSS.
    echo <<<HTML
<div style="max-width:440px;margin:56px auto;padding:36px 28px;text-align:center;border:1px solid var(--border,#e9ecef);border-radius:20px;background:var(--surface,#fff);color:var(--text,#212529);">
    <div style="width:64px;height:64px;margin:0 auto 16px;border-radius:50%;display:grid;place-items:center;background:var(--red-soft,#fff1f0);color:var(--red,#dc3545);font-size:24px;"><i class="fas fa-lock"></i></div>
    <h2 style="font-size:18px;font-weight:800;margin:0 0 6px;">{$label} is locked</h2>
    <p style="font-size:13.5px;color:var(--text-muted,#6c757d);margin:0 0 20px;line-height:1.55;">Your membership isn't active right now. Renew it to unlock your workouts, schedule and progress again.</p>
    <a href="dashboard.php" onclick="if (window.jcShowAccessModal) { window.jcShowAccessModal(); return false; }"
       style="display:inline-flex;align-items:center;gap:8px;padding:10px 20px;border-radius:999px;background:var(--red,#dc3545);color:#fff;font-weight:700;font-size:13px;text-decoration:none;">
        <i class="fas fa-rotate"></i> See how to unlock
    </a>
</div>
HTML;
    exit();
}
