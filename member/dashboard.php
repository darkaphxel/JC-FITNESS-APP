<?php
// ============================================
// MEMBER DASHBOARD
// Place in: /JC/member/dashboard.php
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui_header.php';   // jcHeaderClockHtml() — the top bar's date and time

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

$auth->requireRole(['member']);

if (!$session) {
    header('Location: ../logout.php');
    exit();
}

$user_id = $session->getUserId();
$db = Database::getInstance();

// ── Member base data ─────────────────────────────────────────
$member = $db->query("
    SELECT m.*, u.first_name, u.last_name, u.email, u.contact_number, u.profile_photo,
           b.branch_name, mp.plan_name, mp.price as plan_price, mp.duration_months AS plan_months,
           mp.features AS plan_features,
           COALESCE(m.current_streak, 0)              as current_streak,
           COALESCE(m.longest_streak, 0)              as longest_streak,
           COALESCE(m.total_workouts_completed, 0)    as total_workouts_completed
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN branches b ON u.branch_id = b.branch_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE m.user_id = :uid
")->bind(':uid', $user_id)->single();

if (!$member) {
    header('Location: ../logout.php');
    exit();
}

$member_id = $member['member_id'];

// Trainer access (the old "Premium"): a PT package with sessions left, or an old
// Premium plan — the one rule in includes/pt_packages.php, also used by
// profile.php, my_schedule.php, messages and workout_api.php.
require_once __DIR__ . '/../includes/pt_packages.php';
$plan_features = json_decode($member['plan_features'] ?? '', true) ?: [];
$pt_access     = jcMemberTrainerAccess((int)$member['member_id']);
$is_premium    = $pt_access['access'];   // trains with a personal trainer right now
$pt_done       = !$is_premium && jcMemberHadPt((int)$member['member_id']);   // PT used up: Sessions keeps their history

// ── Membership access: lock screen / countdown modal / banner ─────────────────
// State rules live in membership_gate.php (warning window, grace period, lock).
require_once __DIR__ . '/membership_gate.php';
$access          = jcMemberAccess($member);
$acc_state       = $access['state'];
$acc_locked      = $acc_state === 'locked';

$acc_plan   = $member['plan_name'] ?: 'membership';
$acc_day    = fn($d, $f = 'M j') => $d ? date($f, strtotime($d)) : '';
$acc_branch = $member['branch_name'] ?: 'your JC Fitness branch';
$acc_s      = fn($n, $one, $many) => $n == 1 ? $one : $many;

// ── Renewal: the plan + amount the Payments sheet will charge, the payment
//    in flight, and where the member is in the cycle (renewal_helpers.php).
//    Every "Renew" button goes to My Payments; there's no other way to pay. ──
require_once __DIR__ . '/renewal_helpers.php';
$rn_pay   = jcRenewalPayment($db, (int)$member_id);
$rn_stage = jcRenewalStage($access, $rn_pay);
$rn_plans = jcRenewalPlans($db, $member);
$rn_quote = jcRenewalFor($member, $rn_plans);   // a running contract's next month, else their plan (or the closest one)
$rn_opt   = $rn_quote['option'];
$rn_url   = !$rn_opt ? 'payments.php?plans=1'
          : ($rn_quote['swapped'] ? 'payments.php?plans=1&plan=' : 'payments.php?renew=1&plan=') . $rn_opt['plan_id'];
$pending_renewal = $rn_pay['state'] === 'review' ? [
    'amount' => $rn_pay['amount'], 'payment_date' => $rn_pay['date'],
    'receipt_number' => $rn_pay['receipt'], 'plan_name' => $rn_pay['plan'],
] : null;

// Bell reminder (once per stage per term) — expiry-driven, so a rejected
// payment doesn't hide it; nothing while a payment is already under review.
if (!in_array($rn_stage, ['review', 'signup', 'blocked'], true)) {
    jcRenewalRemind($db, (int)$user_id, (int)$member_id,
        $rn_stage === 'rejected' ? jcRenewalStage($access, ['state' => 'none']) : $rn_stage,
        $access, $acc_plan, $rn_opt);
}

// Membership modal view-model: the countdown, the renewal facts ('facts') and
// the way to pay. Locked: always open, can't be dismissed. Expiring/grace
// ('auto'): opens by itself once per reminder step (jcNoticeStep), never while
// a renewal payment is waiting for approval. The other stages get a calm
// on-demand version below the card view-model, opened from the greeting chip
// or the strip's "Details".
$acc_modal = null;
$acc_renew = ['Renew now', 'fa-rotate', "jcAccessGo('{$rn_url}','My Payments')"];
$acc_plans = ['See all plans', "jcAccessGo('payments.php?plans=1','My Payments')"];
$acc_later = ['Remind me later', 'jcCloseAccessModal()'];
if ($acc_state === 'expiring' && !$pending_renewal) {
    $d = $access['days_left'];
    $acc_modal = [
        'tone' => 'amber', 'eyebrow' => 'Membership ending soon',
        'title' => $d === 0 ? 'Your membership ends today' : ($d === 1 ? 'Your membership ends tomorrow' : "Your membership ends in {$d} days"),
        'text' => 'Your <b>' . h($acc_plan) . '</b> plan ends on <b>' . $acc_day($access['end_date'], 'D, M j') . '</b>. After that you get a '
                . JC_GRACE_DAYS . '-day grace period, then your account is locked until you renew.',
        'counter' => ['value' => $d === 0 ? 'Today' : $d, 'unit' => $d === 0 ? 'last day' : $acc_s($d, 'day left', 'days left'), 'pct' => max(0.06, $d / JC_WARN_DAYS)],
        'timeline' => [
            ['now',   'Today',     $acc_day(date('Y-m-d'))],
            ['end',   'Last day',  $acc_day($access['end_date'])],
            ['grace', 'Grace',     JC_GRACE_DAYS . ' days'],
            ['lock',  'Locked',    $acc_day($access['locks_on'])],
        ],
        'auto' => true, 'facts' => true, 'primary' => $acc_renew, 'secondary' => [$acc_plans, $acc_later],
    ];
} elseif ($acc_state === 'grace' && !$pending_renewal) {
    $g = $access['grace_left'];
    $acc_modal = [
        'tone' => 'orange', 'eyebrow' => 'Grace period',
        'title' => 'Your membership has expired',
        'text' => $g === 1
            ? 'Your <b>' . h($acc_plan) . '</b> plan ended on <b>' . $acc_day($access['end_date']) . '</b>. Today is the last day of your grace period — renew now or your account will be locked tomorrow.'
            : 'Your <b>' . h($acc_plan) . '</b> plan ended on <b>' . $acc_day($access['end_date']) . '</b>. We\'re keeping your account open a little longer — renew before <b>'
              . $acc_day($access['locks_on'], 'D, M j') . '</b> or your account will be locked.',
        'counter' => ['value' => $g, 'unit' => $acc_s($g, 'day left', 'days left'), 'pct' => $g / JC_GRACE_DAYS],
        'timeline' => [
            ['done', 'Ended',  $acc_day($access['end_date'])],
            ['now',  'Today',  $acc_day(date('Y-m-d'))],
            ['lock', 'Locked', $acc_day($access['locks_on'])],
        ],
        'auto' => true, 'facts' => true, 'primary' => $acc_renew, 'secondary' => [$acc_plans, $acc_later],
    ];
} elseif ($acc_locked) {
    $reason = $access['reason'];
    if ($pending_renewal && in_array($reason, ['expired', 'inactive', 'pending'], true)) {
        $acc_modal = [
            'tone' => 'red', 'icon' => 'fa-hourglass-half', 'eyebrow' => 'Payment under review',
            'title' => $reason === 'pending' ? 'Your membership is being reviewed' : 'We’ve got your payment',
            'text' => 'Your account unlocks as soon as our staff approve your payment. We’ll send you a notification when it’s done.',
            'pending' => $pending_renewal,
            'primary' => ['View payment', 'fa-receipt', "jcAccessGo('payments.php','My Payments')"],
        ];
    } elseif ($reason === 'pending') {
        $acc_modal = [
            'tone' => 'red', 'icon' => 'fa-user-clock', 'eyebrow' => 'Awaiting approval',
            'title' => 'Your membership is being reviewed',
            'text' => 'Thanks for joining JC Fitness! Our staff are checking your registration. You’ll get a notification as soon as your account is approved.',
            'primary' => ['View payments', 'fa-receipt', "jcAccessGo('payments.php','My Payments')"],
        ];
    } elseif (in_array($reason, ['suspended', 'terminated'], true)) {
        $acc_modal = [
            'tone' => 'slate', 'icon' => 'fa-user-lock', 'eyebrow' => 'Account ' . $reason,
            'title' => 'Your membership is ' . $reason,
            'text' => 'Please visit the front desk at <b>' . h($acc_branch) . '</b> to sort this out and restore your access.',
            'primary' => ['Check notifications', 'fa-bell', "jcAccessGo('notifications.php','Notifications')"],
        ];
    } else { // expired past grace, or Inactive
        $acc_modal = [
            'tone' => 'red', 'icon' => 'fa-lock', 'eyebrow' => 'Account locked',
            'title' => $reason === 'expired' ? 'Your membership has expired' : 'Your membership isn’t active',
            'text' => $reason === 'expired'
                ? 'Your <b>' . h($acc_plan) . '</b> plan ended on <b>' . $acc_day($access['end_date'], 'M j, Y') . '</b> and the ' . JC_GRACE_DAYS
                  . '-day grace period is over. Renew to unlock your workouts, schedule and progress again.'
                : 'Renew your plan to unlock your workouts, schedule and progress again.',
            'locked' => true, 'facts' => true, 'primary' => $acc_renew, 'secondary' => [$acc_plans],
        ];
    }
}

// Slim banner under the topbar (never while locked — the lock screen covers it)
$acc_banner = null;
if (!$acc_locked) {
    $d = $access['days_left'];
    if ($pending_renewal && $acc_state !== 'active') {
        $acc_banner = ['tone' => 'notice', 'icon' => 'fa-hourglass-half',
            'html' => '<strong>Renewal payment under review.</strong> ₱' . number_format((float)$pending_renewal['amount']) . ' submitted '
                    . $acc_day($pending_renewal['payment_date']) . ' — we’ll notify you once it’s approved.',
            'cta' => ['View payment', "loadContent('payments.php','My Payments')"]];
    } elseif ($acc_state === 'grace') {
        $g = $access['grace_left'];
        $acc_banner = ['tone' => 'danger', 'icon' => 'fa-shield-halved',
            'html' => '<strong>Grace period: ' . $g . ' ' . $acc_s($g, 'day', 'days') . ' of access left.</strong> Your account locks on '
                    . $acc_day($access['locks_on'], 'D, M j') . ' unless you renew.'];
    } elseif ($acc_state === 'expiring') {
        $acc_banner = ['tone' => 'warning', 'icon' => 'fa-hourglass-half',
            'html' => '<strong>' . h($acc_plan) . ($d === 0 ? ' ends today.' : ($d === 1 ? ' ends tomorrow.' : " ends in {$d} days.")) . '</strong> '
                    . 'Renew before ' . $acc_day($access['locks_on'], 'M j') . ' to avoid being locked out.'];
    }
    if ($acc_banner && !isset($acc_banner['cta'])) {
        $acc_banner['cta'] = ['Renew now', "loadContent('{$rn_url}','My Payments')"];
    }
}

function getProfilePhotoUrl($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}
$photoUrl = getProfilePhotoUrl($member['profile_photo'] ?? '');

$plan_badge_class = 'success';
if ($is_premium) {
    $plan_badge_class = 'danger';
} elseif (stripos($member['plan_name'] ?? '', 'quarterly') !== false) {
    $plan_badge_class = 'info';
} elseif (stripos($member['plan_name'] ?? '', 'annual') !== false) {
    $plan_badge_class = 'warning';
}

$days_remaining = $access['days_left']; // null once the plan has ended

// ── Membership & renewal ($rn_card) ───────────────────────────
// One view-model answers: what's my status, when does it end, what would I
// renew, for how much, and where's my payment. The membership modal shows all
// of it; the home strip shows the headline whenever something is due (never
// for stage 'active'). Every button opens My Payments (payments.php deep
// links); there's no separate way to pay.
$rn_end  = $access['end_date'] ? date('Y-m-d', strtotime($access['end_date'])) : null;
$rn_left = $access['days_left'];
$rn_peso = fn($n) => '₱' . number_format((float)$n);
$rn_plan = fn(array $p, ?string $note = null) => [
    'name' => $p['name'], 'amount' => $p['amount'], 'months' => $p['months'], 'term' => $p['term'],
    'premium' => $p['premium'], 'until' => $p['end'], 'note' => $note,
];

// Plan on the card: what's being paid for (review); the plan that was tried
// (rejected), at today's price if it's still sold; otherwise the quote.
$rn_show = $rn_opt ? $rn_plan($rn_opt, $rn_quote['swapped'] ? 'Closest to your current plan' : null) : null;
if ($rn_stage === 'review') {
    $rn_show = [
        'name' => $rn_pay['plan'], 'amount' => $rn_pay['amount'], 'months' => $rn_pay['months'],
        'term' => $rn_pay['months'] . ' month' . ($rn_pay['months'] > 1 ? 's' : ''), 'premium' => $rn_pay['premium'],
        'until' => membershipExtendedEnd($rn_end, date('Y-m-d', strtotime($rn_pay['date'])), $rn_pay['months']),
        'note' => null,
    ];
} elseif ($rn_stage === 'rejected') {
    // the same plan, at today's price (the contract's rate while one runs) — when it's still sold
    $rn_retry = null;
    foreach ($rn_plans as $rp) if ($rp['plan_id'] === $rn_pay['plan_id'] && empty($rp['offer'])) $rn_retry = $rp;
    if ($rn_quote['locked'] && $rn_retry && $rn_retry['plan_id'] === (int)$rn_quote['locked']['plan']['plan_id']) $rn_retry = null;   // = the contract option already shown
    if ($rn_retry) $rn_show = $rn_plan(jcRenewalPlanOption($rn_retry, $member['membership_end_date'] ?? null));
} elseif (in_array($rn_stage, ['blocked', 'signup'], true)) {
    $rn_show = null;
}

$rn_status = match (true) {
    in_array($access['reason'], ['suspended', 'terminated'], true) => ['danger', ucfirst($access['reason'])],
    $access['reason'] === 'pending'  => ['info', 'Awaiting approval'],
    $access['reason'] === 'inactive' => ['danger', 'Inactive'],
    $access['reason'] === 'expired'  => ['danger', 'Expired'],
    $acc_state === 'grace'           => ['danger', 'Grace period'],
    $rn_left === 0                   => ['warning', 'Last day'],
    $acc_state === 'expiring'        => ['warning', 'Ending soon'],
    default                          => ['success', 'Active'],
};

// Expiry tile + head ring: share of the term (or of the grace period) left.
$rn_term_pct = null;
if ($rn_left !== null) {
    $rn_start    = $member['membership_start_date'] ? strtotime($member['membership_start_date']) : null;
    $rn_total    = $rn_start ? max(1, (int)round((strtotime($rn_end) - $rn_start) / 86400)) : 30;
    $rn_term_pct = max(0, min(1, $rn_left / $rn_total));
}
// From the dates themselves: the gate leaves days_left empty for Pending/
// Suspended/Terminated members even when their end date is still ahead.
$rn_diff = $rn_end ? (int)(new DateTime('today'))->diff(new DateTime($rn_end))->format('%r%a') : null;
if (!$rn_end) {
    $rn_exp = ['Expires', '—', $access['reason'] === 'pending' ? 'Starts once you’re approved' : 'No end date set'];
} elseif ($rn_diff >= 0) {
    $rn_exp = ['Expires', $acc_day($rn_end, 'M j, Y'), $rn_diff === 0 ? 'Today is your last day' : 'in ' . $rn_diff . ' ' . $acc_s($rn_diff, 'day', 'days')];
} else {
    $rn_exp = ['Expired', $acc_day($rn_end, 'M j, Y'), ($rn_diff === -1 ? 'Yesterday' : -$rn_diff . ' days ago')
             . ($acc_state === 'grace' ? ' · locks ' . $acc_day($access['locks_on']) : '')];
}

$rn_card = [
    'tone' => 'calm', 'alert' => false, 'icon' => 'fa-id-card', 'ring' => null, 'title' => '', 'text' => '',
    'pay' => ['success', 'fa-circle-check', 'Nothing due', ''],
    'primary' => null, 'secondary' => ['See all plans', 'payments.php?plans=1'], 'tip' => false,
];
$rn_ring_days = $rn_left !== null
    ? ['value' => $rn_left === 0 ? 'Today' : $rn_left, 'unit' => $rn_left === 0 ? 'last day' : $acc_s($rn_left, 'day left', 'days left'), 'pct' => $rn_term_pct]
    : null;
$rn_renew    = ['Renew now', 'fa-rotate', $rn_url, false];
$rn_last     = $rn_pay['state'] === 'paid' ? 'Last paid ' . $acc_day($rn_pay['date'], 'M j, Y') . ' · ' . $rn_peso($rn_pay['amount']) : '';
$rn_plan_txt = '<b>' . h($acc_plan) . '</b>';

switch ($rn_stage) {
    case 'active':
        $rn_card['ring']    = $rn_ring_days;
        $rn_card['title']   = $rn_end ? 'You’re all set until ' . $acc_day($rn_end, 'M j') : 'Your membership is active';
        $rn_card['text']    = $rn_end
            ? 'Your ' . $rn_plan_txt . ' plan runs until <b>' . $acc_day($rn_end, 'F j, Y') . '</b>. Renewing early adds time on top, so you never lose a day.'
            : 'Your ' . $rn_plan_txt . ' plan is active.';
        $rn_card['pay']     = $rn_last ? ['success', 'fa-circle-check', 'Paid up', $rn_last]
                                       : ['success', 'fa-circle-check', 'Nothing due', $rn_end ? 'Next payment ' . $acc_day($rn_end, 'M j') : ''];
        $rn_card['primary'] = $rn_opt ? ['Extend membership', 'fa-rotate-right', $rn_url, true] : null;
        break;
    case 'due':
        $rn_card['tone']    = 'amber';
        $rn_card['alert']   = true;
        $rn_card['ring']    = $rn_ring_days;
        $rn_card['title']   = $rn_left === 0 ? 'Your membership ends today'
                            : ($rn_left === 1 ? 'Your membership ends tomorrow' : 'Your membership ends in ' . $rn_left . ' days');
        $rn_card['text']    = 'After <b>' . $acc_day($rn_end, 'D, M j') . '</b> you get a ' . JC_GRACE_DAYS
                            . '-day grace period, then your account locks until you renew.';
        $rn_card['pay']     = ['warning', 'fa-clock', 'Not paid yet', 'Due by ' . $acc_day($rn_end, 'M j')];
        $rn_card['primary'] = $rn_renew;
        $rn_card['tip']     = true;
        break;
    case 'grace':
        $g = (int)$access['grace_left'];
        $rn_card['tone']    = 'orange';
        $rn_card['alert']   = true;
        $rn_card['ring']    = ['value' => $g, 'unit' => $acc_s($g, 'day left', 'days left'), 'pct' => $g / JC_GRACE_DAYS];
        $rn_card['title']   = 'Grace period: ' . $g . ' ' . $acc_s($g, 'day', 'days') . ' of access left';
        $rn_card['text']    = 'Your ' . $rn_plan_txt . ' plan ended on <b>' . $acc_day($rn_end, 'M j') . '</b>. Renew before <b>'
                            . $acc_day($access['locks_on'], 'D, M j') . '</b> or your account locks.';
        $rn_card['pay']     = ['danger', 'fa-triangle-exclamation', 'Overdue', 'Was due ' . $acc_day($rn_end, 'M j')];
        $rn_card['primary'] = $rn_renew;
        $rn_card['tip']     = true;
        break;
    case 'expired':
        $rn_card['tone']    = 'red';
        $rn_card['alert']   = true;
        $rn_card['icon']    = 'fa-lock';
        $rn_card['title']   = $access['reason'] === 'expired' ? 'Your membership has expired' : 'Your membership isn’t active';
        $rn_card['text']    = ($access['reason'] === 'expired' ? 'It ended on <b>' . $acc_day($rn_end, 'M j, Y') . '</b>. ' : '')
                            . 'Renew to unlock your workouts, schedule and progress again.';
        $rn_card['pay']     = ['danger', 'fa-circle-xmark', 'Unpaid', $rn_last ?: 'Renew to unlock'];
        $rn_card['primary'] = $rn_renew;
        $rn_card['tip']     = true;
        break;
    case 'review':
        $rn_card['icon']      = 'fa-hourglass-half';
        $rn_card['title']     = 'Your renewal payment is under review';
        $rn_card['text']      = 'We’ve got your <b>' . $rn_peso($rn_pay['amount']) . '</b> payment. Your Club Admin is checking it, '
                              . 'and you’ll get a notification as soon as your membership is extended.';
        $rn_card['pay']       = ['warning', 'fa-hourglass-half', 'Under review', $rn_peso($rn_pay['amount']) . ' · sent '
                              . $acc_day($rn_pay['submitted']) . ($rn_pay['pending_n'] > 1 ? ' · +' . ($rn_pay['pending_n'] - 1) . ' more' : '')];
        $rn_card['primary']   = ['View payment', 'fa-receipt', 'payments.php?receipt=' . $rn_pay['id'], false];
        $rn_card['secondary'] = null;
        break;
    case 'rejected':
        $rn_card['tone']      = 'red';
        $rn_card['alert']     = true;
        $rn_card['icon']      = 'fa-circle-exclamation';
        $rn_card['title']     = 'Your last payment was rejected';
        $rn_card['text']      = $rn_pay['reason'] !== ''
            ? 'Reason: “' . h($rn_pay['reason']) . '” Check the details and send it again.'
            : 'No reason was given. Double-check your reference number and try again.';
        $rn_card['pay']       = ['danger', 'fa-xmark', 'Rejected', $rn_peso($rn_pay['amount']) . ' · ' . $acc_day($rn_pay['date'], 'M j')];
        $rn_card['primary']   = ['Try again', 'fa-rotate-right', 'payments.php?retry=' . $rn_pay['id'], false];
        $rn_card['secondary'] = ['View details', 'payments.php?receipt=' . $rn_pay['id']];
        break;
    case 'signup':
        $rn_card['icon']      = 'fa-user-clock';
        $rn_card['title']     = 'Your membership is being reviewed';
        $rn_card['text']      = 'Thanks for joining JC Fitness! Our staff are checking your registration, and you’ll get a notification once it’s approved.';
        $rn_card['pay']       = ['info', 'fa-hourglass-half', 'Awaiting approval', ''];
        $rn_card['primary']   = ['View payments', 'fa-receipt', 'payments.php', true];
        $rn_card['secondary'] = null;
        break;
    case 'blocked':
        $rn_card['tone']      = 'slate';
        $rn_card['alert']     = true;
        $rn_card['icon']      = 'fa-user-lock';
        $rn_card['title']     = 'Your membership is ' . $access['reason'];
        $rn_card['text']      = 'Visit the front desk at <b>' . h($acc_branch) . '</b> to sort this out. Online renewal is paused until then.';
        $rn_card['pay']       = ['neutral', 'fa-pause', 'On hold', 'Front desk only'];
        $rn_card['secondary'] = null;
        break;
}
// "Better value" strip: a longer plan of the same tier that beats renewing
// the quoted plan again and again (jcRenewalFor).
$rn_tip = null;
if ($rn_card['tip'] && $rn_opt && ($b = $rn_quote['better'])) {
    $rn_tip = [
        'save' => $rn_peso($b['save_vs']), 'name' => $b['name'], 'term' => $b['term'], 'amount' => $rn_peso($b['amount']),
        'vs'   => $rn_peso($rn_opt['amount'] / $rn_opt['months'] * $b['months']), 'opt' => $rn_opt['name'],
        'url'  => 'payments.php?renew=1&plan=' . $b['plan_id'],
    ];
}

// The stage's main button, shared by the strip and the modal; "Renew now"
// carries the amount it will charge.
$rn_cta = null;
if ($rn_card['primary']) {
    [$lbl, $ico, $url, $soft] = $rn_card['primary'];
    $rn_cta = [$lbl . (!$soft && $rn_show && $url === $rn_url ? ' · ' . $rn_peso($rn_show['amount']) : ''), $ico, $url, $soft];
}
$acc_go = fn(string $url) => "jcAccessGo('{$url}','My Payments')";
if ($acc_modal && !empty($acc_modal['facts']) && $rn_cta) {
    // e.g. "Try again" instead of "Renew now" when the last payment was rejected
    $acc_modal['primary'] = [$rn_cta[0], $rn_cta[1], $acc_go($rn_cta[2])];
} elseif (!$acc_modal) {
    // Nothing urgent (active, payment under review or rejected): the same
    // details on demand, never opened automatically.
    $acc_modal = [
        'tone' => $rn_card['tone'] === 'calm' ? 'red' : $rn_card['tone'], 'icon' => $rn_card['icon'],
        'eyebrow' => 'Membership & renewal', 'title' => $rn_card['title'], 'text' => $rn_card['text'],
        'counter' => $rn_card['ring'], 'facts' => true,
        'primary' => $rn_cta ? [$rn_cta[0], $rn_cta[1], $acc_go($rn_cta[2])] : null,
        'secondary' => array_values(array_filter([
            $rn_card['secondary'] ? [$rn_card['secondary'][0], $acc_go($rn_card['secondary'][1])] : null,
            ['Close', 'jcCloseAccessModal()'],
        ])),
    ];
}

// Pages a locked member loses — listed on the lock screen; the sidebar
// marks the same pages (JC_UNLOCKED_PAGES is the allow-list).
$acc_locked_pages = ['My Workout', 'My Schedule', 'Attendance', 'My Progress'];
if ($is_premium) $acc_locked_pages[] = 'Messages';

// ── Workout stats (this week only — all-time total comes from the
//    cached members.total_workouts_completed counter below, kept in
//    sync by trainer session completion and self-logged "complete day",
//    so it doesn't disagree with the same stat shown elsewhere) ──────
$workout_stats = $db->query("
    SELECT
        SUM(sets_completed)                      AS total_sets,
        COUNT(DISTINCT CASE WHEN log_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN log_date END) AS week_days
    FROM exercise_logs
    WHERE member_id = :mid
")->bind(':mid', $member_id)->single();

$weekly_days        = (int)($workout_stats['week_days'] ?? 0);
$target_days        = max(1, (int)($member['workout_days'] ?? 3));
$weekly_goal_pct    = min(100, round(($weekly_days / $target_days) * 100));

// ── Attendance ───────────────────────────────────────────────
$attendance_stats = $db->query("
    SELECT
        COUNT(*) AS total_visits,
        COUNT(CASE WHEN MONTH(access_time)=MONTH(CURDATE()) AND YEAR(access_time)=YEAR(CURDATE()) THEN 1 END) AS month_visits,
        MAX(access_time) AS last_visit
    FROM attendance_logs
    WHERE member_id = :mid
")->bind(':mid', $member_id)->single();

// ── Active workout program ───────────────────────────────────
$active_program = $db->query("
    SELECT wp.*, CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name,
           COUNT(wd.day_id) AS total_days
    FROM workout_programs wp
    LEFT JOIN trainers t  ON wp.trainer_id = t.trainer_id
    LEFT JOIN users tu    ON t.user_id = tu.user_id
    LEFT JOIN workout_days wd ON wp.program_id = wd.program_id
    WHERE wp.member_id = :mid AND wp.is_active = 1
    GROUP BY wp.program_id
    ORDER BY wp.created_at DESC
    LIMIT 1
")->bind(':mid', $member_id)->single();

// ── Upcoming sessions (next 5) ───────────────────────────────
$upcoming_sessions = $db->query("
    SELECT s.*, DATE_FORMAT(s.session_date,'%b %d') AS date_fmt,
           DATE_FORMAT(s.start_time,'%h:%i %p') AS time_fmt,
           CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name
    FROM sessions s
    LEFT JOIN trainers t ON s.trainer_id = t.trainer_id
    LEFT JOIN users tu   ON t.user_id = tu.user_id
    WHERE s.member_id = :mid AND s.session_date >= CURDATE()
      AND s.status IN ('Scheduled','Confirmed')
    ORDER BY s.session_date, s.start_time
    LIMIT 5
")->bind(':mid', $member_id)->resultSet();

// ── Booked sessions the trainer can't make (on leave, branch changed their
//    hours) — the trainer picks a new time; includes/session_alerts.php ──
require_once __DIR__ . '/../includes/session_alerts.php';
$session_alerts     = jcSessionAlerts($db, ['member_id' => (int)$member_id]);
$session_alert_sids = array_column($session_alerts, 'session_id');

// ── Today's workout schedule ─────────────────────────────────
$today_workout = $db->query("
    SELECT ws.*, wd.day_name, wd.focus_area, wd.duration_minutes,
           wp.program_name, wp.program_id,
           CONCAT(tu.first_name,' ',tu.last_name) AS trainer_name
    FROM workout_schedule ws
    JOIN workout_days wd     ON ws.workout_day_id = wd.day_id
    JOIN workout_programs wp ON ws.program_id = wp.program_id
    LEFT JOIN trainers t ON ws.trainer_id = t.trainer_id
    LEFT JOIN users tu   ON t.user_id = tu.user_id
    LEFT JOIN sessions ss ON ss.session_id = ws.session_id
    WHERE ws.member_id = :mid
      AND ws.scheduled_date = CURDATE()
      AND wp.is_active = 1
      AND (ss.session_id IS NULL OR ss.status <> 'Cancelled')   -- not the workout of a cancelled trainer session
    LIMIT 1
")->bind(':mid', $member_id)->single();

// No trainer-scheduled workout today → use the member's own plan. Generated
// plans have no workout_schedule rows (the builder clears them), so this card
// used to say "Rest day" forever. Same resume / up-next rules as My Workout.
if (!$today_workout) {
    require_once __DIR__ . '/workout_helpers.php';
    $wk_plan = wk_load_plan($db, (int)$member_id);
    if ($wk_plan) {
        $wk_goal = max(1, min(7, (int)($member['workout_days'] ?? 0) ?: 3));
        $wk_week = wk_week_state($db, (int)$member_id, $wk_plan['days'], $wk_goal);
        $wk_pick = $wk_week['resume_day'] ?? $wk_week['up_next'] ?? $wk_week['done_today'];
        foreach ($wk_plan['days'] as $wk_d) {
            if ($wk_pick === null || (int)$wk_d['day_id'] !== (int)$wk_pick) continue;
            $wk_state = $wk_pick === $wk_week['resume_day'] ? 'resume' : ($wk_pick === $wk_week['up_next'] ? 'next' : 'done');
            $today_workout = [
                'focus_area'       => $wk_d['focus_area'] ?: $wk_d['day_name'],
                'day_name'         => 'Day ' . (int)$wk_d['day_number'] . ' · ' . count($wk_d['exercises']) . ' exercises',
                'duration_minutes' => wk_est_minutes($wk_d['exercises']),
                'card_label'       => ['resume' => 'Pick up where you left off', 'next' => 'Up next in your plan', 'done' => 'Done today'][$wk_state],
                'cta'              => ['resume' => 'Resume Workout', 'next' => 'Start Workout', 'done' => 'View Plan'][$wk_state],
                'agenda'           => ['resume' => 'is half done — finish it today.', 'next' => 'is up next in your plan.', 'done' => 'is done for today. Nice work!'][$wk_state],
            ];
            break;
        }
    }
}

// ── Recent payments ──────────────────────────────────────────
$recent_payments = $db->query("
    SELECT p.payment_id, p.receipt_number, p.amount, p.payment_date, p.payment_status,
           p.payment_method, mp.plan_name
    FROM payments p
    LEFT JOIN membership_plans mp ON p.plan_id = mp.plan_id
    WHERE p.member_id = :mid
    ORDER BY p.payment_date DESC, p.created_at DESC, p.payment_id DESC
    LIMIT 4
")->bind(':mid', $member_id)->resultSet();

// ── Assigned trainer ─────────────────────────────────────────
$trainer = null;
if (!empty($member['primary_trainer_id'])) {
    $trainer = $db->query("
        SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number
        FROM trainers t JOIN users u ON t.user_id = u.user_id
        WHERE t.trainer_id = :tid AND t.is_active = 1
    ")->bind(':tid', $member['primary_trainer_id'])->single();
}

// ── Notification bell ────────────────────────────────────────
$notif_unread_count = 0;
$notif_bell_items   = [];
try {
    $notif_unread_count = (int)getUnreadCount($user_id);

    $notif_bell_items = $db->query("
        SELECT notification_id, subject, message, reference_type, reference_id, status, created_at
        FROM notifications WHERE user_id=:uid AND notification_type='In-App'
        ORDER BY created_at DESC LIMIT 12
    ")->bind(':uid', $user_id)->resultSet();
} catch (Exception $e) {}

// ── Messages (chat with assigned trainer) unread count ─────────
// Trainer chat is a Premium perk — Basic members get no Messages link or
// chat bubble at all (same gate as member/messages.php + chat_widget.php).
// Only the current trainer's thread counts, matching messages.php get_count.
$msg_unread_count = 0;
if ($is_premium && !empty($member['primary_trainer_id'])) {
    try {
        $mc = $db->query("
            SELECT COUNT(*) AS c FROM chat_messages cm
            JOIN conversations c ON c.conversation_id = cm.conversation_id
            WHERE c.member_id = :mid AND c.trainer_id = :tid AND cm.sender_user_id != :uid AND cm.is_read = 0
        ")->bind(':mid', $member_id)->bind(':tid', $member['primary_trainer_id'])->bind(':uid', $user_id)->single();
        $msg_unread_count = (int)($mc['c'] ?? 0);
    } catch (Exception $e) {}
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function statusBadge($s) {
    $map = ['Completed'=>'success','Confirmed'=>'success','Scheduled'=>'info','Pending'=>'warning','Cancelled'=>'danger','Failed'=>'danger'];
    $cls = $map[$s] ?? 'secondary';
    return "<span class=\"badge badge-{$cls}\">{$s}</span>";
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <?php include __DIR__ . '/../includes/ui_head.php'; /* pinned libraries + jc-ui tokens/theme */ ?>
<?php include __DIR__ . '/session_guard.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="../assets/images/logo3.png">

<title>Member Dashboard — JC Fitness</title>
<script src="../assets/js/confirm-modal.js"></script>
<link rel="stylesheet" href="../assets/css/jc-modal.css">

<style>
/* ═══════════════════════════════════════════════════════
   DESIGN TOKENS
═══════════════════════════════════════════════════════ */
:root {
    color-scheme: light;
    /* Brand — matches the canonical red used across the other portals'
       dashboards (project_manager/trainer/brand_ambassador) and the public
       site, instead of this portal's own one-off shade. */
    --red:          var(--jc-brand);
    --red-dark:     var(--jc-brand-hover);
    --red-light:    #ff6b7a;
    --red-soft:     var(--jc-brand-soft);
    --red-mid:      var(--jc-brand-mid);

    /* Surface */
    --bg:           var(--jc-bg);
    --surface:      var(--jc-surface);
    --surface-2:    var(--jc-surface-2);
    --surface-3:    #efeff2;
    --border:       var(--jc-border);
    --border-strong:#d0d0d8;

    /* Type */
    --text:         var(--jc-text);
    --text-2:       #3d3d4a;
    --text-muted:   var(--jc-muted);
    --text-light:   var(--jc-faint);

    /* Sidebar */
    --sb-w:         264px;
    --sb-rail-w:    68px;
    --sb-bg:        var(--jc-surface);
    --sb-border:    var(--jc-border);
    --sb-text:      var(--jc-muted);
    --sb-hover-bg:  var(--jc-brand-soft);
    --sb-hover-text:var(--jc-brand-text);
    --sb-active-bg: var(--jc-brand-soft);
    --sb-active-text:var(--jc-brand-text);

    /* Semantic */
    --success:      var(--jc-success);
    --success-soft: var(--jc-success-soft);
    --success-mid:  #b2f2bb;
    --warning:      var(--jc-warning);
    --warning-soft: var(--jc-warning-soft);
    --warning-mid:  #ffec99;
    --info:         var(--jc-info);
    --info-soft:    var(--jc-info-soft);
    --info-mid:     #a5d8ff;
    --purple:       var(--jc-chart-accent);
    --purple-soft:  #f3f0ff;

    /* Elevation */
    --shadow-xs:    0 1px 2px rgba(0,0,0,.04);
    --shadow-sm:    0 1px 3px rgba(0,0,0,.06), 0 1px 2px rgba(0,0,0,.04);
    --shadow-md:    0 4px 12px rgba(0,0,0,.08), 0 2px 4px rgba(0,0,0,.04);
    --shadow-lg:    0 8px 24px rgba(0,0,0,.10), 0 4px 8px rgba(0,0,0,.06);
    --shadow-red:   0 4px 16px rgba(220,53,69,.18);

    /* Shape */
    --r:            12px;
    --r-sm:         8px;
    --r-xs:         5px;
    --r-lg:         16px;
    --r-xl:         20px;

    /* Layout */
    --header-h:     60px;
    --t:            .16s ease;
}

[data-theme="dark"] {
    color-scheme: dark;
    /* Neutral scale matches the canonical dark palette used across PM/trainer/
       brand_ambassador (project_manager/dashboard.php) instead of this portal's
       own one-off grays, so the app doesn't shift tone navigating between them. */
    --bg:           var(--jc-bg);
    --surface:      var(--jc-surface);
    --surface-2:    var(--jc-surface-2);
    --surface-3:    #3a4046;
    --border:       var(--jc-border);
    --border-strong:#4b5160;
    --text:         var(--jc-text);
    --text-2:       #c4c4d0;
    --text-muted:   var(--jc-muted);
    --text-light:   var(--jc-faint);
    --red-soft:     var(--jc-brand-soft);
    --red-mid:      var(--jc-brand-mid);
    --sb-bg:        var(--jc-surface);
    --sb-border:    var(--jc-border);
    --sb-text:      var(--jc-muted);
    --sb-hover-bg:  var(--jc-brand-soft);
    --sb-hover-text:var(--jc-brand-text);
    --sb-active-bg: var(--jc-brand-soft);
    --sb-active-text:var(--jc-brand-text);
    --success-soft: var(--jc-success-soft);
    --success-mid:  #1a4f2a;
    --warning-soft: var(--jc-warning-soft);
    --warning-mid:  #4a3200;
    --info-soft:    var(--jc-info-soft);
    --info-mid:     #0e2f50;
    --purple-soft:  #1e1040;
    --shadow-sm:    0 1px 3px rgba(0,0,0,.3), 0 1px 2px rgba(0,0,0,.2);
    --shadow-md:    0 4px 12px rgba(0,0,0,.4);
    --shadow-lg:    0 8px 24px rgba(0,0,0,.5);
    --shadow-red:   0 4px 16px rgba(220,53,69,.25);
}

/* Loaded page fragments lean on raw Bootstrap utility classes/components
   (.bg-white, .bg-light, .text-muted, .table, .table-light, .border*) which
   are hardcoded to Bootstrap's own light-mode colors (some via CSS variables
   like --bs-table-bg, some via !important utility rules) and never picked up
   this app's dark theme. Re-pointing them at our own tokens fixes every such
   card/table across every page loaded into #content-area at once. */
[data-theme="dark"] #content-area .bg-white,
[data-theme="dark"] #content-area .bg-light,
[data-theme="dark"] #content-area thead.bg-light,
[data-theme="dark"] #content-area .table thead { background-color: var(--surface-2) !important; }
[data-theme="dark"] #content-area .text-muted,
[data-theme="dark"] #content-area .small.text-muted { color: var(--text-muted) !important; }
[data-theme="dark"] #content-area .border,
[data-theme="dark"] #content-area .border-top,
[data-theme="dark"] #content-area .border-bottom,
[data-theme="dark"] #content-area .border-start,
[data-theme="dark"] #content-area .border-end { border-color: var(--border) !important; }
[data-theme="dark"] #content-area .form-control,
[data-theme="dark"] #content-area .form-select { background-color: var(--surface-2); border-color: var(--border); color: var(--text); }
[data-theme="dark"] #content-area .form-control:focus,
[data-theme="dark"] #content-area .form-select:focus { background-color: var(--surface-2); color: var(--text); }
[data-theme="dark"] #content-area .table-hover>tbody>tr:hover>* { background-color: var(--surface-2); color: var(--text); }
[data-theme="dark"] #content-area .table {
    --bs-table-bg: transparent;
    --bs-table-color: var(--text);
    --bs-table-striped-bg: rgba(255,255,255,.03);
    --bs-table-striped-color: var(--text);
    --bs-table-active-bg: rgba(255,255,255,.06);
    --bs-table-active-color: var(--text);
    --bs-table-hover-bg: rgba(255,255,255,.04);
    --bs-table-hover-color: var(--text);
    --bs-table-border-color: var(--border);
    color: var(--text);
}
[data-theme="dark"] #content-area .table-light {
    --bs-table-bg: var(--surface-2);
    --bs-table-color: var(--text-muted);
    --bs-table-border-color: var(--border);
}
[data-theme="dark"] #content-area .table-dark {
    --bs-table-bg: #171a1d;
    --bs-table-color: var(--text);
    --bs-table-border-color: var(--border);
}

/* ═══════════════════════════════════════════════════════
   BASE
═══════════════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body {
    font-family: 'Inter', system-ui, sans-serif;
    font-size: 14px;
    line-height: 1.6;
    background: var(--bg);
    color: var(--text);
    transition: background var(--t), color var(--t);
    overflow-x: hidden;
    -webkit-font-smoothing: antialiased;
}
.app-shell { display: flex; min-height: 100vh; }

/* ═══════════════════════════════════════════════════════
   PAGE LOADER
═══════════════════════════════════════════════════════ */
#page-loader {
    position: fixed; top: 0; left: 0; width: 0; height: 2px;
    background: linear-gradient(90deg, var(--red), var(--red-light));
    z-index: 9999;
    transition: width .3s ease, opacity .3s ease;
}
#page-loader.loading { width: 75%; }
#page-loader.done    { width: 100%; opacity: 0; }

/* ═══════════════════════════════════════════════════════
   SIDEBAR
═══════════════════════════════════════════════════════ */
.sidebar {
    width: var(--sb-w);
    background: var(--sb-bg);
    border-right: 1px solid var(--sb-border);
    display: flex;
    flex-direction: column;
    position: fixed;
    top: 0; left: 0; bottom: 0;
    z-index: 500;
    overflow-y: auto;
    overflow-x: hidden;
    scrollbar-width: none;
    transition: transform var(--t), width var(--t), box-shadow var(--t), background var(--t), border-color var(--t);
}
.sidebar::-webkit-scrollbar { display: none; }

/* Logo */
.sb-logo {
    position: relative;
    padding: 16px 20px;
    border-bottom: 1px solid var(--sb-border);
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
}
.sb-logo .sidebar-logo {
    display: block;
    max-height: 58px;
    width: auto;
    object-fit: contain;
}
.sb-logo .logo-dark { display: none; }
[data-theme="dark"] .sb-logo .logo-light { display: none; }
[data-theme="dark"] .sb-logo .logo-dark { display: block; }
.sb-logo-fallback { display: flex; align-items: center; gap: 10px; }

.sb-logo-icon {
    width: 34px; height: 34px;
    background: var(--red);
    border-radius: var(--r-sm);
    display: flex; align-items: center; justify-content: center;
    color: #fff; font-size: 14px;
    box-shadow: var(--shadow-red);
    flex-shrink: 0;
}
.sb-logo-text { display: flex; flex-direction: column; line-height: 1.2; }
.sb-logo-name { font-size: 13px; font-weight: 700; letter-spacing: .04em; color: var(--text); }
.sb-logo-role { font-size: 10.5px; color: var(--text-muted); font-weight: 400; }

/* Profile Card */
.sb-profile-card {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 14px 16px;
    margin: 14px 12px;
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: var(--r);
    cursor: pointer;
    transition: all var(--t);
}
.sb-profile-card:hover {
    background: var(--red-soft);
    border-color: var(--red-mid);
    transform: translateY(-1px);
    box-shadow: var(--shadow-sm);
}
.sb-profile-avatar {
    width: 40px; height: 40px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--red), var(--red-light));
    display: flex; align-items: center; justify-content: center;
    overflow: hidden; flex-shrink: 0;
    font-size: 15px; font-weight: 700; color: #fff;
}
.sb-profile-avatar img { width: 100%; height: 100%; object-fit: cover; }
.sb-profile-info { flex: 1; min-width: 0; }
.sb-profile-name {
    font-size: 13px; font-weight: 600;
    color: var(--text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    margin-bottom: 3px;
}
.sb-plan-pill {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 2px 8px; border-radius: 20px;
    font-size: 10px; font-weight: 600; line-height: 1.6;
}
.sb-plan-pill.success { background: var(--success-soft); color: var(--success); }
.sb-plan-pill.danger  { background: var(--red-soft);     color: var(--red); }
.sb-plan-pill.warning { background: var(--warning-soft); color: var(--warning); }
.sb-plan-pill.info    { background: var(--info-soft);    color: var(--info); }

/* Nav */
.sb-nav { flex: 1; padding: 8px 0 12px; overflow-y: auto; scrollbar-width: none; }
.sb-nav::-webkit-scrollbar { display: none; }

.sb-section-label {
    font-size: 9.5px; font-weight: 700;
    letter-spacing: .10em; text-transform: uppercase;
    color: var(--text-light);
    padding: 14px 20px 5px;
}
.sb-link {
    display: flex; align-items: center; gap: 11px;
    padding: 9px 20px; margin: 1px 8px;
    border-radius: var(--r-sm);
    color: var(--sb-text); text-decoration: none;
    font-size: 13.5px; font-weight: 400;
    cursor: pointer; border: none;
    background: transparent; width: calc(100% - 16px);
    text-align: left;
    transition: background var(--t), color var(--t), transform var(--t);
    position: relative;
}
.sb-link:hover {
    background: var(--sb-hover-bg);
    color: var(--sb-hover-text);
    transform: translateX(3px);
}
.sb-link.active {
    background: var(--sb-active-bg);
    color: var(--sb-active-text);
    font-weight: 600;
}
.sb-link .sb-icon {
    width: 17px; text-align: center;
    font-size: 12.5px; flex-shrink: 0;
    opacity: .7;
    transition: opacity var(--t);
}
.sb-link:hover .sb-icon,
.sb-link.active .sb-icon { opacity: 1; color: var(--red); }

/* Collapsible groups (My Profile → Profile / Account Details,
   My Schedule → Sessions / Attendance) */
.sb-group-toggle { font-family: inherit; }
.sb-group-toggle:hover { transform: none; }
.sb-chevron {
    margin-left: auto; font-size: 10px; opacity: .55;
    transition: transform .22s ease, opacity var(--t);
}
/* A toggle's badge summarises its children while collapsed; once open the
   sublink carries it instead, so it's never shown twice. */
.sb-group-toggle .sb-badge + .sb-chevron { margin-left: 8px; }
.sb-group.open > .sb-group-toggle .sb-badge { display: none; }
.sb-group.open > .sb-group-toggle .sb-badge + .sb-chevron { margin-left: auto; }
/* An item that comes with a PT package (e.g. Sessions) for a member without one */
.sb-pro {
    margin-left: auto; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    width: 20px; height: 20px; border-radius: 6px; font-size: 9.5px;
    background: var(--red-soft, rgba(220,53,69,.1)); color: var(--red);
}
.sb-group.open .sb-chevron { transform: rotate(180deg); opacity: .9; }
.sb-group.has-active > .sb-group-toggle { color: var(--sb-active-text); font-weight: 600; }
.sb-group.has-active > .sb-group-toggle .sb-icon { opacity: 1; color: var(--red); }
.sb-sub {
    display: grid; grid-template-rows: 0fr;
    transition: grid-template-rows .22s ease;
}
.sb-group.open .sb-sub { grid-template-rows: 1fr; }
.sb-sub-inner {
    overflow: hidden; min-height: 0;
    margin-left: 36px; padding-left: 0;
    border-left: 1px solid var(--border);
}
.sb-group.open .sb-sub-inner { padding: 2px 0 4px; }
.sb-link.sb-sublink {
    padding: 7px 12px; margin: 1px 8px 1px -1px; /* -1px: active bar sits on the guide line */
    width: calc(100% - 7px);
    font-size: 13px; color: var(--text-muted);
    border-radius: 0 var(--r-sm) var(--r-sm) 0;
}
.sb-link.sb-sublink:hover { transform: none; color: var(--sb-hover-text); }
.sb-link.sb-sublink.active {
    color: var(--sb-active-text); font-weight: 600;
    box-shadow: inset 2px 0 0 var(--red);
}

.sb-badge {
    margin-left: auto;
    background: var(--red); color: #fff;
    font-size: 10px; font-weight: 700;
    padding: 1px 6px; border-radius: 20px;
    line-height: 1.7; flex-shrink: 0;
}

/* Footer */
.sb-footer { padding: 10px 8px; border-top: 1px solid var(--sb-border); flex-shrink: 0; }
.sb-link.logout { color: var(--red); }
.sb-link.logout:hover { background: var(--red-soft); }

/* Overlay */
.sb-overlay {
    display: none; position: fixed; inset: 0;
    background: rgba(0,0,0,.4); z-index: 499;
    backdrop-filter: blur(2px);
}
.sb-overlay.visible { display: block; }

/* ═══════════════════════════════════════════════════════
   MAIN COLUMN
═══════════════════════════════════════════════════════ */
.main-col {
    margin-left: var(--sb-w);
    flex: 1;
    display: flex;
    flex-direction: column;
    min-width: 0;
    transition: margin-left var(--t);
}

/* ═══════════════════════════════════════════════════════
   TOPBAR
═══════════════════════════════════════════════════════ */
.topbar {
    height: var(--header-h);
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 24px;
    position: sticky; top: 0; z-index: 100;
    gap: 16px;
    transition: background var(--t), border-color var(--t);
}
.topbar-left  { display: flex; align-items: center; gap: 12px; min-width: 0; }
.topbar-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }

/* Mobile-only — below 992px the sidebar hides off-screen, so a way to
   open it from outside is required. */
.hamburger {
    display: none;
    background: none; border: 1px solid var(--border);
    border-radius: var(--r-xs); color: var(--text-muted);
    width: 32px; height: 32px; cursor: pointer; font-size: 13px;
    align-items: center; justify-content: center;
    transition: background var(--t), color var(--t), border-color var(--t);
    flex-shrink: 0;
}
.hamburger:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }

.topbar-title { min-width: 0; }   /* lets a long title end in "…" instead of running under the buttons */
.topbar-title h6 {
    font-size: 14.5px; font-weight: 600;
    color: var(--text); margin: 0; line-height: 1.2;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.topbar-title small {
    font-size: 11px; color: var(--text-muted);
    display: block; line-height: 1;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}

/* Icon Btn */
.icon-btn {
    width: 34px; height: 34px;
    border-radius: var(--r-sm);
    border: 1px solid var(--border);
    background: var(--surface); color: var(--text-muted);
    font-size: 13px; cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    transition: background var(--t), color var(--t), border-color var(--t);
    position: relative;
}
.icon-btn:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }

/* ── Notification Bell ── */
.notif-bell-wrap { position: relative; }
.notif-badge {
    position: absolute; top: -4px; right: -4px;
    min-width: 16px; height: 16px;
    background: var(--red); color: #fff;
    font-size: 9.5px; font-weight: 700;
    border-radius: 20px;
    display: flex; align-items: center; justify-content: center;
    padding: 0 3px; border: 2px solid var(--surface);
    pointer-events: none;
}
.notif-dropdown {
    display: none;
    position: absolute; top: calc(100% + 8px); right: 0;
    width: 352px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--r-lg);
    box-shadow: var(--shadow-lg);
    z-index: 1500; overflow: hidden;
    animation: fadeSlideIn .15s ease;
}
.notif-dropdown.open { display: block; }
@keyframes fadeSlideIn { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }

.notif-dd-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: 14px 16px 12px;
    border-bottom: 1px solid var(--border);
}
.notif-dd-title {
    font-size: 13px; font-weight: 700;
    color: var(--text);
    display: flex; align-items: center; gap: 7px;
}
.notif-dd-title i { color: var(--red); font-size: 12px; }
.notif-count-badge {
    font-size: 10px; background: var(--red); color: #fff;
    padding: 1px 6px; border-radius: 20px; font-weight: 700;
}
.notif-dd-markall {
    font-size: 11.5px; font-weight: 600;
    color: var(--red); background: none; border: none; cursor: pointer;
}
.notif-dd-markall:hover { text-decoration: underline; }
.notif-dd-list { overflow: hidden; }
.notif-dd-item {
    display: flex; gap: 11px; padding: 12px 16px;
    border-bottom: 1px solid var(--border);
    cursor: pointer; transition: background .12s;
    position: relative;
}
.notif-dd-item:last-child { border-bottom: none; }
.notif-dd-item:hover { background: var(--surface-2); }
.notif-dd-item.unread { background: var(--red-soft); }
.notif-dd-item.unread:hover { background: #ffe8e8; }
.notif-dd-item.notif-hidden { display: none; }
[data-theme="dark"] .notif-dd-item.unread { background: #2a1414; }
[data-theme="dark"] .notif-dd-item.unread:hover { background: #351818; }
.notif-dd-item.reading-out { animation: readFlash .4s ease forwards; }
@keyframes readFlash { 0% { background: #fffde7; } 100% { background: var(--surface-2); } }
.notif-dd-dot {
    position: absolute; top: 50%; left: 5px;
    transform: translateY(-50%);
    width: 5px; height: 5px;
    background: var(--red); border-radius: 50%;
}
.notif-dd-icon {
    width: 32px; height: 32px;
    border-radius: var(--r-sm); flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: 12px;
}
.notif-dd-icon--payment  { background: var(--success-soft); color: var(--success); }
.notif-dd-icon--session  { background: var(--info-soft);    color: var(--info); }
.notif-dd-icon--workout  { background: var(--success-soft); color: var(--success); }
.notif-dd-icon--announce { background: var(--purple-soft);  color: var(--purple); }
.notif-dd-icon--chat     { background: var(--info-soft);    color: var(--info); }
.notif-dd-icon--default  { background: var(--surface-3);    color: var(--text-muted); }
.notif-dd-icon--renewal  { background: var(--red-soft);     color: var(--red); }
[data-theme="dark"] .notif-dd-icon--payment  { background: var(--success-soft); }
[data-theme="dark"] .notif-dd-icon--session  { background: var(--info-soft); }
[data-theme="dark"] .notif-dd-icon--announce { background: var(--purple-soft); }
[data-theme="dark"] .notif-dd-icon--chat     { background: var(--info-soft); }
.notif-dd-body { flex: 1; min-width: 0; }
.notif-dd-subject {
    font-size: 12.5px; font-weight: 600; color: var(--text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-bottom: 2px;
}
.notif-dd-msg {
    font-size: 11.5px; color: var(--text-muted);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.4;
}
.notif-dd-time {
    font-size: 10.5px; color: var(--text-light);
    margin-top: 3px; white-space: nowrap;
}
.notif-dd-empty { padding: 36px 16px; text-align: center; color: var(--text-muted); font-size: 12.5px; }
.notif-dd-empty i { font-size: 28px; display: block; margin-bottom: 8px; opacity: .35; }
.notif-dd-show-more {
    padding: 10px 16px; text-align: center;
    border-top: 1px solid var(--border);
    cursor: pointer; font-size: 11.5px; font-weight: 600;
    color: var(--red); background: var(--surface-2);
    transition: background .12s;
    display: flex; align-items: center; justify-content: center; gap: 5px;
}
.notif-dd-show-more:hover { background: var(--red-soft); }
.notif-dd-footer {
    padding: 10px 16px; border-top: 1px solid var(--border);
    text-align: center;
}
.notif-dd-footer a {
    font-size: 12px; font-weight: 600;
    color: var(--red); text-decoration: none;
}
.notif-dd-footer a:hover { text-decoration: underline; }

/* ═══════════════════════════════════════════════════════
   CONTENT AREA
═══════════════════════════════════════════════════════ */
.content-area {
    flex: 1; padding: var(--jc-space-7);
    overflow-y: auto;
}
.content-area::-webkit-scrollbar { width: 4px; }
.content-area::-webkit-scrollbar-thumb { background: var(--border); border-radius: 10px; }
.content-area::-webkit-scrollbar-thumb:hover { background: var(--red-mid); }

.content-loader {
    display: none; flex-direction: column;
    align-items: center; justify-content: center;
    padding: 80px var(--jc-space-5); color: var(--text-muted);
    gap: var(--jc-space-3); font-size: 13px;
}
.content-loader.visible { display: flex; }
.spin-ring {
    width: 32px; height: 32px;
    border: 2px solid var(--border);
    border-top-color: var(--red);
    border-radius: 50%;
    animation: spin .7s linear infinite;
}
@keyframes spin { to { transform: rotate(360deg); } }

/* NOTE: fadeUp is applied inline (via loadContent() in JS) with an
   animationend listener that clears it afterward — NOT as a permanent rule
   here. fill-mode "both" would otherwise keep #dynamic-content acting as a
   containing block forever, trapping any position:fixed modal inside the
   loaded content to this box instead of the viewport (the "gray screen" bug). */
@keyframes fadeUp { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }

/* ═══════════════════════════════════════════════════════
   DASHBOARD LAYOUT
═══════════════════════════════════════════════════════ */
/* ── Welcome Hero ── */
.welcome-hero {
    background: linear-gradient(135deg, var(--red) 0%, var(--red-dark) 55%, #8b0000 100%);
    border-radius: var(--r-xl); padding: var(--jc-space-7) var(--jc-space-8);
    margin-bottom: var(--jc-space-5); color: #fff;
    position: relative; overflow: hidden;
    display: flex; align-items: center;
    justify-content: space-between; gap: var(--jc-space-5);
}
.welcome-hero::before {
    content: ''; position: absolute;
    top: -60px; right: -60px;
    width: 240px; height: 240px;
    background: rgba(255,255,255,.06); border-radius: 50%;
    pointer-events: none;
}
.welcome-hero::after {
    content: ''; position: absolute;
    bottom: -80px; right: 100px;
    width: 180px; height: 180px;
    background: rgba(255,255,255,.04); border-radius: 50%;
    pointer-events: none;
}
.hero-left { position: relative; z-index: 1; }
.hero-greeting {
    font-size: var(--jc-fs-h2); font-weight: 700;
    line-height: 1.2; margin-bottom: 5px;
}
.hero-sub { font-size: 13px; opacity: .85; line-height: 1.5; }
.hero-tags {
    display: flex; gap: var(--jc-space-2); margin-top: var(--jc-space-4); flex-wrap: wrap;
}
.hero-tag {
    display: inline-flex; align-items: center; gap: 5px;
    background: rgba(255,255,255,.15);
    border: 1px solid rgba(255,255,255,.22);
    padding: var(--jc-space-1) var(--jc-space-3); border-radius: 20px;
    font-size: 11px; font-weight: 500;
}
/* The "days left" chip opens the membership modal */
.hero-tag-btn { font-family: inherit; color: inherit; line-height: inherit; cursor: pointer; transition: background var(--t); }
.hero-tag-btn:hover { background: rgba(255,255,255,.26); }
.hero-tag-btn:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
.hero-tag-go { font-size: 8px; opacity: .8; }
.hero-streak {
    background: rgba(255,255,255,.12);
    border: 1px solid rgba(255,255,255,.2);
    border-radius: var(--r);
    padding: var(--jc-space-5) var(--jc-space-6);
    text-align: center; flex-shrink: 0;
    position: relative; z-index: 1;
    min-width: 90px;
}
.hero-streak-val {
    font-size: var(--jc-fs-hero); font-weight: 800;
    line-height: 1; display: block;
    letter-spacing: -.02em;
    font-variant-numeric: tabular-nums;
}
.hero-streak-lbl { font-size: var(--jc-fs-meta); opacity: .75; margin-top: 3px; }

/* ── Sessions that need a new time (includes/session_alerts.php) ── */
.sess-alert {
    display: flex; gap: var(--jc-space-4);
    background: var(--surface);
    border: 1px solid var(--warning-mid); border-left: 4px solid var(--warning);
    border-radius: var(--r-lg);
    padding: var(--jc-space-5);
    margin-bottom: var(--jc-space-5);
    box-shadow: var(--shadow-xs);
}
.sess-alert-icon {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: var(--warning-soft); color: var(--warning); font-size: 18px;
}
.sess-alert-main { flex: 1; min-width: 0; }
.sess-alert-title { font-size: 15px; font-weight: 700; color: var(--text); }
.sess-alert-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; line-height: 1.5; }
.sess-alert-list {
    list-style: none; margin: var(--jc-space-4) 0 0; padding: 0;
    display: grid; gap: var(--jc-space-2); grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
}
.sess-alert-list li {
    display: flex; gap: var(--jc-space-3); align-items: center;
    background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--r);
    padding: var(--jc-space-2) var(--jc-space-3);
}
.sess-alert-date {
    width: 46px; flex-shrink: 0; text-align: center; line-height: 1.15;
    background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 5px 0;
}
.sess-alert-date > b { display: block; font-size: 10px; text-transform: uppercase; letter-spacing: .05em; color: var(--jc-warning-text, var(--warning)); }
.sess-alert-date > span { display: block; font-size: 18px; font-weight: 800; color: var(--text); font-variant-numeric: tabular-nums; }
.sess-alert-date > small { display: block; font-size: 10px; color: var(--text-muted); }
.sess-alert-info { min-width: 0; font-size: 12px; }
.sess-alert-info > strong { display: block; color: var(--text); font-size: 13px; font-variant-numeric: tabular-nums; }
.sess-alert-info > span { display: block; color: var(--text-muted); line-height: 1.45; }
.sess-alert-actions { display: flex; gap: var(--jc-space-4); align-items: center; flex-wrap: wrap; margin-top: var(--jc-space-4); }
.sess-alert-btn {
    display: inline-flex; align-items: center; gap: 6px;
    background: var(--red); color: #fff; border-radius: 20px;
    padding: 7px 16px; font-size: 12.5px; font-weight: 600; text-decoration: none;
    transition: background .15s ease;
}
.sess-alert-btn:hover { background: var(--red-dark); color: #fff; }
.sess-alert-link { font-size: 12.5px; font-weight: 600; color: var(--red); text-decoration: none; }
.sess-alert-link:hover { text-decoration: underline; }
@media (max-width: 575.98px) { .sess-alert { flex-direction: column; padding: var(--jc-space-4); } }

/* ── Membership strip ($rn_card): home only, rendered while something is due ── */
.rn {
    --rn: var(--red); --rn-soft: var(--red-soft); --rn-ink: var(--red-dark);
    display: flex; align-items: center; gap: var(--jc-space-4);
    padding: var(--jc-space-3) var(--jc-space-5);
    background: var(--surface); color: var(--text);
    border: 1px solid var(--border); border-radius: var(--r-lg);
    box-shadow: var(--shadow-xs);
    margin-bottom: var(--jc-space-5);
}
.rn.tone-amber  { --rn: #f08c00; --rn-soft: #fff4e6; --rn-ink: #a35a00; }
.rn.tone-orange { --rn: #e8590c; --rn-soft: #fff0e6; --rn-ink: #a63e00; }
.rn.tone-slate  { --rn: #495057; --rn-soft: #f1f3f5; --rn-ink: #343a40; }
[data-theme="dark"] .rn             { --rn-soft: #2a1215; --rn-ink: #ff8787; }
[data-theme="dark"] .rn.tone-amber  { --rn-soft: #2b1d05; --rn-ink: #ffc078; }
[data-theme="dark"] .rn.tone-orange { --rn-soft: #2b1606; --rn-ink: #ffa94d; }
[data-theme="dark"] .rn.tone-slate  { --rn: #868e96; --rn-soft: #25262b; --rn-ink: #ced4da; }
.rn.is-alert {
    border-color: color-mix(in srgb, var(--rn) 35%, var(--border));
    background: radial-gradient(45% 260% at 0% 50%, var(--rn-soft) 0%, transparent 75%), var(--surface);
}

.rn-ring { position: relative; width: 52px; height: 52px; flex-shrink: 0; }
.rn-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
.rn-ring circle { fill: none; stroke-width: 5; }
.rn-ring .trk { stroke: var(--rn-soft); }
.rn.is-alert .rn-ring .trk { stroke: color-mix(in srgb, var(--rn) 22%, var(--surface)); }
.rn-ring .bar { stroke: var(--rn); stroke-linecap: round; transition: stroke-dashoffset .8s ease; }
.rn-ring-val {
    position: absolute; inset: 0; display: grid; place-items: center;
    font-size: 19px; font-weight: 800; line-height: 1; color: var(--rn-ink); font-variant-numeric: tabular-nums;
}
.rn-ring-val.txt { font-size: 10px; letter-spacing: .03em; text-transform: uppercase; }
.rn-badge {
    width: 46px; height: 46px; border-radius: 14px; flex-shrink: 0;
    display: grid; place-items: center; font-size: 18px;
    background: var(--rn-soft); color: var(--rn);
}
.rn-main { flex: 1; min-width: 0; }
.rn-title { font-size: 15.5px; font-weight: 800; letter-spacing: -.01em; line-height: 1.3; margin: 0; color: var(--text); }
.rn-meta {
    display: flex; flex-wrap: wrap; align-items: center; gap: 2px 10px;
    margin: 3px 0 0; font-size: 12.5px; line-height: 1.45; color: var(--text-muted);
}
.rn-pay { display: inline-flex; align-items: center; gap: 6px; font-weight: 700; color: var(--text-2); }
.rn-pay i { font-size: 12px; }
.rn-pay.is-success i { color: var(--success); }
.rn-pay.is-warning i { color: var(--warning); }
.rn-pay.is-danger i  { color: var(--red); }
.rn-pay.is-info i    { color: var(--info); }
.rn-pay.is-neutral i { color: var(--text-muted); }
.rn-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.rn-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 7px;
    height: 40px; padding: 0 18px; border-radius: 12px; border: 1px solid transparent;
    font: inherit; font-size: 13px; font-weight: 700; white-space: nowrap; cursor: pointer;
    transition: filter .15s, background .15s, transform .15s;
}
.rn-btn:active { transform: scale(.98); }
.rn-btn:focus-visible { outline: 2px solid var(--rn); outline-offset: 2px; }
.rn-btn.primary { background: var(--rn); color: #fff; box-shadow: 0 8px 18px -10px var(--rn); }
.rn-btn.primary:hover { filter: brightness(.93); }
.rn-btn.soft { background: var(--rn-soft); color: var(--rn-ink); }
.rn-btn.soft:hover { filter: brightness(.96); }
.rn-btn.ghost { background: transparent; color: var(--text-2); border-color: var(--border); }
.rn-btn.ghost:hover { background: var(--surface-2); }

@media (max-width: 768px) {
    .rn { flex-wrap: wrap; gap: var(--jc-space-3); padding: var(--jc-space-3) var(--jc-space-4); }
    .rn-main { flex-basis: calc(100% - 70px); }
    .rn-actions { flex-basis: 100%; }
    .rn-actions .rn-btn { flex: 1; }
    .rn-actions .rn-btn.ghost { flex: 0 0 auto; }
    .rn-title { font-size: 15px; }
}
@media (prefers-reduced-motion: reduce) { .rn-ring .bar { transition: none; } }

/* ── Stats Grid ── (5 cards; auto-fit stretches them to fill the row) */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: var(--jc-space-4);
    margin-bottom: var(--jc-space-5);
}
.stat-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--r);
    padding: 0;
    box-shadow: var(--shadow-xs);
    transition: box-shadow var(--t), transform var(--t), background var(--t), border-color var(--t);
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
}
.stat-card::after {
    content: '';
    position: absolute;
    bottom: 0; left: 0; right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--stat-accent, var(--red)), transparent);
    opacity: 0;
    transition: opacity var(--t);
}
.stat-card:hover {
    /* was var(--shadow-md) + translateY(-3px) — scoped, lighter shadow and
       a smaller lift just for this component (shared token left as-is for
       whatever else on the page still uses it) */
    box-shadow: 0 4px 14px rgba(0,0,0,.07);
    transform: translateY(-1px);
    border-color: var(--border-strong);
}
.stat-card:hover::after { opacity: 1; }

/* Icon row — label + icon side by side, perfectly aligned */
.stat-card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: var(--jc-space-5) var(--jc-space-5) 0 var(--jc-space-5);
    gap: var(--jc-space-2);
}
.stat-label {
    font-size: var(--jc-fs-meta); font-weight: 600;
    color: var(--text-muted);
    text-transform: uppercase; letter-spacing: .07em;
    line-height: 1;
    flex: 1;
    min-width: 0;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.stat-icon-wrap {
    width: 34px; height: 34px;
    border-radius: var(--r-sm);
    display: flex; align-items: center; justify-content: center;
    font-size: 13px; flex-shrink: 0;
    line-height: 1;
}
.stat-icon-wrap.red    { background: var(--red-soft);    color: var(--red);     --stat-accent: var(--red); }
.stat-icon-wrap.purple { background: var(--purple-soft); color: var(--purple);  --stat-accent: var(--purple); }
.stat-icon-wrap.amber  { background: var(--warning-soft);color: var(--warning); --stat-accent: var(--warning); }
.stat-icon-wrap.blue   { background: var(--info-soft);   color: var(--info);    --stat-accent: var(--info); }
.stat-icon-wrap.green  { background: var(--success-soft);color: var(--success); --stat-accent: var(--success); }

/* Value area */
.stat-card-body {
    padding: var(--jc-space-3) var(--jc-space-5) var(--jc-space-1) var(--jc-space-5);
    flex: 1;
}
.stat-value {
    font-size: var(--jc-fs-hero); font-weight: 800;
    color: var(--text); line-height: 1;
    letter-spacing: -.03em;
    font-variant-numeric: tabular-nums;
}
.stat-value.sm {
    font-size: 17px; font-weight: 700;
    letter-spacing: -.01em;
    line-height: 1.25;
    padding-top: 4px;
    font-variant-numeric: tabular-nums;
}

/* Footer strip */
.stat-footer {
    font-size: var(--jc-fs-meta);
    color: var(--text-light);
    padding: var(--jc-space-3) var(--jc-space-5) var(--jc-space-4) var(--jc-space-5);
    display: flex; align-items: center; gap: var(--jc-space-2);
    border-top: 1px solid var(--border);
    margin-top: var(--jc-space-3);
}
.stat-footer.good  { color: var(--success); font-weight: 500; }
.stat-footer.warn  { color: var(--warning); font-weight: 500; }
.stat-footer.bad   { color: var(--red);     font-weight: 500; }

/* Progress Ring */
.ring-wrap {
    display: flex; align-items: center; gap: var(--jc-space-3);
    padding: var(--jc-space-3) var(--jc-space-5) var(--jc-space-4) var(--jc-space-5);
    border-top: 1px solid var(--border);
    margin-top: var(--jc-space-3);
}
.ring { position: relative; width: 40px; height: 40px; flex-shrink: 0; }
.ring svg { transform: rotate(-90deg); }
.ring-bg  { fill: none; stroke: var(--border); stroke-width: 3.5; }
.ring-fg  { fill: none; stroke: var(--red); stroke-width: 3.5; stroke-linecap: round; transition: stroke-dashoffset .6s ease; }
.ring-pct { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 9px; font-weight: 700; color: var(--text); font-variant-numeric: tabular-nums; }
.ring-label { font-size: var(--jc-fs-meta); color: var(--text-muted); line-height: 1.4; }

/* Status chips */
.chip {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 3px var(--jc-space-3); border-radius: 20px;
    font-size: 11px; font-weight: 600; line-height: 1.6;
}
.chip i { font-size: 7px; }
.chip.success { background: var(--success-soft); color: var(--success); }
.chip.warning { background: var(--warning-soft); color: var(--warning); }
.chip.danger  { background: var(--red-soft);     color: var(--red); }
.chip.info    { background: var(--info-soft);     color: var(--info); }
.chip.neutral { background: var(--surface-2);     color: var(--text-muted); }

/* ── Cards ── */
.card {
    background: var(--surface);
    color: var(--text);
    border: 1px solid var(--border);
    border-radius: var(--r);
    overflow: hidden;
    box-shadow: var(--shadow-xs);
    transition: background var(--t), border-color var(--t);
}
.card-head {
    padding: var(--jc-space-4) var(--jc-space-5);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; justify-content: space-between;
}
.card-head-title {
    font-size: var(--jc-fs-meta); font-weight: 700;
    color: var(--text);
    display: flex; align-items: center; gap: var(--jc-space-2);
}
.card-head-title i { color: var(--red); font-size: 12.5px; }
.card-head-link {
    font-size: 11.5px; font-weight: 600;
    color: var(--red); text-decoration: none;
    display: flex; align-items: center; gap: 4px;
    opacity: .8;
    transition: opacity var(--t);
}
.card-head-link:hover { opacity: 1; color: var(--red); }
.card-body { padding: var(--jc-space-5); }
.card-body.flush { padding: 0; }

/* ── Table ── */
.data-table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
.data-table th {
    padding: var(--jc-space-3) var(--jc-space-4);
    font-size: var(--jc-fs-meta); font-weight: 700;
    text-transform: uppercase; letter-spacing: .07em;
    color: var(--text-muted);
    border-bottom: 1px solid var(--border);
    background: var(--surface-2);
    text-align: left;
    white-space: nowrap;
}
.data-table td {
    padding: var(--jc-space-3) var(--jc-space-4);
    font-size: 13px; color: var(--text);
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
}
.data-table tr:last-child td { border-bottom: none; }
.data-table tbody tr { transition: background var(--t); }
.data-table tbody tr:hover td { background: var(--surface-2); }
.data-table tr.is-link { cursor: pointer; }
.data-table tr.is-link:focus-visible { outline: 2px solid var(--red); outline-offset: -2px; }

/* Badge */
.badge {
    display: inline-flex; align-items: center;
    padding: 2px var(--jc-space-2); border-radius: 20px;
    font-size: 11px; font-weight: 600; line-height: 1.7;
}
.badge-success { background: var(--success-soft); color: var(--success); }
.badge-warning { background: var(--warning-soft); color: var(--warning); }
.badge-danger  { background: var(--red-soft);     color: var(--red); }
.badge-info    { background: var(--info-soft);     color: var(--info); }
.badge-secondary { background: var(--surface-3);  color: var(--text-muted); }

/* ── Today Workout Card ── */
.today-card {
    background: linear-gradient(135deg, #141418 0%, #1e1e28 100%);
    border-radius: var(--r);
    padding: var(--jc-space-6);
    color: #fff;
    position: relative;
    overflow: hidden;
    height: 100%;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
}
.today-card::before {
    content: ''; position: absolute;
    top: -40px; right: -40px;
    width: 160px; height: 160px;
    background: rgba(220,53,69,.15); border-radius: 50%;
    pointer-events: none;
}
.today-card-label {
    font-size: var(--jc-fs-meta); font-weight: 700;
    opacity: .5; text-transform: uppercase;
    letter-spacing: .1em; margin-bottom: var(--jc-space-3);
}
.today-card-focus {
    font-size: var(--jc-fs-h2); font-weight: 700;
    line-height: 1.2; margin-bottom: var(--jc-space-2);
}
.today-card-meta {
    display: flex; flex-wrap: wrap; gap: var(--jc-space-3);
    font-size: 12px; opacity: .7;
}
.today-card-meta span { display: flex; align-items: center; gap: 5px; }
.today-card-meta i { opacity: .8; }
.btn-start {
    display: inline-flex; align-items: center; gap: 7px;
    background: var(--red); color: #fff;
    border: none; padding: var(--jc-space-2) var(--jc-space-5);
    border-radius: 24px;
    font-size: 13px; font-weight: 600;
    cursor: pointer; text-decoration: none;
    transition: background var(--t), transform var(--t), box-shadow var(--t);
    margin-top: var(--jc-space-5); width: fit-content;
}
.btn-start:hover {
    background: var(--red-light);
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 4px 14px rgba(220,53,69,.4);
}

/* ── Trainer Card ── */
.trainer-row { display: flex; align-items: center; gap: var(--jc-space-4); }
.trainer-avatar {
    width: 48px; height: 48px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--red), var(--red-light));
    color: #fff; font-size: 16px; font-weight: 700;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0;
    box-shadow: var(--shadow-red);
}
.trainer-name { font-size: 15px; font-weight: 700; color: var(--text); margin-bottom: 2px; }
.trainer-spec { font-size: 12px; color: var(--text-muted); }
.trainer-links { display: flex; gap: var(--jc-space-2); margin-top: var(--jc-space-3); flex-wrap: wrap; }
.trainer-link {
    display: inline-flex; align-items: center; gap: 5px;
    font-size: 11.5px; font-weight: 600;
    color: var(--red); background: var(--red-soft);
    border: 1px solid var(--red-mid);
    padding: var(--jc-space-1) var(--jc-space-3); border-radius: 20px;
    text-decoration: none;
    transition: background var(--t), color var(--t);
}
.trainer-link:hover { background: var(--red); color: #fff; }

/* ── Program Card ── */
.program-row {
    display: flex; align-items: center;
    justify-content: space-between;
    gap: var(--jc-space-4); flex-wrap: wrap;
}
.program-name { font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: var(--jc-space-2); }
.program-meta {
    display: flex; gap: var(--jc-space-4); flex-wrap: wrap;
}
.program-meta-item {
    font-size: 12px; color: var(--text-muted);
    display: flex; align-items: center; gap: 5px;
}
.program-meta-item i { color: var(--red); font-size: 11px; }

/* ── Empty State ── */
.empty-state {
    text-align: center; padding: var(--jc-space-8) var(--jc-space-5);
    color: var(--text-muted);
}
.empty-state i {
    font-size: 32px; display: block;
    margin-bottom: var(--jc-space-3); opacity: .3;
}
.empty-state p { font-size: 13px; margin: 0 0 var(--jc-space-4); }
.btn-empty {
    display: inline-flex; align-items: center; gap: 6px;
    background: var(--red); color: #fff;
    padding: var(--jc-space-2) var(--jc-space-4); border-radius: 20px;
    font-size: 12px; font-weight: 600;
    text-decoration: none;
    transition: background var(--t);
}
.btn-empty:hover { background: var(--red-dark); color: #fff; }

/* ── Two-col layout ── */
.two-col { display: grid; grid-template-columns: 1fr 1fr; gap: var(--jc-space-4); margin-bottom: var(--jc-space-4); }
.two-col-5-7 { display: grid; grid-template-columns: 5fr 7fr; gap: var(--jc-space-4); margin-bottom: var(--jc-space-4); }
.mb-16 { margin-bottom: var(--jc-space-4); }

/* Amount in table */
.amount { font-weight: 700; color: var(--red); font-variant-numeric: tabular-nums; }
.date-cell { color: var(--text-muted); font-size: var(--jc-fs-meta); font-variant-numeric: tabular-nums; }
.fw-name   { font-weight: 600; }

/* ═══════════════════════════════════════════════════════
   RESPONSIVE
═══════════════════════════════════════════════════════ */
@media (max-width: 1024px) {
    .two-col-5-7 { grid-template-columns: 1fr; }
}
@media (max-width: 991px) {
    .sidebar { transform: translateX(calc(-1 * var(--sb-w))); }
    .sidebar.open { transform: translateX(0); box-shadow: var(--shadow-lg); }
    .main-col { margin-left: 0; }
    .hamburger { display: flex; }
    .topbar { padding: 0 16px; }
    .content-area { padding: var(--jc-space-4); }
}
@media (max-width: 768px) {
    .welcome-hero { flex-direction: column; align-items: flex-start; }
    .hero-streak { align-self: flex-start; }
    .stats-grid { grid-template-columns: 1fr 1fr; }
    .stats-grid > .stat-card:last-child:nth-child(odd) { grid-column: 1 / -1; }
    .two-col { grid-template-columns: 1fr; }
    .two-col-5-7 { grid-template-columns: 1fr; }
}
@media (max-width: 576px) {
    .content-area { padding: var(--jc-space-3); }
    .stats-grid { grid-template-columns: 1fr 1fr; gap: var(--jc-space-3); }
    .notif-dropdown { width: calc(100vw - 20px); right: -6px; }
    .welcome-hero { padding: var(--jc-space-5); }
    /* Intentionally smaller than --jc-fs-h2 on the narrowest screens —
       keeps the greeting from crowding the streak badge next to it. */
    .hero-greeting { font-size: 18px; }
}

/* ── Renewal Banner (slim strip under the topbar) ── */
.renewal-banner {
    --rb: var(--warning); --rb-soft: var(--warning-soft); --rb-mid: var(--warning-mid); --rb-ink: #8a4b00;
    display: flex; align-items: center; gap: 12px;
    margin: 14px 24px 0; padding: 10px 10px 10px 12px;
    border-radius: 14px; border: 1px solid var(--rb-mid);
    background: var(--rb-soft); color: var(--rb-ink);
    font-size: 13px; line-height: 1.45;
    animation: bannerSlideIn .3s ease;
}
@keyframes bannerSlideIn {
    from { opacity: 0; transform: translateY(-8px); }
    to   { opacity: 1; transform: translateY(0); }
}
.renewal-banner.danger { --rb: #e8590c; --rb-soft: #fff4e6; --rb-mid: #ffd8a8; --rb-ink: #a63e00; }
.renewal-banner.notice { --rb: var(--red); --rb-soft: var(--surface); --rb-mid: var(--border); --rb-ink: var(--text-2); }
[data-theme="dark"] .renewal-banner         { --rb-ink: #ffc078; }
[data-theme="dark"] .renewal-banner.danger  { --rb-soft: #2b1606; --rb-mid: #5c2d0c; --rb-ink: #ffa94d; }
[data-theme="dark"] .renewal-banner.notice  { --rb-ink: var(--text-2); }
.renewal-banner .rb-icon {
    width: 32px; height: 32px; border-radius: 10px; flex-shrink: 0;
    display: grid; place-items: center; font-size: 14px;
    background: var(--rb); color: #fff;
}
.renewal-banner .rb-body { flex: 1; min-width: 0; }
.renewal-banner .rb-body strong { font-weight: 700; }
.renewal-banner .rb-details {
    background: none; border: none; padding: 6px 8px; cursor: pointer;
    color: inherit; font: inherit; font-weight: 600; text-decoration: underline; text-underline-offset: 3px;
    flex-shrink: 0; white-space: nowrap;
}
.renewal-banner .banner-action {
    display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;
    padding: 8px 14px; border-radius: 999px;
    background: var(--rb); color: #fff;
    font-size: 12.5px; font-weight: 700; text-decoration: none; white-space: nowrap;
    transition: filter .15s, transform .15s;
}
.renewal-banner .banner-action:hover { filter: brightness(.92); color: #fff; }
.renewal-banner .banner-close {
    width: 30px; height: 30px; border-radius: 8px; flex-shrink: 0;
    background: none; border: none; cursor: pointer;
    color: inherit; opacity: .55; font-size: 14px; line-height: 1;
    transition: opacity .15s, background .15s;
}
.renewal-banner .banner-close:hover { opacity: 1; background: rgba(0,0,0,.06); }
/* The home view has the full renewal card, so the strip only follows the
   member onto other pages (showDashboard/loadContent toggle .dash-home). */
body.dash-home .renewal-banner { display: none; }
@media (max-width: 576px) {
    .renewal-banner { margin: 10px 12px 0; flex-wrap: wrap; }
    .renewal-banner .rb-body { flex-basis: calc(100% - 90px); }
    .renewal-banner .rb-details { margin-left: 32px; }
    .renewal-banner .banner-action { margin-left: auto; }
}

/* ── Membership access modal (countdown / grace / lock screen) ── */
.acc-overlay {
    /* above the sidebar (500), the chat bubble (2000) and the weekly check-in card (2100) */
    position: fixed; inset: 0; z-index: 9500;
    display: grid; place-items: center; padding: 16px;
    background: rgba(12, 12, 16, .5);
    -webkit-backdrop-filter: blur(10px) saturate(120%);
    backdrop-filter: blur(10px) saturate(120%);
    opacity: 0; transition: opacity .22s ease;
}
.acc-overlay[hidden] { display: none; }
.acc-overlay.open { opacity: 1; }
body.acc-open { overflow: hidden; }
.acc-card {
    --acc: var(--red); --acc-soft: var(--red-soft); --acc-ink: var(--red-dark);
    position: relative; width: min(520px, 100%); max-height: calc(100dvh - 32px); overflow-y: auto;
    background: var(--surface); color: var(--text);
    border-radius: 24px; box-shadow: 0 30px 80px rgba(0,0,0,.35);
    transform: translateY(14px) scale(.97); transition: transform .28s cubic-bezier(.2,.9,.3,1.2);
}
.acc-overlay.open .acc-card { transform: none; }
.acc-card.tone-amber  { --acc: #f08c00; --acc-soft: #fff4e6; --acc-ink: #a35a00; }
.acc-card.tone-orange { --acc: #e8590c; --acc-soft: #fff0e6; --acc-ink: #a63e00; }
.acc-card.tone-slate  { --acc: #495057; --acc-soft: #f1f3f5; --acc-ink: #343a40; }
[data-theme="dark"] .acc-card.tone-red    { --acc-soft: #2a1215; --acc-ink: #ff8787; }
[data-theme="dark"] .acc-card.tone-amber  { --acc-soft: #2b1d05; --acc-ink: #ffc078; }
[data-theme="dark"] .acc-card.tone-orange { --acc-soft: #2b1606; --acc-ink: #ffa94d; }
[data-theme="dark"] .acc-card.tone-slate  { --acc: #868e96; --acc-soft: #25262b; --acc-ink: #ced4da; }

.acc-card:focus { outline: none; }
.acc-hero {
    position: relative; overflow: hidden; text-align: center;
    padding: 30px 28px 22px;
    background:
        radial-gradient(60% 70% at 50% 0%, var(--acc-soft) 0%, transparent 100%),
        var(--surface);
}
.acc-x {
    position: absolute; top: 14px; right: 14px; z-index: 1;
    width: 34px; height: 34px; border-radius: 10px; border: none;
    background: var(--surface-2); color: var(--text-muted); cursor: pointer;
    display: grid; place-items: center; transition: background .15s, color .15s;
}
.acc-x:hover { background: var(--surface-3); color: var(--text); }

.acc-ring { position: relative; width: 116px; height: 116px; margin: 0 auto 14px; }
.acc-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
.acc-ring .trk { stroke: var(--acc-soft); }
.acc-ring .bar { stroke: var(--acc); stroke-linecap: round; transition: stroke-dashoffset 1s ease .2s; }
.acc-ring-val {
    position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center;
    font-size: 40px; font-weight: 800; line-height: 1; color: var(--acc-ink); font-variant-numeric: tabular-nums;
}
.acc-ring-val.txt { font-size: 22px; }
.acc-ring-val small { font-size: 10.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); margin-top: 6px; }
.acc-badge {
    position: relative; width: 76px; height: 76px; margin: 0 auto 16px; border-radius: 24px;
    display: grid; place-items: center; font-size: 30px;
    background: var(--acc); color: #fff;
    box-shadow: 0 12px 28px -8px var(--acc), 0 0 0 8px var(--acc-soft);
}
.acc-eyebrow {
    display: inline-flex; align-items: center; gap: 6px;
    font-size: 11px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--acc-ink);
}
.acc-eyebrow::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--acc); }
.acc-title { position: relative; font-size: 22px; font-weight: 800; letter-spacing: -.01em; margin: 6px 0 0; line-height: 1.25; }

.acc-body { padding: 0 28px 6px; text-align: center; }
.acc-text { font-size: 14px; line-height: 1.6; color: var(--text-muted); margin: 0; }
.acc-text b { color: var(--text); font-weight: 700; }

.acc-tl { display: flex; margin: 22px 0 4px; }
.acc-tl-node { flex: 1; position: relative; font-size: 11.5px; color: var(--text-muted); min-width: 0; }
.acc-tl-node::before {
    content: ''; position: absolute; top: 8px; right: 50%; width: 100%; height: 2px; background: var(--border);
}
.acc-tl-node:first-child::before { display: none; }
.acc-tl-node.end::before, .acc-tl-node.now::before { background: var(--acc); }
.acc-tl-node.grace::before { background: repeating-linear-gradient(90deg, var(--acc) 0 5px, transparent 5px 10px); }
.acc-tl-node.lock::before  { background: repeating-linear-gradient(90deg, var(--border-strong) 0 5px, transparent 5px 10px); }
.acc-tl-dot {
    position: relative; z-index: 1; width: 18px; height: 18px; margin: 0 auto 7px; border-radius: 50%;
    background: var(--surface); border: 2px solid var(--border-strong);
    display: grid; place-items: center; font-size: 8px; color: var(--text-muted);
}
.acc-tl-node.done .acc-tl-dot, .acc-tl-node.end .acc-tl-dot { background: var(--acc); border-color: var(--acc); }
.acc-tl-node.now .acc-tl-dot { background: var(--acc); border-color: var(--acc); box-shadow: 0 0 0 5px var(--acc-soft); }
.acc-tl-node.grace .acc-tl-dot { border-style: dashed; border-color: var(--acc); }
.acc-tl-node.lock .acc-tl-dot { background: var(--text); border-color: var(--text); color: var(--surface); }
.acc-tl-node b { display: block; font-size: 12px; color: var(--text); font-weight: 700; }
.acc-tl-node.now b { color: var(--acc-ink); }

.acc-plan {
    display: flex; align-items: center; gap: 12px; text-align: left;
    margin-top: 18px; padding: 12px 14px; border-radius: 16px;
    background: var(--surface-2); border: 1px solid var(--border);
}
.acc-plan-ic {
    width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
    display: grid; place-items: center; font-size: 16px;
    background: var(--acc-soft); color: var(--acc-ink);
}
.acc-plan-main { flex: 1; min-width: 0; }
.acc-plan-main b { display: block; font-size: 14px; font-weight: 700; }
.acc-plan-main span { font-size: 12px; color: var(--text-muted); }
.acc-plan-price { font-size: 15px; font-weight: 800; white-space: nowrap; color: var(--text); }
.acc-plan-price small { font-size: 11.5px; font-weight: 600; color: var(--text-muted); }

/* The renewal facts: 1px gaps over a border-coloured grid = hairlines */
.acc-facts {
    display: grid; grid-template-columns: 1fr 1fr; gap: 1px;
    margin: 18px 0 0; text-align: left;
    background: var(--border); border: 1px solid var(--border); border-radius: 16px; overflow: hidden;
}
.acc-fact { background: var(--surface); padding: 12px 14px; min-width: 0; }
.acc-fact.wide { grid-column: 1 / -1; }
.acc-fact dt {
    display: flex; align-items: center; gap: 6px; margin-bottom: 6px;
    font-size: 10.5px; font-weight: 700; color: var(--text-muted);
    text-transform: uppercase; letter-spacing: .07em; white-space: nowrap;
}
.acc-fact dt i { font-size: 10px; color: var(--text-light); }
.acc-fact dd { margin: 0; }
.acc-fact.wide dd { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 10px; }
.acc-val { display: block; font-size: 14.5px; font-weight: 700; line-height: 1.3; color: var(--text); overflow-wrap: anywhere; }
.acc-val.amt { font-size: 20px; font-weight: 800; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }
.acc-sub { display: block; margin-top: 3px; font-size: 12px; line-height: 1.45; color: var(--text-muted); }
.acc-fact.wide .acc-sub { margin-top: 0; }
.acc-note { font-style: italic; }
.acc-crown { margin-left: 5px; font-size: 11px; color: #e0a800; }
.acc-pay { display: flex; align-items: center; gap: 7px; }
.acc-pay i { font-size: 13px; }
.acc-pay.is-success i { color: var(--success); }
.acc-pay.is-warning i { color: var(--warning); }
.acc-pay.is-danger i  { color: var(--red); }
.acc-pay.is-info i    { color: var(--info); }
.acc-pay.is-neutral i { color: var(--text-muted); }
.acc-meter { display: block; height: 5px; margin-top: 8px; border-radius: 5px; background: var(--surface-3); overflow: hidden; }
.acc-meter i { display: block; height: 100%; border-radius: 5px; background: var(--acc); }
.acc-link {
    display: inline-flex; align-items: center; gap: 5px; padding: 0; flex-shrink: 0;
    background: none; border: 0; font: inherit; font-size: 12px; font-weight: 700; color: var(--red);
    cursor: pointer; white-space: nowrap;
}
.acc-fact.wide .acc-link { margin-left: auto; }
.acc-link i { font-size: 10px; }
.acc-link:hover { text-decoration: underline; }
.acc-tip {
    display: flex; align-items: center; gap: 10px; text-align: left;
    margin-top: 10px; padding: 10px 12px; border-radius: 14px;
    background: var(--surface-2); font-size: 12.5px; line-height: 1.5; color: var(--text-2);
}
.acc-tip-ic {
    width: 30px; height: 30px; border-radius: 10px; flex-shrink: 0;
    display: grid; place-items: center; background: var(--warning-soft); color: var(--warning);
}
.acc-tip p { flex: 1; min-width: 0; margin: 0; }
.acc-tip b { color: var(--text); }

.acc-locked-lbl {
    margin: 18px 0 8px; font-size: 11px; font-weight: 700; letter-spacing: .08em;
    text-transform: uppercase; color: var(--text-light);
}
.acc-chips { display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; }
.acc-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 6px 11px; border-radius: 999px;
    background: var(--surface-2); border: 1px solid var(--border); font-size: 12px; font-weight: 600; color: var(--text-2);
}
.acc-chip i { font-size: 10px; color: var(--text-muted); }

.acc-actions { display: grid; gap: 8px; padding: 22px 28px 20px; }
.acc-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    height: 48px; border-radius: 14px; border: none; cursor: pointer;
    font: inherit; font-size: 14.5px; font-weight: 700; text-decoration: none;
    transition: filter .15s, transform .15s, background .15s;
}
.acc-btn:active { transform: scale(.98); }
.acc-btn:focus-visible { outline: 3px solid var(--acc-soft); outline-offset: 2px; }
.acc-btn.primary { background: var(--acc); color: #fff; box-shadow: 0 10px 22px -10px var(--acc); }
.acc-btn.primary:hover { filter: brightness(.93); }
.acc-btn.ghost { background: transparent; color: var(--text-2); height: 42px; }
.acc-btn.ghost:hover { background: var(--surface-2); }
.acc-more { display: flex; gap: 6px; }
.acc-more .acc-btn { flex: 1; }

.acc-foot {
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 12px 28px; border-top: 1px solid var(--border);
    font-size: 12px; color: var(--text-muted);
}
.acc-foot a { color: var(--text-2); font-weight: 600; text-decoration: none; white-space: nowrap; }
.acc-foot a:hover { color: var(--red); }

@media (max-width: 480px) {
    .acc-hero { padding: 26px 20px 18px; }
    .acc-body { padding: 0 20px 4px; }
    .acc-actions { padding: 18px 20px 16px; }
    .acc-foot { padding: 12px 20px; flex-direction: column; text-align: center; gap: 6px; }
    .acc-title { font-size: 19px; }
    .acc-tl-node { font-size: 10.5px; }
    .acc-fact { padding: 10px 12px; }
    .acc-val.amt { font-size: 18px; }
    .acc-tip { flex-wrap: wrap; }
    .acc-tip p { flex-basis: calc(100% - 40px); }
    .acc-tip .acc-link { margin-left: 40px; }
}
@media (prefers-reduced-motion: reduce) {
    .acc-overlay, .acc-card, .acc-ring .bar { transition: none; }
}

/* Sidebar: pages a locked member can't open */
.sb-link.is-locked { opacity: .55; }
.sb-link .sb-lock { margin-left: auto; font-size: 10.5px; color: var(--text-muted); }
</style>
</head>
<body class="dash-home">
<div id="page-loader"></div>
<div class="app-shell">

<!-- ════════════════════════════════════
     SIDEBAR
════════════════════════════════════ -->
<aside class="sidebar" id="sidebar" role="navigation" aria-label="Member navigation">

    <!-- Logo -->
    <div class="sb-logo">
        <img src="../logo.png" alt="JC Fitness" class="sidebar-logo logo-light"
             onerror="this.style.display='none'; this.closest('.sb-logo').querySelector('.sb-logo-fallback').style.display='flex';">
        <img src="../assets/images/logo2.png" alt="JC Fitness" class="sidebar-logo logo-dark"
             onerror="this.style.display='none'; this.closest('.sb-logo').querySelector('.logo-light').style.display='block';">
        <div class="sb-logo-fallback" style="display:none;">
            <div class="sb-logo-icon"><i class="fas fa-dumbbell"></i></div>
            <div class="sb-logo-text">
                <span class="sb-logo-name">JC FITNESS</span>
                <span class="sb-logo-role">Member Portal</span>
            </div>
        </div>
    </div>

    <!-- Profile -->
    <div class="sb-profile-card" id="sidebarProfileCard" onclick="loadContent('profile.php','My Profile')">
        <div class="sb-profile-avatar" id="sidebarProfileAvatar">
            <?php if ($photoUrl): ?>
                <img src="<?= h($photoUrl) ?>" alt="Profile" id="sidebarProfileImg">
            <?php else: ?>
                <span id="sidebarProfileInitials"><?= h(strtoupper(substr($member['first_name'],0,1).substr($member['last_name'],0,1))) ?></span>
            <?php endif; ?>
        </div>
        <div class="sb-profile-info">
            <div class="sb-profile-name" id="sidebarProfileName"><?= h($member['first_name'].' '.$member['last_name']) ?></div>
            <div class="sb-plan-pill <?= $plan_badge_class ?>" id="sidebarProfilePlan">
                <i class="fas <?= ($plan_badge_class === 'danger') ? 'fa-dumbbell' : 'fa-id-card' ?>"></i>
                <?= h($member['plan_name'] ?? 'No Plan') ?>
            </div>
        </div>
    </div>

    <!-- Nav -->
    <nav class="sb-nav">
        <div class="sb-section-label">Overview</div>
        <a class="sb-link active" href="#" data-page="dashboard" onclick="showDashboard();return false;">
            <i class="fas fa-chart-pie sb-icon"></i><span>Dashboard</span>
        </a>

        <div class="sb-section-label">Account</div>
        <div class="sb-group" id="sbProfileGroup">
            <button type="button" class="sb-link sb-group-toggle" aria-expanded="false" aria-controls="sbProfileSub" onclick="toggleSbGroup(this.parentElement)">
                <i class="fas fa-user sb-icon"></i><span>My Profile</span>
                <i class="fas fa-chevron-down sb-chevron" aria-hidden="true"></i>
            </button>
            <div class="sb-sub" id="sbProfileSub">
                <div class="sb-sub-inner">
                    <a class="sb-link sb-sublink" href="#" data-page="profile" onclick="loadContent('profile.php','My Profile');return false;">
                        <span>Profile</span>
                    </a>
                    <a class="sb-link sb-sublink" href="#" data-page="account" onclick="loadContent('profile.php?section=account','Account Details');return false;">
                        <span>Account Details</span>
                    </a>
                </div>
            </div>
        </div>

        <div class="sb-section-label">Training</div>
        <a class="sb-link" href="#" data-page="workout" onclick="loadContent('workout.php','My Workout');return false;">
            <i class="fas fa-dumbbell sb-icon"></i><span>My Workout</span>
        </a>
        <div class="sb-group" id="sbScheduleGroup">
            <button type="button" class="sb-link sb-group-toggle" aria-expanded="false" aria-controls="sbScheduleSub" onclick="toggleSbGroup(this.parentElement)">
                <i class="fas fa-calendar-check sb-icon"></i><span>My Schedule</span>
                <?php if ($is_premium && count($upcoming_sessions) > 0): ?>
                    <span class="sb-badge" title="Upcoming sessions"><?= count($upcoming_sessions) ?></span>
                <?php endif; ?>
                <i class="fas fa-chevron-down sb-chevron" aria-hidden="true"></i>
            </button>
            <div class="sb-sub" id="sbScheduleSub">
                <div class="sb-sub-inner">
                    <a class="sb-link sb-sublink" href="#" data-page="my_schedule" onclick="loadContent('my_schedule.php','My Schedule');return false;">
                        <span>Sessions</span>
                        <?php if (!$is_premium && !$pt_done): ?>
                            <span class="sb-pro" title="Comes with a PT package"><i class="fas fa-dumbbell"></i></span>
                        <?php elseif (count($upcoming_sessions) > 0): ?>
                            <span class="sb-badge"><?= count($upcoming_sessions) ?></span>
                        <?php endif; ?>
                    </a>
                    <a class="sb-link sb-sublink" href="#" data-page="attendance" onclick="loadContent('attendance.php','Attendance');return false;">
                        <span>Attendance</span>
                    </a>
                </div>
            </div>
        </div>

        <div class="sb-section-label">Finance</div>
        <a class="sb-link" href="#" data-page="payments" onclick="loadContent('payments.php','My Payments');return false;">
            <i class="fas fa-credit-card sb-icon"></i><span>Payments</span>
        </a>

        <div class="sb-section-label">Progress</div>
        <a class="sb-link" href="#" data-page="workout_summary" onclick="loadContent('workout_summary.php','My Progress');return false;">
            <i class="fas fa-chart-line sb-icon"></i><span>My Progress</span>
        </a>

        <div class="sb-section-label">Communication</div>
        <?php if ($is_premium): ?>
        <a class="sb-link" href="#" data-page="messages" onclick="loadContent('messages.php','Messages');return false;">
            <i class="fas fa-comments sb-icon"></i><span>Messages</span>
            <?php if ($msg_unread_count > 0): ?>
                <span class="sb-badge" id="sbMsgBadge"><?= $msg_unread_count > 9 ? '9+' : $msg_unread_count ?></span>
            <?php else: ?>
                <span class="sb-badge" id="sbMsgBadge" style="display:none;">0</span>
            <?php endif; ?>
        </a>
        <?php endif; ?>
        <a class="sb-link" href="#" data-page="notifications" onclick="loadContent('notifications.php','Notifications');return false;">
            <i class="fas fa-bell sb-icon"></i><span>Notifications</span>
            <?php if ($notif_unread_count > 0): ?>
                <span class="sb-badge" id="sbNotifBadge"><?= $notif_unread_count > 9 ? '9+' : $notif_unread_count ?></span>
            <?php else: ?>
                <span class="sb-badge" id="sbNotifBadge" style="display:none;">0</span>
            <?php endif; ?>
        </a>
    </nav>

    <div class="sb-footer">
        <a class="sb-link logout" href="#" onclick="event.preventDefault();confirmLogout();">
            <i class="fas fa-sign-out-alt sb-icon"></i><span>Logout</span>
        </a>
    </div>
</aside>

<div class="sb-overlay" id="sbOverlay" onclick="closeSidebar()"></div>

<!-- ════════════════════════════════════
     MAIN COLUMN
════════════════════════════════════ -->
<div class="main-col">
    <header class="topbar">
        <div class="topbar-left">
            <button class="hamburger" id="hamburgerBtn" onclick="openSidebar()" aria-label="Open menu">
                <i class="fas fa-bars"></i>
            </button>
            <div class="topbar-title">
                <h6 id="headerTitle">Member Dashboard</h6>
                <small id="headerSubtitle"><?= h($member['branch_name'] ?? 'JC Fitness') ?></small>
            </div>
        </div>

        <div class="topbar-right">
            <button class="icon-btn" id="themeToggle" title="Toggle dark mode">
                <i class="fas fa-moon" id="themeIcon"></i>
            </button>

            <!-- Notification Bell -->
            <div class="notif-bell-wrap" id="notifBellWrap">
                <button class="icon-btn" id="notifBellBtn" onclick="toggleNotifDropdown(event)" aria-label="Notifications">
                    <i class="fas fa-bell"></i>
                    <?php if ($notif_unread_count > 0): ?>
                    <span class="notif-badge" id="notifBadge"><?= $notif_unread_count > 9 ? '9+' : $notif_unread_count ?></span>
                    <?php else: ?>
                    <span class="notif-badge" id="notifBadge" style="display:none;">0</span>
                    <?php endif; ?>
                </button>

                <div class="notif-dropdown" id="notifDropdown">
                    <div class="notif-dd-header">
                        <div class="notif-dd-title">
                            <i class="fas fa-bell"></i> Notifications
                            <?php if ($notif_unread_count > 0): ?>
                            <span class="notif-count-badge" id="notifCountLabel"><?= $notif_unread_count ?> new</span>
                            <?php else: ?>
                            <span class="notif-count-badge" id="notifCountLabel" style="display:none;"></span>
                            <?php endif; ?>
                        </div>
                        <button class="notif-dd-markall" id="markAllReadBtn" onclick="markAllRead(event)"
                            <?= $notif_unread_count == 0 ? 'style="display:none;"' : '' ?>>Mark all read</button>
                    </div>

                    <div class="notif-dd-list" id="notifDdList">
                    <?php if (empty($notif_bell_items)): ?>
                        <div class="notif-dd-empty"><i class="fas fa-bell-slash"></i>You're all caught up!</div>
                    <?php else: ?>
                        <?php foreach ($notif_bell_items as $idx => $ni):
                            $is_unread = $ni['status'] !== 'Read';
                            $ref = $ni['reference_type'] ?? '';
                            if ($ref === 'renewal_reminder')           { $ic='notif-dd-icon--renewal';  $ico='fa-arrows-rotate'; }
                            elseif (str_contains($ref,'payment'))      { $ic='notif-dd-icon--payment';  $ico='fa-receipt'; }
                            elseif ($ref === 'chat_message')           { $ic='notif-dd-icon--chat';     $ico='fa-comment-dots'; }
                            elseif (str_contains($ref,'session'))      { $ic='notif-dd-icon--session';  $ico='fa-calendar-check'; }
                            elseif (str_contains($ref,'workout'))      { $ic='notif-dd-icon--workout';  $ico='fa-dumbbell'; }
                            elseif (str_contains($ref,'announcement')) { $ic='notif-dd-icon--announce'; $ico='fa-bullhorn'; }
                            else                                       { $ic='notif-dd-icon--default';  $ico='fa-bell'; }
                            $diff = time() - strtotime($ni['created_at']);
                            $tl = $diff<60?'Just now':($diff<3600?floor($diff/60).'m ago':($diff<86400?floor($diff/3600).'h ago':($diff<604800?floor($diff/86400).'d ago':date('M j',strtotime($ni['created_at'])))));
                            $hidden = $idx >= 5 ? 'notif-hidden' : '';
                        ?>
                        <div class="notif-dd-item <?= $is_unread?'unread':'' ?> <?= $hidden ?>"
                             data-id="<?= (int)$ni['notification_id'] ?>"
                             data-unread="<?= $is_unread?'1':'0' ?>"
                             data-ref-type="<?= h($ref) ?>"
                             data-ref-id="<?= (int)($ni['reference_id'] ?? 0) ?>"
                             onclick="handleNotifClick(<?= (int)$ni['notification_id'] ?>,this)">
                            <?php if($is_unread):?><span class="notif-dd-dot"></span><?php endif;?>
                            <div class="notif-dd-icon <?= $ic ?>"><i class="fas <?= $ico ?>"></i></div>
                            <div class="notif-dd-body">
                                <div class="notif-dd-subject"><?= h(strip_tags($ni['subject'])) ?></div>
                                <div class="notif-dd-msg"><?= h(mb_substr(strip_tags($ni['message']),0,80)).(mb_strlen(strip_tags($ni['message']))>80?'…':'') ?></div>
                                <div class="notif-dd-time"><i class="far fa-clock"></i> <?= $tl ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php if (count($notif_bell_items) > 5): ?>
                        <div class="notif-dd-show-more" id="notifShowMore" onclick="toggleShowMore(this)">
                            <i class="fas fa-chevron-down"></i> Show <?= count($notif_bell_items)-5 ?> more
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                    </div>

                    <div class="notif-dd-footer">
                        <a href="#" onclick="closeNotifDropdown();loadContent('notifications.php','Notifications');return false;">
                            View all notifications <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Today: time of day + date (the member's name and photo are in the sidebar card) -->
            <?= jcHeaderClockHtml('member') ?>
        </div>
    </header>

    <!-- ════════════════════════════════════
         CONTENT
    ════════════════════════════════════ -->
    <!-- ════ Renewal banner: expiring / grace / payment under review (hidden per tab session when dismissed) ════ -->
    <?php if ($acc_banner): ?>
    <div class="renewal-banner <?= $acc_banner['tone'] ?>" id="renewalBanner" role="status">
        <span class="rb-icon" aria-hidden="true"><i class="fas <?= $acc_banner['icon'] ?>"></i></span>
        <div class="rb-body"><?= $acc_banner['html'] ?></div>
        <?php if ($acc_modal): ?>
        <button type="button" class="rb-details" onclick="jcShowAccessModal()">Details</button>
        <?php endif; ?>
        <a href="#" onclick="<?= h($acc_banner['cta'][1]) ?>;hideBanner();return false;" class="banner-action">
            <?= h($acc_banner['cta'][0]) ?> <i class="fas fa-arrow-right"></i>
        </a>
        <button type="button" class="banner-close" onclick="hideBanner()" aria-label="Dismiss"><i class="fas fa-xmark"></i></button>
    </div>
    <?php endif; ?>

    <!-- ════ Membership modal: countdown, grace period, lock screen, and the renewal details on demand ════ -->
    <?php if ($acc_modal): $m = $acc_modal; $dismissible = !$acc_locked; ?>
    <div class="acc-overlay" id="accessModal" hidden>
        <div class="acc-card tone-<?= $m['tone'] ?>" role="dialog" aria-modal="true" aria-labelledby="accTitle" aria-describedby="accText" tabindex="-1">
            <div class="acc-hero">
                <?php if ($dismissible): ?>
                <button type="button" class="acc-x" onclick="jcCloseAccessModal()" aria-label="Close"><i class="fas fa-xmark"></i></button>
                <?php endif; ?>
                <?php if (!empty($m['counter'])):
                    $c = $m['counter']; $circ = round(2 * M_PI * 50, 2); ?>
                <div class="acc-ring">
                    <svg viewBox="0 0 116 116" aria-hidden="true">
                        <circle class="trk" cx="58" cy="58" r="50" fill="none" stroke-width="9"/>
                        <circle class="bar" cx="58" cy="58" r="50" fill="none" stroke-width="9"
                                stroke-dasharray="<?= $circ ?>" stroke-dashoffset="<?= $circ ?>"
                                data-offset="<?= round($circ * (1 - min(1, $c['pct'])), 2) ?>"/>
                    </svg>
                    <div class="acc-ring-val <?= is_int($c['value']) ? '' : 'txt' ?>">
                        <?= h($c['value']) ?><small><?= h($c['unit']) ?></small>
                    </div>
                </div>
                <?php else: ?>
                <div class="acc-badge" aria-hidden="true"><i class="fas <?= $m['icon'] ?>"></i></div>
                <?php endif; ?>
                <div class="acc-eyebrow"><?= h($m['eyebrow']) ?></div>
                <h2 class="acc-title" id="accTitle"><?= h($m['title']) ?></h2>
            </div>

            <div class="acc-body">
                <p class="acc-text" id="accText"><?= $m['text'] ?></p>

                <?php if (!empty($m['timeline'])): ?>
                <div class="acc-tl" aria-hidden="true">
                    <?php foreach ($m['timeline'] as [$kind, $label, $when]): ?>
                    <div class="acc-tl-node <?= $kind ?>">
                        <div class="acc-tl-dot"><?php if ($kind === 'lock'): ?><i class="fas fa-lock"></i><?php endif; ?></div>
                        <b><?= h($label) ?></b><?= h($when) ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($m['pending'])): $p = $m['pending']; ?>
                <div class="acc-plan">
                    <span class="acc-plan-ic"><i class="fas fa-receipt"></i></span>
                    <div class="acc-plan-main">
                        <b><?= h($p['plan_name'] ?? 'Membership payment') ?></b>
                        <span><?= h($p['receipt_number'] ?: 'Receipt pending') ?> · submitted <?= $acc_day($p['payment_date'], 'M j, Y') ?></span>
                    </div>
                    <div class="acc-plan-price">₱<?= number_format((float)$p['amount']) ?></div>
                </div>
                <?php elseif (!empty($m['facts'])): $pay = $rn_card['pay']; ?>
                <dl class="acc-facts">
                    <div class="acc-fact">
                        <dt><i class="fas fa-id-card" aria-hidden="true"></i>Status</dt>
                        <dd>
                            <span class="chip <?= $rn_status[0] ?>"><i class="fas fa-circle" aria-hidden="true"></i><?= h($rn_status[1]) ?></span>
                            <span class="acc-sub"><?= h($member['plan_name'] ?: 'No plan yet') ?><?php
                                // the contract (month X of N) and PT sessions left (includes/plan_pricing.php, pt_packages.php)
                                $acc_ctr = $member['plan_name'] ? jcMemberContract($member) : null;
                                if ($acc_ctr && $acc_ctr['kind'] === 'contract' && !$acc_ctr['ended']) echo ' · month ' . (int)$acc_ctr['month_no'] . ' of ' . (int)$acc_ctr['months'];
                                if ($pt_access['via'] === 'pt') echo ' · ' . (int)$pt_access['left'] . ' PT session' . ((int)$pt_access['left'] === 1 ? '' : 's') . ' left'; ?></span>
                        </dd>
                    </div>
                    <div class="acc-fact">
                        <dt><i class="fas fa-calendar-day" aria-hidden="true"></i><?= $rn_exp[0] ?></dt>
                        <dd>
                            <span class="acc-val"><?= h($rn_exp[1]) ?></span>
                            <span class="acc-sub"><?= h($rn_exp[2]) ?></span>
                            <?php if ($rn_term_pct !== null || $acc_state === 'grace'): ?>
                            <span class="acc-meter" aria-hidden="true"><i style="width:<?= round(100 * ($acc_state === 'grace' ? $access['grace_left'] / JC_GRACE_DAYS : $rn_term_pct)) ?>%"></i></span>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div class="acc-fact">
                        <dt><i class="fas fa-rotate" aria-hidden="true"></i>Renewal option</dt>
                        <dd>
                            <?php if ($rn_show): ?>
                            <span class="acc-val"><?= h($rn_show['name']) ?><?php if ($rn_show['premium']): ?><i class="fas fa-dumbbell acc-crown" title="Includes a personal trainer"></i><?php endif; ?></span>
                            <span class="acc-sub"><?= h($rn_show['term']) ?> · until <?= $rn_stage === 'review' ? 'about ' : '' ?><?= $acc_day($rn_show['until'], 'M j, Y') ?></span>
                            <?php if ($rn_show['note']): ?><span class="acc-sub acc-note"><?= h($rn_show['note']) ?></span><?php endif; ?>
                            <?php else: ?>
                            <span class="acc-val">—</span>
                            <span class="acc-sub">Ask the front desk</span>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div class="acc-fact">
                        <dt><i class="fas fa-peso-sign" aria-hidden="true"></i>Renewal amount</dt>
                        <dd>
                            <?php if ($rn_show): ?>
                            <span class="acc-val amt"><?= h($rn_peso($rn_show['amount'])) ?></span>
                            <span class="acc-sub"><?= $rn_show['months'] > 1 ? h($rn_peso(round($rn_show['amount'] / $rn_show['months']))) . '/mo · ' : '' ?>GCash or bank transfer</span>
                            <?php else: ?>
                            <span class="acc-val amt">—</span>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div class="acc-fact wide">
                        <dt><i class="fas fa-receipt" aria-hidden="true"></i>Payment status</dt>
                        <dd>
                            <span class="acc-val acc-pay is-<?= $pay[0] ?>"><i class="fas <?= $pay[1] ?>" aria-hidden="true"></i><?= h($pay[2]) ?></span>
                            <?php if ($pay[3] !== ''): ?><span class="acc-sub"><?= h($pay[3]) ?></span><?php endif; ?>
                            <button type="button" class="acc-link" onclick="jcAccessGo('payments.php','My Payments')">Payment history <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                        </dd>
                    </div>
                </dl>
                <?php if ($rn_tip): ?>
                <div class="acc-tip">
                    <span class="acc-tip-ic" aria-hidden="true"><i class="fas fa-piggy-bank"></i></span>
                    <p><b>Save <?= h($rn_tip['save']) ?></b> with <?= h($rn_tip['name']) ?>: <?= h($rn_tip['term']) ?> for <?= h($rn_tip['amount']) ?>, instead of <?= h($rn_tip['vs']) ?> renewing <?= h($rn_tip['opt']) ?>.</p>
                    <button type="button" class="acc-link" onclick="<?= h($acc_go($rn_tip['url'])) ?>">Choose this <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <?php if (!empty($m['locked'])): ?>
                <div class="acc-locked-lbl">Locked until you renew</div>
                <div class="acc-chips">
                    <?php foreach ($acc_locked_pages as $lp): ?>
                    <span class="acc-chip"><i class="fas fa-lock"></i><?= h($lp) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="acc-actions">
                <?php if (!empty($m['primary'])): ?>
                <button type="button" class="acc-btn primary" onclick="<?= h($m['primary'][2]) ?>">
                    <i class="fas <?= $m['primary'][1] ?>"></i> <?= h($m['primary'][0]) ?>
                </button>
                <?php endif; ?>
                <?php if (!empty($m['secondary'])): ?>
                <div class="acc-more">
                    <?php foreach ($m['secondary'] as [$label, $js]): ?>
                    <button type="button" class="acc-btn ghost" onclick="<?= h($js) ?>"><?= h($label) ?></button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="acc-foot">
                <span><i class="fas fa-location-dot"></i> Questions? Ask the front desk at <?= h($acc_branch) ?>.</span>
                <?php if ($acc_locked): ?>
                <a href="../logout.php"><i class="fas fa-arrow-right-from-bracket"></i> Log out</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <main class="content-area" id="content-area">
        <div class="content-loader" id="contentLoader">
            <div class="spin-ring"></div><span>Loading…</span>
        </div>

        <!-- ── Default Dashboard ── -->
        <div id="dashboard-default">

            <!-- Welcome Hero (the branch and today's date are in the top bar) -->
            <div class="welcome-hero">
                <div class="hero-left">
                    <div class="hero-greeting">
                        Good <?= (date('H')<12)?'Morning':(date('H')<17?'Afternoon':'Evening') ?>, <?= h($member['first_name']) ?>! 
                    </div>
                    <div class="hero-sub">
                        <?php if ($today_workout): ?>
                            <strong><?= h($today_workout['focus_area'] ?? $today_workout['day_name']) ?></strong> <?= h($today_workout['agenda'] ?? 'workout is on the agenda today.') ?>
                        <?php else: ?>
                            Stay consistent and crush your fitness goals today.
                        <?php endif; ?>
                    </div>
                    <div class="hero-tags">
                        <?php if (!empty($member['plan_name'])): ?>
                        <span class="hero-tag"><i class="fas fa-id-card"></i> <?= h($member['plan_name']) ?></span>
                        <?php endif; ?>
                        <?php if (!is_null($days_remaining)): ?>
                        <button type="button" class="hero-tag hero-tag-btn" onclick="jcShowAccessModal()" title="Membership details">
                            <i class="fas fa-calendar"></i> <?= $days_remaining === 0 ? 'Ends today' : $days_remaining . ' ' . $acc_s($days_remaining, 'day', 'days') . ' left' ?>
                            <i class="fas fa-chevron-right hero-tag-go" aria-hidden="true"></i>
                        </button>
                        <?php endif; ?>
                        <?php if ($member['current_streak'] > 0): ?>
                        <span class="hero-tag"><i class="fas fa-fire"></i> <?= $member['current_streak'] ?>-day streak</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="hero-streak">
                    <span class="hero-streak-val"><?= $member['current_streak'] ?></span>
                    <div class="hero-streak-lbl">Day Streak </div>
                </div>
            </div>

            <?php if ($session_alerts): $n_alerts = count($session_alerts); ?>
            <!-- Booked sessions the trainer can't make (includes/session_alerts.php) -->
            <section class="sess-alert" aria-labelledby="sessAlertTitle">
                <div class="sess-alert-icon" aria-hidden="true"><i class="fas fa-calendar-xmark"></i></div>
                <div class="sess-alert-main">
                    <div class="sess-alert-title" id="sessAlert content-area"><?= $n_alerts === 1 ? 'A training session needs a new time' : $n_alerts . ' training sessions need a new time' ?></div>
                    <div class="sess-alert-sub">Your trainer can't make <?= $n_alerts === 1 ? 'this booking' : 'these bookings' ?> any more. They'll pick a new time and you'll get a notification. You don't need to do anything.</div>
                    <ul class="sess-alert-list">
                        <?php foreach ($session_alerts as $a): $ts = strtotime($a['date']); ?>
                        <li>
                            <span class="sess-alert-date" aria-hidden="true"><b><?= date('D', $ts) ?></b><span><?= date('j', $ts) ?></span><small><?= date('M', $ts) ?></small></span>
                            <span class="sess-alert-info">
                                <strong><span class="visually-hidden"><?= h(date('l, F j', $ts)) ?>, </span><?= h(jcAvailRangeLabel($a['start'], $a['end'])) ?></strong>
                                <span>with <?= h($a['trainer_name']) ?> · <?= h(jcSessionAlertWhy($a, 'member')) ?></span>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="sess-alert-actions">
                        <?php if ($is_premium && $trainer): ?>
                        <a href="#" class="sess-alert-btn" onclick="loadContent('messages.php','Messages');return false;"><i class="fas fa-comment-dots"></i> Message your trainer</a>
                        <?php endif; ?>
                        <a href="#" class="sess-alert-link" onclick="loadContent('my_schedule.php','My Schedule');return false;">View my schedule <i class="fas fa-arrow-right"></i></a>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($rn_stage !== 'active'): $c = $rn_card; ?>
            <!-- Membership strip: only while something is due ($rn_card above). The details live in the membership modal. -->
            <section class="rn tone-<?= $c['tone'] ?><?= $c['alert'] ? ' is-alert' : '' ?>" id="renewalCard" aria-labelledby="rnTitle">
                <?php if ($c['ring']): $r = $c['ring']; $rc = round(2 * M_PI * 22, 2); ?>
                <div class="rn-ring" aria-hidden="true">
                    <svg viewBox="0 0 52 52">
                        <circle class="trk" cx="26" cy="26" r="22"/>
                        <circle class="bar" cx="26" cy="26" r="22" stroke-dasharray="<?= $rc ?>"
                                stroke-dashoffset="<?= round($rc * (1 - max(0.04, min(1, (float)$r['pct']))), 2) ?>"/>
                    </svg>
                    <div class="rn-ring-val<?= is_int($r['value']) ? '' : ' txt' ?>"><?= h($r['value']) ?></div>
                </div>
                <?php else: ?>
                <div class="rn-badge" aria-hidden="true"><i class="fas <?= $c['icon'] ?>"></i></div>
                <?php endif; ?>
                <div class="rn-main">
                    <h2 class="rn-title" id="rnTitle"><?= h($c['title']) ?></h2>
                    <p class="rn-meta">
                        <span class="rn-pay is-<?= $c['pay'][0] ?>"><i class="fas <?= $c['pay'][1] ?>" aria-hidden="true"></i><?= h($c['pay'][2]) ?></span>
                        <?php if ($c['pay'][3] !== ''): ?><span><?= h($c['pay'][3]) ?></span><?php endif; ?>
                    </p>
                </div>
                <div class="rn-actions">
                    <button type="button" class="rn-btn ghost" onclick="jcShowAccessModal()">Details</button>
                    <?php if ($rn_cta): ?>
                    <button type="button" class="rn-btn <?= $rn_cta[3] ? 'soft' : 'primary' ?>" onclick="<?= h("loadContent('{$rn_cta[2]}','My Payments')") ?>">
                        <i class="fas <?= $rn_cta[1] ?>" aria-hidden="true"></i><?= h($rn_cta[0]) ?>
                    </button>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>

            <!-- Stats Grid -->
            <div class="stats-grid">

                <!-- Workouts This Week -->
                <div class="stat-card" style="--stat-accent:var(--red)">
                    <div class="stat-card-header">
                        <div class="stat-label">Week Workouts</div>
                        <div class="stat-icon-wrap red"><i class="fas fa-dumbbell"></i></div>
                    </div>
                    <div class="stat-card-body">
                        <div class="stat-value"><?= $weekly_days ?></div>
                    </div>
                    <?php
                    $r=16; $circ=round(2*M_PI*$r,2);
                    $offset=round($circ*(1-$weekly_goal_pct/100),2);
                    ?>
                    <div class="ring-wrap">
                        <div class="ring">
                            <svg width="40" height="40" viewBox="0 0 40 40">
                                <circle class="ring-bg" cx="20" cy="20" r="<?=$r?>"/>
                                <circle class="ring-fg" cx="20" cy="20" r="<?=$r?>"
                                    stroke-dasharray="<?=$circ?>"
                                    stroke-dashoffset="<?=$offset?>"/>
                            </svg>
                            <div class="ring-pct"><?=$weekly_goal_pct?>%</div>
                        </div>
                        <div class="ring-label">
                            <?= $weekly_days >= $target_days
                                ? '<span style="color:var(--success);font-weight:600;">Goal reached! 🎉</span>'
                                : ($target_days - $weekly_days) . ' more to goal' ?>
                        </div>
                    </div>
                </div>

                <!-- Total Workouts -->
                <div class="stat-card" style="--stat-accent:var(--purple)">
                    <div class="stat-card-header">
                        <div class="stat-label">Total Workouts</div>
                        <div class="stat-icon-wrap purple"><i class="fas fa-trophy"></i></div>
                    </div>
                    <div class="stat-card-body">
                        <div class="stat-value"><?= $member['total_workouts_completed'] ?></div>
                    </div>
                    <div class="stat-footer"><span class="chip success"><i class="fas fa-star"></i> All-time workout days</span></div>
                </div>

                <!-- Streak -->
                <div class="stat-card" style="--stat-accent:var(--warning)">
                    <div class="stat-card-header">
                        <div class="stat-label">Current Streak</div>
                        <div class="stat-icon-wrap amber"><i class="fas fa-fire"></i></div>
                    </div>
                    <div class="stat-card-body">
                        <div class="stat-value"><?= $member['current_streak'] ?></div>
                    </div>
                    <div class="stat-footer"><span class="chip warning"><i class="fas fa-medal"></i> Best: <?= $member['longest_streak'] ?> days</span></div>
                </div>

                <!-- Monthly Visits -->
                <div class="stat-card" style="--stat-accent:var(--info)">
                    <div class="stat-card-header">
                        <div class="stat-label">Monthly Visits</div>
                        <div class="stat-icon-wrap blue"><i class="fas fa-building"></i></div>
                    </div>
                    <div class="stat-card-body">
                        <div class="stat-value"><?= (int)($attendance_stats['month_visits'] ?? 0) ?></div>
                    </div>
                    <div class="stat-footer"><span class="chip info"><i class="fas fa-history"></i> All-time: <?= (int)($attendance_stats['total_visits'] ?? 0) ?> visits</span></div>
                </div>

                <!-- Upcoming Sessions -->
                <div class="stat-card" style="--stat-accent:var(--info)">
                    <div class="stat-card-header">
                        <div class="stat-label">Upcoming Sessions</div>
                        <div class="stat-icon-wrap blue"><i class="fas fa-calendar-check"></i></div>
                    </div>
                    <div class="stat-card-body">
                        <div class="stat-value"><?= count($upcoming_sessions) ?></div>
                    </div>
                    <div class="stat-footer">
                        <?php if ($session_alerts): ?>
                            <span class="chip warning"><i class="fas fa-triangle-exclamation"></i> <?= count($session_alerts) ?> need<?= count($session_alerts) === 1 ? 's' : '' ?> a new time</span>
                        <?php elseif (count($upcoming_sessions) > 0): ?>
                            <span class="chip info"><i class="fas fa-clock"></i> <?= h($upcoming_sessions[0]['date_fmt'].' at '.$upcoming_sessions[0]['time_fmt']) ?></span>
                        <?php else: ?>
                            <span class="chip neutral"><i class="fas fa-calendar-times"></i> No upcoming sessions</span>
                        <?php endif; ?>
                    </div>
                </div>

            </div><!-- /.stats-grid -->

            <!-- Today's Workout + Upcoming Sessions -->
            <div class="two-col mb-16">

                <!-- Today -->
                <?php if ($today_workout): ?>
                <div class="today-card">
                    <div>
                        <div class="today-card-label"><i class="fas fa-calendar-day"></i> <?= h($today_workout['card_label'] ?? "Today's Workout") ?></div>
                        <div class="today-card-focus"><?= h($today_workout['focus_area'] ?? $today_workout['day_name']) ?></div>
                        <div class="today-card-meta">
                            <span><i class="fas fa-layer-group"></i> <?= h($today_workout['day_name']) ?></span>
                            <?php if (!empty($today_workout['duration_minutes'])): ?>
                            <span><i class="fas fa-clock"></i> <?= h($today_workout['duration_minutes']) ?> min</span>
                            <?php endif; ?>
                            <?php if (!empty($today_workout['trainer_name'])): ?>
                            <span><i class="fas fa-user-tie"></i> <?= h($today_workout['trainer_name']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <a href="#" class="btn-start" onclick="loadContent('workout.php','My Workout');return false;">
                        <i class="fas fa-play"></i> <?= h($today_workout['cta'] ?? 'Start Workout') ?>
                    </a>
                </div>
                <?php else: ?>
                <div class="card" style="height:100%;">
                    <div class="card-head">
                        <div class="card-head-title"><i class="fas fa-calendar-day"></i> Today's Workout</div>
                    </div>
                    <div class="card-body">
                        <div class="empty-state">
                            <i class="fas fa-moon"></i>
                            <p>Rest day — no workout scheduled.</p>
                            <a href="#" class="btn-empty" onclick="loadContent('workout.php','My Workout');return false;">
                                View Workout Plan
                            </a>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Upcoming Sessions -->
                <div class="card" style="height:100%;">
                    <div class="card-head">
                        <div class="card-head-title"><i class="fas fa-calendar-check"></i> Upcoming Sessions</div>
                        <a href="#" class="card-head-link" onclick="loadContent('my_schedule.php','My Schedule');return false;">
                            View all <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                    <?php if (count($upcoming_sessions) > 0): ?>
                    <div class="card-body flush">
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr><th>Date</th><th>Time</th><th>Trainer</th><th>Status</th></tr>
                                </thead>
                                <tbody>
                                <?php foreach ($upcoming_sessions as $s): ?>
                                <tr>
                                    <td class="fw-name date-cell"><?= h($s['date_fmt']) ?></td>
                                    <td class="date-cell"><?= h($s['time_fmt']) ?></td>
                                    <td><?= h($s['trainer_name'] ?? '—') ?></td>
                                    <td><?php if (in_array((int)$s['session_id'], $session_alert_sids, true)): ?>
                                        <span class="badge badge-warning" title="Your trainer will pick a new time"><i class="fas fa-triangle-exclamation"></i> Needs new time</span>
                                    <?php else: ?><?= statusBadge($s['status']) ?><?php endif; ?></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="card-body">
                        <div class="empty-state">
                            <i class="fas fa-calendar-times"></i>
                            <p>No upcoming sessions scheduled.</p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Trainer + Payments -->
            <div class="two-col-5-7 mb-16">

                <!-- Trainer -->
                <div class="card">
                    <div class="card-head">
                        <div class="card-head-title"><i class="fas fa-user-tie"></i> My Trainer</div>
                    </div>
                    <div class="card-body">
                        <?php if ($trainer): ?>
                        <div class="trainer-row">
                            <div class="trainer-avatar">
                                <?= h(strtoupper(substr($trainer['first_name'],0,1).substr($trainer['last_name'],0,1))) ?>
                            </div>
                            <div>
                                <div class="trainer-name"><?= h($trainer['first_name'].' '.$trainer['last_name']) ?></div>
                                <div class="trainer-spec"><?= h($trainer['specialization'] ?? 'Personal Trainer') ?></div>
                                <?php if ($active_program): ?>
                                <div style="margin-top:6px;">
                                    <span class="chip info"><i class="fas fa-clipboard-list" style="font-size:9px;"></i><?= h($active_program['program_name']) ?></span>
                                </div>
                                <?php endif; ?>
                                <div class="trainer-links">
                                    <?php if (!empty($trainer['email'])): ?>
                                    <a href="mailto:<?= h($trainer['email']) ?>" class="trainer-link">
                                        <i class="fas fa-envelope"></i> Email
                                    </a>
                                    <?php endif; ?>
                                    <?php if (!empty($trainer['contact_number'])): ?>
                                    <a href="tel:<?= h($trainer['contact_number']) ?>" class="trainer-link">
                                        <i class="fas fa-phone"></i> Call
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-user-slash"></i>
                            <p>No trainer assigned yet.</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Recent Payments -->
                <div class="card">
                    <div class="card-head">
                        <div class="card-head-title"><i class="fas fa-receipt"></i> Recent Payments</div>
                        <a href="#" class="card-head-link" onclick="loadContent('payments.php','My Payments');return false;">
                            View all <i class="fas fa-arrow-right"></i>
                        </a>
                    </div>
                    <?php if (count($recent_payments) > 0): ?>
                    <div class="card-body flush">
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr><th>Date</th><th>Plan</th><th>Amount</th><th>Status</th></tr>
                                </thead>
                                <tbody>
                                <?php foreach ($recent_payments as $p):
                                    // Same labels as My Payments; a row opens its receipt there.
                                    [$sc, $sl] = match($p['payment_status']) {
                                        'Completed' => ['success', 'Paid'], 'Pending' => ['warning', 'Under review'],
                                        'Failed' => ['danger', 'Rejected'], default => ['secondary', $p['payment_status']]};
                                    $go = "loadContent('payments.php?receipt=" . (int)$p['payment_id'] . "','My Payments')";
                                ?>
                                <tr class="is-link" tabindex="0" onclick="<?= h($go) ?>" onkeydown="if (event.key === 'Enter') { <?= h($go) ?>; }">
                                    <td class="date-cell"><?= date('M d, Y', strtotime($p['payment_date'])) ?></td>
                                    <td><?= h($p['plan_name'] ?? 'N/A') ?></td>
                                    <td class="amount">₱<?= number_format($p['amount'],2) ?></td>
                                    <td><span class="badge badge-<?= $sc ?>"><?= h($sl) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="card-body">
                        <div class="empty-state">
                            <i class="fas fa-credit-card"></i>
                            <p>No payment records yet.</p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Active Program -->
            <?php if ($active_program): ?>
            <div class="card mb-16">
                <div class="card-head">
                    <div class="card-head-title"><i class="fas fa-clipboard-list"></i> Active Program</div>
                    <a href="#" class="card-head-link" onclick="loadContent('workout.php','My Workout');return false;">
                        Open <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
                <div class="card-body">
                    <div class="program-row">
                        <div>
                            <div class="program-name"><?= h($active_program['program_name']) ?></div>
                            <div class="program-meta">
                                <span class="program-meta-item">
                                    <i class="fas fa-signal"></i> <?= h(ucfirst($active_program['difficulty_level'] ?? 'N/A')) ?>
                                </span>
                                <span class="program-meta-item">
                                    <i class="fas fa-calendar-week"></i> <?= (int)($active_program['total_days'] ?? 0) ?>-day plan
                                </span>
                                <span class="program-meta-item">
                                    <i class="fas fa-user-tie"></i> <?= h($active_program['trainer_name'] ?? 'N/A') ?>
                                </span>
                                <?php if (!empty($active_program['program_type'])): ?>
                                <span class="program-meta-item">
                                    <i class="fas fa-tag"></i> <?= h($active_program['program_type']) ?>
                                </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <a href="#" class="btn-start" onclick="loadContent('workout.php','My Workout');return false;">
                            <i class="fas fa-play"></i> Open Program
                        </a>
                    </div>
                </div>
            </div>
            <?php endif; ?>

        </div><!-- /#dashboard-default -->
    </main>
</div>
</div><!-- /.app-shell -->

<script>
/* ── Sidebar ── */
function openSidebar() {
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('sbOverlay').classList.add('visible');
    document.body.style.overflow = 'hidden';
}
function closeSidebar() {
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sbOverlay').classList.remove('visible');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') { closeSidebar(); closeNotifDropdown(); }
});

/* ── Dark Mode ── */
/* Handled by assets/js/jc-ui.js (one "jcf-theme" key, #themeToggle). */

/* ── Logout ── */
function confirmLogout() {
    Swal.fire({
        title: 'Logging out?',
        text: 'Are you sure you want to sign out?',
        icon: 'question',
        iconHtml: window.JC_CONFIRM_ICON,
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, logout',
        cancelButtonText: 'Stay',
        background: 'var(--surface)',
        color: 'var(--text)'
    }).then(r => { if (r.isConfirmed) window.location.href = '../logout.php'; });
}

/* ── Membership access (rules: membership_gate.php) ──
   Locked: modal can't be dismissed and gated pages open it instead of
   loading (the pages also refuse server-side). Expiring/grace: the modal
   opens by itself once per reminder step (autoKey; jcNoticeStep), so a few
   times in the last week and daily in the grace period. Any other time it's
   opened by hand: the greeting chip, the strip or the banner. */
window.JC_ACCESS = <?= json_encode([
    'state'    => $acc_state,
    'unlocked' => JC_UNLOCKED_PAGES,
    'autoKey'  => !empty($acc_modal['auto']) ? $member_id . ':' . $rn_end . ':' . jcNoticeStep($access) : null,
]) ?>;
(function () {
    const A = window.JC_ACCESS;
    const modal = document.getElementById('accessModal');
    let lastFocus = null;

    window.jcPageLocked = page => A.state === 'locked' && page !== 'dashboard' && !A.unlocked.includes(page);

    window.jcShowAccessModal = function () {
        if (!modal || !modal.hidden) return;
        window.gsCloseCard?.(false); // the weekly check-in card steps aside (gym_sentiment_widget.php)
        lastFocus = document.activeElement;
        modal.hidden = false;
        document.body.classList.add('acc-open');
        requestAnimationFrame(() => {
            modal.classList.add('open');
            modal.querySelectorAll('.acc-ring .bar').forEach(b => b.style.strokeDashoffset = b.dataset.offset);
        });
        // Focus the dialog itself (screen readers announce title + text);
        // Tab then moves into its buttons.
        modal.querySelector('.acc-card')?.focus({ preventScroll: true });
    };
    function hideModal() {
        if (!modal || modal.hidden) return;
        modal.classList.remove('open');
        document.body.classList.remove('acc-open');
        setTimeout(() => { modal.hidden = true; }, 220);
        lastFocus?.focus?.({ preventScroll: true });
    }
    window.jcCloseAccessModal = () => { if (A.state !== 'locked') hideModal(); };
    // Modal buttons that open a page — always an unlocked one (payments etc.)
    window.jcAccessGo = (url, title) => { hideModal(); loadContent(url, title); };

    if (modal) {
        modal.addEventListener('click', e => { if (e.target === modal) jcCloseAccessModal(); });
        document.addEventListener('keydown', e => {
            if (modal.hidden) return;
            if (e.key === 'Escape') { e.stopPropagation(); jcCloseAccessModal(); }
            if (e.key === 'Tab') { // keep focus inside the dialog
                const f = [...modal.querySelectorAll('button, a[href]')];
                if (!f.length) return;
                const first = f[0], last = f[f.length - 1], at = document.activeElement;
                if (e.shiftKey && (at === first || at.classList.contains('acc-card'))) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && at === last) { e.preventDefault(); first.focus(); }
            }
        }, true);
    }

    if (A.state === 'locked') {
        document.querySelectorAll('.sb-link[data-page]').forEach(l => {
            if (!jcPageLocked(l.dataset.page)) return;
            l.classList.add('is-locked');
            l.insertAdjacentHTML('beforeend', '<i class="fas fa-lock sb-lock" aria-hidden="true"></i>');
            l.setAttribute('aria-label', l.textContent.trim() + ' (locked)');
        });
        const page = new URLSearchParams(location.search).get('page');
        if (!page || page === 'dashboard' || jcPageLocked(page)) jcShowAccessModal();
    } else if (A.autoKey && new URLSearchParams(location.search).get('page') !== 'payments') {
        // (landing on My Payments, e.g. from a reminder email, means they're already renewing)
        let seen = null;
        try { seen = localStorage.getItem('jcf_access_modal_seen'); localStorage.setItem('jcf_access_modal_seen', A.autoKey); } catch (e) {}
        if (seen !== A.autoKey) jcShowAccessModal();
    }
})();

/* ── SPA Loader ── */
const PAGE_TITLES = {
    'profile':'My Profile','account':'Account Details','workout':'My Workout','my_schedule':'My Schedule',
    'attendance':'Attendance','payments':'My Payments',
    'workout_summary':'My Progress','notifications':'Notifications'<?= $is_premium ? ",'messages':'Messages'" : '' ?>
};
// Pages whose URL isn't simply "<page>.php"
const PAGE_URLS = { 'account':'profile.php?section=account' };
function pageUrl(page) { return PAGE_URLS[page] || page + '.php'; }
function pageFromUrl(url) {
    for (const p in PAGE_URLS) { if (PAGE_URLS[p] === url) return p; }
    return url.replace('.php','').split('?')[0];
}

/* ── Sidebar collapsible groups ── */
function toggleSbGroup(group, force) {
    const open = force !== undefined ? force : !group.classList.contains('open');
    group.classList.toggle('open', open);
    group.querySelector('.sb-group-toggle')?.setAttribute('aria-expanded', open ? 'true' : 'false');
}
function syncSbGroups() {
    document.querySelectorAll('.sb-group').forEach(g => {
        const hasActive = !!g.querySelector('.sb-sublink.active');
        g.classList.toggle('has-active', hasActive);
        if (hasActive) toggleSbGroup(g, true);
    });
}

// A page may park a helper node on <body> (a tooltip, a backdrop). Its styles
// leave with the page, so a forgotten node turns into stray text at the bottom
// of every later page. Pages tag such nodes data-spa-temp; they are dropped
// here on every page change, together with a leftover scroll lock.
function jcSpaCleanup() {
    document.querySelectorAll('body > [data-spa-temp]').forEach(n => n.remove());
    document.body.classList.remove('ws-open', 'wk-sheet-open');
    window.jcPopGuard = null;
    if (!document.getElementById('sidebar')?.classList.contains('open')) document.body.style.overflow = '';
}
// Pages can set window.jcPopGuard to handle Back themselves (the workout
// session asks before leaving); returning true keeps the shell from navigating.
window.JC_SPA_POPGUARD = true;

function showDashboard() {
    const dd  = document.getElementById('dashboard-default');
    const dyn = document.getElementById('dynamic-content');
    const ht  = document.getElementById('headerTitle');
    if (dyn) dyn.remove();
    jcSpaCleanup();
    if (dd)  dd.style.display = '';
    if (ht)  ht.textContent = 'Member Dashboard';
    document.body.classList.add('dash-home');
    document.querySelectorAll('.sb-link').forEach(l => {
        l.classList.remove('active');
        if (l.dataset.page === 'dashboard') l.classList.add('active');
    });
    syncSbGroups();
    document.getElementById('content-area').scrollTop = 0;
    history.pushState({ page:'dashboard' }, '', window.location.pathname);
    if (JC_ACCESS.state === 'locked') jcShowAccessModal();
}

function loadContent(url, pageTitle) {
    if (jcPageLocked(pageFromUrl(url))) { closeSidebar(); jcShowAccessModal(); return; }
    const contentArea = document.getElementById('content-area');
    const defaultView = document.getElementById('dashboard-default');
    const loader      = document.getElementById('contentLoader');
    const headerTitle = document.getElementById('headerTitle');
    const topLoader   = document.getElementById('page-loader');

    if (pageTitle) headerTitle.textContent = pageTitle;
    topLoader.className = 'loading';
    loader.classList.add('visible');
    if (defaultView) defaultView.style.display = 'none';
    document.body.classList.remove('dash-home');

    const prev = document.getElementById('dynamic-content');
    if (prev) prev.remove();
    jcSpaCleanup();

    const page = pageFromUrl(url);
    document.querySelectorAll('.sb-link').forEach(l => {
        l.classList.remove('active');
        if (l.dataset.page === page) l.classList.add('active');
    });
    syncSbGroups();

    history.pushState({ page, url }, '', '?page=' + page);

    fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(r => {
            // Fragments never redirect an AJAX request themselves, so any
            // redirect means the response isn't this fragment. Bounces to
            // login are already caught by session_guard.php; this covers the
            // rest, so a foreign page never gets injected into the shell.
            if (r.redirected) { window.location.replace(r.url); return null; }
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.text();
        })
        .then(html => {
            if (html === null) return;
            loader.classList.remove('visible');
            topLoader.className = 'done';
            setTimeout(() => { topLoader.className = ''; }, 400);
            const wrapper = document.createElement('div');
            wrapper.id = 'dynamic-content';
            wrapper.style.animation = 'fadeUp .3s ease both';
            wrapper.addEventListener('animationend', () => { wrapper.style.animation = ''; }, { once: true });
            wrapper.innerHTML = html;
            contentArea.appendChild(wrapper);
            wrapper.querySelectorAll('script').forEach(old => {
                const s = document.createElement('script');
                if (old.src) { s.src = old.src; s.async = false; }
                else { s.textContent = old.textContent; }
                document.head.appendChild(s);
                setTimeout(() => s.remove(), 0);
            });
            contentArea.scrollTop = 0;
            closeSidebar();
        })
        .catch(err => {
            loader.classList.remove('visible');
            topLoader.className = 'done';
            setTimeout(() => { topLoader.className = ''; }, 400);
            const wrapper = document.createElement('div');
            wrapper.id = 'dynamic-content';
            wrapper.innerHTML = `<div style="text-align:center;padding:64px 20px;color:var(--text-muted);">
                <i class="fas fa-exclamation-circle" style="font-size:32px;color:var(--red);display:block;margin-bottom:12px;opacity:.7;"></i>
                <p style="font-size:14px;font-weight:600;margin-bottom:4px;">Failed to load content</p>
                <small style="font-size:12px;">${err.message}</small><br>
                <button onclick="location.reload()" style="margin-top:14px;background:var(--red);color:#fff;border:none;padding:8px 18px;border-radius:20px;cursor:pointer;font-size:13px;font-weight:600;">Refresh</button>
            </div>`;
            contentArea.appendChild(wrapper);
        });
}

window.addEventListener('popstate', function(e) {
    if (typeof window.jcPopGuard === 'function' && window.jcPopGuard(e)) return;
    const page = e.state?.page;
    if (!page || page === 'dashboard') {
        showDashboard();
    } else {
        loadContent(pageUrl(page), PAGE_TITLES[page] || page);
    }
});

(function() {
    const params = new URLSearchParams(window.location.search);
    const page = params.get('page');
    if (page && page !== 'dashboard' && PAGE_TITLES[page]) {
        let url = pageUrl(page);
        if (page === 'payments') {
            // My Payments deep links (payments.php redirects here with them)
            const keep = new URLSearchParams();
            ['renew', 'plans', 'plan', 'months', 'upgrade', 'pt', 'retry', 'receipt'].forEach(k => { if (params.has(k)) keep.set(k, params.get(k)); });
            if (keep.toString()) url += '?' + keep;
        }
        loadContent(url, PAGE_TITLES[page]);
    }
})();

/* ── Profile Update ── */
window.updateSidebarProfile = function(data) {
    if (data.photo_url) {
        const sidebarImg = document.getElementById('sidebarProfileImg');
        const avatarDiv  = document.getElementById('sidebarProfileAvatar');
        if (sidebarImg) {
            sidebarImg.src = data.photo_url;
        } else {
            const newImg = document.createElement('img');
            newImg.id = 'sidebarProfileImg'; newImg.src = data.photo_url; newImg.alt = 'Profile';
            newImg.style.cssText = 'width:100%;height:100%;object-fit:cover;';
            if (avatarDiv) {
                const initials = avatarDiv.querySelector('span');
                if (initials) initials.style.display = 'none';
                avatarDiv.appendChild(newImg);
            }
        }
    } else if (data.initials) {
        const avatarDiv = document.getElementById('sidebarProfileAvatar');
        const existingImg = avatarDiv?.querySelector('img');
        if (existingImg) existingImg.remove();
        let initialsSpan = avatarDiv?.querySelector('span');
        if (!initialsSpan) {
            initialsSpan = document.createElement('span');
            initialsSpan.id = 'sidebarProfileInitials';
            avatarDiv?.appendChild(initialsSpan);
        }
        initialsSpan.textContent = data.initials;
        initialsSpan.style.display = '';
    }
    if (data.name) {
        const nameEl = document.getElementById('sidebarProfileName');
        if (nameEl) nameEl.textContent = data.name;
    }
    if (data.plan_name) {
        const planEl = document.getElementById('sidebarProfilePlan');
        if (planEl) {
            planEl.innerHTML = `<i class="fas ${data.plan_badge_class === 'danger' ? 'fa-dumbbell' : 'fa-id-card'}"></i> ${data.plan_name}`;
            planEl.className = `sb-plan-pill ${data.plan_badge_class || 'success'}`;
        }
    }
};

/* ── Notification Bell ── */
(function() {
    var unreadCount = parseInt(document.getElementById('notifBadge')?.textContent) || 0;

    window.toggleNotifDropdown = function(e) {
        e.stopPropagation();
        document.getElementById('notifDropdown').classList.toggle('open');
    };
    window.closeNotifDropdown = function() {
        document.getElementById('notifDropdown')?.classList.remove('open');
    };
    document.addEventListener('click', function(e) {
        if (!document.getElementById('notifBellWrap')?.contains(e.target)) closeNotifDropdown();
    });

    function syncBadge() {
        const badge   = document.getElementById('notifBadge');
        const label   = document.getElementById('notifCountLabel');
        const markBtn = document.getElementById('markAllReadBtn');
        const sbBadge = document.getElementById('sbNotifBadge');
        if (unreadCount <= 0) {
            if (badge)   badge.style.display   = 'none';
            if (label)   label.style.display   = 'none';
            if (markBtn) markBtn.style.display  = 'none';
            if (sbBadge) sbBadge.style.display  = 'none';
        } else {
            const txt = unreadCount > 9 ? '9+' : unreadCount;
            if (badge)   { badge.textContent = txt; badge.style.display = ''; }
            if (label)   { label.textContent = unreadCount + ' new'; label.style.display = ''; }
            if (markBtn) markBtn.style.display = '';
            if (sbBadge) { sbBadge.textContent = txt; sbBadge.style.display = ''; }
        }
    }

    window.handleNotifClick = function(id, el) {
        if (el.dataset.unread === '1') {
            el.dataset.unread = '0';
            el.classList.remove('unread');
            el.classList.add('reading-out');
            const dot = el.querySelector('.notif-dd-dot');
            if (dot) dot.remove();
            unreadCount = Math.max(0, unreadCount - 1);
            syncBadge();
            fetch('notifications.php?action=mark_read&id=' + id, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).catch(() => {});
        }
        const isChat = el.dataset.refType === 'chat_message' && <?= $is_premium ? 'true' : 'false' ?>;
        // the gym answered a weekly check-in: open that conversation (gym_feedback_widget.php)
        const feedbackId = el.dataset.refType === 'gym_feedback' ? parseInt(el.dataset.refId, 10) : 0;
        setTimeout(() => {
            if (feedbackId && typeof window.jcFeedbackThread === 'function') window.jcFeedbackThread(feedbackId);
            else if (isChat) loadContent('messages.php','Messages');
            else if (el.dataset.refType === 'renewal_reminder') loadContent('payments.php','My Payments');
            else loadContent('notifications.php','Notifications');
            closeNotifDropdown();
        }, 150);
    };

    window.markAllRead = function(e) {
        e.stopPropagation();
        document.querySelectorAll('#notifDdList .notif-dd-item').forEach(item => {
            item.dataset.unread = '0';
            item.classList.remove('unread');
            item.classList.add('reading-out');
            const dot = item.querySelector('.notif-dd-dot');
            if (dot) dot.remove();
        });
        unreadCount = 0;
        syncBadge();
        fetch('notifications.php?action=mark_all_read', { headers: {'X-Requested-With':'XMLHttpRequest'} }).catch(() => {});
    };

    window.toggleShowMore = function(btn) {
        const hidden = [...document.querySelectorAll('#notifDdList .notif-dd-item.notif-hidden')];
        if (hidden.length > 0) {
            hidden.forEach(i => i.classList.remove('notif-hidden'));
            btn.innerHTML = '<i class="fas fa-chevron-up"></i> Show less';
        } else {
            const all = [...document.querySelectorAll('#notifDdList .notif-dd-item')];
            all.slice(5).forEach(i => i.classList.add('notif-hidden'));
            btn.innerHTML = '<i class="fas fa-chevron-down"></i> Show ' + (all.length-5) + ' more';
        }
    };

    window.refreshNotifBadge = function() {
        fetch('notifications.php?action=get_count', { headers: {'X-Requested-With':'XMLHttpRequest'} })
            .then(r => r.json())
            .then(data => {
                if (!data.success) return;
                const server = parseInt(data.count) || 0;
                if (server > unreadCount) {
                    unreadCount = server;
                    syncBadge();
                    const btn = document.getElementById('notifBellBtn');
                    if (btn) { btn.style.color = '#dc3545'; setTimeout(() => { btn.style.color = ''; }, 2500); }
                }
            }).catch(() => {});
    };

    // Called by notifications.php after it reads/deletes rows, so the bell,
    // its dropdown and the sidebar badge don't wait for a reload to catch up.
    window.syncNotifState = function(count, readIds, deletedIds) {
        unreadCount = Math.max(0, parseInt(count) || 0);
        (readIds || []).forEach(id => {
            const el = document.querySelector('#notifDdList .notif-dd-item[data-id="' + id + '"]');
            if (!el) return;
            el.dataset.unread = '0';
            el.classList.remove('unread');
            el.querySelector('.notif-dd-dot')?.remove();
        });
        (deletedIds || []).forEach(id => {
            document.querySelector('#notifDdList .notif-dd-item[data-id="' + id + '"]')?.remove();
        });
        const list = document.getElementById('notifDdList');
        if (list && !list.querySelector('.notif-dd-item')) {
            list.innerHTML = '<div class="notif-dd-empty"><i class="fas fa-bell-slash"></i>You\'re all caught up!</div>';
        }
        syncBadge();
    };

    setInterval(window.refreshNotifBadge, 60000);
}());
// Note: the sidebar's #sbMsgBadge is kept in sync by chat_widget.php's own
// poll loop (included later in this file) — no separate poller needed here.

/* ── Renewal banner: dismissed = hidden for this tab session; a new state
   (e.g. expiring → grace) brings it back. The countdown modal is the loud
   reminder, so the strip doesn't need to nag. ── */
(function () {
    const KEY = 'jcf_renewal_banner_hidden';
    const b = document.getElementById('renewalBanner');
    const stamp = JC_ACCESS.state + ':' + (b ? b.className : '');
    try { if (b && sessionStorage.getItem(KEY) === stamp) b.remove(); } catch (e) {}
    window.hideBanner = function () {
        document.getElementById('renewalBanner')?.remove();
        try { sessionStorage.setItem(KEY, stamp); } catch (e) {}
    };
})();
</script>
<?php
// ── RS-1 / RS-3: member engagement widgets ─────────────────────────
// Both are fully self-contained and render NOTHING until their own JS
// confirms (server-side) that there is something to show:
//   rating_popup_widget.php — popup listing unrated Completed trainer
//     sessions (premium members only; deep-links into my_schedule's modal)
//   gym_sentiment_widget.php — weekly gym check-in: a slide-in card on the
//     home view, a chip in the top bar and the submit modal (all members,
//     one per calendar week, open from mid-week)
// None of them apply to a locked member (their endpoints refuse anyway).
if (!$acc_locked) {
    include __DIR__ . '/rating_popup_widget.php';
    include __DIR__ . '/gym_sentiment_widget.php';
    // gym_feedback_widget.php — the gym's replies to a weekly check-in: a sheet opened from
    // Notifications ("View reply"), the bell, or an email link (?feedback=ID). Hidden until then.
    include __DIR__ . '/gym_feedback_widget.php';
    // chat_widget.php — floating Messenger-style bubble for chatting with the
    // assigned trainer; Premium only, and renders nothing if no trainer is
    // assigned yet. Also owns the sidebar's #sbMsgBadge polling (see removed
    // inline poller above).
    if ($is_premium) include __DIR__ . '/chat_widget.php';
}
?>
</body>
</html>