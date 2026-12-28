<?php
// ============================================================
// JC Fitness — Payment Reminder Runner
// Place in: C:\xampp\htdocs\JC\cron\payment_reminders.php
//
// Scans active members whose next_payment_due is 7/3/1 days out (or
// already past) and emails a reminder via the existing sendEmail()
// (Gmail SMTP/PHPMailer) helper. Each successful send is logged in
// payment_reminders (member_id + due_date + reminder_type), so a member
// is never emailed twice for the same due date/threshold — and so a
// reminder that couldn't go out (e.g. while SMTP credentials are still
// blank in .env) is simply retried on the next run instead of being
// silently marked done.
//
// Two ways to run:
//   1. CLI / Task Scheduler:
//      C:\xampp\php\php.exe C:\xampp\htdocs\JC\cron\payment_reminders.php
//   2. Browser, logged in as project_manager:
//      http://localhost/JC/cron/payment_reminders.php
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

$db = Database::getInstance();

$members = $db->query("
    SELECT m.member_id, m.next_payment_due,
           u.user_id, u.email, u.first_name, u.contact_number,
           mp.plan_name, mp.price
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
    WHERE m.membership_status = 'Active'
      AND m.payment_status != 'Paid'
      AND m.next_payment_due IS NOT NULL
")->resultSet();

$today   = new DateTime('today');
$sent    = 0;
$skipped = 0;
$smsSent = 0;

foreach ($members as $member) {
    $due       = new DateTime($member['next_payment_due']);
    $daysUntil = (int)$today->diff($due)->format('%r%a');

    if ($daysUntil >= 4 && $daysUntil <= 7) {
        $type = '1_week';
    } elseif ($daysUntil >= 2 && $daysUntil <= 3) {
        $type = '3_days';
    } elseif ($daysUntil >= 0 && $daysUntil <= 1) {
        $type = '1_day';
    } elseif ($daysUntil < 0) {
        $type = 'overdue';
    } else {
        continue; // more than 7 days out — nothing to do yet
    }

    $already = $db->query("SELECT reminder_id FROM payment_reminders
                            WHERE member_id = :mid AND due_date = :due AND reminder_type = :type")
                  ->bind(':mid', $member['member_id'])
                  ->bind(':due', $member['next_payment_due'])
                  ->bind(':type', $type)
                  ->single();
    if ($already) {
        continue; // already sent for this due date/threshold
    }

    $amount   = number_format((float)($member['price'] ?? 0), 2);
    $planName = $member['plan_name'] ?? 'your membership plan';
    $dueLabel = $due->format('F d, Y');

    $subjects = [
        '1_week'  => 'Payment Reminder: Your JC Fitness payment is due in 7 days',
        '3_days'  => 'Payment Reminder: Your JC Fitness payment is due in 3 days',
        '1_day'   => 'Payment Reminder: Your JC Fitness payment is due tomorrow',
        'overdue' => 'Payment Overdue: Your JC Fitness payment needs attention',
    ];
    $subject = $subjects[$type];
    $body    = renderPaymentReminderEmail($member['first_name'], $amount, $planName, $dueLabel, $type);

    if (!sendEmail($member['email'], $subject, $body)) {
        $skipped++;
        continue; // sendEmail() already logs the reason; retry on next run
    }

    $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, status, sent_at, reference_type, reference_id, created_at)
                VALUES (:uid, 'Email', :subject, :message, 'Sent', NOW(), 'payment_reminder', :mid, NOW())")
       ->bind(':uid', $member['user_id'])
       ->bind(':subject', $subject)
       ->bind(':message', strip_tags($body))
       ->bind(':mid', $member['member_id'])
       ->execute();
    $notificationId = $db->lastInsertId();

    $db->query("INSERT INTO payment_reminders (member_id, due_date, reminder_sent_at, reminder_type, notification_id)
                VALUES (:mid, :due, NOW(), :type, :nid)")
       ->bind(':mid', $member['member_id'])
       ->bind(':due', $member['next_payment_due'])
       ->bind(':type', $type)
       ->bind(':nid', $notificationId)
       ->execute();

    $sent++;

    // SMS mirror of the email above — a second `notifications` row on the
    // same reference (no second `payment_reminders` row: that table's dedup
    // key is member+due_date+type, already covered by the row just above,
    // regardless of channel). sendSMS() itself no-ops if SMS is disabled or
    // the number doesn't normalize, so no extra gating needed here.
    $smsMessages = [
        '1_week'  => "JC Fitness: Php {$amount} due for {$planName} on {$dueLabel}. Please pay on time to avoid suspension.",
        '3_days'  => "JC Fitness: Php {$amount} due for {$planName} on {$dueLabel} (3 days left). Please settle soon.",
        '1_day'   => "JC Fitness: Php {$amount} due for {$planName} on {$dueLabel} (due tomorrow). Please settle to avoid suspension.",
        'overdue' => "JC Fitness: Your payment for {$planName} is overdue. Please settle at your branch to keep your account active.",
    ];
    if (sendSMS($member['contact_number'], $smsMessages[$type])) {
        $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, status, sent_at, reference_type, reference_id, created_at)
                    VALUES (:uid, 'SMS', :subject, :message, 'Sent', NOW(), 'payment_reminder', :mid, NOW())")
           ->bind(':uid', $member['user_id'])
           ->bind(':subject', $subject)
           ->bind(':message', $smsMessages[$type])
           ->bind(':mid', $member['member_id'])
           ->execute();
        $smsSent++;
    }
}

$summary = "[payment_reminders] " . date('Y-m-d H:i:s') . " — sent: {$sent}, skipped: {$skipped}, sms_sent: {$smsSent}";

if ($is_cli) {
    echo $summary . PHP_EOL;
} else {
    echo json_encode(['success' => true, 'sent' => $sent, 'skipped' => $skipped, 'sms_sent' => $smsSent]);
}
