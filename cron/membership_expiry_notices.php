<?php
// ============================================================
// JC Fitness — Membership Expiry Notice Runner
// Place in: C:\xampp\htdocs\JC\cron\membership_expiry_notices.php
//
// Emails (and, on the key days, texts) members through the end of their
// membership. The schedule is jcNoticeStep() in member/membership_gate.php,
// the same steps the dashboard's countdown modal follows:
//
//   warn_7   7 to 4 days left   "ends in N days"            Email + SMS
//   warn_3   3 or 2 days left   "N days left"               Email
//   warn_1   ends tomorrow      "ends tomorrow"             Email + SMS
//            (goes out on the last paid day if that run was missed)
//   grace_N  every grace day    "N days before your account is locked"
//                                                           Email; SMS on the first and last day
//   locked   grace period over  "your account is locked"    Email + SMS
//
// Each step goes out once per membership term (membership_notice_log), so a
// repeated run never doubles up, and a send that failed is retried by the
// next run while the step still applies. That's why the scheduled task can
// run several times a day (setup_scheduled_task.ps1): a run that finds MySQL
// not started yet sends nothing, and a later one catches up. Members whose
// renewal payment is waiting for approval are skipped: they have already paid.
//
// Before any of that it flips newly-lapsed memberships to 'Expired'
// (auto_expire_memberships(); nothing else calls that procedure).
//
// Two ways to run:
//   1. CLI / Task Scheduler:
//      C:\xampp\php\php.exe C:\xampp\htdocs\JC\cron\membership_expiry_notices.php
//   2. Browser, logged in as project_manager:
//      http://localhost/JC/cron/membership_expiry_notices.php
//
// CLI flags, for testing (the scheduled run uses none):
//   --dry-run            list what would go out; sends nothing, writes nothing
//   --today=YYYY-MM-DD   pretend it's that day (always a dry run)
//   --member=ID          only this member
//   --preview-dir=PATH   dry runs: also save each email there as an .html file
// ============================================================

$is_cli = (php_sapi_name() === 'cli');

if ($is_cli) {
    require_once __DIR__ . '/../includes/config.php';
    require_once __DIR__ . '/../includes/functions.php';
} else {
    require_once '../includes/session.php';
    require_once '../includes/auth.php';
    require_once '../includes/functions.php';
    if (isset($auth) && is_object($auth) && method_exists($auth, 'requireRole')) {
        $auth->requireRole(['project_manager']);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Auth not initialized']);
        exit;
    }
    header('Content-Type: application/json');
}
// The windows (membership_gate.php) and the plan + amount a renewal costs,
// so the email quotes what the dashboard and the payment sheet do.
require_once __DIR__ . '/../member/renewal_helpers.php';

$opt     = $is_cli ? getopt('', ['dry-run', 'today:', 'member:', 'preview-dir:']) : [];
$today   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($opt['today'] ?? '')) ? $opt['today'] : null;
$dry     = isset($opt['dry-run']) || $today !== null;
$today   = $today ?: date('Y-m-d');
$only    = (int)($opt['member'] ?? 0);
$preview = $dry && !empty($opt['preview-dir']) && is_dir($opt['preview-dir']) ? rtrim($opt['preview-dir'], '/\\') : null;

$db  = Database::getInstance();
$pdo = $db->getConnection();

