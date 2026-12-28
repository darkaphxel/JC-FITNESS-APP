<?php
// ============================================
// WEBSITE INQUIRIES — helpers for brand_ambassador/inquiries.php
//
// The homepage contact form (index.php) saves contact_inquiries rows and
// notifies the branch's BAs (notifications.reference_type = 'inquiry').
// The BA answers on the Inquiries page by Email — sent from the gym's Gmail
// account (includes/mailer.php) — or by SMS (PhilSMS, sendSMS()). Every
// reply that went out is kept in contact_inquiry_replies, so the page shows
// the whole conversation and who answered.
//
// Status: New (nobody has opened it) → Read (opened) → Replied (a reply went
// out, or a BA marked it handled). "Needs reply" = anything not Replied.
// One shared inbox per branch; an inquiry sent without a branch shows for
// every branch (index.php notified every BA about it).
// ============================================

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/comms_helpers.php';   // commsText(), commsSmsNormalize(), commsSmsSegments()

const INQ_LIST_MAX     = 500;    // newest inquiries loaded into the page
const INQ_EMAIL_MAX    = 4000;   // characters in an email reply
const INQ_SMS_SEGMENTS = 2;      // an SMS reply may use up to 2 texts (306 GSM-7 characters)

/**
 * Creates contact_inquiry_replies (migrations/2026_10_inquiry_replies.sql) and
 * the replied_by / replied_at columns when this database doesn't have them
 * yet. Checked with SHOW queries once per request; DDL (which commits any open
 * transaction) only runs when something is missing. Returns false — the page
 * then shows a notice — when that isn't possible.
 */
function inqEnsureSchema(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo = Database::getInstance()->getConnection();
        if (!$pdo->query("SHOW TABLES LIKE 'contact_inquiries'")->fetch()) {
            // The table index.php creates with the first inquiry — this page can open before anyone has written in
            $pdo->exec("CREATE TABLE IF NOT EXISTS contact_inquiries (
                inquiry_id INT AUTO_INCREMENT PRIMARY KEY,
                branch_id  INT DEFAULT NULL,
                full_name  VARCHAR(120) NOT NULL,
                email      VARCHAR(160) NOT NULL,
                phone      VARCHAR(20) DEFAULT NULL,
                message    TEXT NOT NULL,
                status     ENUM('New','Read','Replied') DEFAULT 'New',
                replied_by INT DEFAULT NULL,
                replied_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");   // explicit: MariaDB 11.x would pick utf8mb4_uca1400_ai_ci
        } else {
            $cols = array_column($pdo->query("SHOW COLUMNS FROM contact_inquiries")->fetchAll(PDO::FETCH_ASSOC), 'Field');
            if (!in_array('replied_by', $cols, true)) $pdo->exec("ALTER TABLE contact_inquiries ADD COLUMN replied_by INT DEFAULT NULL AFTER status");
            if (!in_array('replied_at', $cols, true)) $pdo->exec("ALTER TABLE contact_inquiries ADD COLUMN replied_at TIMESTAMP NULL DEFAULT NULL AFTER replied_by");
        }
        if (!$pdo->query("SHOW TABLES LIKE 'contact_inquiry_replies'")->fetch()) {
            $ddl = @file_get_contents(__DIR__ . '/../migrations/2026_10_inquiry_replies.sql');
            if (!$ddl || $pdo->inTransaction()) return $ok = false;
            $pdo->exec($ddl);
        }
        return $ok = true;
    } catch (Throwable $e) {
        error_log('inqEnsureSchema: ' . $e->getMessage());
        return $ok = false;
    }
}

// ── Display helpers ────────────────────────────────────────────────

/** "0917 123 4567" for a valid PH mobile number, else the text as typed. */
function inqPhoneLabel(string $raw): string {
    $n = normalizePhoneNumber($raw);
    return $n !== null ? substr($n, 0, 4) . ' ' . substr($n, 4, 3) . ' ' . substr($n, 7) : trim($raw);
}

function inqFirstName(string $fullName): string {
    $parts = preg_split('/\s+/u', trim($fullName));
    return $parts[0] ?? '';
}

function inqCompanyName(): string {
    return commsText(getSetting('company_name', 'JC Fitness')) ?: 'JC Fitness';
}

// ── Channels ───────────────────────────────────────────────────────

/** Why Email / SMS can't be used at all right now ('' = it can). Same gates as sendEmail() / sendSMS(). */
function inqChannelGates(): array {
    static $g = null;
    if ($g !== null) return $g;
    $smsReady = SMS_FAKE_MODE !== '' || PHILSMS_API_TOKEN !== '';
    return $g = [
        'Email' => !isEmailEnabled() ? 'Email is turned off in Settings.'
                 : (!jcMailConfigured() ? 'Email sending isn\'t set up on this server.' : ''),
        'SMS'   => !isSMSEnabled() ? 'SMS is turned off in Settings.'
                 : (!$smsReady ? 'SMS sending isn\'t set up on this server.' : ''),
    ];
}

