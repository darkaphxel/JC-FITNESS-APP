<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/jc_smtp.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// Messages sent over one kept-alive SMTP connection before it is recycled.
if (!defined('JC_MAIL_MAX_PER_CONNECTION')) define('JC_MAIL_MAX_PER_CONNECTION', 50);

// Sends a real email over Gmail SMTP, synchronously — the caller waits for
// Gmail (~1–4s). Page handlers should use queueEmail() (includes/mail_queue.php)
// instead, so the user's request never waits on SMTP; sendEmail() is for
// background contexts that need the result right away (cron scripts, the
// queue worker, chunked announcement delivery, the PM "send test" button).
//
// Returns false (and logs why) instead of throwing when email is disabled in
// settings or SMTP isn't configured yet, so callers can fire-and-forget
// without wrapping every call in a try/catch.
// $attachments (optional): file paths, or ['path' => ..., 'name' => ...]
// entries; a missing file is skipped (logged) rather than failing the email.
// Log lines never include the recipient address (no personal data).
//
// Test hook: if the calling process defines JC_MAIL_CAPTURE_DIR, the message
// is fully built (attachments included) and saved there as an .eml file
// instead of being sent. Production code never defines it.
function sendEmail($to, $subject, $htmlBody, $altBody = null, array $attachments = []) {
    if (!isEmailEnabled() || jcIsUndeliverableAddress($to)) {   // no-email imports, demo/test domains (mail_queue.php)
        return false;
    }
    if (!jcMailConfigured()) {
        error_log("sendEmail skipped (SMTP not configured in .env): subject={$subject}");
        return false;
    }
    return jcMailDeliver($to, $subject, $htmlBody, $altBody, $attachments)['ok'];
}

function jcMailConfigured(): bool {
    return defined('JC_MAIL_CAPTURE_DIR') || (!empty(SMTP_USER) && !empty(SMTP_PASS));
}

// Brand logo embedded into every message as cid:jcflogo (a plain
// <img src="http://localhost/..."> would never load in the recipient's
// inbox). Uses the 400px email copy — 2x the 200px the templates display it
// at, ~20 KB. The full-size logo.png is ~520 KB and was being base64'd into
// every email (~700 KB messages, ~2s of upload each).
function jcEmailLogoPath(): ?string {
    foreach ([__DIR__ . '/../assets/images/email_logo.png', __DIR__ . '/../logo.png'] as $p) {
        if (is_file($p)) return $p;
    }
    return null;
}

// One PHPMailer per process, kept connected between messages (SMTPKeepAlive).
// Gmail's connect + EHLO + STARTTLS + AUTH handshake measured ~2.5s, so a
// loop of sends (queue worker, crons, announcement chunks) pays it once
// instead of per email. jcMailer(true) closes it — done at shutdown, after
// any failure, and every JC_MAIL_MAX_PER_CONNECTION messages.
//
// Speed choices (Gmail adds ~200ms to every SMTP reply, so round trips are
// what cost time): port 465 = TLS from the first byte, which skips the
// STARTTLS exchange and the second EHLO of port 587; AUTH PLAIN = one round
// trip instead of AUTH LOGIN's three (PHPMailer falls back by itself if a
// server doesn't offer it); JcSmtp (jc_smtp.php) pipelines each message
// into a single round trip.
function jcMailer(bool $close = false): ?PHPMailer {
    static $mail = null, $hooked = false;

    if ($close) {
        if ($mail !== null) {
            try { $mail->smtpClose(); } catch (Throwable $e) { /* already gone */ }
        }
        $mail = null;
        return null;
    }

    if ($mail === null) {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->setSMTPInstance(new JcSmtp());
        $mail->Host          = SMTP_HOST;
        $mail->SMTPAuth      = true;
        $mail->AuthType      = 'PLAIN';
        $mail->Username      = SMTP_USER;
        $mail->Password      = SMTP_PASS;
        $mail->SMTPSecure    = (int)SMTP_PORT === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port          = SMTP_PORT;
        $mail->SMTPKeepAlive = true;

        // PHPMailer's own socket timeout defaults to 300s — well past this
        // app's max_execution_time (120s, see php.ini). If Gmail is ever
        // slow/unreachable, PHP's script timer fires first and kills the
        // whole request with an uncatchable fatal error (bypasses the
        // try/catch in jcMailDeliver() entirely). Capping the socket timeout
        // well under 120s lets PHPMailer detect the failure itself and throw
        // a normal, caught PHPMailerException instead.
        $mail->Timeout = 15;

        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        // Capture mode (tests) may run without SMTP credentials — use a placeholder sender.
        $mail->setFrom(SMTP_USER !== '' ? SMTP_USER : 'capture@jcfitness.invalid', SMTP_FROM_NAME);

        if (!$hooked) {
            register_shutdown_function('jcMailer', true);
            $hooked = true;
        }
    }
    return $mail;
}

