<?php
// ============================================================
// JC Fitness — Data import: writing, status, undo
// (validation, files and templates: includes/data_import.php)
//
//   jcImportStart()   one import_batches row (status running); the rows the
//                     check rejected are recorded as skipped right away
//   jcImportChunk()   the next JC_IMPORT_CHUNK rows in ONE transaction, with
//                     the import_batch_rows that record them — so progress is
//                     exactly what was committed. Any database error rolls the
//                     chunk back and jcImportFail() removes the earlier chunks
//                     too: a failure never leaves half a file imported.
//   jcImportFinish()  counts, status completed, activity log, work folder deleted
//   jcImportUndo()    removes exactly one batch (+ restores what it updated),
//                     refused while later batches or app activity depend on it
//
// Imported rows look like the app's own: same columns, statuses, formats and
// password hashing, is_demo = 0, plus import_batch_id. Imports are silent: no
// emails, no notifications (the trainer-assignment trigger's are removed).
// Membership dates/status of migrated members come from their payments
// through jcImportRecomputeMembership() — the app's renewal and expiry rules.
// ============================================================

require_once __DIR__ . '/data_import.php';

// ─────────────────────────────────────────────────────────────
// Batches
// ─────────────────────────────────────────────────────────────

/** A batch of $branchId (or any branch when null), with who ran / undid it. */
function jcImportBatch(int $batchId, ?int $branchId = null): ?array {
    $q = Database::getInstance()->query("SELECT b.*, CONCAT(u.first_name, ' ', u.last_name) AS ran_by, CONCAT(x.first_name, ' ', x.last_name) AS undone_by_name
                                         FROM import_batches b
                                         LEFT JOIN users u ON u.user_id = b.created_by
                                         LEFT JOIN users x ON x.user_id = b.undone_by
                                         WHERE b.batch_id = :id" . ($branchId !== null ? ' AND b.branch_id = :b' : ''))->bind(':id', $batchId);
    if ($branchId !== null) $q->bind(':b', $branchId);
    $b = $q->single();
    return $b ?: null;
}

/** Every batch of a branch, newest first. */
function jcImportBatches(int $branchId): array {
    return Database::getInstance()->query("SELECT b.*, CONCAT(u.first_name, ' ', u.last_name) AS ran_by, CONCAT(x.first_name, ' ', x.last_name) AS undone_by_name
                                           FROM import_batches b
                                           LEFT JOIN users u ON u.user_id = b.created_by
                                           LEFT JOIN users x ON x.user_id = b.undone_by
                                           WHERE b.branch_id = :b ORDER BY b.batch_id DESC")->bind(':b', $branchId)->resultSet();
}

/** completed | running | interrupted (running, idle 15+ min) | failed | undone */
function jcImportBatchState(array $b): string {
    if ($b['status'] !== 'running') return $b['status'];
    $last = strtotime($b['last_activity_at'] ?: $b['started_at']);
    return $last < time() - JC_IMPORT_STALE_MINUTES * 60 ? 'interrupted' : 'running';
}

function jcImportBatchTitle(array $b): string {
    return '#' . (int)$b['batch_id'] . ' ' . (jcImportTypes()[$b['import_type']]['label'] ?? $b['import_type'])
         . ' (' . date('M j, Y g:i A', strtotime($b['started_at'])) . ')';
}

/** Indexes (into plan rows) of the rows the import will process, in file order. */
function jcImportQueue(array $plan): array {
    $q = [];
    foreach ($plan['rows'] as $i => $r) if ($r['status'] !== 'error' && $r['action']) $q[] = $i;
    return $q;
}

/** Row number => original cells, from the upload's rows.json. */
function jcImportCellsByRow(array $work): array {
    $f = jcImportReadJson($work['dir'] . '/rows.json');
    $out = [];
    foreach ($f['rows'] ?? [] as $r) $out[(int)$r['n']] = $r['c'];
    return $out;
}

function jcImportRecordRow(int $batchId, int $rowNo, string $outcome, ?int $entityId, ?int $memberId, string $label, string $message, ?array $old = null, ?array $raw = null): void {
    Database::getInstance()->query("INSERT INTO import_batch_rows (batch_id, row_no, outcome, entity_id, member_id, label, message, old_data, raw_data)
                                    VALUES (:b, :n, :o, :e, :m, :l, :msg, :old, :raw)")
        ->bind(':b', $batchId)->bind(':n', $rowNo)->bind(':o', $outcome)->bind(':e', $entityId)->bind(':m', $memberId)
        ->bind(':l', mb_substr($label, 0, 255))->bind(':msg', $message !== '' ? $message : null)
        ->bind(':old', $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null)
        ->bind(':raw', $raw !== null ? json_encode($raw, JSON_UNESCAPED_UNICODE) : null)
        ->execute();
}

/**
 * Creates the batch for a checked upload (idempotent: a second call for the same
 * upload returns the same batch). Rows with errors are recorded as skipped now.
 * Returns ['ok', 'message', 'batch'].
 */
function jcImportStart(array $work, int $uid, int $branchId): array {
    $db = Database::getInstance();
    $plan = jcImportReadJson($work['dir'] . '/plan.json');
    if (!$plan) return ['ok' => false, 'message' => 'Check the file first (Review step).'];
    if (!empty($work['meta']['batch_id']) && ($b = jcImportBatch((int)$work['meta']['batch_id'], $branchId))) {
        return ['ok' => true, 'message' => '', 'batch' => $b];
    }
    $sum = $plan['summary'];
    if (($sum['insert'] + $sum['update']) === 0) {
        return ['ok' => false, 'message' => 'There is nothing to import — every row has an error or is already in the system.'];
    }
    $cells = jcImportCellsByRow($work);
    $meta = $work['meta'];
    try {
        $db->beginTransaction();
        $db->query("INSERT INTO import_batches (import_type, file_name, file_size, branch_id, created_by, status, total_rows, valid_rows, warning_rows, error_rows,
                                                options, started_at, last_activity_at)
                    VALUES (:t, :f, :s, :b, :u, 'running', :tot, :v, :w, :e, :o, NOW(), NOW())")
           ->bind(':t', $plan['type'])->bind(':f', mb_substr((string)$meta['file_name'], 0, 255))->bind(':s', (int)$meta['file_size'])
           ->bind(':b', $branchId)->bind(':u', $uid)->bind(':tot', (int)$sum['total'])->bind(':v', (int)$sum['valid'])
           ->bind(':w', (int)$sum['warning'])->bind(':e', (int)$sum['error'])
           ->bind(':o', json_encode(['map' => $plan['map'], 'headers' => $meta['headers'] ?? [], 'existing' => $plan['opts']['existing'] ?? 'skip',
                                     'sheet' => $meta['sheet'] ?? null]
                                    + ($plan['type'] === 'sales' ? ['txmap' => $plan['opts']['txmap'] ?? [], 'pt_days' => $plan['opts']['pt_days'] ?? null] : []), JSON_UNESCAPED_UNICODE))
           ->execute();
        $batchId = (int)$db->lastInsertId();
        foreach ($plan['rows'] as $r) {
            if ($r['status'] !== 'error') continue;
            jcImportRecordRow($batchId, (int)$r['row'], 'skipped', null, null, jcImportRowLabel($plan['type'], $r), implode(' ', $r['errors']), null, $cells[(int)$r['row']] ?? []);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('jcImportStart: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could not start the import (database error). Nothing was saved.'];
    }
    $meta['batch_id'] = $batchId;
    jcImportWriteJson($work['dir'] . '/meta.json', $meta);
    return ['ok' => true, 'message' => '', 'batch' => jcImportBatch($batchId, $branchId)];
}

function jcImportRowLabel(string $type, array $r): string {
    $s = $r['show'] ?? [];
    return (string)($type === 'members' || $type === 'sales' ? ($s['name'] ?? '') : ($s['member'] ?? ''));
}

/**
 * Imports the next chunk. Returns ['ok', 'message', 'processed', 'total', 'done', 'slips' => [...]].
 * On a database error the whole batch is rolled back (jcImportFail) and ok = false.
 */
function jcImportChunk(array $batch, array $work, array &$ctx): array {
    $db = Database::getInstance();
    $plan = jcImportReadJson($work['dir'] . '/plan.json');
    if (!$plan) return ['ok' => false, 'message' => 'The checked file is no longer available. Upload it again.'];
    if ($batch['status'] !== 'running') return ['ok' => false, 'message' => 'This import is no longer running.'];
    $queue = jcImportQueue($plan);
    $lock = fopen($work['dir'] . '/run.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => false, 'busy' => true, 'message' => 'This import is already being processed — please wait.'];
    try {
        $recorded = (int)($db->query("SELECT COUNT(*) AS n FROM import_batch_rows WHERE batch_id = :b")->bind(':b', (int)$batch['batch_id'])->single()['n'] ?? 0);
        $done = max(0, $recorded - (int)$plan['summary']['error']);
        $total = count($queue);
        if ($done >= $total) return ['ok' => true, 'message' => '', 'processed' => $total, 'total' => $total, 'done' => true, 'slips' => []];
        $slice = array_slice($queue, $done, JC_IMPORT_CHUNK[$plan['type']] ?? 100);
        $cells = jcImportCellsByRow($work);
        $slips = [];
        $touched = [];
        @set_time_limit(300);
        $db->beginTransaction();
        $atRow = null;
        try {
            foreach ($slice as $qi) {
                $r = $plan['rows'][$qi];
                $atRow = (int)$r['row'];
                $res = jcImportApplyRow($plan['type'], $r, $batch, $ctx);
                $message = $res['message'] ?? implode(' ', array_merge($r['warnings'], $r['notes'] ?? []));
                jcImportRecordRow((int)$batch['batch_id'], (int)$r['row'], $res['outcome'], $res['entity_id'] ?? null, $res['member_id'] ?? null,
                                  $res['label'] ?? jcImportRowLabel($plan['type'], $r), $message, $res['old'] ?? null,
                                  $res['outcome'] === 'skipped' ? ($cells[(int)$r['row']] ?? []) : null);
                if (!empty($res['slip'])) $slips[] = $res['slip'];
                if ($res['outcome'] === 'inserted' && ($plan['type'] === 'payments' || !empty($res['recompute']))) $touched[(int)$res['member_id']] = true;
            }
            foreach (array_keys($touched) as $mid) jcImportRecomputeMembership($mid);
            $db->query("UPDATE import_batches SET last_activity_at = NOW() WHERE batch_id = :b")->bind(':b', (int)$batch['batch_id'])->execute();
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            error_log('jcImportChunk batch ' . $batch['batch_id'] . ' row ' . $atRow . ': ' . get_class($e) . ': ' . $e->getMessage());
            jcImportFail($batch, 'A database error stopped the import at row ' . $atRow . ' of the file.');
            return ['ok' => false, 'failed' => true, 'message' => 'The import stopped at row ' . $atRow . ' because of a database error, so nothing from this file was kept. Check that row and try again.'];
        }
        $processed = $done + count($slice);
        return ['ok' => true, 'message' => '', 'processed' => $processed, 'total' => $total, 'done' => $processed >= $total, 'slips' => $slips];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Counts, status completed, activity log entry. Returns the finished batch. */
function jcImportFinish(array $batch): array {
    $db = Database::getInstance();
    $id = (int)$batch['batch_id'];
    $c = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
    foreach ($db->query("SELECT outcome, COUNT(*) AS n FROM import_batch_rows WHERE batch_id = :b GROUP BY outcome")->bind(':b', $id)->resultSet() as $r) {
        $c[$r['outcome']] = (int)$r['n'];
    }
    $db->query("UPDATE import_batches SET status = 'completed', finished_at = NOW(), last_activity_at = NOW(),
                       inserted_count = :i, updated_count = :u, unchanged_count = :c, skipped_count = :s
                WHERE batch_id = :b AND status = 'running'")
       ->bind(':i', $c['inserted'])->bind(':u', $c['updated'])->bind(':c', $c['unchanged'])->bind(':s', $c['skipped'])->bind(':b', $id)->execute();
    if ($db->rowCount() > 0) {
        logActivity('DATA_IMPORT', 'import_batches', $id, null, ['type' => $batch['import_type'], 'file' => $batch['file_name'], 'rows' => (int)$batch['total_rows']] + $c);
    }
    return jcImportBatch($id) ?? $batch;
}

/** Rolls back everything a failed batch committed and marks it failed. */
function jcImportFail(array $batch, string $message): void {
    $db = Database::getInstance();
    $docs = [];
    try {
        $db->beginTransaction();
        $docs = jcImportRevert($batch);
        $db->query("UPDATE import_batches SET status = 'failed', error_message = :m, finished_at = NOW(),
                           inserted_count = 0, updated_count = 0, unchanged_count = 0, skipped_count = 0 WHERE batch_id = :b")
           ->bind(':m', $message . ' Everything it had imported was removed.')->bind(':b', (int)$batch['batch_id'])->execute();
        $db->commit();
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollback();
        error_log('jcImportFail batch ' . $batch['batch_id'] . ': ' . $e->getMessage());
        try {
            $db->query("UPDATE import_batches SET error_message = :m WHERE batch_id = :b")
               ->bind(':m', $message . ' Rolling it back also failed — use Undo on this batch.')->bind(':b', (int)$batch['batch_id'])->execute();
        } catch (Throwable $ignored) {}
        return;
    }
    jcImportDeleteMemberDocs($docs);
    try {
        logActivity('DATA_IMPORT_FAILED', 'import_batches', (int)$batch['batch_id'], null, ['type' => $batch['import_type'], 'file' => $batch['file_name'], 'error' => $message]);
    } catch (Throwable $ignored) {}
}

// ─────────────────────────────────────────────────────────────
// Writing one row
// ─────────────────────────────────────────────────────────────

/** Returns ['outcome' => inserted|updated|unchanged|skipped, 'entity_id', 'member_id', 'label', 'message', 'old', 'slip']. */
function jcImportApplyRow(string $type, array $r, array $batch, array &$ctx): array {
    $d = $r['data'];
    $warn = implode(' ', array_merge($r['warnings'], $r['notes'] ?? []));   // the batch's history keeps the notes too
    switch ($type) {
        case 'members':
            if ($r['action'] === 'skip' || $r['action'] === 'unchanged') {
                return ['outcome' => $r['action'] === 'skip' ? 'skipped' : 'unchanged', 'member_id' => $d['existing_id'], 'entity_id' => $d['existing_id'], 'message' => $warn];
            }
            return $r['action'] === 'update' ? jcImportUpdateMember($d, $ctx, $warn) : jcImportInsertMember($d, $batch, $ctx, $warn);
        case 'payments':    return jcImportInsertPayment($d, $batch, $ctx, $warn);
        case 'attendance':  return jcImportInsertAttendance($d, $batch, $ctx, $warn);
        case 'assignments':
            if ($r['action'] === 'unchanged') return ['outcome' => 'unchanged', 'member_id' => $d['member_id'], 'entity_id' => $d['member_id'], 'message' => $warn];
            return jcImportAssignTrainer($d, $batch, $ctx, $warn);
        case 'sales':
            if ($r['action'] === 'skip') return jcImportSkip($warn);
            return jcImportInsertSale($d, $batch, $ctx, $warn);
    }
    throw new InvalidArgumentException('Unknown import type');
}

function jcImportSkip(string $why, ?int $memberId = null): array {
    return ['outcome' => 'skipped', 'member_id' => $memberId, 'message' => $why];
}

/** "JC-KMRT-4821" — easy to read out at the front desk; changed on first login. */
function jcImportTempPassword(): string {
    $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ';
    $s = 'JC-';
    for ($i = 0; $i < 4; $i++) $s .= $letters[random_int(0, strlen($letters) - 1)];
    return $s . '-' . random_int(2000, 9999);
}

/** Same format approval uses (approveMember): RFID + time + 3 digits, unique. */
function jcImportNewRfid(): string {
    $db = Database::getInstance();
    do {
        $r = 'RFID' . time() . random_int(100, 999);
    } while ($db->query("SELECT 1 FROM members WHERE rfid_tag = :r")->bind(':r', $r)->single());
    return $r;
}

/** Same format staff payments use (baNewReceiptNumber), with the payment's year. */
function jcImportNewReceipt(string $date): string {
    $db = Database::getInstance();
    $year = substr($date, 0, 4);
    $tries = 0;
    do {
        $digits = ++$tries > 20 ? 6 : 5;
        $r = 'RCT-' . $year . '-' . str_pad((string)random_int(1, (int)str_repeat('9', $digits)), $digits, '0', STR_PAD_LEFT);
    } while ($db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $r)->single());
    return $r;
}

/**
 * A new member exactly as BA Add Member saves one (users + members, member code
 * MEM-<year joined>-NNNN, sanitize()d names, PASSWORD_DEFAULT hash), admitted
 * (approved_by/at + RFID) but with no paid period until payments are imported:
 * status Inactive. Temporary password + must_change_password; no email.
 */
function jcImportInsertMember(array $d, array $batch, array &$ctx, string $warn): array {
    $db = Database::getInstance();
    $uid = (int)$batch['created_by'];
    if ($d['email'] && $db->query("SELECT 1 FROM users WHERE email = :e")->bind(':e', $d['email'])->single()) {
        return jcImportSkip('Email ' . $d['email'] . ' was registered after the check — skipped.');
    }
    if ($d['rfid'] && $db->query("SELECT 1 FROM members WHERE rfid_tag = :r")->bind(':r', $d['rfid'])->single()) {
        return jcImportSkip('RFID card ' . $d['rfid'] . ' was taken after the check — skipped.');
    }
    if ($d['code'] && $db->query("SELECT 1 FROM members WHERE member_code = :c OR legacy_member_code = :c2")->bind(':c', $d['code'])->bind(':c2', $d['code'])->single()) {
        return jcImportSkip('Member code ' . $d['code'] . ' was added after the check — skipped.');
    }
    $join = $d['join_date'] . ' 00:00:00';
    $temp = jcImportTempPassword();
    $username = Auth::getInstance()->generateUsername($d['first'], $d['last']);   // its own query, before the INSERT is prepared
    $rfid = $d['rfid'] ?: jcImportNewRfid();
    $loginEmail = $d['email'] ?: 'pending-' . bin2hex(random_bytes(8)) . '@' . JC_NO_EMAIL_DOMAIN;

    $db->query("INSERT INTO users (username, email, password_hash, first_name, last_name, contact_number, role_id, branch_id,
                                   is_active, email_verified, created_by, created_at, must_change_password, is_demo)
                VALUES (:username, :email, :pw, :first, :last, :phone, 4, :branch, 1, :verified, :by, :at, 1, 0)")
       ->bind(':username', $username)->bind(':email', $loginEmail)->bind(':pw', password_hash($temp, PASSWORD_DEFAULT))
       ->bind(':first', sanitize($d['first']))->bind(':last', sanitize($d['last']))->bind(':phone', $d['phone'])
       ->bind(':branch', (int)$d['branch_id'])->bind(':verified', $d['email'] ? 1 : 0)->bind(':by', $uid)->bind(':at', $join)
       ->execute();
    $userId = (int)$db->lastInsertId();

    $db->query("INSERT INTO members (user_id, member_code, membership_plan_id, membership_status, payment_status,
                                     emergency_contact_name, emergency_contact_number, emergency_contact_relationship,
                                     address, birthdate, gender, health_conditions, referral_source, referral_source_other,
                                     rfid_tag, approved_by, approved_at, registered_from, notes, created_at,
                                     is_migrated, import_batch_id, legacy_member_code, is_demo)
                VALUES (:user, :code, :plan, 'Inactive', 'Pending',
                        :ec_name, :ec_phone, :ec_rel,
                        :address, :birth, :gender, :health, :src, :src_other,
                        :rfid, :by, :approved_at, 'walk-in', :notes, :at,
                        1, :batch, :legacy, 0)")
       ->bind(':user', $userId)->bind(':code', 'TMP-' . bin2hex(random_bytes(8)))->bind(':plan', $d['plan_id'] ? (int)$d['plan_id'] : null)
       ->bind(':ec_name', $d['ec_name'] !== null ? sanitize($d['ec_name']) : null)->bind(':ec_phone', $d['ec_phone'])->bind(':ec_rel', $d['ec_rel'])
       ->bind(':address', $d['address'])->bind(':birth', $d['birthdate'])->bind(':gender', $d['gender'])
       ->bind(':health', $d['health'] !== null ? sanitize($d['health']) : null)->bind(':src', $d['src'])->bind(':src_other', $d['src_other'])
       ->bind(':rfid', $rfid)->bind(':by', $uid)->bind(':approved_at', $join)
       ->bind(':notes', $d['notes'] !== null ? sanitize($d['notes']) : null)->bind(':at', $join)
       ->bind(':batch', (int)$batch['batch_id'])->bind(':legacy', $d['code'])
       ->execute();
    $memberId = (int)$db->lastInsertId();

    $code = 'MEM-' . substr($d['join_date'], 0, 4) . '-' . str_pad((string)$memberId, 4, '0', STR_PAD_LEFT);
    $db->query("UPDATE members SET member_code = :c WHERE member_id = :m")->bind(':c', $code)->bind(':m', $memberId)->execute();
    if (!$d['email']) {
        $loginEmail = strtolower($code) . '@' . JC_NO_EMAIL_DOMAIN;
        $db->query("UPDATE users SET email = :e WHERE user_id = :u")->bind(':e', $loginEmail)->bind(':u', $userId)->execute();
    }
    if ($d['parq']) jcImportInsertParq($memberId, $d['parq'], $d['first'] . ' ' . $d['last'], $join);

    $name = $d['first'] . ' ' . $d['last'];
    return ['outcome' => 'inserted', 'entity_id' => $memberId, 'member_id' => $memberId, 'label' => $name . ' (' . $code . ')', 'message' => $warn,
            'slip' => ['code' => $code, 'name' => $name, 'email' => $loginEmail, 'password' => $temp, 'old_code' => (string)$d['code'], 'phone' => (string)$d['phone']]];
}

/** The paper PARQ answers (same 7 questions as Jc.pdf page 2), signed on the join date. */
function jcImportInsertParq(int $memberId, array $parq, string $name, string $signedAt): int {
    $db = Database::getInstance();
    $db->query("INSERT INTO member_health_declarations (member_id, q1, q2, q3, q4, q5, q6, q7, any_yes, signed_name, signed_at, ip_address, form_version, is_demo)
                VALUES (:m, :q1, :q2, :q3, :q4, :q5, :q6, :q7, :any, :sig, :at, NULL, :ver, 0)")
       ->bind(':m', $memberId)->bind(':q1', (int)$parq[1])->bind(':q2', (int)$parq[2])->bind(':q3', (int)$parq[3])->bind(':q4', (int)$parq[4])
       ->bind(':q5', (int)$parq[5])->bind(':q6', (int)$parq[6])->bind(':q7', (int)$parq[7])->bind(':any', (int)(array_sum($parq) > 0))
       ->bind(':sig', mb_substr($name, 0, 150))->bind(':at', $signedAt)->bind(':ver', JC_PARQ_FORM_VERSION)
       ->execute();
    return (int)$db->lastInsertId();
}

/** "Update existing": only the fields the file gives (jcImportMemberChanges); the old values are kept for Undo. */
function jcImportUpdateMember(array $d, array &$ctx, string $warn): array {
    $db = Database::getInstance();
    $id = (int)$d['existing_id'];
    $own = $db->query("SELECT u.branch_id FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.member_id = :m")->bind(':m', $id)->single();
    if (!$own || (int)$own['branch_id'] !== (int)$ctx['branch_id']) return jcImportSkip('The member is no longer in your branch — skipped.', $id);
    $ch = jcImportMemberChanges($id, $d);
    $cur = $ch['current'];
    $label = trim(html_entity_decode($cur['first_name'] . ' ' . $cur['last_name'], ENT_QUOTES, 'UTF-8'));
    if (!$ch['fields']) return ['outcome' => 'unchanged', 'entity_id' => $id, 'member_id' => $id, 'label' => $label, 'message' => $warn];
    $old = ['user_id' => (int)$cur['user_id'], 'users' => [], 'members' => []];
    foreach (['users' => 'user_id', 'members' => 'member_id'] as $table => $key) {
        if (!$ch[$table]) continue;
        $sets = [];
        foreach ($ch[$table] as $col => $v) { $old[$table][$col] = $cur[$col] ?? null; $sets[] = "`$col` = :c_$col"; }
        $q = $db->query("UPDATE $table SET " . implode(', ', $sets) . " WHERE $key = :id");
        foreach ($ch[$table] as $col => $v) $q->bind(':c_' . $col, $v);
        $q->bind(':id', $table === 'users' ? (int)$cur['user_id'] : $id)->execute();
    }
    if ($ch['parq']) $old['parq_id'] = jcImportInsertParq($id, $d['parq'], $label, date('Y-m-d H:i:s'));
    // the check's "Already in the system … will update: …" note is replaced by what was done
    $other = trim(preg_replace('/Already in the system as .*? — (will update: [^.]*|nothing new to update)\.\s*/u', '', $warn));
    return ['outcome' => 'updated', 'entity_id' => $id, 'member_id' => $id, 'label' => $label, 'old' => $old,
            'message' => trim('Updated ' . implode(', ', $ch['fields']) . ' of ' . jcImportMemberLabel(['name' => $label, 'member_code' => $cur['member_code'] ?? '']) . '. ' . $other)];
}

/** A historical payment: Completed (or Refunded), kept with its method — cash included. */
function jcImportInsertPayment(array $d, array $batch, array &$ctx, string $warn): array {
    $db = Database::getInstance();
    $uid = (int)$batch['created_by'];
    $m = $db->query("SELECT m.member_id, m.member_code, u.first_name, u.last_name, u.branch_id FROM members m JOIN users u ON u.user_id = m.user_id
                     WHERE m.member_id = :m")->bind(':m', (int)$d['member_id'])->single();
    if (!$m || (int)$m['branch_id'] !== (int)$ctx['branch_id']) return jcImportSkip('The member is no longer in your branch — skipped.', (int)$d['member_id']);
    $label = jcImportMemberLabel($m);
    if ($d['receipt'] && $db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $d['receipt'])->single()) {
        return jcImportSkip('Receipt ' . $d['receipt'] . ' was recorded after the check — skipped.', (int)$m['member_id']);
    }
    if ($db->query("SELECT 1 FROM payments WHERE member_id = :m AND payment_date = :d AND amount = :a AND payment_status IN ('Completed','Refunded','Pending') LIMIT 1")
           ->bind(':m', (int)$m['member_id'])->bind(':d', $d['date'])->bind(':a', $d['amount'])->single()) {
        return jcImportSkip('This payment was recorded after the check — skipped.', (int)$m['member_id']);
    }
    $receipt = $d['receipt'] ?: jcImportNewReceipt($d['date']);
    $at = $d['date'] . ' 00:00:00';
    $term = jcPaymentTermReady();
    $db->query("INSERT INTO payments (member_id, payment_category, receipt_number, amount, payment_date, payment_method, payment_status, plan_id"
               . ($term ? ', term_months' : '') . ", reference_number, notes, processed_by, created_by, verified_by, verified_at, created_at,
                                      import_batch_id, period_start, period_end, is_demo)
                VALUES (:m, 'Membership', :rcpt, :amt, :d, :method, :status, :plan" . ($term ? ', :term' : '') . ", :ref, :notes, :by, :by2, :by3, :vat, :at,
                        :batch, :ps, :pe, 0)")
       ->bind(':m', (int)$m['member_id'])->bind(':rcpt', $receipt)->bind(':amt', $d['amount'])->bind(':d', $d['date'])
       ->bind(':method', $d['method'])->bind(':status', $d['status'])->bind(':plan', $d['plan_id'] ? (int)$d['plan_id'] : null);
    if ($term) $db->bind(':term', $d['term_months'] ? (int)$d['term_months'] : null);
    $db->bind(':ref', $d['reference'] !== null ? sanitize($d['reference']) : null)->bind(':notes', $d['notes'] !== null ? sanitize($d['notes']) : null)
       ->bind(':by', $uid)->bind(':by2', $uid)->bind(':by3', $uid)->bind(':vat', $at)->bind(':at', $at)
       ->bind(':batch', (int)$batch['batch_id'])->bind(':ps', $d['period_start'])->bind(':pe', $d['period_end'])
       ->execute();
    return ['outcome' => 'inserted', 'entity_id' => (int)$db->lastInsertId(), 'member_id' => (int)$m['member_id'],
            'label' => $label . ' · ₱' . number_format((float)$d['amount'], 2) . ' · ' . date('M j, Y', strtotime($d['date'])), 'message' => $warn];
}

/** A visit as the door would log it: Entry (+ Exit), Granted, the member's RFID. */
function jcImportInsertAttendance(array $d, array $batch, array &$ctx, string $warn): array {
    $db = Database::getInstance();
    $m = $db->query("SELECT m.member_id, m.member_code, m.rfid_tag, u.first_name, u.last_name, u.branch_id FROM members m JOIN users u ON u.user_id = m.user_id
                     WHERE m.member_id = :m")->bind(':m', (int)$d['member_id'])->single();
    if (!$m || (int)$m['branch_id'] !== (int)$ctx['branch_id']) return jcImportSkip('The member is no longer in your branch — skipped.', (int)$d['member_id']);
    $exists = fn($type, $t) => $db->query("SELECT 1 FROM attendance_logs WHERE member_id = :m AND branch_id = :b AND access_type = :ty AND access_time = :t")
                                  ->bind(':m', (int)$m['member_id'])->bind(':b', (int)$ctx['branch_id'])->bind(':ty', $type)->bind(':t', $t)->single();
    if ($exists('Entry', $d['entry'])) return jcImportSkip('This check-in was recorded after the check — skipped.', (int)$m['member_id']);
    $ins = function ($type, $t) use ($db, $m, $ctx, $batch) {
        $db->query("INSERT INTO attendance_logs (member_id, branch_id, access_type, access_time, rfid_used, gate, status, import_batch_id, is_demo)
                    VALUES (:m, :b, :ty, :t, :rfid, NULL, 'Granted', :batch, 0)")
           ->bind(':m', (int)$m['member_id'])->bind(':b', (int)$ctx['branch_id'])->bind(':ty', $type)->bind(':t', $t)
           ->bind(':rfid', $m['rfid_tag'])->bind(':batch', (int)$batch['batch_id'])->execute();
        return (int)$db->lastInsertId();
    };
    $entryId = $ins('Entry', $d['entry']);
    if ($d['exit'] && !$exists('Exit', $d['exit'])) $ins('Exit', $d['exit']);
    return ['outcome' => 'inserted', 'entity_id' => $entryId, 'member_id' => (int)$m['member_id'],
            'label' => jcImportMemberLabel($m) . ' · ' . date('M j, Y g:i A', strtotime($d['entry'])), 'message' => $warn];
}

/**
 * Sets the member's trainer like BA Manual Assign does (members + trainer_assignment_log),
 * but silently: the after_trainer_assignment trigger's notification is removed. An expired
 * member is saved as Needs Reassignment (auto_expire_memberships' rule).
 */
function jcImportAssignTrainer(array $d, array $batch, array &$ctx, string $warn): array {
    $db = Database::getInstance();
    $uid = (int)$batch['created_by'];
    $m = $db->query("SELECT m.member_id, m.member_code, m.primary_trainer_id, m.assignment_status, m.assigned_by, m.assigned_at, m.last_assignment_note,
                            m.membership_status, m.membership_end_date, u.first_name, u.last_name, u.branch_id
                     FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.member_id = :m")->bind(':m', (int)$d['member_id'])->single();
    if (!$m || (int)$m['branch_id'] !== (int)$ctx['branch_id']) return jcImportSkip('The member is no longer in your branch — skipped.', (int)$d['member_id']);
    $label = jcImportMemberLabel($m);
    if (!isMemberPremium((int)$m['member_id'])) return jcImportSkip('Only members with personal training (a PT package, or an older plan with a trainer) can have a trainer — skipped.', (int)$m['member_id']);
    $t = $db->query("SELECT t.trainer_id, u.first_name, u.last_name FROM trainers t JOIN users u ON u.user_id = t.user_id
                     WHERE t.trainer_id = :t AND t.branch_id = :b AND t.is_active = 1 AND u.is_active = 1")
            ->bind(':t', (int)$d['trainer_id'])->bind(':b', (int)$ctx['branch_id'])->single();
    if (!$t) return jcImportSkip('The trainer is no longer active in your branch — skipped.', (int)$m['member_id']);
    $tName = trim(html_entity_decode($t['first_name'] . ' ' . $t['last_name'], ENT_QUOTES, 'UTF-8'));
    if ((int)$m['primary_trainer_id'] === (int)$t['trainer_id']) {
        return ['outcome' => 'unchanged', 'entity_id' => (int)$m['member_id'], 'member_id' => (int)$m['member_id'], 'label' => $label . ' → ' . $tName, 'message' => $warn];
    }
    $old = ['primary_trainer_id' => $m['primary_trainer_id'], 'assignment_status' => $m['assignment_status'], 'assigned_by' => $m['assigned_by'],
            'assigned_at' => $m['assigned_at'], 'last_assignment_note' => $m['last_assignment_note']];
    $expired = $m['membership_status'] === 'Expired' || (!empty($m['membership_end_date']) && $m['membership_end_date'] < date('Y-m-d'));
    $note = $d['notes'] !== null ? sanitize($d['notes']) : 'Imported from previous records (batch #' . (int)$batch['batch_id'] . ')';
    $at = $d['date'] ? $d['date'] . ' 00:00:00' : date('Y-m-d H:i:s');
    jcImportSilently(function () use ($db, $m, $t, $expired, $uid, $at, $note) {
        $db->query("UPDATE members SET primary_trainer_id = :t, assignment_status = :s, assigned_by = :u, assigned_at = :at, last_assignment_note = :n
                    WHERE member_id = :m")
           ->bind(':t', (int)$t['trainer_id'])->bind(':s', $expired ? 'Needs Reassignment' : 'Assigned')->bind(':u', $uid)
           ->bind(':at', $at)->bind(':n', $note)->bind(':m', (int)$m['member_id'])->execute();
    }, (int)$m['member_id']);
    $db->query("INSERT INTO trainer_assignment_log (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by, performed_at, import_batch_id, is_demo)
                VALUES (:m, :old, :new, :act, :reason, :u, :at, :batch, 0)")
       ->bind(':m', (int)$m['member_id'])->bind(':old', $m['primary_trainer_id'] ? (int)$m['primary_trainer_id'] : null)->bind(':new', (int)$t['trainer_id'])
       ->bind(':act', $m['primary_trainer_id'] ? 'Reassign' : 'Manual Assign')->bind(':reason', $note)->bind(':u', $uid)->bind(':at', $at)
       ->bind(':batch', (int)$batch['batch_id'])->execute();
    return ['outcome' => 'updated', 'entity_id' => (int)$m['member_id'], 'member_id' => (int)$m['member_id'], 'label' => $label . ' → ' . $tName, 'old' => $old, 'message' => $warn];
}

/** Members this batch already added, by name key (a new person's later rows find them here). */
function jcImportSaleBatchMembers(array $batch, array &$ctx): array {
    if (!isset($ctx['saleBatchMembers'])) {
        $ctx['saleBatchMembers'] = [];
        $rows = Database::getInstance()->query("SELECT m.member_id, u.first_name, u.last_name FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.import_batch_id = :b")
                                       ->bind(':b', (int)$batch['batch_id'])->resultSet();
        foreach ($rows as $r) {
            $key = jcImportSaleNameKey(html_entity_decode((string)$r['first_name'], ENT_QUOTES, 'UTF-8'), html_entity_decode((string)$r['last_name'], ENT_QUOTES, 'UTF-8'));
            $ctx['saleBatchMembers'][$key] = (int)$r['member_id'];
        }
    }
    return $ctx['saleBatchMembers'];
}

/**
 * One row of the sales logbook:
 *   the member     found by the check, added earlier in this batch, or added now (as the Members
 *                  import adds one: migrated, no email, a login slip) — a walk-in other sale has
 *                  none (payer_name + branch_id, as a venue rental)
 *   the payment    Completed, its AR/SI no. as the receipt, category Membership / PT Package /
 *                  Other (+ item_label); a plan row covers the plan's period from the sale date
 *   a PT row       its member_pt_packages row: still running (all sessions to use) or history;
 *                  a running one with an active trainer makes them the member's trainer when they
 *                  have none yet (or this import set an older one) — silently, kept for Undo
 * Returns 'recompute' for plan rows (the chunk re-derives the member's dates).
 */
function jcImportInsertSale(array $d, array $batch, array &$ctx, string $warn): array {
    $db = Database::getInstance();
    $uid = (int)$batch['created_by'];
    $bid = (int)$batch['batch_id'];
    if ($d['receipt'] && $db->query("SELECT 1 FROM payments WHERE receipt_number = :r")->bind(':r', $d['receipt'])->single()) {
        return jcImportSkip('AR/SI ' . $d['receipt'] . ' was recorded after the check — skipped.', $d['member_id'] ?: null);
    }
    if (!$d['receipt'] && ($d['member_id'] || $d['payer'])) {
        $dup = $d['member_id']
            ? $db->query("SELECT 1 FROM payments WHERE member_id = :m AND payment_date = :d AND amount = :a AND payment_status IN ('Completed','Refunded','Pending') LIMIT 1")
                 ->bind(':m', (int)$d['member_id'])->bind(':d', $d['date'])->bind(':a', $d['amount'])->single()
            : $db->query("SELECT 1 FROM payments WHERE member_id IS NULL AND payer_name = :n AND payment_date = :d AND amount = :a LIMIT 1")
                 ->bind(':n', sanitize($d['payer']))->bind(':d', $d['date'])->bind(':a', $d['amount'])->single();
        if ($dup) return jcImportSkip('This sale was recorded after the check — skipped.', $d['member_id'] ?: null);
    }

    $m = null; $slip = null;
    if ($d['member_id'] || $d['new_key']) {
        $mid = (int)$d['member_id'] ?: (jcImportSaleBatchMembers($batch, $ctx)[$d['new_key']] ?? 0);
        if (!$mid) {   // this person's first row: add them
            $res = jcImportInsertMember(['email' => null, 'rfid' => null, 'code' => null, 'join_date' => $d['join_date'] ?: $d['date'],
                                         'first' => $d['first'], 'last' => $d['last'], 'phone' => null, 'branch_id' => (int)$ctx['branch_id'],
                                         'plan_id' => $d['plan_id'], 'ec_name' => null, 'ec_phone' => null, 'ec_rel' => null, 'address' => null,
                                         'birthdate' => null, 'gender' => null, 'health' => null, 'src' => null, 'src_other' => null,
                                         'notes' => 'Added by the sales records import (#' . $bid . ').', 'parq' => null], $batch, $ctx, '');
            if ($res['outcome'] !== 'inserted') return $res;
            $mid = (int)$res['member_id'];
            $ctx['saleBatchMembers'][$d['new_key']] = $mid;
            $slip = $res['slip'];
        }
        $m = $db->query("SELECT m.member_id, m.member_code, m.primary_trainer_id, m.assignment_status, m.assigned_by, m.assigned_at, m.last_assignment_note,
                                m.membership_status, m.membership_end_date, u.first_name, u.last_name, u.branch_id
                         FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.member_id = :m")->bind(':m', $mid)->single();
        if (!$m || (int)$m['branch_id'] !== (int)$ctx['branch_id']) return jcImportSkip('The member is no longer in your branch — skipped.', $mid);
    }

    $at = $d['date'] . ' 00:00:00';
    $receipt = $d['receipt'] ?: jcImportNewReceipt($d['date']);
    $cat = ['plan' => 'Membership', 'pt' => 'PT Package', 'other' => 'Other'][$d['kind']];
    $db->query("INSERT INTO payments (member_id, payment_category, branch_id, payer_name, item_label, receipt_number, amount, payment_date, payment_method,
                                      payment_status, plan_id, notes, processed_by, created_by, verified_by, verified_at, created_at,
                                      import_batch_id, period_start, period_end, is_demo)
                VALUES (:m, :cat, :br, :payer, :item, :rcpt, :amt, :d, :method, 'Completed', :plan, :notes, :pby, :by, :by2, :vat, :at, :batch, :ps, :pe, 0)")
       ->bind(':m', $m ? (int)$m['member_id'] : null)->bind(':cat', $cat)
       ->bind(':br', $m ? null : (int)$ctx['branch_id'])->bind(':payer', $m ? null : mb_substr(sanitize((string)$d['payer']), 0, 150))
       ->bind(':item', $d['kind'] === 'other' && $d['label'] ? mb_substr(sanitize($d['label']), 0, 120) : null)
       ->bind(':rcpt', $receipt)->bind(':amt', $d['amount'])->bind(':d', $d['date'])->bind(':method', $d['method'])
       ->bind(':plan', $d['kind'] === 'plan' ? (int)$d['plan_id'] : null)->bind(':notes', $d['notes'] !== null ? sanitize($d['notes']) : null)
       ->bind(':pby', $d['processed_by'] ?: $uid)->bind(':by', $uid)->bind(':by2', $uid)->bind(':vat', $at)->bind(':at', $at)
       ->bind(':batch', $bid)->bind(':ps', $d['kind'] === 'plan' ? $d['period_start'] : null)->bind(':pe', $d['kind'] === 'plan' ? $d['period_end'] : null)
       ->execute();
    $paymentId = (int)$db->lastInsertId();

    $old = null; $notes = [];
    if ($d['kind'] === 'pt' && $m) {
        $st = $d['pt_status'];
        $db->query("INSERT INTO member_pt_packages (member_id, trainer_id, package_id, package_name, sessions_total, sessions_used, price, payment_id, status,
                                                    activated_at, completed_at, expires_on, validity_days, notes, created_by, created_at, import_batch_id)
                    VALUES (:m, :t, :pk, :name, :n, :used, :price, :pay, :st, :act, :done, :exp, :vd, :notes, :by, :at, :batch)")
           ->bind(':m', (int)$m['member_id'])->bind(':t', $d['trainer_id'] ?: null)->bind(':pk', $d['package_id'] ?: null)
           ->bind(':name', mb_substr((string)$d['package_name'], 0, 100))->bind(':n', (int)$d['sessions'])
           ->bind(':used', $st === 'Completed' ? (int)$d['sessions'] : 0)->bind(':price', $d['amount'])->bind(':pay', $paymentId)->bind(':st', $st)
           ->bind(':act', $at)->bind(':done', $st === 'Completed' ? $at : null)->bind(':exp', $d['expires_on'])->bind(':vd', $d['validity_days'] ?? null)
           ->bind(':notes', 'Imported from the sales records (#' . $bid . ').')->bind(':by', $uid)->bind(':at', $at)->bind(':batch', $bid)
           ->execute();
        if ($st === 'Active' && $d['trainer_id'] && (int)$m['primary_trainer_id'] !== (int)$d['trainer_id']) {
            $t = $db->query("SELECT t.trainer_id, u.first_name, u.last_name FROM trainers t JOIN users u ON u.user_id = t.user_id
                             WHERE t.trainer_id = :t AND t.branch_id = :b AND t.is_active = 1 AND u.is_active = 1")
                    ->bind(':t', (int)$d['trainer_id'])->bind(':b', (int)$ctx['branch_id'])->single();
            $cur = (int)$m['primary_trainer_id'];
            // a trainer this import set from an older sale gives way to a newer one
            $mine = $cur ? ($db->query("SELECT MAX(performed_at) AS at FROM trainer_assignment_log WHERE member_id = :m AND import_batch_id = :b AND new_trainer_id = :t")
                               ->bind(':m', (int)$m['member_id'])->bind(':b', $bid)->bind(':t', $cur)->single()['at'] ?? null) : null;
            if ($t && (!$cur || ($mine !== null && $mine <= $at))) {
                $old = ['trainer' => ['primary_trainer_id' => $m['primary_trainer_id'], 'assignment_status' => $m['assignment_status'], 'assigned_by' => $m['assigned_by'],
                                      'assigned_at' => $m['assigned_at'], 'last_assignment_note' => $m['last_assignment_note']]];
                $expired = $m['membership_status'] === 'Expired' || (!empty($m['membership_end_date']) && $m['membership_end_date'] < date('Y-m-d'));
                $note = 'PT package: ' . jcPtSessionsText((int)$d['sessions']) . ' (sales records import #' . $bid . ')';
                jcImportSilently(function () use ($db, $m, $t, $expired, $uid, $at, $note) {
                    $db->query("UPDATE members SET primary_trainer_id = :t, assignment_status = :s, assigned_by = :u, assigned_at = :at, last_assignment_note = :n
                                WHERE member_id = :m")
                       ->bind(':t', (int)$t['trainer_id'])->bind(':s', $expired ? 'Needs Reassignment' : 'Assigned')->bind(':u', $uid)
                       ->bind(':at', $at)->bind(':n', $note)->bind(':m', (int)$m['member_id'])->execute();
                }, (int)$m['member_id']);
                $db->query("INSERT INTO trainer_assignment_log (member_id, old_trainer_id, new_trainer_id, action_type, reason, performed_by, performed_at, import_batch_id, is_demo)
                            VALUES (:m, :old, :new, :act, :reason, :u, :at, :batch, 0)")
                   ->bind(':m', (int)$m['member_id'])->bind(':old', $cur ?: null)->bind(':new', (int)$t['trainer_id'])
                   ->bind(':act', $cur ? 'Reassign' : 'Manual Assign')->bind(':reason', $note)->bind(':u', $uid)->bind(':at', $at)->bind(':batch', $bid)
                   ->execute();
            } elseif ($t && $mine !== null) {   // (a trainer from before the import was already noted by the check)
                $curName = isset($ctx['trainers'][$cur]) ? $ctx['trainers'][$cur]['name'] : 'their current trainer';
                $notes[] = 'Kept ' . $curName . ' as their trainer — a newer sale in this file names them.';
            }
        }
    }
    $who = $m ? jcImportMemberLabel($m) : $d['payer'] . ' (walk-in)';
    return ['outcome' => 'inserted', 'entity_id' => $paymentId, 'member_id' => $m ? (int)$m['member_id'] : null,
            'label' => $who . ' · ₱' . number_format((float)$d['amount'], 2) . ' · ' . date('M j, Y', strtotime($d['date'])),
            'message' => trim($warn . ' ' . implode(' ', $notes)), 'old' => $old, 'slip' => $slip, 'recompute' => $d['kind'] === 'plan' && $m];
}

/** Runs $fn (an UPDATE of members) and deletes the in-app notifications the assignment trigger created for $memberId. */
function jcImportSilently(callable $fn, int $memberId): void {
    $db = Database::getInstance();
    $max = (int)($db->query("SELECT COALESCE(MAX(notification_id), 0) AS n FROM notifications")->single()['n'] ?? 0);
    $fn();
    $db->query("DELETE FROM notifications WHERE notification_id > :n AND reference_type = 'trainer_assignment' AND reference_id = :m")
       ->bind(':n', $max)->bind(':m', $memberId)->execute();
}

// ─────────────────────────────────────────────────────────────
// Membership status — the app's own rules, from the payment periods
// ─────────────────────────────────────────────────────────────

/**
 * Re-derives a migrated member's dates and status from their completed membership
 * payments, oldest first:
 *   - a payment with a recorded period (imported) covers exactly that period: it
 *     continues the current run when it starts by the day after the current end,
 *     else starts a new run;
 *   - a payment without one (made in the app) extends by the app's renewal rule,
 *     membershipExtendedEnd() — from the later of the current end and the payment
 *     date — and starts a new run when the membership had lapsed
 *     (extendMembershipFromPayment()).
 * Then the expiry rule of auto_expire_memberships(): end today or later = Active /
 * Paid, earlier = Expired / Overdue (+ an Assigned trainer becomes Needs
 * Reassignment); no paid period = Inactive. The grace period and lock are applied
 * at runtime by member/membership_gate.php from these dates. The plan becomes the
 * latest payment's. Members who registered in the app, and Pending / Suspended /
 * Terminated members, are never touched.
 */
function jcImportRecomputeMembership(int $memberId): void {
    $db = Database::getInstance();
    $m = $db->query("SELECT member_id, is_migrated, membership_status, membership_plan_id, assignment_status FROM members WHERE member_id = :m")->bind(':m', $memberId)->single();
    if (!$m || !(int)$m['is_migrated'] || in_array($m['membership_status'], ['Pending', 'Suspended', 'Terminated'], true)) return;
    $months = jcPaymentMonthsSql();
    $pays = $db->query("SELECT p.payment_id, p.payment_date, p.plan_id, p.period_start, p.period_end, {$months} AS months
                        FROM payments p LEFT JOIN membership_plans mp ON mp.plan_id = p.plan_id
                        WHERE p.member_id = :m AND p.payment_status = 'Completed' AND p.payment_category = 'Membership'
                        ORDER BY COALESCE(p.period_start, p.payment_date), p.payment_id")->bind(':m', $memberId)->resultSet();
    $start = null; $end = null; $lastPay = null; $plan = null;
    foreach ($pays as $p) {
        if (!empty($p['period_end'])) {
            $ps = $p['period_start'] ?: $p['payment_date'];
            if ($end === null || $ps > date('Y-m-d', strtotime($end . ' +1 day'))) { $start = $ps; $end = $p['period_end']; }
            elseif ($p['period_end'] > $end) $end = $p['period_end'];
        } elseif ((int)$p['months'] > 0) {
            $lapsed = $end === null || $end < $p['payment_date'];
            $end = membershipExtendedEnd($end, $p['payment_date'], (int)$p['months']);
            if ($lapsed) $start = $p['payment_date'];
        } else {
            continue;
        }
        if (!$lastPay || $p['payment_date'] > $lastPay) $lastPay = $p['payment_date'];
        if (!empty($p['plan_id'])) $plan = (int)$p['plan_id'];
    }
    $today = date('Y-m-d');
    if ($end === null) { $status = 'Inactive'; $pay = 'Pending'; }
    elseif ($end >= $today) { $status = 'Active'; $pay = 'Paid'; }
    else { $status = 'Expired'; $pay = 'Overdue'; }
    $assign = $m['assignment_status'];
    if ($status === 'Expired' && $assign === 'Assigned') $assign = 'Needs Reassignment';
    $db->query("UPDATE members SET membership_start_date = :s, membership_end_date = :e, next_payment_due = :e2, last_payment_date = :lp,
                       membership_status = :st, payment_status = :ps, membership_plan_id = COALESCE(:plan, membership_plan_id), assignment_status = :as
                WHERE member_id = :m")
       ->bind(':s', $start)->bind(':e', $end)->bind(':e2', $end)->bind(':lp', $lastPay)->bind(':st', $status)->bind(':ps', $pay)
       ->bind(':plan', $plan)->bind(':as', $assign)->bind(':m', $memberId)->execute();
}

// ─────────────────────────────────────────────────────────────
// Undo
// ─────────────────────────────────────────────────────────────

/** Why $batch can't be undone yet ([] = it can). */
function jcImportUndoBlockers(array $b): array {
    $state = jcImportBatchState($b);
    if ($state === 'undone') return ['This import was already undone.'];
    if ($state === 'failed') return ['This import failed, so nothing from it was kept.'];
    if ($state === 'running') return ['This import is still running. Wait for it to finish.'];
    $db = Database::getInstance();
    $id = (int)$b['batch_id'];
    $out = [];
    $later = [];
    if ($b['import_type'] === 'sales') {
        // a session already used a PT package from this import
        $used = (int)($db->query("SELECT COUNT(*) AS n FROM sessions s JOIN member_pt_packages mpp ON mpp.member_package_id = s.pt_package_id WHERE mpp.import_batch_id = :b")
                         ->bind(':b', $id)->single()['n'] ?? 0);
        if ($used) $out[] = number_format($used) . ' trainer session' . ($used === 1 ? ' has' : 's have') . ' already used PT packages from this import.';
    }
    if ($b['import_type'] === 'members' || $b['import_type'] === 'sales') {
        // later imports about the members this one created, or updating the same members
        $rows = $db->query("SELECT DISTINCT b2.batch_id, b2.import_type, b2.started_at
                            FROM import_batch_rows r2 JOIN import_batches b2 ON b2.batch_id = r2.batch_id
                            WHERE b2.batch_id > :id AND b2.status IN ('completed', 'running') AND r2.outcome IN ('inserted', 'updated')
                              AND (r2.member_id IN (SELECT member_id FROM members WHERE import_batch_id = :id2)
                                   OR (b2.import_type = 'members' AND r2.member_id IN (SELECT member_id FROM import_batch_rows WHERE batch_id = :id3 AND outcome = 'updated')))
                            ORDER BY b2.batch_id")->bind(':id', $id)->bind(':id2', $id)->bind(':id3', $id)->resultSet();
        foreach ($rows as $r) $later[] = jcImportBatchTitle($r);
        $act = $db->query("SELECT COUNT(*) AS created, SUM(u.last_login IS NOT NULL) AS signed_in, SUM(m.migration_completed_at IS NOT NULL) AS completed,
                                  (SELECT COUNT(*) FROM payments p WHERE p.import_batch_id IS NULL AND p.member_id IN (SELECT member_id FROM members WHERE import_batch_id = :a)) AS app_payments,
                                  (SELECT COUNT(*) FROM attendance_logs a WHERE a.import_batch_id IS NULL AND a.member_id IN (SELECT member_id FROM members WHERE import_batch_id = :b)) AS app_visits,
                                  (SELECT COUNT(*) FROM sessions s WHERE s.member_id IN (SELECT member_id FROM members WHERE import_batch_id = :c)) AS sessions
                           FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.import_batch_id = :d")
                  ->bind(':a', $id)->bind(':b', $id)->bind(':c', $id)->bind(':d', $id)->single();
        $n = fn($k) => (int)($act[$k] ?? 0);
        $pl = fn($k, $one, $many) => $n($k) . ' ' . ($n($k) === 1 ? $one : $many);
        if ($n('signed_in'))    $out[] = $pl('signed_in', 'member from this import has', 'members from this import have') . ' already signed in.';
        if ($n('completed'))    $out[] = $pl('completed', 'member has', 'members have') . ' completed their registration (health declaration and agreement).';
        if ($n('app_payments')) $out[] = 'These members have ' . $pl('app_payments', 'payment', 'payments') . ' made in the app since the import.';
        if ($n('app_visits'))   $out[] = 'These members have ' . $pl('app_visits', 'check-in', 'check-ins') . ' from the door since the import.';
        if ($n('sessions'))     $out[] = 'These members have ' . $pl('sessions', 'trainer session', 'trainer sessions') . '.';
    } elseif ($b['import_type'] === 'assignments') {
        $rows = $db->query("SELECT DISTINCT b2.batch_id, b2.import_type, b2.started_at
                            FROM import_batch_rows r2 JOIN import_batches b2 ON b2.batch_id = r2.batch_id
                            WHERE b2.batch_id > :id AND b2.import_type = 'assignments' AND b2.status IN ('completed', 'running') AND r2.outcome = 'updated'
                              AND r2.member_id IN (SELECT member_id FROM import_batch_rows WHERE batch_id = :id2 AND outcome = 'updated')
                            ORDER BY b2.batch_id")->bind(':id', $id)->bind(':id2', $id)->resultSet();
        foreach ($rows as $r) $later[] = jcImportBatchTitle($r);
    }
    if ($later) array_unshift($out, 'Later imports use this one. Undo them first: ' . implode(', ', $later) . '.');
    return $out;
}

/**
 * Removes what $batch wrote (the caller holds the transaction). Returns the ids of
 * deleted members (their document folders are removed after the commit).
 *   members     updated members get their old values back; created members are deleted
 *               with their user account (and everything that cascades from it)
 *   payments    deleted; affected migrated members are re-computed
 *   attendance  deleted
 *   assignments the members' previous trainer state is restored (silently)
 *   sales       trainers restored, its PT packages and payments deleted (affected members
 *               re-computed), then the members it added are deleted
 */
function jcImportRevert(array $b): array {
    $db = Database::getInstance();
    $id = (int)$b['batch_id'];
    $deleted = [];
    switch ($b['import_type']) {
        case 'members':
            $allowed = ['users' => ['first_name', 'last_name', 'contact_number', 'email', 'email_verified'],
                        'members' => ['birthdate', 'gender', 'address', 'emergency_contact_name', 'emergency_contact_number', 'emergency_contact_relationship',
                                      'health_conditions', 'referral_source', 'referral_source_other', 'notes', 'legacy_member_code', 'rfid_tag', 'membership_plan_id']];
            foreach ($db->query("SELECT entity_id, old_data FROM import_batch_rows WHERE batch_id = :b AND outcome = 'updated' ORDER BY id DESC")->bind(':b', $id)->resultSet() as $r) {
                $old = json_decode((string)$r['old_data'], true) ?: [];
                foreach (['users' => 'user_id', 'members' => 'member_id'] as $table => $key) {
                    $cols = array_intersect_key($old[$table] ?? [], array_flip($allowed[$table]));
                    if (!$cols) continue;
                    $sets = [];
                    foreach ($cols as $col => $v) $sets[] = "`$col` = :c_$col";
                    $q = $db->query("UPDATE $table SET " . implode(', ', $sets) . " WHERE $key = :id");
                    foreach ($cols as $col => $v) $q->bind(':c_' . $col, $v);
                    $q->bind(':id', $table === 'users' ? (int)$old['user_id'] : (int)$r['entity_id'])->execute();
                }
                if (!empty($old['parq_id'])) {
                    $db->query("DELETE FROM member_health_declarations WHERE declaration_id = :d AND member_id = :m")->bind(':d', (int)$old['parq_id'])->bind(':m', (int)$r['entity_id'])->execute();
                }
            }
            $rows = $db->query("SELECT member_id, user_id FROM members WHERE import_batch_id = :b")->bind(':b', $id)->resultSet();
            foreach (array_chunk($rows, 300) as $chunk) {
                $ids = implode(',', array_map(fn($r) => (int)$r['user_id'], $chunk));
                $db->query("DELETE FROM users WHERE user_id IN ($ids) AND role_id = 4")->execute();   // members + their rows cascade
                foreach ($chunk as $r) $deleted[] = (int)$r['member_id'];
            }
            break;
        case 'payments':
            $members = array_map(fn($r) => (int)$r['member_id'], $db->query("SELECT DISTINCT member_id FROM payments WHERE import_batch_id = :b")->bind(':b', $id)->resultSet());
            $db->query("DELETE FROM payments WHERE import_batch_id = :b")->bind(':b', $id)->execute();
            foreach ($members as $mid) jcImportRecomputeMembership($mid);
            break;
        case 'attendance':
            $db->query("DELETE FROM attendance_logs WHERE import_batch_id = :b")->bind(':b', $id)->execute();
            break;
        case 'assignments':
            foreach ($db->query("SELECT entity_id, old_data FROM import_batch_rows WHERE batch_id = :b AND outcome = 'updated' ORDER BY id DESC")->bind(':b', $id)->resultSet() as $r) {
                $old = json_decode((string)$r['old_data'], true) ?: [];
                jcImportSilently(function () use ($db, $old, $r) {
                    $db->query("UPDATE members SET primary_trainer_id = :t, assignment_status = :s, assigned_by = :u, assigned_at = :at, last_assignment_note = :n
                                WHERE member_id = :m")
                       ->bind(':t', $old['primary_trainer_id'] ?? null)->bind(':s', $old['assignment_status'] ?? 'TBA')->bind(':u', $old['assigned_by'] ?? null)
                       ->bind(':at', $old['assigned_at'] ?? null)->bind(':n', $old['last_assignment_note'] ?? null)->bind(':m', (int)$r['entity_id'])->execute();
                }, (int)$r['entity_id']);
            }
            $db->query("DELETE FROM trainer_assignment_log WHERE import_batch_id = :b")->bind(':b', $id)->execute();
            break;
        case 'sales':
            // the trainers its PT rows set go back (newest first, so the state before the import wins)
            foreach ($db->query("SELECT member_id, old_data FROM import_batch_rows WHERE batch_id = :b AND outcome = 'inserted' AND old_data IS NOT NULL ORDER BY id DESC")->bind(':b', $id)->resultSet() as $r) {
                $t = (json_decode((string)$r['old_data'], true) ?: [])['trainer'] ?? null;
                if (!$t || empty($r['member_id'])) continue;
                jcImportSilently(function () use ($db, $t, $r) {
                    $db->query("UPDATE members SET primary_trainer_id = :t, assignment_status = :s, assigned_by = :u, assigned_at = :at, last_assignment_note = :n
                                WHERE member_id = :m")
                       ->bind(':t', $t['primary_trainer_id'] ?? null)->bind(':s', $t['assignment_status'] ?? 'TBA')->bind(':u', $t['assigned_by'] ?? null)
                       ->bind(':at', $t['assigned_at'] ?? null)->bind(':n', $t['last_assignment_note'] ?? null)->bind(':m', (int)$r['member_id'])->execute();
                }, (int)$r['member_id']);
            }
            $db->query("DELETE FROM trainer_assignment_log WHERE import_batch_id = :b")->bind(':b', $id)->execute();
            $db->query("DELETE FROM member_pt_packages WHERE import_batch_id = :b")->bind(':b', $id)->execute();
            $created = array_map(fn($r) => (int)$r['member_id'], $db->query("SELECT member_id FROM members WHERE import_batch_id = :b")->bind(':b', $id)->resultSet());
            $members = array_map(fn($r) => (int)$r['member_id'], $db->query("SELECT DISTINCT member_id FROM payments WHERE import_batch_id = :b AND member_id IS NOT NULL
                                                                              AND payment_category = 'Membership'")->bind(':b', $id)->resultSet());
            $db->query("DELETE FROM payments WHERE import_batch_id = :b")->bind(':b', $id)->execute();
            foreach (array_diff($members, $created) as $mid) jcImportRecomputeMembership($mid);
            // then the members it added, as the Members import's undo removes them
            $rows = $db->query("SELECT member_id, user_id FROM members WHERE import_batch_id = :b")->bind(':b', $id)->resultSet();
            foreach (array_chunk($rows, 300) as $chunk) {
                $ids = implode(',', array_map(fn($r) => (int)$r['user_id'], $chunk));
                $db->query("DELETE FROM users WHERE user_id IN ($ids) AND role_id = 4")->execute();
                foreach ($chunk as $r) $deleted[] = (int)$r['member_id'];
            }
            break;
    }
    return $deleted;
}

function jcImportDeleteMemberDocs(array $memberIds): void {
    $base = realpath(__DIR__ . '/../storage/member_docs');
    if (!$base) return;
    foreach ($memberIds as $mid) {
        $dir = $base . DIRECTORY_SEPARATOR . (int)$mid;
        if (!is_dir($dir)) continue;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) if (is_file($f)) @unlink($f);
        @rmdir($dir);
    }
}

/** Undoes $batch. Returns ['ok', 'message', 'blockers']. */
function jcImportUndo(array $b, int $uid): array {
    $blockers = jcImportUndoBlockers($b);
    if ($blockers) return ['ok' => false, 'message' => 'This import can’t be undone yet.', 'blockers' => $blockers];
    $db = Database::getInstance();
    $id = (int)$b['batch_id'];
    try {
        $db->beginTransaction();
        $deleted = jcImportRevert($b);
        $db->query("UPDATE import_batches SET status = 'undone', undone_by = :u, undone_at = NOW() WHERE batch_id = :b AND status IN ('completed', 'running')")
           ->bind(':u', $uid)->bind(':b', $id)->execute();
        if ($db->rowCount() === 0) throw new RuntimeException('batch changed meanwhile');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollback();
        error_log('jcImportUndo batch ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Undo failed (database error). Nothing was changed.', 'blockers' => []];
    }
    jcImportDeleteMemberDocs($deleted);
    logActivity('DATA_IMPORT_UNDO', 'import_batches', $id, null, ['type' => $b['import_type'], 'file' => $b['file_name'],
        'removed' => (int)$b['inserted_count'], 'restored' => (int)$b['updated_count']]);
    unset($_SESSION['jc_import_slips'][$id]);
    if ($b['import_type'] === 'assignments') {
        $msg = 'Import #' . $id . ' was undone: ' . number_format((int)$b['updated_count']) . ' member' . ((int)$b['updated_count'] === 1 ? '' : 's') . ' got their previous trainer back.';
    } else {
        $n = (int)$b['inserted_count'];
        $what = ['members' => ['member', 'members'], 'payments' => ['payment', 'payments'], 'attendance' => ['check-in', 'check-ins'], 'sales' => ['sale', 'sales']][$b['import_type']][$n === 1 ? 0 : 1];
        $msg = 'Import #' . $id . ' was undone: ' . number_format($n) . ' ' . $what . ' removed'
             . ($b['import_type'] === 'sales' && $deleted ? ', with the ' . number_format(count($deleted)) . ' new member' . (count($deleted) === 1 ? '' : 's') . ' it added' : '')
             . ((int)$b['updated_count'] ? ', ' . number_format((int)$b['updated_count']) . ' restored to how they were' : '') . '.';
    }
    return ['ok' => true, 'message' => $msg, 'blockers' => []];
}

/**
 * A new temporary password for a migrated member who hasn't finished first login
 * (lost login slip). Returns ['ok', 'message', 'slip'].
 */
function jcImportResetLogin(int $memberId, int $branchId): array {
    $db = Database::getInstance();
    $m = $db->query("SELECT m.member_id, m.member_code, m.is_migrated, m.migration_completed_at, u.user_id, u.email, u.first_name, u.last_name, u.branch_id, u.must_change_password
                     FROM members m JOIN users u ON u.user_id = m.user_id WHERE m.member_id = :m")->bind(':m', $memberId)->single();
    if (!$m || (int)$m['branch_id'] !== $branchId || !(int)$m['is_migrated']) return ['ok' => false, 'message' => 'Member not found in your branch.'];
    if (!empty($m['migration_completed_at']) && !(int)$m['must_change_password']) {
        return ['ok' => false, 'message' => 'This member already finished their first login. They can use Forgot password to reset it.'];
    }
    $temp = jcImportTempPassword();
    $db->query("UPDATE users SET password_hash = :h, must_change_password = 1, password_changed_at = :at,
                       password_reset_token = NULL, password_reset_expires = NULL WHERE user_id = :u")
       ->bind(':h', password_hash($temp, PASSWORD_DEFAULT))->bind(':at', date('Y-m-d H:i:s'))->bind(':u', (int)$m['user_id'])->execute();
    logActivity('DATA_IMPORT_LOGIN_RESET', 'members', $memberId);
    $name = trim(html_entity_decode($m['first_name'] . ' ' . $m['last_name'], ENT_QUOTES, 'UTF-8'));
    return ['ok' => true, 'message' => 'New temporary password for ' . $name . '.',
            'slip' => ['code' => html_entity_decode((string)$m['member_code'], ENT_QUOTES, 'UTF-8'), 'name' => $name, 'email' => $m['email'], 'password' => $temp]];
}