// Whether membership_notice_log exists, creating it from the migration file
// if not (never on a dry run: then a missing table just means nothing was sent).
function expiryNoticeLogReady(PDO $pdo, bool $create): bool {
    $exists = $pdo->query("SELECT 1 FROM information_schema.TABLES
                           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membership_notice_log'")->fetchColumn();
    if ($exists || !$create) return (bool)$exists;
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/2026_10_membership_notice_log.sql'));
    return true;
}

function logSent(PDO $pdo, int $userId, int $memberId, string $refType, string $subject, string $message, string $type = 'Email'): void {
    $stmt = $pdo->prepare("INSERT INTO notifications
        (user_id, notification_type, subject, message, status, sent_at, reference_type, reference_id, created_at)
        VALUES (:uid, :type, :subject, :message, 'Sent', NOW(), :rt, :mid, NOW())");
    $stmt->execute([
        ':uid' => $userId, ':type' => $type, ':subject' => $subject, ':message' => $message,
        ':rt' => $refType, ':mid' => $memberId,
    ]);
}

// Subject, email copy and SMS text for one step. `summary` is the plain-text
// line kept in the member's notification history.
function expiryNoticeCopy(array $access, array $member, ?array $option): array {
    $grace  = JC_GRACE_DAYS;
    // Mid-contract, what ends is the month paid so far, not the contract (includes/plan_pricing.php)
    $ctr    = function_exists('jcContractLock') ? jcContractLock($member) : null;
    $plan   = $member['plan_name'] ? ($ctr ? 'current paid month (' . $member['plan_name'] . ')' : $member['plan_name'] . ' plan') : 'membership';
    $end    = strtotime($access['end_date']);
    $endL   = date('F j, Y', $end);
    $endS   = date('M j', $end);
    $locksL = date('l, F j', strtotime($access['locks_on']));
    $renew  = $option
        ? $option['name'] . ' · ₱' . number_format($option['amount']) . ' (' . $option['term'] . ')'
        : 'Choose a plan in My Payments';
    $rows   = $member['plan_name'] ? ['Plan' => $member['plan_name']] : [];

    if ($access['state'] === 'expiring') {
        $d    = (int)$access['days_left'];
        $base = [
            'badge' => ['⏰ RENEWAL REMINDER', 'amber'],
            'count' => [$d, $d === 1 ? 'day left' : 'days left'],
            'rows'  => $rows + ['Last day' => $endL, 'Renew with' => $renew],
            'note'  => "If it isn't renewed by then, your account stays open for {$grace} more days and is then locked until you renew.",
        ];
        if ($d >= 4) return [
            'subject'  => "Your JC Fitness membership ends in {$d} days",
            'headline' => "Your membership ends in {$d} days",
            'intro'    => "your {$plan} ends on {$endL}. Renew now and your new term starts right after it, so you won't lose a day.",
            'summary'  => "Your {$plan} ends on {$endL} ({$d} days left). Renew online in My Payments to keep training without a break.",
            'sms'      => "JC Fitness: Your membership ends on {$endS} ({$d} days left). Renew online in My Payments to keep training.",
        ] + $base;
        if ($d >= 2) return [
            'subject'  => "{$d} days left on your JC Fitness membership",
            'headline' => "{$d} days left on your membership",
            'intro'    => "your {$plan} ends on {$endL}. Renewing online takes about a minute, with GCash or a bank transfer.",
            'summary'  => "Your {$plan} ends on {$endL} ({$d} days left). Renew online in My Payments.",
            'sms'      => "JC Fitness: {$d} days left on your membership (ends {$endS}). Renew online in My Payments.",
        ] + $base;
        $when = $d === 1 ? 'tomorrow' : 'today';
        return [
            'subject'  => "Your JC Fitness membership ends {$when}",
            'headline' => "Your membership ends {$when}",
            'intro'    => ($d === 1 ? "tomorrow ({$endL})" : "today ({$endL})") . " is the last day of your {$plan}. Renew now to keep training without a break.",
            'summary'  => "Your {$plan} ends {$when} ({$endL}). Renew online in My Payments to keep training without a break.",
            'sms'      => 'JC Fitness: Your membership ends ' . strtoupper($when) . " ({$endS}). Renew online now to avoid interruption.",
            'badge'    => ['⏰ ENDS ' . strtoupper($when), 'red'],
            'count'    => $d === 1 ? [1, 'day left'] : ['Today', 'last day'],
        ] + $base;
    }

    if ($access['state'] === 'grace') {
        $g    = (int)$access['grace_left'];
        $left = $g . ' ' . ($g === 1 ? 'day' : 'days');
        $base = [
            'badge' => ['⏳ GRACE PERIOD', 'red'],
            'count' => [$g, ($g === 1 ? 'day' : 'days') . ' before your account is locked'],
            'bar'   => [$g, $grace],
            'rows'  => $rows + ['Ended on' => $endL, 'Account locks on' => $locksL, 'Renew with' => $renew],
            'note'  => 'Once it is locked you can still log in to renew, but your workouts, schedule and progress stay closed until you do.',
        ];
        if ($g === $grace) return [
            'subject'  => "Your JC Fitness membership has ended: {$left} to renew",
            'headline' => 'Your membership has ended',
            'intro'    => "your {$plan} ended on {$endL}. We're keeping your account open for {$left} so you can renew without losing access.",
            'summary'  => "Your {$plan} ended on {$endL}. You have {$left} to renew before your account is locked on {$locksL}.",
            'sms'      => "JC Fitness: Your membership ended on {$endS}. You have {$left} to renew online before your account is locked.",
        ] + $base;
        if ($g > 1) return [
            'subject'  => "{$left} left before your JC Fitness account is locked",
            'headline' => "{$left} left to renew",
            'intro'    => "your {$plan} ended on {$endL} and your grace period is running out. Renew before {$locksL} to keep your account open.",
            'summary'  => "Your {$plan} ended on {$endL}. {$left} left to renew before your account is locked on {$locksL}.",
            'sms'      => "JC Fitness: {$left} left to renew before your account is locked on {$locksL}.",
        ] + $base;
        return [
            'subject'  => 'Last day: your JC Fitness account locks tomorrow',
            'headline' => 'Last day of your grace period',
            'intro'    => "your {$plan} ended on {$endL} and today is the last day of your grace period. Renew now, or your account is locked tomorrow.",
            'summary'  => "Today is the last day of your grace period. Renew now, or your account is locked tomorrow ({$locksL}).",
            'sms'      => 'JC Fitness: Last day of your grace period. Renew online today or your account is locked tomorrow.',
        ] + $base;
    }

    return [
        'subject'  => 'Your JC Fitness account is locked',
        'headline' => 'Your account is locked',
        'intro'    => "your {$plan} ended on {$endL} and the {$grace}-day grace period is over. Renew any time to unlock your workouts, schedule and progress.",
        'summary'  => "Your {$plan} ended on {$endL} and the {$grace}-day grace period is over. Renew any time to unlock your account.",
        'sms'      => 'JC Fitness: Your account is now locked. Renew online any time to unlock your workouts and schedule.',
        'badge'    => ['🔒 ACCOUNT LOCKED', 'red'],
        'count'    => null,
        'rows'     => $rows + ['Ended on' => $endL, 'Locked since' => $locksL, 'Renew with' => $renew],
        'note'     => 'You can still log in to renew, and to see your payments, notifications and profile.',
    ];
}

if (!$dry) {
    // The notices below go by the dates, so they don't depend on this; it
    // keeps the status staff see (and the trainer reassignment flag) current.
    $pdo->exec("CALL auto_expire_memberships()");
}
$has_log = expiryNoticeLogReady($pdo, !$dry);

$sms_steps = ['warn_7', 'warn_1', 'grace_' . JC_GRACE_DAYS, 'grace_1', 'locked'];
$ref_types = ['warn_7' => 'expiry_warning', 'warn_3' => 'expiry_warning', 'warn_1' => 'expiry_urgent']; // the rest: 'expiry'

// Everyone whose end date is inside the reminder window, from the first
// warning to the last day the "locked" notice can still go out.
$rows = $db->query("
    SELECT m.*,   -- the contract columns: a running monthly contract decides what renewing costs
           u.user_id, u.email, u.first_name, u.contact_number,
           mp.plan_name, mp.features AS plan_features, mp.duration_months AS plan_months
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE m.membership_status IN ('Active', 'Expired')
      AND m.membership_end_date BETWEEN DATE_SUB(:from, INTERVAL " . (JC_GRACE_DAYS + 3) . " DAY)
                                    AND DATE_ADD(:to, INTERVAL " . JC_WARN_DAYS . " DAY)"
      . ($only ? ' AND m.member_id = ' . $only : '') . "
    ORDER BY m.membership_end_date, m.member_id
")->bind(':from', $today)->bind(':to', $today)->resultSet();

$sent = $skipped = $smsSent = $paid = $done = 0;

foreach ($rows as $r) {
    $mid    = (int)$r['member_id'];
    $access = jcMemberAccess($r, $today);
    $raw    = jcNoticeStep($access);
    if (!$raw) continue;
    // The last paid day has no email of its own: it only catches up a
    // "tomorrow" notice that never went out.
    $step = $raw === 'warn_0' ? 'warn_1' : $raw;
    $term = date('Y-m-d', strtotime($r['membership_end_date']));

    if ($has_log) {
        $stmt = $pdo->prepare("SELECT 1 FROM membership_notice_log WHERE member_id = :mid AND term_end = :term AND step = :step");
        $stmt->execute([':mid' => $mid, ':term' => $term, ':step' => $step]);
        if ($stmt->fetchColumn()) { $done++; continue; }
    }
    if (jcRenewalPayment($db, $mid)['state'] === 'review') { $paid++; continue; }

    // what renewing means for them: a running contract's next month, else their plan or the closest one
    $quote    = jcRenewalFor($r, jcRenewalPlans($db, $r));
    $copy     = expiryNoticeCopy($access, $r, $quote['option']);
    // "Renew Now" opens the payment sheet on that plan, like the dashboard's button ($rn_url in member/dashboard.php)
    $o        = $quote['option'];
    $renewUrl = APP_URL . '/member/payments.php?'
              . (!$o ? 'plans=1' : ($quote['swapped'] ? 'plans=1&plan=' : 'renew=1&plan=') . $o['plan_id']);
    $body     = renderMembershipExpiryEmail($r['first_name'], $copy + ['url' => $renewUrl]);
    $with_sms = in_array($step, $sms_steps, true);

    if ($dry) {
        echo sprintf("  %-8s member %-5d %-34s %s%s", $raw, $mid, $r['email'], $copy['subject'], $with_sms ? '  [+SMS]' : '') . PHP_EOL;
        if ($preview) {
            // cid: images only resolve inside a real email
            $html = str_replace('cid:jcflogo', APP_URL . '/assets/images/email_logo.png', $body);
            file_put_contents("{$preview}/{$raw}_{$mid}.html",
                '<!doctype html><meta charset="utf-8"><title>' . htmlspecialchars($copy['subject']) . '</title><body style="margin:0">' . $html);
        }
        $sent++;
        continue;
    }

    if (!sendEmail($r['email'], $copy['subject'], $body)) {
        $skipped++;
        continue; // sendEmail() already logs the reason; retried on the next run
    }
    $ref = $ref_types[$step] ?? 'expiry';
    logSent($pdo, (int)$r['user_id'], $mid, $ref, $copy['subject'], $copy['summary']);
    $sent++;

    $texted = $with_sms && sendSMS($r['contact_number'], $copy['sms']);
    if ($texted) {
        logSent($pdo, (int)$r['user_id'], $mid, $ref, $copy['subject'], $copy['sms'], 'SMS');
        $smsSent++;
    }
    $pdo->prepare("INSERT IGNORE INTO membership_notice_log (member_id, term_end, step, sms_sent) VALUES (:mid, :term, :step, :sms)")
        ->execute([':mid' => $mid, ':term' => $term, ':step' => $step, ':sms' => $texted ? 1 : 0]);
}

$summary = '[membership_expiry_notices] ' . ($dry ? "DRY RUN for {$today}" : date('Y-m-d H:i:s'))
         . ' — ' . ($dry ? 'would send' : 'sent') . ": {$sent}, skipped: {$skipped}, sms_sent: {$smsSent}"
         . ", already_sent: {$done}, payment_under_review: {$paid}";

if ($is_cli) {
    echo $summary . PHP_EOL;
} else {
    echo json_encode(['success' => true, 'sent' => $sent, 'skipped' => $skipped, 'sms_sent' => $smsSent]);
}
