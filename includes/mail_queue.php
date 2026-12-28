<?php
// ============================================================
// Email queue — asynchronous sending for page handlers.
//
// queueEmail() stores the message in email_queue and returns immediately; at
// the end of the request a detached `php cron/mail_worker.php` is spawned to
// send it, so the user never waits on SMTP (each email used to block its
// request for ~6s: Gmail handshake + a ~700 KB message). The worker sends
// everything due over ONE kept-alive SMTP connection, in priority order
// (codes/OTP first, bulk promos last), retrying transient failures with
// backoff, then stays warm (still logged in to Gmail, polling every 200ms)
// for MAIL_WORKER_LINGER seconds so the next emails skip the handshake;
// big backlogs get parallel helper connections. Task Scheduler runs the same
// worker every 5 minutes as a safety net for retries
// (cron/setup_scheduled_task.ps1; on the live host, an hPanel cron job).
// Where no worker can be spawned (Hostinger disables proc_open), the request
// sends the mail itself after handing its page to the browser.
//
// Required by mailer.php, so it's available wherever sendEmail() is.
// Schema: migrations/2026_10_email_queue.sql (created on first use if missing).
// ============================================================

if (!defined('JC_MAIL_MAX_ATTEMPTS')) {
    define('JC_MAIL_MAX_ATTEMPTS', 5);
    define('JC_MAIL_PRIORITY', ['high' => 1, 'normal' => 5, 'bulk' => 9]);
    // Seconds to wait after attempt N fails (transient errors).
    define('JC_MAIL_BACKOFF', [1 => 60, 2 => 300, 3 => 900, 4 => 3600]);
    // Gmail sending limit (~500/day on a normal account) or rate limiting.
    define('JC_MAIL_QUOTA_BACKOFF', 3600);
}

// Members imported without an email address sign in with a reserved address on
// this domain (includes/data_import_run.php). .invalid never resolves (RFC 2606):
// nothing is ever sent there — queueEmail() and sendEmail() drop it.
if (!defined('JC_NO_EMAIL_DOMAIN')) define('JC_NO_EMAIL_DOMAIN', 'no-email.jcfitness.invalid');
function jcIsNoEmailAddress($email): bool {
    $e = strtolower(trim((string)$email));
    return $e !== '' && substr($e, -strlen('@' . JC_NO_EMAIL_DOMAIN)) === '@' . JC_NO_EMAIL_DOMAIN;
}

// Addresses that can never receive mail: the no-email placeholder above plus
// the reserved test TLDs (RFC 2606/6761), e.g. the demo seed's
// @demo.jcfitness.test accounts. Sending to them only earns Gmail bounces and
// eats the ~500/day limit, so queueEmail() and sendEmail() skip them. Mail
// gates only — jcIsNoEmailAddress() alone still decides who must add an email.
// Capture (test) runs never send, so they still build mail for test domains.
function jcIsUndeliverableAddress($email): bool {
    $e = strtolower(trim((string)$email));
    return jcIsNoEmailAddress($e)
        || (!defined('JC_MAIL_CAPTURE_DIR') && preg_match('/\.(test|invalid|example|localhost)$/', $e));
}

