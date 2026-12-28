<?php
// ============================================
// COMMUNICATIONS HELPERS
// Shared by includes/comms_page.php — the PM's Communications and the Brand
// Ambassador's Announcements — and their AJAX actions: who an announcement
// goes to, the people picker, SMS text + credit math, the resumable
// Email/SMS delivery queue, and each sender's template stars / use counts.
//
// Audience spec (one shape everywhere — preview, send and label):
//   ['type' => all|members|staff|branch|people,
//    'status' => null|Active|Expiring|Expired   (members),
//    'role' => all|trainer|brand_ambassador      (staff),
//    'branch_id' => null|int                      (members, staff, branch),
//    'ids' => int[]                               (people)]
// The sender is never a recipient of their own announcement.
//
// $scope (int branch id, Brand Ambassadors): every audience is limited to
// that branch — 'all' becomes the branch, the branch can't be changed, hand-
// picked people outside it are dropped, and project managers are never
// recipients or search results. Enforced here, whatever the page sends.
// ============================================

require_once __DIR__ . '/functions.php';

const COMMS_TITLE_MAX = 150;
const COMMS_BODY_MAX  = 2000;
const COMMS_PICK_MAX  = 2000;   // hand-picked recipients per announcement
const COMMS_SMS_SUFFIX = ' More in the JC Fitness app.';

/**
 * Applies migrations/2026_10_communications_hub.sql if this database
 * hasn't had it yet (checked once per request). Returns false — and the
 * page shows a "database update needed" notice — if that isn't possible.
 */
