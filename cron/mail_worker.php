<?php
// ============================================================
// JC Fitness — Email queue worker
// Place in: C:\xampp\htdocs\JC\cron\mail_worker.php
//
// Sends everything due in email_queue (see includes/mail_queue.php),
// highest priority first, over a kept-alive Gmail connection. Runs:
//   1. Automatically, detached, at the end of any request that called
//      queueEmail() — the normal path; mail goes out within about a second.
//   2. Task Scheduler every 5 minutes (cron/setup_scheduled_task.ps1) — a
//      safety net that picks up retries whose backoff has elapsed.
//   3. By hand:
//      C:\xampp\php\php.exe C:\xampp\htdocs\JC\cron\mail_worker.php
//
// Staying warm: after sending, the worker doesn't exit — it idles for
// MAIL_WORKER_LINGER seconds (.env, default 900) with Gmail still logged in
// (NOOP every 45s, reconnecting if Gmail drops it), polling the queue every
// 200ms. Mail queued meanwhile goes out in well under a second instead of
// paying the ~2.5s Gmail handshake plus a process start. While warm it
// touches storage/mail_worker.alive, so requests don't spawn new workers.
//
// Parallel helpers: when 10+ emails are due at once (e.g. a promo blast),
// up to MAIL_WORKER_CONCURRENCY - 1 helper workers (default 2) are started,
// each with its own Gmail connection; they exit when the queue is empty.
// Rows are claimed atomically, so no email is sent twice.
//
// One primary at a time (storage/mail_worker.lock); helpers use
// mail_worker_1.lock, mail_worker_2.lock, ... A worker that can't get a
// lock exits immediately. CLI only.
//
// Options: --helper        run as a parallel helper (no linger)
//   tests: --capture=DIR   save .eml files instead of sending
//          --ids=1,2,3     only process these queue rows
//          --linger=SECS   override MAIL_WORKER_LINGER (tests default to 0)
//          --budget=SECS   max run time (default 3600)
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['capture:', 'ids:', 'budget:', 'linger:', 'helper']);
if (!empty($opts['capture'])) {
    define('JC_MAIL_CAPTURE_DIR', $opts['capture']);
}
$onlyIds  = isset($opts['ids']) ? array_values(array_filter(array_map('intval', explode(',', $opts['ids'])))) : null;
$isHelper = isset($opts['helper']);
$budget   = isset($opts['budget']) ? max(5, (int)$opts['budget']) : 3600;