// Builds and sends one message on the shared connection. No settings/config
// gate — callers (sendEmail(), the queue worker) do that. Returns
// ['ok' => bool, 'error' => string, 'kind' => 'transient'|'permanent'|'quota'].
// 'error' never contains the recipient address.
function jcMailDeliver($to, $subject, $htmlBody, $altBody = null, array $attachments = []): array {
    static $sinceConnect = 0;
    $capture = defined('JC_MAIL_CAPTURE_DIR') ? JC_MAIL_CAPTURE_DIR : null;

    if ($sinceConnect >= JC_MAIL_MAX_PER_CONNECTION) {
        jcMailer(true);
        $sinceConnect = 0;
    }

    for ($try = 1; ; $try++) {
        $reused = false;
        $mail   = null;
        try {
            $mail = jcMailer();
            $reused = !$capture && $mail->getSMTPInstance()->connected();
            $mail->clearAllRecipients();
            $mail->clearAttachments();   // also drops the previous message's embedded logo
            $mail->addAddress($to);

            // Each logo is embedded only when the HTML references it: an
            // unreferenced inline image is dead weight, and some clients
            // (Apple Mail, some Outlook) show it as a stray "logo.png"
            // attachment. renderEmailShell() uses cid:jcflogo; the
            // dark-header renderAnnouncementEmail() uses cid:jcflogodark
            // (white lettering); plain-HTML bodies (OTP codes, resets) use neither.
            if (preg_match('/cid:jcflogo(?!dark)/', (string)$htmlBody) && ($logo = jcEmailLogoPath())) {
                $mail->addEmbeddedImage($logo, 'jcflogo', 'logo.png');
            }
            $dark = __DIR__ . '/../assets/images/email_logo_on_dark.png';
            if (strpos((string)$htmlBody, 'cid:jcflogodark') !== false && is_file($dark)) {
                $mail->addEmbeddedImage($dark, 'jcflogodark', 'logo-dark.png');
            }
            foreach ($attachments as $a) {
                $path = is_array($a) ? ($a['path'] ?? '') : (string)$a;
                $name = is_array($a) ? ($a['name'] ?? basename($path)) : basename($path);
                if ($path !== '' && is_file($path)) {
                    $mail->addAttachment($path, $name);
                } else {
                    error_log("sendEmail: attachment not found, sending without it (subject={$subject})");
                }
            }

            $mail->Subject = $subject;
            $mail->Body    = $htmlBody;
            $mail->AltBody = $altBody ?? strip_tags($htmlBody);

            if ($capture) {   // test hook — build the full message, save it, don't send
                $mail->preSend();
                if (!is_dir($capture)) mkdir($capture, 0750, true);
                file_put_contents(rtrim($capture, '/\\') . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.eml', $mail->getSentMIMEMessage());
                return ['ok' => true, 'error' => '', 'kind' => ''];
            }

            $mail->send();
            $sinceConnect++;
            return ['ok' => true, 'error' => '', 'kind' => ''];

        } catch (PHPMailerException $e) {
            $smtp  = $mail ? $mail->getSMTPInstance()->getError() : [];
            $error = trim(($mail ? $mail->ErrorInfo : $e->getMessage()) . ' ' . trim(($smtp['smtp_code'] ?? '') . ' ' . ($smtp['detail'] ?? '')));
            $error = str_ireplace((string)$to, '<recipient>', $error);
            $kind  = jcMailClassifyError($error);

            jcMailer(true);
            $sinceConnect = 0;

            // A kept-alive connection can go stale while idle (Gmail closed
            // it) and the first command on it then fails — retry exactly once
            // on a fresh connection before reporting the failure.
            if ($reused && $try === 1 && $kind === 'transient') {
                continue;
            }
            error_log("sendEmail failed (subject={$subject}): {$error}");
            return ['ok' => false, 'error' => $error, 'kind' => $kind];
        }
    }
}

// Keep the shared connection logged in while the queue worker idles, so the
// next email skips the ~2.5s handshake: NOOP if connected, reconnect if Gmail
// dropped it. Returns whether a live, authenticated connection exists.
function jcMailKeepWarm(): bool {
    if (defined('JC_MAIL_CAPTURE_DIR')) return true;
    try {
        $mail = jcMailer();
        $smtp = $mail->getSMTPInstance();
        if ($smtp->connected() && $smtp->noop()) {
            return true;
        }
        jcMailer(true);
        return jcMailer()->smtpConnect();
    } catch (Throwable $e) {
        jcMailer(true);
        error_log('mail keep-warm: reconnect failed (' . get_class($e) . ')');
        return false;
    }
}

// 'quota'     — Gmail's sending limit (~500/day on a normal account) or rate
//               limiting: retrying soon won't help, back off for a while.
// 'permanent' — the address/message itself was rejected (bad address,
//               mailbox doesn't exist, policy rejection): never retry.
// 'transient' — everything else (network, timeout, auth/config): retry.
function jcMailClassifyError(string $error): string {
    if (preg_match('/\b5\.4\.5\b|\b4\.7\.28\b|sending limit|quota|rate limit|try again later/i', $error)) {
        return 'quota';
    }
    if (stripos($error, 'Invalid address') !== false) {
        return 'permanent';
    }
    // Extended 5.x.x codes from RCPT/DATA, except the auth ones (5.7.0 /
    // 5.7.8 / 5.7.9) — a wrong App Password is a config problem to fix and retry.
    if (preg_match('/\b5\.[1-7]\.\d{1,3}\b/', $error) && !preg_match('/\b5\.7\.[089]\b|authenticat|username and password/i', $error)) {
        return 'permanent';
    }
    return 'transient';
}

require_once __DIR__ . '/mail_queue.php';