function commsEnsureSchema(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $db = Database::getInstance();
    try {
        $cols = [];
        foreach ($db->query("SHOW COLUMNS FROM announcements")->resultSet() as $c) $cols[$c['Field']] = (string)$c['Type'];
        $hasQueue = (bool)$db->query("SHOW TABLES LIKE 'announcement_deliveries'")->single();
        $type = $cols['target_type'] ?? '';
        if (strpos($type, "'custom'") === false || strpos($type, "'staff'") === false) {
            $db->query("UPDATE announcements SET target_type = 'members_only' WHERE target_type = ''")->execute();
            $db->query("ALTER TABLE announcements MODIFY COLUMN target_type
                        ENUM('trainer','branch','all','branch_ambassadors','trainers_only','members_only','staff','custom') NOT NULL DEFAULT 'branch'")->execute();
        }
        if (!isset($cols['audience_label'])) {
            $db->query("ALTER TABLE announcements ADD COLUMN IF NOT EXISTS audience_label VARCHAR(255) NULL DEFAULT NULL AFTER target_id")->execute();
        }
        if (!isset($cols['recipient_count'])) {
            $db->query("ALTER TABLE announcements ADD COLUMN IF NOT EXISTS recipient_count INT UNSIGNED NULL DEFAULT NULL AFTER delivery_channel")->execute();
        }
        if (!$hasQueue) {
            $db->query("CREATE TABLE IF NOT EXISTS announcement_deliveries (
                delivery_id     INT(11) NOT NULL AUTO_INCREMENT,
                announcement_id INT(11) NOT NULL,
                user_id         INT(11) NOT NULL,
                channel         ENUM('Email','SMS') NOT NULL,
                status          ENUM('Queued','Sending','Sent','Failed') NOT NULL DEFAULT 'Queued',
                attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
                last_error      VARCHAR(255) NULL DEFAULT NULL,
                sent_at         DATETIME NULL DEFAULT NULL,
                updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (delivery_id),
                UNIQUE KEY uq_ann_user_channel (announcement_id, user_id, channel),
                KEY idx_ann_status (announcement_id, status),
                KEY idx_andel_user (user_id),
                CONSTRAINT fk_andel_ann  FOREIGN KEY (announcement_id) REFERENCES announcements (announcement_id) ON DELETE CASCADE,
                CONSTRAINT fk_andel_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")->execute();
            $db->query("ALTER TABLE notifications ADD KEY IF NOT EXISTS idx_notif_ref (reference_type, reference_id)")->execute();
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('commsEnsureSchema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

// ── Template stars / use counts (per sender) ───────────────────────
// comms_template_prefs: one row per user + template id (ids from
// announcement_template_library.php). Starred templates lead the template
// library and the composer's "Start from" row; use_count (bumped when an
// announcement written from that template is SENT) fills "Frequently used".
// migrations/2026_10_comms_template_prefs.sql — also applied here on first
// use. If the table can't be made, stars just aren't kept (nothing else breaks).

/** True once comms_template_prefs exists (created on first call if missing). */
function commsTemplatePrefsReady(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $db = Database::getInstance();
    try {
        if (!$db->query("SHOW TABLES LIKE 'comms_template_prefs'")->single()) {
            $db->query("CREATE TABLE IF NOT EXISTS comms_template_prefs (
                user_id      INT(11) NOT NULL,
                template_id  VARCHAR(40) NOT NULL,
                starred      TINYINT(1) NOT NULL DEFAULT 0,
                use_count    INT UNSIGNED NOT NULL DEFAULT 0,
                last_used_at DATETIME NULL DEFAULT NULL,
                updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, template_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")->execute();   // explicit: MariaDB 11.x would pick utf8mb4_uca1400_ai_ci
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('commsTemplatePrefsReady: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** ['starred' => [id, …] (newest star first), 'uses' => [id => n], 'last' => [id => 'Y-m-d H:i:s']] for one user. */
function commsTemplatePrefs(int $uid): array {
    $out = ['starred' => [], 'uses' => [], 'last' => []];
    if (!commsTemplatePrefsReady()) return $out;
    try {
        foreach (Database::getInstance()->query("SELECT template_id, starred, use_count, last_used_at FROM comms_template_prefs
                                                  WHERE user_id = :u ORDER BY updated_at DESC")->bind(':u', $uid)->resultSet() as $r) {
            if ((int)$r['starred'] === 1) $out['starred'][] = $r['template_id'];
            if ((int)$r['use_count'] > 0) { $out['uses'][$r['template_id']] = (int)$r['use_count']; $out['last'][$r['template_id']] = $r['last_used_at']; }
        }
    } catch (Throwable $e) {
        error_log('commsTemplatePrefs: ' . $e->getMessage());
    }
    return $out;
}

/** Stars / unstars a template for one user. */
function commsTemplateStar(int $uid, string $tplId, bool $on): bool {
    if (!commsTemplatePrefsReady()) return false;
    Database::getInstance()->query("INSERT INTO comms_template_prefs (user_id, template_id, starred) VALUES (:u, :t, :s)
                                    ON DUPLICATE KEY UPDATE starred = VALUES(starred)")
        ->bind(':u', $uid)->bind(':t', $tplId)->bind(':s', $on ? 1 : 0)->execute();
    return true;
}

/** Counts one send of an announcement written from this template. Never throws. */
function commsTemplateUsed(int $uid, string $tplId): void {
    if (!commsTemplatePrefsReady()) return;
    try {
        Database::getInstance()->query("INSERT INTO comms_template_prefs (user_id, template_id, use_count, last_used_at) VALUES (:u, :t, 1, NOW())
                                        ON DUPLICATE KEY UPDATE use_count = use_count + 1, last_used_at = NOW()")
            ->bind(':u', $uid)->bind(':t', $tplId)->execute();
    } catch (Throwable $e) {
        error_log('commsTemplateUsed: ' . $e->getMessage());
    }
}

/** Legacy sanitize() stored some names HTML-encoded — decode for display/JSON (callers escape again). */
function commsText($s): string {
    return trim(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8'));
}

/** [branch_id => name] for active branches. */
function commsBranches(): array {
    static $b = null;
    if ($b !== null) return $b;
    $b = [];
    foreach (Database::getInstance()->query("SELECT branch_id, branch_name FROM branches WHERE is_active = 1 ORDER BY branch_name")->resultSet() as $r) {
        $b[(int)$r['branch_id']] = commsText($r['branch_name']);
    }
    return $b;
}

/**
 * Validates the audience fields of a request ($_POST). Throws
 * InvalidArgumentException with a message meant for the sender.
 * $scope: a Brand Ambassador's branch — see the header.
 */
function commsAudienceSpec(array $in, ?int $scope = null): array {
    $type = (string)($in['audience'] ?? '');
    if ($scope && $type === 'all') $type = 'branch';   // a BA's "everyone" is their branch
    $spec = ['type' => $type, 'status' => null, 'role' => null, 'branch_id' => null, 'ids' => []];
    $branch = $scope ?: (int)($in['branch_id'] ?? 0);
    if (!$scope && $branch > 0 && !isset(commsBranches()[$branch])) {
        throw new InvalidArgumentException('That branch is no longer active. Please choose another.');
    }
    $branch = $branch > 0 ? $branch : null;

    switch ($type) {
        case 'all':
            break;
        case 'members':
            $st = (string)($in['member_status'] ?? '');
            if ($st !== '' && !in_array($st, ['Active', 'Expiring', 'Expired'], true)) {
                throw new InvalidArgumentException('Choose a valid member status.');
            }
            $spec['status'] = $st !== '' ? $st : null;
            $spec['branch_id'] = $branch;
            break;
        case 'staff':
            $role = (string)($in['staff_role'] ?? 'all');
            $spec['role'] = in_array($role, ['all', 'trainer', 'brand_ambassador'], true) ? $role : 'all';
            $spec['branch_id'] = $branch;
            break;
        case 'branch':
            if (!$branch) throw new InvalidArgumentException('Choose which branch should receive this.');
            $spec['branch_id'] = $branch;
            break;
        case 'people':
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($in['recipient_ids'] ?? ''))), function ($i) { return $i > 0; })));
            if (!$ids) throw new InvalidArgumentException('Pick at least one person to send to.');
            if (count($ids) > COMMS_PICK_MAX) {
                throw new InvalidArgumentException('You can pick up to ' . number_format(COMMS_PICK_MAX) . ' people. For bigger groups, use Members, Staff or Branch instead.');
            }
            $spec['ids'] = $ids;
            break;
        default:
            throw new InvalidArgumentException('Choose who should receive this announcement.');
    }
    return $spec;
}

/** announcements columns for a spec: target_type (live enum values), member_status_filter, branch_id. */
function commsTargetColumns(array $spec): array {
    switch ($spec['type']) {
        case 'members': return ['members_only', $spec['status'], $spec['branch_id']];
        case 'staff':   return [['trainer' => 'trainers_only', 'brand_ambassador' => 'branch_ambassadors'][$spec['role']] ?? 'staff', null, $spec['branch_id']];
        case 'branch':  return ['branch', null, $spec['branch_id']];
        case 'people':  return ['custom', null, null];
        default:        return ['all', null, null];
    }
}

/**
 * Group audiences (Everyone, a branch) reach staff plus members with a real
 * membership — not unapproved (Pending) or Terminated sign-ups, same rule as
 * the Members audience. Needs "LEFT JOIN members m" and "roles r".
 */
function commsEveryoneWhere(): string {
    return "(r.role_name <> 'member' OR (m.member_id IS NOT NULL AND " . memberStatusWhereClause(null) . '))';
}

/** Active users an announcement with this spec reaches (never the sender; within $scope's branch when set). */
function commsResolveRecipients(array $spec, int $senderId, ?int $scope = null): array {
    $sql = "SELECT u.user_id, u.first_name, u.last_name, u.email, u.contact_number, u.branch_id, r.role_name
            FROM users u JOIN roles r ON r.role_id = u.role_id";
    $where = ['u.is_active = 1', 'u.user_id <> :sender'];
    $binds = [':sender' => $senderId];
    if ($scope) {
        $where[] = 'u.branch_id = :scope';
        $where[] = "r.role_name <> 'project_manager'";
        $binds[':scope'] = (int)$scope;
    }

    switch ($spec['type']) {
        case 'all':
        case 'branch':
            $sql .= ' LEFT JOIN members m ON m.user_id = u.user_id';
            $where[] = commsEveryoneWhere();
            break;
        case 'members':
            $sql .= ' JOIN members m ON m.user_id = u.user_id';
            $where[] = memberStatusWhereClause($spec['status']);
            break;
        case 'staff':
            $where[] = ['trainer' => "r.role_name = 'trainer'", 'brand_ambassador' => "r.role_name = 'brand_ambassador'"][$spec['role']]
                    ?? "r.role_name IN ('trainer','brand_ambassador','project_manager')";
            break;
        case 'people':
            $ph = [];
            foreach ($spec['ids'] as $i => $id) { $ph[] = ':p' . $i; $binds[':p' . $i] = (int)$id; }
            $where[] = 'u.user_id IN (' . implode(',', $ph) . ')';
            break;
    }
    if (!empty($spec['branch_id']) && $spec['type'] !== 'people' && $spec['type'] !== 'all') {
        $where[] = 'u.branch_id = :bid';
        $binds[':bid'] = (int)$spec['branch_id'];
    }

    $q = Database::getInstance()->query($sql . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY u.first_name, u.last_name, u.user_id');
    foreach ($binds as $k => $v) $q->bind($k, $v);
    return $q->resultSet();
}

function commsFullName(array $r): string {
    return trim(commsText($r['first_name'] ?? '') . ' ' . commsText($r['last_name'] ?? '')) ?: 'Unnamed user';
}

/** "Members · Expiring in 7 days · Main Branch", "Ana Cruz, Ben Tan +3 more" … (≤ 255 chars). */
function commsAudienceLabel(array $spec, array $recipients): string {
    $branches = commsBranches();
    $at = !empty($spec['branch_id']) ? ($branches[(int)$spec['branch_id']] ?? 'a branch') : null;
    switch ($spec['type']) {
        case 'members':
            $parts = ['Members'];
            if ($spec['status']) $parts[] = ['Active' => 'Active', 'Expiring' => 'Expiring in 7 days', 'Expired' => 'Expired'][$spec['status']];
            if ($at) $parts[] = $at;
            $label = implode(' · ', $parts);
            break;
        case 'staff':
            $label = ['trainer' => 'Trainers', 'brand_ambassador' => 'Club admins'][$spec['role']] ?? 'All staff';
            if ($at) $label .= ' · ' . $at;
            break;
        case 'branch':
            $label = 'Everyone at ' . ($at ?? 'a branch');
            break;
        case 'people':
            $names = array_map('commsFullName', array_slice($recipients, 0, 3));
            if (count($recipients) <= 3) $label = implode(', ', $names);
            else $label = implode(', ', array_slice($names, 0, 2)) . ' +' . number_format(count($recipients) - 2) . ' more';
            if ($label === '') $label = 'Selected people';
            break;
        default:
            $label = 'Everyone';
    }
    return mb_substr($label, 0, 255);
}

/** Counts shown in Compose's summary before sending. */
function commsSummary(array $recipients): array {
    $by = ['member' => 0, 'trainer' => 0, 'brand_ambassador' => 0, 'project_manager' => 0];
    $email = 0; $sms = 0;
    foreach ($recipients as $r) {
        $role = (string)$r['role_name'];
        $by[$role] = ($by[$role] ?? 0) + 1;
        if (filter_var(trim((string)$r['email']), FILTER_VALIDATE_EMAIL)) $email++;
        if (normalizePhoneNumber($r['contact_number'] ?? '') !== null) $sms++;
    }
    return [
        'count'   => count($recipients),
        'by_role' => $by,
        'email'   => $email,
        'sms'     => $sms,
        'sample'  => array_map('commsFullName', array_slice($recipients, 0, 5)),
    ];
}

/**
 * People picker search. $f: q, role (member|trainer|brand_ambassador|project_manager|''),
 * branch_id, status (Active|Expiring|Expired|'' — members only).
 * Returns ['total' => int, 'rows' => [...]]; $all = every match (up to COMMS_PICK_MAX) for "Select all".
 * $scope: a Brand Ambassador's branch (no other branch, no project managers).
 */
function commsSearchPeople(array $f, int $senderId, int $limit = 30, int $offset = 0, bool $all = false, ?int $scope = null): array {
    $roles = $scope ? ['member', 'trainer', 'brand_ambassador'] : ['member', 'trainer', 'brand_ambassador', 'project_manager'];
    $role = in_array($f['role'] ?? '', $roles, true) ? $f['role'] : '';
    $status = in_array($f['status'] ?? '', ['Active', 'Expiring', 'Expired'], true) ? $f['status'] : '';
    if ($status !== '') $role = 'member';
    $branch = $scope ?: (int)($f['branch_id'] ?? 0);

    $from = " FROM users u JOIN roles r ON r.role_id = u.role_id
              LEFT JOIN branches b ON b.branch_id = u.branch_id
              LEFT JOIN members m ON m.user_id = u.user_id";
    $where = ['u.is_active = 1', 'u.user_id <> :sender'];
    $binds = [':sender' => $senderId];
    if ($scope) $where[] = "r.role_name <> 'project_manager'";
    if ($role !== '') { $where[] = 'r.role_name = :role'; $binds[':role'] = $role; }
    if ($branch > 0) { $where[] = 'u.branch_id = :bid'; $binds[':bid'] = $branch; }
    if ($status !== '') $where[] = memberStatusWhereClause($status);

    $terms = preg_split('/\s+/', trim(mb_substr((string)($f['q'] ?? ''), 0, 80)), -1, PREG_SPLIT_NO_EMPTY);
    foreach (array_slice($terms, 0, 5) as $i => $t) {
        $like = '%' . addcslashes($t, '%_\\') . '%';
        $digits = preg_replace('/\D/', '', $t);
        $or = ["CONCAT(u.first_name, ' ', u.last_name) LIKE :t{$i}", "u.email LIKE :t{$i}", "m.member_code LIKE :t{$i}"];
        if (strlen($digits) >= 3) { $or[] = "REPLACE(REPLACE(u.contact_number, ' ', ''), '-', '') LIKE :d{$i}"; $binds[":d{$i}"] = '%' . $digits . '%'; }
        $where[] = '(' . implode(' OR ', $or) . ')';
        $binds[":t{$i}"] = $like;
    }
    $whereSql = ' WHERE ' . implode(' AND ', $where);
    $db = Database::getInstance();

    $q = $db->query('SELECT COUNT(*) AS c' . $from . $whereSql);
    foreach ($binds as $k => $v) $q->bind($k, $v);
    $total = (int)($q->single()['c'] ?? 0);

    $q = $db->query("SELECT u.user_id, u.first_name, u.last_name, u.email, u.contact_number, r.role_name,
                            b.branch_name, m.membership_status, m.membership_end_date" . $from . $whereSql .
                    ' ORDER BY u.first_name, u.last_name, u.user_id LIMIT :lim OFFSET :off');
    foreach ($binds as $k => $v) $q->bind($k, $v);
    $q->bind(':lim', $all ? COMMS_PICK_MAX : max(1, min(50, $limit)), PDO::PARAM_INT)
      ->bind(':off', $all ? 0 : max(0, $offset), PDO::PARAM_INT);

    $today = date('Y-m-d'); $week = date('Y-m-d', strtotime('+7 days'));
    $rows = [];
    foreach ($q->resultSet() as $r) {
        $st = $r['membership_status'] ?? null;
        if ($st === 'Active' && !empty($r['membership_end_date']) && $r['membership_end_date'] >= $today && $r['membership_end_date'] <= $week) $st = 'Expiring';
        $rows[] = [
            'id'     => (int)$r['user_id'],
            'name'   => commsFullName($r),
            'role'   => (string)$r['role_name'],
            'branch' => commsText($r['branch_name'] ?? ''),
            'status' => $r['role_name'] === 'member' ? $st : null,
            'email'  => (bool)filter_var(trim((string)$r['email']), FILTER_VALIDATE_EMAIL),
            'phone'  => normalizePhoneNumber($r['contact_number'] ?? '') !== null,
        ];
    }
    return ['total' => $total, 'rows' => $rows];
}

// ── SMS text + credit math ─────────────────────────────────────────
// Kept in step with smsText()/smsSegments() in communications.php's
// script, which previews exactly what goes out. One non-GSM character
// (emoji, "—", curly quotes) switches a whole SMS to UCS-2, cutting a
// segment from 160 to 70 characters — so punctuation is plain-ASCII'd
// and anything else outside GSM-7 is dropped before counting or sending.

function commsSmsNormalize(string $s): string {
    $s = strtr($s, [
        "\u{2014}" => '-', "\u{2013}" => '-', "\u{2012}" => '-', "\u{2212}" => '-',
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2032}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
        "\u{2026}" => '...', "\u{00A0}" => ' ', "\u{2022}" => '-', "\u{00B7}" => '-',
        "\u{20B1}" => 'PHP ',
    ]);
    // GSM 03.38 basic + extension characters; everything else is removed
    $s = preg_replace('/[^\n\r @£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&\'()*+,\-.\/0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\\\\[~\]|€]/u', '', $s);
    return trim(preg_replace('/\s+/u', ' ', (string)$s));
}

function commsSmsText(string $title, string $body, string $priority): string {
    $full = commsSmsNormalize(($priority === 'Urgent' ? 'URGENT: ' : '') . $title . ': ' . $body);
    if (commsSmsLength($full) <= 160) return $full;
    // Trim to one segment with room for "..." and the app pointer
    $room = 160 - commsSmsLength(COMMS_SMS_SUFFIX) - 3;
    $cut = '';
    foreach (preg_split('//u', $full, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        if (commsSmsLength($cut . $ch) > $room) break;
        $cut .= $ch;
    }
    return rtrim($cut) . '...' . COMMS_SMS_SUFFIX;
}

/** GSM-7 length: extension characters (^{}\[~]|€) take two slots. */
function commsSmsLength(string $s): int {
    return mb_strlen($s) + preg_match_all('/[\^{}\\\\\[~\]|€]/u', $s);
}

function commsSmsSegments(string $s): int {
    $n = commsSmsLength($s);
    return $n <= 160 ? 1 : (int)ceil($n / 153);
}

// ── Delivery queue ─────────────────────────────────────────────────

/** Multi-row INSERT in chunks on the shared PDO connection (joins any open transaction). */
function commsInsertRows(string $table, array $cols, array $rows, int $chunk = 250): void {
    if (!$rows) return;
    $pdo = Database::getInstance()->getConnection();
    $tuple = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    foreach (array_chunk($rows, $chunk) as $part) {
        $st = $pdo->prepare("INSERT INTO {$table} (" . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($part), $tuple)));
        $flat = [];
        foreach ($part as $r) foreach ($r as $v) $flat[] = $v;
        $st->execute($flat);
    }
}

/** Per announcement and channel: queued / sending / sent / failed (a send stuck > 10 min counts as failed). */
function commsDeliveryCounts(array $annIds): array {
    $annIds = array_values(array_filter(array_map('intval', $annIds)));
    $out = [];
    foreach ($annIds as $id) $out[$id] = ['Email' => null, 'SMS' => null];
    if (!$annIds) return $out;
    $ph = implode(',', array_fill(0, count($annIds), '?'));
    $st = Database::getInstance()->getConnection()->prepare("
        SELECT announcement_id, channel,
               SUM(status = 'Queued') AS queued,
               SUM(status = 'Sending' AND updated_at >= NOW() - INTERVAL 10 MINUTE) AS sending,
               SUM(status = 'Sent') AS sent,
               SUM(status = 'Failed' OR (status = 'Sending' AND updated_at < NOW() - INTERVAL 10 MINUTE)) AS failed
        FROM announcement_deliveries WHERE announcement_id IN ($ph) GROUP BY announcement_id, channel");
    $st->execute($annIds);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['announcement_id']][$r['channel']] = [
            'queued' => (int)$r['queued'], 'sending' => (int)$r['sending'],
            'sent' => (int)$r['sent'], 'failed' => (int)$r['failed'],
        ];
    }
    return $out;
}

/** Put failed (and interrupted) sends back in the queue. Returns how many. */
function commsRequeueFailed(int $annId): int {
    $db = Database::getInstance();
    $db->query("UPDATE announcement_deliveries SET status = 'Queued', last_error = NULL
                WHERE announcement_id = :id AND (status = 'Failed' OR (status = 'Sending' AND updated_at < NOW() - INTERVAL 10 MINUTE))")
       ->bind(':id', $annId)->execute();
    return $db->rowCount();
}

// ── Daily email budget ─────────────────────────────────────────────
// Everything the app emails (sign-up codes, approvals, receipts, reminders,
// announcements) goes out through ONE Gmail account, and Gmail stops
// accepting after ~500 in any rolling 24 hours. Announcement emails may use
// at most this many of those (Settings key announcement_email_daily_cap), so
// a big announcement can't lock out the system's own emails for a day.
const COMMS_EMAIL_DAILY_CAP = 400;

/** ['cap', 'used', 'left', 'next_at'] — next_at: when the next slot frees up (only when left = 0). */
function commsEmailAllowance(): array {
    $cap = max(0, (int)getSetting('announcement_email_daily_cap', COMMS_EMAIL_DAILY_CAP));
    $r = Database::getInstance()->query("SELECT COUNT(*) AS used, MIN(sent_at) AS oldest FROM announcement_deliveries
                                         WHERE channel = 'Email' AND status = 'Sent' AND sent_at >= NOW() - INTERVAL 1 DAY")->single();
    $used = (int)($r['used'] ?? 0);
    $left = max(0, $cap - $used);
    return ['cap' => $cap, 'used' => $used, 'left' => $left,
            'next_at' => $left === 0 && !empty($r['oldest']) ? date('Y-m-d H:i:s', strtotime($r['oldest']) + 86400) : null];
}

/**
 * Sends queued Email/SMS for one announcement for up to $budget seconds and
 * returns its counts. Each row is claimed (Queued → Sending) before sending,
 * so parallel calls never double-send. A successful send also writes the
 * recipient's Email/SMS notifications row with the announcement's own
 * created_at and subject, so their inbox merges it with the in-app row.
 *
 * Emails stop — and stay Queued, not Failed — when the daily budget above
 * runs out or Gmail answers with its sending limit. The result then carries
 * 'paused' => ['reason' => 'budget'|'gmail', 'resume_at' => ?datetime].
 */
function commsDeliverChunk(int $annId, float $budget = 15.0): array {
    $db = Database::getInstance();
    $ann = $db->query("SELECT announcement_id, title, body, priority, image_url, created_at FROM announcements WHERE announcement_id = :id")
              ->bind(':id', $annId)->single();
    if (!$ann) return ['ok' => false, 'message' => 'This announcement no longer exists.'];

    $start     = microtime(true);
    $emailOn   = isEmailEnabled();
    $smsOn     = isSMSEnabled();
    $subject   = ($ann['priority'] === 'Urgent' ? '[URGENT] ' : '') . $ann['title'];
    $bodyHtml  = nl2br(htmlspecialchars($ann['body'], ENT_QUOTES, 'UTF-8'));
    $imageUrl  = $ann['image_url'] ? UPLOAD_URL . $ann['image_url'] : null;
    $smsText   = commsSmsText($ann['title'], $ann['body'], $ann['priority']);
    $smsInRow  = 0;
    $emailOpts = ['date' => date('M j, Y', strtotime($ann['created_at'])), 'preheader' => $ann['body'], 'ctaUrl' => APP_URL . '/login.php'];
    if ($ann['image_url'] && ($dim = @getimagesize(UPLOAD_PATH . $ann['image_url']))) {
        $emailOpts['imageW'] = $dim[0]; $emailOpts['imageH'] = $dim[1];
    }

    $allow     = commsEmailAllowance();
    $emailLeft = $allow['left'];
    $paused    = null;

    while (microtime(true) - $start < $budget) {
        // Once emails can't go (budget used / Gmail limit), only SMS rows are picked up
        $batch = $db->query("SELECT d.delivery_id, d.user_id, d.channel, u.email, u.first_name, u.contact_number
                             FROM announcement_deliveries d JOIN users u ON u.user_id = d.user_id
                             WHERE d.announcement_id = :id AND d.status = 'Queued'" . ($emailLeft > 0 && !$paused ? '' : " AND d.channel = 'SMS'") . "
                             ORDER BY d.delivery_id LIMIT 10")->bind(':id', $annId)->resultSet();
        if (!$batch) break;
        foreach ($batch as $row) {
            if (microtime(true) - $start >= $budget) break 2;
            if ($row['channel'] === 'Email' && ($emailLeft <= 0 || $paused)) continue;
            $did = (int)$row['delivery_id'];
            $db->query("UPDATE announcement_deliveries SET status = 'Sending', attempts = attempts + 1
                        WHERE delivery_id = :d AND status = 'Queued'")->bind(':d', $did)->execute();
            if ($db->rowCount() !== 1) continue; // someone else took it

            $ok = false; $err = null;
            try {
                if ($row['channel'] === 'Email') {
                    $to = trim((string)$row['email']);
                    if (!$emailOn) $err = 'Email is turned off in Settings.';
                    elseif (!jcMailConfigured()) $err = 'Email sending isn\'t set up on this server.';
                    elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) $err = 'No valid email address on file.';
                    elseif (jcIsUndeliverableAddress($to)) $err = 'Demo/test address — nothing sent.';
                    else {
                        $first = commsText($row['first_name']) ?: 'there';
                        $html = renderAnnouncementEmail($first, $ann['title'], $bodyHtml, $ann['priority'], $imageUrl, $emailOpts);
                        // jcMailDeliver (not sendEmail) so Gmail's daily limit is told apart from a real failure
                        $res = jcMailDeliver($to, $subject, $html, "Hi {$first},\n\n" . $ann['body'] . "\n\nOpen JC Fitness: " . $emailOpts['ctaUrl'] . "\n\n— JC Fitness");
                        $ok = !empty($res['ok']);
                        if ($ok) {
                            $emailLeft--;
                        } elseif (($res['kind'] ?? '') === 'quota') {
                            // Gmail's limit: put it back and stop emailing for now — it isn't this person's fault
                            $db->query("UPDATE announcement_deliveries SET status = 'Queued', attempts = GREATEST(attempts - 1, 0), last_error = NULL WHERE delivery_id = :d")
                               ->bind(':d', $did)->execute();
                            $paused = ['reason' => 'gmail', 'resume_at' => date('Y-m-d H:i:s', time() + 3600)];
                            continue;
                        } else {
                            $err = ($res['kind'] ?? '') === 'permanent' ? 'Gmail rejected this address.' : 'The mail server did not accept this email.';
                        }
                    }
                } else {
                    if (!$smsOn) $err = 'SMS is turned off in Settings.';
                    elseif (normalizePhoneNumber($row['contact_number'] ?? '') === null) $err = 'No valid mobile number on file.';
                    else {
                        $ok = sendSMS($row['contact_number'], $smsText);
                        if (!$ok) $err = 'The SMS gateway did not accept this message.';
                        if (++$smsInRow >= 15) { $smsInRow = 0; sleep(1); } // gateway pacing
                    }
                }
            } catch (Throwable $e) {
                $err = mb_substr($e->getMessage(), 0, 250);
            }

            $db->query("UPDATE announcement_deliveries SET status = :st, sent_at = :at, last_error = :err WHERE delivery_id = :d")
               ->bind(':st', $ok ? 'Sent' : 'Failed')->bind(':at', $ok ? date('Y-m-d H:i:s') : null)
               ->bind(':err', $ok ? null : $err)->bind(':d', $did)->execute();

            if ($ok) {
                try {
                    $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, status, sent_at, reference_type, reference_id, created_at)
                                VALUES (:uid, :ch, :subj, :msg, 'Sent', NOW(), 'announcement', :aid, :created)")
                       ->bind(':uid', (int)$row['user_id'])->bind(':ch', $row['channel'])
                       ->bind(':subj', $ann['title'])->bind(':msg', $row['channel'] === 'SMS' ? $smsText : $ann['body'])
                       ->bind(':aid', $annId)->bind(':created', $ann['created_at'])->execute();
                } catch (Throwable $e) {
                    error_log("commsDeliverChunk: tracking row failed for delivery {$did}: " . $e->getMessage());
                }
            }
        }
    }

    $counts = commsDeliveryCounts([$annId])[$annId];
    if (!$paused && $emailLeft <= 0 && !empty($counts['Email']['queued'])) {
        $paused = ['reason' => 'budget', 'resume_at' => commsEmailAllowance()['next_at']];
    }
    return ['ok' => true, 'paused' => $paused, 'email_left' => max(0, $emailLeft)] + $counts;
}
