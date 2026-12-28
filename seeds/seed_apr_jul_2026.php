<?php
declare(strict_types=1);

/**
 * Seed script — new members (with account credentials), attendance, and
 * payments for April–July 2026, layered on top of the existing
 * jc_fitness_db data (does not touch/delete anything existing).
 *
 * Usage:
 *   php seeds/seed_apr_jul_2026.php              Preview only. No DB writes.
 *                                                 Prints a summary and writes
 *                                                 seeds/new_members_credentials_PREVIEW.csv
 *   php seeds/seed_apr_jul_2026.php --commit      Writes to jc_fitness_db inside
 *                                                 one transaction, then writes
 *                                                 seeds/new_members_credentials.csv
 *
 * Re-running --commit a second time inserts a SECOND batch of members —
 * this script is not idempotent. Only run --commit once per review cycle.
 *
 * Design notes (see conversation for full rationale):
 *  - membership_status pipeline uses only real enum values: Pending / Active
 *    / Inactive (rejected). There is no "To Be Reviewed" value in the schema.
 *  - Attendance & payment ROWS are only ever dated within Apr 1 – Jul 31 2026,
 *    per the requested window. members.membership_status/payment_status are
 *    then derived as of "today" (2026-09-04) by extrapolating each member's
 *    renewal cadence forward from their last actual payment in that window —
 *    exactly like a real gym that hasn't billed Aug/Sep yet in this dataset.
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost'; // config.php expects a web request context
require_once __DIR__ . '/../includes/config.php';

$COMMIT = in_array('--commit', $argv, true);
mt_srand(20260701); // fixed seed -> preview output is stable across re-runs

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$TODAY = new DateTime('2026-09-04');
$WINDOW_END = new DateTime('2026-07-31 23:59:59');

// ---------------------------------------------------------------------
// Reference data (matches live jc_fitness_db as inspected)
// ---------------------------------------------------------------------
$BRANCHES = [1, 2];
$BA_BY_BRANCH = [1 => 2, 2 => 3];              // brand_ambassador user_id per branch
$GATE_BY_BRANCH = [1 => 'Main Gate', 2 => 'Side Gate'];

// payment_configurations.id => linked membership_plans.plan_id / amount / duration
$PLAN_CONFIGS = [
    5 => ['plan_id' => 1, 'amount' => 1200.00, 'months' => 1, 'name' => 'Basic Monthly'],
    6 => ['plan_id' => 2, 'amount' => 1800.00, 'months' => 1, 'name' => 'Premium Monthly'],
    7 => ['plan_id' => 3, 'amount' => 3400.00, 'months' => 3, 'name' => 'Basic Quarterly'],
    8 => ['plan_id' => 4, 'amount' => 5000.00, 'months' => 3, 'name' => 'Premium Quarterly'],
    9 => ['plan_id' => 5, 'amount' => 1500.00, 'months' => 1, 'name' => 'Summer Special'],
];

$PREFERRED_TIMES = ['Morning (6AM-9AM)', 'Mid-Morning (9AM-12PM)', 'Afternoon (12PM-3PM)', 'Evening (6PM-9PM)', 'Late Evening (9PM-12AM)'];
$REFERRAL_SOURCES = ['Facebook', 'TikTok', 'Instagram', 'Google/Search', 'Friend/Referral', 'Walk-in', 'Other'];   // = JC_ACQUISITION_SOURCES
$FITNESS_GOALS = ['weight_loss', 'muscle_gain', 'strength', 'endurance', 'toning', 'general_fitness', 'flexibility', 'sports_training'];
$HEALTH_NOTES = ['None', 'None', 'None', 'None', 'Asthma - manageable', 'Mild knee issue', 'High blood pressure (monitored)'];
$PAYMENT_METHODS = ['GCash', 'GCash', 'Cash', 'Cash', 'Bank Transfer'];

$FIRST_NAMES = ['Miguel', 'Andrea', 'Josef', 'Katrina', 'Rafael', 'Bianca', 'Enzo', 'Camille', 'Diego', 'Isabel',
    'Marco', 'Angela', 'Paolo', 'Nicole', 'Gabriel', 'Trisha', 'Vincent', 'Erika', 'Joshua', 'Mariel',
    'Xavier', 'Kristine', 'Adrian', 'Faith', 'Nathaniel', 'Danica', 'Julian', 'Alyssa', 'Renz', 'Samantha',
    'Kevin', 'Cassandra', 'Ronan', 'Patricia', 'Emmanuel'];
$LAST_NAMES = ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Garcia', 'Torres', 'Flores', 'Ramos', 'Mendoza', 'Aquino',
    'Gonzales', 'Del Rosario', 'Fernandez', 'Villanueva', 'Domingo', 'Castillo', 'Navarro', 'Salazar', 'Pascual', 'Rivera'];

// ---------------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------------
function pick(array $a) { return $a[array_rand($a)]; }

function pickWeighted(array $weighted) {
    $total = array_sum($weighted);
    $r = mt_rand(1, $total);
    foreach ($weighted as $k => $w) {
        if ($r <= $w) return $k;
        $r -= $w;
    }
    return array_key_first($weighted);
}

function phone(): string {
    return '09' . str_pad((string)mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT);
}

function makeUsername(string $first, string $last, array &$used): string {
    $base = strtolower(preg_replace('/[^a-z0-9]/i', '', $first . $last));
    $u = $base;
    $n = 1;
    while (isset($used[$u])) { $u = $base . $n; $n++; }
    $used[$u] = true;
    return $u;
}

function makeEmail(string $first, string $last, array &$used): string {
    $domains = ['gmail.com', 'yahoo.com', 'outlook.com'];
    $base = preg_replace('/[^a-z0-9.]/', '', strtolower($first) . '.' . strtolower($last));
    foreach ($domains as $d) {
        $e = $base . '@' . $d;
        if (!isset($used[$e])) { $used[$e] = true; return $e; }
    }
    $e = $base . mt_rand(10, 99) . '@gmail.com';
    $used[$e] = true;
    return $e;
}

function makePassword(string $first): string {
    return ucfirst(strtolower($first)) . mt_rand(100, 999) . '!';
}

function makeReceipt(array &$used): string {
    do { $r = 'RCT-2026-' . str_pad((string)mt_rand(1, 99999), 5, '0', STR_PAD_LEFT); } while (isset($used[$r]));
    $used[$r] = true;
    return $r;
}

function makeRfid(array &$used): string {
    do { $r = 'RFID' . mt_rand(1712000000, 1753999999) . mt_rand(100, 999); } while (isset($used[$r]));
    $used[$r] = true;
    return $r;
}

function randomSignupDateTime(int $year, int $month, array $weekWeights): DateTime {
    $daysInMonth = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
    $weekSize = (int)ceil($daysInMonth / count($weekWeights));
    $weekIdx = pickWeighted($weekWeights) - 1; // weekWeights keys are 1-indexed
    $startDay = $weekIdx * $weekSize + 1;
    $endDay = min($daysInMonth, $startDay + $weekSize - 1);
    $day = mt_rand($startDay, $endDay);
    $hour = mt_rand(7, 22);
    $min = mt_rand(0, 59);
    return new DateTime(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $min));
}

// Realistic gym-hour clusters (early morning / midday / evening), not 24h-uniform
function randomGymTime(DateTime $date): DateTime {
    $cluster = pickWeighted(['early' => 40, 'midday' => 20, 'evening' => 40]);
    switch ($cluster) {
        case 'early':   $h = mt_rand(5, 8);   break;
        case 'midday':  $h = mt_rand(11, 13); break;
        default:        $h = mt_rand(17, 21); break;
    }
    $m = mt_rand(0, 59);
    $dt = clone $date;
    $dt->setTime($h, $m, 0);
    return $dt;
}

// ---------------------------------------------------------------------
// Existing DB state (avoid collisions, pick real reference ids)
// ---------------------------------------------------------------------
$usedUsernames = [];
foreach ($pdo->query("SELECT username FROM users WHERE username IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $u) $usedUsernames[$u] = true;
$usedEmails = [];
foreach ($pdo->query("SELECT email FROM users")->fetchAll(PDO::FETCH_COLUMN) as $e) $usedEmails[strtolower($e)] = true;
$usedReceipts = [];
foreach ($pdo->query("SELECT receipt_number FROM payments")->fetchAll(PDO::FETCH_COLUMN) as $r) $usedReceipts[$r] = true;
$usedRfids = [];
foreach ($pdo->query("SELECT rfid_tag FROM members WHERE rfid_tag IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $r) $usedRfids[$r] = true;

$nextUserId = (int)$pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users'")->fetchColumn();
$nextMemberId = (int)$pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='members'")->fetchColumn();
$nextPaymentId = (int)$pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payments'")->fetchColumn();
$nextLogId = (int)$pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_logs'")->fetchColumn();

// ---------------------------------------------------------------------
// Phase A — build 30 member specs, unevenly across weeks/months
// ---------------------------------------------------------------------
$MONTH_PLAN = [
    ['y' => 2026, 'm' => 4, 'count' => 6,  'weeks' => [1 => 3, 2 => 1, 3 => 1, 4 => 2]], // busiest early April
    ['y' => 2026, 'm' => 5, 'count' => 10, 'weeks' => [1 => 3, 2 => 1, 3 => 2, 4 => 3, 5 => 1]], // busiest month overall
    ['y' => 2026, 'm' => 6, 'count' => 5,  'weeks' => [1 => 1, 2 => 1, 3 => 2, 4 => 1]],
    ['y' => 2026, 'm' => 7, 'count' => 9,  'weeks' => [1 => 2, 2 => 3, 3 => 1, 4 => 3]], // summer-promo push
];
// 30 total: 8 Pending, 5 Inactive (rejected), 17 Active — real enum values only
$statusBag = array_merge(array_fill(0, 8, 'Pending'), array_fill(0, 5, 'Inactive'), array_fill(0, 17, 'Active'));
shuffle($statusBag);

$specs = [];
$si = 0;
foreach ($MONTH_PLAN as $mp) {
    for ($i = 0; $i < $mp['count']; $i++) {
        $specs[] = [
            'signup' => randomSignupDateTime($mp['y'], $mp['m'], $mp['weeks']),
            'status' => $statusBag[$si++],
        ];
    }
}

// Assign attendance/payment "profile" to Active members only, and bias the
// two 'new_member' (thin-history) profiles onto the most recent signups —
// someone who joined in April has ~4 months of plausible history by now.
$activeIdx = array_keys(array_filter($specs, fn($s) => $s['status'] === 'Active'));
usort($activeIdx, fn($a, $b) => $specs[$b]['signup'] <=> $specs[$a]['signup']);
$profileBag = array_merge(
    array_fill(0, 6, 'regular_current'),
    array_fill(0, 4, 'occasional_current'),
    array_fill(0, 3, 'regular_dropped'),
    array_fill(0, 2, 'occasional_dropped')
);
shuffle($profileBag);
foreach ($activeIdx as $pos => $idx) {
    $specs[$idx]['profile'] = $pos < 2 ? 'new_member' : array_shift($profileBag);
}

// ---------------------------------------------------------------------
// Phase B — flesh out each spec into full user/member/payment/attendance data
// ---------------------------------------------------------------------
$usedNamePairs = [];
$members = []; // fully-built records, in signup order

foreach ($specs as $spec) {
    do {
        $first = pick($FIRST_NAMES);
        $last = pick($LAST_NAMES);
        $key = $first . '|' . $last;
    } while (isset($usedNamePairs[$key]));
    $usedNamePairs[$key] = true;

    $username = makeUsername($first, $last, $usedUsernames);
    $email = makeEmail($first, $last, $usedEmails);
    $password = makePassword($first);
    $branch = pickWeighted([1 => 55, 2 => 45]);
    $registeredFrom = pickWeighted(['online' => 70, 'walk-in' => 20, 'ambassador' => 10]);
    $createdBy = $registeredFrom === 'online' ? null : $BA_BY_BRANCH[$branch];

    // Plan chosen at signup time (all members choose one, regardless of outcome)
    $isSummerWindow = (int)$spec['signup']->format('n') >= 6; // Jun/Jul
    $configId = $isSummerWindow
        ? pickWeighted([5 => 30, 6 => 30, 7 => 10, 8 => 5, 9 => 25])
        : pickWeighted([5 => 40, 6 => 35, 7 => 12, 8 => 8, 9 => 5]);
    $planCfg = $PLAN_CONFIGS[$configId];

    $rec = [
        'first' => $first, 'last' => $last, 'username' => $username, 'email' => $email, 'password' => $password,
        'phone' => phone(), 'branch' => $branch, 'registered_from' => $registeredFrom, 'created_by' => $createdBy,
        'signup' => $spec['signup'], 'status' => $spec['status'], 'plan_id' => $planCfg['plan_id'], 'config_id' => $configId,
        'height' => mt_rand(150, 185), 'weight' => mt_rand(50, 95),
        'fitness_level' => pickWeighted(['beginner' => 55, 'intermediate' => 35, 'advanced' => 10]),
        'fitness_goal' => pick($FITNESS_GOALS),
        'workout_days' => mt_rand(2, 5), 'workout_time' => pick([30, 45, 60]),
        'preferred_time' => pick($PREFERRED_TIMES), 'referral_source' => pick($REFERRAL_SOURCES),
        'health_conditions' => pick($HEALTH_NOTES),
        'emergency_name' => pick($FIRST_NAMES) . ' ' . pick($LAST_NAMES), 'emergency_phone' => phone(),
        'payments' => [], 'attendance' => [],
        // final computed member-row fields, filled below for Active members
        'membership_status' => $spec['status'], 'payment_status' => 'Pending',
        'membership_start_date' => null, 'membership_end_date' => null,
        'last_payment_date' => null, 'next_payment_due' => null,
        'approved_by' => null, 'approved_at' => null, 'rfid_tag' => null,
    ];

    if ($spec['status'] === 'Active') {
        $profile = $spec['profile'];
        $paysAllCycles = in_array($profile, ['regular_current', 'occasional_current', 'new_member'], true);
        $ba = $BA_BY_BRANCH[$branch];

        // --- Payment cycles -------------------------------------------------
        $cycleStart = clone $spec['signup'];
        $approvalDelayDays = mt_rand(1, 4);
        $approvedAt = (clone $spec['signup'])->modify("+{$approvalDelayDays} days");
        if ($approvedAt > $WINDOW_END) $approvedAt = clone $WINDOW_END;

        $cycleN = 0;
        $lastCoverageEnd = null;
        $lastPaymentDate = null;
        while ($cycleStart <= $WINDOW_END) {
            $isFirst = $cycleN === 0;
            if (!$isFirst && !$paysAllCycles) break; // dropped/first_only profiles stop after cycle 1

            $coverageEnd = (clone $cycleStart)->modify("+{$planCfg['months']} months");
            $payDate = $isFirst ? clone $spec['signup'] : clone $cycleStart;
            $method = pick($PAYMENT_METHODS);
            $statusRoll = $isFirst ? 'Completed' : pickWeighted(['Completed' => 85, 'Pending' => 10, 'Partial' => 5]);

            $payment = [
                'receipt' => makeReceipt($usedReceipts),
                'amount' => $planCfg['amount'],
                'date' => $isFirst ? $payDate->format('Y-m-d') : $payDate->format('Y-m-d'),
                'method' => $method,
                'status' => $statusRoll,
                'plan_id' => $planCfg['plan_id'],
                'reference' => $method === 'Cash' ? null : (string)mt_rand(100000000, 999999999),
                'notes' => $isFirst ? 'Payment submitted during registration. Awaiting verification.' : null,
                'processed_by' => null,
                'created_by' => null,
                'verified_by' => null,
                'verified_at' => null,
                'created_at' => $isFirst ? $spec['signup']->format('Y-m-d H:i:s') : $payDate->format('Y-m-d H:i:s'),
            ];
            if ($isFirst) {
                // Mirrors approveMember(): Pending -> Completed, verified by the branch's BA
                $payment['status'] = 'Completed';
                $payment['verified_by'] = $ba;
                $payment['verified_at'] = $approvedAt->format('Y-m-d H:i:s');
                $payment['notes'] .= "\nAuto-verified on member approval.";
            } elseif ($statusRoll === 'Completed') {
                $payment['verified_by'] = $ba;
                $payment['verified_at'] = $payDate->format('Y-m-d H:i:s');
            }
            $rec['payments'][] = $payment;

            if ($payment['status'] === 'Completed') {
                $lastCoverageEnd = $coverageEnd;
                $lastPaymentDate = $payDate;
            }
            $cycleStart = $coverageEnd;
            $cycleN++;
        }

        $rec['membership_start_date'] = $spec['signup']->format('Y-m-d');
        $rec['approved_by'] = $ba;
        $rec['approved_at'] = $approvedAt->format('Y-m-d H:i:s');
        $rec['rfid_tag'] = makeRfid($usedRfids);
        $rec['membership_end_date'] = $lastCoverageEnd ? $lastCoverageEnd->format('Y-m-d') : $spec['signup']->format('Y-m-d');
        $rec['last_payment_date'] = $lastPaymentDate ? $lastPaymentDate->format('Y-m-d') : null;
        $rec['next_payment_due'] = $rec['membership_end_date'];

        // Derive current-day status by comparing coverage end to "today"
        $daysLapsed = $lastCoverageEnd ? (int)$TODAY->diff($lastCoverageEnd)->format('%r%a') * -1 : 9999;
        if ($lastCoverageEnd && $lastCoverageEnd >= $TODAY) {
            $rec['membership_status'] = 'Active';
            $rec['payment_status'] = 'Paid';
        } elseif ($daysLapsed <= 45) {
            $rec['membership_status'] = 'Active';
            $rec['payment_status'] = 'Overdue';
        } else {
            $rec['membership_status'] = 'Expired';
            $rec['payment_status'] = 'Overdue';
        }

        // --- Attendance -------------------------------------------------
        $stopAfterWeeks = null;
        $visitRange = [3, 5];
        if ($profile === 'occasional_current') $visitRange = [1, 2];
        if ($profile === 'new_member') $visitRange = [2, 4];
        if ($profile === 'regular_dropped') { $visitRange = [3, 5]; $stopAfterWeeks = mt_rand(3, 6); }
        if ($profile === 'occasional_dropped') { $visitRange = [1, 2]; $stopAfterWeeks = mt_rand(2, 5); }

        $attendEnd = $stopAfterWeeks
            ? min($WINDOW_END, (clone $spec['signup'])->modify("+{$stopAfterWeeks} weeks"))
            : $WINDOW_END;

        $gate = $GATE_BY_BRANCH[$branch];
        $usedVisitStamps = [];
        $cursor = clone $spec['signup'];
        while ($cursor <= $attendEnd) {
            $weekEnd = min($attendEnd, (clone $cursor)->modify('+6 days'));
            $visits = mt_rand($visitRange[0], $visitRange[1]);
            for ($v = 0; $v < $visits; $v++) {
                $spanDays = max(1, (int)$cursor->diff($weekEnd)->days);
                $visitDay = (clone $cursor)->modify('+' . mt_rand(0, $spanDays) . ' days');
                if ($visitDay > $attendEnd) continue;
                $entry = randomGymTime($visitDay);
                $stamp = $entry->format('YmdHi');
                if (isset($usedVisitStamps[$stamp])) continue;
                $usedVisitStamps[$stamp] = true;
                $exit = (clone $entry)->modify('+' . mt_rand(35, 95) . ' minutes');

                $denied = mt_rand(1, 100) <= 5; // occasional RFID hiccup
                $rec['attendance'][] = ['type' => 'Entry', 'time' => $entry->format('Y-m-d H:i:s'), 'gate' => $gate,
                    'status' => $denied ? 'Denied' : 'Granted', 'reason' => $denied ? 'RFID not recognized' : null];
                if (!$denied) {
                    $rec['attendance'][] = ['type' => 'Exit', 'time' => $exit->format('Y-m-d H:i:s'), 'gate' => $gate,
                        'status' => 'Granted', 'reason' => null];
                }
            }
            $cursor->modify('+7 days');
        }

        // A dropped-off member sometimes tries once more after lapsing, and is turned away
        if ($stopAfterWeeks && mt_rand(1, 100) <= 30) {
            $retry = (clone $attendEnd)->modify('+' . mt_rand(5, 14) . ' days');
            if ($retry <= $WINDOW_END) {
                $entry = randomGymTime($retry);
                $rec['attendance'][] = ['type' => 'Entry', 'time' => $entry->format('Y-m-d H:i:s'), 'gate' => $gate,
                    'status' => 'Denied', 'reason' => 'Membership expired'];
            }
        }
    }

    $members[] = $rec;
}

// ---------------------------------------------------------------------
// Phase C — execute (commit) or summarize (preview)
// ---------------------------------------------------------------------
$counts = ['Pending' => 0, 'Inactive' => 0, 'Active' => 0];
$byMonth = [];
foreach ($members as $m) {
    $counts[$m['status']]++;
    $ym = $m['signup']->format('Y-m');
    $byMonth[$ym] = ($byMonth[$ym] ?? 0) + 1;
}
ksort($byMonth);

echo "==================================================================\n";
echo ($COMMIT ? "COMMIT MODE — writing to jc_fitness_db\n" : "PREVIEW MODE — no database writes (pass --commit to apply)\n");
echo "==================================================================\n";
echo "New members: " . count($members) . "\n";
foreach ($byMonth as $ym => $c) echo "  $ym: $c\n";
echo "Status mix: Pending={$counts['Pending']}  Inactive(rejected)={$counts['Inactive']}  Active(approved)={$counts['Active']}\n";
$totalPayments = array_sum(array_map(fn($m) => count($m['payments']), $members));
$totalAttendance = array_sum(array_map(fn($m) => count($m['attendance']), $members));
echo "Payment rows to insert: $totalPayments\n";
echo "Attendance rows to insert: $totalAttendance\n";
echo "------------------------------------------------------------------\n";

if (in_array('--debug', $argv, true)) {
    foreach ($members as $m) {
        if ($m['status'] !== 'Active') continue;
        printf(
            "%-20s signup=%s plan=%d cycles=%d final=%s/%s start=%s end=%s next_due=%s attend=%d\n",
            $m['first'] . ' ' . $m['last'], $m['signup']->format('Y-m-d'), $m['plan_id'], count($m['payments']),
            $m['membership_status'], $m['payment_status'], $m['membership_start_date'], $m['membership_end_date'],
            $m['next_payment_due'], count($m['attendance'])
        );
    }
    echo "------------------------------------------------------------------\n";
}

$csvPath = __DIR__ . '/' . ($COMMIT ? 'new_members_credentials.csv' : 'new_members_credentials_PREVIEW.csv');
$csv = fopen($csvPath, 'w');
fputcsv($csv, ['member_id', 'user_id', 'username', 'email', 'password', 'full_name', 'branch_id', 'status', 'signup_date']);

if (!$COMMIT) {
    foreach ($members as $m) {
        fputcsv($csv, ['(preview)', '(preview)', $m['username'], $m['email'], $m['password'],
            $m['first'] . ' ' . $m['last'], $m['branch'], $m['status'], $m['signup']->format('Y-m-d')]);
    }
    fclose($csv);
    echo "Preview credentials written to: $csvPath\n";
    echo "Review this file + the counts above, then re-run with --commit to write to the DB.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $insUser = $pdo->prepare("INSERT INTO users (username, email, password_hash, auth_provider, first_name, last_name, contact_number, role_id, branch_id, is_active, email_verified, created_by, created_at, updated_at) VALUES (:username,:email,:password_hash,'local',:first_name,:last_name,:contact_number,4,:branch_id,:is_active,:email_verified,:created_by,:created_at,:created_at)");
    $insMember = $pdo->prepare("INSERT INTO members (user_id, member_code, membership_plan_id, membership_status, payment_status, emergency_contact_name, emergency_contact_number, health_conditions, preferred_workout_time, referral_source, registered_from, height, weight, fitness_level, fitness_goal, workout_days, workout_time, created_at, updated_at) VALUES (:user_id,'TEMP',:plan_id,:membership_status,:payment_status,:emergency_name,:emergency_phone,:health_conditions,:preferred_time,:referral_source,:registered_from,:height,:weight,:fitness_level,:fitness_goal,:workout_days,:workout_time,:created_at,:created_at)");
    $updMemberCode = $pdo->prepare("UPDATE members SET member_code = :code WHERE member_id = :id");
    $updMemberApproval = $pdo->prepare("UPDATE members SET membership_status=:membership_status, payment_status=:payment_status, membership_start_date=:start_date, membership_end_date=:end_date, last_payment_date=:last_payment_date, next_payment_due=:next_due, approved_by=:approved_by, approved_at=:approved_at, rfid_tag=:rfid_tag WHERE member_id=:id");
    $insPayment = $pdo->prepare("INSERT INTO payments (member_id, receipt_number, amount, payment_date, payment_method, payment_status, plan_id, reference_number, notes, processed_by, created_by, verified_by, verified_at, created_at) VALUES (:member_id,:receipt,:amount,:pay_date,:method,:status,:plan_id,:reference,:notes,:processed_by,:created_by,:verified_by,:verified_at,:created_at)");
    $insAttendance = $pdo->prepare("INSERT INTO attendance_logs (member_id, branch_id, access_type, access_time, rfid_used, gate, status, reason_denied) VALUES (:member_id,:branch_id,:access_type,:access_time,:rfid,:gate,:status,:reason)");

    $rowsByMonth = []; // ym => ['members'=>n,'attendance'=>n,'payments'=>n]

    foreach ($members as $m) {
        $ym = $m['signup']->format('Y-m');
        $rowsByMonth[$ym]['members'] = ($rowsByMonth[$ym]['members'] ?? 0) + 1;

        $insUser->execute([
            ':username' => $m['username'], ':email' => $m['email'],
            ':password_hash' => password_hash($m['password'], PASSWORD_DEFAULT),
            ':first_name' => $m['first'], ':last_name' => $m['last'], ':contact_number' => $m['phone'],
            ':branch_id' => $m['branch'], ':is_active' => $m['status'] === 'Active' ? 1 : 0,
            ':email_verified' => $m['status'] === 'Active' ? 1 : 0, ':created_by' => $m['created_by'],
            ':created_at' => $m['signup']->format('Y-m-d H:i:s'),
        ]);
        $userId = (int)$pdo->lastInsertId();

        $insMember->execute([
            ':user_id' => $userId, ':plan_id' => $m['plan_id'],
            ':membership_status' => $m['status'], ':payment_status' => 'Pending',
            ':emergency_name' => $m['emergency_name'], ':emergency_phone' => $m['emergency_phone'],
            ':health_conditions' => $m['health_conditions'], ':preferred_time' => $m['preferred_time'],
            ':referral_source' => $m['referral_source'], ':registered_from' => $m['registered_from'],
            ':height' => $m['height'], ':weight' => $m['weight'], ':fitness_level' => $m['fitness_level'],
            ':fitness_goal' => $m['fitness_goal'], ':workout_days' => $m['workout_days'], ':workout_time' => $m['workout_time'],
            ':created_at' => $m['signup']->format('Y-m-d H:i:s'),
        ]);
        $memberId = (int)$pdo->lastInsertId();

        $code = 'MEM-2026-' . str_pad((string)$memberId, 4, '0', STR_PAD_LEFT);
        $updMemberCode->execute([':code' => $code, ':id' => $memberId]);

        if ($m['status'] === 'Active') {
            $updMemberApproval->execute([
                ':membership_status' => $m['membership_status'], ':payment_status' => $m['payment_status'],
                ':start_date' => $m['membership_start_date'], ':end_date' => $m['membership_end_date'],
                ':last_payment_date' => $m['last_payment_date'], ':next_due' => $m['next_payment_due'],
                ':approved_by' => $m['approved_by'], ':approved_at' => $m['approved_at'],
                ':rfid_tag' => $m['rfid_tag'], ':id' => $memberId,
            ]);

            foreach ($m['payments'] as $p) {
                $rowsByMonth[$ym]['payments'] = ($rowsByMonth[$ym]['payments'] ?? 0) + 1;
                $insPayment->execute([
                    ':member_id' => $memberId, ':receipt' => $p['receipt'], ':amount' => $p['amount'],
                    ':pay_date' => $p['date'], ':method' => $p['method'], ':status' => $p['status'],
                    ':plan_id' => $p['plan_id'], ':reference' => $p['reference'], ':notes' => $p['notes'],
                    ':processed_by' => $p['processed_by'], ':created_by' => $p['created_by'],
                    ':verified_by' => $p['verified_by'], ':verified_at' => $p['verified_at'], ':created_at' => $p['created_at'],
                ]);
            }

            foreach ($m['attendance'] as $a) {
                $rowsByMonth[$ym]['attendance'] = ($rowsByMonth[$ym]['attendance'] ?? 0) + 1;
                $insAttendance->execute([
                    ':member_id' => $memberId, ':branch_id' => $m['branch'], ':access_type' => $a['type'],
                    ':access_time' => $a['time'], ':rfid' => $m['rfid_tag'], ':gate' => $a['gate'],
                    ':status' => $a['status'], ':reason' => $a['reason'],
                ]);
            }
        }

        fputcsv($csv, [$memberId, $userId, $m['username'], $m['email'], $m['password'],
            $m['first'] . ' ' . $m['last'], $m['branch'], $m['status'], $m['signup']->format('Y-m-d')]);
    }

    $pdo->commit();
    fclose($csv);

    echo "Committed successfully.\n\n";
    echo "Rows inserted per month:\n";
    ksort($rowsByMonth);
    foreach ($rowsByMonth as $ym => $r) {
        printf("  %s -> members: %-3d payments: %-3d attendance: %-3d\n", $ym, $r['members'] ?? 0, $r['payments'] ?? 0, $r['attendance'] ?? 0);
    }
    echo "\nCredentials written to: $csvPath\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fclose($csv);
    @unlink($csvPath);
    fwrite(STDERR, "FAILED — transaction rolled back, nothing was written.\n" . $e->getMessage() . "\n");
    exit(1);
}