// Queue an email for background delivery. Same arguments as sendEmail(), plus $opts:
//   'priority'        'high' (codes/OTP — sent first), 'normal' (default), 'bulk'
//   'expires_in'      seconds; dropped instead of sent after that (e.g. a
//                     verification code that has already expired)
//   'notification_id' notifications row to flip to Sent/Failed with the outcome
// Returns the queue id (truthy). Returns false — nothing queued — when email
// is disabled in settings or SMTP isn't configured: the same gate as
// sendEmail(), so callers can still tell the user it couldn't be sent. If the
// queue table itself is unavailable, sends inline instead (never drops mail)
// and returns sendEmail()'s result.
function queueEmail($to, $subject, $htmlBody, $altBody = null, array $attachments = [], array $opts = []) {
    if (!isEmailEnabled() || jcIsUndeliverableAddress($to)) {
        return false;
    }
    if (!jcMailConfigured()) {
        error_log("queueEmail skipped (SMTP not configured in .env): subject={$subject}");
        return false;
    }

    // The worker reads attachments later, from another process — store absolute paths.
    $files = [];
    foreach ($attachments as $a) {
        $path = is_array($a) ? ($a['path'] ?? '') : (string)$a;
        $name = is_array($a) ? ($a['name'] ?? basename($path)) : basename($path);
        $real = $path !== '' ? realpath($path) : false;
        if ($real && is_file($real)) {
            $files[] = ['path' => $real, 'name' => $name];
        } else {
            error_log("queueEmail: attachment not found, sending without it (subject={$subject})");
        }
    }

    $prio = $opts['priority'] ?? 'normal';
    $prio = is_int($prio) ? max(1, min(9, $prio)) : (JC_MAIL_PRIORITY[$prio] ?? 5);
    $expiresIn = isset($opts['expires_in']) ? max(60, (int)$opts['expires_in']) : 0;

    try {
        if (!jcMailQueueReady()) {
            throw new RuntimeException('email_queue table unavailable');
        }
        $db = Database::getInstance();
        $db->query("INSERT INTO email_queue
                        (to_email, subject, html_body, alt_body, attachments, priority, notification_id, available_at, expires_at)
                    VALUES (:to, :subject, :html, :alt, :att, :prio, :nid, NOW(), "
                    . ($expiresIn ? "NOW() + INTERVAL {$expiresIn} SECOND" : 'NULL') . ")")
           ->bind(':to', (string)$to)
           ->bind(':subject', mb_substr((string)$subject, 0, 255))
           ->bind(':html', (string)$htmlBody)
           ->bind(':alt', $altBody)
           ->bind(':att', $files ? json_encode($files) : null)
           ->bind(':prio', $prio)
           ->bind(':nid', isset($opts['notification_id']) ? (int)$opts['notification_id'] : null)
           ->execute();
        $id = (int)$db->lastInsertId();
        jcMailScheduleKick($id);
        return $id;
    } catch (Throwable $e) {
        error_log("queueEmail: queue unavailable, sending inline (subject={$subject}): " . $e->getMessage());
        return sendEmail($to, $subject, $htmlBody, $altBody, $files);
    }
}

// Whether email_queue exists, creating it from the migration file if not.
// DDL implicitly commits in MySQL, so it is never run inside a caller's open
// transaction (queueEmail() then falls back to sending inline).
function jcMailQueueReady(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $db = Database::getInstance();
        $exists = $db->query("SELECT 1 FROM information_schema.TABLES
                              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_queue'")->single();
        if (!$exists) {
            $pdo = $db->getConnection();
            $ddl = @file_get_contents(__DIR__ . '/../migrations/2026_10_email_queue.sql');
            if ($pdo->inTransaction() || !$ddl) return false;   // not cached — may succeed later
            $pdo->exec($ddl);
        }
        return $ready = true;
    } catch (Throwable $e) {
        error_log('email_queue unavailable: ' . $e->getMessage());
        return $ready = false;
    }
}

// Spawn the worker once per request, at shutdown — by then the caller's
// transaction (if any) has committed the queued rows, so the worker sees them.
function jcMailScheduleKick(int $id): void {
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        register_shutdown_function(function () use (&$ids) { jcMailKickWorker($ids); });
    }
    $ids[] = $id;
}

// Make sure a worker will send the rows this request queued. A warm worker
// (one that sent mail recently and is idling with Gmail still logged in, see
// cron/mail_worker.php) polls the queue every 200ms and touches the
// heartbeat file every second — if it's alive, it picks the rows up itself
// and nothing is spawned. Otherwise a new worker is started. $ids only
// matters in capture (test) mode.
function jcMailKickWorker(array $ids = []): void {
    $capture = defined('JC_MAIL_CAPTURE_DIR');
    if (!$capture && jcMailWarmWorkerAlive()) {
        return;
    }
    $args = $capture   // tests: capture only this process's rows, never real queued mail
        ? ['--capture=' . JC_MAIL_CAPTURE_DIR, '--ids=' . implode(',', array_map('intval', $ids))]
        : [];
    if (jcMailSpawnWorker($args)) {
        return;
    }
    // Couldn't spawn: send inline so nothing sits stranded until the
    // scheduled run. On shared hosting (Hostinger disables proc_open) this is
    // the normal path, so only an unexpected spawn failure is logged. The
    // browser gets its page first where the server allows it, so the user
    // never waits on Gmail (a sign-up email carries a ~1.3 MB contract PDF).
    if (function_exists('proc_open')) {
        error_log('mail queue: could not spawn cron/mail_worker.php — sending inline');
    }
    jcMailReleaseClient();
    jcMailProcessQueue(20.0, $capture ? $ids : null);
}

