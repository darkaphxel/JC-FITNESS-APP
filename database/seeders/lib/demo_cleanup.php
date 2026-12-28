<?php
// ============================================================
// JC Fitness demo seeder — schema, backup and cleanup routines
// Shared by seed_demo.php (before seeding) and remove_demo.php (after the defense).
// ============================================================

require_once JC_ROOT . '/includes/registration_pdf.php';   // JC_MEMBER_DOCS_DIR, jcIsMemberDocName()
require_once JC_ROOT . '/includes/payment_proofs.php';     // JC_PROOF_DIR

/** Adds is_demo TINYINT(1) DEFAULT 0 (+ an index) to every table the seeder writes. DDL: run outside transactions. */
function demoEnsureColumns(): void {
    foreach (DEMO_TABLES as $t) {
        $has = scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'is_demo'", [$t]);
        if (!$has) {
            db()->exec("ALTER TABLE `$t` ADD COLUMN `is_demo` TINYINT(1) NOT NULL DEFAULT 0, ADD INDEX `idx_{$t}_is_demo` (`is_demo`)");
            out("  + {$t}.is_demo");
        }
    }
}

/** Full mysqldump + a copy of the stored documents/uploads. Returns the dump path. */
function demoBackup(): string {
    $stamp = date('Ymd_His');
    $dir   = JC_ROOT . '/backups';
    $dump  = "$dir/pre_seed_{$stamp}.sql";
    $bin   = 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
    if (!is_file($bin)) $bin = 'mysqldump';
    $cmd = sprintf('"%s" -h %s -u %s %s --default-character-set=utf8mb4 --single-transaction --routines --triggers --events --hex-blob --result-file="%s" %s 2>&1',
        $bin, DB_HOST, DB_USER, DB_PASS !== '' ? '-p' . escapeshellarg(DB_PASS) : '', $dump, DB_NAME);
    exec('cmd /c "' . $cmd . '"', $o, $rc);
    if ($rc !== 0 || !is_file($dump) || filesize($dump) < 10000) {
        throw new RuntimeException("mysqldump failed (rc=$rc): " . implode("\n", $o) . (is_file($dump) ? "\n" . substr((string)file_get_contents($dump), 0, 400) : ''));
    }
    out(sprintf('  database  → backups/%s (%.1f MB)', basename($dump), filesize($dump) / 1048576));

    // Files: uploads/ + storage documents (demo PDFs and proofs are skipped — the seeder regenerates them)
    $hasDemo = (bool)scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'is_demo'");
    $demoIds = $hasDemo ? array_flip(array_map('intval', array_column(rows("SELECT member_id FROM members WHERE is_demo = 1"), 'member_id'))) : [];
    $demoProofs = $hasDemo ? array_flip(array_map(fn($p) => basename($p), array_column(rows("SELECT proof_of_payment FROM payments WHERE is_demo = 1 AND proof_of_payment IS NOT NULL"), 'proof_of_payment'))) : [];
    $filesDir = "$dir/pre_seed_{$stamp}_files";
    $n = 0; $bytes = 0;
    foreach (['uploads', 'storage/member_docs', 'storage/proofs', 'storage/debug'] as $rel) {
        $src = JC_ROOT . '/' . $rel;
        if (!is_dir($src)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $relPath = substr($f->getPathname(), strlen(JC_ROOT) + 1);
            if ($rel === 'storage/member_docs' && preg_match('#member_docs[\\\\/](\d+)[\\\\/]#', $relPath, $m) && isset($demoIds[(int)$m[1]])) continue;
            if ($rel === 'storage/proofs' && isset($demoProofs[basename($relPath)])) continue;
            $dst = "$filesDir/$relPath";
            if (!is_dir(dirname($dst))) mkdir(dirname($dst), 0750, true);
            copy($f->getPathname(), $dst);
            $n++; $bytes += $f->getSize();
        }
    }
    out(sprintf('  files     → backups/%s (%d files, %.1f MB)', basename($filesDir), $n, $bytes / 1048576));
    return $dump;
}

