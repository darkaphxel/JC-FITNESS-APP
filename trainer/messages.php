<?php
// ============================================
// TRAINER — MESSAGES (1:1 chat with assigned members)
// Messenger-style workspace in one SPA fragment:
//   · Inbox     — search, All / Unread / Pinned / Archived filters and a
//                 per-chat menu to pin, mute, archive or mark unread
//   · Thread    — grouped bubbles, replies, reactions, photos, GIFs,
//                 documents, links, search in conversation, older pages
//   · Chat info — member snapshot (plan, sessions, streak, health note),
//                 customize (color, nickname), privacy toggles and a
//                 Media · Files · Links browser with a lightbox gallery
// A conversation only exists between a trainer and a member whose
// members.primary_trainer_id points at this trainer — mirrors the
// existing assignment relationship used across the rest of the app.
// How a stored message is described (photo / GIF / document, reply
// quotes, previews) is shared with member/messages.php and both chat
// widgets through includes/chat_helpers.php. The inbox-state columns come
// from migrations/2026_09_chat_inbox_tools.sql.
// ============================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/chat_helpers.php';

$auth->requireRole(['trainer']);

$user_id = (int)$_SESSION['user_id'];
$db      = Database::getInstance();

$trainer = $db->query("SELECT trainer_id FROM trainers WHERE user_id = :uid")
              ->bind(':uid', $user_id)->single();
if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer not found</div>';
    exit();
}
$trainer_id = (int)$trainer['trainer_id'];

function msg_photo_url($photo_path) {
    if (empty($photo_path)) return null;
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    return null;
}

