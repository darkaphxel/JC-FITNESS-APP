<?php
declare(strict_types=1);

/**
 * Follow-up top-up script — extends coverage for the newly-seeded Active
 * members (member_id > 27) whose membership_end_date has already lapsed as
 * of "today" (2026-09-04), by adding the renewal payment(s) they'd realistically
 * have made in August/September, plus a light dusting of matching attendance.
 *
 * This is a deliberate, explicit extension past the original Apr-Jul window,
 * requested so the brand_ambassador dashboard's "Active Members" tile
 * (membership_status='Active' AND membership_end_date >= CURDATE()) reflects
 * more of the seeded members as currently active, not just the 2 quarterly ones.
 *
 * Usage:
 *   php seeds/topup_active_coverage_aug_sep_2026.php            preview only
 *   php seeds/topup_active_coverage_aug_sep_2026.php --commit    writes to DB
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';

$COMMIT = in_array('--commit', $argv, true);
mt_srand(20260901);

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$TODAY = new DateTime('2026-09-04');
$BA_BY_BRANCH = [1 => 2, 2 => 3];
$GATE_BY_BRANCH = [1 => 'Main Gate', 2 => 'Side Gate'];
$PAYMENT_METHODS = ['GCash', 'GCash', 'Cash', 'Cash', 'Bank Transfer'];

function pick(array $a) { return $a[array_rand($a)]; }
function pickWeighted(array $weighted) {
    $total = array_sum($weighted);
    $r = mt_rand(1, $total);
    foreach ($weighted as $k => $w) { if ($r <= $w) return $k; $r -= $w; }
    return array_key_first($weighted);
}
function randomGymTime(DateTime $date): DateTime {
    $cluster = pickWeighted(['early' => 40, 'midday' => 20, 'evening' => 40]);
    $h = $cluster === 'early' ? mt_rand(5, 8) : ($cluster === 'midday' ? mt_rand(11, 13) : mt_rand(17, 21));
    $dt = clone $date;
    $dt->setTime($h, mt_rand(0, 59), 0);
    return $dt;
}
function makeReceipt(PDO $pdo, array &$used): string {
    do { $r = 'RCT-2026-' . str_pad((string)mt_rand(1, 99999), 5, '0', STR_PAD_LEFT); } while (isset($used[$r]));
    $used[$r] = true;
    return $r;
}

$usedReceipts = [];
foreach ($pdo->query("SELECT receipt_number FROM payments")->fetchAll(PDO::FETCH_COLUMN) as $r) $usedReceipts[$r] = true;

$candidates = $pdo->query("
    SELECT m.member_id, m.membership_end_date, m.membership_plan_id, m.rfid_tag,
           mp.duration_months, mp.price, u.branch_id
    FROM members m
    JOIN users u ON u.user_id = m.user_id
    JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
    WHERE m.membership_status = 'Active' AND m.membership_end_date < CURDATE() AND m.member_id > 27
    ORDER BY m.member_id
")->fetchAll();

$plan = [];   // member_id => ['payments'=>[], 'attendance'=>[], 'final_end'=>..., 'final_last_payment'=>...]
$rowsByMonth = [];

foreach ($candidates as $c) {
    $memberId = (int)$c['member_id'];
    $branch = (int)$c['branch_id'];
    $ba = $BA_BY_BRANCH[$branch];
    $gate = $GATE_BY_BRANCH[$branch];
    $months = (int)$c['duration_months'];
    $amount = (float)$c['price'];

    $coverageEnd = new DateTime($c['membership_end_date']);
    $payments = [];
    while ($coverageEnd < $TODAY) {
        $payDate = clone $coverageEnd; // renew right at (or just after) the due date
        if ($payDate > $TODAY) $payDate = clone $TODAY;
        $method = pick($PAYMENT_METHODS);
        $payments[] = [
            'date' => $payDate->format('Y-m-d'),
            'method' => $method,
            'reference' => $method === 'Cash' ? null : (string)mt_rand(100000000, 999999999),
            'verified_at' => $payDate->format('Y-m-d H:i:s'),
        ];
        $coverageEnd = (clone $coverageEnd)->modify("+{$months} months");
    }

    // A few realistic gym visits in the Aug 1 - today window (they're still active, presumably still coming)
    $attendance = [];
    $cursor = new DateTime('2026-08-01');
    $usedStamps = [];
    while ($cursor <= $TODAY) {
        $weekEnd = min($TODAY, (clone $cursor)->modify('+6 days'));
        $visits = mt_rand(1, 3);
        for ($v = 0; $v < $visits; $v++) {
            $span = max(1, (int)$cursor->diff($weekEnd)->days);
            $visitDay = (clone $cursor)->modify('+' . mt_rand(0, $span) . ' days');
            if ($visitDay > $TODAY) continue;
            $entry = randomGymTime($visitDay);
            $stamp = $entry->format('YmdHi');
            if (isset($usedStamps[$stamp])) continue;
            $usedStamps[$stamp] = true;
            $exit = (clone $entry)->modify('+' . mt_rand(35, 95) . ' minutes');
            $attendance[] = ['type' => 'Entry', 'time' => $entry->format('Y-m-d H:i:s'), 'gate' => $gate];
            $attendance[] = ['type' => 'Exit', 'time' => $exit->format('Y-m-d H:i:s'), 'gate' => $gate];
        }
        $cursor->modify('+7 days');
    }

    $plan[$memberId] = [
        'branch' => $branch, 'ba' => $ba, 'rfid' => $c['rfid_tag'], 'plan_id' => (int)$c['membership_plan_id'],
        'amount' => $amount, 'payments' => $payments, 'attendance' => $attendance,
        'final_end' => $coverageEnd->format('Y-m-d'),
        'final_last_payment' => $payments ? end($payments)['date'] : $c['membership_end_date'],
    ];

    foreach ($payments as $p) {
        $ym = substr($p['date'], 0, 7);
        $rowsByMonth[$ym]['payments'] = ($rowsByMonth[$ym]['payments'] ?? 0) + 1;
    }
    foreach ($attendance as $a) {
        $ym = substr($a['time'], 0, 7);
        $rowsByMonth[$ym]['attendance'] = ($rowsByMonth[$ym]['attendance'] ?? 0) + 1;
    }
}

echo "==================================================================\n";
echo ($COMMIT ? "COMMIT MODE\n" : "PREVIEW MODE (pass --commit to apply)\n");
echo "==================================================================\n";
echo "Members getting a coverage top-up: " . count($plan) . "\n";
ksort($rowsByMonth);
foreach ($rowsByMonth as $ym => $r) {
    printf("  %s -> payments: %-3d attendance: %-3d\n", $ym, $r['payments'] ?? 0, $r['attendance'] ?? 0);
}
foreach ($plan as $mid => $p) {
    echo "  member #$mid: +" . count($p['payments']) . " payment(s), new end_date={$p['final_end']}, +" . count($p['attendance']) . " attendance rows\n";
}

if (!$COMMIT) {
    echo "\nRe-run with --commit to write these to jc_fitness_db.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $insPayment = $pdo->prepare("INSERT INTO payments (member_id, receipt_number, amount, payment_date, payment_method, payment_status, plan_id, reference_number, notes, verified_by, verified_at, created_at) VALUES (:member_id,:receipt,:amount,:pay_date,:method,'Completed',:plan_id,:reference,'Monthly renewal.',:verified_by,:verified_at,:created_at)");
    $insAttendance = $pdo->prepare("INSERT INTO attendance_logs (member_id, branch_id, access_type, access_time, rfid_used, gate, status) VALUES (:member_id,:branch_id,:access_type,:access_time,:rfid,:gate,'Granted')");
    $updMember = $pdo->prepare("UPDATE members SET membership_end_date=:end_date, next_payment_due=:end_date, last_payment_date=:last_paid, payment_status='Paid' WHERE member_id=:id");

    foreach ($plan as $memberId => $p) {
        foreach ($p['payments'] as $pay) {
            $insPayment->execute([
                ':member_id' => $memberId, ':receipt' => makeReceipt($pdo, $usedReceipts), ':amount' => $p['amount'],
                ':pay_date' => $pay['date'], ':method' => $pay['method'], ':plan_id' => $p['plan_id'],
                ':reference' => $pay['reference'], ':verified_by' => $p['ba'], ':verified_at' => $pay['verified_at'],
                ':created_at' => $pay['date'] . ' 10:00:00',
            ]);
        }
        foreach ($p['attendance'] as $a) {
            $insAttendance->execute([
                ':member_id' => $memberId, ':branch_id' => $p['branch'], ':access_type' => $a['type'],
                ':access_time' => $a['time'], ':rfid' => $p['rfid'], ':gate' => $a['gate'],
            ]);
        }
        $updMember->execute([':end_date' => $p['final_end'], ':last_paid' => $p['final_last_payment'], ':id' => $memberId]);
    }
    $pdo->commit();
    echo "\nCommitted successfully.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "FAILED — rolled back.\n" . $e->getMessage() . "\n");
    exit(1);
}
