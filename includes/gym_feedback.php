<?php
// ============================================================
// GYM FEEDBACK REPLIES — staff answer a member's weekly gym check-in; the
// member reads the answer in the app (and by email) and can write back.
//   Staff:   includes/feedback_view.php (Feedback & Ratings › Gym Sentiment, PM + BA)
//            + includes/gym_feedback_api.php (JSON, behind brand_ambassador/ and
//            project_manager/gym_feedback_api.php)
//   Member:  member/gym_feedback_widget.php + member/gym_feedback_thread.php
//   Counts:  the BA dashboard's "Gym feedback to answer" tile + the sidebar badge
//
// ANONYMOUS BY DESIGN. Staff never learn who wrote a gym check-in: the pages show
// "Anonymous member" and a reference (FB-03051); a reply reaches the member through
// gym_sentiment.member_id inside these functions only. Nothing returned to staff
// carries a member id, name or email, the submission shows as a date (a time could
// be matched against the gate log), and member actions are never written to the
// audit log (it would name them). The member's own words can still identify them.
//
// KEPT AWAY FROM THE ML. Replies live in gym_feedback_threads / gym_feedback_messages
// (migrations/2026_10_gym_feedback_replies.sql). gym_sentiment is untouched, so the
// sentiment scoring, themes, aggregates and AI summaries never read a reply, and a
// member's follow-up is never counted as feedback.
//
// Status: no thread row = new; open = the member wrote last; replied = staff wrote last;
// resolved = closed, by staff (with or without a reply) or by the member. A member can
// write only after staff has replied.
// NEEDS A REPLY (one rule for the table, its filter, the dashboard tile and the sidebar
// badge): a negative check-in (rated ≤ 2 or negative sentiment, RPT_NEGATIVE_SQL) from the
// last 30 days that nobody has answered or closed, or any conversation where the member
// wrote last. Older unanswered check-ins can still be answered; they just don't nag.
// ============================================================

require_once __DIR__ . '/report_functions.php';   // rptRun(), rptFeedbackUnionSql(), RPT_NEGATIVE_SQL, fi* (feedback_intelligence.php)

const GF_ANON           = 'Anonymous member';
const GF_STAFF_MAX      = 2000;   // characters in a staff reply
const GF_MEMBER_MAX     = 1000;   // characters in a member's reply
const GF_MEMBER_PER_DAY = 3;      // member replies per conversation per 24 hours
const GF_WINDOW_DAYS    = 30;     // "to answer" counts the last 30 days (dashboard tile, sidebar badge)
const GF_REF_MEMBER     = 'gym_feedback';            // notifications.reference_type: the member's notice of a reply
const GF_REF_STAFF      = 'gym_feedback_followup';   // … the branch BAs' notice that a member wrote back
const GF_CATEGORIES     = [
    'rating_cleanliness' => 'Cleanliness',
    'rating_equipment'   => 'Equipment',
    'rating_staff'       => 'Staff friendliness',
    'rating_facility'    => 'Facility condition',
    'rating_lockers'     => 'Locker rooms',
    'rating_crowdedness' => 'Crowdedness',
];

// ── Small helpers ──────────────────────────────────────────────────

/** "FB-03051" */
function gfRef(int $id): string {
    return 'FB-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
}

/** Names saved through the legacy sanitize() are HTML-encoded: decode once (callers escape on output). */
function gfPlain($s): string {
    return trim(html_entity_decode((string)($s ?? ''), ENT_QUOTES, 'UTF-8'));
}

/** A message as typed: one kind of line break, no control characters, at most one blank line in a row. '' if empty or not UTF-8. */
function gfCleanText(string $s): string {
    if (!mb_check_encoding($s, 'UTF-8')) return '';
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    $s = preg_replace("/[ \t]+\n/", "\n", $s) ?? '';
    $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? '';
    return trim($s);
}

/** One line, at most $n characters. */
function gfExcerpt(string $s, int $n): string {
    return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 0, $n, '…', 'UTF-8');
}

// ── Schema ────────────────────────────────────────────────────────

