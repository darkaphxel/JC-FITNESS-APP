<?php
// ============================================================
// JC Fitness — remove the demo data (after the defense)
//
//   C:\xampp\php\php.exe database\seeders\remove_demo.php
//   options: --skip-backup     don't dump the database first (not recommended)
//            --drop-columns    also drop the is_demo columns afterwards
//
// Deletes every is_demo row and its dependents (children first: ratings,
// notifications, attendance, payments, sessions, then members/users, then the
// 10 demo trainers), the demo members' contract PDFs and the demo payment
// proofs. Kept data stays: the PM, the BAs, Dark Aphxel, config and content.
// Dark Aphxel's links to the demo trainers go with them (its sessions keep their
// dates but lose the trainer; its ratings of demo trainers are removed).
// ============================================================

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/demo_cleanup.php';

$OPT = getopt('', ['skip-backup', 'drop-columns']);
out('JC Fitness — remove demo data');

$hasCol = (int)scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'is_demo'");
if (!$hasCol) { out('No is_demo columns — nothing to remove.'); exit(0); }

$before = [
    'demo members'  => (int)scalar("SELECT COUNT(*) FROM members WHERE is_demo = 1"),
    'demo trainers' => (int)scalar("SELECT COUNT(*) FROM trainers WHERE is_demo = 1"),
    'demo payments' => (int)scalar("SELECT COUNT(*) FROM payments WHERE is_demo = 1"),
];
out('Found: ' . json_encode($before));

if (!isset($OPT['skip-backup'])) { step('Backup'); demoBackup(); }
step('Removing demo rows and files');
demoPrintCounts(demoRemove(false));
step('Orphaned files');
demoPrintCounts(demoSweepOrphanFiles());

if (isset($OPT['drop-columns'])) {
    step('Dropping is_demo columns');
    foreach (DEMO_TABLES as $t) {
        if (scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'is_demo'", [$t])) {
            db()->exec("ALTER TABLE `$t` DROP INDEX `idx_{$t}_is_demo`, DROP COLUMN `is_demo`");
            out("  - {$t}.is_demo");
        }
    }
}

step('What is left');
foreach (rows("SELECT r.role_name, COUNT(*) AS n FROM users u JOIN roles r ON r.role_id = u.role_id GROUP BY r.role_name ORDER BY r.role_id") as $x) {
    out(sprintf('  %-18s %d', $x['role_name'], $x['n']));
}
$left = isset($OPT['drop-columns']) ? 0 : (int)scalar("SELECT (SELECT COUNT(*) FROM members WHERE is_demo = 1) + (SELECT COUNT(*) FROM trainers WHERE is_demo = 1)
                                                         + (SELECT COUNT(*) FROM payments WHERE is_demo = 1) + (SELECT COUNT(*) FROM attendance_logs WHERE is_demo = 1)");
out($left === 0 ? 'Done — no demo rows remain.' : "WARNING: $left demo rows remain.");
exit($left === 0 ? 0 : 1);
