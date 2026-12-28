<?php
// ============================================================
// One-time backfill: rebuild members.membership_end_date from payments.
//
// Why: renewal payments were recorded without extending the member's end
// date (historical rows were inserted directly, and the PM payment flows
// never extended), so end dates only covered each member's first term.
// App flows now all go through extendMembershipFromPayment()
// (includes/functions.php); this applies the SAME rule to history.
//
// Rules:
//   - members with Completed plan payments only; Pending and Terminated
//     members are skipped
//   - same-day duplicate payments per member collapse into one (longest
//     plan duration wins; tie → lowest payment_id)
//   - walk payments by date; each extends from the later of (running end,
//     payment date) by the plan's duration_months — membershipExtendedEnd()
//   - next_payment_due is set to the new end (as the app flows do)
//   - status: Expired → Active when the rebuilt end >= today; every other
//     status is left unchanged
//   - never touches membership_start_date or any payment row
// Idempotent: end dates are rebuilt from scratch, so a second run finds no changes.
//
// CLI only:
//   php migrations/2026_09_backfill_membership_end_dates.php           dry run → _db_backups/end_date_backfill_diff.csv
//   php migrations/2026_09_backfill_membership_end_dates.php --apply   writes, in one transaction, + one audit_logs row
// Take a mysqldump backup into _db_backups/ before --apply.
// ============================================================

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
ob_start();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';   // membershipExtendedEnd()
ob_end_clean();

$APPLY  = in_array('--apply', $argv, true);
$today  = date('Y-m-d');
$csv    = __DIR__ . '/../_db_backups/end_date_backfill_diff.csv';

$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

/** Builds the diff: one row per member whose end date or status would change. */
function buildDiff(PDO $pdo, string $today): array {
    $pays = $pdo->query("
        SELECT p.payment_id, p.member_id, p.payment_date, mp.duration_months
        FROM payments p
        JOIN membership_plans mp ON mp.plan_id = p.plan_id
        JOIN members m ON m.member_id = p.member_id
        WHERE p.payment_status = 'Completed' AND p.plan_id IS NOT NULL
          AND m.membership_status NOT IN ('Pending', 'Terminated')
          AND mp.duration_months > 0
        ORDER BY p.member_id, p.payment_date, mp.duration_months DESC, p.payment_id")->fetchAll();

    // collapse same-day duplicates: first row per (member, date) wins (longest duration, lowest id)
    $byMember = []; $dupes = 0;
    foreach ($pays as $p) {
        $k = $p['payment_date'];
        if (isset($byMember[$p['member_id']][$k])) { $dupes++; continue; }
        $byMember[$p['member_id']][$k] = (int)$p['duration_months'];
    }

    $members = $pdo->query("
        SELECT m.member_id, m.member_code, CONCAT(u.first_name, ' ', u.last_name) AS name,
               m.membership_status, m.membership_end_date
        FROM members m JOIN users u ON u.user_id = m.user_id")->fetchAll();

    $diff = [];
    foreach ($members as $m) {
        $list = $byMember[$m['member_id']] ?? null;
        if (!$list) continue;
        $end = null;
        foreach ($list as $date => $months) { $end = membershipExtendedEnd($end, $date, $months); }
        $newStatus = ($m['membership_status'] === 'Expired' && $end >= $today) ? 'Active' : $m['membership_status'];
        if ($end === $m['membership_end_date'] && $newStatus === $m['membership_status']) continue;
        $diff[] = [
            'member_id'  => (int)$m['member_id'],
            'member'     => $m['member_code'] . ' ' . $m['name'],
            'status'     => $newStatus,
            'old_end'    => $m['membership_end_date'],
            'new_end'    => $end,
            'old_status' => $m['membership_status'],
            'new_status' => $newStatus,
            'payments'   => count($list),
        ];
    }
    return [$diff, $dupes];
}

[$diff, $dupes] = buildDiff($pdo, $today);

// summary
$statusChanges = count(array_filter($diff, fn($d) => $d['old_status'] !== $d['new_status']));
$earlier = count(array_filter($diff, fn($d) => $d['old_end'] !== null && $d['new_end'] < $d['old_end']));
$future = array_values(array_filter(array_column($diff, 'new_end'), fn($e) => $e >= $today));
sort($future);
$monthsAhead = fn($d) => round((strtotime($d) - strtotime($today)) / 86400 / 30.44, 1);
$over3 = array_values(array_filter($diff, fn($d) => $d['new_end'] > date('Y-m-d', strtotime($today . ' +3 months'))));
$summary = [
    'members_changed'        => count($diff),
    'status_changes'         => $statusChanges,
    'end_moved_earlier'      => $earlier,
    'same_day_dupes_dropped' => $dupes,
    'future_ends'            => count($future),
    'median_future_end'      => $future ? $future[intdiv(count($future), 2)] : null,
    'max_end'                => $future ? end($future) : null,
    'over_3_months_ahead'    => count($over3),
];

if (!$APPLY && !$diff) {
    echo "DRY RUN — no changes needed (already applied?). Existing diff file left untouched.\n";
    exit(0);
}
if (!$APPLY) {
    $fh = fopen($csv, 'w');
    fputcsv($fh, ['member_id', 'member', 'status', 'old_end', 'new_end', 'old_status', 'new_status', 'plan_payments']);
    foreach ($diff as $d) fputcsv($fh, array_values($d));
    fclose($fh);
    echo "DRY RUN — nothing written to the database.\nDiff: " . realpath($csv) . "\n";
    echo json_encode($summary, JSON_PRETTY_PRINT) . "\n";
    foreach (array_slice($over3, 0, 20) as $d) echo "  >3mo: {$d['member']} {$d['old_status']} {$d['old_end']} -> {$d['new_end']} ({$monthsAhead($d['new_end'])} mo, {$d['payments']} payments)\n";
    exit(0);
}

try {
    $pdo->beginTransaction();
    $upd = $pdo->prepare("UPDATE members SET membership_end_date = :end, next_payment_due = :due, membership_status = :st WHERE member_id = :mid");
    foreach ($diff as $d) {
        $upd->execute([':end' => $d['new_end'], ':due' => $d['new_end'], ':st' => $d['new_status'], ':mid' => $d['member_id']]);
    }
    $pdo->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, old_data, new_data, ip_address, user_agent)
                   VALUES (NULL, 'BACKFILL_MEMBERSHIP_END_DATES', 'members', NULL, :old, :new, 'CLI', :ua)")
        ->execute([
            ':old' => json_encode(['note' => 'membership_end_date covered only the first term; renewals were not applied']),
            ':new' => json_encode($summary + ['rule' => 'extend from later of (running end, payment date) by plan duration_months; Expired->Active if end >= today', 'diff_file' => '_db_backups/end_date_backfill_diff.csv']),
            ':ua'  => 'migrations/2026_09_backfill_membership_end_dates.php',
        ]);
    $pdo->commit();
    echo "APPLIED.\n" . json_encode($summary, JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Rolled back: " . $e->getMessage() . "\n");
    exit(1);
}