// Spawned from Apache, stderr goes to NUL — and php.ini's error_log points at
// C:\xampp\php\logs\, which XAMPP doesn't create — so failures would vanish.
// Log next to the lock file instead (storage/ is web-blocked; log lines never
// include recipient addresses). email_queue.last_error has the per-row reason.
$iniLog = (string)ini_get('error_log');
if ($iniLog === '' || !is_dir(dirname($iniLog))) {
    ini_set('error_log', __DIR__ . '/../storage/mail_worker.log');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';

// READ COMMITTED: no gap locks on the queue index, so parallel workers
// claiming neighbouring rows don't deadlock each other (jcMailDbRetry()
// covers whatever is left). Only this worker's own DB session.
Database::getInstance()->getConnection()->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

$linger = isset($opts['linger']) ? max(0, (int)$opts['linger'])
        : ($onlyIds !== null ? 0 : max(0, (int)(getenv('MAIL_WORKER_LINGER') ?: 900)));
$maxWorkers = max(1, min(5, (int)(getenv('MAIL_WORKER_CONCURRENCY') ?: 3)));
$helperBacklog = 10;   // due rows before helpers are worth their own handshake

// ── Take a slot ──────────────────────────────────────────────
$lock = null;
$slots = $isHelper ? ($maxWorkers > 1 ? range(1, $maxWorkers - 1) : []) : [0];
foreach ($slots as $slot) {
    $fh = @fopen(jcMailRunFile($slot === 0 ? '.lock' : "_{$slot}.lock"), 'c');
    if ($fh && flock($fh, LOCK_EX | LOCK_NB)) {
        $lock = $fh;
        break;
    }
    if ($fh) fclose($fh);
}
if (!$lock) {
    exit(0);   // primary already running (it picks up new rows itself) / all helper slots busy
}

$heartbeat = jcMailHeartbeatFile();
$beat = function () use ($heartbeat, $isHelper) {
    if (!$isHelper) @touch($heartbeat);
};
// Helpers inherit the test scope so a capture run never touches real rows.
$helperArgs = array_merge(['--helper'], defined('JC_MAIL_CAPTURE_DIR')
    ? ['--capture=' . JC_MAIL_CAPTURE_DIR] : [], $onlyIds !== null ? ['--ids=' . implode(',', $onlyIds)] : []);

$deadline     = time() + $budget;
$total        = ['sent' => 0, 'failed' => 0, 'retry' => 0];
$lastActivity = time();
$lastWarm     = time();
$lastHelpers  = 0;
$halted       = false;   // quota / disabled / crash: don't respawn on exit (would loop)

try {
    while (time() < $deadline) {
        if (jcMailQueueHasDue($onlyIds)) {
            // Big backlog — add parallel connections (at most every 20s).
            if (!$isHelper && $maxWorkers > 1 && time() - $lastHelpers >= 20
                && jcMailQueueDueCount($helperBacklog) >= $helperBacklog) {
                for ($i = 1; $i < $maxWorkers; $i++) jcMailSpawnWorker($helperArgs);
                $lastHelpers = time();
            }
            // In slices of <= 60s so the helper check above re-runs during a long backlog.
            $s = jcMailProcessQueue(min(60, max(5, $deadline - time())), $onlyIds, $beat);
            foreach ($total as $k => $_) $total[$k] += $s[$k];
            $lastActivity = $lastWarm = time();
            if ($s['halted']) {   // Gmail quota / email disabled / SMTP not configured
                $halted = true;
                break;
            }
            continue;
        }


        if ($isHelper) break;          // helpers never linger

        $warm = $linger > 0 && $total['sent'] > 0;
        if (!$warm) {
            // Not staying warm — but a first retry (60s backoff) is worth waiting for.
            $next = jcMailQueueNextDueIn($onlyIds);
            if ($next !== null && $next <= 90 && time() + $next < $deadline) {
                sleep($next + 1);
                continue;
            }
            break;
        }

        // Idle and warm: keep Gmail logged in, poll for new mail.
        if (time() - $lastActivity >= $linger) break;
        $beat();
        if (time() - $lastWarm >= 45) {
            if (!jcMailKeepWarm()) break;   // Gmail unreachable — stop holding the slot
            $lastWarm = time();
        }
        usleep(200000);
    }
} catch (Throwable $e) {
    $halted = true;
    error_log('mail_worker: stopped on ' . get_class($e) . ': ' . $e->getMessage());
}

// ── Exit ─────────────────────────────────────────────────────
// Heartbeat goes first, then the slot, then one last look: a request that
// queued mail while it still saw our heartbeat (and so didn't spawn a
// worker) is either seen here or saw no heartbeat and spawned its own.
if (!$isHelper) {
    @unlink($heartbeat);
}
flock($lock, LOCK_UN);
fclose($lock);
jcMailer(true);
if (!$isHelper && $onlyIds === null) {
    try {
        if (!$halted && jcMailQueueHasDue()) jcMailSpawnWorker();
        jcMailQueuePurge();
    } catch (Throwable $e) {
        error_log('mail_worker: exit check failed: ' . $e->getMessage());
    }
}
if (array_sum($total)) {
    echo 'mail_worker' . ($isHelper ? ' (helper)' : '') . ": sent={$total['sent']} failed={$total['failed']} retry={$total['retry']}\n";
}