/** Both reply tables exist. Cached per request; never creates anything (see gfEnsureSchema()). */
function gfReady(bool $refresh = false): bool {
    static $ready = null;
    if ($ready !== null && !$refresh) return $ready;
    try {
        $n = Database::getInstance()->query("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES
                                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('gym_feedback_threads', 'gym_feedback_messages')")->single();
        $ready = (int)($n['c'] ?? 0) === 2;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * Creates the reply tables from migrations/2026_10_gym_feedback_replies.sql when this
 * database doesn't have them yet. DDL commits any open transaction, so it never runs
 * inside one. Returns gfReady().
 */
function gfEnsureSchema(): bool {
    if (gfReady()) return true;
    static $tried = false;
    if ($tried) return false;
    $tried = true;
    try {
        $pdo = Database::getInstance()->getConnection();
        if ($pdo->inTransaction()) return false;
        $sql = @file_get_contents(__DIR__ . '/../migrations/2026_10_gym_feedback_replies.sql');
        if (!$sql) {
            error_log('gfEnsureSchema: migrations/2026_10_gym_feedback_replies.sql is missing');
            return false;
        }
        // one statement at a time (a multi-statement exec hides errors after the first)
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*$/m', $sql) as $stmt) {
            if (trim($stmt) !== '') $pdo->exec($stmt);
        }
    } catch (Throwable $e) {
        error_log('gfEnsureSchema: ' . $e->getMessage());
    }
    return gfReady(true);
}

// ── The one "needs a reply" definition (feedback table filter, dashboard tile, sidebar badge) ──

/** LEFT JOIN of the conversation onto the feedback union (alias f → gt). '' before the tables exist. */
function gfJoinSql(): string {
    return gfReady() ? " LEFT JOIN gym_feedback_threads gt ON f.source = 'gym' AND gt.gym_sentiment_id = f.id" : '';
}

/** First day a negative check-in still "needs a reply" (the last GF_WINDOW_DAYS days, today included). */
function gfCutoff(): string {
    return date('Y-m-d', strtotime('-' . (GF_WINDOW_DAYS - 1) . ' days'));
}

/**
 * Needs a reply: the member wrote last, or it was negative, is from the last 30 days and nobody has
 * answered or closed it. Use with gfJoinSql(). (gfCutoff() is a date this file builds, never input.)
 */
function gfNeedsReplySql(): string {
    $recentNegative = "(" . RPT_NEGATIVE_SQL . " AND f.submitted_at >= '" . gfCutoff() . "')";
    return gfReady() ? "(gt.status = 'open' OR (gt.gym_sentiment_id IS NULL AND {$recentNegative}))" : $recentNegative;
}

/** The feedback table's reply filter (rs): needs | replied | resolved. null = no filter. */
function gfReplyFilterSql(string $rs): ?string {
    if ($rs === 'needs') return gfNeedsReplySql();
    if ($rs === 'replied' || $rs === 'resolved') return gfReady() ? "gt.status = '{$rs}'" : '0 = 1';   // whitelisted
    return null;
}

/** [from, to] of the "to answer" window: the last 30 days, today included. */
function gfWindow(): array {
    return [gfCutoff(), date('Y-m-d')];
}

/**
 * [from, to] holding EVERY check-in that needs a reply (member's branch; null = every branch): the
 * last 30 days, reaching further back when a member wrote back on an older check-in. The dashboard
 * tile opens Gym Sentiment with these dates + rs=needs, so its count and the list always agree.
 */
function gfNeedsReplyRange(?int $bid): array {
    [$from, $to] = gfWindow();
    if (gfReady()) {
        try {
            $old = rptRun("SELECT MIN(DATE(gs.created_at)) AS d
                           FROM gym_feedback_threads t
                           JOIN gym_sentiment gs ON gs.gym_sentiment_id = t.gym_sentiment_id
                           JOIN members m ON m.member_id = gs.member_id
                           JOIN users mu  ON mu.user_id  = m.user_id
                           WHERE t.status = 'open'" . rptBranchSql($bid, 'mu.branch_id'), $from, $to, $bid, [], 'one')['d'] ?? null;
            if ($old && $old < $from) $from = $old;
        } catch (Throwable $e) {
            error_log('gfNeedsReplyRange: ' . $e->getMessage());
        }
    }
    return [$from, $to];
}

/**
 * Gym feedback needing a reply (member's branch; null = every branch) — the rows Gym Sentiment lists
 * with rs=needs for [from, to]. Without dates: all of them (gfNeedsReplyRange()) — the dashboard
 * tile, the sidebar badge and the reply window's count.
 */
function gfNeedsReplyCount(?int $bid, ?string $from = null, ?string $to = null): int {
    if ($from === null || $to === null) [$from, $to] = gfNeedsReplyRange($bid);
    try {
        $r = rptRun("SELECT COUNT(*) AS c FROM " . rptFeedbackUnionSql($bid) . gfJoinSql()
                  . " WHERE f.source = 'gym' AND " . gfNeedsReplySql(), $from, $to, $bid, [], 'one');
        return (int)($r['c'] ?? 0);
    } catch (Throwable $e) {
        error_log('gfNeedsReplyCount: ' . $e->getMessage());
        return 0;
    }
}

// ── Loading ───────────────────────────────────────────────────────

/**
 * One gym check-in with what the reply functions need. INTERNAL: it carries the
 * member's ids and email so a reply can reach them — never send this row to staff
 * (gfStaffView() is what staff get).
 */
function gfFeedback(int $id): ?array {
    if ($id <= 0) return null;
    $r = Database::getInstance()->query("
        SELECT gs.gym_sentiment_id AS id, gs.member_id, gs.week_start, gs.created_at, gs.rating,
               gs.rating_cleanliness, gs.rating_equipment, gs.rating_staff, gs.rating_facility, gs.rating_lockers, gs.rating_crowdedness,
               gs.feedback, gs.suggestions, gs.sentiment_label, gs.emotion_label,
               u.user_id AS member_user_id, u.first_name AS member_first, u.email AS member_email, u.branch_id,
               b.branch_name
        FROM gym_sentiment gs
        JOIN members m ON gs.member_id = m.member_id
        JOIN users u   ON m.user_id    = u.user_id
        LEFT JOIN branches b ON b.branch_id = u.branch_id
        WHERE gs.gym_sentiment_id = :id")->bind(':id', $id)->single();
    return $r ?: null;
}

/** A BA opens only their own branch's check-ins; the PM (null) any. */
function gfStaffCanSee(array $fb, ?int $branchScope): bool {
    return $branchScope === null || (int)($fb['branch_id'] ?? 0) === $branchScope;
}

function gfThreadRow(int $id): ?array {
    if (!gfReady()) return null;
    $r = Database::getInstance()->query("
        SELECT t.*, CONCAT(ru.first_name, ' ', ru.last_name) AS resolved_by_name
        FROM gym_feedback_threads t
        LEFT JOIN users ru ON ru.user_id = t.resolved_by_user
        WHERE t.gym_sentiment_id = :id")->bind(':id', $id)->single();
    return $r ?: null;
}

function gfMessages(int $id): array {
    if (!gfReady()) return [];
    return Database::getInstance()->query("
        SELECT gm.message_id, gm.author, gm.sender_label, gm.body, gm.created_at,
               CONCAT(su.first_name, ' ', su.last_name) AS staff_name
        FROM gym_feedback_messages gm
        LEFT JOIN users su ON su.user_id = gm.staff_user_id
        WHERE gm.gym_sentiment_id = :id
        ORDER BY gm.created_at, gm.message_id")->bind(':id', $id)->resultSet();
}

function gfIsNegative(array $fb): bool {
    return (int)$fb['rating'] <= 2 || ($fb['sentiment_label'] ?? '') === 'Negative';
}

/** 'none' | 'open' | 'replied' | 'resolved' */
function gfStatus(?array $thread): string {
    return $thread ? (string)$thread['status'] : 'none';
}

/** The same rule as gfNeedsReplySql(), for one check-in. */
function gfNeedsReply(?array $thread, array $fb): bool {
    return $thread ? $thread['status'] === 'open' : (gfIsNegative($fb) && substr((string)$fb['created_at'], 0, 10) >= gfCutoff());
}

/** What the member sees as the sender: "Ana · JC Fitness Main" (a BA: their branch; the PM: the gym). */
function gfSenderLabel(int $userId, ?int $branchId): string {
    $r = Database::getInstance()->query("SELECT u.first_name, b.branch_name FROM users u
                                         LEFT JOIN branches b ON b.branch_id = :bid WHERE u.user_id = :uid")
        ->bind(':bid', (int)($branchId ?? 0))->bind(':uid', $userId)->single() ?: [];
    $first = gfPlain($r['first_name'] ?? '');
    $where = $branchId ? (gfPlain($r['branch_name'] ?? '') ?: 'JC Fitness') : 'JC Fitness';
    return mb_substr($first !== '' ? $first . ' · ' . $where : $where, 0, 120);
}

function gfCategories(array $fb): array {
    $out = [];
    foreach (GF_CATEGORIES as $col => $label) {
        if (isset($fb[$col]) && $fb[$col] !== null) $out[] = ['label' => $label, 'value' => (int)$fb[$col]];
    }
    return $out;
}

/**
 * What staff see of one check-in and its conversation: no member id, name or email,
 * dates without times for the member's side. $viewerIsPm adds the member's branch
 * (the PM sees every branch). Staff messages show who replied — accountability.
 */
function gfStaffView(array $fb, ?array $thread, array $messages, bool $viewerIsPm): array {
    $status  = gfStatus($thread);
    $emotion = !empty($fb['emotion_label'])
        ? fiFriendlyEmotionLabel($fb['emotion_label'], fiExtractThemeHits((string)$fb['feedback']), $fb['sentiment_label'] ?: null) : null;
    $seen = null;
    if ($thread && $thread['last_author'] === 'staff' && $thread['member_seen_at'] && $thread['last_message_at']
        && strtotime($thread['member_seen_at']) >= strtotime($thread['last_message_at'])) {
        $seen = date('M j, Y', strtotime($thread['member_seen_at']));
    }
    $resolved = null;
    if ($status === 'resolved') {
        $resolved = ['by' => $thread['resolved_by_role'] === 'member' ? 'the member' : (gfPlain($thread['resolved_by_name'] ?? '') ?: 'staff'),
                     'date' => $thread['resolved_at'] ? date('M j, Y', strtotime($thread['resolved_at'])) : ''];
    }
    return [
        'id'          => (int)$fb['id'],
        'ref'         => gfRef((int)$fb['id']),
        'who'         => GF_ANON,
        'week'        => 'Week of ' . date('M j, Y', strtotime($fb['week_start'])),
        'submitted'   => date('M j, Y', strtotime($fb['created_at'])),
        'branch'      => $viewerIsPm ? (gfPlain($fb['branch_name'] ?? '') ?: null) : null,
        'rating'      => (int)$fb['rating'],
        'categories'  => gfCategories($fb),
        'comment'     => (string)($fb['feedback'] ?? ''),
        'suggestions' => (string)($fb['suggestions'] ?? ''),
        'sentiment'   => $fb['sentiment_label'] ?: 'Pending',
        'emotion'     => $emotion,
        'negative'    => gfIsNegative($fb),
        'status'      => $status,
        'needs'       => gfNeedsReply($thread, $fb),
        'seen'        => $seen,
        'resolved'    => $resolved,
        'messages'    => array_map(function ($m) {
            $staff = $m['author'] === 'staff';
            $ts = strtotime($m['created_at']);
            return [
                'author' => $staff ? 'staff' : 'member',
                'who'    => $staff ? (gfPlain($m['staff_name'] ?? '') ?: 'Staff') : 'Member',
                'label'  => $staff ? (string)$m['sender_label'] : null,
                'body'   => (string)$m['body'],
                'date'   => date('M j, Y', $ts),
                'time'   => $staff ? date('g:i A', $ts) : null,
            ];
        }, $messages),
    ];
}

/** What the member sees: their own check-in and the conversation (staff shown by the label they signed with). */
function gfMemberView(array $fb, ?array $thread, array $messages): array {
    $status = gfStatus($thread);
    return [
        'id'          => (int)$fb['id'],
        'week'        => 'Week of ' . date('M j, Y', strtotime($fb['week_start'])),
        'submitted'   => date('M j, Y', strtotime($fb['created_at'])),
        'rating'      => (int)$fb['rating'],
        'categories'  => gfCategories($fb),
        'comment'     => (string)($fb['feedback'] ?? ''),
        'suggestions' => (string)($fb['suggestions'] ?? ''),
        'status'      => $status,
        'resolved_by' => $status === 'resolved' ? ($thread['resolved_by_role'] === 'member' ? 'you' : 'team') : null,
        'can_reply'   => $thread !== null && (int)$thread['staff_messages'] > 0,
        'max'         => GF_MEMBER_MAX,
        'messages'    => array_map(function ($m) {
            $ts = strtotime($m['created_at']);
            return [
                'author' => $m['author'] === 'staff' ? 'staff' : 'member',
                'who'    => $m['author'] === 'staff' ? ((string)$m['sender_label'] ?: 'JC Fitness') : 'You',
                'body'   => (string)$m['body'],
                'date'   => date('M j, Y', $ts),
                'time'   => date('g:i A', $ts),
            ];
        }, $messages),
    ];
}

// ── Staff actions ─────────────────────────────────────────────────

/** ['ok' => true] or ['ok' => false, 'code' => HTTP status, 'message' => why]. */
function gfFail(int $code, string $message): array {
    return ['ok' => false, 'code' => $code, 'message' => $message];
}

/**
 * A staff reply: the message and the conversation's state in one transaction, then the
 * member's notice (in-app always; email too unless an earlier reply is still unread).
 */
function gfStaffReply(array $fb, int $staffUserId, ?int $staffBranchId, string $text): array {
    if (!gfEnsureSchema()) return gfFail(500, 'Replies need a database update. Please contact the Project Manager.');
    $text = gfCleanText($text);
    if ($text === '') return gfFail(422, 'Write your reply first.');
    if (mb_strlen($text) > GF_STAFF_MAX) return gfFail(422, 'This reply is too long (more than ' . number_format(GF_STAFF_MAX) . ' characters).');

    $id = (int)$fb['id'];
    $db = Database::getInstance();
    // a double click, or another staff member sending the same words a moment ago
    $dup = $db->query("SELECT 1 FROM gym_feedback_messages
                       WHERE gym_sentiment_id = :id AND author = 'staff' AND body = :b AND created_at >= NOW() - INTERVAL 2 MINUTE LIMIT 1")
              ->bind(':id', $id)->bind(':b', $text)->single();
    if ($dup) return gfFail(409, 'This reply was already sent.');

    // computed before the writes below (Database keeps one statement at a time)
    $label  = gfSenderLabel($staffUserId, $staffBranchId);
    $before = gfThreadRow($id);
    $emailIt = !$before || (int)$before['staff_messages'] === 0 || $before['last_author'] === 'member'
            || ($before['member_seen_at'] && $before['last_message_at'] && strtotime($before['member_seen_at']) >= strtotime($before['last_message_at']));

    $pdo = $db->getConnection();
    $pdo->beginTransaction();
    try {
        $db->query("INSERT INTO gym_feedback_messages (gym_sentiment_id, author, staff_user_id, sender_label, body)
                    VALUES (:id, 'staff', :uid, :label, :body)")
           ->bind(':id', $id)->bind(':uid', $staffUserId)->bind(':label', $label)->bind(':body', $text)->execute();
        $db->query("INSERT INTO gym_feedback_threads (gym_sentiment_id, status, last_author, staff_messages, last_message_at)
                    VALUES (:id, 'replied', 'staff', 1, NOW())
                    ON DUPLICATE KEY UPDATE status = 'replied', last_author = 'staff', staff_messages = staff_messages + 1,
                        last_message_at = NOW(), resolved_by_role = NULL, resolved_by_user = NULL, resolved_at = NULL")
           ->bind(':id', $id)->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    try {
        gfNotifyMember($fb, $label, $text, $emailIt);
    } catch (Throwable $e) {
        error_log("gfStaffReply {$id}: reply saved, notice not sent: " . $e->getMessage());
    }
    return ['ok' => true];
}

/** Closed by staff — with or without a reply ("handled": answered in person, nothing to add…). */
function gfStaffResolve(int $id, int $staffUserId): void {
    Database::getInstance()->query("
        INSERT INTO gym_feedback_threads (gym_sentiment_id, status, resolved_by_role, resolved_by_user, resolved_at)
        VALUES (:id, 'resolved', 'staff', :uid, NOW())
        ON DUPLICATE KEY UPDATE status = 'resolved', resolved_by_role = 'staff', resolved_by_user = :uid2, resolved_at = NOW()")
        ->bind(':id', $id)->bind(':uid', $staffUserId)->bind(':uid2', $staffUserId)->execute();
}

/** Back to where the conversation was (open / replied); with no messages at all, back to new. */
function gfStaffReopen(int $id): void {
    $db = Database::getInstance();
    $db->query("DELETE FROM gym_feedback_threads WHERE gym_sentiment_id = :id AND staff_messages = 0 AND member_messages = 0")
       ->bind(':id', $id)->execute();
    $db->query("UPDATE gym_feedback_threads
                SET status = IF(last_author = 'member', 'open', 'replied'),
                    resolved_by_role = NULL, resolved_by_user = NULL, resolved_at = NULL
                WHERE gym_sentiment_id = :id AND status = 'resolved'")
       ->bind(':id', $id)->execute();
}

// ── Member actions (never audit-logged: the log would name them) ──

/** A member's answer — only to a conversation staff has started, at most GF_MEMBER_PER_DAY a day. */
function gfMemberReply(array $fb, string $text): array {
    if (!gfEnsureSchema()) return gfFail(500, 'Replies aren’t available right now. Please try again later.');
    $id = (int)$fb['id'];
    $thread = gfThreadRow($id);
    if (!$thread || (int)$thread['staff_messages'] === 0) return gfFail(409, 'You can answer once the team has replied.');
    $text = gfCleanText($text);
    if ($text === '') return gfFail(422, 'Write your reply first.');
    if (mb_strlen($text) > GF_MEMBER_MAX) return gfFail(422, 'Please keep your reply under ' . number_format(GF_MEMBER_MAX) . ' characters.');

    $db = Database::getInstance();
    $recent = (int)($db->query("SELECT COUNT(*) AS c FROM gym_feedback_messages
                                WHERE gym_sentiment_id = :id AND author = 'member' AND created_at >= NOW() - INTERVAL 1 DAY")
                       ->bind(':id', $id)->single()['c'] ?? 0);
    if ($recent >= GF_MEMBER_PER_DAY) {
        return gfFail(429, 'You can send up to ' . GF_MEMBER_PER_DAY . ' replies a day here. For anything urgent, please talk to the front desk.');
    }
    $dup = $db->query("SELECT 1 FROM gym_feedback_messages
                       WHERE gym_sentiment_id = :id AND author = 'member' AND body = :b AND created_at >= NOW() - INTERVAL 2 MINUTE LIMIT 1")
              ->bind(':id', $id)->bind(':b', $text)->single();
    if ($dup) return gfFail(409, 'This reply was already sent.');

    $pdo = $db->getConnection();
    $pdo->beginTransaction();
    try {
        $db->query("INSERT INTO gym_feedback_messages (gym_sentiment_id, author, body) VALUES (:id, 'member', :body)")
           ->bind(':id', $id)->bind(':body', $text)->execute();
        $db->query("UPDATE gym_feedback_threads
                    SET status = 'open', last_author = 'member', member_messages = member_messages + 1,
                        last_message_at = NOW(), member_seen_at = NOW(),
                        resolved_by_role = NULL, resolved_by_user = NULL, resolved_at = NULL
                    WHERE gym_sentiment_id = :id")
           ->bind(':id', $id)->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    try {
        gfNotifyBranchStaff($fb, $text);
    } catch (Throwable $e) {
        error_log("gfMemberReply {$id}: reply saved, staff notice not sent: " . $e->getMessage());
    }
    return ['ok' => true];
}

/** "This solved it" — the member closes a conversation staff started. */
function gfMemberResolve(array $fb): array {
    $thread = gfThreadRow((int)$fb['id']);
    if (!$thread || (int)$thread['staff_messages'] === 0) return gfFail(409, 'There is no reply to close yet.');
    if ($thread['status'] === 'resolved') return ['ok' => true];
    Database::getInstance()->query("UPDATE gym_feedback_threads
                                    SET status = 'resolved', resolved_by_role = 'member', resolved_by_user = NULL, resolved_at = NOW()
                                    WHERE gym_sentiment_id = :id")->bind(':id', (int)$fb['id'])->execute();
    return ['ok' => true];
}

/** The member opened the conversation ("Seen" for staff). */
function gfMemberSeen(int $id): void {
    if (!gfReady()) return;
    Database::getInstance()->query("UPDATE gym_feedback_threads SET member_seen_at = NOW() WHERE gym_sentiment_id = :id")
        ->bind(':id', $id)->execute();
}

// ── Notices ───────────────────────────────────────────────────────

/** The member: in-app notice (+ email when $email) that the gym replied. */
function gfNotifyMember(array $fb, string $label, string $text, bool $email): void {
    $id  = (int)$fb['id'];
    $db  = Database::getInstance();
    $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                VALUES (:u, 'In-App', :s, :m, :rt, :r, 'Pending', NOW())")
       ->bind(':u', (int)$fb['member_user_id'])
       ->bind(':s', 'The gym replied to your feedback')
       ->bind(':m', $label . ': ' . gfExcerpt($text, 160))
       ->bind(':rt', GF_REF_MEMBER)
       ->bind(':r', $id)
       ->execute();

    if (!$email || !function_exists('queueEmail') || !function_exists('renderGymFeedbackReplyEmail')) return;
    $week = date('M j', strtotime($fb['week_start']));
    $url  = APP_URL . '/member/dashboard.php?feedback=' . $id;
    try {
        queueEmail((string)$fb['member_email'], 'JC Fitness replied to your weekly check-in',
            renderGymFeedbackReplyEmail(gfPlain($fb['member_first'] ?? ''), $week, $text, $label, (string)($fb['feedback'] ?? ''), $url),
            "{$label} replied to your weekly check-in (week of {$week}):\n\n{$text}\n\nTo answer, open the JC Fitness app: {$url}");
    } catch (Throwable $e) {
        error_log("gfNotifyMember {$id}: email not queued: " . $e->getMessage());
    }
}

/** The member's branch BAs: in-app notice that a member wrote back (no name — just the reference). */
function gfNotifyBranchStaff(array $fb, string $text): void {
    $bid = (int)($fb['branch_id'] ?? 0);
    if ($bid <= 0) return;
    $db  = Database::getInstance();
    $bas = array_column($db->query("SELECT user_id FROM users WHERE role_id = 2 AND is_active = 1 AND branch_id = :bid")
                           ->bind(':bid', $bid)->resultSet(), 'user_id');
    $id  = (int)$fb['id'];
    $msg = 'Gym feedback ' . gfRef($id) . ': ' . gfExcerpt($text, 140);
    foreach ($bas as $uid) {
        $db->query("INSERT INTO notifications (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                    VALUES (:u, 'In-App', 'A member wrote back about their gym feedback', :m, :rt, :r, 'Pending', NOW())")
           ->bind(':u', (int)$uid)->bind(':m', $msg)->bind(':rt', GF_REF_STAFF)->bind(':r', $id)->execute();
    }
}

function gfUnreadCount(int $userId): int {
    $r = Database::getInstance()->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id = :uid AND notification_type = 'In-App' AND status != 'Read'")
        ->bind(':uid', $userId)->single();
    return (int)($r['c'] ?? 0);
}

/**
 * Marks the staff notices about one conversation read: this BA's own (opening it), or
 * every BA's (it was answered or closed). Returns this BA's bell state for baBellSync():
 * ['read' => their notification ids, 'unread' => count].
 */
function gfStaffNotifsRead(int $id, int $userId, bool $everyone): array {
    $db = Database::getInstance();
    $mine = array_map('intval', array_column($db->query("SELECT notification_id FROM notifications
                WHERE reference_type = :rt AND reference_id = :id AND user_id = :uid AND status != 'Read'")
        ->bind(':rt', GF_REF_STAFF)->bind(':id', $id)->bind(':uid', $userId)->resultSet(), 'notification_id'));
    $q = $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                     WHERE reference_type = :rt AND reference_id = :id AND status != 'Read'" . ($everyone ? '' : ' AND user_id = :uid'))
            ->bind(':rt', GF_REF_STAFF)->bind(':id', $id);
    if (!$everyone) $q->bind(':uid', $userId);
    $q->execute();
    return ['read' => $mine, 'unread' => gfUnreadCount($userId)];
}

/** The member opened the conversation: their notices about it are read. Returns ['read' => ids, 'unread' => count]. */
function gfMemberNotifsRead(int $id, int $userId): array {
    $db = Database::getInstance();
    $ids = array_map('intval', array_column($db->query("SELECT notification_id FROM notifications
                WHERE reference_type = :rt AND reference_id = :id AND user_id = :uid AND status != 'Read'")
        ->bind(':rt', GF_REF_MEMBER)->bind(':id', $id)->bind(':uid', $userId)->resultSet(), 'notification_id'));
    if ($ids) {
        $db->query("UPDATE notifications SET status = 'Read', read_at = NOW()
                    WHERE reference_type = :rt AND reference_id = :id AND user_id = :uid AND status != 'Read'")
           ->bind(':rt', GF_REF_MEMBER)->bind(':id', $id)->bind(':uid', $userId)->execute();
    }
    return ['read' => $ids, 'unread' => gfUnreadCount($userId)];
}
