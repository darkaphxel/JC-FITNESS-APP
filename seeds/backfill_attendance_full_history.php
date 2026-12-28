<?php
declare(strict_types=1);

/**
 * Backfill attendance_logs for existing members who have none at all.
 *
 * Investigation before writing this: attendance_logs only ever had 977 rows,
 * covering exactly 19 members, 18 of whom are the fresh April–July 2026
 * signups from seeds/seed_apr_jul_2026.php. The other ~980 members in the
 * DB — including 245 Active members with coverage running through Sep 2026
 * — have ZERO attendance rows across their entire membership, not just
 * before April 2026. That's why Analytics > Attendance Trend looked like a
 * flat line for a year and then oddly sparse after: only one narrow demo
 * cohort was ever seeded.
 *
 * This fills that in for every member who currently has no attendance rows
 * at all, across their own real coverage window — from their
 * membership_start_date up to min(membership_end_date, today) — so there's
 * no artificial cutoff/seam anywhere in the timeline. The 19 members that
 * already have real rows are left untouched.
 *
 * Scope: only INSERTs into attendance_logs, for members that already exist.
 * Does not touch users/members/payments.
 *
 * Usage:
 *   php seeds/backfill_attendance_full_history.php            Preview only. No DB writes.
 *   php seeds/backfill_attendance_full_history.php --commit    Writes inside one transaction.
 *
 * Naturally idempotent: the member pool is "has zero attendance rows right
 * now", so a second run only ever picks up members still untouched by the
 * first (i.e. nothing, after a successful --commit).
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
ob_start();
require_once __DIR__ . '/../includes/config.php';
ob_end_clean();

$COMMIT = in_array('--commit', $argv, true);
mt_srand(20240914); // fixed seed -> preview output is stable across re-runs

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$TODAY_CAP = new DateTime('2026-09-16 23:59:59'); // last full day before "today" (2026-09-17 per DB CURDATE())

$GATE_BY_BRANCH = [1 => 'Main Gate', 2 => 'Side Gate'];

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

// Realistic gym-hour clusters (early morning / midday / evening), matching
// the pattern already used by seeds/seed_apr_jul_2026.php.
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
// Every member with zero attendance rows today, and a start date to work from
// ---------------------------------------------------------------------
$members = $pdo->query("
    SELECT m.member_id, u.branch_id, m.rfid_tag, m.membership_start_date, m.membership_end_date
    FROM members m
    JOIN users u ON m.user_id = u.user_id
    WHERE m.membership_start_date IS NOT NULL
      AND m.rfid_tag IS NOT NULL AND m.rfid_tag <> ''
      AND m.member_id NOT IN (SELECT DISTINCT member_id FROM attendance_logs)
    ORDER BY m.membership_start_date ASC
")->fetchAll();

$rows = []; // flat list of [member_id, branch_id, type, time, rfid, gate, status, reason]
$byMonth = [];
$membersWithVisits = 0;

foreach ($members as $mem) {
    $start = new DateTime($mem['membership_start_date']);
    $endRaw = $mem['membership_end_date'] ? new DateTime($mem['membership_end_date']) : null;
    $end = ($endRaw && $endRaw < $TODAY_CAP) ? $endRaw : $TODAY_CAP;
    if ($end < $start) continue; // no valid coverage window

    $profile = pickWeighted(['regular' => 55, 'occasional' => 45]);
    $visitRange = $profile === 'regular' ? [3, 5] : [1, 2];
    $gate = $GATE_BY_BRANCH[(int)$mem['branch_id']] ?? 'Main Gate';

    // Entry and Exit stamps are deduped separately — the table's unique key
    // is (member_id, branch_id, access_type, access_time), so two different
    // visits' Exit times colliding on the same minute is just as much a
    // violation as two Entry times colliding (this broke the first --commit
    // attempt: an Exit landed on the same minute as another visit's Exit).
    $usedEntryStamps = [];
    $usedExitStamps = [];
    $cursor = clone $start;
    $hadVisit = false;
    while ($cursor <= $end) {
        $weekEnd = min($end, (clone $cursor)->modify('+6 days'));
        $visits = mt_rand($visitRange[0], $visitRange[1]);
        for ($v = 0; $v < $visits; $v++) {
            $spanDays = max(1, (int)$cursor->diff($weekEnd)->days);
            $visitDay = (clone $cursor)->modify('+' . mt_rand(0, $spanDays) . ' days');
            if ($visitDay > $end) continue;
            $entry = randomGymTime($visitDay);
            $entryStamp = $entry->format('YmdHi');
            if (isset($usedEntryStamps[$entryStamp])) continue;
            $usedEntryStamps[$entryStamp] = true;
            $exit = (clone $entry)->modify('+' . mt_rand(35, 95) . ' minutes');
            $exitStamp = $exit->format('YmdHi');

            $ym = $entry->format('Y-m');
            $denied = mt_rand(1, 100) <= 5;
            $rows[] = [$mem['member_id'], $mem['branch_id'], 'Entry', $entry->format('Y-m-d H:i:s'), $mem['rfid_tag'], $gate, $denied ? 'Denied' : 'Granted', $denied ? 'RFID not recognized' : null];
            $byMonth[$ym] = ($byMonth[$ym] ?? 0) + 1;
            $hadVisit = true;
            if (!$denied && !isset($usedExitStamps[$exitStamp])) {
                $usedExitStamps[$exitStamp] = true;
                $rows[] = [$mem['member_id'], $mem['branch_id'], 'Exit', $exit->format('Y-m-d H:i:s'), $mem['rfid_tag'], $gate, 'Granted', null];
                $byMonth[$ym] = ($byMonth[$ym] ?? 0) + 1;
            }
        }
        $cursor->modify('+7 days');
    }
    if ($hadVisit) $membersWithVisits++;
}

ksort($byMonth);

echo "==================================================================\n";
echo ($COMMIT ? "COMMIT MODE — writing to jc_fitness_db\n" : "PREVIEW MODE — no database writes (pass --commit to apply)\n");
echo "==================================================================\n";
echo "Members considered (zero existing attendance rows, has start date + RFID tag): " . count($members) . "\n";
echo "Members that got at least one visit: $membersWithVisits\n";
echo "Total attendance_logs rows to insert: " . count($rows) . "\n";
echo "------------------------------------------------------------------\n";
echo "Rows by month:\n";
foreach ($byMonth as $ym => $c) echo "  $ym: $c\n";
echo "------------------------------------------------------------------\n";

if (!$COMMIT) {
    echo "Preview only. Re-run with --commit to write these rows.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $ins = $pdo->prepare("INSERT INTO attendance_logs (member_id, branch_id, access_type, access_time, rfid_used, gate, status, reason_denied) VALUES (?,?,?,?,?,?,?,?)");
    foreach ($rows as $r) {
        $ins->execute($r);
    }
    $pdo->commit();
    echo "Committed successfully. Inserted " . count($rows) . " rows.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "FAILED — transaction rolled back, nothing was written.\n" . $e->getMessage() . "\n");
    exit(1);
}