/**
 * Per inquiry: ['Email' => ['ok', 'to', 'why', 'off'], 'SMS' => [...]] — 'to' is the address /
 * 09XXXXXXXXX number; 'off' = unavailable for everyone (Settings / server), not just this person.
 */
function inqChannels(array $inq): array {
    $gates = inqChannelGates();
    $email = commsText($inq['email'] ?? '');
    $phone = normalizePhoneNumber(commsText($inq['phone'] ?? ''));
    $emailWhy = $gates['Email'] ?: (!filter_var($email, FILTER_VALIDATE_EMAIL) ? 'No valid email address.'
              : (jcIsUndeliverableAddress($email) ? 'This address can\'t receive email.' : ''));
    $smsWhy = $gates['SMS'] ?: ($phone === null ? 'No valid mobile number.' : '');
    return [
        'Email' => ['ok' => $emailWhy === '', 'to' => $email, 'why' => $emailWhy, 'off' => $gates['Email'] !== ''],
        'SMS'   => ['ok' => $smsWhy === '', 'to' => $phone ?? '', 'why' => $smsWhy, 'off' => $gates['SMS'] !== ''],
    ];
}

// ── Loading ────────────────────────────────────────────────────────

/** One inquiry this branch may see (its own, or one sent without a branch), or null. */
function inqFind(int $id, int $branchId): ?array {
    $row = Database::getInstance()
        ->query("SELECT * FROM contact_inquiries WHERE inquiry_id = :id AND (branch_id = :bid OR branch_id IS NULL)")
        ->bind(':id', $id)->bind(':bid', $branchId)->single();
    return $row ?: null;
}

/**
 * The branch's inquiries, newest first (or just $onlyId), shaped for the page:
 * decoded text (index.php stores it HTML-encoded), replies oldest first, and
 * which reply channels work for each person.
 */