// Finish the HTTP response before an inline send: save and release the
// session (the user's next request would otherwise wait on its lock), then
// let LiteSpeed (Hostinger) or PHP-FPM send everything buffered and close
// the connection while PHP carries on sending mail. Apache mod_php and the
// CLI have neither function, so there nothing changes.
function jcMailReleaseClient(): void {
    if (PHP_SAPI === 'cli') return;
    ignore_user_abort(true);   // a closed tab must not cut the send short
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
}

// Start cron/mail_worker.php as a detached background process. proc_open()
// with stdio pointed at NUL and no proc_close(): the caller returns right
// away and the worker keeps running after it (under Apache, PHP adds
// CREATE_NO_WINDOW on Windows, so no console flashes up).
function jcMailSpawnWorker(array $args = []): bool {
    $script = realpath(__DIR__ . '/../cron/mail_worker.php');
    $php    = jcPhpCliBinary();
    if (!$script || !$php || !function_exists('proc_open')) {
        return false;
    }
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $proc = @proc_open(array_merge([$php, $script], $args),
                       [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
                       $pipes, dirname($script), null, ['bypass_shell' => true]);
    return is_resource($proc);   // deliberately no proc_close() — it would wait for the worker to finish
}

// Worker lock/heartbeat files in storage/. Capture (test) runs get their own
// set, so a test worker can never hold the real slot or fake a warm worker.
function jcMailRunFile(string $suffix): string {
    return __DIR__ . '/../storage/' . (defined('JC_MAIL_CAPTURE_DIR') ? 'mail_worker_test' : 'mail_worker') . $suffix;
}

// Heartbeat written by an idling ("warm") worker. The worker deletes it
// BEFORE its final queue check on the way out, so a request that still sees
// a fresh heartbeat after committing its row is guaranteed to be picked up.
function jcMailHeartbeatFile(): string {
    return jcMailRunFile('.alive');
}

function jcMailWarmWorkerAlive(): bool {
    $f = jcMailHeartbeatFile();
    clearstatcache(true, $f);
    $m = @filemtime($f);
    return $m !== false && time() - $m <= 3;
}

// The php CLI executable. Under Apache PHP_BINARY isn't php.exe and
// PHP_BINDIR is the build machine's path, so XAMPP's php.exe is found next to
// the loaded php.ini / ext dir. PHP_CLI_BINARY in .env overrides.
function jcPhpCliBinary(): ?string {
    $exe = DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';
    $candidates = [
        getenv('PHP_CLI_BINARY') ?: '',
        PHP_SAPI === 'cli' ? PHP_BINARY : '',
        php_ini_loaded_file() ? dirname(php_ini_loaded_file()) . DIRECTORY_SEPARATOR . $exe : '',
        dirname(PHP_EXTENSION_DIR) . DIRECTORY_SEPARATOR . $exe,
        PHP_BINDIR . DIRECTORY_SEPARATOR . $exe,
        DIRECTORY_SEPARATOR === '/' ? '/usr/bin/php' : '',   // Linux hosts (e.g. Hostinger) when the above miss
    ];
    foreach ($candidates as $c) {
        if ($c !== '' && is_file($c)) return $c;
    }
    return null;
}

// Send what's due, highest priority first, until the queue is empty or
// $budget seconds have passed. Used by cron/mail_worker.php (and inline when
// a worker can't be spawned). 'halted' = stopped early (Gmail quota, email
// disabled, SMTP not configured) — calling again right away won't help.
// $onEach runs after every message (the worker refreshes its heartbeat).
function jcMailProcessQueue(float $budget = 60.0, ?array $onlyIds = null, ?callable $onEach = null): array {
    $stats = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'halted' => false];
    if (!jcMailQueueReady()) {
        $stats['halted'] = true;
        return $stats;
    }
    $db = Database::getInstance();

    $idSql = '';
    if ($onlyIds !== null) {
        $onlyIds = array_filter(array_map('intval', $onlyIds));
        if (!$onlyIds) return $stats;
        $idSql = ' AND q.email_id IN (' . implode(',', $onlyIds) . ')';
    }

    // A worker that died mid-send leaves rows in Sending — put them back.
    $db->query("UPDATE email_queue SET status = 'Queued', locked_at = NULL
                WHERE status = 'Sending' AND locked_at < NOW() - INTERVAL 10 MINUTE")->execute();
    // Codes/links nobody can use any more — drop instead of sending late.
    $db->query("UPDATE email_queue SET status = 'Expired', html_body = NULL, alt_body = NULL, locked_at = NULL
                WHERE status = 'Queued' AND expires_at IS NOT NULL AND expires_at <= NOW()")->execute();

    if (!isEmailEnabled()) {
        // Turned off after these were queued — honour it the way sendEmail() does.
        $db->query("UPDATE notifications n JOIN email_queue q ON q.notification_id = n.notification_id
                    SET n.status = 'Failed', n.sent_at = NULL WHERE q.status = 'Queued'{$idSql}")->execute();
        $db->query("UPDATE email_queue q SET q.status = 'Failed', q.html_body = NULL, q.alt_body = NULL,
                           q.last_error = 'Email notifications are disabled in settings'
                    WHERE q.status = 'Queued'{$idSql}")->execute();
        $stats['halted'] = true;
        return $stats;
    }
    if (!jcMailConfigured()) {   // leave queued until .env is fixed
        error_log('mail queue: SMTP not configured in .env — leaving mail queued');
        $stats['halted'] = true;
        return $stats;
    }

    $start = microtime(true);
    while (microtime(true) - $start < $budget) {
        $row = $db->query("SELECT q.* FROM email_queue q
                           WHERE q.status = 'Queued' AND q.available_at <= NOW()
                             AND (q.expires_at IS NULL OR q.expires_at > NOW()){$idSql}
                           ORDER BY q.priority, q.email_id LIMIT 1")->single();
        if (!$row) break;

        $claimed = jcMailDbRetry(function () use ($db, $row) {
            $db->query("UPDATE email_queue SET status = 'Sending', locked_at = NOW(), attempts = attempts + 1
                        WHERE email_id = :id AND status = 'Queued'")
               ->bind(':id', (int)$row['email_id'])->execute();
            return $db->rowCount() === 1;
        });
        if (!$claimed) continue;   // another worker claimed it
        $attempt = (int)$row['attempts'] + 1;

        $res = jcMailDeliver($row['to_email'], $row['subject'], (string)$row['html_body'], $row['alt_body'],
                             json_decode((string)$row['attachments'], true) ?: []);

        if ($res['ok']) {
            jcMailFinish($row, 'Sent');
            $stats['sent']++;
        } elseif ($res['kind'] === 'quota') {
            // Everything else would bounce off the same limit — park this one
            // (the attempt doesn't count) and stop the run.
            jcMailRequeue($row, JC_MAIL_QUOTA_BACKOFF, $res['error'], true);
            $stats['retry']++;
            $stats['halted'] = true;
            break;
        } elseif ($res['kind'] === 'permanent' || $attempt >= JC_MAIL_MAX_ATTEMPTS) {
            jcMailFinish($row, 'Failed', $res['error']);
            $stats['failed']++;
        } else {
            jcMailRequeue($row, JC_MAIL_BACKOFF[$attempt] ?? 3600, $res['error']);
            $stats['retry']++;
        }
        if ($onEach) $onEach();
    }
    return $stats;
}

// Parallel workers updating email_queue (status sits in idx_eq_due, so each
// update also rewrites index entries next to other workers' rows) can hit an
// InnoDB deadlock (1213) or lock-wait timeout (1205). MySQL rolls the
// statement back in both cases, so retrying it is safe.
function jcMailDbRetry(callable $fn) {
    for ($try = 1; ; $try++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            if ($try >= 4 || !in_array($code, [1213, 1205], true)) throw $e;
            usleep(random_int(20000, 100000) * $try);
        }
    }
}

// Final state. Bodies are cleared — they can hold OTP codes and reset links.
function jcMailFinish(array $row, string $status, ?string $error = null): void {
    $db = Database::getInstance();
    jcMailDbRetry(function () use ($db, $row, $status, $error) {
        $db->query("UPDATE email_queue
                    SET status = :status, sent_at = " . ($status === 'Sent' ? 'NOW()' : 'NULL') . ",
                        locked_at = NULL, last_error = :err, html_body = NULL, alt_body = NULL
                    WHERE email_id = :id")
           ->bind(':status', $status)
           ->bind(':err', $error !== null ? mb_substr($error, 0, 500) : null)
           ->bind(':id', (int)$row['email_id'])
           ->execute();
    });
    if (!empty($row['notification_id'])) {
        $db->query("UPDATE notifications SET status = :status, sent_at = " . ($status === 'Sent' ? 'NOW()' : 'NULL') . "
                    WHERE notification_id = :nid")
           ->bind(':status', $status === 'Sent' ? 'Sent' : 'Failed')
           ->bind(':nid', (int)$row['notification_id'])
           ->execute();
    }
}

function jcMailRequeue(array $row, int $delaySeconds, string $error, bool $refundAttempt = false): void {
    jcMailDbRetry(function () use ($row, $delaySeconds, $error, $refundAttempt) {
        Database::getInstance()
            ->query("UPDATE email_queue
                     SET status = 'Queued', locked_at = NULL, last_error = :err,
                         available_at = NOW() + INTERVAL " . max(1, $delaySeconds) . " SECOND"
                     . ($refundAttempt ? ', attempts = GREATEST(attempts - 1, 0)' : '') . "
                     WHERE email_id = :id")
            ->bind(':err', mb_substr($error, 0, 500))
            ->bind(':id', (int)$row['email_id'])
            ->execute();
    });
}

function jcMailQueueHasDue(?array $onlyIds = null): bool {
    if (!jcMailQueueReady()) return false;
    $ids = $onlyIds !== null ? array_filter(array_map('intval', $onlyIds)) : null;
    if ($ids === []) return false;
    return (bool)Database::getInstance()
        ->query("SELECT 1 FROM email_queue
                 WHERE status = 'Queued' AND available_at <= NOW()
                   AND (expires_at IS NULL OR expires_at > NOW())"
                . ($ids ? ' AND email_id IN (' . implode(',', $ids) . ')' : '') . ' LIMIT 1')
        ->single();
}

// How many rows are due right now (counted up to $cap) — sizes the backlog
// when deciding whether to add parallel helper workers.
function jcMailQueueDueCount(int $cap = 100): int {
    if (!jcMailQueueReady()) return 0;
    $row = Database::getInstance()
        ->query("SELECT COUNT(*) AS n FROM (SELECT 1 FROM email_queue
                 WHERE status = 'Queued' AND available_at <= NOW()
                   AND (expires_at IS NULL OR expires_at > NOW()) LIMIT " . max(1, $cap) . ") d")
        ->single();
    return (int)($row['n'] ?? 0);
}

// Seconds until the next queued row becomes due (0 = now), or null if none.
function jcMailQueueNextDueIn(?array $onlyIds = null): ?int {
    if (!jcMailQueueReady()) return null;
    $ids = $onlyIds !== null ? array_filter(array_map('intval', $onlyIds)) : null;
    if ($ids === []) return null;
    $row = Database::getInstance()
        ->query("SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), MIN(available_at))) AS s
                 FROM email_queue WHERE status = 'Queued'"
                . ($ids ? ' AND email_id IN (' . implode(',', $ids) . ')' : ''))
        ->single();
    return ($row && $row['s'] !== null) ? (int)$row['s'] : null;
}

// Final rows (bodies already cleared) are kept 30 days for troubleshooting.
function jcMailQueuePurge(): void {
    if (!jcMailQueueReady()) return;
    Database::getInstance()
        ->query("DELETE FROM email_queue
                 WHERE status IN ('Sent','Failed','Expired') AND created_at < NOW() - INTERVAL 30 DAY")
        ->execute();
}