function msg_json($data) {
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// Trainer chat comes with personal training — PT sessions left, or an old
// Premium plan (includes/pt_packages.php, same rule as member/messages.php) —
// so only those members on this trainer's roster are chattable. Seed data has
// members without it who still carry a primary_trainer_id; they must not show up here.
require_once '../includes/pt_packages.php';
define('MSG_PREMIUM_JOIN', "JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                          AND " . jcTrainerAccessSql('m', 'mp'));

// Columns every message payload is built from (see chat_decorate_message()).
const MSG_COLS = "message_id, sender_user_id, body, attachment_path, attachment_name, attachment_size,
                  reply_to_id, is_read, read_at, created_at";
const MSG_PAGE = 60;

// Resolve a member_id that belongs to this trainer's roster, or die trying.
function msg_owned_member($db, $trainer_id, $member_id) {
    $row = $db->query("SELECT m.member_id, m.membership_status, u.user_id, u.first_name,
                              CONCAT(u.first_name,' ',u.last_name) AS name, u.profile_photo
                       FROM members m JOIN users u ON m.user_id = u.user_id
                       " . MSG_PREMIUM_JOIN . "
                       WHERE m.member_id = :mid AND m.primary_trainer_id = :tid")
              ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single();
    if ($row) $row['photo_url'] = msg_photo_url($row['profile_photo'] ?? '');
    return $row;
}

function msg_require_member($db, $trainer_id, $member_id) {
    $member = msg_owned_member($db, $trainer_id, $member_id);
    if (!$member) msg_json(['success' => false, 'message' => 'Member not found.']);
    return $member;
}

// Find-or-create the conversation row for this (member, trainer) pair.
function msg_get_conversation($db, $member_id, $trainer_id) {
    $db->query("INSERT IGNORE INTO conversations (member_id, trainer_id) VALUES (:mid, :tid)")
       ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->execute();
    return (int)$db->query("SELECT conversation_id FROM conversations WHERE member_id=:mid AND trainer_id=:tid")
                   ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single()['conversation_id'];
}

// Attach {emoji, count, reacted} reaction summaries to each message in
// $messages (by reference) — one query for the whole batch rather than
// one per message.
function msg_attach_reactions(&$messages, $db, $user_id) {
    if (empty($messages)) return;
    $ids = array_map(function($m) { return (int)$m['message_id']; }, $messages);
    $placeholders = implode(',', $ids);
    $rows = $db->query("
        SELECT message_id, emoji, COUNT(*) AS cnt, SUM(user_id = :uid) AS mine
        FROM chat_message_reactions
        WHERE message_id IN ($placeholders)
        GROUP BY message_id, emoji
    ")->bind(':uid', $user_id)->resultSet();
    $byMsg = [];
    foreach ($rows as $r) {
        $byMsg[$r['message_id']][] = [
            'emoji'   => $r['emoji'],
            'count'   => (int)$r['cnt'],
            'reacted' => (bool)$r['mine'],
        ];
    }
    foreach ($messages as &$m) {
        $m['reactions'] = $byMsg[$m['message_id']] ?? [];
    }
    unset($m);
}

// Messages as the client renders them: attachment kind/url, reply quotes,
// reactions, and ints where the JS compares ids.
function msg_prepare(array $rows, $db, $cid, $user_id) {
    $rows = array_map('chat_decorate_message', $rows);
    chat_attach_replies($rows, $db, $cid);
    msg_attach_reactions($rows, $db, $user_id);
    foreach ($rows as &$r) {
        $r['message_id']     = (int)$r['message_id'];
        $r['sender_user_id'] = (int)$r['sender_user_id'];
        $r['is_read']        = (int)$r['is_read'];
    }
    unset($r);
    return $rows;
}

// Validate + store an uploaded chat photo (also covers GIFs — a .gif is
// just an image mime type, so no separate GIF pipeline is needed).
// Returns [dbPath, error] — dbPath is null when no file was sent at all.
function msg_handle_upload($file) {
    if (empty($file) || $file['error'] === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($file['error'] !== UPLOAD_ERR_OK) return [null, 'Upload failed.'];

    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $finfo   = finfo_open(FILEINFO_MIME_TYPE);
    $mime    = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!isset($allowed[$mime])) return [null, 'Only JPG, PNG, GIF, or WEBP images are allowed.'];
    if ($file['size'] > MAX_FILE_SIZE) return [null, 'Image must be under 5MB.'];

    $dir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/uploads/chat_attachments/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $filename = 'chat_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) return [null, 'Failed to save image.'];

    return ['uploads/chat_attachments/' . $filename, null];
}

// Photo, GIF file or document — whichever the composer attached (field
// `file`, or `photo` from the floating chat widget). Images keep their own
// pipeline above; anything else must be one of CHAT_DOC_TYPES.
// Returns [dbPath, originalName, bytes, error].
function msg_handle_any_upload() {
    $file = $_FILES['file'] ?? ($_FILES['photo'] ?? null);
    if (empty($file) || $file['error'] === UPLOAD_ERR_NO_FILE) return [null, null, null, null];
    if ($file['error'] !== UPLOAD_ERR_OK) return [null, null, null, 'Upload failed — the file may be too large.'];

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = (string)finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (strpos($mime, 'image/') === 0) {
        list($path, $err) = msg_handle_upload($file);
        return [$path, null, null, $err];
    }
    return chat_store_document($file);
}

// Validates a GIF URL the user picked from GIPHY search before it's stored
// as attachment_path. Unlike an upload, this is NEVER downloaded/re-hosted
// on our own server — GIPHY's API terms require media stay loaded straight
// from their own URLs, not cached, proxied, or copied elsewhere. The host
// is still checked against GIPHY's real CDN so a tampered request can't
// point a message at an arbitrary attacker-chosen URL.
function msg_validate_giphy_url($url) {
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host || !preg_match('/(^|\.)giphy\.com$/i', $host)) return [null, 'Invalid GIF source.'];
    return [$url, null];
}

// Free-text health notes are full of "None" / "n/a" placeholders — only a
// real note earns the amber callout in the chat info panel.
function msg_clean_health($s) {
    $s = trim((string)$s);
    if ($s === '' || preg_match('/^(none|non|no|n\/?a|nil|nothing)\b/i', $s)) return '';
    return $s;
}

// Snapshot of the member for the chat info panel.
function msg_member_profile($db, $trainer_id, $member_id) {
    $p = $db->query("SELECT m.member_code, m.membership_status, m.membership_start_date, m.membership_end_date,
                            m.assigned_at, m.fitness_goal, m.fitness_level, m.health_conditions,
                            m.current_streak, m.total_workouts_completed, m.last_workout_date, mp.plan_name
                     FROM members m LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                     WHERE m.member_id = :mid")
            ->bind(':mid', $member_id)->single() ?: [];
    $done = $db->query("SELECT COUNT(*) AS c FROM sessions
                        WHERE member_id = :mid AND trainer_id = :tid AND status = 'Completed'")
               ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single();
    $next = $db->query("SELECT session_date, start_time, session_type FROM sessions
                        WHERE member_id = :mid AND trainer_id = :tid AND status IN ('Scheduled','Confirmed')
                          AND (session_date > CURDATE() OR (session_date = CURDATE() AND start_time >= CURTIME()))
                        ORDER BY session_date, start_time LIMIT 1")
               ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->single() ?: null;

    $end       = $p['membership_end_date'] ?? null;
    $days_left = $end ? (int)round((strtotime($end) - strtotime(date('Y-m-d'))) / 86400) : null;

    return [
        'plan'          => $p['plan_name'] ?? null,
        'status'        => $p['membership_status'] ?? null,
        'code'          => $p['member_code'] ?? null,
        'start_date'    => $p['membership_start_date'] ?? null,
        'end_date'      => $end,
        'days_left'     => $days_left,
        'coach_since'   => !empty($p['assigned_at']) ? substr($p['assigned_at'], 0, 10) : null,
        'goal'          => !empty($p['fitness_goal']) ? ucfirst(str_replace('_', ' ', $p['fitness_goal'])) : null,
        'level'         => !empty($p['fitness_level']) ? ucfirst($p['fitness_level']) : null,
        'health'        => msg_clean_health($p['health_conditions'] ?? ''),
        'streak'        => (int)($p['current_streak'] ?? 0),
        'workouts'      => (int)($p['total_workouts_completed'] ?? 0),
        'last_workout'  => $p['last_workout_date'] ?? null,
        'sessions_done' => (int)($done['c'] ?? 0),
        'next_session'  => $next ? [
            'date' => $next['session_date'],
            'time' => substr($next['start_time'], 0, 5),
            'type' => $next['session_type'] ?: 'Training session',
        ] : null,
    ];
}

// Conversation list (inbox) — shared by the AJAX endpoint and the initial
// page-data load below, so the two never drift out of sync. The floating
// chat widget reads this too (member_name, photo_url, unread_count, last_*).
// A chat counts as archived only while the member hasn't written since it
// was archived — a new message from them brings it back to the inbox.
function msg_list_conversations($db, $user_id, $trainer_id) {
    $rows = $db->query("
        SELECT m.member_id, u.user_id AS member_user_id, u.first_name,
               CONCAT(u.first_name,' ',u.last_name) AS member_name,
               u.profile_photo, m.membership_status, mp.plan_name,
               c.conversation_id, c.updated_at,
               c.trainer_pinned_at AS pinned_at,
               (c.trainer_pinned_at IS NOT NULL) AS is_pinned,
               COALESCE(c.trainer_muted, 0) AS is_muted,
               COALESCE(c.trainer_marked_unread, 0) AS marked_unread,
               (c.trainer_archived_at IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM chat_messages ca
                    WHERE ca.conversation_id = c.conversation_id
                      AND ca.sender_user_id != :uid AND ca.created_at > c.trainer_archived_at
               )) AS is_archived,
               lm.message_id AS last_id, lm.body AS last_body, lm.attachment_path AS last_attachment,
               lm.attachment_name AS last_attachment_name, lm.created_at AS last_at,
               lm.sender_user_id AS last_sender, lm.is_read AS last_is_read,
               (SELECT COUNT(*) FROM chat_messages cu WHERE cu.conversation_id = c.conversation_id
                    AND cu.sender_user_id != :uid AND cu.is_read = 0) AS unread_count
        FROM members m
        JOIN users u ON m.user_id = u.user_id
        " . MSG_PREMIUM_JOIN . "
        LEFT JOIN conversations c ON c.member_id = m.member_id AND c.trainer_id = :tid
        LEFT JOIN chat_messages lm ON lm.message_id = (
             SELECT MAX(cl.message_id) FROM chat_messages cl WHERE cl.conversation_id = c.conversation_id)
        WHERE m.primary_trainer_id = :tid
          AND m.membership_status != 'Expired'
        ORDER BY (c.trainer_pinned_at IS NULL) ASC, c.trainer_pinned_at DESC,
                 (lm.message_id IS NULL) ASC, lm.message_id DESC, u.first_name ASC
    ")->bind(':uid', $user_id)->bind(':tid', $trainer_id)->resultSet();
    foreach ($rows as &$r) {
        $r['photo_url'] = msg_photo_url($r['profile_photo'] ?? '');
        $r['last_kind'] = chat_attachment_kind($r['last_attachment']);
        foreach (['member_id', 'is_pinned', 'is_muted', 'marked_unread', 'is_archived', 'unread_count', 'last_id', 'last_sender', 'last_is_read'] as $k) {
            $r[$k] = (int)$r[$k];
        }
    }
    unset($r);
    return $rows;
}

$action = $_GET['action'] ?? '';

// ── AJAX: conversation list (inbox) ───────────────────────────────────────
if ($action === 'list_conversations') {
    msg_json(['success' => true, 'conversations' => msg_list_conversations($db, $user_id, $trainer_id) ?: []]);
}

// ── AJAX: shared GIF library — every .gif anyone has ever sent through
// the chat, so it can be tapped and re-sent without re-uploading. No
// external GIF service; this is entirely self-hosted from real usage.
if ($action === 'list_gifs') {
    $rows = $db->query("
        SELECT attachment_path, MAX(created_at) AS last_used
        FROM chat_messages
        WHERE attachment_path LIKE '%.gif'
        GROUP BY attachment_path
        ORDER BY last_used DESC
        LIMIT 40
    ")->resultSet();
    $gifs = array_map(function($r) { return chat_attachment_url($r['attachment_path']); }, $rows ?: []);
    msg_json(['success' => true, 'gifs' => $gifs]);
}

// ── AJAX: live GIPHY GIF search (proxied — the API key never reaches the
// browser). Falls back to an error the client already knows how to handle
// (it drops back to the "recently shared" grid above) if no key is set.
// Search-only (no trending): GIPHY's terms require their Trending endpoint
// specifically be called client-side, which would mean exposing the API
// key in JS — simpler and safer to just require a query.
if ($action === 'gif_search') {
    if (GIPHY_API_KEY === '') msg_json(['success' => false, 'message' => 'GIF search not configured']);

    $q = trim($_GET['q'] ?? '');
    if ($q === '') msg_json(['success' => true, 'gifs' => []]);

    $params = [
        'api_key' => GIPHY_API_KEY,
        'q'       => $q,
        'limit'   => 24,
        'rating'  => 'pg',
    ];

    $ch = curl_init('https://api.giphy.com/v1/gifs/search?' . http_build_query($params));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
    $resp = curl_exec($ch);
    $ok   = $resp !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    curl_close($ch);

    if (!$ok) msg_json(['success' => false, 'message' => 'GIF search failed']);

    $data    = json_decode($resp, true);
    $results = [];
    foreach (($data['data'] ?? []) as $r) {
        $full    = $r['images']['fixed_height']['url']       ?? null;
        $preview = $r['images']['fixed_height_small']['url'] ?? $full;
        if ($full) $results[] = ['url' => $full, 'preview' => $preview];
    }
    msg_json(['success' => true, 'gifs' => $results]);
}

// ── AJAX: total unread across all conversations (sidebar badge) ───────────
if ($action === 'poll_unread') {
    $row = $db->query("
        SELECT COUNT(*) AS c FROM chat_messages cm
        JOIN conversations c ON c.conversation_id = cm.conversation_id
        JOIN members m ON m.member_id = c.member_id
        " . MSG_PREMIUM_JOIN . "
        WHERE c.trainer_id = :tid AND cm.sender_user_id != :uid AND cm.is_read = 0
    ")->bind(':tid', $trainer_id)->bind(':uid', $user_id)->single();
    msg_json(['unread_count' => (int)($row['c'] ?? 0)]);
}

// ── AJAX: a thread — the newest page on open, an older page (before_id)
// when scrolling back, or only what's new (after_id) while polling ─────────
if ($action === 'get_messages') {
    $member_id = (int)($_GET['member_id'] ?? 0);
    $after_id  = (int)($_GET['after_id'] ?? 0);
    $before_id = (int)($_GET['before_id'] ?? 0);
    $initial   = !$after_id && !$before_id;

    $member = msg_require_member($db, $trainer_id, $member_id);
    $cid    = msg_get_conversation($db, $member_id, $trainer_id);

    // Mark the member's messages read — unless the poll says the tab is in
    // the background (mark_read=0), so "Seen" only shows once the trainer
    // actually had the thread in front of them.
    if (($_GET['mark_read'] ?? '1') !== '0') {
        $db->query("UPDATE chat_messages SET is_read=1, read_at=NOW()
                    WHERE conversation_id=:cid AND sender_user_id != :uid AND is_read=0")
           ->bind(':cid', $cid)->bind(':uid', $user_id)->execute();
    }
    if ($initial) {
        $db->query("UPDATE conversations SET trainer_marked_unread = 0, updated_at = updated_at
                    WHERE conversation_id = :cid AND trainer_marked_unread = 1")
           ->bind(':cid', $cid)->execute();
    }

    $has_more = null;
    if ($after_id) {
        $rows = $db->query("SELECT " . MSG_COLS . " FROM chat_messages
                            WHERE conversation_id = :cid AND message_id > :aid
                            ORDER BY message_id ASC LIMIT 300")
                   ->bind(':cid', $cid)->bind(':aid', $after_id)->resultSet();
    } else {
        $q = $db->query("SELECT " . MSG_COLS . " FROM chat_messages
                         WHERE conversation_id = :cid" . ($before_id ? " AND message_id < :bid" : "") . "
                         ORDER BY message_id DESC LIMIT " . (MSG_PAGE + 1))
                ->bind(':cid', $cid);
        if ($before_id) $q->bind(':bid', $before_id);
        $rows     = $q->resultSet();
        $has_more = count($rows) > MSG_PAGE;
        $rows     = array_reverse(array_slice($rows, 0, MSG_PAGE));
    }
    $messages = msg_prepare($rows ?: [], $db, $cid, $user_id);

    // Newest of MY messages the member has read — lets a poll flip
    // "Sent" to "Seen" on messages the thread already shows.
    $seen = $db->query("SELECT message_id, read_at FROM chat_messages
                        WHERE conversation_id = :cid AND sender_user_id = :uid AND is_read = 1
                        ORDER BY message_id DESC LIMIT 1")
               ->bind(':cid', $cid)->bind(':uid', $user_id)->single();

    $out = [
        'success'         => true,
        'conversation_id' => $cid,
        'my_user_id'      => $user_id,
        'messages'        => $messages,
        'has_more'        => $has_more,
        'seen_upto'       => (int)($seen['message_id'] ?? 0),
        'seen_at'         => $seen['read_at'] ?? null,
    ];

    if ($after_id) {
        // Reactions can change on messages the thread already shows (the
        // member reacting to an older one) — ship a snapshot of the recent
        // window so the open thread stays in sync without a reload.
        $win = $db->query("SELECT MIN(message_id) AS lo FROM (
                               SELECT message_id FROM chat_messages WHERE conversation_id = :cid
                               ORDER BY message_id DESC LIMIT 80) w")
                  ->bind(':cid', $cid)->single();
        $lo   = (int)($win['lo'] ?? 0);
        $snap = [];
        if ($lo) {
            $rs = $db->query("SELECT r.message_id, r.emoji, COUNT(*) AS cnt, SUM(r.user_id = :uid) AS mine
                              FROM chat_message_reactions r
                              JOIN chat_messages cm ON cm.message_id = r.message_id
                              WHERE cm.conversation_id = :cid AND r.message_id >= :lo
                              GROUP BY r.message_id, r.emoji")
                     ->bind(':uid', $user_id)->bind(':cid', $cid)->bind(':lo', $lo)->resultSet();
            foreach ($rs as $r) {
                $snap[(int)$r['message_id']][] = ['emoji' => $r['emoji'], 'count' => (int)$r['cnt'], 'reacted' => (bool)$r['mine']];
            }
        }
        $out['reaction_window_from'] = $lo;
        $out['reactions']            = (object)$snap;
    }

    if ($initial) {
        $conv = $db->query("SELECT trainer_color, trainer_muted FROM conversations WHERE conversation_id = :cid")
                   ->bind(':cid', $cid)->single();
        $out['member_name']       = $member['name'];
        $out['member_first_name'] = $member['first_name'];
        $out['member_photo_url']  = $member['photo_url'];
        $out['color']             = $conv['trainer_color'] ?? null;
        $out['is_muted']          = (int)($conv['trainer_muted'] ?? 0);
        $out['profile']           = msg_member_profile($db, $trainer_id, $member_id);
    }
    msg_json($out);
}

// ── AJAX: everything shared in a chat — Media (photos + GIFs), Files
// (documents) and Links (URLs in message text) — for the info panel ───────
if ($action === 'shared_media') {
    $member_id = (int)($_GET['member_id'] ?? 0);
    msg_require_member($db, $trainer_id, $member_id);
    $cid = msg_get_conversation($db, $member_id, $trainer_id);

    $rows = $db->query("SELECT message_id, sender_user_id, body, attachment_path, attachment_name, attachment_size, created_at
                        FROM chat_messages
                        WHERE conversation_id = :cid
                          AND (attachment_path IS NOT NULL OR body LIKE '%http%' OR body LIKE '%www.%')
                        ORDER BY message_id DESC LIMIT 1000")
               ->bind(':cid', $cid)->resultSet();

    $media = $files = $links = [];
    foreach ($rows as $r) {
        $base = [
            'message_id'     => (int)$r['message_id'],
            'sender_user_id' => (int)$r['sender_user_id'],
            'created_at'     => $r['created_at'],
        ];
        $kind = chat_attachment_kind($r['attachment_path']);
        if ($kind === 'image' || $kind === 'gif') {
            $media[] = $base + ['url' => chat_attachment_url($r['attachment_path']), 'kind' => $kind];
        } elseif ($kind === 'file') {
            $files[] = $base + [
                'url'  => chat_attachment_url($r['attachment_path']),
                'name' => $r['attachment_name'] ?: basename($r['attachment_path']),
                'size' => $r['attachment_size'] !== null ? (int)$r['attachment_size'] : null,
                'ext'  => strtoupper(chat_attachment_ext($r['attachment_path'])),
            ];
        }
        foreach (chat_extract_links($r['body']) as $l) $links[] = $base + $l;
    }
    msg_json(['success' => true, 'media' => $media, 'files' => $files, 'links' => $links]);
}

// ── AJAX: search in conversation — ids of matching messages, newest first
if ($action === 'search_messages') {
    $member_id = (int)($_GET['member_id'] ?? 0);
    msg_require_member($db, $trainer_id, $member_id);
    $cid = msg_get_conversation($db, $member_id, $trainer_id);

    $q = trim($_GET['q'] ?? '');
    if (mb_strlen($q) < 2) msg_json(['success' => true, 'ids' => []]);
    $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
    $rows = $db->query("SELECT message_id FROM chat_messages
                        WHERE conversation_id = :cid AND (body LIKE :q OR attachment_name LIKE :q)
                        ORDER BY message_id DESC LIMIT 200")
               ->bind(':cid', $cid)->bind(':q', $like)->resultSet();
    msg_json(['success' => true, 'ids' => array_map(function($r) { return (int)$r['message_id']; }, $rows ?: [])]);
}

$post_action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';

// ── AJAX: send a message (text, a photo/GIF, a document, or text + one) ──
if ($post_action === 'send') {
    $member_id = (int)($_POST['member_id'] ?? 0);
    $member    = msg_require_member($db, $trainer_id, $member_id);
    if ($member['membership_status'] === 'Expired') {
        msg_json(['success' => false, 'message' => 'This member\'s membership has expired. New messages cannot be sent.']);
    }

    $body = trim(strip_tags($_POST['body'] ?? ''));
    if (mb_strlen($body) > 2000) $body = mb_substr($body, 0, 2000);

    // Re-sending a GIF already in the shared library — validate the path is
    // one that was actually sent before (prevents pointing this at an
    // arbitrary server file) rather than trusting the client's string.
    $attachment_path = null;
    $att_name = $att_size = null;
    $existing_gif = trim($_POST['existing_gif'] ?? '');
    if ($existing_gif !== '') {
        $ok = $db->query("SELECT 1 FROM chat_messages WHERE attachment_path = :p AND attachment_path LIKE '%.gif' LIMIT 1")
                 ->bind(':p', $existing_gif)->single();
        if ($ok) $attachment_path = $existing_gif;
    }

    $upload_error = null;
    $giphy_url = trim($_POST['giphy_url'] ?? '');
    if (!$attachment_path && $giphy_url !== '') {
        list($attachment_path, $upload_error) = msg_validate_giphy_url($giphy_url);
    }
    if (!$attachment_path && !$upload_error) {
        list($attachment_path, $att_name, $att_size, $upload_error) = msg_handle_any_upload();
    }
    if ($upload_error) msg_json(['success' => false, 'message' => $upload_error]);

    if ($body === '' && !$attachment_path) msg_json(['success' => false, 'message' => 'Message is empty.']);

    try {
        $db->beginTransaction();

        $cid = msg_get_conversation($db, $member_id, $trainer_id);

        // A reply may only quote a message from this same conversation.
        $reply_to_id = (int)($_POST['reply_to_id'] ?? 0);
        if ($reply_to_id) {
            $ok = $db->query("SELECT 1 FROM chat_messages WHERE message_id = :rid AND conversation_id = :cid")
                     ->bind(':rid', $reply_to_id)->bind(':cid', $cid)->single();
            if (!$ok) $reply_to_id = 0;
        }

        $db->query("INSERT INTO chat_messages
                        (conversation_id, sender_user_id, body, attachment_path, attachment_name, attachment_size, reply_to_id)
                    VALUES (:cid, :uid, :body, :att, :aname, :asize, :rid)")
           ->bind(':cid', $cid)->bind(':uid', $user_id)->bind(':body', $body)
           ->bind(':att', $attachment_path)->bind(':aname', $att_name)->bind(':asize', $att_size)
           ->bind(':rid', $reply_to_id ?: null)
           ->execute();
        $message_id = (int)$db->lastInsertId();

        // Writing into an archived chat brings it back to the inbox.
        $db->query("UPDATE conversations SET updated_at = NOW(), trainer_archived_at = NULL WHERE conversation_id = :cid")
           ->bind(':cid', $cid)->execute();

        $db->query("INSERT INTO notifications
                    (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                    VALUES (:uid, 'In-App', :subject, :message, 'chat_message', :cid, '', NOW())")
           ->bind(':uid', $member['user_id'])
           ->bind(':subject', '💬 New message from your trainer')
           ->bind(':message', chat_preview_text($body, $attachment_path, $att_name))
           ->bind(':cid', $cid)
           ->execute();

        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        msg_json(['success' => false, 'message' => 'Failed to send.']);
    }

    $row = $db->query("SELECT " . MSG_COLS . " FROM chat_messages WHERE message_id = :id")
              ->bind(':id', $message_id)->single();
    $msg = msg_prepare([$row], $db, $cid, $user_id)[0];
    msg_json(['success' => true, 'message' => $msg]);
}

// ── AJAX: inbox state — pin / archive / mute / mark (un)read ─────────────
// conversations.updated_at is ON UPDATE CURRENT_TIMESTAMP; pinning or
// muting a chat must not look like new activity, hence updated_at = updated_at.
if ($post_action === 'set_flag') {
    $member_id = (int)($_POST['member_id'] ?? 0);
    msg_require_member($db, $trainer_id, $member_id);

    $on   = ($_POST['value'] ?? '') === '1';
    $sets = [
        'pin'     => 'trainer_pinned_at = '     . ($on ? 'NOW()' : 'NULL'),
        'archive' => 'trainer_archived_at = '   . ($on ? 'NOW()' : 'NULL'),
        'mute'    => 'trainer_muted = '         . ($on ? '1' : '0'),
        'unread'  => 'trainer_marked_unread = ' . ($on ? '1' : '0'),
    ];
    $flag = $_POST['flag'] ?? '';
    if (!isset($sets[$flag])) msg_json(['success' => false, 'message' => 'Unknown option.']);

    $cid = msg_get_conversation($db, $member_id, $trainer_id);
    $db->query("UPDATE conversations SET {$sets[$flag]}, updated_at = updated_at WHERE conversation_id = :cid")
       ->bind(':cid', $cid)->execute();

    // "Mark as read" from the inbox reads the member's messages too.
    if ($flag === 'unread' && !$on) {
        $db->query("UPDATE chat_messages SET is_read=1, read_at=NOW()
                    WHERE conversation_id=:cid AND sender_user_id != :uid AND is_read=0")
           ->bind(':cid', $cid)->bind(':uid', $user_id)->execute();
    }
    msg_json(['success' => true]);
}

// ── AJAX: color / reactions ─────────────────────────────────────────────
if (in_array($post_action, ['set_color', 'react', 'unreact'], true)) {
    if ($post_action === 'set_color') {
        $member_id = (int)($_POST['member_id'] ?? 0);
        msg_require_member($db, $trainer_id, $member_id);

        $allowed = ['red','blue','purple','green','orange','pink','teal'];
        $color = in_array($_POST['color'] ?? '', $allowed, true) ? $_POST['color'] : null;
        $cid = msg_get_conversation($db, $member_id, $trainer_id);
        $db->query("UPDATE conversations SET trainer_color = :c, updated_at = updated_at WHERE conversation_id = :cid")
           ->bind(':c', $color)->bind(':cid', $cid)->execute();
        msg_json(['success' => true, 'color' => $color]);
    }

    // react / unreact — the message must belong to one of THIS trainer's
    // own conversations (no reacting on another trainer's chats).
    $message_id = (int)($_POST['message_id'] ?? 0);
    $owned = $db->query("
        SELECT 1 FROM chat_messages cm
        JOIN conversations c ON c.conversation_id = cm.conversation_id
        WHERE cm.message_id = :mid AND c.trainer_id = :tid
    ")->bind(':mid', $message_id)->bind(':tid', $trainer_id)->single();
    if (!$owned) msg_json(['success' => false, 'message' => 'Message not found.']);

    if ($post_action === 'react') {
        $emoji = trim($_POST['emoji'] ?? '');
        if ($emoji === '' || mb_strlen($emoji) > 8) msg_json(['success' => false]);
        $db->query("INSERT INTO chat_message_reactions (message_id, user_id, emoji) VALUES (:mid, :uid, :e)
                    ON DUPLICATE KEY UPDATE emoji = VALUES(emoji)")
           ->bind(':mid', $message_id)->bind(':uid', $user_id)->bind(':e', $emoji)->execute();
    } else {
        $db->query("DELETE FROM chat_message_reactions WHERE message_id = :mid AND user_id = :uid")
           ->bind(':mid', $message_id)->bind(':uid', $user_id)->execute();
    }
    msg_json(['success' => true]);
}

// ══════════════════════════════════════════════════════════════════════════
// PAGE DATA (initial render)
// ══════════════════════════════════════════════════════════════════════════
$conversations = msg_list_conversations($db, $user_id, $trainer_id);

// Deep-link: bell click on a chat_message notification passes ?member_id=
$deep_member_id = (int)($_GET['member_id'] ?? 0);
?>
<div class="page-title mb-4">
    <h2><i class="fas fa-comments text-danger"></i> Messages</h2>
    <p>Chat directly with your assigned members</p>
</div>

<div class="tm-root" id="tmRoot">
<div class="tm-shell">
<div class="tm" id="tmWrap">

    <!-- ═════════ Inbox ═════════ -->
    <aside class="tm-inbox" aria-label="Conversations">
        <div class="tm-inbox-head">
            <h3>Chats</h3>
            <span class="tm-inbox-sub" id="tmInboxSub"></span>
        </div>
        <div class="tm-search">
            <i class="fas fa-magnifying-glass"></i>
            <input type="text" id="tmSearch" placeholder="Search members" autocomplete="off" aria-label="Search members">
            <button type="button" class="tm-search-x" id="tmSearchX" title="Clear search" hidden><i class="fas fa-xmark"></i></button>
        </div>
        <div class="tm-filters" id="tmFilters" role="tablist" aria-label="Filter chats">
            <button type="button" class="tm-filter active" data-filter="all" role="tab" aria-selected="true">All</button>
            <button type="button" class="tm-filter" data-filter="unread" role="tab" aria-selected="false">Unread<b data-count="unread" hidden></b></button>
            <button type="button" class="tm-filter" data-filter="pinned" role="tab" aria-selected="false">Pinned</button>
            <button type="button" class="tm-filter" data-filter="archived" role="tab" aria-selected="false">Archived<b data-count="archived" hidden></b></button>
        </div>
        <div class="tm-list" id="tmList" role="list"></div>
    </aside>

    <!-- ═════════ Thread ═════════ -->
    <section class="tm-chat" id="tmChat" aria-label="Conversation">
        <div class="tm-welcome" id="tmWelcome">
            <div class="tm-welcome-art" aria-hidden="true">
                <span class="tm-wb tm-wb-a"><em></em><em></em></span>
                <span class="tm-wb tm-wb-b"><em></em></span>
                <span class="tm-wb tm-wb-c"><i class="fas fa-paperclip"></i></span>
            </div>
            <h3>Your members, one tap away</h3>
            <p>Pick a chat to start. Photos, files and links you share are collected in each chat's info panel.</p>
            <div class="tm-welcome-stats" id="tmWelcomeStats"></div>
        </div>

        <div class="tm-thread" id="tmThread" hidden>
            <header class="tm-head">
                <button type="button" class="tm-hbtn tm-back" id="tmBack" title="Back to chats"><i class="fas fa-arrow-left"></i></button>
                <button type="button" class="tm-person" id="tmPerson" title="Chat info">
                    <span class="tm-av tm-av-md" id="tmHeadAv"></span>
                    <span class="tm-person-txt">
                        <span class="tm-person-name"><span id="tmHeadName">—</span><i class="fas fa-bell-slash tm-muted-ico" id="tmHeadMuted" title="Notifications muted" hidden></i></span>
                        <span class="tm-person-sub" id="tmHeadSub"></span>
                    </span>
                </button>
                <button type="button" class="tm-hbtn" id="tmFindBtn" title="Search in conversation"><i class="fas fa-magnifying-glass"></i></button>
                <button type="button" class="tm-hbtn" id="tmInfoBtn" title="Chat info" aria-controls="tmInfo" aria-expanded="false"><i class="fas fa-circle-info"></i></button>
            </header>

            <div class="tm-findbar" id="tmFindbar" hidden>
                <div class="tm-find-field">
                    <i class="fas fa-magnifying-glass"></i>
                    <input type="text" id="tmFindInput" placeholder="Search in conversation" autocomplete="off" aria-label="Search in conversation">
                </div>
                <span class="tm-find-count" id="tmFindCount"></span>
                <button type="button" class="tm-find-nav" id="tmFindOlder" title="Older match (Enter)" disabled><i class="fas fa-chevron-up"></i></button>
                <button type="button" class="tm-find-nav" id="tmFindNewer" title="Newer match (Shift+Enter)" disabled><i class="fas fa-chevron-down"></i></button>
                <button type="button" class="tm-find-done" id="tmFindDone">Done</button>
            </div>

            <div class="tm-scroll" id="tmScroll" aria-live="polite"></div>

            <div class="tm-bottom" id="tmBottom">
                <button type="button" class="tm-jump" id="tmJump" hidden><i class="fas fa-arrow-down"></i><span id="tmJumpTxt">Jump to latest</span></button>

                <div class="tm-pop tm-attach" id="tmAttachPop" role="menu" aria-label="Attach">
                    <button type="button" data-attach="photo" role="menuitem">
                        <span class="tm-attach-ico is-photo"><i class="far fa-image"></i></span>
                        <span><b>Photo</b><small>JPG, PNG, WEBP or GIF · up to 5MB</small></span>
                    </button>
                    <button type="button" data-attach="file" role="menuitem">
                        <span class="tm-attach-ico is-file"><i class="far fa-file-lines"></i></span>
                        <span><b>File</b><small>PDF, Word, Excel, PowerPoint · up to 10MB</small></span>
                    </button>
                    <button type="button" data-attach="gif" role="menuitem">
                        <span class="tm-attach-ico is-gif">GIF</span>
                        <span><b>GIF</b><small>Search or upload a GIF</small></span>
                    </button>
                </div>

                <div class="tm-pop tm-quick" id="tmQuickPop" aria-label="Quick replies">
                    <div class="tm-pop-head">
                        <b><i class="fas fa-bolt"></i> Quick replies</b>
                        <small>Tap to insert · personalized with each member's first name</small>
                    </div>
                    <div class="tm-quick-list" id="tmQuickList"></div>
                    <button type="button" class="tm-quick-save" id="tmQuickSave" disabled><i class="fas fa-plus"></i> Save current message as a quick reply</button>
                </div>

                <div class="tm-pop tm-picker" id="tmPicker" aria-label="Emoji and GIFs">
                    <div class="tm-picker-tabs">
                        <button type="button" class="tm-picker-tab active" data-tab="emoji"><i class="far fa-face-smile"></i> Emoji</button>
                        <button type="button" class="tm-picker-tab" data-tab="gif"><i class="fas fa-film"></i> GIFs</button>
                    </div>
                    <div class="tm-emoji-panel" id="tmEmojiPanel"></div>
                    <div class="tm-gif-panel" id="tmGifPanel" hidden>
                        <div class="tm-gif-search" id="tmGifSearchWrap" hidden>
                            <i class="fas fa-magnifying-glass"></i>
                            <input type="text" id="tmGifSearch" placeholder="Search GIFs" autocomplete="off">
                        </div>
                        <div class="tm-gif-grid" id="tmGifGrid"></div>
                    </div>
                </div>

                <div class="tm-reply" id="tmReply" hidden>
                    <span class="tm-reply-bar"></span>
                    <span class="tm-reply-txt"><b id="tmReplyWho"></b><span id="tmReplyText"></span></span>
                    <span class="tm-reply-thumb" id="tmReplyThumb" hidden></span>
                    <button type="button" class="tm-x" id="tmReplyX" title="Cancel reply"><i class="fas fa-xmark"></i></button>
                </div>
                <div class="tm-staged" id="tmStaged" hidden>
                    <span class="tm-staged-thumb" id="tmStagedThumb"></span>
                    <span class="tm-staged-txt"><strong id="tmStagedName"></strong><small id="tmStagedMeta"></small></span>
                    <button type="button" class="tm-x" id="tmStagedX" title="Remove attachment"><i class="fas fa-xmark"></i></button>
                </div>
                <div class="tm-error" id="tmError" role="alert" hidden></div>
                <div class="tm-locked" id="tmLocked" hidden>
                    <i class="fas fa-lock"></i>
                    <span>This member's membership has expired, so new messages can't be sent. You can still read and download everything here.</span>
                </div>

                <div class="tm-composer" id="tmComposer">
                    <button type="button" class="tm-cbtn" id="tmAttachBtn" title="Attach a photo, file or GIF" aria-haspopup="menu"><i class="fas fa-plus"></i></button>
                    <button type="button" class="tm-cbtn" id="tmQuickBtn" title="Quick replies"><i class="fas fa-bolt"></i></button>
                    <div class="tm-field">
                        <textarea id="tmInput" rows="1" maxlength="2000" placeholder="Aa" aria-label="Message"></textarea>
                        <button type="button" class="tm-fbtn tm-fbtn-gif" id="tmGifBtn" title="GIFs">GIF</button>
                        <button type="button" class="tm-fbtn" id="tmEmojiBtn" title="Emoji"><i class="far fa-face-smile"></i></button>
                    </div>
                    <button type="button" class="tm-send like" id="tmSend" title="Send a like" data-mode="like"><i class="fas fa-thumbs-up"></i></button>
                    <input type="file" id="tmPhotoInput" accept="image/png,image/jpeg,image/webp,image/gif" hidden>
                    <input type="file" id="tmFileInput" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv" hidden>
                    <input type="file" id="tmGifInput" accept="image/gif" hidden>
                </div>
            </div>

            <div class="tm-drop" id="tmDrop" aria-hidden="true">
                <span class="tm-drop-ico"><i class="fas fa-cloud-arrow-up"></i></span>
                <b>Drop to attach</b>
                <span>Photos, GIFs, PDFs and documents</span>
            </div>
        </div>
    </section>

    <!-- ═════════ Chat info ═════════ -->
    <div class="tm-scrim" id="tmScrim"></div>
    <aside class="tm-info" id="tmInfo" aria-label="Chat info">
        <div class="tm-info-in">
            <div class="tm-info-main" id="tmInfoMain"></div>
            <div class="tm-info-media" id="tmInfoMedia" hidden>
                <header class="tm-mv-head">
                    <button type="button" class="tm-hbtn" id="tmMediaBack" title="Back to chat info"><i class="fas fa-arrow-left"></i></button>
                    <b>Media, files &amp; links</b>
                </header>
                <div class="tm-seg" id="tmMediaTabs" role="tablist">
                    <button type="button" data-mtab="media" class="active" role="tab">Media</button>
                    <button type="button" data-mtab="files" role="tab">Files</button>
                    <button type="button" data-mtab="links" role="tab">Links</button>
                </div>
                <div class="tm-mv-body" id="tmMediaBody"></div>
            </div>
        </div>
    </aside>

</div><!-- /.tm -->
</div><!-- /.tm-shell -->

<div class="tm-menu" id="tmMenu" role="menu" hidden></div>
<div class="tm-reactpop" id="tmReactPop" hidden></div>
<div class="tm-toast" id="tmToast" role="status" hidden></div>

<div class="tm-lightbox" id="tmLightbox" role="dialog" aria-label="Photo viewer" hidden>
    <div class="tm-lb-top">
        <div class="tm-lb-who">
            <span class="tm-av tm-av-sm" id="tmLbAv"></span>
            <span><b id="tmLbName"></b><small id="tmLbDate"></small></span>
        </div>
        <div class="tm-lb-actions">
            <button type="button" id="tmLbJump" title="Show in chat"><i class="far fa-comment"></i></button>
            <a id="tmLbDownload" href="#" download title="Download"><i class="fas fa-download"></i></a>
            <a id="tmLbOpen" href="#" target="_blank" rel="noopener" title="Open original"><i class="fas fa-up-right-from-square"></i></a>
            <button type="button" id="tmLbClose" title="Close (Esc)"><i class="fas fa-xmark"></i></button>
        </div>
    </div>
    <button type="button" class="tm-lb-nav tm-lb-prev" id="tmLbPrev" title="Previous (←)"><i class="fas fa-chevron-left"></i></button>
    <div class="tm-lb-stage" id="tmLbStage"><img id="tmLbImg" src="" alt=""></div>
    <button type="button" class="tm-lb-nav tm-lb-next" id="tmLbNext" title="Next (→)"><i class="fas fa-chevron-right"></i></button>
    <div class="tm-lb-foot">
        <span class="tm-lb-count" id="tmLbCount"></span>
        <div class="tm-lb-strip" id="tmLbStrip"></div>
    </div>
</div>
</div><!-- /.tm-root -->

<style>
/* ════════════════════════════════════════════════════════════
   Shell — inbox · thread · chat info. Layout switches on the
   card's own width (container queries), so it adapts to the
   sidebar being collapsed as well as to the window.
════════════════════════════════════════════════════════════ */
.tm-root {
    --chat-accent: var(--red); --chat-accent-dark: var(--red-dark);
    --tm-inbox-w: 340px; --tm-info-w: 340px;
}
.tm-shell { container: tmshell / inline-size; }
.tm {
    position: relative; display: grid;
    grid-template-columns: var(--tm-inbox-w) minmax(0, 1fr) 0;
    grid-template-rows: minmax(0, 1fr);
    height: calc(100vh - 220px); min-height: 520px;
    background: var(--surface); border: 1px solid var(--border); border-radius: 22px;
    box-shadow: var(--shadow-sm); overflow: hidden;
    transition: grid-template-columns .28s cubic-bezier(.2, .8, .2, 1);
}
.tm.info-open { grid-template-columns: var(--tm-inbox-w) minmax(0, 1fr) var(--tm-info-w); }

/* Avatars */
.tm-av {
    border-radius: 50%; flex-shrink: 0; overflow: hidden; display: inline-flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--red), #ff6b7a); color: #fff; font-weight: 700; letter-spacing: .01em; user-select: none;
}
.tm-chat .tm-av, .tm-info .tm-av { background: linear-gradient(135deg, var(--chat-accent), var(--chat-accent-dark)); }
.tm-av img { width: 100%; height: 100%; object-fit: cover; display: block; }
.tm-av-xxs { width: 16px; height: 16px; font-size: 7px; }
.tm-av-sm { width: 30px; height: 30px; font-size: 11px; }
.tm-av-md { width: 42px; height: 42px; font-size: 14px; }
.tm-av-lg { width: 52px; height: 52px; font-size: 17px; }
.tm-av-xl { width: 92px; height: 92px; font-size: 30px; }

/* ════════════════════════════════════════════════════════════
   Inbox
════════════════════════════════════════════════════════════ */
.tm-inbox { display: flex; flex-direction: column; min-width: 0; min-height: 0; border-right: 1px solid var(--border); background: var(--surface); }
.tm-inbox-head { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; padding: 18px 18px 12px; }
.tm-inbox-head h3 { font-size: 22px; font-weight: 800; letter-spacing: -.02em; color: var(--text); margin: 0; }
.tm-inbox-sub { font-size: 12px; color: var(--text-muted); white-space: nowrap; }

.tm-search { position: relative; margin: 0 16px 10px; display: flex; align-items: center; flex-shrink: 0; }
.tm-search > i { position: absolute; left: 15px; color: var(--text-light); font-size: 13px; pointer-events: none; }
.tm-search input {
    width: 100%; height: 40px; border-radius: 999px; border: 1.5px solid transparent; background: var(--surface-2);
    color: var(--text); padding: 0 38px 0 40px; font-size: 13.5px; outline: none;
    transition: border-color .15s, background .15s, box-shadow .15s;
}
.tm-search input::placeholder { color: var(--text-light); }
.tm-search input:focus { border-color: color-mix(in srgb, var(--red) 45%, transparent); background: var(--surface); box-shadow: 0 0 0 4px color-mix(in srgb, var(--red) 10%, transparent); }
.tm-search-x {
    position: absolute; right: 8px; width: 26px; height: 26px; border-radius: 50%; border: none; cursor: pointer;
    background: var(--border); color: var(--text-muted); font-size: 11px; display: flex; align-items: center; justify-content: center;
}
.tm-search-x[hidden] { display: none; }

.tm-filters { display: flex; gap: 6px; padding: 0 16px 12px; overflow-x: auto; scrollbar-width: none; flex-shrink: 0; }
.tm-filters::-webkit-scrollbar { display: none; }
.tm-filter {
    flex-shrink: 0; display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 13px;
    border-radius: 999px; border: none; background: transparent; color: var(--text-muted);
    font-size: 13px; font-weight: 600; cursor: pointer; transition: background .15s, color .15s;
}
.tm-filter:hover { background: var(--surface-2); color: var(--text); }
.tm-filter.active { background: var(--red-soft); color: var(--jc-brand-text, var(--red)); }
.tm-filter b {
    min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: var(--red); color: #fff;
    font-size: 10.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center;
}
.tm-filter b[hidden] { display: none; }
.tm-filter[data-filter="archived"] b { background: var(--text-light); }

.tm-list { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; padding: 0 8px 10px; }
.tm-list::-webkit-scrollbar { width: 5px; }
.tm-list::-webkit-scrollbar-thumb { background: var(--border); border-radius: 10px; }
.tm-item {
    position: relative; display: flex; align-items: center; gap: 12px; padding: 10px; border-radius: 14px;
    cursor: pointer; outline: none; transition: background .15s;
}
.tm-item + .tm-item { margin-top: 2px; }
.tm-item:hover, .tm-item:focus-visible { background: var(--surface-2); }
.tm-item:focus-visible { box-shadow: inset 0 0 0 2px color-mix(in srgb, var(--red) 45%, transparent); }
.tm-item.active { background: var(--red-soft); }
.tm-item.active::before { content: ''; position: absolute; left: -8px; top: 14px; bottom: 14px; width: 3px; border-radius: 0 3px 3px 0; background: var(--red); }
.tm-item-body { flex: 1; min-width: 0; }
.tm-item-top { display: flex; align-items: center; gap: 6px; min-width: 0; }
.tm-item-name { font-size: 14.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
.tm-item-flags { display: inline-flex; gap: 6px; color: var(--text-light); font-size: 10.5px; flex-shrink: 0; }
.tm-item-time { margin-left: auto; padding-left: 6px; font-size: 11.5px; color: var(--text-light); flex-shrink: 0; font-variant-numeric: tabular-nums; }
.tm-item-bottom { display: flex; align-items: center; gap: 8px; margin-top: 3px; min-height: 20px; }
.tm-item-preview { flex: 1; min-width: 0; font-size: 13px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-item-preview i { font-size: 11px; margin-right: 4px; }
.tm-item-preview .tm-faint { color: var(--text-light); }
.tm-item.unread .tm-item-name { font-weight: 800; }
.tm-item.unread .tm-item-preview { color: var(--text); font-weight: 600; }
.tm-item.unread .tm-item-time { color: var(--jc-brand-text, var(--red)); font-weight: 700; }
.tm-badge {
    min-width: 20px; height: 20px; padding: 0 6px; border-radius: 999px; background: var(--red); color: #fff;
    font-size: 11px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.tm-dot { width: 10px; height: 10px; border-radius: 50%; background: var(--red); flex-shrink: 0; margin-right: 4px; }
.tm-sent-ico { color: var(--text-light); font-size: 13px; flex-shrink: 0; }
.tm-tag {
    font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 999px; flex-shrink: 0; letter-spacing: .02em;
    background: var(--jc-warning-tint); color: var(--jc-warning-text);
}
.tm-item-more {
    position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
    width: 32px; height: 32px; border-radius: 50%; border: 1px solid var(--border); background: var(--surface);
    color: var(--text-muted); box-shadow: var(--shadow-sm); cursor: pointer; font-size: 13px;
    display: flex; align-items: center; justify-content: center;
    opacity: 0; pointer-events: none; transition: opacity .12s, color .12s;
}
.tm-item:hover .tm-item-more, .tm-item:focus-within .tm-item-more, .tm-item-more.open { opacity: 1; pointer-events: auto; }
.tm-item-more:hover { color: var(--text); }
@media (hover: none) {
    .tm-item-more { position: static; transform: none; opacity: 1; pointer-events: auto; border: none; box-shadow: none; background: transparent; }
}
.tm-list-empty { display: flex; flex-direction: column; align-items: center; text-align: center; padding: 48px 20px; color: var(--text-muted); }
.tm-list-empty .ico {
    width: 56px; height: 56px; border-radius: 18px; background: var(--surface-2); color: var(--text-light);
    display: inline-flex; align-items: center; justify-content: center; font-size: 22px; margin-bottom: 12px;
}
.tm-list-empty b { color: var(--text); font-size: 14px; margin-bottom: 4px; }
.tm-list-empty span { font-size: 12.5px; line-height: 1.5; max-width: 240px; }

/* ════════════════════════════════════════════════════════════
   Thread
════════════════════════════════════════════════════════════ */
.tm-chat { position: relative; display: flex; flex-direction: column; min-width: 0; min-height: 0; background: var(--surface); }
.tm-thread { position: relative; flex: 1; display: flex; flex-direction: column; min-height: 0; }
.tm-thread[hidden], .tm-welcome[hidden] { display: none; }

.tm-welcome {
    flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 32px;
    background: radial-gradient(55% 45% at 50% 38%, color-mix(in srgb, var(--red) 8%, transparent), transparent 70%);
}
.tm-welcome-art { position: relative; width: 170px; height: 124px; margin-bottom: 22px; }
.tm-wb { position: absolute; border-radius: 18px; display: flex; flex-direction: column; justify-content: center; gap: 7px; padding: 0 16px; box-shadow: var(--shadow-md); }
.tm-wb em { display: block; height: 7px; border-radius: 4px; }
.tm-wb-a { left: 0; top: 4px; width: 112px; height: 54px; background: var(--surface-2); border-bottom-left-radius: 6px; }
.tm-wb-a em { background: color-mix(in srgb, var(--text-light) 55%, transparent); }
.tm-wb-a em:last-child { width: 60%; }
.tm-wb-b { right: 0; top: 50px; width: 96px; height: 44px; background: linear-gradient(135deg, var(--red), #ff6b7a); border-bottom-right-radius: 6px; }
.tm-wb-b em { background: rgba(255,255,255,.6); }
.tm-wb-c {
    left: 34px; bottom: 0; width: 40px; height: 40px; padding: 0; align-items: center;
    background: var(--surface); border: 1px solid var(--border); color: var(--red); border-radius: 14px; font-size: 15px;
}
.tm-welcome h3 { font-size: 19px; font-weight: 800; color: var(--text); margin: 0 0 6px; letter-spacing: -.01em; }
.tm-welcome p { font-size: 13.5px; color: var(--text-muted); max-width: 360px; line-height: 1.6; margin: 0 0 18px; }
.tm-welcome-stats { display: flex; gap: 10px; flex-wrap: wrap; justify-content: center; }
.tm-wstat { min-width: 92px; padding: 10px 14px; border-radius: 14px; background: var(--surface-2); display: flex; flex-direction: column; }
.tm-wstat b { font-size: 20px; font-weight: 800; color: var(--text); line-height: 1.2; font-variant-numeric: tabular-nums; }
.tm-wstat span { font-size: 11.5px; color: var(--text-muted); }

/* Header */
.tm-head { display: flex; align-items: center; gap: 4px; padding: 10px 12px 10px 10px; border-bottom: 1px solid var(--border); flex-shrink: 0; min-height: 66px; }
.tm-person {
    flex: 1; min-width: 0; display: flex; align-items: center; gap: 11px; border: none; background: none;
    padding: 5px 8px 5px 5px; border-radius: 14px; cursor: pointer; color: inherit; text-align: left; transition: background .15s;
}
.tm-person:hover { background: var(--surface-2); }
.tm-person-txt { display: flex; flex-direction: column; min-width: 0; line-height: 1.3; }
.tm-person-name { display: flex; align-items: center; gap: 7px; font-size: 15px; font-weight: 700; color: var(--text); min-width: 0; }
.tm-person-name > span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-muted-ico { font-size: 11px; color: var(--text-light); }
.tm-muted-ico[hidden] { display: none; }
.tm-person-sub { display: flex; align-items: center; gap: 7px; font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; min-width: 0; }
.tm-person-sub > span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-person-sub .sep { width: 3px; height: 3px; border-radius: 50%; background: currentColor; opacity: .5; flex-shrink: 0; }
.tm-person-sub i { color: #d69e2e; font-size: 10px; margin-right: 4px; }
.tm-hbtn {
    width: 38px; height: 38px; border-radius: 50%; border: none; background: transparent; color: var(--chat-accent);
    cursor: pointer; display: inline-flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0;
    transition: background .15s;
}
.tm-hbtn:hover { background: color-mix(in srgb, var(--chat-accent) 10%, transparent); }
.tm-hbtn.on { background: color-mix(in srgb, var(--chat-accent) 15%, transparent); }
.tm-back { display: none; }

/* Search in conversation */
.tm-findbar {
    display: flex; align-items: center; gap: 4px; padding: 8px 12px; border-bottom: 1px solid var(--border); flex-shrink: 0;
    background: color-mix(in srgb, var(--chat-accent) 4%, var(--surface)); animation: tm-down .18s ease both;
}
.tm-findbar[hidden] { display: none; }
.tm-find-field { flex: 1; position: relative; display: flex; align-items: center; min-width: 0; }
.tm-find-field i { position: absolute; left: 13px; color: var(--text-light); font-size: 12px; pointer-events: none; }
.tm-find-field input {
    width: 100%; height: 36px; border-radius: 999px; border: 1.5px solid var(--border); background: var(--surface);
    color: var(--text); padding: 0 12px 0 34px; font-size: 13.5px; outline: none;
}
.tm-find-field input:focus { border-color: var(--chat-accent); }
.tm-find-count { font-size: 12px; color: var(--text-muted); white-space: nowrap; min-width: 58px; text-align: center; font-variant-numeric: tabular-nums; }
.tm-find-nav { width: 32px; height: 32px; border-radius: 50%; border: none; background: transparent; color: var(--text-muted); cursor: pointer; }
.tm-find-nav:hover:not(:disabled) { background: var(--surface-2); color: var(--text); }
.tm-find-nav:disabled { opacity: .35; cursor: default; }
.tm-find-done { border: none; background: none; color: var(--chat-accent); font-weight: 700; font-size: 13px; padding: 6px 10px; cursor: pointer; border-radius: 8px; }
.tm-find-done:hover { background: color-mix(in srgb, var(--chat-accent) 10%, transparent); }

/* Message list */
.tm-scroll {
    position: relative; flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain;
    padding: 10px 20px 14px; display: flex; flex-direction: column;
}
.tm-scroll > :first-child { margin-top: auto; }
.tm-feed { display: flex; flex-direction: column; flex-shrink: 0; }
.tm-scroll::-webkit-scrollbar { width: 6px; }
.tm-scroll::-webkit-scrollbar-thumb { background: var(--border); border-radius: 10px; }
.tm-loading { margin: auto; display: flex; gap: 6px; padding: 30px; }
.tm-loading.sm { padding: 8px; margin: 0 auto; }
.tm-loading span { width: 8px; height: 8px; border-radius: 50%; background: var(--text-light); animation: tm-dot 1s infinite ease-in-out; }
.tm-loading span:nth-child(2) { animation-delay: .15s; }
.tm-loading span:nth-child(3) { animation-delay: .3s; }

.tm-day { align-self: center; margin: 20px 0 6px; font-size: 11.5px; font-weight: 600; color: var(--text-muted); letter-spacing: .02em; }
.tm-older { display: flex; justify-content: center; padding: 8px 0 4px; }

.tm-intro { display: flex; flex-direction: column; align-items: center; text-align: center; padding: 28px 12px 14px; }
.tm-intro .tm-av { box-shadow: 0 0 0 5px var(--surface), 0 0 0 7px color-mix(in srgb, var(--chat-accent) 22%, transparent); margin-bottom: 12px; }
.tm-intro > b { font-size: 17px; font-weight: 800; color: var(--text); }
.tm-intro > span { font-size: 12.5px; color: var(--text-muted); margin-top: 3px; }
.tm-intro-btns { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; margin-top: 14px; }
.tm-pill-btn {
    display: inline-flex; align-items: center; gap: 7px; border: 1px solid var(--border); background: var(--surface); color: var(--text);
    font-size: 12.5px; font-weight: 600; padding: 7px 14px; border-radius: 999px; cursor: pointer;
    transition: border-color .15s, color .15s, background .15s;
}
.tm-pill-btn i { font-size: 11.5px; color: var(--chat-accent); }
.tm-pill-btn:hover { border-color: var(--chat-accent); color: var(--chat-accent); background: color-mix(in srgb, var(--chat-accent) 5%, var(--surface)); }

.tm-empty, .tm-state { margin: auto; text-align: center; padding: 24px 12px; max-width: 500px; display: flex; flex-direction: column; align-items: center; animation: tm-pop .3s ease both; }
.tm-empty .tm-av { box-shadow: 0 0 0 6px var(--surface), 0 0 0 8px color-mix(in srgb, var(--chat-accent) 25%, transparent); margin-bottom: 18px; }
.tm-empty h4, .tm-state b { font-size: 18px; font-weight: 800; color: var(--text); margin: 0 0 6px; letter-spacing: -.01em; }
.tm-empty p, .tm-state span { font-size: 13.5px; color: var(--text-muted); margin: 0 0 18px; line-height: 1.6; }
.tm-state > i { font-size: 30px; color: var(--text-light); margin-bottom: 12px; }
.tm-chips { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; }
.tm-chip {
    border: 1px solid var(--border); background: var(--surface); color: var(--text); font-size: 13px; font-weight: 500;
    padding: 8px 14px; border-radius: 999px; cursor: pointer; max-width: 100%;
    transition: border-color .15s, background .15s, color .15s, transform .15s;
}
.tm-chip:hover { border-color: var(--chat-accent); color: var(--chat-accent); background: color-mix(in srgb, var(--chat-accent) 6%, var(--surface)); transform: translateY(-1px); }

/* Rows & bubbles */
.tm-row { display: flex; flex-direction: column; margin-top: 2px; }
.tm-row.start, .tm-row.solo { margin-top: 14px; }
.tm-row.mine { align-items: flex-end; }
.tm-row.theirs { align-items: flex-start; }
.tm-line { position: relative; z-index: 1; display: flex; align-items: center; gap: 6px; max-width: min(660px, 80%); min-width: 0; }
.tm-row.mine .tm-line { flex-direction: row-reverse; }
.tm-av-slot { width: 30px; flex-shrink: 0; display: flex; align-self: flex-end; margin-right: 2px; }
.tm-stack { display: flex; flex-direction: column; gap: 2px; min-width: 0; max-width: 100%; }
.tm-row.mine .tm-stack { align-items: flex-end; }
.tm-row.theirs .tm-stack { align-items: flex-start; }
.tm-row.pending .tm-stack { opacity: .62; }

.tm-b { border-radius: 20px; }
.tm-bubble {
    padding: 9px 14px; font-size: 14px; line-height: 1.5; max-width: 100%;
    white-space: pre-wrap; word-break: break-word; overflow-wrap: anywhere;
}
.tm-row.theirs .tm-bubble { background: var(--surface-2); color: var(--text); }
.tm-row.mine .tm-bubble { background: var(--chat-accent); color: #fff; }
.tm-bubble a { text-decoration: underline; text-underline-offset: 2px; }
.tm-row.mine .tm-bubble a { color: #fff; }
.tm-row.theirs .tm-bubble a { color: var(--chat-accent); }
.tm-bubble.emoji { background: transparent !important; padding: 0 2px; font-size: 38px; line-height: 1.2; }
.tm-bubble mark { background: #fde047; color: #1a1a1a; border-radius: 3px; padding: 0 1px; }
.tm-row.find-hit .tm-bubble:not(.emoji) { box-shadow: 0 0 0 2px #facc15; }
/* Grouped corners — a run of messages reads as one block */
.tm-row.mine.start  .tm-b:last-child  { border-bottom-right-radius: 6px; }
.tm-row.mine.mid    .tm-b             { border-top-right-radius: 6px; border-bottom-right-radius: 6px; }
.tm-row.mine.end    .tm-b:first-child { border-top-right-radius: 6px; }
.tm-row.theirs.start .tm-b:last-child  { border-bottom-left-radius: 6px; }
.tm-row.theirs.mid   .tm-b             { border-top-left-radius: 6px; border-bottom-left-radius: 6px; }
.tm-row.theirs.end   .tm-b:first-child { border-top-left-radius: 6px; }
.tm-row.flash .tm-b { animation: tm-flash 1.7s ease; }

.tm-media { display: block; border: none; padding: 0; background: none; cursor: zoom-in; overflow: hidden; max-width: min(300px, 100%); }
.tm-img { display: block; max-width: 100%; max-height: 320px; min-width: 64px; min-height: 64px; object-fit: cover; background: var(--surface-2); border-radius: inherit; }
.tm-row.theirs .tm-media { box-shadow: inset 0 0 0 1px var(--border); }

.tm-file {
    display: flex; align-items: center; gap: 12px; min-width: 230px; max-width: 330px;
    padding: 10px 12px 10px 10px; text-decoration: none !important; transition: filter .15s;
}
.tm-row.theirs .tm-file { background: var(--surface-2); color: var(--text); }
.tm-row.mine .tm-file { background: var(--chat-accent); color: #fff; }
a.tm-file:hover { filter: brightness(.95); }
.tm-file-ico {
    width: 42px; height: 48px; border-radius: 10px; flex-shrink: 0; display: flex; flex-direction: column;
    align-items: center; justify-content: center; gap: 1px; font-size: 16px; color: #fff;
}
.tm-file-ico small { font-size: 8.5px; font-weight: 800; letter-spacing: .04em; line-height: 1; }
.ft-pdf { background: #e5484d; } .ft-doc { background: #2563eb; } .ft-xls { background: #16a34a; }
.ft-ppt { background: #ea580c; } .ft-txt { background: #64748b; }
.tm-row.mine .tm-file .tm-file-ico { box-shadow: 0 0 0 2px rgba(255,255,255,.35); }
.tm-file-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.35; }
.tm-file-txt b { font-size: 13.5px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-file-txt small { font-size: 11.5px; opacity: .78; }
.tm-file-dl { width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 13px; }
.tm-row.theirs .tm-file-dl { background: var(--surface); color: var(--text-muted); }
.tm-row.mine .tm-file-dl { background: rgba(255,255,255,.2); color: #fff; }
.tm-progress { display: block; height: 4px; margin-top: 6px; border-radius: 4px; background: rgba(127,127,127,.3); overflow: hidden; }
.tm-progress i { display: block; height: 100%; width: 0; background: currentColor; border-radius: inherit; transition: width .2s; }

/* Reply context above a bubble */
.tm-replyctx { display: flex; flex-direction: column; max-width: min(520px, 72%); margin-bottom: -12px; min-width: 0; }
.tm-row.theirs .tm-replyctx { margin-left: 38px; align-items: flex-start; }
.tm-row.mine .tm-replyctx { align-items: flex-end; }
.tm-replyctx-label { font-size: 11.5px; color: var(--text-muted); display: inline-flex; align-items: center; gap: 5px; margin: 0 8px 3px; }
.tm-replyctx-label i { font-size: 10px; }
.tm-quote {
    display: flex; align-items: center; gap: 8px; border: none; cursor: pointer; text-align: left; max-width: 100%; min-width: 0;
    font: inherit; font-size: 13px; line-height: 1.4; color: var(--text-muted);
    background: color-mix(in srgb, var(--surface-2) 55%, var(--surface)); border: 1px solid var(--border);
    padding: 8px 12px 20px; border-radius: 16px; transition: background .15s;
}
.tm-quote:hover { background: var(--surface-2); }
.tm-quote span { overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; white-space: pre-wrap; word-break: break-word; }
.tm-quote img { width: 40px; height: 40px; border-radius: 8px; object-fit: cover; flex-shrink: 0; }

/* Reactions */
.tm-reactions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: -8px; position: relative; z-index: 2; padding: 0 10px; }
.tm-reaction {
    display: inline-flex; align-items: center; gap: 3px; border: 2px solid var(--surface); background: var(--surface-2);
    border-radius: 999px; padding: 0 7px; font-size: 13px; line-height: 1.55; cursor: pointer; color: var(--text-muted);
    font-weight: 700; box-shadow: 0 1px 3px rgba(0,0,0,.08);
}
.tm-reaction small { font-size: 11px; font-weight: 700; }
.tm-reaction.mine { background: color-mix(in srgb, var(--chat-accent) 16%, var(--surface)); color: var(--chat-accent); }

/* Hover actions */
.tm-acts { display: flex; align-items: center; gap: 1px; opacity: 0; transition: opacity .12s; flex-shrink: 0; }
.tm-row:hover .tm-acts, .tm-acts.open, .tm-row.sel .tm-acts { opacity: 1; }
.tm-acts button {
    width: 30px; height: 30px; border-radius: 50%; border: none; background: transparent; color: var(--text-light);
    cursor: pointer; font-size: 13px; display: flex; align-items: center; justify-content: center;
}
.tm-acts button:hover { background: var(--surface-2); color: var(--text-muted); }

.tm-meta { font-size: 11px; color: var(--text-light); margin: 4px 8px 0; }
.tm-row.theirs .tm-meta { margin-left: 46px; }
.tm-seen { display: flex; justify-content: flex-end; margin: 4px 2px 0; }
.tm-status { font-size: 11px; color: var(--text-light); margin: 3px 6px 0; display: inline-flex; align-items: center; gap: 4px; }

/* Composer */
.tm-bottom { position: relative; flex-shrink: 0; padding: 8px 14px 14px; }
.tm-jump {
    position: absolute; left: 50%; bottom: calc(100% + 10px); transform: translateX(-50%); z-index: 6;
    display: inline-flex; align-items: center; gap: 8px; height: 36px; padding: 0 16px; border-radius: 999px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text); font-size: 12.5px; font-weight: 700;
    box-shadow: var(--jc-shadow-float); cursor: pointer; animation: tm-pop .18s ease both;
}
.tm-jump i { color: var(--chat-accent); }
.tm-jump.has-new { background: var(--chat-accent); color: #fff; border-color: transparent; }
.tm-jump.has-new i { color: #fff; }
.tm-jump[hidden] { display: none; }

.tm-composer { display: flex; align-items: flex-end; gap: 2px; }
.tm-cbtn {
    width: 38px; height: 38px; margin-bottom: 3px; border-radius: 50%; border: none; background: transparent; color: var(--chat-accent);
    cursor: pointer; font-size: 17px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    transition: background .15s;
}
.tm-cbtn:hover, .tm-cbtn.active { background: color-mix(in srgb, var(--chat-accent) 10%, transparent); }
.tm-cbtn i { transition: transform .2s ease; }
#tmAttachBtn.active i { transform: rotate(45deg); }
.tm-field {
    flex: 1; min-width: 0; display: flex; align-items: flex-end; gap: 2px; margin-left: 4px;
    background: var(--surface-2); border: 1.5px solid transparent; border-radius: 22px; padding: 3px 5px 3px 16px;
    transition: border-color .15s, background .15s, box-shadow .15s;
}
.tm-field:focus-within { border-color: color-mix(in srgb, var(--chat-accent) 55%, transparent); background: var(--surface); box-shadow: 0 0 0 4px color-mix(in srgb, var(--chat-accent) 10%, transparent); }
.tm-field textarea {
    flex: 1; min-width: 0; resize: none; border: none; outline: none; background: transparent; color: var(--text);
    font: inherit; font-size: 14px; line-height: 1.45; padding: 8px 0; max-height: 150px; min-height: 36px;
}
.tm-field textarea::placeholder { color: var(--text-light); }
.tm-fbtn {
    height: 34px; min-width: 34px; border-radius: 17px; border: none; background: transparent; color: var(--chat-accent);
    cursor: pointer; font-size: 17px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; margin-bottom: 1px;
    transition: background .15s;
}
.tm-fbtn:hover, .tm-fbtn.active { background: color-mix(in srgb, var(--chat-accent) 10%, transparent); }
.tm-fbtn-gif { font-size: 10.5px; font-weight: 800; letter-spacing: .04em; padding: 0 8px; }
.tm-send {
    width: 40px; height: 40px; margin: 0 0 1px 6px; border-radius: 50%; border: none; flex-shrink: 0; cursor: pointer;
    background: var(--chat-accent); color: #fff; font-size: 15px; display: flex; align-items: center; justify-content: center;
    box-shadow: 0 4px 12px color-mix(in srgb, var(--chat-accent) 35%, transparent);
    transition: background .15s, transform .12s, color .15s, box-shadow .15s;
}
.tm-send:hover:not(:disabled) { transform: scale(1.06); }
.tm-send:active:not(:disabled) { transform: scale(.92); }
.tm-send.like { background: transparent; color: var(--chat-accent); font-size: 21px; box-shadow: none; }
.tm-send:disabled { opacity: .4; cursor: default; }
.tm-send:not(.like) i { transform: translateX(-1px); }
.tm.locked .tm-composer { display: none; }

.tm-reply, .tm-staged {
    display: flex; align-items: center; gap: 10px; margin: 0 4px 8px; padding: 8px 8px 8px 12px;
    border-radius: 16px; background: var(--surface-2); animation: tm-pop .16s ease both;
}
.tm-reply[hidden], .tm-staged[hidden], .tm-error[hidden], .tm-locked[hidden], .tm-reply-thumb[hidden] { display: none; }
.tm-reply-bar { width: 3px; align-self: stretch; border-radius: 3px; background: var(--chat-accent); flex-shrink: 0; }
.tm-reply-txt, .tm-staged-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.35; }
.tm-reply-txt b { font-size: 12.5px; color: var(--text); font-weight: 700; }
.tm-reply-txt span { font-size: 12.5px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-reply-thumb img { width: 38px; height: 38px; border-radius: 8px; object-fit: cover; display: block; }
.tm-x {
    width: 28px; height: 28px; border-radius: 50%; border: none; background: var(--surface); color: var(--text-muted);
    cursor: pointer; flex-shrink: 0; display: flex; align-items: center; justify-content: center; font-size: 12px;
}
.tm-x:hover { color: var(--red); }
.tm-staged-thumb { width: 46px; height: 46px; border-radius: 11px; overflow: hidden; flex-shrink: 0; display: flex; }
.tm-staged-thumb img { width: 100%; height: 100%; object-fit: cover; }
.tm-staged-thumb .tm-file-ico { width: 46px; height: 46px; border-radius: 11px; }
.tm-staged-txt strong { font-size: 13px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-staged-txt small { font-size: 11.5px; color: var(--text-muted); }
.tm-error { margin: 0 8px 8px; font-size: 12.5px; color: var(--red); display: flex; align-items: center; gap: 6px; }
.tm-locked {
    display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 14px;
    background: var(--jc-warning-tint); color: var(--jc-warning-text); font-size: 13px; font-weight: 500; line-height: 1.45;
}

/* Popovers above the composer */
.tm-pop {
    position: absolute; bottom: calc(100% - 2px); z-index: 12; background: var(--surface); border: 1px solid var(--border);
    border-radius: 18px; box-shadow: var(--jc-shadow-float); display: none; flex-direction: column; overflow: hidden;
}
.tm-pop.open { display: flex; animation: tm-pop .18s ease both; }
.tm-attach { left: 12px; width: 300px; padding: 6px; }
.tm-attach button {
    display: flex; align-items: center; gap: 12px; width: 100%; border: none; background: none; padding: 9px 10px;
    border-radius: 12px; cursor: pointer; text-align: left; color: var(--text);
}
.tm-attach button:hover, .tm-attach button:focus-visible { background: var(--surface-2); outline: none; }
.tm-attach b { display: block; font-size: 13.5px; font-weight: 700; }
.tm-attach small { display: block; font-size: 11.5px; color: var(--text-muted); }
.tm-attach-ico { width: 38px; height: 38px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0; }
.tm-attach-ico.is-photo { background: color-mix(in srgb, #16a34a 14%, transparent); color: #16a34a; }
.tm-attach-ico.is-file { background: color-mix(in srgb, #2563eb 14%, transparent); color: #3b82f6; }
.tm-attach-ico.is-gif { background: color-mix(in srgb, #7c3aed 14%, transparent); color: #8b5cf6; font-size: 10.5px; font-weight: 800; letter-spacing: .04em; }

.tm-quick { left: 52px; width: min(380px, calc(100% - 28px)); max-height: 400px; }
.tm-pop-head { padding: 12px 14px 10px; border-bottom: 1px solid var(--border); display: flex; flex-direction: column; gap: 2px; }
.tm-pop-head b { font-size: 13.5px; color: var(--text); display: inline-flex; align-items: center; gap: 7px; }
.tm-pop-head b i { color: var(--chat-accent); }
.tm-pop-head small { font-size: 11.5px; color: var(--text-muted); }
.tm-quick-list { overflow-y: auto; padding: 6px; flex: 1; min-height: 0; }
.tm-qr {
    display: flex; align-items: flex-start; gap: 8px; width: 100%; padding: 9px 10px; border-radius: 12px;
    cursor: pointer; color: var(--text); font-size: 13px; line-height: 1.45; outline: none;
}
.tm-qr:hover, .tm-qr:focus-visible { background: var(--surface-2); }
.tm-qr-txt { flex: 1; min-width: 0; }
.tm-qr-mine { font-size: 10px; font-weight: 800; color: var(--chat-accent); text-transform: uppercase; letter-spacing: .05em; margin-right: 6px; }
.tm-qr-del {
    width: 26px; height: 26px; border-radius: 50%; border: none; background: transparent; color: var(--text-light); cursor: pointer;
    flex-shrink: 0; font-size: 11px; opacity: 0; transition: opacity .12s;
}
.tm-qr:hover .tm-qr-del, .tm-qr:focus-within .tm-qr-del { opacity: 1; }
.tm-qr-del:hover { color: var(--red); background: var(--surface); }
.tm-quick-save {
    border: none; border-top: 1px solid var(--border); background: none; padding: 11px 14px; font-size: 12.5px; font-weight: 700;
    color: var(--chat-accent); cursor: pointer; text-align: left; display: flex; align-items: center; gap: 8px; flex-shrink: 0;
}
.tm-quick-save:hover:not(:disabled) { background: color-mix(in srgb, var(--chat-accent) 6%, var(--surface)); }
.tm-quick-save:disabled { color: var(--text-light); cursor: default; }

.tm-picker { right: 14px; width: min(380px, calc(100% - 28px)); }
.tm-picker-tabs { display: flex; gap: 4px; padding: 8px; border-bottom: 1px solid var(--border); }
.tm-picker-tab {
    flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 7px 0;
    border: none; background: none; border-radius: 10px; font-size: 12.5px; font-weight: 700; color: var(--text-muted); cursor: pointer;
}
.tm-picker-tab.active { background: color-mix(in srgb, var(--chat-accent) 10%, var(--surface)); color: var(--chat-accent); }
.tm-emoji-panel[hidden], .tm-gif-panel[hidden], .tm-gif-search[hidden] { display: none; }
.tm-emoji-panel emoji-picker {
    width: 100%; height: 330px; display: block; border: none;
    --background: var(--surface, #fff);
    --border-color: transparent;
    --indicator-color: var(--chat-accent);
    --input-border-color: var(--border, #e9ecef);
    --input-font-color: var(--text, #212529);
    --outline-color: var(--chat-accent);
    --text-color: var(--text, #212529);
    --category-font-color: var(--text-muted, #6c757d);
    --button-active-background: var(--surface-2, #f3f4f6);
    --button-hover-background: var(--surface-2, #f3f4f6);
}
.tm-gif-panel { display: flex; flex-direction: column; }
.tm-gif-search { position: relative; margin: 10px 10px 0; }
.tm-gif-search i { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: var(--text-light); font-size: 12px; }
.tm-gif-search input {
    width: 100%; border: 1px solid var(--border); border-radius: 999px; padding: 8px 14px 8px 34px;
    font-size: 13px; background: var(--surface-2); color: var(--text); outline: none;
}
.tm-gif-search input:focus { border-color: var(--chat-accent); background: var(--surface); }
.tm-gif-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; padding: 10px; height: 272px; overflow-y: auto; align-content: start; }
.tm-gif-tile { border: none; padding: 0; border-radius: 10px; overflow: hidden; cursor: pointer; aspect-ratio: 1; background: var(--surface-2); transition: transform .12s; }
.tm-gif-tile:hover { transform: scale(1.03); }
.tm-gif-tile img { width: 100%; height: 100%; object-fit: cover; display: block; }
.tm-gif-add {
    border: 1.5px dashed var(--border); border-radius: 10px; aspect-ratio: 1; background: none; cursor: pointer;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px;
    color: var(--text-muted); font-size: 11px; font-weight: 600;
}
.tm-gif-add:hover { border-color: var(--chat-accent); color: var(--chat-accent); }
.tm-gif-note { grid-column: 1 / -1; text-align: center; color: var(--text-muted); font-size: 12px; padding: 28px 8px; }

/* Drag & drop */
.tm-drop {
    position: absolute; inset: 10px; z-index: 20; border-radius: 18px; pointer-events: none;
    border: 2px dashed var(--chat-accent);
    background: color-mix(in srgb, var(--chat-accent) 7%, color-mix(in srgb, var(--surface) 92%, transparent));
    display: none; flex-direction: column; align-items: center; justify-content: center; gap: 4px; color: var(--text-muted); font-size: 13px;
}
.tm-drop-ico {
    width: 64px; height: 64px; border-radius: 20px; background: var(--chat-accent); color: #fff; margin-bottom: 8px;
    display: flex; align-items: center; justify-content: center; font-size: 26px;
    box-shadow: 0 10px 26px color-mix(in srgb, var(--chat-accent) 40%, transparent);
}
.tm-drop b { color: var(--text); font-size: 16px; }
.tm.dragging .tm-drop { display: flex; }

/* ════════════════════════════════════════════════════════════
   Chat info
════════════════════════════════════════════════════════════ */
.tm-scrim { display: none; }
.tm-info { position: relative; min-width: 0; min-height: 0; overflow: hidden; border-left: 1px solid var(--border); background: var(--surface); }
.tm:not(.info-open) .tm-info { visibility: hidden; border-left-color: transparent; }
.tm-info-in { position: relative; width: var(--tm-info-w); max-width: 100%; height: 100%; }
.tm-info-main, .tm-info-media { position: absolute; inset: 0; overflow-y: auto; overscroll-behavior: contain; }
.tm-info-main::-webkit-scrollbar, .tm-mv-body::-webkit-scrollbar { width: 5px; }
.tm-info-main::-webkit-scrollbar-thumb, .tm-mv-body::-webkit-scrollbar-thumb { background: var(--border); border-radius: 10px; }
.tm-info-main { padding: 0 18px 22px; display: flex; flex-direction: column; gap: 16px; }
.tm-info-media { display: flex; flex-direction: column; overflow: hidden; background: var(--surface); z-index: 2; animation: tm-slide .22s ease both; }
.tm-info-media[hidden] { display: none; }

.tm-ihero {
    position: relative; margin: 0 -18px; padding: 30px 18px 14px; text-align: center;
    background: radial-gradient(90% 75% at 50% 0%, color-mix(in srgb, var(--chat-accent) 24%, transparent), transparent 72%);
}
.tm-ihero .tm-av { box-shadow: 0 0 0 4px var(--surface), 0 12px 28px color-mix(in srgb, var(--chat-accent) 32%, transparent); margin-bottom: 12px; }
.tm-iname { font-size: 18px; font-weight: 800; color: var(--text); letter-spacing: -.01em; line-height: 1.25; word-break: break-word; }
.tm-ireal { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
.tm-ichips { display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; margin-top: 10px; }
.tm-chip2 {
    display: inline-flex; align-items: center; gap: 6px; font-size: 11.5px; font-weight: 700; padding: 4px 10px;
    border-radius: 999px; background: var(--surface-2); color: var(--text-muted);
}
.tm-chip2 i { font-size: 9.5px; }
.tm-chip2.plan { background: linear-gradient(135deg, #fff4d6, #ffe7a8); color: #8a5a00; }
[data-theme="dark"] .tm-chip2.plan { background: rgba(245, 180, 40, .16); color: #f6c453; }
.tm-chip2.ok { background: var(--jc-success-tint); color: var(--jc-success-text); }
.tm-chip2.ok i { font-size: 7px; }
.tm-chip2.warn { background: var(--jc-warning-tint); color: var(--jc-warning-text); }
.tm-chip2.warn i, .tm-chip2.bad i { font-size: 7px; }
.tm-chip2.bad { background: var(--red-soft); color: var(--jc-brand-text, var(--red)); }
.tm-info-x {
    display: none; position: absolute; top: 12px; right: 12px; width: 34px; height: 34px; border-radius: 50%; border: none;
    background: var(--surface-2); color: var(--text-muted); cursor: pointer; align-items: center; justify-content: center;
}

.tm-qa { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px; }
.tm-qa button {
    display: flex; flex-direction: column; align-items: center; gap: 6px; border: none; background: none; cursor: pointer;
    padding: 4px 0; color: var(--text-muted); font-size: 11.5px; font-weight: 600; border-radius: 12px;
}
.tm-qa .ico {
    width: 40px; height: 40px; border-radius: 50%; background: var(--surface-2); color: var(--text);
    display: flex; align-items: center; justify-content: center; font-size: 15px; transition: background .15s, color .15s, transform .15s;
}
.tm-qa button:hover .ico { background: color-mix(in srgb, var(--chat-accent) 12%, var(--surface-2)); color: var(--chat-accent); transform: translateY(-1px); }
.tm-qa button.on .ico { background: color-mix(in srgb, var(--chat-accent) 15%, transparent); color: var(--chat-accent); }

.tm-bento { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.tm-tile { background: var(--surface-2); border-radius: 14px; padding: 11px 12px; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.tm-tile-k { font-size: 11px; color: var(--text-muted); display: flex; align-items: center; gap: 6px; font-weight: 600; white-space: nowrap; }
.tm-tile-k i { color: var(--chat-accent); font-size: 11px; width: 13px; text-align: center; }
.tm-tile b { font-size: 21px; font-weight: 800; color: var(--text); line-height: 1.2; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-tile b small { font-size: 11.5px; font-weight: 600; color: var(--text-muted); margin-left: 4px; }
.tm-tile b.txt { font-size: 15px; line-height: 1.6; }
.tm-info-skel { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.tm-info-skel span {
    height: 62px; border-radius: 14px; background-size: 200% 100%; animation: tm-shimmer 1.2s infinite linear;
    background-image: linear-gradient(90deg, var(--surface-2), color-mix(in srgb, var(--surface-2) 55%, var(--surface)), var(--surface-2));
}
.tm-info-skel span:last-child { grid-column: 1 / -1; }

.tm-label { font-size: 10.5px; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; color: var(--text-light); margin-bottom: -8px; }
.tm-next { display: flex; align-items: center; gap: 12px; padding: 10px; border: 1px solid var(--border); border-radius: 14px; }
.tm-next-cal {
    width: 46px; height: 50px; border-radius: 11px; flex-shrink: 0; display: flex; flex-direction: column;
    align-items: center; justify-content: center; background: color-mix(in srgb, var(--chat-accent) 12%, var(--surface)); color: var(--chat-accent);
}
.tm-next-cal small { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; line-height: 1; }
.tm-next-cal b { font-size: 20px; font-weight: 800; line-height: 1.15; }
.tm-next.is-empty .tm-next-cal { background: var(--surface-2); color: var(--text-light); font-size: 18px; }
.tm-next-txt { flex: 1; display: flex; flex-direction: column; min-width: 0; line-height: 1.35; }
.tm-next-txt strong { font-size: 13.5px; color: var(--text); font-weight: 700; }
.tm-next-txt small { font-size: 12px; color: var(--text-muted); }
.tm-next-go {
    width: 32px; height: 32px; border-radius: 50%; border: none; background: var(--surface-2); color: var(--text-muted);
    cursor: pointer; flex-shrink: 0; font-size: 12px;
}
.tm-next-go:hover { color: var(--chat-accent); }
.tm-health {
    display: flex; gap: 10px; padding: 11px 12px; border-radius: 14px; background: var(--jc-warning-tint);
    color: var(--jc-warning-text); font-size: 12.5px; line-height: 1.45;
}
.tm-health > i { margin-top: 2px; }
.tm-health b { display: block; font-size: 10.5px; text-transform: uppercase; letter-spacing: .07em; margin-bottom: 1px; }
.tm-goals { display: flex; flex-wrap: wrap; gap: 6px; }
.tm-goals span {
    display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--text);
    background: var(--surface-2); border-radius: 999px; padding: 5px 11px;
}
.tm-goals i { color: var(--chat-accent); font-size: 10.5px; }

.tm-acc { border-top: 1px solid var(--border); padding-top: 4px; margin-top: -4px; }
.tm-acc-h {
    width: 100%; display: flex; align-items: center; justify-content: space-between; border: none; background: none;
    padding: 10px 4px; font-size: 14px; font-weight: 700; color: var(--text); cursor: pointer; border-radius: 10px;
}
.tm-acc-h i { font-size: 12px; color: var(--text-muted); transition: transform .2s; }
.tm-acc.open .tm-acc-h i { transform: rotate(180deg); }
.tm-acc-b { display: none; flex-direction: column; gap: 2px; padding: 0 0 6px; }
.tm-acc.open .tm-acc-b { display: flex; }
.tm-opt {
    display: flex; align-items: center; gap: 12px; width: 100%; border: none; background: none; padding: 7px 6px;
    border-radius: 12px; cursor: pointer; text-align: left; color: var(--text); font-size: 13.5px; font-weight: 600;
}
.tm-opt:hover { background: var(--surface-2); }
.tm-opt.is-static { cursor: default; }
.tm-opt.is-static:hover { background: none; }
.tm-opt-ico {
    width: 34px; height: 34px; border-radius: 50%; background: var(--surface-2); display: flex; align-items: center;
    justify-content: center; font-size: 13px; color: var(--text); flex-shrink: 0; transition: background .15s;
}
.tm-opt:hover .tm-opt-ico { background: var(--surface); }
.tm-opt-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.3; }
.tm-opt-txt small { font-size: 11.5px; color: var(--text-muted); font-weight: 400; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-opt-end { color: var(--text-light); font-size: 12px; display: inline-flex; align-items: center; gap: 8px; font-weight: 700; flex-shrink: 0; }
.tm-switch { width: 38px; height: 22px; border-radius: 999px; background: var(--border); position: relative; transition: background .2s; flex-shrink: 0; }
.tm-switch::after {
    content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%;
    background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.25); transition: transform .2s;
}
.tm-switch.on { background: var(--chat-accent); }
.tm-switch.on::after { transform: translateX(16px); }
.tm-swatches { display: flex; gap: 8px; flex-wrap: wrap; padding: 2px 6px 8px 52px; }
.tm-swatch { width: 26px; height: 26px; border-radius: 50%; border: none; cursor: pointer; padding: 0; position: relative; transition: transform .12s; }
.tm-swatch:hover { transform: scale(1.1); }
.tm-swatch.active { box-shadow: 0 0 0 2px var(--surface), 0 0 0 4px currentColor; }
.tm-swatch.active::after {
    content: '\f00c'; font-family: 'Font Awesome 6 Free'; font-weight: 900; color: #fff; font-size: 11px;
    position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
}
.tm-nick-edit { display: flex; gap: 8px; align-items: center; padding: 6px; }
.tm-nick-edit input {
    flex: 1; min-width: 0; height: 36px; border-radius: 10px; border: 1.5px solid var(--chat-accent);
    background: var(--surface); color: var(--text); padding: 0 10px; font: inherit; font-size: 13.5px; outline: none;
}

.tm-mprev { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px; border-radius: 14px; overflow: hidden; margin-bottom: 6px; }
.tm-mprev button, .tm-mgrid button { position: relative; aspect-ratio: 1; border: none; padding: 0; cursor: pointer; background: var(--surface-2); overflow: hidden; }
.tm-mprev img, .tm-mgrid img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .25s; }
.tm-mprev button:hover img, .tm-mgrid button:hover img { transform: scale(1.06); }
.tm-mprev .more {
    position: absolute; inset: 0; background: rgba(0,0,0,.52); color: #fff; font-weight: 800; font-size: 17px;
    display: flex; align-items: center; justify-content: center;
}
.tm-gif-badge {
    position: absolute; left: 5px; bottom: 5px; font-size: 9px; font-weight: 800; letter-spacing: .04em;
    background: rgba(0,0,0,.6); color: #fff; padding: 1px 5px; border-radius: 5px;
}

.tm-mv-head { display: flex; align-items: center; gap: 6px; padding: 12px 12px 10px; flex-shrink: 0; }
.tm-mv-head b { font-size: 15px; font-weight: 800; color: var(--text); }
.tm-seg { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px; margin: 0 14px 6px; padding: 4px; background: var(--surface-2); border-radius: 12px; flex-shrink: 0; }
.tm-seg button {
    border: none; background: none; padding: 7px 0; border-radius: 9px; font-size: 12.5px; font-weight: 700; color: var(--text-muted);
    cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 5px; transition: background .15s, color .15s;
}
.tm-seg button.active { background: var(--surface); color: var(--text); box-shadow: var(--shadow-sm); }
.tm-seg button small { font-size: 11px; font-weight: 700; color: var(--text-light); }
.tm-mv-body { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; padding: 0 14px 18px; }
.tm-month { font-size: 10.5px; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; color: var(--text-light); margin: 14px 2px 8px; }
.tm-mgrid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px; }
.tm-mgrid button { border-radius: 8px; }
.tm-flist { display: flex; flex-direction: column; gap: 2px; }
.tm-frow { display: flex; align-items: center; gap: 11px; padding: 7px 6px; border-radius: 12px; transition: background .15s; }
.tm-frow:hover { background: var(--surface-2); }
.tm-frow .tm-file-ico { width: 38px; height: 44px; }
.tm-frow-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.35; text-decoration: none !important; }
.tm-frow-txt b { font-size: 13px; color: var(--text); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-frow-txt small { font-size: 11.5px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tm-frow-act {
    width: 30px; height: 30px; border-radius: 50%; border: none; background: none; color: var(--text-muted); cursor: pointer;
    display: flex; align-items: center; justify-content: center; font-size: 12px; flex-shrink: 0; text-decoration: none !important;
}
.tm-frow-act:hover { background: var(--surface); color: var(--chat-accent); }
.tm-link-ico {
    width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0; display: flex; align-items: center; justify-content: center;
    background: color-mix(in srgb, var(--chat-accent) 12%, var(--surface-2)); color: var(--chat-accent);
    font-weight: 800; font-size: 15px; text-transform: uppercase;
}
.tm-mv-empty { display: flex; flex-direction: column; align-items: center; text-align: center; padding: 48px 16px; color: var(--text-muted); font-size: 12.5px; line-height: 1.55; }
.tm-mv-empty .ico {
    width: 56px; height: 56px; border-radius: 18px; background: var(--surface-2); color: var(--text-light);
    display: flex; align-items: center; justify-content: center; font-size: 22px; margin-bottom: 12px;
}
.tm-mv-empty b { color: var(--text); font-size: 14px; margin-bottom: 4px; }

/* ════════════════════════════════════════════════════════════
   Floating menu, reaction picker, toast, lightbox
════════════════════════════════════════════════════════════ */
.tm-menu {
    position: fixed; z-index: 2600; min-width: 220px; padding: 6px; background: var(--surface);
    border: 1px solid var(--border); border-radius: 14px; box-shadow: var(--jc-shadow-float); animation: tm-pop .14s ease both;
}
.tm-menu[hidden], .tm-reactpop[hidden], .tm-toast[hidden], .tm-lightbox[hidden] { display: none; }
.tm-menu button {
    display: flex; align-items: center; gap: 11px; width: 100%; border: none; background: none; padding: 9px 10px;
    border-radius: 9px; cursor: pointer; color: var(--text); font-size: 13.5px; font-weight: 500; text-align: left;
}
.tm-menu button:hover, .tm-menu button:focus-visible { background: var(--surface-2); outline: none; }
.tm-menu button i { width: 16px; text-align: center; color: var(--text-muted); font-size: 13px; }
.tm-menu hr { border: 0; border-top: 1px solid var(--border); margin: 5px 4px; opacity: 1; }
.tm-reactpop {
    position: fixed; z-index: 2600; display: flex; gap: 2px; padding: 5px 6px; background: var(--surface);
    border: 1px solid var(--border); border-radius: 999px; box-shadow: var(--jc-shadow-float);
    animation: tm-pop .16s cubic-bezier(.34, 1.56, .64, 1) both;
}
.tm-reactpop button {
    border: none; background: none; font-size: 22px; width: 38px; height: 38px; cursor: pointer; border-radius: 50%;
    line-height: 1; transition: transform .12s, background .12s;
}
.tm-reactpop button:hover { background: var(--surface-2); transform: scale(1.22) translateY(-2px); }
.tm-reactpop button.mine { background: color-mix(in srgb, var(--chat-accent) 16%, transparent); }
.tm-toast {
    position: fixed; left: 50%; bottom: 28px; transform: translateX(-50%); z-index: 2700; max-width: calc(100vw - 32px);
    background: #1f2328; color: #fff; font-size: 13px; font-weight: 600; padding: 10px 16px; border-radius: 999px;
    box-shadow: 0 12px 32px rgba(0,0,0,.3); display: inline-flex; align-items: center; gap: 9px; animation: tm-toast .2s ease both;
}
.tm-toast > i { color: #4ade80; }
.tm-toast.err > i { color: #ff8a95; }
.tm-toast button { border: none; background: none; color: #ff8a95; font-weight: 800; cursor: pointer; padding: 0 0 0 6px; font-size: 13px; }

.tm-lightbox {
    position: fixed; inset: 0; z-index: 3000; display: grid; grid-template-rows: auto minmax(0, 1fr) auto;
    background: rgba(8, 8, 12, .93); backdrop-filter: blur(6px); color: #fff; animation: tm-fade .18s ease both;
}
.tm-lb-top { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 18px; }
.tm-lb-who { display: flex; align-items: center; gap: 10px; min-width: 0; }
.tm-lb-who .tm-av { background: rgba(255,255,255,.16); }
.tm-lb-who b { display: block; font-size: 14px; }
.tm-lb-who small { display: block; font-size: 12px; opacity: .7; }
.tm-lb-actions { display: flex; gap: 6px; }
.tm-lb-actions a, .tm-lb-actions button {
    width: 40px; height: 40px; border-radius: 50%; border: none; background: rgba(255,255,255,.12); color: #fff;
    display: flex; align-items: center; justify-content: center; font-size: 15px; cursor: pointer; text-decoration: none;
    transition: background .15s;
}
.tm-lb-actions a:hover, .tm-lb-actions button:hover { background: rgba(255,255,255,.26); }
.tm-lb-stage { display: flex; align-items: center; justify-content: center; min-height: 0; padding: 0 84px; }
.tm-lb-stage img { max-width: 100%; max-height: 100%; object-fit: contain; border-radius: 10px; box-shadow: 0 20px 60px rgba(0,0,0,.5); animation: tm-zoom .2s ease both; }
.tm-lb-nav {
    position: absolute; top: 50%; transform: translateY(-50%); z-index: 2; width: 50px; height: 50px; border-radius: 50%;
    border: none; background: rgba(255,255,255,.12); color: #fff; font-size: 17px; cursor: pointer; transition: background .15s;
}
.tm-lb-nav:hover { background: rgba(255,255,255,.26); }
.tm-lb-nav:disabled { opacity: 0; pointer-events: none; }
.tm-lb-prev { left: 18px; }
.tm-lb-next { right: 18px; }
.tm-lb-foot { display: flex; flex-direction: column; align-items: center; gap: 8px; padding: 10px 18px 16px; min-width: 0; }
.tm-lb-count { font-size: 12px; opacity: .7; font-variant-numeric: tabular-nums; }
.tm-lb-strip { position: relative; display: flex; gap: 6px; max-width: 100%; overflow-x: auto; padding: 2px; scrollbar-width: none; }
.tm-lb-strip::-webkit-scrollbar { display: none; }
.tm-lb-strip button {
    width: 52px; height: 52px; flex-shrink: 0; border-radius: 8px; overflow: hidden; border: 2px solid transparent; padding: 0;
    background: rgba(255,255,255,.08); cursor: pointer; opacity: .5; transition: opacity .15s, border-color .15s;
}
.tm-lb-strip button:hover { opacity: .85; }
.tm-lb-strip button.active { border-color: #fff; opacity: 1; }
.tm-lb-strip img { width: 100%; height: 100%; object-fit: cover; display: block; }

/* Floating chat bubble is redundant (and covers Send) while this page is open */
body:has(#tmRoot) .jct-wrap { display: none !important; }

@keyframes tm-pop   { from { opacity: 0; transform: scale(.94) translateY(4px); } to { opacity: 1; transform: none; } }
@keyframes tm-toast { from { opacity: 0; transform: translate(-50%, 8px); } to { opacity: 1; transform: translate(-50%, 0); } }
@keyframes tm-fade  { from { opacity: 0; } to { opacity: 1; } }
@keyframes tm-zoom  { from { opacity: 0; transform: scale(.96); } to { opacity: 1; transform: none; } }
@keyframes tm-down  { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }
@keyframes tm-slide { from { opacity: 0; transform: translateX(14px); } to { opacity: 1; transform: none; } }
@keyframes tm-dot   { 0%, 80%, 100% { opacity: .3; transform: scale(.8); } 40% { opacity: 1; transform: scale(1); } }
@keyframes tm-flash { 0%, 35% { box-shadow: 0 0 0 4px color-mix(in srgb, var(--chat-accent) 45%, transparent); } 100% { box-shadow: 0 0 0 0 transparent; } }
@keyframes tm-shimmer { to { background-position: -200% 0; } }

/* ── Medium card: chat info becomes a slide-over ── */
@container tmshell (max-width: 1180px) {
    .tm, .tm.info-open { grid-template-columns: 310px minmax(0, 1fr); }
    .tm-info {
        position: absolute; top: 0; right: 0; bottom: 0; width: min(var(--tm-info-w), 100%); z-index: 30;
        transform: translateX(100%); visibility: hidden; border-left: 1px solid var(--border);
        box-shadow: -16px 0 40px rgba(0,0,0,.16); transition: transform .26s cubic-bezier(.2, .8, .2, 1), visibility .26s;
    }
    .tm.info-open .tm-info { transform: none; visibility: visible; }
    .tm-scrim { display: block; position: absolute; inset: 0; z-index: 25; background: rgba(0,0,0,.28); opacity: 0; pointer-events: none; transition: opacity .2s; }
    .tm.info-open .tm-scrim { opacity: 1; pointer-events: auto; }
    .tm-info-x { display: flex; }
}
/* ── Narrow card: one pane at a time ── */
@container tmshell (max-width: 760px) {
    .tm, .tm.info-open { grid-template-columns: minmax(0, 1fr); }
    .tm-inbox { border-right: none; }
    .tm-chat { display: none; }
    .tm.thread-open .tm-inbox { display: none; }
    .tm.thread-open .tm-chat { display: flex; }
    .tm-back { display: inline-flex; }
    .tm-info { width: 100%; }
    .tm-info-in { width: 100%; }
    .tm-line { max-width: 88%; }
    .tm-scroll { padding: 8px 12px 12px; }
    .tm-bottom { padding: 6px 8px 10px; }
    .tm-head { padding: 8px 8px 8px 4px; min-height: 60px; }
    .tm-person-sub > span:first-child:not(:only-child), .tm-person-sub > .sep { display: none; }
    .tm-quick, .tm-attach { left: 8px; }
    .tm-picker { right: 8px; }
}
@media (hover: none) {
    .tm-acts { display: none; }
    .tm-row.sel .tm-acts { display: flex; }
}
@media (max-width: 576px) {
    .tm { border-radius: 18px; }
    .tm-lb-stage { padding: 0 12px; }
    .tm-lb-nav { display: none; }
}
@media (prefers-reduced-motion: reduce) {
    .tm-root *, .tm-root *::before, .tm-root *::after { animation: none !important; transition: none !important; }
}
</style>

<script>
(function() {
// This fragment is re-fetched and re-executed on every SPA visit — tear
// down whatever a previous visit left running (poll timers, document and
// window listeners) before wiring up the fresh DOM.
if (window._tmCleanup) { try { window._tmCleanup(); } catch (e) {} window._tmCleanup = null; }
['_msgPollThreadTimer', '_msgPollListTimer'].forEach(function(k) { if (window[k]) { clearTimeout(window[k]); window[k] = null; } });

var root = document.getElementById('tmRoot');
if (!root) return;
var wrap  = document.getElementById('tmWrap');
var shell = root.querySelector('.tm-shell');

var MY_UID        = <?= $user_id ?>;
var GIPHY_ENABLED = <?= GIPHY_API_KEY !== '' ? 'true' : 'false' ?>;
var DEEP_MEMBER   = <?= $deep_member_id ?>;
var AJAX          = { 'X-Requested-With': 'XMLHttpRequest' };
var QUICK_REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];
var GROUP_GAP_MS  = 5 * 60 * 1000;
var IMG_MAX       = 5 * 1024 * 1024;
var DOC_MAX       = 10 * 1024 * 1024;
var IMG_EXTS      = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
var DOC_EXTS      = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv'];
var URL_RE        = /\b(?:https?:\/\/|www\.)[^\s<>"']+/gi;   // same pattern as chat_extract_links()
var URL_TEST      = /(?:https?:\/\/|www\.)\S/i;
var OVERLAY_W     = 1180;   // keep in sync with the @container breakpoints
var NARROW_W      = 760;
var COLOR_MAP = {
    red:    { base: '#dc3545', dark: '#c82333' },
    blue:   { base: '#2563eb', dark: '#1d4ed8' },
    purple: { base: '#7c3aed', dark: '#6d28d9' },
    green:  { base: '#16a34a', dark: '#15803d' },
    orange: { base: '#ea580c', dark: '#c2410c' },
    pink:   { base: '#db2777', dark: '#be185d' },
    teal:   { base: '#0d9488', dark: '#0f766e' }
};
var STARTERS = [
    '👋 Welcome aboard, {name}! Message me here anytime.',
    '📅 Let\'s plan your next session — which days work for you?',
    '💪 How did your last workout feel?',
    '🥗 Quick check-in: how\'s your nutrition this week?'
];
var QR_DEFAULTS = [
    'Hi {name}! 👋 How are you feeling after our last session?',
    'Great work today, {name}! 💪 Remember to hydrate and stretch tonight.',
    'Quick reminder about our session tomorrow — see you there! 📅',
    'Can you send me a progress photo this week? 📸 It helps me fine-tune your plan.',
    'Please log your workouts in the app so I can track your progress. 📈',
    'Rest day today, {name} — light walking and mobility only. 🧘',
    'I\'ve updated your routine — check My Workout and tell me how it feels!'
];
var QR_KEY = 'jc_trainer_quick_replies_' + MY_UID;

var EMOJI_ONLY_RE = null;
try { EMOJI_ONLY_RE = new RegExp('^(?:\\p{Extended_Pictographic}|\\p{Emoji_Modifier}|\\p{Regional_Indicator}|\\u200d|\\ufe0f|\\s)+$', 'u'); } catch (e) {}

var S = {
    convs: <?= json_encode($conversations ?: []) ?>,
    filter: 'all', q: '',
    activeId: 0, cid: 0, profile: null, memberName: '', firstName: '', photoUrl: null, color: 'red',
    msgs: [], firstId: 0, lastId: 0, hasMore: false, olderPromise: null,
    seenUpto: 0, seenAt: null,
    replyTo: null, staged: null, sending: 0, pendingSeq: 0, reactBusyUntil: 0,
    media: null, mediaLoading: false, mediaReload: false, mediaTab: 'media',
    find: { open: false, q: '', ids: [], idx: -1 },
    stick: true, unseenBelow: 0, locked: false,
    infoPref: readPref('jc_tm_info_open', '1') === '1', infoOverlay: false,
    acc: readJSON('jc_tm_info_acc', { customize: false, media: true, privacy: false }),
    lb: { items: [], idx: 0 }
};
var T = { list: null, thread: null, toast: null, find: null, err: null };
var drafts = {};
var objectUrls = [];

function $(id) { return document.getElementById(id); }
function noop() {}
function esc(s) {
    return (s == null ? '' : String(s)).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}
function alive() { return document.body.contains(root); }
function readPref(k, d) { try { var v = localStorage.getItem(k); return v == null ? d : v; } catch (e) { return d; } }
function writePref(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
function readJSON(k, d) { try { var v = JSON.parse(localStorage.getItem(k)); return v && typeof v === 'object' ? v : d; } catch (e) { return d; } }
function initials(name) {
    return String(name || '?').trim().split(/\s+/).map(function(w) { return w.charAt(0); }).slice(0, 2).join('').toUpperCase() || '?';
}
function avatarInner(name, url) { return url ? '<img src="' + esc(url) + '" alt="">' : esc(initials(name)); }
function getJSON(qs) {
    return fetch('messages.php?action=' + qs, { headers: AJAX, cache: 'no-store' }).then(function(r) { return r.json(); });
}
// XHR rather than fetch so attachments can report upload progress.
function post(fields, onProgress) {
    return new Promise(function(resolve, reject) {
        var fd = new FormData();
        Object.keys(fields).forEach(function(k) { if (fields[k] != null) fd.append(k, fields[k]); });
        var x = new XMLHttpRequest();
        x.open('POST', 'messages.php');
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        if (onProgress && x.upload) x.upload.onprogress = function(e) { if (e.lengthComputable) onProgress(e.loaded / e.total); };
        x.onload = function() { try { resolve(JSON.parse(x.responseText)); } catch (e) { reject(new Error('bad-response')); } };
        x.onerror = function() { reject(new Error('network')); };
        x.send(fd);
    });
}
function userError(msg) { var e = new Error(msg); e.user = true; return e; }

// ── Time & formatting ───────────────────────────────────────────
function parseTs(s) { return new Date(String(s).replace(' ', 'T')); }
function dayKey(d) { return d.getFullYear() + '-' + d.getMonth() + '-' + d.getDate(); }
function timeStr(d) { return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); }
function dayDiff(d) {
    var today = new Date(); today.setHours(0, 0, 0, 0);
    var that = new Date(d.getTime()); that.setHours(0, 0, 0, 0);
    return Math.round((today - that) / 86400000);
}
function dayLabel(d) {
    var diff = dayDiff(d);
    if (diff === 0) return 'Today';
    if (diff === 1) return 'Yesterday';
    if (diff > 1 && diff < 7) return d.toLocaleDateString([], { weekday: 'long' });
    var opts = { weekday: 'short', month: 'short', day: 'numeric' };
    if (d.getFullYear() !== new Date().getFullYear()) opts.year = 'numeric';
    return d.toLocaleDateString([], opts);
}
function shortAgo(s) {
    var d = parseTs(s), diff = (Date.now() - d.getTime()) / 1000;
    if (diff < 60) return 'now';
    if (diff < 3600) return Math.floor(diff / 60) + 'm';
    if (diff < 86400) return Math.floor(diff / 3600) + 'h';
    if (diff < 7 * 86400) return d.toLocaleDateString([], { weekday: 'short' });
    return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
}
function fmtDate(ymd) { return parseTs(ymd + ' 00:00:00').toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }); }
function sessionLabel(ns) {
    var d = parseTs(ns.date + ' ' + (ns.time || '00:00') + ':00');
    var diff = -dayDiff(d);
    var day = diff === 0 ? 'Today' : diff === 1 ? 'Tomorrow' : d.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
    return day + ', ' + timeStr(d);
}
function nowSql() {
    var d = new Date(), p = function(n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
}
function fmtSize(b) {
    if (b == null || b === '') return '';
    b = +b;
    if (b < 1024) return b + ' B';
    if (b < 1048576) return (b / 1024).toFixed(b < 10240 ? 1 : 0) + ' KB';
    return (b / 1048576).toFixed(1) + ' MB';
}
function extOf(name) { var m = /\.([a-z0-9]+)(?:[?#].*)?$/i.exec(String(name || '')); return m ? m[1].toLowerCase() : ''; }
function fileIcoHtml(ext) {
    ext = String(ext || '').toLowerCase();
    var t = ext === 'pdf' ? ['ft-pdf', 'fa-file-pdf']
          : (ext === 'doc' || ext === 'docx') ? ['ft-doc', 'fa-file-word']
          : (ext === 'xls' || ext === 'xlsx' || ext === 'csv') ? ['ft-xls', 'fa-file-excel']
          : (ext === 'ppt' || ext === 'pptx') ? ['ft-ppt', 'fa-file-powerpoint']
          : ['ft-txt', 'fa-file-lines'];
    return '<span class="tm-file-ico ' + t[0] + '"><i class="fas ' + t[1] + '"></i><small>' + esc((ext || 'file').toUpperCase().slice(0, 4)) + '</small></span>';
}
function fillName(t) { return String(t).replace(/\{name\}/g, S.firstName || 'there'); }
function escapeRegExp(s) { return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

// ── Nicknames (client-side only; same key as trainer/chat_widget.php) ──
function nickKey(id) { return 'jc_nickname_member_' + id; }
function getNick(id) { try { return localStorage.getItem(nickKey(id)) || ''; } catch (e) { return ''; } }

function convById(id) {
    for (var i = 0; i < S.convs.length; i++) if (String(S.convs[i].member_id) === String(id)) return S.convs[i];
    return null;
}
function displayName(c) { return getNick(c.member_id) || c.member_name; }
function hasUnread(c) { return (+c.unread_count || 0) > 0 || +c.marked_unread === 1; }
function isMine(m) { return +m.sender_user_id === MY_UID; }
function findMsg(id) {
    for (var i = 0; i < S.msgs.length; i++) if (String(S.msgs[i].message_id) === String(id)) return S.msgs[i];
    return null;
}
function shellW() { return shell.clientWidth; }
function isOverlayMode() { return shellW() <= OVERLAY_W; }
function isNarrow() { return shellW() <= NARROW_W; }
function go(url, title) { if (typeof loadContent === 'function') loadContent(url, title); }
function goMember(which) {
    if (which === 'progress') go('member_progress.php?id=' + S.activeId, 'Member Progress');
    else if (which === 'routine') go('create_routine.php?member_id=' + S.activeId, 'Create Routine');
    else if (which === 'schedule') go('schedule_calendar.php', 'Schedule Calendar');
}
function pushBadge(total) { if (typeof window.jctUpdateBadge === 'function') window.jctUpdateBadge(total); }

// ── Size the card to the visible content area ───────────────────
function fit() {
    if (!alive()) { cleanup(); return; }
    var ca = $('content-area');
    if (!ca) return;
    var padB = parseFloat(getComputedStyle(ca).paddingBottom) || 0;
    var top  = wrap.getBoundingClientRect().top - ca.getBoundingClientRect().top + ca.scrollTop;
    wrap.style.height = Math.max(520, ca.clientHeight - top - padB) + 'px';
}

// ════════════════════════════════════════════════════════════
// Inbox
// ════════════════════════════════════════════════════════════
function listFilter(c) {
    var q = S.q.trim().toLowerCase();
    var archived = +c.is_archived === 1;
    if (q) {
        var hit = displayName(c).toLowerCase().indexOf(q) > -1 || String(c.member_name).toLowerCase().indexOf(q) > -1;
        if (!hit) return false;
        if (S.filter === 'all') return true;   // a search finds archived chats too
    }
    switch (S.filter) {
        case 'unread':   return !archived && hasUnread(c);
        case 'pinned':   return !archived && +c.is_pinned === 1;
        case 'archived': return archived;
        default:         return !archived;
    }
}
function sortConvs() {
    S.convs.sort(function(a, b) {
        var pa = +a.is_pinned, pb = +b.is_pinned;
        if (pa !== pb) return pb - pa;
        if (pa && pb && a.pinned_at !== b.pinned_at) return String(b.pinned_at || '').localeCompare(String(a.pinned_at || ''));
        var la = +a.last_id || 0, lb = +b.last_id || 0;
        if (la !== lb) return lb - la;
        return String(a.member_name).localeCompare(String(b.member_name));
    });
}
function previewHtml(c) {
    if (!+c.last_id) return '<span class="tm-faint">No messages yet — say hi 👋</span>';
    var who  = +c.last_sender === MY_UID ? 'You: ' : '';
    var body = String(c.last_body || '').trim(), icon = '';
    if (!body) {
        if (c.last_kind === 'gif')       { icon = '<i class="fas fa-film"></i>'; body = 'GIF'; }
        else if (c.last_kind === 'file') { icon = '<i class="fas fa-paperclip"></i>'; body = c.last_attachment_name || 'File'; }
        else                             { icon = '<i class="far fa-image"></i>'; body = 'Photo'; }
    }
    return esc(who) + icon + esc(body);
}
function rowHtml(c) {
    var unread = +c.unread_count || 0, marked = +c.marked_unread === 1;
    var active = String(c.member_id) === String(S.activeId);
    var status = c.membership_status && c.membership_status !== 'Active' ? '<span class="tm-tag">' + esc(c.membership_status) + '</span>' : '';
    var flags  = (+c.is_pinned ? '<i class="fas fa-thumbtack" title="Pinned"></i>' : '') +
                 (+c.is_muted ? '<i class="fas fa-bell-slash" title="Muted"></i>' : '') +
                 (+c.is_archived && S.filter !== 'archived' ? '<i class="fas fa-box-archive" title="Archived"></i>' : '');
    var end = '';
    if (unread) end = '<span class="tm-badge">' + (unread > 99 ? '99+' : unread) + '</span>';
    else if (marked) end = '<span class="tm-dot" title="Marked as unread"></span>';
    else if (+c.last_id && +c.last_sender === MY_UID) {
        end = +c.last_is_read
            ? '<span class="tm-av tm-av-xxs" title="Seen">' + avatarInner(c.member_name, c.photo_url) + '</span>'
            : '<i class="far fa-circle-check tm-sent-ico" title="Sent"></i>';
    }
    return '<div class="tm-item' + (unread || marked ? ' unread' : '') + (active ? ' active' : '') + '" role="listitem" tabindex="0" data-member-id="' + (+c.member_id) + '">' +
             '<span class="tm-av tm-av-lg">' + avatarInner(c.member_name, c.photo_url) + '</span>' +
             '<div class="tm-item-body">' +
               '<div class="tm-item-top">' +
                 '<span class="tm-item-name">' + esc(displayName(c)) + '</span>' + status +
                 (flags ? '<span class="tm-item-flags">' + flags + '</span>' : '') +
                 '<span class="tm-item-time">' + (c.last_at ? esc(shortAgo(c.last_at)) : '') + '</span>' +
               '</div>' +
               '<div class="tm-item-bottom"><span class="tm-item-preview">' + previewHtml(c) + '</span>' + end + '</div>' +
             '</div>' +
             '<button type="button" class="tm-item-more" data-more="' + (+c.member_id) + '" title="More options" aria-label="More options"><i class="fas fa-ellipsis"></i></button>' +
           '</div>';
}
function emptyList(icon, title, sub) {
    return '<div class="tm-list-empty"><span class="ico"><i class="fas ' + icon + '"></i></span><b>' + esc(title) + '</b><span>' + esc(sub) + '</span></div>';
}
function emptyForFilter() {
    if (S.q.trim()) return emptyList('fa-magnifying-glass', 'No matches', 'No member on your roster matches “' + S.q.trim() + '”.');
    if (S.filter === 'unread')   return emptyList('fa-check-double', 'You\'re all caught up', 'No unread chats right now.');
    if (S.filter === 'pinned')   return emptyList('fa-thumbtack', 'No pinned chats', 'Pin the members you talk to most to keep them on top.');
    if (S.filter === 'archived') return emptyList('fa-box-archive', 'No archived chats', 'Archived chats return to your inbox when the member messages you.');
    return emptyList('fa-inbox', 'Inbox is clear', 'Every chat is archived — check the Archived tab.');
}
function setCount(key, n) {
    var b = $('tmFilters').querySelector('[data-count="' + key + '"]');
    if (!b) return;
    b.textContent = n > 99 ? '99+' : n;
    b.hidden = !n;
}
function renderList() {
    sortConvs();
    var unreadChats = 0, archivedChats = 0, totalUnread = 0;
    S.convs.forEach(function(c) {
        if (+c.is_archived) archivedChats++;
        else if (hasUnread(c)) unreadChats++;
        totalUnread += +c.unread_count || 0;
    });
    setCount('unread', unreadChats);
    setCount('archived', archivedChats);
    $('tmInboxSub').textContent = S.convs.length
        ? S.convs.length + (S.convs.length === 1 ? ' member' : ' members') + (unreadChats ? ' · ' + unreadChats + ' unread' : '')
        : '';
    pushBadge(totalUnread);

    var listEl = $('tmList');
    if (!S.convs.length) {
        listEl.innerHTML = emptyList('fa-user-group', 'No members to chat with yet', 'Members with personal training assigned to you will show up here.');
        return;
    }
    var rows = S.convs.filter(listFilter);
    listEl.innerHTML = rows.length ? rows.map(rowHtml).join('') : emptyForFilter();
    if (!S.activeId) renderWelcome();
}
function renderWelcome() {
    var unread = 0, pinned = 0;
    S.convs.forEach(function(c) { if (!+c.is_archived && hasUnread(c)) unread++; if (+c.is_pinned) pinned++; });
    function stat(n, label) { return '<div class="tm-wstat"><b>' + n + '</b><span>' + esc(label) + '</span></div>'; }
    $('tmWelcomeStats').innerHTML = stat(S.convs.length, S.convs.length === 1 ? 'member' : 'members') + stat(unread, 'unread') + stat(pinned, 'pinned');
}

$('tmList').addEventListener('click', function(e) {
    var more = e.target.closest('.tm-item-more');
    if (more) { e.stopPropagation(); openConvMenu(+more.dataset.more, more); return; }
    var item = e.target.closest('.tm-item');
    if (item) openThread(+item.dataset.memberId);
});
$('tmList').addEventListener('keydown', function(e) {
    var item = e.target.closest('.tm-item');
    if (!item || e.target !== item) return;
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openThread(+item.dataset.memberId); }
    else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        var sib = e.key === 'ArrowDown' ? item.nextElementSibling : item.previousElementSibling;
        if (sib && sib.classList.contains('tm-item')) sib.focus();
    }
});
$('tmList').addEventListener('contextmenu', function(e) {
    var item = e.target.closest('.tm-item');
    if (!item) return;
    e.preventDefault();
    openConvMenu(+item.dataset.memberId, null, e.clientX, e.clientY);
});
$('tmFilters').addEventListener('click', function(e) {
    var b = e.target.closest('.tm-filter');
    if (!b) return;
    S.filter = b.dataset.filter;
    this.querySelectorAll('.tm-filter').forEach(function(x) {
        x.classList.toggle('active', x === b);
        x.setAttribute('aria-selected', x === b ? 'true' : 'false');
    });
    renderList();
});
var searchEl = $('tmSearch');
searchEl.addEventListener('input', function() { S.q = searchEl.value; $('tmSearchX').hidden = !searchEl.value; renderList(); });
searchEl.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && searchEl.value) { e.stopPropagation(); clearSearch(); }
    if (e.key === 'Enter') {
        var first = $('tmList').querySelector('.tm-item');
        if (first) openThread(+first.dataset.memberId);
    }
});
$('tmSearchX').addEventListener('click', function() { clearSearch(); searchEl.focus(); });
function clearSearch() { searchEl.value = ''; S.q = ''; $('tmSearchX').hidden = true; renderList(); }

// ── Floating menu (inbox ⋯ and message ⋯) ────────────────────────
var menuEl = $('tmMenu'), menuCb = null, menuAnchor = null;
var reactPop = $('tmReactPop'), reactFor = null;
function showMenu(items, anchor, x, y, cb) {
    hideFloating();
    menuCb = cb;
    menuEl.innerHTML = items.map(function(it) {
        if (it === '-') return '<hr>';
        return '<button type="button" role="menuitem" data-act="' + it.act + '"><i class="fas ' + it.icon + '"></i>' + esc(it.label) + '</button>';
    }).join('');
    menuEl.hidden = false;
    var w = menuEl.offsetWidth, h = menuEl.offsetHeight, vw = window.innerWidth, vh = window.innerHeight;
    var left, top;
    if (anchor) {
        menuAnchor = anchor;
        anchor.classList.add('open');
        var acts = anchor.closest('.tm-acts');
        if (acts) acts.classList.add('open');
        var r = anchor.getBoundingClientRect();
        left = anchor.closest('.tm-row.theirs') ? r.left : r.right - w;
        top  = r.bottom + 6;
        if (top + h > vh - 8) top = r.top - h - 6;
    } else {
        left = x; top = y;
        if (top + h > vh - 8) top = y - h;
    }
    menuEl.style.left = Math.max(8, Math.min(left, vw - w - 8)) + 'px';
    menuEl.style.top  = Math.max(8, top) + 'px';
    var first = menuEl.querySelector('button');
    if (first) first.focus({ preventScroll: true });
}
menuEl.addEventListener('click', function(e) {
    var b = e.target.closest('button[data-act]');
    if (!b) return;
    var cb = menuCb;
    hideFloating();
    if (cb) cb(b.dataset.act);
});
menuEl.addEventListener('keydown', function(e) {
    var btns = Array.prototype.slice.call(menuEl.querySelectorAll('button'));
    var i = btns.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); btns[(i + 1) % btns.length].focus(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); btns[(i - 1 + btns.length) % btns.length].focus(); }
    else if (e.key === 'Tab') { hideFloating(); }
});
function hideFloating() {
    menuEl.hidden = true; menuCb = null;
    if (menuAnchor) { menuAnchor.classList.remove('open'); menuAnchor = null; }
    reactPop.hidden = true; reactFor = null;
    root.querySelectorAll('.tm-acts.open').forEach(function(x) { x.classList.remove('open'); });
}

function openConvMenu(memberId, anchor, x, y) {
    var c = convById(memberId);
    if (!c) return;
    var items = [{ act: 'pin', icon: 'fa-thumbtack', label: +c.is_pinned ? 'Unpin chat' : 'Pin chat' }];
    if (hasUnread(c)) items.push({ act: 'read', icon: 'fa-envelope-open', label: 'Mark as read' });
    else if (+c.last_id) items.push({ act: 'unread', icon: 'fa-envelope', label: 'Mark as unread' });
    items.push({ act: 'mute', icon: +c.is_muted ? 'fa-bell' : 'fa-bell-slash', label: +c.is_muted ? 'Unmute notifications' : 'Mute notifications' });
    items.push({ act: 'archive', icon: 'fa-box-archive', label: +c.is_archived ? 'Unarchive chat' : 'Archive chat' });
    items.push('-');
    items.push({ act: 'progress', icon: 'fa-chart-line', label: 'View progress' });
    items.push({ act: 'routine', icon: 'fa-dumbbell', label: 'Build routine' });
    showMenu(items, anchor, x, y, function(act) { convAction(memberId, act); });
}
function convAction(memberId, act) {
    var c = convById(memberId);
    if (act === 'progress') { go('member_progress.php?id=' + memberId, 'Member Progress'); return; }
    if (act === 'routine')  { go('create_routine.php?member_id=' + memberId, 'Create Routine'); return; }
    if (!c) return;
    if (act === 'pin')     setFlag(c, 'pin', !+c.is_pinned);
    if (act === 'mute')    setFlag(c, 'mute', !+c.is_muted);
    if (act === 'archive') setFlag(c, 'archive', !+c.is_archived);
    if (act === 'unread')  setFlag(c, 'unread', true);
    if (act === 'read')    setFlag(c, 'unread', false);
}
// Optimistic: the inbox updates instantly and rolls back if the save fails.
function setFlag(c, flag, on, silent) {
    var keys = ['is_pinned', 'pinned_at', 'is_muted', 'is_archived', 'marked_unread', 'unread_count'];
    var prev = {};
    keys.forEach(function(k) { prev[k] = c[k]; });
    if (flag === 'pin')     { c.is_pinned = on ? 1 : 0; c.pinned_at = on ? nowSql() : null; }
    if (flag === 'mute')    c.is_muted = on ? 1 : 0;
    if (flag === 'archive') c.is_archived = on ? 1 : 0;
    if (flag === 'unread')  { c.marked_unread = on ? 1 : 0; if (!on) c.unread_count = 0; }
    var isActive = String(c.member_id) === String(S.activeId);
    // Like Messenger: marking the open chat unread steps out of it (otherwise
    // the open thread would read it again on the next poll).
    if (flag === 'unread' && on && isActive) { closeThread(true); isActive = false; }
    renderList();
    if (isActive) { renderHeader(); renderInfo(); }
    if (!silent) {
        var msg = {
            pin:     on ? 'Chat pinned to the top' : 'Chat unpinned',
            mute:    on ? 'Notifications muted for this chat' : 'Notifications turned on',
            archive: on ? 'Chat archived' : 'Chat moved back to your inbox',
            unread:  on ? 'Marked as unread' : 'Marked as read'
        }[flag];
        toast(msg, (flag === 'archive' || flag === 'pin') ? function() { setFlag(c, flag, !on, true); } : null);
    }
    return post({ action: 'set_flag', member_id: c.member_id, flag: flag, value: on ? 1 : 0 }).then(function(d) {
        if (!d.success) throw userError(d.message || 'Failed');
    }).catch(function() {
        keys.forEach(function(k) { c[k] = prev[k]; });
        renderList();
        if (String(c.member_id) === String(S.activeId)) { renderHeader(); renderInfo(); }
        toast('Couldn\'t update that chat — please try again.', null, true);
    });
}

function toast(msg, undo, isError) {
    var el = $('tmToast');
    el.className = 'tm-toast' + (isError ? ' err' : '');
    el.innerHTML = '<i class="fas ' + (isError ? 'fa-circle-exclamation' : 'fa-circle-check') + '"></i><span>' + esc(msg) + '</span>' + (undo ? '<button type="button">Undo</button>' : '');
    el.hidden = false;
    if (undo) el.querySelector('button').onclick = function() { el.hidden = true; undo(); };
    clearTimeout(T.toast);
    T.toast = setTimeout(function() { el.hidden = true; }, undo ? 5000 : 2600);
}

// ════════════════════════════════════════════════════════════
// Thread
// ════════════════════════════════════════════════════════════
var scrollEl = $('tmScroll'), input = $('tmInput'), sendBtn = $('tmSend'), jumpEl = $('tmJump');

function resetThreadState() {
    S.cid = 0; S.profile = null; S.msgs = []; S.firstId = 0; S.lastId = 0; S.hasMore = false; S.olderPromise = null;
    S.seenUpto = 0; S.seenAt = null; S.media = null; S.mediaLoading = false; S.mediaReload = false;
    S.unseenBelow = 0; S.stick = true; S.locked = false; S.infoOverlay = false;
    S.replyTo = null; renderReply();
    clearStaged(); hideError(); closeFind(true); showMediaView(false);
    jumpEl.hidden = true;
}

function openThread(memberId, opts) {
    opts = opts || {};
    var c = convById(memberId);
    if (!c && !opts.force) return;
    hideFloating(); closePops();
    clearTimeout(T.thread);
    if (String(memberId) !== String(S.activeId) || opts.reload) {
        if (S.activeId) drafts[S.activeId] = input.value;
        S.activeId = memberId;
        resetThreadState();
        input.value = drafts[memberId] || '';
        autoGrow();
    }
    S.memberName = c ? c.member_name : (S.memberName || '');
    S.firstName  = c ? c.first_name : (S.firstName || '');
    S.photoUrl   = c ? c.photo_url : null;
    if (c) { c.unread_count = 0; c.marked_unread = 0; }

    wrap.classList.add('thread-open', 'has-active');
    wrap.classList.remove('locked');
    $('tmWelcome').hidden = true;
    $('tmThread').hidden = false;
    applyColor(null);
    applyInfoState();
    renderHeader(); renderInfo(); renderList(); updateSend();
    scrollEl.innerHTML = '<div class="tm-loading"><span></span><span></span><span></span></div>';

    var mid = memberId;
    getJSON('get_messages&member_id=' + mid).then(function(d) {
        if (String(mid) !== String(S.activeId)) return;
        if (!d.success) { scrollEl.innerHTML = stateHtml('fa-user-slash', d.message || 'Could not load this conversation.', false); return; }
        S.cid        = +d.conversation_id;
        S.profile    = d.profile || null;
        S.memberName = d.member_name || S.memberName;
        S.firstName  = d.member_first_name || S.firstName;
        S.photoUrl   = d.member_photo_url || null;
        S.msgs       = d.messages || [];
        S.hasMore    = !!d.has_more;
        S.firstId    = S.msgs.length ? +S.msgs[0].message_id : 0;
        S.lastId     = S.msgs.length ? +S.msgs[S.msgs.length - 1].message_id : 0;
        S.seenUpto   = +d.seen_upto || 0;
        S.seenAt     = d.seen_at || null;
        S.locked     = !!(S.profile && S.profile.status === 'Expired');
        var cc = convById(mid);
        if (cc) cc.is_muted = +d.is_muted;
        applyColor(d.color);
        wrap.classList.toggle('locked', S.locked);
        $('tmLocked').hidden = !S.locked;
        renderHeader(); renderInfo(); updateSend();
        renderThread(true);
        loadMedia();
        if (!isNarrow() && !S.locked) input.focus({ preventScroll: true });
        schedulePoll();
    }).catch(function() {
        if (String(mid) !== String(S.activeId)) return;
        scrollEl.innerHTML = stateHtml('fa-plug-circle-exclamation', 'Could not load this conversation.', true);
    });
}
function closeThread(deselect) {
    wrap.classList.remove('thread-open');
    if (!deselect) return;
    if (S.activeId) drafts[S.activeId] = input.value;
    clearTimeout(T.thread);
    S.activeId = 0;
    resetThreadState();
    wrap.classList.remove('has-active', 'info-open', 'locked');
    $('tmThread').hidden = true;
    $('tmWelcome').hidden = false;
    applyColor(null);
    renderList();
}
function stateHtml(icon, msg, retry) {
    return '<div class="tm-state"><i class="fas ' + icon + '"></i><b>' + esc(msg) + '</b>' +
           (retry ? '<span>Check your connection and try again.</span><button type="button" class="tm-pill-btn" data-retry="1"><i class="fas fa-rotate-right"></i> Try again</button>' : '') +
           '</div>';
}

function renderHeader() {
    if (!S.activeId) return;
    var c = convById(S.activeId);
    $('tmHeadAv').innerHTML = avatarInner(S.memberName, S.photoUrl);
    $('tmHeadName').textContent = getNick(S.activeId) || S.memberName || '—';
    $('tmHeadMuted').hidden = !(c && +c.is_muted);
    var p = S.profile, bits = [];
    var plan = (p && p.plan) || (c && c.plan_name);
    if (plan) bits.push('<i class="fas fa-crown"></i>' + esc(plan));
    if (p && p.next_session) bits.push('Next session ' + esc(sessionLabel(p.next_session)));
    else if (p && p.status && p.status !== 'Active') bits.push(esc(p.status) + ' membership');
    $('tmHeadSub').innerHTML = bits.map(function(b) { return '<span>' + b + '</span>'; }).join('<span class="sep"></span>');
}

// ── Message rendering ───────────────────────────────────────────
function joins(a, b) {
    if (!a || !b || isMine(a) !== isMine(b) || b.reply_to) return false;
    var da = parseTs(a.created_at), db = parseTs(b.created_at);
    return dayKey(da) === dayKey(db) && Math.abs(db - da) < GROUP_GAP_MS;
}
function hl(s, q) {
    if (!q) return esc(s);
    var lower = s.toLowerCase(), ql = q.toLowerCase(), out = '', i = 0, j;
    while ((j = lower.indexOf(ql, i)) !== -1) {
        out += esc(s.slice(i, j)) + '<mark>' + esc(s.slice(j, j + q.length)) + '</mark>';
        i = j + q.length;
    }
    return out + esc(s.slice(i));
}
// Message text → escaped HTML with clickable links (+ search highlights).
function richText(text, q) {
    text = String(text || '');
    var out = '', last = 0, m;
    URL_RE.lastIndex = 0;
    while ((m = URL_RE.exec(text))) {
        var url = m[0].replace(/[.,!?;:)\]}'"]+$/, '');
        if (url.length < 5) continue;
        var href = /^https?:\/\//i.test(url) ? url : 'https://' + url;
        out += hl(text.slice(last, m.index), q) +
               '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer nofollow">' + hl(url, q) + '</a>';
        last = m.index + url.length;
    }
    return out + hl(text.slice(last), q);
}
function isEmojiOnly(s) {
    s = String(s || '').trim();
    return !!EMOJI_ONLY_RE && s.length > 0 && s.length <= 16 && EMOJI_ONLY_RE.test(s);
}
function previewOf(m) {
    var b = String(m.body || '').trim();
    if (b) return b.length > 120 ? b.slice(0, 120) + '…' : b;
    if (m.attachment_kind === 'gif') return 'GIF';
    if (m.attachment_kind === 'file') return '📎 ' + (m.attachment_name || 'File');
    if (m.attachment_url) return '📷 Photo';
    return 'Message';
}
function fileCardHtml(m) {
    var ext  = m.attachment_ext || extOf(m.attachment_name || m.attachment_url);
    var meta = [fmtSize(m.attachment_size), String(ext || 'file').toUpperCase()].filter(Boolean).join(' · ');
    var body = fileIcoHtml(ext) +
        '<span class="tm-file-txt"><b>' + esc(m.attachment_name || 'File') + '</b><small>' + esc(meta) + '</small>' +
        (m.pending ? '<span class="tm-progress"><i style="width:' + Math.round((m.progress || 0) * 100) + '%"></i></span>' : '') +
        '</span>';
    if (m.pending) return '<div class="tm-file tm-b">' + body + '</div>';
    return '<a class="tm-file tm-b" href="' + esc(m.attachment_url) + '" download="' + esc(m.attachment_name || '') + '" title="Download ' + esc(m.attachment_name || 'file') + '">' +
             body + '<span class="tm-file-dl"><i class="fas fa-arrow-down"></i></span></a>';
}
function replyCtxHtml(m) {
    var r = m.reply_to, first = getNick(S.activeId) || S.firstName || 'Member';
    var quotedMine = +r.sender_user_id === MY_UID;
    var label = isMine(m)
        ? (quotedMine ? 'You replied to yourself' : 'You replied to ' + first)
        : (quotedMine ? first + ' replied to you' : first + ' replied to themself');
    return '<div class="tm-replyctx">' +
             '<span class="tm-replyctx-label"><i class="fas fa-reply"></i>' + esc(label) + '</span>' +
             '<button type="button" class="tm-quote" data-jump="' + (+r.message_id) + '" title="Show original message">' +
               (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="">' : '') + '<span>' + esc(r.text || 'Message') + '</span>' +
             '</button>' +
           '</div>';
}
function reactionsHtml(m) {
    if (!m.reactions || !m.reactions.length) return '';
    return '<div class="tm-reactions">' + m.reactions.map(function(r) {
        return '<button type="button" class="tm-reaction' + (r.reacted ? ' mine' : '') + '" data-emoji="' + esc(r.emoji) + '" title="' + (r.reacted ? 'Remove your reaction' : 'React with ' + esc(r.emoji)) + '">' +
                 esc(r.emoji) + (r.count > 1 ? '<small>' + r.count + '</small>' : '') + '</button>';
    }).join('') + '</div>';
}
function msgRowHtml(m, prev, next, q, hitId, seenId, lastMineId) {
    var mine = isMine(m), d = parseTs(m.created_at), id = m.message_id;
    var jp = joins(prev, m), jn = joins(m, next);
    var pos = jp ? (jn ? 'mid' : 'end') : (jn ? 'start' : 'solo');
    var kind = m.attachment_kind || (m.attachment_url ? 'image' : null);

    var blocks = '';
    if (kind === 'image' || kind === 'gif') {
        blocks += '<button type="button" class="tm-media tm-b" data-lb="' + esc(id) + '" aria-label="Open photo"><img class="tm-img" src="' + esc(m.attachment_url) + '" loading="lazy" alt=""></button>';
    } else if (kind === 'file') {
        blocks += fileCardHtml(m);
    }
    if (m.body) {
        var big = !m.attachment_url && isEmojiOnly(m.body);
        blocks += '<div class="tm-bubble tm-b' + (big ? ' emoji' : '') + '">' + richText(m.body, q) + '</div>';
    }

    var acts = m.pending ? '' :
        '<div class="tm-acts">' +
          '<button type="button" data-act="react" title="React"><i class="far fa-face-smile"></i></button>' +
          '<button type="button" data-act="reply" title="Reply"><i class="fas fa-reply"></i></button>' +
          '<button type="button" data-act="more" title="More"><i class="fas fa-ellipsis-vertical"></i></button>' +
        '</div>';
    var avSlot = mine ? '' : '<span class="tm-av-slot">' + (jn ? '' : '<span class="tm-av tm-av-sm">' + avatarInner(S.memberName, S.photoUrl) + '</span>') + '</span>';

    var meta = '';
    if (m.pending) meta = '<div class="tm-meta">' + (m.progress != null && m.progress < 1 ? 'Uploading ' + Math.round(m.progress * 100) + '%' : 'Sending…') + '</div>';
    else if (!jn) meta = '<div class="tm-meta">' + esc(timeStr(d)) + '</div>';

    var status = '';
    if (!m.pending && mine && +id === seenId) {
        status = '<div class="tm-seen" title="Seen' + (S.seenAt ? ' ' + esc(timeStr(parseTs(S.seenAt))) : '') + '"><span class="tm-av tm-av-xxs">' + avatarInner(S.memberName, S.photoUrl) + '</span></div>';
    } else if (!m.pending && mine && +id === lastMineId && +id > S.seenUpto) {
        status = '<div class="tm-status"><i class="far fa-circle-check"></i> Sent</div>';
    }

    return '<div class="tm-row ' + (mine ? 'mine' : 'theirs') + ' ' + pos + (m.pending ? ' pending' : '') + (hitId && +id === hitId ? ' find-hit' : '') + '" data-id="' + esc(id) + '">' +
             (m.reply_to ? replyCtxHtml(m) : '') +
             '<div class="tm-line">' + avSlot +
               '<div class="tm-stack" title="' + esc(d.toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })) + '">' + blocks + reactionsHtml(m) + '</div>' +
               acts +
             '</div>' +
             meta + status +
           '</div>';
}
function introHtml() {
    var p = S.profile || {};
    var sub = [p.plan ? p.plan + ' member' : 'Member',
               p.coach_since ? 'your client since ' + fmtDate(p.coach_since) : (p.start_date ? 'joined ' + fmtDate(p.start_date) : '')]
              .filter(Boolean).join(' · ');
    return '<div class="tm-intro">' +
             '<span class="tm-av tm-av-xl">' + avatarInner(S.memberName, S.photoUrl) + '</span>' +
             '<b>' + esc(getNick(S.activeId) || S.memberName) + '</b>' +
             '<span>' + esc(sub) + '</span>' +
             '<div class="tm-intro-btns">' +
               '<button type="button" class="tm-pill-btn" data-go="progress"><i class="fas fa-chart-line"></i> View progress</button>' +
               '<button type="button" class="tm-pill-btn" data-go="routine"><i class="fas fa-dumbbell"></i> Build routine</button>' +
             '</div>' +
           '</div>';
}
function emptyChatHtml() {
    var first = getNick(S.activeId) || S.firstName || 'your member';
    if (S.locked) {
        return '<div class="tm-empty"><span class="tm-av tm-av-xl">' + avatarInner(S.memberName, S.photoUrl) + '</span>' +
               '<h4>No messages with ' + esc(first) + '</h4><p>Their membership has expired, so this chat is read-only.</p></div>';
    }
    return '<div class="tm-empty">' +
             '<span class="tm-av tm-av-xl">' + avatarInner(S.memberName, S.photoUrl) + '</span>' +
             '<h4>Start the conversation with ' + esc(first) + '</h4>' +
             '<p>Say hi, share a plan or send a quick check-in. Photos, files and links you share are collected in Chat info.</p>' +
             '<div class="tm-chips">' + STARTERS.map(function(s) {
                 var t = fillName(s);
                 return '<button type="button" class="tm-chip" data-text="' + esc(t) + '">' + esc(t) + '</button>';
             }).join('') + '</div>' +
           '</div>';
}
function renderThread(forceBottom) {
    if (!S.activeId) return;
    if (!S.msgs.length) { scrollEl.innerHTML = emptyChatHtml(); updateJump(); return; }
    var html = S.hasMore
        ? '<div class="tm-older">' + (S.olderPromise
              ? '<div class="tm-loading sm"><span></span><span></span><span></span></div>'
              : '<button type="button" class="tm-pill-btn" data-older="1"><i class="fas fa-clock-rotate-left"></i> Load earlier messages</button>') + '</div>'
        : introHtml();
    var q = S.find.open && S.find.q.length >= 2 ? S.find.q : '';
    var hitId = S.find.idx >= 0 ? S.find.ids[S.find.idx] : 0;
    var seenId = 0, lastMineId = 0;
    S.msgs.forEach(function(m) {
        if (!isMine(m) || m.pending) return;
        lastMineId = +m.message_id;
        if (+m.message_id <= S.seenUpto) seenId = +m.message_id;
    });
    S.msgs.forEach(function(m, i) {
        var prev = S.msgs[i - 1], next = S.msgs[i + 1], d = parseTs(m.created_at);
        if (!prev || dayKey(parseTs(prev.created_at)) !== dayKey(d)) html += '<div class="tm-day">' + esc(dayLabel(d)) + '</div>';
        html += msgRowHtml(m, prev, next, q, hitId, seenId, lastMineId);
    });
    scrollEl.innerHTML = '<div class="tm-feed">' + html + '</div>';
    observeFeed();
    if (forceBottom || S.stick) { scrollToEnd(); S.stick = true; }
    updateJump();
}
function sortMsgs() {
    S.msgs.sort(function(a, b) {
        if (!!a.pending !== !!b.pending) return a.pending ? 1 : -1;
        if (a.pending) return 0;
        return +a.message_id - +b.message_id;
    });
}

// ── Scrolling, older pages, jumping to a message ────────────────
function nearBottom() { return scrollEl.scrollHeight - scrollEl.scrollTop - scrollEl.clientHeight < 120; }
// Our own scrollTop writes fire 'scroll' too — a frame later, by which time a
// photo may already have grown the feed. progTop marks those so only a real
// move by the reader changes whether the thread sticks to the bottom.
var progTop = null;
function scrollToEnd(smooth) {
    if (smooth) { scrollEl.scrollTo({ top: scrollEl.scrollHeight, behavior: 'smooth' }); return; }
    scrollEl.scrollTop = scrollEl.scrollHeight;
    progTop = scrollEl.scrollTop;
}
// Stay pinned to the newest message while photos, GIFs and fonts settle, and
// when the composer grows (reply bar, attachment preview, multi-line text).
var feedRO = window.ResizeObserver ? new ResizeObserver(function() { if (S.stick && alive()) scrollToEnd(); }) : null;
if (feedRO) feedRO.observe(scrollEl);
function observeFeed() {
    if (!feedRO) return;
    feedRO.disconnect();
    feedRO.observe(scrollEl);
    var feed = scrollEl.querySelector('.tm-feed');
    if (feed) feedRO.observe(feed);
}
function updateJump() {
    var show = !S.stick && S.msgs.length > 0;
    jumpEl.hidden = !show;
    jumpEl.classList.toggle('has-new', S.unseenBelow > 0);
    $('tmJumpTxt').textContent = S.unseenBelow ? S.unseenBelow + ' new message' + (S.unseenBelow > 1 ? 's' : '') : 'Jump to latest';
}
scrollEl.addEventListener('scroll', function() {
    if (progTop !== null && Math.abs(scrollEl.scrollTop - progTop) < 2) { progTop = null; return; }
    progTop = null;
    S.stick = nearBottom();
    if (S.stick) S.unseenBelow = 0;
    updateJump();
    if (!menuEl.hidden || !reactPop.hidden) hideFloating();
    if (scrollEl.scrollTop < 80 && S.hasMore && !S.olderPromise && S.msgs.length) loadOlder();
}, { passive: true });
// Stay pinned to the newest message while a photo/GIF finishes loading.
scrollEl.addEventListener('load', function(e) { if (e.target.tagName === 'IMG' && S.stick) scrollToEnd(); }, true);
jumpEl.addEventListener('click', function() { S.unseenBelow = 0; S.stick = true; scrollToEnd(true); updateJump(); });

function loadOlder() {
    if (S.olderPromise) return S.olderPromise;
    if (!S.hasMore || !S.activeId) return Promise.resolve();
    var mid = S.activeId;
    var slot = scrollEl.querySelector('.tm-older');
    if (slot) slot.innerHTML = '<div class="tm-loading sm"><span></span><span></span><span></span></div>';
    S.olderPromise = getJSON('get_messages&member_id=' + mid + '&before_id=' + S.firstId + '&mark_read=0').then(function(d) {
        if (String(mid) !== String(S.activeId)) return;
        S.olderPromise = null;
        if (!d.success) { renderThread(); return; }
        var older = (d.messages || []).filter(function(m) { return !findMsg(m.message_id); });
        S.hasMore = !!d.has_more;
        if (older.length) { S.msgs = older.concat(S.msgs); S.firstId = +S.msgs[0].message_id; }
        var prevH = scrollEl.scrollHeight, prevTop = scrollEl.scrollTop;
        S.stick = false;
        renderThread();
        scrollEl.scrollTop = scrollEl.scrollHeight - prevH + prevTop;
    }).catch(function() {
        if (String(mid) === String(S.activeId)) { S.olderPromise = null; renderThread(); }
    });
    return S.olderPromise;
}
// Page back through history until message `id` is loaded (for replies,
// search hits and "Show in chat" from the media panel).
function ensureLoaded(id, tries) {
    id = +id; tries = tries || 0;
    if (findMsg(id)) return Promise.resolve(true);
    if (!S.hasMore || S.firstId <= id || tries > 50) return Promise.resolve(false);
    return loadOlder().then(function() { return ensureLoaded(id, tries + 1); });
}
function scrollToRow(id, flash) {
    var row = scrollEl.querySelector('.tm-row[data-id="' + id + '"]');
    if (!row) return;
    var target = Math.max(0, row.offsetTop - scrollEl.clientHeight / 2 + row.offsetHeight / 2);
    S.stick = target >= scrollEl.scrollHeight - scrollEl.clientHeight - 120;
    scrollEl.scrollTo({ top: target, behavior: 'smooth' });
    if (flash) {
        row.classList.remove('flash'); void row.offsetWidth; row.classList.add('flash');
        setTimeout(function() { row.classList.remove('flash'); }, 1800);
    }
    updateJump();
}
function jumpTo(id) {
    return ensureLoaded(id).then(function(found) {
        if (!found) { toast('That message isn\'t available anymore.', null, true); return; }
        scrollToRow(id, true);
    });
}

// ── Polling ─────────────────────────────────────────────────────
function schedulePoll(delay) {
    clearTimeout(T.thread);
    T.thread = setTimeout(pollThread, delay == null ? 4000 : delay);
}
function applyLastToConv(c, m) {
    c.last_id = +m.message_id; c.last_body = m.body; c.last_kind = m.attachment_kind || null;
    c.last_attachment = m.attachment_path || null; c.last_attachment_name = m.attachment_name || null;
    c.last_at = m.created_at; c.last_sender = +m.sender_user_id; c.last_is_read = +m.is_read || 0;
}
function applyReactionSnapshot(map, from) {
    if (Date.now() < S.reactBusyUntil || !from) return false;
    var changed = false;
    S.msgs.forEach(function(m) {
        if (m.pending || +m.message_id < from) return;
        var next = map[m.message_id] || [];
        if (JSON.stringify(next) !== JSON.stringify(m.reactions || [])) { m.reactions = next; changed = true; }
    });
    return changed;
}
function pollThread() {
    if (!alive()) { cleanup(); return; }
    if (!S.activeId || !S.cid) return;
    if (S.sending) { schedulePoll(1500); return; }
    var mid = S.activeId, visible = !document.hidden;
    getJSON('get_messages&member_id=' + mid + '&after_id=' + S.lastId + '&mark_read=' + (visible ? 1 : 0)).then(function(d) {
        if (String(mid) !== String(S.activeId) || !d.success || S.sending) return;
        var changed = false;
        var fresh = (d.messages || []).filter(function(m) { return !findMsg(m.message_id); });
        if (fresh.length) {
            var wasStuck = S.stick;
            S.msgs = S.msgs.concat(fresh);
            sortMsgs();
            S.lastId = Math.max(S.lastId, +fresh[fresh.length - 1].message_id);
            var theirs = fresh.filter(function(m) { return !isMine(m); }).length;
            if (!wasStuck && theirs) S.unseenBelow += theirs;
            var c = convById(mid);
            if (c) {
                applyLastToConv(c, fresh[fresh.length - 1]);
                c.is_archived = 0;
                c.unread_count = visible ? 0 : (+c.unread_count || 0) + theirs;
                renderList();
            }
            if (fresh.some(function(m) { return m.attachment_url || URL_TEST.test(m.body || ''); })) loadMedia(true);
            changed = true;
        }
        if ((+d.seen_upto || 0) !== S.seenUpto) { S.seenUpto = +d.seen_upto || 0; S.seenAt = d.seen_at || null; changed = true; }
        if (d.reactions && applyReactionSnapshot(d.reactions, +d.reaction_window_from || 0)) changed = true;
        if (changed) renderThread();
    }).catch(noop).then(function() {
        if (String(mid) === String(S.activeId)) schedulePoll();
    });
}
function scheduleListPoll() { clearTimeout(T.list); T.list = setTimeout(refreshList, 12000); }
function refreshList() {
    if (!alive()) { cleanup(); return; }
    getJSON('list_conversations').then(function(d) {
        if (!d.success || !alive()) return;
        S.convs = d.conversations || [];
        // The open, visible thread reads messages as they arrive — don't
        // flash an unread badge on it between two polls.
        if (S.activeId && !document.hidden) {
            var c = convById(S.activeId);
            if (c) { c.unread_count = 0; c.marked_unread = 0; }
        }
        renderList();
        if (S.activeId) renderHeader();
    }).catch(noop).then(scheduleListPoll);
}
function onVis() {
    if (!alive()) { cleanup(); return; }
    if (!document.hidden && S.activeId && S.cid) schedulePoll(0);
}

// ── Composer ────────────────────────────────────────────────────
function autoGrow() { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 150) + 'px'; }
function updateSend() {
    var has = !!input.value.trim() || !!S.staged;
    var mode = has ? 'send' : 'like';
    if (sendBtn.dataset.mode !== mode) {
        sendBtn.dataset.mode = mode;
        sendBtn.classList.toggle('like', !has);
        sendBtn.innerHTML = has ? '<i class="fas fa-paper-plane"></i>' : '<i class="fas fa-thumbs-up"></i>';
        sendBtn.title = has ? 'Send (Enter)' : 'Send a like';
    }
    sendBtn.disabled = S.locked || !S.activeId;
    $('tmQuickSave').disabled = !input.value.trim();
}
function setInput(text) {
    input.value = text;
    input.focus();
    input.selectionStart = input.selectionEnd = input.value.length;
    autoGrow(); updateSend();
    if (S.activeId) drafts[S.activeId] = input.value;
}
function insertAtCursor(txt) {
    var start = input.selectionStart != null ? input.selectionStart : input.value.length;
    var end   = input.selectionEnd != null ? input.selectionEnd : input.value.length;
    input.value = input.value.slice(0, start) + txt + input.value.slice(end);
    input.selectionStart = input.selectionEnd = start + txt.length;
    input.focus(); autoGrow(); updateSend();
    if (S.activeId) drafts[S.activeId] = input.value;
}
input.addEventListener('input', function() { autoGrow(); updateSend(); if (S.activeId) drafts[S.activeId] = input.value; });
input.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); }
    else if (e.key === 'Escape' && S.replyTo) { e.stopPropagation(); setReply(null); }
});
input.addEventListener('paste', function(e) {
    var files = (e.clipboardData && e.clipboardData.files) || [];
    if (files.length) { e.preventDefault(); stage(files[0]); }
});
sendBtn.addEventListener('click', function() {
    if (!input.value.trim() && !S.staged) send({ body: '👍' });
    else send();
});

function showError(msg) {
    var el = $('tmError');
    el.innerHTML = '<i class="fas fa-circle-exclamation"></i>' + esc(msg);
    el.hidden = false;
    clearTimeout(T.err);
    T.err = setTimeout(hideError, 5500);
}
function hideError() { $('tmError').hidden = true; }

// Attachments — the + menu, paste and drag & drop all funnel through stage().
function classify(f) {
    var ext = extOf(f.name);
    if (/^image\/(png|jpe?g|gif|webp)$/i.test(f.type) || IMG_EXTS.indexOf(ext) > -1) return 'image';
    if (DOC_EXTS.indexOf(ext) > -1) return 'file';
    return null;
}
function stage(f) {
    if (!f || !S.activeId || S.locked) return;
    var kind = classify(f);
    if (!kind) { showError('That file type isn\'t supported — send a photo, PDF, Word, Excel, PowerPoint, TXT or CSV file.'); return; }
    if (kind === 'image' && f.size > IMG_MAX) { showError('Photos must be under 5MB.'); return; }
    if (kind === 'file' && f.size > DOC_MAX) { showError('Files must be under 10MB.'); return; }
    clearStaged();
    var url = null;
    if (kind === 'image') { url = URL.createObjectURL(f); objectUrls.push(url); }
    S.staged = { file: f, kind: kind, url: url, ext: extOf(f.name) };
    $('tmStagedThumb').innerHTML = kind === 'image' ? '<img src="' + url + '" alt="">' : fileIcoHtml(S.staged.ext);
    $('tmStagedName').textContent = kind === 'image' ? (/gif$/i.test(f.type) ? 'GIF attached' : 'Photo attached') : f.name;
    $('tmStagedMeta').textContent = fmtSize(f.size) + ' · sends with your message';
    $('tmStaged').hidden = false;
    hideError(); closePops(); updateSend();
    input.focus();
}
function clearStaged() {
    S.staged = null;
    $('tmStaged').hidden = true;
    $('tmPhotoInput').value = ''; $('tmFileInput').value = ''; $('tmGifInput').value = '';
    updateSend();
}
$('tmStagedX').addEventListener('click', clearStaged);
$('tmPhotoInput').addEventListener('change', function() { stage(this.files[0]); });
$('tmFileInput').addEventListener('change', function() { stage(this.files[0]); });
$('tmGifInput').addEventListener('change', function() { closePops(); stage(this.files[0]); });

var dragDepth = 0, chatEl = $('tmChat');
function hasFiles(e) { return e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') > -1; }
chatEl.addEventListener('dragenter', function(e) { if (!S.activeId || S.locked || !hasFiles(e)) return; dragDepth++; wrap.classList.add('dragging'); });
chatEl.addEventListener('dragleave', function() { if (--dragDepth <= 0) { dragDepth = 0; wrap.classList.remove('dragging'); } });
chatEl.addEventListener('dragover', function(e) { if (hasFiles(e)) e.preventDefault(); });
chatEl.addEventListener('drop', function(e) {
    if (!hasFiles(e)) return;
    e.preventDefault(); dragDepth = 0; wrap.classList.remove('dragging');
    if (e.dataTransfer.files.length) stage(e.dataTransfer.files[0]);
});

// Replies
function setReply(m) {
    S.replyTo = m ? {
        message_id: +m.message_id, sender_user_id: +m.sender_user_id, text: previewOf(m),
        kind: m.attachment_kind || null,
        thumb: (m.attachment_kind === 'image' || m.attachment_kind === 'gif') ? m.attachment_url : null
    } : null;
    renderReply();
    if (m) input.focus();
}
function renderReply() {
    var r = S.replyTo, el = $('tmReply');
    if (!r) { el.hidden = true; return; }
    $('tmReplyWho').textContent = 'Replying to ' + (+r.sender_user_id === MY_UID ? 'yourself' : (getNick(S.activeId) || S.firstName || 'member'));
    $('tmReplyText').textContent = r.text;
    var th = $('tmReplyThumb');
    th.hidden = !r.thumb;
    th.innerHTML = r.thumb ? '<img src="' + esc(r.thumb) + '" alt="">' : '';
    el.hidden = false;
}
$('tmReplyX').addEventListener('click', function() { setReply(null); input.focus(); });

// Sending — an optimistic bubble shows right away (with upload progress for
// attachments) and is swapped for the saved message when the server answers.
function send(extra) {
    extra = extra || {};
    if (!S.activeId || S.locked) return;
    var composer = extra.body == null && !extra.giphy_url && !extra.existing_gif;
    var body   = composer ? input.value.trim() : (extra.body || '');
    var staged = composer ? S.staged : null;
    if (composer && !body && !staged) return;

    var mid = S.activeId, reply = S.replyTo;
    var fields = { action: 'send', member_id: mid };
    if (body) fields.body = body;
    if (staged) fields.file = staged.file;
    if (extra.giphy_url) fields.giphy_url = extra.giphy_url;
    if (extra.existing_gif) fields.existing_gif = extra.existing_gif;
    if (reply) fields.reply_to_id = reply.message_id;

    var tmp = {
        message_id: 'p' + (++S.pendingSeq), pending: true, progress: staged ? 0 : null,
        sender_user_id: MY_UID, body: body, created_at: nowSql(), reactions: [], reply_to: reply, is_read: 0,
        attachment_kind: staged ? (staged.kind === 'file' ? 'file' : (/gif$/i.test(staged.file.type) ? 'gif' : 'image')) : (extra.preview ? 'gif' : null),
        attachment_url: staged ? staged.url : (extra.preview || null),
        attachment_name: staged && staged.kind === 'file' ? staged.file.name : null,
        attachment_size: staged && staged.kind === 'file' ? staged.file.size : null,
        attachment_ext: staged && staged.kind === 'file' ? staged.ext.toUpperCase() : null
    };
    S.msgs.push(tmp);
    S.sending++;
    if (composer) { input.value = ''; autoGrow(); drafts[mid] = ''; clearStaged(); }
    setReply(null); closePops(); hideError();
    S.stick = true;
    renderThread(true);
    updateSend();

    var onProgress = staged ? function(p) {
        tmp.progress = p;
        var row = scrollEl.querySelector('.tm-row[data-id="' + tmp.message_id + '"]');
        if (!row) return;
        var pct = Math.round(p * 100);
        var bar = row.querySelector('.tm-progress i'); if (bar) bar.style.width = pct + '%';
        var meta = row.querySelector('.tm-meta'); if (meta) meta.textContent = pct < 100 ? 'Uploading ' + pct + '%' : 'Sending…';
    } : null;

    post(fields, onProgress).then(function(d) {
        if (!d.success) throw userError(d.message || 'Failed to send.');
        if (String(mid) !== String(S.activeId)) return;
        var i = S.msgs.indexOf(tmp);
        if (findMsg(d.message.message_id)) { if (i > -1) S.msgs.splice(i, 1); }
        else if (i > -1) S.msgs[i] = d.message;
        else S.msgs.push(d.message);
        sortMsgs();
        S.lastId = Math.max(S.lastId, +d.message.message_id);
        var c = convById(mid);
        if (c) { applyLastToConv(c, d.message); c.is_archived = 0; renderList(); }
        renderThread();
        if (d.message.attachment_url || URL_TEST.test(d.message.body || '')) loadMedia(true);
    }).catch(function(err) {
        var i = S.msgs.indexOf(tmp);
        if (i > -1) S.msgs.splice(i, 1);
        if (String(mid) !== String(S.activeId)) return;
        renderThread();
        // Hand the draft back rather than losing it (before showing the
        // error — stage() clears any visible error).
        if (composer) {
            if (!input.value && body) { input.value = body; autoGrow(); drafts[mid] = body; }
            if (staged && !S.staged) stage(staged.file);
        }
        if (reply && !S.replyTo) { S.replyTo = reply; renderReply(); }
        showError(err && err.user ? err.message : 'Couldn\'t send — check your connection and try again.');
    }).then(function() {
        S.sending = Math.max(0, S.sending - 1);
        updateSend();
    });
}

// ── Message actions: react / reply / more ────────────────────────
scrollEl.addEventListener('click', function(e) {
    var t = e.target;
    if (t.closest('[data-older]')) { loadOlder(); return; }
    var chip = t.closest('.tm-chip[data-text]');
    if (chip) { setInput(chip.dataset.text); return; }
    var goBtn = t.closest('[data-go]');
    if (goBtn) { goMember(goBtn.dataset.go); return; }
    if (t.closest('[data-retry]')) { openThread(S.activeId, { reload: true, force: true }); return; }
    var q = t.closest('.tm-quote[data-jump]');
    if (q) { jumpTo(+q.dataset.jump); return; }
    var lb = t.closest('[data-lb]');
    if (lb) { openLightboxFor(lb.dataset.lb); return; }
    var pill = t.closest('.tm-reaction');
    if (pill) { toggleReaction(pill.closest('.tm-row').dataset.id, pill.dataset.emoji, pill.classList.contains('mine')); return; }
    var act = t.closest('.tm-acts button');
    if (act) { e.stopPropagation(); msgAction(act.closest('.tm-row').dataset.id, act.dataset.act, act); return; }
    // Touch screens have no hover — tapping a bubble reveals its actions.
    var line = t.closest('.tm-line');
    if (line && !t.closest('a') && window.matchMedia('(hover: none)').matches) {
        var row = line.closest('.tm-row');
        var on = !row.classList.contains('sel');
        scrollEl.querySelectorAll('.tm-row.sel').forEach(function(r) { r.classList.remove('sel'); });
        row.classList.toggle('sel', on);
    }
});
function msgAction(id, act, btn) {
    var m = findMsg(id);
    if (!m || m.pending) return;
    if (act === 'reply') { hideFloating(); setReply(m); return; }
    if (act === 'react') { openReactPop(m, btn); return; }
    if (act === 'more') {
        if (menuAnchor === btn) { hideFloating(); return; }
        var items = [{ act: 'reply', icon: 'fa-reply', label: 'Reply' }];
        if (m.body) items.push({ act: 'copy', icon: 'fa-copy', label: 'Copy text' });
        if (m.attachment_url) {
            if (m.attachment_kind !== 'file') items.push({ act: 'view', icon: 'fa-expand', label: 'View photo' });
            items.push({ act: 'download', icon: 'fa-download', label: 'Download' });
            items.push({ act: 'open', icon: 'fa-up-right-from-square', label: 'Open in new tab' });
        }
        showMenu(items, btn, 0, 0, function(a) {
            if (a === 'reply') setReply(m);
            else if (a === 'copy') copyText(m.body);
            else if (a === 'view') openLightboxFor(m.message_id);
            else if (a === 'download') downloadFile(m.attachment_url, m.attachment_name || '');
            else if (a === 'open') window.open(m.attachment_url, '_blank', 'noopener');
        });
    }
}
function copyText(text) {
    function done() { toast('Copied to clipboard'); }
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(function() { fallbackCopy(text); done(); });
    } else { fallbackCopy(text); done(); }
}
function fallbackCopy(text) {
    var ta = document.createElement('textarea');
    ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    ta.remove();
}
function downloadFile(url, name) {
    var a = document.createElement('a');
    a.href = url; a.download = name || ''; a.rel = 'noopener';
    document.body.appendChild(a); a.click(); a.remove();
}
function openReactPop(m, btn) {
    if (reactFor === String(m.message_id) && !reactPop.hidden) { hideFloating(); return; }
    hideFloating();
    reactFor = String(m.message_id);
    var mineR = (m.reactions || []).filter(function(r) { return r.reacted; })[0];
    reactPop.innerHTML = QUICK_REACTIONS.map(function(e) {
        return '<button type="button" data-emoji="' + e + '"' + (mineR && mineR.emoji === e ? ' class="mine"' : '') + ' aria-label="React ' + e + '">' + e + '</button>';
    }).join('');
    reactPop.hidden = false;
    var r = btn.getBoundingClientRect(), w = reactPop.offsetWidth, h = reactPop.offsetHeight;
    var left = Math.max(8, Math.min(r.left + r.width / 2 - w / 2, window.innerWidth - w - 8));
    var top = r.top - h - 8;
    if (top < 8) top = r.bottom + 8;
    reactPop.style.left = left + 'px';
    reactPop.style.top = top + 'px';
    var acts = btn.closest('.tm-acts');
    if (acts) acts.classList.add('open');
}
reactPop.addEventListener('click', function(e) {
    var b = e.target.closest('button[data-emoji]');
    if (!b || !reactFor) return;
    var id = reactFor;
    hideFloating();
    toggleReaction(id, b.dataset.emoji, b.classList.contains('mine'));
});
function localReaction(m, emoji) {
    m.reactions = (m.reactions || []).map(function(r) {
        return r.reacted ? { emoji: r.emoji, count: r.count - 1, reacted: false } : r;
    }).filter(function(r) { return r.count > 0; });
    if (emoji) {
        var ex = m.reactions.filter(function(r) { return r.emoji === emoji; })[0];
        if (ex) { ex.count++; ex.reacted = true; }
        else m.reactions.push({ emoji: emoji, count: 1, reacted: true });
    }
}
function toggleReaction(id, emoji, removing) {
    var m = findMsg(id);
    if (!m || m.pending) return;
    S.reactBusyUntil = Date.now() + 6000;
    localReaction(m, removing ? null : emoji);
    renderThread();
    post(removing ? { action: 'unreact', message_id: id } : { action: 'react', message_id: id, emoji: emoji }).catch(noop);
}

// ── Popovers: attach menu, quick replies, emoji / GIF picker ────
var pops = { attach: $('tmAttachPop'), quick: $('tmQuickPop'), picker: $('tmPicker') };
function anyPopOpen() { return Object.keys(pops).some(function(k) { return pops[k].classList.contains('open'); }); }
function closePops() {
    Object.keys(pops).forEach(function(k) { pops[k].classList.remove('open'); });
    ['tmAttachBtn', 'tmQuickBtn', 'tmEmojiBtn', 'tmGifBtn'].forEach(function(id) { $(id).classList.remove('active'); });
}
function togglePop(name) {
    var wasOpen = pops[name].classList.contains('open');
    closePops();
    if (wasOpen) return;
    pops[name].classList.add('open');
    $(name === 'attach' ? 'tmAttachBtn' : 'tmQuickBtn').classList.add('active');
    if (name === 'quick') renderQuick();
}
function openPicker(tab) {
    var p = pops.picker;
    if (p.classList.contains('open') && p.dataset.tab === tab) { closePops(); return; }
    closePops();
    p.classList.add('open');
    p.dataset.tab = tab;
    $('tmEmojiPanel').hidden = tab !== 'emoji';
    $('tmGifPanel').hidden = tab !== 'gif';
    p.querySelectorAll('.tm-picker-tab').forEach(function(b) { b.classList.toggle('active', b.dataset.tab === tab); });
    $(tab === 'emoji' ? 'tmEmojiBtn' : 'tmGifBtn').classList.add('active');
    if (tab === 'emoji') buildEmoji();
    if (tab === 'gif') {
        if (!gifsLoaded) loadGifs();
        if (GIPHY_ENABLED) setTimeout(function() { $('tmGifSearch').focus(); }, 50);
    }
}
$('tmAttachBtn').addEventListener('click', function(e) { e.stopPropagation(); togglePop('attach'); });
$('tmQuickBtn').addEventListener('click', function(e) { e.stopPropagation(); togglePop('quick'); });
$('tmEmojiBtn').addEventListener('click', function(e) { e.stopPropagation(); openPicker('emoji'); });
$('tmGifBtn').addEventListener('click', function(e) { e.stopPropagation(); openPicker('gif'); });
pops.picker.querySelectorAll('.tm-picker-tab').forEach(function(b) {
    b.addEventListener('click', function() { if (pops.picker.dataset.tab !== b.dataset.tab) openPicker(b.dataset.tab); });
});
pops.attach.addEventListener('click', function(e) {
    var b = e.target.closest('[data-attach]');
    if (!b) return;
    var kind = b.dataset.attach;
    closePops();
    if (kind === 'photo') $('tmPhotoInput').click();
    else if (kind === 'file') $('tmFileInput').click();
    else openPicker('gif');
});

// Quick replies — a few built-ins plus the trainer's own (kept per browser).
function customQR() {
    try { var a = JSON.parse(localStorage.getItem(QR_KEY)); return Array.isArray(a) ? a.filter(function(x) { return typeof x === 'string'; }) : []; }
    catch (e) { return []; }
}
function saveQR(a) { writePref(QR_KEY, JSON.stringify(a.slice(0, 30))); }
function renderQuick() {
    var custom = customQR();
    // Shown already personalised; the {name} template is what gets stored.
    $('tmQuickList').innerHTML = custom.map(function(t, i) {
        return '<div class="tm-qr" role="button" tabindex="0" data-qr="' + esc(t) + '"><span class="tm-qr-txt"><span class="tm-qr-mine">Yours</span>' + esc(fillName(t)) + '</span>' +
               '<button type="button" class="tm-qr-del" data-del="' + i + '" title="Delete this quick reply"><i class="fas fa-trash-can"></i></button></div>';
    }).concat(QR_DEFAULTS.map(function(t) {
        return '<div class="tm-qr" role="button" tabindex="0" data-qr="' + esc(t) + '"><span class="tm-qr-txt">' + esc(fillName(t)) + '</span></div>';
    })).join('');
    $('tmQuickSave').disabled = !input.value.trim();
}
$('tmQuickList').addEventListener('click', function(e) {
    var del = e.target.closest('[data-del]');
    if (del) { e.stopPropagation(); var a = customQR(); a.splice(+del.dataset.del, 1); saveQR(a); renderQuick(); return; }
    var q = e.target.closest('[data-qr]');
    if (!q) return;
    closePops();
    setInput(fillName(q.dataset.qr));
});
$('tmQuickList').addEventListener('keydown', function(e) {
    var q = e.target.closest('[data-qr]');
    if (q && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); closePops(); setInput(fillName(q.dataset.qr)); }
});
$('tmQuickSave').addEventListener('click', function() {
    var t = input.value.trim();
    if (!t) return;
    // Save the member's first name as the {name} placeholder so the reply
    // works for every member.
    if (S.firstName && S.firstName.length > 1) t = t.replace(new RegExp('\\b' + escapeRegExp(S.firstName) + '\\b', 'g'), '{name}');
    var a = customQR();
    if (a.indexOf(t) === -1 && QR_DEFAULTS.indexOf(t) === -1) a.unshift(t);
    saveQR(a);
    renderQuick();
    toast('Saved to your quick replies');
});

// Emoji picker (emoji-picker-element; trainer/chat_widget.php normally
// registers it already — this only covers the case where it didn't).
var emojiBuilt = false, gifsLoaded = false;
function loadEmojiPickerLib() {
    if (window.customElements && customElements.get('emoji-picker')) return;
    if (document.getElementById('jcEmojiPickerLib')) return;
    var s = document.createElement('script');
    s.type = 'module'; s.id = 'jcEmojiPickerLib';
    s.src = 'https://cdn.jsdelivr.net/npm/emoji-picker-element@1/index.js';
    document.head.appendChild(s);
}
function buildEmoji() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (emojiBuilt) {
        var existing = $('tmEmojiPanel').querySelector('emoji-picker');
        if (existing) { existing.classList.toggle('dark', dark); existing.classList.toggle('light', !dark); }
        return;
    }
    emojiBuilt = true;
    loadEmojiPickerLib();
    var el = document.createElement('emoji-picker');
    el.classList.add(dark ? 'dark' : 'light');
    el.addEventListener('emoji-click', function(e) { insertAtCursor(e.detail.unicode); });
    $('tmEmojiPanel').appendChild(el);
}

// GIFs: live GIPHY search when configured, else the shared library of GIFs
// already sent in chat.
var gifGrid = $('tmGifGrid');
var ADD_TILE = '<button type="button" class="tm-gif-add" data-add-gif="1"><i class="fas fa-plus"></i><span>Upload GIF</span></button>';
function loadGifs() {
    gifsLoaded = true;
    if (GIPHY_ENABLED) {
        $('tmGifSearchWrap').hidden = false;
        gifGrid.innerHTML = ADD_TILE + '<div class="tm-gif-note">Search for the perfect GIF</div>';
        var debounce = null;
        $('tmGifSearch').addEventListener('input', function(e) {
            clearTimeout(debounce);
            var q = e.target.value.trim();
            if (!q) { gifGrid.innerHTML = ADD_TILE + '<div class="tm-gif-note">Search for the perfect GIF</div>'; return; }
            debounce = setTimeout(function() { searchGiphy(q); }, 400);
        });
        return;
    }
    loadSharedGifs();
}
function loadSharedGifs() {
    gifGrid.innerHTML = '<div class="tm-gif-note">Loading…</div>';
    getJSON('list_gifs').then(function(d) {
        var gifs = (d.success && d.gifs) ? d.gifs : [];
        gifGrid.innerHTML = ADD_TILE + gifs.map(function(url) {
            return '<button type="button" class="tm-gif-tile" data-existing="' + esc(url) + '"><img src="' + esc(url) + '" loading="lazy" alt=""></button>';
        }).join('') + (gifs.length ? '' : '<div class="tm-gif-note">No GIFs shared yet — upload the first!</div>');
    }).catch(function() { gifGrid.innerHTML = ADD_TILE + '<div class="tm-gif-note">Could not load GIFs.</div>'; });
}
function searchGiphy(q) {
    gifGrid.innerHTML = '<div class="tm-gif-note">Searching…</div>';
    getJSON('gif_search&q=' + encodeURIComponent(q)).then(function(d) {
        if (!d.success) { loadSharedGifs(); return; }
        var gifs = d.gifs || [];
        gifGrid.innerHTML = ADD_TILE + gifs.map(function(g) {
            return '<button type="button" class="tm-gif-tile" data-giphy="' + esc(g.url) + '"><img src="' + esc(g.preview) + '" loading="lazy" alt=""></button>';
        }).join('') + (gifs.length ? '' : '<div class="tm-gif-note">No GIFs found.</div>');
    }).catch(function() { loadSharedGifs(); });
}
gifGrid.addEventListener('click', function(e) {
    if (e.target.closest('[data-add-gif]')) { $('tmGifInput').click(); return; }
    var tile = e.target.closest('.tm-gif-tile');
    if (!tile) return;
    closePops();
    if (tile.dataset.giphy) send({ giphy_url: tile.dataset.giphy, preview: tile.dataset.giphy });
    else {
        var base = <?= json_encode(BASE_PATH . '/') ?>, ex = tile.dataset.existing;   // base: '/JC/' locally, '/' at a domain root
        send({ existing_gif: ex.indexOf(base) === 0 ? ex.slice(base.length) : ex, preview: ex });
    }
});

// ════════════════════════════════════════════════════════════
// Search in conversation
// ════════════════════════════════════════════════════════════
var findbar = $('tmFindbar'), findInput = $('tmFindInput');
function openFind() {
    if (!S.activeId) return;
    if (isOverlayMode() && wrap.classList.contains('info-open')) toggleInfo(false);
    S.find.open = true;
    findbar.hidden = false;
    $('tmFindBtn').classList.add('on');
    findInput.focus();
    findInput.select();
}
function closeFind(silent) {
    var had = S.find.open && S.find.q;
    clearTimeout(T.find);
    S.find = { open: false, q: '', ids: [], idx: -1 };
    findbar.hidden = true;
    findInput.value = '';
    $('tmFindCount').textContent = '';
    $('tmFindBtn').classList.remove('on');
    updateFindNav();
    if (had && !silent) renderThread();
}
function updateFindNav() {
    var n = S.find.ids.length;
    $('tmFindOlder').disabled = n < 2;
    $('tmFindNewer').disabled = n < 2;
}
function runFind(q) {
    S.find.q = q; S.find.ids = []; S.find.idx = -1;
    updateFindNav();
    if (q.length < 2) { $('tmFindCount').textContent = q ? '2+ letters' : ''; renderThread(); return; }
    $('tmFindCount').textContent = 'Searching…';
    var mid = S.activeId;
    getJSON('search_messages&member_id=' + mid + '&q=' + encodeURIComponent(q)).then(function(d) {
        if (String(mid) !== String(S.activeId) || S.find.q !== q || !S.find.open) return;
        S.find.ids = (d.success && d.ids) ? d.ids.map(Number) : [];
        if (!S.find.ids.length) { $('tmFindCount').textContent = 'No results'; updateFindNav(); renderThread(); return; }
        S.find.idx = 0;
        showFindHit();
    }).catch(function() { $('tmFindCount').textContent = 'Search failed'; });
}
// dir +1 = older match (ids are newest first), -1 = newer.
function stepFind(dir) {
    var n = S.find.ids.length;
    if (!n) return;
    S.find.idx = (S.find.idx + dir + n) % n;
    showFindHit();
}
function showFindHit() {
    var n = S.find.ids.length, id = S.find.ids[S.find.idx];
    $('tmFindCount').textContent = (S.find.idx + 1) + ' of ' + n;
    updateFindNav();
    ensureLoaded(id).then(function() { renderThread(); scrollToRow(id, false); });
}
findInput.addEventListener('input', function() {
    clearTimeout(T.find);
    var q = findInput.value.trim();
    T.find = setTimeout(function() { runFind(q); }, 300);
});
findInput.addEventListener('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); stepFind(e.shiftKey ? -1 : 1); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeFind(); }
});
$('tmFindOlder').addEventListener('click', function() { stepFind(1); });
$('tmFindNewer').addEventListener('click', function() { stepFind(-1); });
$('tmFindDone').addEventListener('click', function() { closeFind(); });
$('tmFindBtn').addEventListener('click', function() { if (S.find.open) closeFind(); else openFind(); });

// ════════════════════════════════════════════════════════════
// Chat info panel
// ════════════════════════════════════════════════════════════
var infoMain = $('tmInfoMain');
function applyInfoState() {
    var open = !!S.activeId && (isOverlayMode() ? S.infoOverlay : S.infoPref);
    wrap.classList.toggle('info-open', open);
    $('tmInfoBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
    $('tmInfoBtn').classList.toggle('on', open);
}
function toggleInfo(force) {
    if (!S.activeId) return;
    var open = force != null ? !!force : !wrap.classList.contains('info-open');
    if (isOverlayMode()) S.infoOverlay = open;
    else { S.infoPref = open; writePref('jc_tm_info_open', open ? '1' : '0'); }
    applyInfoState();
    if (open && !S.media) loadMedia();
}
$('tmInfoBtn').addEventListener('click', function() { toggleInfo(); });
$('tmPerson').addEventListener('click', function() { toggleInfo(); });
$('tmScrim').addEventListener('click', function() { toggleInfo(false); });
$('tmBack').addEventListener('click', function() { closeThread(true); });

function qa(key, icon, label, on) {
    return '<button type="button" data-qa="' + key + '"' + (on ? ' class="on"' : '') + '><span class="ico"><i class="fas ' + icon + '"></i></span>' + esc(label) + '</button>';
}
function tile(icon, label, value, unit) {
    var isNum = /^\d+$/.test(String(value));
    return '<div class="tm-tile"><span class="tm-tile-k"><i class="fas ' + icon + '"></i>' + esc(label) + '</span>' +
           '<b' + (isNum ? '' : ' class="txt"') + ' title="' + esc(value) + '">' + esc(value) + (unit ? '<small>' + esc(unit) + '</small>' : '') + '</b></div>';
}
function opt(key, icon, label, sub, end) {
    return '<button type="button" class="tm-opt" data-opt="' + key + '"><span class="tm-opt-ico"><i class="fas ' + icon + '"></i></span>' +
           '<span class="tm-opt-txt">' + esc(label) + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</span>' +
           (end ? '<span class="tm-opt-end">' + end + '</span>' : '') + '</button>';
}
function acc(key, title, body) {
    var open = !!S.acc[key];
    return '<section class="tm-acc' + (open ? ' open' : '') + '" data-acc="' + key + '">' +
             '<button type="button" class="tm-acc-h" aria-expanded="' + open + '">' + esc(title) + '<i class="fas fa-chevron-down"></i></button>' +
             '<div class="tm-acc-b">' + body + '</div>' +
           '</section>';
}
function nextSessionHtml(ns) {
    var go = '<button type="button" class="tm-next-go" data-go="schedule" title="Open schedule"><i class="fas fa-arrow-right"></i></button>';
    if (!ns) {
        return '<div class="tm-next is-empty"><span class="tm-next-cal"><i class="far fa-calendar"></i></span>' +
               '<span class="tm-next-txt"><strong>Nothing booked yet</strong><small>Plan one from your schedule</small></span>' + go + '</div>';
    }
    var d = parseTs(ns.date + ' ' + ns.time + ':00');
    return '<div class="tm-next"><span class="tm-next-cal"><small>' + esc(d.toLocaleDateString([], { month: 'short' })) + '</small><b>' + d.getDate() + '</b></span>' +
           '<span class="tm-next-txt"><strong>' + esc(sessionLabel(ns)) + '</strong><small>' + esc(ns.type) + '</small></span>' + go + '</div>';
}
function mediaRows(md) {
    function row(tab, icon, label, n) {
        return '<button type="button" class="tm-opt" data-mtab-open="' + tab + '"><span class="tm-opt-ico"><i class="' + icon + '"></i></span>' +
               '<span class="tm-opt-txt">' + label + '</span><span class="tm-opt-end">' + (n == null ? '' : n) + '<i class="fas fa-chevron-right"></i></span></button>';
    }
    return row('media', 'far fa-images', 'Media', md ? md.media.length : null) +
           row('files', 'far fa-file-lines', 'Files', md ? md.files.length : null) +
           row('links', 'fas fa-link', 'Links', md ? md.links.length : null);
}
function mediaPreviewHtml() {
    var md = S.media;
    if (!md) return mediaRows(null);
    var thumbs = md.media.slice(0, 6);
    var grid = thumbs.length ? '<div class="tm-mprev">' + thumbs.map(function(it, i) {
        var more = (i === 5 && md.media.length > 6) ? '<span class="more">+' + (md.media.length - 5) + '</span>' : '';
        return '<button type="button" data-mprev="' + it.message_id + '"' + (more ? ' data-more-media="1"' : '') + ' title="' + esc(whoWhen(it)) + '">' +
                 '<img src="' + esc(it.url) + '" loading="lazy" alt="">' + (it.kind === 'gif' && !more ? '<span class="tm-gif-badge">GIF</span>' : '') + more +
               '</button>';
    }).join('') + '</div>' : '';
    return grid + mediaRows(md);
}
function renderInfo() {
    if (!S.activeId) { infoMain.innerHTML = ''; return; }
    var c = convById(S.activeId) || {}, p = S.profile;
    var nick = getNick(S.activeId), real = S.memberName || c.member_name || '';
    var muted = +c.is_muted === 1, pinned = +c.is_pinned === 1, archived = +c.is_archived === 1;
    var status = (p && p.status) || c.membership_status || '';
    var statusCls = status === 'Active' ? 'ok' : (/Expired|Terminated|Suspended/.test(status) ? 'bad' : 'warn');
    var plan = (p && p.plan) || c.plan_name;

    var html = '<div class="tm-ihero">' +
          '<button type="button" class="tm-info-x" data-info="close" title="Close"><i class="fas fa-xmark"></i></button>' +
          '<span class="tm-av tm-av-xl">' + avatarInner(real, S.photoUrl || c.photo_url) + '</span>' +
          '<div class="tm-iname">' + esc(nick || real) + '</div>' +
          (nick ? '<div class="tm-ireal">' + esc(real) + '</div>' : '') +
          '<div class="tm-ichips">' +
            (plan ? '<span class="tm-chip2 plan"><i class="fas fa-crown"></i>' + esc(plan) + '</span>' : '') +
            (status ? '<span class="tm-chip2 ' + statusCls + '"><i class="fas fa-circle"></i>' + esc(status) + '</span>' : '') +
          '</div>' +
        '</div>';
    html += '<div class="tm-qa">' +
          qa('progress', 'fa-chart-line', 'Progress') +
          qa('routine', 'fa-dumbbell', 'Routine') +
          qa('find', 'fa-magnifying-glass', 'Search') +
          qa('mute', muted ? 'fa-bell-slash' : 'fa-bell', muted ? 'Unmute' : 'Mute', muted) +
        '</div>';

    if (!p) {
        html += '<div class="tm-info-skel"><span></span><span></span><span></span></div>';
    } else {
        var dl = p.days_left;
        html += '<div class="tm-bento">' +
              tile('fa-handshake', 'Sessions', p.sessions_done, 'done') +
              tile('fa-fire', 'Streak', p.streak, p.streak === 1 ? 'day' : 'days') +
              tile('fa-dumbbell', 'Workouts', p.workouts, 'logged') +
              (dl != null
                  ? tile('fa-hourglass-half', dl >= 0 ? 'Plan ends in' : 'Plan ended', Math.abs(dl), (Math.abs(dl) === 1 ? 'day' : 'days') + (dl >= 0 ? '' : ' ago'))
                  : tile('fa-id-card', 'Member ID', p.code || '—', '')) +
            '</div>';
        html += '<div class="tm-label">Next session</div>' + nextSessionHtml(p.next_session);
        if (p.health) html += '<div class="tm-health"><i class="fas fa-notes-medical"></i><div><b>Health note</b>' + esc(p.health) + '</div></div>';
        if (p.goal || p.level) {
            html += '<div class="tm-goals">' +
                  (p.goal ? '<span><i class="fas fa-bullseye"></i>' + esc(p.goal) + '</span>' : '') +
                  (p.level ? '<span><i class="fas fa-signal"></i>' + esc(p.level) + '</span>' : '') +
                '</div>';
        }
    }

    var swatches = Object.keys(COLOR_MAP).map(function(k) {
        return '<button type="button" class="tm-swatch' + (k === S.color ? ' active' : '') + '" data-color="' + k + '" style="background:' + COLOR_MAP[k].base + ';color:' + COLOR_MAP[k].base + '" title="' + k.charAt(0).toUpperCase() + k.slice(1) + '" aria-label="' + k + ' theme"></button>';
    }).join('');
    html += acc('customize', 'Customize chat',
        '<div class="tm-opt is-static"><span class="tm-opt-ico"><i class="fas fa-palette"></i></span><span class="tm-opt-txt">Chat theme<small>Only you see this color</small></span></div>' +
        '<div class="tm-swatches">' + swatches + '</div>' +
        '<button type="button" class="tm-opt" data-info="nick"><span class="tm-opt-ico"><i class="fas fa-signature"></i></span>' +
          '<span class="tm-opt-txt">Nickname<small>' + esc(nick || 'Only visible to you') + '</small></span><span class="tm-opt-end"><i class="fas fa-pen"></i></span></button>');
    html += acc('media', 'Media, files & links', mediaPreviewHtml());
    html += acc('privacy', 'Privacy & support',
        opt('mute', muted ? 'fa-bell-slash' : 'fa-bell', 'Mute notifications', muted ? 'No bell alerts from this chat' : 'Get a bell alert for new messages', '<span class="tm-switch' + (muted ? ' on' : '') + '"></span>') +
        opt('pin', 'fa-thumbtack', pinned ? 'Unpin chat' : 'Pin chat', 'Keep it at the top of your inbox') +
        opt('archive', 'fa-box-archive', archived ? 'Unarchive chat' : 'Archive chat', archived ? 'Move it back to your inbox' : 'Hide it until they message you again') +
        (S.msgs.length ? opt('unread', 'fa-envelope', 'Mark as unread', 'Come back to it later') : ''));
    infoMain.innerHTML = html;
}
function refreshMediaUI() {
    var b = infoMain.querySelector('[data-acc="media"] .tm-acc-b');
    if (b) b.innerHTML = mediaPreviewHtml();
    if (!$('tmInfoMedia').hidden) renderMediaView();
}
function loadMedia(force) {
    if (!S.activeId) return;
    if (S.mediaLoading) { if (force) S.mediaReload = true; return; }
    if (S.media && !force) return;
    S.mediaLoading = true;
    var mid = S.activeId;
    getJSON('shared_media&member_id=' + mid).then(function(d) {
        if (String(mid) !== String(S.activeId)) return;
        if (d.success) S.media = { media: d.media || [], files: d.files || [], links: d.links || [] };
    }).catch(noop).then(function() {
        if (String(mid) !== String(S.activeId)) return;
        S.mediaLoading = false;
        refreshMediaUI();
        if (S.mediaReload) { S.mediaReload = false; loadMedia(true); }
    });
}
function editNick(btn) {
    var cur = getNick(S.activeId);
    var row = document.createElement('div');
    row.className = 'tm-nick-edit';
    row.innerHTML = '<input type="text" maxlength="30" placeholder="' + esc(S.memberName) + '" value="' + esc(cur) + '" aria-label="Nickname">' +
                    '<button type="button" class="tm-pill-btn">Save</button>';
    btn.replaceWith(row);
    var inp = row.querySelector('input'), done = false;
    inp.focus(); inp.select();
    function finish(commit) {
        if (done) return;
        done = true;
        if (commit) {
            var v = inp.value.trim();
            try { if (v) localStorage.setItem(nickKey(S.activeId), v); else localStorage.removeItem(nickKey(S.activeId)); } catch (e) {}
            renderHeader(); renderList(); renderReply(); renderThread();
        }
        renderInfo();
    }
    inp.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); finish(true); }
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); finish(false); }
    });
    inp.addEventListener('blur', function() { setTimeout(function() { finish(true); }, 150); });
    row.querySelector('button').addEventListener('mousedown', function(e) { e.preventDefault(); finish(true); });
}
function applyColor(key) {
    S.color = COLOR_MAP[key] ? key : 'red';
    root.style.setProperty('--chat-accent', COLOR_MAP[S.color].base);
    root.style.setProperty('--chat-accent-dark', COLOR_MAP[S.color].dark);
    infoMain.querySelectorAll('.tm-swatch').forEach(function(sw) { sw.classList.toggle('active', sw.dataset.color === S.color); });
}
infoMain.addEventListener('click', function(e) {
    var t = e.target;
    var h = t.closest('.tm-acc-h');
    if (h) {
        var sec = h.parentNode, key = sec.dataset.acc;
        S.acc[key] = !sec.classList.contains('open');
        sec.classList.toggle('open', S.acc[key]);
        h.setAttribute('aria-expanded', S.acc[key] ? 'true' : 'false');
        writePref('jc_tm_info_acc', JSON.stringify(S.acc));
        if (key === 'media' && S.acc[key] && !S.media) loadMedia();
        return;
    }
    var q = t.closest('[data-qa]');
    if (q) {
        var k = q.dataset.qa;
        if (k === 'find') openFind();
        else if (k === 'mute') convAction(S.activeId, 'mute');
        else goMember(k);
        return;
    }
    var sw = t.closest('.tm-swatch');
    if (sw) {
        applyColor(sw.dataset.color);
        post({ action: 'set_color', member_id: S.activeId, color: sw.dataset.color }).catch(noop);
        return;
    }
    var mt = t.closest('[data-mtab-open]');
    if (mt) { showMediaView(true, mt.dataset.mtabOpen); return; }
    var mp = t.closest('[data-mprev]');
    if (mp) { if (mp.dataset.moreMedia) showMediaView(true, 'media'); else openLightboxFor(mp.dataset.mprev); return; }
    var inf = t.closest('[data-info]');
    if (inf) { if (inf.dataset.info === 'close') toggleInfo(false); else editNick(inf); return; }
    var o = t.closest('[data-opt]');
    if (o) { convAction(S.activeId, o.dataset.opt); return; }
    var g = t.closest('[data-go]');
    if (g) goMember(g.dataset.go);
});

// Media, files & links view
function whoWhen(it) {
    return (+it.sender_user_id === MY_UID ? 'You' : (getNick(S.activeId) || S.firstName || 'Member')) + ' · ' +
           parseTs(it.created_at).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' });
}
function showMediaView(on, tab) {
    $('tmInfoMedia').hidden = !on;
    if (!on) return;
    if (tab) S.mediaTab = tab;
    renderMediaView();
    if (!S.media) loadMedia();
}
function renderMediaView() {
    var md = S.media;
    $('tmMediaTabs').querySelectorAll('button').forEach(function(b) {
        var t = b.dataset.mtab, n = md ? md[t].length : 0;
        b.classList.toggle('active', t === S.mediaTab);
        b.setAttribute('aria-selected', t === S.mediaTab ? 'true' : 'false');
        b.innerHTML = { media: 'Media', files: 'Files', links: 'Links' }[t] + (n ? ' <small>' + n + '</small>' : '');
    });
    var body = $('tmMediaBody');
    if (!md) { body.innerHTML = '<div class="tm-loading"><span></span><span></span><span></span></div>'; return; }
    var list = md[S.mediaTab];
    if (!list.length) {
        var e = {
            media: ['fa-images', 'No photos yet', 'Photos and GIFs you and your member share will appear here.'],
            files: ['fa-file-lines', 'No files yet', 'PDFs and documents sent in this chat will appear here. Use + in the composer to share a plan.'],
            links: ['fa-link', 'No links yet', 'Links shared in messages will appear here.']
        }[S.mediaTab];
        body.innerHTML = '<div class="tm-mv-empty"><span class="ico"><i class="fas ' + e[0] + '"></i></span><b>' + e[1] + '</b><span>' + e[2] + '</span></div>';
        return;
    }
    var html = '', curKey = null, buf = [];
    function flush() {
        if (!buf.length) return;
        html += S.mediaTab === 'media' ? '<div class="tm-mgrid">' + buf.join('') + '</div>' : '<div class="tm-flist">' + buf.join('') + '</div>';
        buf = [];
    }
    list.forEach(function(it) {
        var d = parseTs(it.created_at), key = d.getFullYear() + '-' + d.getMonth();
        if (key !== curKey) {
            flush(); curKey = key;
            html += '<div class="tm-month">' + esc(d.toLocaleDateString([], { month: 'long', year: 'numeric' })) + '</div>';
        }
        buf.push(S.mediaTab === 'media' ? mediaTileHtml(it) : S.mediaTab === 'files' ? fileRowHtml(it) : linkRowHtml(it));
    });
    flush();
    body.innerHTML = html;
}
function mediaTileHtml(it) {
    return '<button type="button" data-mv="' + it.message_id + '" title="' + esc(whoWhen(it)) + '"><img src="' + esc(it.url) + '" loading="lazy" alt="">' +
           (it.kind === 'gif' ? '<span class="tm-gif-badge">GIF</span>' : '') + '</button>';
}
function fileRowHtml(it) {
    return '<div class="tm-frow">' + fileIcoHtml(it.ext) +
             '<a class="tm-frow-txt" href="' + esc(it.url) + '" download="' + esc(it.name) + '" title="Download"><b>' + esc(it.name) + '</b>' +
               '<small>' + esc([fmtSize(it.size), whoWhen(it)].filter(Boolean).join(' · ')) + '</small></a>' +
             '<button type="button" class="tm-frow-act" data-jump="' + it.message_id + '" title="Show in chat"><i class="far fa-comment"></i></button>' +
             '<a class="tm-frow-act" href="' + esc(it.url) + '" download="' + esc(it.name) + '" title="Download"><i class="fas fa-download"></i></a>' +
           '</div>';
}
function linkRowHtml(it) {
    return '<div class="tm-frow"><span class="tm-link-ico">' + esc(it.domain.charAt(0)) + '</span>' +
             '<a class="tm-frow-txt" href="' + esc(it.href) + '" target="_blank" rel="noopener noreferrer nofollow" title="' + esc(whoWhen(it)) + '"><b>' + esc(it.domain) + '</b><small>' + esc(it.url) + '</small></a>' +
             '<button type="button" class="tm-frow-act" data-jump="' + it.message_id + '" title="Show in chat"><i class="far fa-comment"></i></button>' +
           '</div>';
}
$('tmMediaBack').addEventListener('click', function() { showMediaView(false); });
$('tmMediaTabs').addEventListener('click', function(e) {
    var b = e.target.closest('[data-mtab]');
    if (!b) return;
    S.mediaTab = b.dataset.mtab;
    renderMediaView();
});
$('tmMediaBody').addEventListener('click', function(e) {
    var mv = e.target.closest('[data-mv]');
    if (mv) { openLightboxFor(mv.dataset.mv); return; }
    var j = e.target.closest('[data-jump]');
    if (j) { if (isOverlayMode()) toggleInfo(false); jumpTo(+j.dataset.jump); }
});

// ════════════════════════════════════════════════════════════
// Lightbox gallery
// ════════════════════════════════════════════════════════════
var lbEl = $('tmLightbox');
function galleryItems() {
    // The full history once shared_media has loaded, else what's on screen.
    if (S.media) return S.media.media.slice().reverse();
    return S.msgs.filter(function(m) { return !m.pending && (m.attachment_kind === 'image' || m.attachment_kind === 'gif'); })
                 .map(function(m) { return { message_id: +m.message_id, url: m.attachment_url, kind: m.attachment_kind, sender_user_id: +m.sender_user_id, created_at: m.created_at }; });
}
function openLightboxFor(id) {
    var items = galleryItems(), idx = -1;
    for (var i = 0; i < items.length; i++) if (String(items[i].message_id) === String(id)) { idx = i; break; }
    if (idx === -1) {
        var m = findMsg(id);
        if (!m || !m.attachment_url) return;
        items.push({ message_id: m.message_id, url: m.attachment_url, kind: m.attachment_kind, sender_user_id: +m.sender_user_id, created_at: m.created_at });
        idx = items.length - 1;
    }
    S.lb = { items: items, idx: idx };
    hideFloating(); closePops();
    lbEl.hidden = false;
    renderLightbox();
    $('tmLbClose').focus({ preventScroll: true });
}
function renderLightbox() {
    var it = S.lb.items[S.lb.idx];
    if (!it) return;
    var mine = +it.sender_user_id === MY_UID;
    $('tmLbImg').src = it.url;
    $('tmLbAv').innerHTML = mine ? '<i class="fas fa-user"></i>' : avatarInner(S.memberName, S.photoUrl);
    $('tmLbName').textContent = mine ? 'You' : (getNick(S.activeId) || S.memberName);
    $('tmLbDate').textContent = parseTs(it.created_at).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
    $('tmLbDownload').href = it.url;
    $('tmLbOpen').href = it.url;
    $('tmLbPrev').disabled = S.lb.idx <= 0;
    $('tmLbNext').disabled = S.lb.idx >= S.lb.items.length - 1;
    $('tmLbCount').textContent = S.lb.items.length > 1 ? (S.lb.idx + 1) + ' / ' + S.lb.items.length : '';
    var strip = $('tmLbStrip');
    strip.innerHTML = S.lb.items.length > 1 ? S.lb.items.map(function(x, i) {
        return '<button type="button" data-i="' + i + '"' + (i === S.lb.idx ? ' class="active"' : '') + ' aria-label="Photo ' + (i + 1) + '"><img src="' + esc(x.url) + '" loading="lazy" alt=""></button>';
    }).join('') : '';
    var act = strip.querySelector('.active');
    if (act) strip.scrollLeft = act.offsetLeft - strip.clientWidth / 2 + act.offsetWidth / 2;
}
function stepLb(d) {
    var n = S.lb.idx + d;
    if (n < 0 || n >= S.lb.items.length) return;
    S.lb.idx = n;
    renderLightbox();
}
function closeLightbox() { lbEl.hidden = true; $('tmLbImg').src = ''; }
$('tmLbPrev').addEventListener('click', function() { stepLb(-1); });
$('tmLbNext').addEventListener('click', function() { stepLb(1); });
$('tmLbClose').addEventListener('click', closeLightbox);
$('tmLbStage').addEventListener('click', function(e) { if (e.target === e.currentTarget) closeLightbox(); });
$('tmLbStrip').addEventListener('click', function(e) {
    var b = e.target.closest('[data-i]');
    if (b) { S.lb.idx = +b.dataset.i; renderLightbox(); }
});
$('tmLbJump').addEventListener('click', function() {
    var it = S.lb.items[S.lb.idx];
    closeLightbox();
    if (!it) return;
    if (isOverlayMode() && wrap.classList.contains('info-open')) toggleInfo(false);
    jumpTo(+it.message_id);
});
var touchX = null;
lbEl.addEventListener('touchstart', function(e) { touchX = e.touches[0].clientX; }, { passive: true });
lbEl.addEventListener('touchend', function(e) {
    if (touchX == null) return;
    var dx = e.changedTouches[0].clientX - touchX;
    touchX = null;
    if (Math.abs(dx) > 50) stepLb(dx < 0 ? 1 : -1);
});

// ════════════════════════════════════════════════════════════
// Global listeners (removed again by cleanup())
// ════════════════════════════════════════════════════════════
function onDocClick(e) {
    if (!alive()) { cleanup(); return; }
    var t = e.target;
    if (!t.closest || !t.isConnected) return;
    if (!t.closest('.tm-pop, #tmAttachBtn, #tmQuickBtn, #tmEmojiBtn, #tmGifBtn')) closePops();
    if (!t.closest('#tmMenu, #tmReactPop, .tm-item-more, .tm-acts')) hideFloating();
}
function onKey(e) {
    if (!alive()) { cleanup(); return; }
    if (!lbEl.hidden) {
        if (e.key === 'Escape') { e.preventDefault(); closeLightbox(); }
        else if (e.key === 'ArrowLeft') stepLb(-1);
        else if (e.key === 'ArrowRight') stepLb(1);
        return;
    }
    if (e.key !== 'Escape') return;
    if (!menuEl.hidden || !reactPop.hidden) { hideFloating(); return; }
    if (anyPopOpen()) { closePops(); input.focus(); return; }
    if (!$('tmInfoMedia').hidden && wrap.classList.contains('info-open')) { showMediaView(false); return; }
    if (isOverlayMode() && wrap.classList.contains('info-open')) { toggleInfo(false); return; }
    if (S.find.open) { closeFind(); return; }
}
var lastW = 0;
function onResize() {
    if (!alive()) { cleanup(); return; }
    fit();
    var w = shellW();
    if (w !== lastW) { lastW = w; applyInfoState(); hideFloating(); }
}
var ro = window.ResizeObserver ? new ResizeObserver(onResize) : null;
if (ro) ro.observe(shell);
document.addEventListener('click', onDocClick);
document.addEventListener('keydown', onKey);
document.addEventListener('visibilitychange', onVis);
window.addEventListener('resize', onResize);

function cleanup() {
    clearTimeout(T.list); clearTimeout(T.thread); clearTimeout(T.toast); clearTimeout(T.find); clearTimeout(T.err);
    document.removeEventListener('click', onDocClick);
    document.removeEventListener('keydown', onKey);
    document.removeEventListener('visibilitychange', onVis);
    window.removeEventListener('resize', onResize);
    if (ro) ro.disconnect();
    if (feedRO) feedRO.disconnect();
    objectUrls.forEach(function(u) { try { URL.revokeObjectURL(u); } catch (e) {} });
    objectUrls = [];
    S.activeId = 0;
    if (window._tmCleanup === cleanup) window._tmCleanup = null;
}
window._tmCleanup = cleanup;

// ── Boot ────────────────────────────────────────────────────────
fit();
setTimeout(fit, 350);   // after the SPA's fadeUp transform settles
lastW = shellW();
applyColor(null);
renderList();
renderWelcome();
updateSend();
if (DEEP_MEMBER) {
    openThread(DEEP_MEMBER, { force: true });
} else if (!isNarrow()) {
    var firstConv = S.convs.filter(function(c) { return !+c.is_archived; })[0];
    if (firstConv) openThread(+firstConv.member_id);
}
scheduleListPoll();
})();
</script>