function inqLoad(int $branchId, int $onlyId = 0): array {
    $db = Database::getInstance();
    $q = $db->query("SELECT ci.inquiry_id, ci.branch_id, ci.full_name, ci.email, ci.phone, ci.message, ci.status,
                            ci.replied_at, ci.created_at, b.branch_name, ru.first_name AS rb_first, ru.last_name AS rb_last
                     FROM contact_inquiries ci
                     LEFT JOIN branches b ON b.branch_id = ci.branch_id
                     LEFT JOIN users ru ON ru.user_id = ci.replied_by
                     WHERE (ci.branch_id = :bid OR ci.branch_id IS NULL)" . ($onlyId > 0 ? ' AND ci.inquiry_id = :id' : '') . "
                     ORDER BY ci.created_at DESC, ci.inquiry_id DESC
                     LIMIT " . INQ_LIST_MAX)
            ->bind(':bid', $branchId);
    if ($onlyId > 0) $q->bind(':id', $onlyId);
    $rows = $q->resultSet();
    if (!$rows) return [];

    $ids = implode(',', array_map(function ($r) { return (int)$r['inquiry_id']; }, $rows));
    $replies = [];
    foreach ($db->query("SELECT r.reply_id, r.inquiry_id, r.channel, r.sent_to, r.message, r.created_at, u.first_name, u.last_name
                         FROM contact_inquiry_replies r LEFT JOIN users u ON u.user_id = r.sent_by
                         WHERE r.inquiry_id IN ($ids) ORDER BY r.created_at, r.reply_id")->resultSet() as $p) {
        $replies[(int)$p['inquiry_id']][] = [
            'id'      => (int)$p['reply_id'],
            'channel' => $p['channel'],
            'to'      => $p['channel'] === 'SMS' ? inqPhoneLabel((string)$p['sent_to']) : (string)$p['sent_to'],
            'message' => (string)$p['message'],
            'created' => $p['created_at'],
            'by'      => trim(commsText($p['first_name']) . ' ' . commsText($p['last_name'])) ?: 'Former staff',
        ];
    }

    $out = [];
    foreach ($rows as $r) {
        $id   = (int)$r['inquiry_id'];
        $name = commsText($r['full_name']) ?: 'Website visitor';
        $out[] = [
            'id'        => $id,
            'name'      => $name,
            'first'     => inqFirstName($name),
            'email'     => commsText($r['email']),
            'phone'     => inqPhoneLabel(commsText($r['phone'] ?? '')),
            'message'   => commsText($r['message']),
            'status'    => in_array($r['status'], ['New', 'Read', 'Replied'], true) ? $r['status'] : 'New',
            'created'   => $r['created_at'],
            'repliedAt' => $r['replied_at'],
            'repliedBy' => trim(commsText($r['rb_first']) . ' ' . commsText($r['rb_last'])),
            'branch'    => $r['branch_id'] === null ? '' : commsText($r['branch_name']),
            'replies'   => $replies[$id] ?? [],
            'channels'  => inqChannels($r),
        ];
    }
    return $out;
}

/** The signed-in BA and their branch, for the reply signature. */
function inqSender(int $userId, int $branchId): array {
    $r = Database::getInstance()
        ->query("SELECT u.first_name, u.last_name, b.branch_name, b.contact_number, b.address, b.city, b.province
                 FROM users u LEFT JOIN branches b ON b.branch_id = :bid WHERE u.user_id = :uid")
        ->bind(':bid', $branchId)->bind(':uid', $userId)->single() ?: [];
    $address = commsText($r['address'] ?? '');
    foreach (['city', 'province'] as $k) {
        $part = commsText($r[$k] ?? '');
        if ($part !== '' && stripos($address, $part) === false) $address .= ($address !== '' ? ', ' : '') . $part;
    }
    return [
        'first'   => commsText($r['first_name'] ?? '') ?: inqCompanyName(),
        'branch'  => commsText($r['branch_name'] ?? '') ?: inqCompanyName(),
        'phone'   => commsText($r['contact_number'] ?? ''),
        'address' => $address,
    ];
}

// ── Reply text ─────────────────────────────────────────────────────

function inqSmsSignature(): string {
    return '- ' . (commsSmsNormalize(inqCompanyName()) ?: 'JC Fitness');
}

/**
 * The reply as it goes out by SMS, before the signature: GSM-7 characters
 * only (commsSmsNormalize — one emoji would cut a text from 160 to 70
 * characters), line breaks kept, at most one blank line in a row.
 * Mirrored by smsBody() in inquiries.php's script, which counts the texts.
 */
function inqSmsBody(string $text): string {
    $out = [];
    foreach (preg_split('/\R/u', $text) as $line) {
        $line = commsSmsNormalize($line);
        if ($line === '' && (!$out || end($out) === '')) continue;
        $out[] = $line;
    }
    while ($out && end($out) === '') array_pop($out);
    return implode("\n", $out);
}

function inqSmsFull(string $body): string {
    return $body . "\n" . inqSmsSignature();
}

/** [subject, html, plain text] of an email reply (shared branded shell, includes/email_templates.php). */
function inqReplyEmail(string $text, array $inq, array $sender): array {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $company = inqCompanyName();
    $when    = date('M j, Y', strtotime((string)$inq['created_at']));
    $orig    = commsText($inq['message']);
    $contact = array_values(array_filter([$sender['phone'] !== '' ? inqPhoneLabel($sender['phone']) : '', $sender['address']]));

    $badge    = renderBadge('💬 REPLY TO YOUR INQUIRY', 'dark');
    $bodyHtml = nl2br($h($text));
    $sigHtml  = '<strong style="color:#0d0d0d;">' . $h($sender['first']) . '</strong><br>' . $h($sender['branch'])
              . ($contact ? '<br><span style="color:#999999;font-size:12.5px;">' . $h(implode(' · ', $contact)) . '</span>' : '');
    $origHtml = nl2br($h($orig));
    $whenHtml = $h($when);

    $inner = <<<HTML
          {$badge}
          <div style="margin:18px 0 0;color:#333333;font-size:14.5px;line-height:1.7;">{$bodyHtml}</div>
          <p style="margin:22px 0 0;color:#666666;font-size:13.5px;line-height:1.55;">{$sigHtml}</p>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:26px 0 0;border-left:3px solid #e5e5e5;">
            <tr>
              <td style="padding:2px 0 2px 14px;">
                <div style="font-size:11.5px;color:#999999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px;">Your message &middot; {$whenHtml}</div>
                <div style="font-size:13.5px;color:#666666;line-height:1.6;">{$origHtml}</div>
              </td>
            </tr>
          </table>
HTML;

    $alt = $text . "\n\n— " . $sender['first'] . "\n" . $sender['branch']
         . ($contact ? "\n" . implode(' · ', $contact) : '')
         . "\n\nYour message ({$when}):\n" . $orig;
    return ['Re: Your inquiry to ' . $company, renderEmailShell($inner), $alt];
}

/**
 * Sends one reply right away (the BA sees the real outcome) and returns
 * ['ok' => true, 'to' => address/number, 'stored' => text kept in the thread]
 * or ['ok' => false, 'message' => why]. Email goes through jcMailDeliver(),
 * so Gmail's daily limit is told apart from a bad address.
 */
function inqDeliver(array $inq, string $channel, string $text, array $sender): array {
    $ch = inqChannels($inq)[$channel] ?? null;
    if ($ch === null) return ['ok' => false, 'message' => 'Choose Email or SMS.'];
    if (!$ch['ok'])   return ['ok' => false, 'message' => $ch['why']];

    if ($channel === 'Email') {
        [$subject, $html, $alt] = inqReplyEmail($text, $inq, $sender);
        $res = jcMailDeliver($ch['to'], $subject, $html, $alt);
        if (!empty($res['ok'])) return ['ok' => true, 'to' => $ch['to'], 'stored' => $text];
        $kind = $res['kind'] ?? '';
        return ['ok' => false, 'message' => $kind === 'quota' ? 'Gmail\'s daily sending limit has been reached. Try again later, or reply by SMS.'
                                          : ($kind === 'permanent' ? 'Gmail rejected this email address. Check it, or reply by SMS.'
                                          : 'The email could not be sent right now. Please try again.')];
    }

    $body = inqSmsBody($text);
    if (!sendSMS($ch['to'], inqSmsFull($body))) {
        return ['ok' => false, 'message' => 'The SMS gateway did not accept this message. Please try again.'];
    }
    return ['ok' => true, 'to' => $ch['to'], 'stored' => $body];
}

// ── Status + the BA's bell ─────────────────────────────────────────

function inqUnreadCount(int $userId): int {
    $r = Database::getInstance()
        ->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id = :uid AND notification_type = 'In-App' AND status != 'Read'")
        ->bind(':uid', $userId)->single();
    return (int)($r['c'] ?? 0);
}

/**
 * Marks the in-app notifications about one inquiry read: the signed-in BA's
 * own, or every BA's once it has been answered. Returns the BA's bell state
 * for baBellSync() in the shell: ['read' => their notification ids, 'unread' => count].
 */
function inqNotifsRead(int $inquiryId, int $userId, bool $everyone): array {
    $db = Database::getInstance();
    $mine = array_map('intval', array_column($db->query("SELECT notification_id FROM notifications
                WHERE reference_type = 'inquiry' AND reference_id = :id AND user_id = :uid AND status != 'Read'")
        ->bind(':id', $inquiryId)->bind(':uid', $userId)->resultSet(), 'notification_id'));
    $q = $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                     WHERE reference_type = 'inquiry' AND reference_id = :id AND status != 'Read'" . ($everyone ? '' : ' AND user_id = :uid'))
            ->bind(':id', $inquiryId);
    if (!$everyone) $q->bind(':uid', $userId);
    $q->execute();
    return ['read' => $mine, 'unread' => inqUnreadCount($userId)];
}

/** Records a reply that went out and marks the inquiry Replied. */
function inqRecordReply(int $inquiryId, string $channel, string $to, string $message, int $userId): void {
    $db = Database::getInstance();
    $db->query("INSERT INTO contact_inquiry_replies (inquiry_id, channel, sent_to, message, sent_by)
                VALUES (:id, :ch, :to, :msg, :uid)")
       ->bind(':id', $inquiryId)->bind(':ch', $channel)->bind(':to', mb_substr($to, 0, 160))
       ->bind(':msg', $message)->bind(':uid', $userId)->execute();
    inqSetReplied($inquiryId, $userId, true);
}

/** Replied (by $userId, now) — or back to Read when $replied is false. */
function inqSetReplied(int $inquiryId, int $userId, bool $replied): void {
    $db = Database::getInstance();
    if ($replied) {
        $db->query("UPDATE contact_inquiries SET status = 'Replied', replied_by = :uid, replied_at = NOW() WHERE inquiry_id = :id")
           ->bind(':uid', $userId)->bind(':id', $inquiryId)->execute();
    } else {
        $db->query("UPDATE contact_inquiries SET status = 'Read', replied_by = NULL, replied_at = NULL WHERE inquiry_id = :id")
           ->bind(':id', $inquiryId)->execute();
    }
}

/** Deletes an inquiry, its replies and every BA's notification about it. Returns the bell state (['removed', 'unread']). */
function inqDelete(int $inquiryId, int $branchId, int $userId): array {
    $db = Database::getInstance();
    $mine = array_map('intval', array_column($db->query("SELECT notification_id FROM notifications
                WHERE reference_type = 'inquiry' AND reference_id = :id AND user_id = :uid")
        ->bind(':id', $inquiryId)->bind(':uid', $userId)->resultSet(), 'notification_id'));
    $db->beginTransaction();
    try {
        $db->query("DELETE FROM notifications WHERE reference_type = 'inquiry' AND reference_id = :id")->bind(':id', $inquiryId)->execute();
        $db->query("DELETE FROM contact_inquiry_replies WHERE inquiry_id = :id")->bind(':id', $inquiryId)->execute();
        $db->query("DELETE FROM contact_inquiries WHERE inquiry_id = :id AND (branch_id = :bid OR branch_id IS NULL)")
           ->bind(':id', $inquiryId)->bind(':bid', $branchId)->execute();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return ['removed' => $mine, 'unread' => inqUnreadCount($userId)];
}