function demoRmTree(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** DELETE in chunks (keeps undo logs small on XAMPP's 16 MB buffer pool). */
function demoChunkDelete(string $table, string $where, array $params = [], int $chunk = 20000): int {
    $total = 0;
    do { $n = exec_sql("DELETE FROM `$table` WHERE $where LIMIT $chunk", $params); $total += $n; } while ($n === $chunk);
    return $total;
}

function demoIdList(array $ids): string { return $ids ? implode(',', array_map('intval', $ids)) : '0'; }

/**
 * Removes every is_demo row (children first), the demo PDFs and proof files.
 * $keepTrainers = true (seed re-runs): the 10 demo trainers stay — they are refreshed in place —
 * so kept members' links to them survive. remove_demo.php passes false.
 * Returns counts per table.
 */
function demoRemove(bool $keepTrainers): array {
    $c = [];
    $dm  = array_map('intval', array_column(rows("SELECT member_id FROM members WHERE is_demo = 1"), 'member_id'));
    $ids = demoIdList($dm);
    $dt  = $keepTrainers ? [] : array_map('intval', array_column(rows("SELECT trainer_id FROM trainers WHERE is_demo = 1"), 'trainer_id'));
    $tids = demoIdList($dt);
    $dtu = $keepTrainers ? [] : array_map('intval', array_column(rows("SELECT user_id FROM trainers WHERE is_demo = 1"), 'user_id'));
    $proofs = array_column(rows("SELECT proof_of_payment FROM payments WHERE is_demo = 1 AND proof_of_payment IS NOT NULL"), 'proof_of_payment');

    // Published testimonials point at demo ratings: keep the quote, drop the link (re-pointed after re-seeding)
    $c['homepage_testimonials (unlinked)'] = exec_sql("UPDATE homepage_testimonials SET rating_id = NULL
        WHERE rating_id IN (SELECT rating_id FROM session_ratings WHERE is_demo = 1 OR member_id IN ($ids) OR trainer_id IN ($tids))")
        + exec_sql("UPDATE homepage_testimonials SET gym_sentiment_id = NULL
        WHERE gym_sentiment_id IN (SELECT gym_sentiment_id FROM gym_sentiment WHERE is_demo = 1 OR member_id IN ($ids))");
    if ($dt) exec_sql("UPDATE homepage_testimonials SET trainer_id = NULL WHERE trainer_id IN ($tids)");

    // RESTRICT children first
    $c['session_ratings'] = exec_sql("DELETE FROM session_ratings WHERE is_demo = 1 OR member_id IN ($ids) OR trainer_id IN ($tids)");
    $c['gym_sentiment']   = exec_sql("DELETE FROM gym_sentiment WHERE is_demo = 1 OR member_id IN ($ids)");
    $c['notifications']   = demoChunkDelete('notifications', 'is_demo = 1');
    $c['attendance_logs'] = demoChunkDelete('attendance_logs', 'is_demo = 1');
    $c['trainer_assignment_log'] = exec_sql("DELETE FROM trainer_assignment_log WHERE is_demo = 1 OR member_id IN ($ids)");
    $c['payments']        = demoChunkDelete('payments', "is_demo = 1 OR member_id IN ($ids)");
    $c['sessions']        = demoChunkDelete('sessions', "is_demo = 1 OR member_id IN ($ids)");
    $c['ai_feedback_summaries'] = exec_sql("DELETE FROM ai_feedback_summaries WHERE is_demo = 1");
    $c['trainer_capacity'] = exec_sql("DELETE FROM trainer_capacity WHERE is_demo = 1");
    $c['trainer_performance_snapshots'] = exec_sql("DELETE FROM trainer_performance_snapshots WHERE is_demo = 1");
    $c['trainer_ratings'] = exec_sql("DELETE FROM trainer_ratings WHERE is_demo = 1");
    // members cascade: workout programs/days/exercises/cycles/status, health declarations, terms, guardians, logs
    $c['members'] = exec_sql("DELETE FROM members WHERE is_demo = 1");
    $c['users (members)'] = exec_sql("DELETE FROM users WHERE is_demo = 1 AND role_id = 4");

    if ($dt) {
        // Kept members' rows that point at a demo trainer: the trainer is going away
        exec_sql("UPDATE sessions SET created_by = NULL WHERE created_by IN (" . demoIdList($dtu) . ")");
        exec_sql("UPDATE members SET assignment_status = 'TBA', last_assignment_note = 'Trainer removed with the demo data'
                  WHERE primary_trainer_id IN ($tids)");
        exec_sql("UPDATE trainer_assignment_log SET performed_by = (SELECT MIN(user_id) FROM users WHERE role_id = 1) WHERE performed_by IN (" . demoIdList($dtu) . ")");
        $c['trainer_ratings'] += exec_sql("DELETE FROM trainer_ratings WHERE trainer_id IN ($tids)");
        $c['trainers'] = exec_sql("DELETE FROM trainers WHERE is_demo = 1");   // cascades availability, specs, capacity, snapshots, chats
        $c['users (trainers)'] = exec_sql("DELETE FROM users WHERE is_demo = 1");
    }

    // Files: the demo members' contract PDFs and the demo payment proofs
    $files = 0;
    foreach ($dm as $mid) { if (is_dir(JC_MEMBER_DOCS_DIR . "/$mid")) { demoRmTree(JC_MEMBER_DOCS_DIR . "/$mid"); $files++; } }
    foreach ($proofs as $p) { $f = jcPaymentProofFile($p); if ($f) { @unlink($f); $files++; } }
    $c['files removed'] = $files;
    demoResetAutoIncrements();
    return $c;
}

/** AUTO_INCREMENT back to MAX(id)+1 so a re-seed gets the same ids. */
function demoResetAutoIncrements(): void {
    $pk = ['users' => 'user_id', 'members' => 'member_id', 'payments' => 'payment_id', 'sessions' => 'session_id',
           'session_ratings' => 'rating_id', 'gym_sentiment' => 'gym_sentiment_id', 'attendance_logs' => 'log_id',
           'notifications' => 'notification_id', 'member_health_declarations' => 'declaration_id',
           'member_terms_acceptances' => 'acceptance_id', 'member_guardians' => 'guardian_id', 'trainer_assignment_log' => 'log_id',
           'workout_programs' => 'program_id', 'workout_days' => 'day_id', 'workout_exercises' => 'workout_exercise_id',
           'member_workout_cycles' => 'cycle_id', 'member_workout_status' => 'status_id', 'trainers' => 'trainer_id',
           'trainer_capacity' => 'capacity_id', 'ai_feedback_summaries' => 'summary_id', 'trainer_ratings' => 'rating_id',
           'trainer_performance_snapshots' => 'snapshot_id', 'audit_logs' => 'audit_id', 'email_queue' => 'email_id'];
    foreach ($pk as $t => $col) {
        $next = (int)scalar("SELECT COALESCE(MAX(`$col`), 0) + 1 FROM `$t`");
        db()->exec("ALTER TABLE `$t` AUTO_INCREMENT = $next");
    }
}

/**
 * One-time cleanup of the pre-demo data (idempotent: on a re-run it only finds what was
 * added since). Keeps the PM, the BAs, KEEP_MEMBER_EMAIL with all of its data, and every
 * config/content table. Step A runs before the demo trainers exist; step B after.
 */
function demoLegacyCleanupMembers(array $keptMemberIds): array {
    $c = [];
    $kept = demoIdList($keptMemberIds);
    $del  = array_map('intval', array_column(rows("SELECT member_id FROM members WHERE is_demo = 0 AND member_id NOT IN ($kept)"), 'member_id'));
    $delUsers = array_map('intval', array_column(rows("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id
        WHERE r.role_name = 'member' AND u.is_demo = 0 AND u.user_id NOT IN (SELECT user_id FROM members WHERE member_id IN ($kept))"), 'user_id'));
    $ids = demoIdList($del); $uids = demoIdList($delUsers);

    // Published testimonials pointing at ratings that are about to go: keep the quote, re-point later
    exec_sql("UPDATE homepage_testimonials SET rating_id = NULL WHERE rating_id IN (SELECT rating_id FROM session_ratings WHERE member_id IN ($ids))");
    exec_sql("UPDATE homepage_testimonials SET gym_sentiment_id = NULL WHERE gym_sentiment_id IN (SELECT gym_sentiment_id FROM gym_sentiment WHERE member_id IN ($ids))");

    $c['session_ratings'] = exec_sql("DELETE FROM session_ratings WHERE member_id IN ($ids)");
    $c['gym_sentiment']   = exec_sql("DELETE FROM gym_sentiment WHERE member_id IN ($ids)");
    // RESTRICT references to the users being deleted, held by kept rows
    exec_sql("UPDATE payments SET processed_by = NULL WHERE processed_by IN ($uids)");
    exec_sql("UPDATE payments SET created_by = NULL WHERE created_by IN ($uids)");
    exec_sql("UPDATE payments SET verified_by = NULL WHERE verified_by IN ($uids)");
    exec_sql("UPDATE users SET created_by = NULL WHERE created_by IN ($uids)");
    exec_sql("UPDATE sessions SET created_by = NULL WHERE created_by IN ($uids) AND member_id NOT IN ($ids)");
    exec_sql("UPDATE trainer_assignment_log SET performed_by = (SELECT MIN(user_id) FROM users WHERE role_id = 1)
              WHERE performed_by IN ($uids) AND member_id NOT IN ($ids)");
    $c['attendance_logs'] = demoChunkDelete('attendance_logs', "member_id IN ($ids)");
    $c['payments']        = demoChunkDelete('payments', "member_id IN ($ids)");
    $c['sessions']        = demoChunkDelete('sessions', "member_id IN ($ids)");
    $c['notifications']   = demoChunkDelete('notifications', "user_id IN ($uids)");
    $c['members']         = exec_sql("DELETE FROM members WHERE member_id IN ($ids)");   // cascades the rest
    $c['users']           = exec_sql("DELETE FROM users WHERE user_id IN ($uids)");
    foreach ($del as $mid) if (is_dir(JC_MEMBER_DOCS_DIR . "/$mid")) demoRmTree(JC_MEMBER_DOCS_DIR . "/$mid");
    return $c;
}

/**
 * Step B: the old trainers. Every kept member's row that points at an old trainer is
 * re-pointed to a demo trainer (same first name when there is one, else one of the same
 * branch), so that member keeps all of its data; published testimonials likewise.
 * $demo: [['trainer_id','user_id','first','branch'], …]
 */
function demoLegacyCleanupTrainers(array $keptMemberIds, array $demo): array {
    $c = [];
    $legacy = rows("SELECT t.trainer_id, t.user_id, t.branch_id, u.first_name FROM trainers t JOIN users u ON u.user_id = t.user_id WHERE t.is_demo = 0");
    if (!$legacy) return $c;
    $byFirst = []; $byBranch = [];
    foreach ($demo as $d) { $byFirst[strtolower($d['first'])] = $d; $byBranch[$d['branch']][] = $d; }
    $map = [];   // legacy trainer_id => demo row
    foreach ($legacy as $i => $l) {
        $map[(int)$l['trainer_id']] = $byFirst[strtolower(html_entity_decode($l['first_name']))]
            ?? $byBranch[(int)$l['branch_id']][$i % count($byBranch[(int)$l['branch_id']] ?? [1])] ?? $demo[$i % count($demo)];
    }
    $kept = demoIdList($keptMemberIds);
    $userMap = [];
    foreach ($legacy as $l) $userMap[(int)$l['user_id']] = (int)$map[(int)$l['trainer_id']]['user_id'];

    // Sessions of kept members, one at a time: a demo trainer may already hold that exact slot
    foreach (rows("SELECT session_id, trainer_id, session_date, start_time, created_by FROM sessions
                   WHERE member_id IN ($kept) AND trainer_id IN (" . demoIdList(array_keys($map)) . ")") as $s) {
        $cands = array_merge([$map[(int)$s['trainer_id']]], $byBranch[(int)$map[(int)$s['trainer_id']]['branch']] ?? [], $demo);
        foreach ($cands as $d) {
            $busy = scalar("SELECT 1 FROM sessions WHERE trainer_id = ? AND session_date = ? AND start_time = ?", [$d['trainer_id'], $s['session_date'], $s['start_time']]);
            if (!$busy) {
                exec_sql("UPDATE sessions SET trainer_id = ?, created_by = COALESCE(?, created_by) WHERE session_id = ?",
                         [$d['trainer_id'], $userMap[(int)$s['created_by']] ?? null, $s['session_id']]);
                break;
            }
        }
    }
    exec_sql("UPDATE session_ratings sr JOIN sessions s ON s.session_id = sr.session_id SET sr.trainer_id = s.trainer_id
              WHERE sr.member_id IN ($kept) AND s.trainer_id IS NOT NULL");
    foreach ($map as $old => $d) {
        $new = (int)$d['trainer_id'];
        exec_sql("UPDATE members SET primary_trainer_id = ? WHERE primary_trainer_id = ? AND member_id IN ($kept)", [$new, $old]);
        exec_sql("UPDATE workout_programs SET trainer_id = ? WHERE trainer_id = ? AND member_id IN ($kept)", [$new, $old]);
        exec_sql("UPDATE workout_schedule SET trainer_id = ? WHERE trainer_id = ? AND member_id IN ($kept)", [$new, $old]);
        exec_sql("UPDATE trainer_assignment_log SET old_trainer_id = ? WHERE old_trainer_id = ? AND member_id IN ($kept)", [$new, $old]);
        exec_sql("UPDATE trainer_assignment_log SET new_trainer_id = ? WHERE new_trainer_id = ? AND member_id IN ($kept)", [$new, $old]);
        exec_sql("UPDATE IGNORE conversations SET trainer_id = ? WHERE trainer_id = ? AND member_id IN ($kept)", [$new, $old]);
        exec_sql("UPDATE homepage_testimonials SET trainer_id = ? WHERE trainer_id = ?", [$new, $old]);
    }
    foreach ($userMap as $oldU => $newU) {
        exec_sql("UPDATE chat_messages cm JOIN conversations cv ON cv.conversation_id = cm.conversation_id
                  SET cm.sender_user_id = ? WHERE cm.sender_user_id = ? AND cv.member_id IN ($kept)", [$newU, $oldU]);
        exec_sql("UPDATE sessions SET created_by = ? WHERE created_by = ?", [$newU, $oldU]);
        exec_sql("UPDATE trainer_assignment_log SET performed_by = ? WHERE performed_by = ?", [$newU, $oldU]);
        exec_sql("UPDATE payments SET processed_by = NULL WHERE processed_by = ?", [$oldU]);
        exec_sql("UPDATE payments SET created_by = NULL WHERE created_by = ?", [$oldU]);
        exec_sql("UPDATE payments SET verified_by = NULL WHERE verified_by = ?", [$oldU]);
        exec_sql("UPDATE users SET created_by = NULL WHERE created_by = ?", [$oldU]);
    }
    $lt = demoIdList(array_keys($map));
    $lu = demoIdList(array_keys($userMap));
    // Anything still tied to an old trainer belongs to no kept member
    $c['session_ratings'] = exec_sql("DELETE FROM session_ratings WHERE trainer_id IN ($lt)");
    $c['trainer_ratings'] = exec_sql("DELETE FROM trainer_ratings WHERE trainer_id IN ($lt)");
    $c['announcements by trainers'] = exec_sql("DELETE FROM announcements WHERE created_by IN ($lu)");
    $c['trainers'] = exec_sql("DELETE FROM trainers WHERE trainer_id IN ($lt)");   // cascades availability, specs, capacity, snapshots, summaries
    $c['users']    = exec_sql("DELETE FROM users WHERE user_id IN ($lu)");
    return $c;
}

/** Logs, tokens, queues, sessions, venue test bookings, cash on kept rows, staff notifications about removed people. */
function demoLegacyCleanupMisc(array $keptMemberIds): array {
    $c = [];
    $kept = demoIdList($keptMemberIds);
    $c['audit_logs']        = demoChunkDelete('audit_logs', '1=1');
    $c['login_attempts']    = exec_sql("DELETE FROM login_attempts");
    $c['email_queue']       = exec_sql("DELETE FROM email_queue");
    $c['trusted_devices']   = exec_sql("DELETE FROM trusted_devices");
    $c['payment_audit_logs'] = exec_sql("DELETE FROM payment_audit_logs");
    $c['reset/2FA tokens']  = exec_sql("UPDATE users SET password_reset_token = NULL, password_reset_expires = NULL,
                                        two_factor_code = NULL, two_factor_expires = NULL
                                        WHERE password_reset_token IS NOT NULL OR two_factor_code IS NOT NULL");
    $c['members_primary_trainer_backfill_backup'] = exec_sql("DELETE FROM members_primary_trainer_backfill_backup");
    // Staff bell items about members/trainers/payments that no longer exist (announcement + inquiry items stay)
    $c['staff notifications'] = exec_sql("DELETE n FROM notifications n JOIN users u ON u.user_id = n.user_id
        WHERE u.role_id IN (1, 2) AND n.is_demo = 0 AND COALESCE(n.reference_type, '') NOT IN ('announcement', 'inquiry')");
    // The venue bookings on file were cancelled test entries; they go with their rental payments
    $c['rental payments'] = exec_sql("DELETE p FROM payments p JOIN venue_bookings vb ON vb.booking_id = p.venue_booking_id
                                      WHERE p.payment_category = 'Rental' AND vb.status = 'Cancelled' AND p.is_demo = 0");
    $c['venue_bookings']  = exec_sql("DELETE FROM venue_bookings WHERE status = 'Cancelled'");
    // The gym is cashless: a kept member's old front-desk Cash rows become Debit Card (listed in SEEDING_NOTES.md)
    $c['cash → debit card'] = exec_sql("UPDATE payments SET payment_method = 'Debit Card' WHERE payment_method = 'Cash' AND member_id IN ($kept)");
    // Generated summaries describe reviews that are gone; regenerated after seeding
    $c['ai_feedback_summaries'] = exec_sql("DELETE FROM ai_feedback_summaries WHERE is_demo = 0");
    // PHP login sessions
    $n = 0;
    $path = ini_get('session.save_path') ?: 'C:\\xampp\\tmp';
    $path = preg_replace('/^\d+;/', '', $path);
    foreach (glob(rtrim($path, '\\/') . '/sess_*') ?: [] as $f) { if (@unlink($f)) $n++; }
    $c['php session files'] = $n;
    // Old logs
    foreach (['storage/mail_worker.log'] as $rel) { if (is_file(JC_ROOT . "/$rel") && @unlink(JC_ROOT . "/$rel")) $c['log files'] = ($c['log files'] ?? 0) + 1; }
    return $c;
}

/** Files that no DB row references (member PDFs, proofs, profile photos, chat attachments, debug PDFs). */
function demoSweepOrphanFiles(): array {
    $c = ['member_docs' => 0, 'proofs' => 0, 'profile_photos' => 0, 'chat_attachments' => 0, 'debug' => 0];
    $members = array_flip(array_map('intval', array_column(rows("SELECT member_id FROM members"), 'member_id')));
    foreach (glob(JC_MEMBER_DOCS_DIR . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        if (!isset($members[(int)basename($d)]) || !ctype_digit(basename($d))) { demoRmTree($d); $c['member_docs']++; }
    }
    $proofRefs = array_flip(array_column(rows("SELECT proof_of_payment FROM payments WHERE proof_of_payment IS NOT NULL"), 'proof_of_payment'));
    foreach (glob(JC_PROOF_DIR . '/*') ?: [] as $f) {
        if (is_file($f) && !isset($proofRefs['proofs/' . basename($f)])) { @unlink($f); $c['proofs']++; }
    }
    $photoRefs = array_flip(array_column(rows("SELECT profile_photo FROM users WHERE profile_photo IS NOT NULL"), 'profile_photo'));
    foreach (glob(JC_ROOT . '/uploads/profile_photos/*/*') ?: [] as $f) {
        $rel = 'uploads/profile_photos/' . basename(dirname($f)) . '/' . basename($f);
        if (is_file($f) && !isset($photoRefs[$rel])) { @unlink($f); $c['profile_photos']++; }
    }
    $chatRefs = array_flip(array_column(rows("SELECT attachment_path FROM chat_messages WHERE attachment_path IS NOT NULL"), 'attachment_path'));
    foreach (glob(JC_ROOT . '/uploads/chat_attachments/*') ?: [] as $f) {
        if (is_file($f) && !isset($chatRefs['uploads/chat_attachments/' . basename($f)])) { @unlink($f); $c['chat_attachments']++; }
    }
    foreach (glob(JC_ROOT . '/storage/debug/*') ?: [] as $f) { if (is_file($f) && @unlink($f)) $c['debug']++; }
    return $c;
}

function demoPrintCounts(array $c): void {
    foreach ($c as $k => $v) if ($v) out(sprintf('  %-40s %s', $k, number_format((int)$v)));
}
