<?php
// ============================================
// MESSAGES — SPA COMPATIBLE, single 1:1 thread with the member's
// assigned primary trainer (mirrors trainer/messages.php).
//
// Personal training only: trainer chat comes with PT sessions left (or an
// old Premium plan) — the one rule in includes/pt_packages.php, never the
// plan name. Everyone else gets no sidebar
// link / chat bubble (dashboard.php, chat_widget.php), every endpoint below
// refuses them, and the fragment renders an upgrade card instead.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/chat_helpers.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['member']);
require_once __DIR__ . '/membership_gate.php';
jcGate('page', 'Messages');

$user_id = $session->getUserId();
$db = Database::getInstance();

$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

// The page only lives inside the member SPA (dashboard.php) — a direct hit
// goes back through it so the real sidebar/topbar are used.
if (!$is_ajax) {
    header('Location: dashboard.php?page=messages');
    exit;
}

$member = $db->query("SELECT m.*, u.first_name, u.last_name, mp.features AS plan_features
                      FROM members m
                      JOIN users u ON m.user_id = u.user_id
                      LEFT JOIN membership_plans mp ON mp.plan_id = m.membership_plan_id
                      WHERE m.user_id = :user_id")
             ->bind(':user_id', $user_id)
             ->single();
$member_id = (int)$member['member_id'];

require_once '../includes/pt_packages.php';
$is_premium    = jcMemberHasTrainerAccess($member_id);   // PT sessions left, or an old Premium plan

$trainer = null;
if ($is_premium && !empty($member['primary_trainer_id'])) {
    $trainer = $db->query("SELECT t.trainer_id, t.years_experience, t.certifications,
                                   u.user_id AS trainer_user_id, u.first_name AS trainer_first_name,
                                   CONCAT(u.first_name,' ',u.last_name) AS trainer_name,
                                   u.profile_photo
                            FROM trainers t JOIN users u ON t.user_id = u.user_id
                            WHERE t.trainer_id = :tid AND t.is_active = 1")
                  ->bind(':tid', $member['primary_trainer_id'])->single() ?: null;
}
$no_chat_reason = $is_premium ? 'No trainer assigned yet.' : 'Trainer messaging comes with a PT package.';
// Refusals carry chat_allowed:false so an already-open chat bubble
// (chat_widget.php) can tell "not allowed any more" — e.g. the plan was
// downgraded or the trainer unassigned mid-session — from a network blip,
// and remove itself instead of showing a dead chat box.

function getProfilePhotoUrl($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}

function msg_get_conversation($db, $member_id, $trainer_id) {
    $db->query("INSERT IGNORE INTO conversations (member_id, trainer_id) VALUES (:mid, :tid)")
       ->bind(':mid', $member_id)->bind(':tid', $trainer_id)->execute();
    return $db->query("SELECT conversation_id FROM conversations WHERE member_id=:mid AND trainer_id=:tid")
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
            'emoji'    => $r['emoji'],
            'count'    => (int)$r['cnt'],
            'reacted'  => (bool)$r['mine'],
        ];
    }
    foreach ($messages as &$m) {
        $m['reactions'] = $byMsg[$m['message_id']] ?? [];
    }
    unset($m);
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

// attachment_path is either a local relative path (uploads, or reused from
// chat history) or — since GIPHY picks are stored as-is, never re-hosted —
// a full external https:// URL. Only the local case needs the app's path prefix.
function msg_attachment_url($path) {
    if (!$path) return null;
    return preg_match('#^https?://#i', $path) ? $path : BASE_PATH . '/' . $path;
}

// ── AJAX actions ─────────────────────────────────────────────────────────
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    if (!$trainer) {
        echo json_encode(['success' => false, 'chat_allowed' => false, 'message' => $no_chat_reason]);
        exit;
    }
    $trainer_id      = (int)$trainer['trainer_id'];
    $trainer_user_id = (int)$trainer['trainer_user_id'];

    switch ($_GET['action']) {
        case 'get_messages':
            $after_id = (int)($_GET['after_id'] ?? 0);
            $cid = msg_get_conversation($db, $member_id, $trainer_id);

            $db->query("UPDATE chat_messages SET is_read=1, read_at=NOW()
                        WHERE conversation_id=:cid AND sender_user_id != :uid AND is_read=0")
               ->bind(':cid', $cid)->bind(':uid', $user_id)->execute();

            // The newest 200 on open (not the oldest 200), everything newer while polling.
            $cols = "message_id, sender_user_id, body, attachment_path, attachment_name, attachment_size, reply_to_id, is_read, read_at, created_at";
            if ($after_id > 0) {
                $messages = $db->query("SELECT $cols FROM chat_messages WHERE conversation_id = :cid AND message_id > :aid ORDER BY message_id ASC")
                               ->bind(':cid', $cid)->bind(':aid', $after_id)->resultSet();
            } else {
                $messages = array_reverse($db->query("SELECT $cols FROM chat_messages WHERE conversation_id = :cid ORDER BY message_id DESC LIMIT 200")
                                             ->bind(':cid', $cid)->resultSet() ?: []);
            }
            // attachment_kind/_name/_size + reply quotes: the trainer can send
            // documents and replies (includes/chat_helpers.php).
            $messages = array_map('chat_decorate_message', $messages ?: []);
            chat_attach_replies($messages, $db, $cid);
            msg_attach_reactions($messages, $db, $user_id);

            $colorRow = $db->query("SELECT member_color FROM conversations WHERE conversation_id = :cid")
                            ->bind(':cid', $cid)->single();

            // Newest of MY messages the trainer has read — lets an incremental
            // (after_id) poll flip "Sent" to "Seen" on messages it already has.
            $seenRow = $db->query("SELECT message_id, read_at FROM chat_messages
                                   WHERE conversation_id = :cid AND sender_user_id = :uid AND is_read = 1
                                   ORDER BY message_id DESC LIMIT 1")
                          ->bind(':cid', $cid)->bind(':uid', $user_id)->single();

            echo json_encode([
                'success'         => true,
                'conversation_id' => (int)$cid,
                'my_user_id'      => (int)$user_id,
                'color'           => $colorRow['member_color'] ?? null,
                'seen_upto'       => (int)($seenRow['message_id'] ?? 0),
                'seen_at'         => $seenRow['read_at'] ?? null,
                'messages'        => $messages ?: [],
            ]);
            break;

        case 'get_count':
            $row = $db->query("
                SELECT COUNT(*) AS c FROM chat_messages cm
                JOIN conversations c ON c.conversation_id = cm.conversation_id
                WHERE c.member_id = :mid AND c.trainer_id = :tid AND cm.sender_user_id != :uid AND cm.is_read = 0
            ")->bind(':mid', $member_id)->bind(':tid', $trainer_id)->bind(':uid', $user_id)->single();
            echo json_encode(['success' => true, 'count' => (int)($row['c'] ?? 0)]);
            break;

        case 'list_gifs':
            // Shared GIF library — every .gif anyone has ever sent through
            // the chat, so it can be tapped and re-sent without re-uploading.
            // No external GIF service; entirely self-hosted from real usage.
            $rows = $db->query("
                SELECT attachment_path, MAX(created_at) AS last_used
                FROM chat_messages
                WHERE attachment_path LIKE '%.gif'
                GROUP BY attachment_path
                ORDER BY last_used DESC
                LIMIT 40
            ")->resultSet();
            $gifs = array_map(function($r) { return msg_attachment_url($r['attachment_path']); }, $rows ?: []);
            echo json_encode(['success' => true, 'gifs' => $gifs]);
            break;

        case 'gif_search':
            // Live GIPHY GIF search, proxied — the API key never reaches the
            // browser. Falls back to the "recently shared" grid above if no
            // key is configured. Search-only (no trending): GIPHY's terms
            // require Trending specifically be called client-side, which
            // would mean exposing the API key in JS — simpler and safer to
            // just require a query.
            if (GIPHY_API_KEY === '') { echo json_encode(['success' => false, 'message' => 'GIF search not configured']); break; }

            $q = trim($_GET['q'] ?? '');
            if ($q === '') { echo json_encode(['success' => true, 'gifs' => []]); break; }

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

            if (!$ok) { echo json_encode(['success' => false, 'message' => 'GIF search failed']); break; }

            $data    = json_decode($resp, true);
            $results = [];
            foreach (($data['data'] ?? []) as $r) {
                $full    = $r['images']['fixed_height']['url']       ?? null;
                $preview = $r['images']['fixed_height_small']['url'] ?? $full;
                if ($full) $results[] = ['url' => $full, 'preview' => $preview];
            }
            echo json_encode(['success' => true, 'gifs' => $results]);
            break;

        default:
            echo json_encode(['success' => false]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send') {
    header('Content-Type: application/json');

    if (!$trainer) {
        echo json_encode(['success' => false, 'chat_allowed' => false, 'message' => $no_chat_reason]);
        exit;
    }
    $trainer_id      = (int)$trainer['trainer_id'];
    $trainer_user_id = (int)$trainer['trainer_user_id'];

    $body = trim(strip_tags($_POST['body'] ?? ''));
    if (mb_strlen($body) > 2000) $body = mb_substr($body, 0, 2000);

    // Re-sending a GIF already in the shared library — validate the path is
    // one that was actually sent before (prevents pointing this at an
    // arbitrary server file) rather than trusting the client's string.
    $attachment_path = null;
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
        list($attachment_path, $upload_error) = msg_handle_upload($_FILES['photo'] ?? null);
    }
    if ($upload_error) { echo json_encode(['success' => false, 'message' => $upload_error]); exit; }

    if ($body === '' && !$attachment_path) { echo json_encode(['success' => false, 'message' => 'Message is empty.']); exit; }

    try {
        $db->beginTransaction();

        $cid = msg_get_conversation($db, $member_id, $trainer_id);

        $db->query("INSERT INTO chat_messages (conversation_id, sender_user_id, body, attachment_path) VALUES (:cid, :uid, :body, :att)")
           ->bind(':cid', $cid)->bind(':uid', $user_id)->bind(':body', $body)->bind(':att', $attachment_path)->execute();
        $message_id = $db->lastInsertId();

        $db->query("UPDATE conversations SET updated_at = NOW() WHERE conversation_id = :cid")
           ->bind(':cid', $cid)->execute();

        // A trainer who muted this chat (trainer/messages.php) still sees the
        // unread count, just no bell notification.
        $muted = $db->query("SELECT trainer_muted FROM conversations WHERE conversation_id = :cid")
                    ->bind(':cid', $cid)->single();
        if (empty($muted['trainer_muted'])) {
            $db->query("INSERT INTO notifications
                        (user_id, notification_type, subject, message, reference_type, reference_id, status, created_at)
                        VALUES (:uid, 'In-App', :subject, :message, 'chat_message', :cid, '', NOW())")
               ->bind(':uid', $trainer_user_id)
               ->bind(':subject', '💬 New message from ' . $member['first_name'])
               ->bind(':message', chat_preview_text($body, $attachment_path))
               ->bind(':cid', $cid)
               ->execute();
        }

        $db->commit();

        echo json_encode(['success' => true, 'message' => [
            'message_id'     => (int)$message_id,
            'sender_user_id' => (int)$user_id,
            'body'           => $body,
            'attachment_url' => msg_attachment_url($attachment_path),
            'attachment_kind'=> chat_attachment_kind($attachment_path),
            'reply_to'       => null,
            'is_read'        => 0,
            'reactions'      => [],
            'created_at'     => date('Y-m-d H:i:s'),
        ]]);
    } catch (Exception $e) {
        $db->rollback();
        echo json_encode(['success' => false, 'message' => 'Failed to send.']);
    }
    exit;
}

// ── AJAX: color / reactions ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['set_color', 'react', 'unreact'])) {
    header('Content-Type: application/json');

    if (!$trainer) {
        echo json_encode(['success' => false, 'chat_allowed' => false, 'message' => $no_chat_reason]);
        exit;
    }
    $trainer_id = (int)$trainer['trainer_id'];
    $action     = $_POST['action'];

    if ($action === 'set_color') {
        $allowed = ['red','blue','purple','green','orange','pink','teal'];
        $color = in_array($_POST['color'] ?? '', $allowed) ? $_POST['color'] : null;
        $cid = msg_get_conversation($db, $member_id, $trainer_id);
        $db->query("UPDATE conversations SET member_color = :c WHERE conversation_id = :cid")
           ->bind(':c', $color)->bind(':cid', $cid)->execute();
        echo json_encode(['success' => true, 'color' => $color]);
        exit;
    }

    // react / unreact — the message must belong to this member's own
    // conversation with their trainer (no reacting on other people's chats).
    $message_id = (int)($_POST['message_id'] ?? 0);
    $cid = msg_get_conversation($db, $member_id, $trainer_id);
    $owned = $db->query("SELECT 1 FROM chat_messages WHERE message_id = :mid AND conversation_id = :cid")
                ->bind(':mid', $message_id)->bind(':cid', $cid)->single();
    if (!$owned) { echo json_encode(['success' => false, 'message' => 'Message not found.']); exit; }

    if ($action === 'react') {
        $emoji = trim($_POST['emoji'] ?? '');
        if ($emoji === '' || mb_strlen($emoji) > 8) { echo json_encode(['success' => false]); exit; }
        $db->query("INSERT INTO chat_message_reactions (message_id, user_id, emoji) VALUES (:mid, :uid, :e)
                    ON DUPLICATE KEY UPDATE emoji = VALUES(emoji)")
           ->bind(':mid', $message_id)->bind(':uid', $user_id)->bind(':e', $emoji)->execute();
    } else {
        $db->query("DELETE FROM chat_message_reactions WHERE message_id = :mid AND user_id = :uid")
           ->bind(':mid', $message_id)->bind(':uid', $user_id)->execute();
    }
    echo json_encode(['success' => true]);
    exit;
}

function h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

// ── Fragment data (trainer side panel) ─────────────────────────────────
$next_session = null; $sessions_together = 0; $certs = []; $trainerPhotoUrl = '';
if ($trainer) {
    $trainerPhotoUrl = getProfilePhotoUrl($trainer['profile_photo'] ?? '');
    $next_session = $db->query("SELECT session_date, start_time, session_type FROM sessions
                                WHERE member_id = :mid AND status IN ('Scheduled','Confirmed')
                                  AND (session_date > CURDATE() OR (session_date = CURDATE() AND start_time >= CURTIME()))
                                ORDER BY session_date, start_time LIMIT 1")
                      ->bind(':mid', $member_id)->single() ?: null;
    $sessions_together = (int)$db->query("SELECT COUNT(*) AS c FROM sessions
                                           WHERE member_id = :mid AND trainer_id = :tid AND status = 'Completed'")
                                 ->bind(':mid', $member_id)->bind(':tid', $trainer['trainer_id'])
                                 ->single()['c'];
    $certs = array_values(array_filter(array_map('trim', explode(',', (string)($trainer['certifications'] ?? '')))));
}
$trainerInitials = $trainer ? strtoupper(substr($trainer['trainer_name'], 0, 1)) : '';
$trainerAvatarInner = $trainer
    ? ($trainerPhotoUrl ? '<img src="' . h($trainerPhotoUrl) . '" alt="">' : h($trainerInitials))
    : '';
$years = $trainer ? (int)($trainer['years_experience'] ?? 0) : 0;
?>

<?php if (!$is_premium): ?>
<!-- ═════════ Basic plan — upgrade card ═════════ -->
<div class="mxl">
    <div class="mxl-card">
        <div class="mxl-art" aria-hidden="true">
            <div class="mxl-bub mxl-bub-a"><span></span><span></span></div>
            <div class="mxl-bub mxl-bub-b"><span></span></div>
            <div class="mxl-lock"><i class="fas fa-lock"></i></div>
        </div>
        <span class="mxl-chip"><i class="fas fa-dumbbell"></i> Personal training</span>
        <h3>Chat 1-on-1 with your personal trainer</h3>
        <p>Messaging comes with a PT package — you're paired with a coach from your branch.</p>
        <ul class="mxl-list">
            <li><i class="fas fa-check"></i>A direct line to your own trainer</li>
            <li><i class="fas fa-check"></i>Share progress photos and ask about form</li>
            <li><i class="fas fa-check"></i>Plan and adjust your sessions together</li>
        </ul>
        <button type="button" class="mxl-btn" onclick="loadContent('payments.php?pt=1','My Payments')">
            <i class="fas fa-dumbbell"></i> See PT packages
        </button>
    </div>
</div>

<?php elseif (!$trainer): ?>
<!-- ═════════ Premium, trainer not matched yet ═════════ -->
<div class="mxl">
    <div class="mxl-card">
        <div class="mxl-wait" aria-hidden="true"><i class="fas fa-hourglass-half"></i></div>
        <h3>Your trainer is being matched</h3>
        <p>As soon as a personal trainer is assigned to you, your chat opens up right here. We'll notify you.</p>
    </div>
</div>

<?php else: ?>
<!-- ═════════ Chat ═════════ -->
<div class="mx" id="msgWrap">
    <section class="mx-chat" aria-label="Conversation with your trainer">
        <header class="mx-head">
            <button type="button" class="mx-person" id="msgPersonBtn" title="Trainer details">
                <span class="mx-av mx-av-md"><?= $trainerAvatarInner ?></span>
                <span class="mx-person-txt">
                    <span class="mx-person-name" id="msgHeaderName" data-real-name="<?= h($trainer['trainer_name']) ?>"><?= h($trainer['trainer_name']) ?></span>
                    <span class="mx-person-sub"><i class="fas fa-dumbbell"></i> Your personal trainer</span>
                </span>
            </button>
            <button type="button" class="mx-hbtn" id="msgInfoBtn" title="Trainer details" aria-controls="msgSide" aria-expanded="true">
                <i class="fas fa-circle-info"></i>
            </button>
        </header>

        <div class="mx-scroll" id="msgBubbles" aria-live="polite">
            <div class="mx-loading"><span></span><span></span><span></span></div>
        </div>

        <div class="mx-bottom">
            <div class="mx-picker" id="msgPicker" role="dialog" aria-label="Emoji and GIFs">
                <div class="mx-picker-tabs">
                    <button type="button" class="mx-picker-tab active" id="msgTabEmoji"><i class="far fa-face-smile"></i> Emoji</button>
                    <button type="button" class="mx-picker-tab" id="msgTabGif"><i class="fas fa-film"></i> GIFs</button>
                </div>
                <div class="mx-emoji-panel" id="msgEmojiPanel"></div>
                <div class="mx-gif-panel" id="msgGifPanel" style="display:none;">
                    <div class="mx-gif-search" id="msgGifSearchWrap" style="display:none;">
                        <i class="fas fa-magnifying-glass"></i>
                        <input type="text" id="msgGifSearchInput" placeholder="Search GIFs" autocomplete="off">
                    </div>
                    <div class="mx-gif-grid" id="msgGifGrid"></div>
                </div>
            </div>

            <div class="mx-staged" id="msgStaged" hidden>
                <img id="msgStagedImg" src="" alt="Attachment preview">
                <div class="mx-staged-txt"><strong>Photo attached</strong><small>Sends with your message</small></div>
                <button type="button" id="msgStagedRemove" title="Remove photo"><i class="fas fa-xmark"></i></button>
            </div>

            <div class="mx-error" id="msgError" hidden></div>

            <div class="mx-composer">
                <button type="button" class="mx-cbtn" id="msgPhotoBtn" title="Send a photo"><i class="far fa-image"></i></button>
                <div class="mx-field">
                    <textarea id="msgInput" rows="1" maxlength="2000" placeholder="Message <?= h($trainer['trainer_first_name']) ?>…" aria-label="Message"></textarea>
                    <button type="button" class="mx-fbtn mx-fbtn-gif" id="msgGifBtn" title="GIFs">GIF</button>
                    <button type="button" class="mx-fbtn" id="msgEmojiBtn" title="Emoji"><i class="far fa-face-smile"></i></button>
                </div>
                <button type="button" class="mx-send" id="msgSendBtn" title="Send" disabled><i class="fas fa-paper-plane"></i></button>
                <input type="file" id="msgFileInput" accept="image/png,image/jpeg,image/webp,image/gif" hidden>
                <input type="file" id="msgGifInput" accept="image/gif" hidden>
            </div>
        </div>

        <div class="mx-drop" id="msgDrop" aria-hidden="true"><i class="far fa-image"></i><span>Drop a photo to attach</span></div>
    </section>

    <div class="mx-side-scrim" id="msgSideScrim"></div>
    <aside class="mx-side" id="msgSide" aria-label="Trainer details">
        <button type="button" class="mx-side-close" id="msgSideClose" title="Close"><i class="fas fa-xmark"></i></button>
        <div class="mx-side-hero">
            <span class="mx-av mx-av-xl"><?= $trainerAvatarInner ?></span>
            <div class="mx-side-name"><?= h($trainer['trainer_name']) ?></div>
            <div class="mx-side-role">Personal trainer</div>
        </div>

        <div class="mx-stats">
            <div class="mx-stat"><b><?= $years ?: '—' ?></b><span><?= $years === 1 ? 'year' : 'years' ?> exp.</span></div>
            <div class="mx-stat"><b><?= $sessions_together ?></b><span>sessions together</span></div>
        </div>

        <div class="mx-side-sec">
            <div class="mx-side-label">Next session</div>
            <?php if ($next_session): $ns = strtotime($next_session['session_date']); ?>
                <div class="mx-next">
                    <div class="mx-next-cal"><span><?= date('M', $ns) ?></span><b><?= date('j', $ns) ?></b></div>
                    <div class="mx-next-txt">
                        <strong><?= date('l', $ns) ?> · <?= date('g:i A', strtotime($next_session['start_time'])) ?></strong>
                        <small><?= h($next_session['session_type'] ?: 'Training session') ?></small>
                    </div>
                </div>
            <?php else: ?>
                <div class="mx-next mx-next-empty">
                    <div class="mx-next-cal"><i class="far fa-calendar"></i></div>
                    <div class="mx-next-txt"><strong>Nothing scheduled</strong><small>Ask your trainer to book one</small></div>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($certs): ?>
        <div class="mx-side-sec">
            <div class="mx-side-label">Certifications</div>
            <div class="mx-certs">
                <?php foreach ($certs as $c): ?><span><i class="fas fa-certificate"></i><?= h($c) ?></span><?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="mx-side-sec">
            <div class="mx-side-label">Customize</div>
            <div class="mx-setting">
                <div class="mx-setting-k"><i class="fas fa-signature"></i>Nickname</div>
                <button type="button" class="mx-nick" id="msgNickBtn" title="Set a nickname">
                    <span id="msgNickVal">Add</span><i class="fas fa-pen"></i>
                </button>
            </div>
            <div class="mx-setting mx-setting-col">
                <div class="mx-setting-k"><i class="fas fa-palette"></i>Chat color</div>
                <div class="mx-swatches" id="msgColorSwatches"></div>
            </div>
        </div>

        <button type="button" class="mx-side-cta" onclick="loadContent('my_schedule.php','My Schedule')">
            <i class="fas fa-calendar-check"></i> View my sessions
        </button>
    </aside>

    <div class="mx-lightbox" id="msgLightbox" hidden>
        <button type="button" class="mx-lightbox-x" title="Close"><i class="fas fa-xmark"></i></button>
        <img id="msgLightboxImg" src="" alt="">
    </div>
</div>
<?php endif; ?>

<style>
/* ════════════════════════════════════════════════════════════
   Locked / waiting states
════════════════════════════════════════════════════════════ */
.mxl { display: flex; justify-content: center; padding: var(--jc-space-6) 0; }
.mxl-card {
    width: 100%; max-width: 520px; text-align: center;
    background: var(--surface); border: 1px solid var(--border); border-radius: 24px;
    padding: 40px 32px 32px; box-shadow: var(--shadow-sm);
    background-image: radial-gradient(120% 60% at 50% 0%, var(--red-soft) 0%, transparent 60%);
}
.mxl-art { position: relative; width: 150px; height: 108px; margin: 0 auto 22px; }
.mxl-bub { position: absolute; border-radius: 18px; display: flex; flex-direction: column; justify-content: center; gap: 7px; padding: 0 16px; }
.mxl-bub span { display: block; height: 7px; border-radius: 4px; }
.mxl-bub-a { left: 0; top: 0; width: 104px; height: 56px; background: var(--surface-2); border-bottom-left-radius: 6px; }
.mxl-bub-a span { background: var(--border-strong, #d0d0d8); }
.mxl-bub-a span:last-child { width: 60%; }
.mxl-bub-b { right: 0; bottom: 0; width: 92px; height: 44px; background: linear-gradient(135deg, var(--red), var(--red-light, #ff6b7a)); border-bottom-right-radius: 6px; box-shadow: var(--shadow-red); }
.mxl-bub-b span { background: rgba(255,255,255,.55); }
.mxl-lock {
    position: absolute; left: 50%; top: 50%; transform: translate(-50%, -30%);
    width: 42px; height: 42px; border-radius: 50%; background: var(--surface); color: #b7791f;
    display: flex; align-items: center; justify-content: center; font-size: 16px;
    box-shadow: 0 6px 18px rgba(0,0,0,.14); border: 1px solid var(--border);
}
.mxl-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px;
    background: linear-gradient(135deg, #fff4d6, #ffe7a8); color: #8a5a00; font-size: 11.5px; font-weight: 700; letter-spacing: .02em;
}
[data-theme="dark"] .mxl-chip { background: rgba(245, 180, 40, .16); color: #f6c453; }
.mxl-card h3 { font-size: var(--jc-fs-h2, 21px); font-weight: 800; color: var(--text); margin: 14px 0 8px; letter-spacing: -.01em; }
.mxl-card > p { font-size: 13.5px; color: var(--text-muted); max-width: 380px; margin: 0 auto 20px; line-height: 1.6; }
.mxl-list { list-style: none; padding: 0; margin: 0 auto 24px; display: inline-flex; flex-direction: column; gap: 9px; text-align: left; }
.mxl-list li { display: flex; align-items: center; gap: 10px; font-size: 13.5px; color: var(--text-2, var(--text)); }
.mxl-list i { width: 20px; height: 20px; border-radius: 50%; background: var(--red-soft); color: var(--red); font-size: 9.5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.mxl-btn {
    display: inline-flex; align-items: center; gap: 8px; border: none; cursor: pointer;
    background: linear-gradient(135deg, var(--red), var(--red-dark)); color: #fff;
    font-size: 14px; font-weight: 700; padding: 12px 26px; border-radius: 999px; box-shadow: var(--shadow-red);
    transition: transform .15s ease, box-shadow .15s ease;
}
.mxl-btn:hover { transform: translateY(-1px); box-shadow: 0 8px 22px rgba(220,53,69,.32); }
.mxl-wait {
    width: 64px; height: 64px; margin: 0 auto 6px; border-radius: 20px; background: #fff4d6; color: #b7791f;
    display: flex; align-items: center; justify-content: center; font-size: 24px;
}
[data-theme="dark"] .mxl-wait { background: rgba(245, 180, 40, .14); color: #f6c453; }

/* ════════════════════════════════════════════════════════════
   Chat shell
════════════════════════════════════════════════════════════ */
.mx {
    --chat-accent: var(--red); --chat-accent-dark: var(--red-dark);
    --mx-side-w: 320px;
    position: relative; display: grid; grid-template-columns: minmax(0, 1fr) var(--mx-side-w);
    height: calc(100vh - 170px); min-height: 460px;
    background: var(--surface); border: 1px solid var(--border); border-radius: 22px;
    box-shadow: var(--shadow-sm); overflow: hidden;
    transition: grid-template-columns .25s ease;
}
.mx.side-collapsed { grid-template-columns: minmax(0, 1fr) 0; }
.mx-chat { position: relative; display: flex; flex-direction: column; min-width: 0; min-height: 0; }

/* Avatars */
.mx-av {
    border-radius: 50%; flex-shrink: 0; overflow: hidden; display: inline-flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--chat-accent), var(--chat-accent-dark)); color: #fff; font-weight: 700;
}
.mx-av img { width: 100%; height: 100%; object-fit: cover; }
.mx-av-sm { width: 28px; height: 28px; font-size: 11px; }
.mx-av-md { width: 42px; height: 42px; font-size: 15px; }
.mx-av-lg { width: 76px; height: 76px; font-size: 26px; }
.mx-av-xl { width: 88px; height: 88px; font-size: 30px; }

/* Header */
.mx-head {
    display: flex; align-items: center; gap: var(--jc-space-3); padding: 14px 18px 14px 14px;
    border-bottom: 1px solid var(--border); flex-shrink: 0;
    background: color-mix(in srgb, var(--surface) 88%, transparent); backdrop-filter: blur(8px);
}
.mx-person {
    flex: 1; min-width: 0; display: flex; align-items: center; gap: 12px; text-align: left;
    border: none; background: none; padding: 4px 8px 4px 4px; border-radius: 14px; cursor: pointer; color: inherit;
    transition: background .15s;
}
.mx-person:hover { background: var(--surface-2); }
.mx-person-txt { display: flex; flex-direction: column; min-width: 0; line-height: 1.3; }
.mx-person-name { font-size: 15px; font-weight: 700; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mx-person-sub { font-size: var(--jc-fs-meta, 12px); color: var(--text-muted); display: inline-flex; align-items: center; gap: 5px; }
.mx-person-sub i { color: #d69e2e; font-size: 10px; }
.mx-hbtn {
    width: 38px; height: 38px; border-radius: 12px; border: 1px solid var(--border); background: var(--surface);
    color: var(--text-muted); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 15px;
    transition: background .15s, color .15s, border-color .15s; flex-shrink: 0;
}
.mx-hbtn[aria-expanded="true"] { color: var(--text); background: var(--surface-2); }
.mx-hbtn:hover { color: var(--chat-accent); border-color: color-mix(in srgb, var(--chat-accent) 35%, var(--border)); background: color-mix(in srgb, var(--chat-accent) 8%, var(--surface)); }

/* Thread */
.mx-scroll {
    flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain;
    padding: 8px 22px 16px; display: flex; flex-direction: column;
}
.mx-scroll::-webkit-scrollbar { width: 6px; }
.mx-scroll::-webkit-scrollbar-thumb { background: var(--border); border-radius: 10px; }
.mx-loading { margin: auto; display: flex; gap: 6px; }
.mx-loading span { width: 8px; height: 8px; border-radius: 50%; background: var(--text-light); animation: mx-dot 1s infinite ease-in-out; }
.mx-loading span:nth-child(2) { animation-delay: .15s; }
.mx-loading span:nth-child(3) { animation-delay: .3s; }
@keyframes mx-dot { 0%, 80%, 100% { opacity: .3; transform: scale(.8); } 40% { opacity: 1; transform: scale(1); } }

.mx-day { display: flex; align-items: center; gap: 12px; margin: 22px 0 8px; }
.mx-day::before, .mx-day::after { content: ''; flex: 1; height: 1px; background: var(--border); }
.mx-day span { font-size: 11px; font-weight: 600; color: var(--text-muted); letter-spacing: .03em; }

.mx-row { display: flex; margin-top: 2px; }
.mx-row.start, .mx-row.solo { margin-top: 12px; }
.mx-row.mine { justify-content: flex-end; }
.mx-col { display: flex; flex-direction: column; max-width: min(600px, 76%); min-width: 0; }
.mx-row.mine .mx-col { align-items: flex-end; }
.mx-row.theirs .mx-col { align-items: flex-start; }

.mx-bwrap { position: relative; display: flex; align-items: center; gap: 6px; max-width: 100%; }
.mx-row.mine .mx-bwrap { flex-direction: row-reverse; }
.mx-av-slot { width: 28px; flex-shrink: 0; align-self: flex-end; display: flex; margin-right: 2px; }
.mx-row.theirs .mx-reactions, .mx-row.theirs .mx-meta { margin-left: 36px; }
.mx-row.theirs .mx-react-bar { left: 36px; }

.mx-bubble {
    padding: 9px 14px; border-radius: 20px; font-size: 14px; line-height: 1.5;
    white-space: pre-wrap; word-break: break-word; min-width: 0;
}
.mx-row.theirs .mx-bubble { background: var(--surface-2); color: var(--text); }
.mx-row.mine .mx-bubble { background: var(--chat-accent); color: #fff; }
/* Grouped corners — a run of messages reads as one block */
.mx-row.mine.start .mx-bubble  { border-bottom-right-radius: 6px; }
.mx-row.mine.mid .mx-bubble    { border-top-right-radius: 6px; border-bottom-right-radius: 6px; }
.mx-row.mine.end .mx-bubble    { border-top-right-radius: 6px; }
.mx-row.theirs.start .mx-bubble { border-bottom-left-radius: 6px; }
.mx-row.theirs.mid .mx-bubble   { border-top-left-radius: 6px; border-bottom-left-radius: 6px; }
.mx-row.theirs.end .mx-bubble   { border-top-left-radius: 6px; }

.mx-bubble.img-only { padding: 0; background: transparent !important; }
.mx-img {
    display: block; max-width: min(280px, 100%); max-height: 320px; border-radius: 16px; cursor: zoom-in;
    background: var(--surface-2); border: 1px solid var(--border);
}
.mx-bubble:not(.img-only) .mx-img { border: none; border-radius: 12px; margin-top: 3px; }
.mx-bubble-text.has-img { margin-top: 8px; }

/* Documents from the trainer (PDF plans, spreadsheets…) */
.mx-file { display: flex; align-items: center; gap: 11px; min-width: 210px; max-width: 300px; margin: 1px -4px; color: inherit; text-decoration: none !important; white-space: normal; }
.mx-file-ico {
    width: 38px; height: 44px; border-radius: 9px; flex-shrink: 0; display: flex; flex-direction: column;
    align-items: center; justify-content: center; gap: 1px; color: #fff; font-size: 15px;
}
.mx-file-ico small { font-size: 8px; font-weight: 800; letter-spacing: .04em; line-height: 1; }
.mx-file-ico.ft-pdf { background: #e5484d; } .mx-file-ico.ft-doc { background: #2563eb; } .mx-file-ico.ft-xls { background: #16a34a; }
.mx-file-ico.ft-ppt { background: #ea580c; } .mx-file-ico.ft-txt { background: #64748b; }
.mx-row.mine .mx-file-ico { box-shadow: 0 0 0 2px rgba(255,255,255,.35); }
.mx-file-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.35; }
.mx-file-txt b { font-size: 13.5px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mx-file-txt small { font-size: 11.5px; opacity: .75; }
.mx-file-dl { width: 30px; height: 30px; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 12px; background: var(--surface); color: var(--text-muted); }
.mx-row.mine .mx-file-dl { background: rgba(255,255,255,.2); color: #fff; }
/* Reply quote above a bubble */
.mx-quote-wrap { display: flex; flex-direction: column; max-width: 100%; min-width: 0; margin-bottom: -12px; }
.mx-row.theirs .mx-quote-wrap { margin-left: 36px; align-items: flex-start; }
.mx-row.mine .mx-quote-wrap { align-items: flex-end; }
.mx-quote-label { font-size: 11.5px; color: var(--text-muted); display: inline-flex; align-items: center; gap: 5px; margin: 0 8px 3px; }
.mx-quote-label i { font-size: 10px; }
.mx-quote {
    display: flex; align-items: center; gap: 8px; max-width: 100%; min-width: 0; font-size: 13px; line-height: 1.4; color: var(--text-muted);
    background: color-mix(in srgb, var(--surface-2) 55%, var(--surface)); border: 1px solid var(--border); padding: 8px 12px 20px; border-radius: 16px;
}
.mx-quote span { overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; white-space: pre-wrap; word-break: break-word; }
.mx-quote img { width: 38px; height: 38px; border-radius: 8px; object-fit: cover; flex-shrink: 0; }
.mx-quote-wrap + .mx-bwrap { z-index: 1; }

.mx-meta { font-size: 11px; color: var(--text-light); margin: 4px 6px 0; display: inline-flex; align-items: center; gap: 5px; }
.mx-meta .mx-seen { color: var(--chat-accent); font-weight: 600; }
.mx-meta i { font-size: 10px; }

/* Reactions */
.mx-react-btn {
    width: 28px; height: 28px; border-radius: 50%; border: none; background: transparent; color: var(--text-light);
    cursor: pointer; font-size: 14px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    opacity: 0; transition: opacity .12s, background .12s, color .12s;
}
.mx-row:hover .mx-react-btn, .mx-bwrap.show-react .mx-react-btn { opacity: 1; }
.mx-react-btn:hover { background: var(--surface-2); color: var(--text-muted); }
.mx-react-bar {
    display: none; position: absolute; bottom: calc(100% + 6px); z-index: 5;
    background: var(--surface); border: 1px solid var(--border); border-radius: 999px;
    padding: 4px 6px; gap: 2px; box-shadow: var(--shadow-lg);
}
.mx-row.mine .mx-react-bar { right: 0; }
.mx-bwrap.show-react .mx-react-bar { display: flex; animation: mx-pop .16s cubic-bezier(.34,1.56,.64,1); }
.mx-react-bar button { border: none; background: none; font-size: 19px; width: 34px; height: 34px; cursor: pointer; border-radius: 50%; line-height: 1; transition: transform .12s, background .12s; }
.mx-react-bar button:hover { background: var(--surface-2); transform: scale(1.2) translateY(-2px); }
@keyframes mx-pop { from { opacity: 0; transform: scale(.85) translateY(4px); } to { opacity: 1; transform: none; } }
.mx-reactions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: -6px; position: relative; z-index: 1; padding: 0 8px; }
.mx-reaction {
    display: inline-flex; align-items: center; gap: 3px; border: 2px solid var(--surface);
    background: var(--surface-2); border-radius: 999px; padding: 1px 7px; font-size: 12px; cursor: pointer; line-height: 1.5;
    color: var(--text-muted); font-weight: 600;
}
.mx-reaction.mine { background: color-mix(in srgb, var(--chat-accent) 16%, var(--surface)); color: var(--chat-accent); }

/* Empty state */
.mx-empty { margin: auto; text-align: center; padding: 24px 12px; max-width: 460px; animation: mx-pop .3s ease both; }
.mx-empty .mx-av { box-shadow: 0 0 0 6px var(--surface), 0 0 0 8px color-mix(in srgb, var(--chat-accent) 25%, transparent); margin-bottom: 18px; }
.mx-empty h4 { font-size: 18px; font-weight: 800; color: var(--text); margin: 0 0 6px; letter-spacing: -.01em; }
.mx-empty p { font-size: 13.5px; color: var(--text-muted); margin: 0 0 20px; line-height: 1.6; }
.mx-chips { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; }
.mx-chip {
    border: 1px solid var(--border); background: var(--surface); color: var(--text-2, var(--text));
    font-size: 13px; font-weight: 500; padding: 8px 14px; border-radius: 999px; cursor: pointer;
    transition: border-color .15s, background .15s, color .15s, transform .15s;
}
.mx-chip:hover { border-color: var(--chat-accent); color: var(--chat-accent); background: color-mix(in srgb, var(--chat-accent) 6%, var(--surface)); transform: translateY(-1px); }

/* Composer */
.mx-bottom { position: relative; flex-shrink: 0; padding: 10px 16px 16px; }
.mx-composer { display: flex; align-items: flex-end; gap: 8px; }
.mx-cbtn, .mx-send {
    width: 44px; height: 44px; border-radius: 50%; border: none; flex-shrink: 0; cursor: pointer;
    display: flex; align-items: center; justify-content: center; font-size: 17px;
    transition: background .15s, color .15s, transform .12s, opacity .15s;
}
.mx-cbtn { background: var(--surface-2); color: var(--text-muted); }
.mx-cbtn:hover { background: color-mix(in srgb, var(--chat-accent) 10%, var(--surface-2)); color: var(--chat-accent); }
.mx-field {
    flex: 1; min-width: 0; display: flex; align-items: flex-end; gap: 2px;
    background: var(--surface-2); border: 1.5px solid transparent; border-radius: 24px; padding: 4px 6px 4px 16px;
    transition: border-color .15s, background .15s, box-shadow .15s;
}
.mx-field:focus-within { border-color: color-mix(in srgb, var(--chat-accent) 55%, transparent); background: var(--surface); box-shadow: 0 0 0 4px color-mix(in srgb, var(--chat-accent) 10%, transparent); }
.mx-field textarea {
    flex: 1; min-width: 0; resize: none; border: none; outline: none; background: transparent; color: var(--text);
    font: inherit; font-size: 14px; line-height: 1.45; padding: 8px 0; max-height: 140px; min-height: 36px;
}
.mx-field textarea::placeholder { color: var(--text-light); }
.mx-fbtn {
    height: 34px; min-width: 34px; border-radius: 17px; border: none; background: transparent; color: var(--text-muted);
    cursor: pointer; font-size: 17px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; margin-bottom: 1px;
    transition: background .15s, color .15s;
}
.mx-fbtn:hover, .mx-fbtn.active { background: color-mix(in srgb, var(--chat-accent) 10%, transparent); color: var(--chat-accent); }
.mx-fbtn-gif { font-size: 10.5px; font-weight: 800; letter-spacing: .04em; padding: 0 8px; }
.mx-send { background: var(--chat-accent); color: #fff; font-size: 15px; box-shadow: 0 4px 12px color-mix(in srgb, var(--chat-accent) 35%, transparent); }
.mx-send:hover:not(:disabled) { background: var(--chat-accent-dark); transform: scale(1.05); }
.mx-send:active:not(:disabled) { transform: scale(.94); }
.mx-send:disabled { background: var(--surface-2); color: var(--text-light); box-shadow: none; cursor: default; }
.mx-send i { transform: translateX(-1px); }

.mx-staged {
    display: flex; align-items: center; gap: 12px; margin: 0 52px 10px; padding: 8px 8px 8px 8px;
    background: var(--surface-2); border-radius: 16px; animation: mx-pop .18s ease both;
}
.mx-staged[hidden], .mx-error[hidden], .mx-lightbox[hidden] { display: none; }
.mx-staged img { width: 48px; height: 48px; object-fit: cover; border-radius: 11px; }
.mx-staged-txt { flex: 1; display: flex; flex-direction: column; line-height: 1.35; }
.mx-staged-txt strong { font-size: 13px; color: var(--text); }
.mx-staged-txt small { font-size: 11.5px; color: var(--text-muted); }
.mx-staged button { width: 30px; height: 30px; border-radius: 50%; border: none; background: var(--surface); color: var(--text-muted); cursor: pointer; }
.mx-staged button:hover { color: var(--red); }
.mx-error { margin: 0 52px 8px; font-size: 12px; color: var(--red); display: flex; align-items: center; gap: 6px; }

/* Picker popover */
.mx-picker {
    position: absolute; right: 16px; bottom: calc(100% - 4px); z-index: 10;
    width: min(380px, calc(100% - 32px)); background: var(--surface); border: 1px solid var(--border);
    border-radius: 18px; box-shadow: var(--shadow-lg); overflow: hidden;
    display: none; flex-direction: column;
}
.mx-picker.open { display: flex; animation: mx-pop .18s ease both; }
.mx-picker-tabs { display: flex; gap: 4px; padding: 8px; border-bottom: 1px solid var(--border); }
.mx-picker-tab {
    flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 7px 0;
    border: none; background: none; border-radius: 10px; font-size: 12.5px; font-weight: 700; color: var(--text-muted); cursor: pointer;
}
.mx-picker-tab.active { background: color-mix(in srgb, var(--chat-accent) 10%, var(--surface)); color: var(--chat-accent); }
.mx-emoji-panel emoji-picker {
    width: 100%; height: 320px; display: block; border: none;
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
.mx-gif-panel { flex-direction: column; }
.mx-gif-search { position: relative; margin: 10px 10px 0; }
.mx-gif-search i { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: var(--text-light); font-size: 12px; }
.mx-gif-search input {
    width: 100%; border: 1px solid var(--border); border-radius: 999px; padding: 8px 14px 8px 34px;
    font-size: 13px; background: var(--surface-2); color: var(--text); outline: none;
}
.mx-gif-search input:focus { border-color: var(--chat-accent); background: var(--surface); }
.mx-gif-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; padding: 10px; height: 262px; overflow-y: auto; align-content: start; }
.mx-gif-tile { border: none; padding: 0; border-radius: 10px; overflow: hidden; cursor: pointer; aspect-ratio: 1; background: var(--surface-2); transition: transform .12s; }
.mx-gif-tile:hover { transform: scale(1.03); }
.mx-gif-tile img { width: 100%; height: 100%; object-fit: cover; display: block; }
.mx-gif-add {
    border: 1.5px dashed var(--border-strong, var(--border)); border-radius: 10px; aspect-ratio: 1; background: none; cursor: pointer;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px;
    color: var(--text-muted); font-size: 11px; font-weight: 600;
}
.mx-gif-add:hover { border-color: var(--chat-accent); color: var(--chat-accent); }
.mx-gif-note { grid-column: 1 / -1; text-align: center; color: var(--text-muted); font-size: 12px; padding: 28px 8px; }

/* Drag & drop */
.mx-drop {
    position: absolute; inset: 10px; z-index: 20; border-radius: 18px; pointer-events: none;
    border: 2px dashed var(--chat-accent); background: color-mix(in srgb, var(--chat-accent) 7%, color-mix(in srgb, var(--surface) 90%, transparent));
    display: none; flex-direction: column; align-items: center; justify-content: center; gap: 8px;
    color: var(--chat-accent); font-weight: 700; font-size: 14px;
}
.mx-drop i { font-size: 28px; }
.mx.dragging .mx-drop { display: flex; }

/* ════════════════════════════════════════════════════════════
   Trainer side panel
════════════════════════════════════════════════════════════ */
.mx-side {
    position: relative; border-left: 1px solid var(--border); overflow-y: auto; overflow-x: hidden; min-width: 0;
    display: flex; flex-direction: column; gap: 18px; padding: 0 20px 20px;
    background: var(--surface);
}
.mx-side::-webkit-scrollbar { width: 0; }
.mx.side-collapsed .mx-side { visibility: hidden; }
.mx-side-close {
    display: none; position: absolute; top: 12px; right: 12px; z-index: 2;
    width: 34px; height: 34px; border-radius: 50%; border: none; background: rgba(255,255,255,.22); color: #fff; cursor: pointer;
}
.mx-side-hero {
    margin: 0 -20px; padding: 32px 20px 20px; text-align: center; position: relative;
    background:
        radial-gradient(90% 70% at 50% 0%, color-mix(in srgb, var(--chat-accent) 22%, transparent), transparent 70%),
        var(--surface);
}
.mx-side-hero .mx-av { box-shadow: 0 0 0 4px var(--surface), 0 10px 26px color-mix(in srgb, var(--chat-accent) 30%, transparent); margin-bottom: 14px; }
.mx-side-name { font-size: 17px; font-weight: 800; color: var(--text); letter-spacing: -.01em; }
.mx-side-role { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }

.mx-stats { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.mx-stat { background: var(--surface-2); border-radius: 14px; padding: 12px; text-align: center; display: flex; flex-direction: column; }
.mx-stat b { font-size: 20px; font-weight: 800; color: var(--text); line-height: 1.2; }
.mx-stat span { font-size: 11px; color: var(--text-muted); }

.mx-side-sec { display: flex; flex-direction: column; gap: 10px; }
.mx-side-label { font-size: 10.5px; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; color: var(--text-light); }

.mx-next { display: flex; align-items: center; gap: 12px; padding: 10px; border: 1px solid var(--border); border-radius: 14px; }
.mx-next-cal {
    width: 46px; height: 50px; border-radius: 11px; flex-shrink: 0; overflow: hidden; display: flex; flex-direction: column;
    align-items: center; justify-content: center; background: color-mix(in srgb, var(--chat-accent) 10%, var(--surface)); color: var(--chat-accent);
}
.mx-next-cal span { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; line-height: 1; }
.mx-next-cal b { font-size: 20px; font-weight: 800; line-height: 1.15; }
.mx-next-empty .mx-next-cal { background: var(--surface-2); color: var(--text-light); font-size: 18px; }
.mx-next-txt { display: flex; flex-direction: column; min-width: 0; line-height: 1.35; }
.mx-next-txt strong { font-size: 13.5px; color: var(--text); font-weight: 700; }
.mx-next-txt small { font-size: 12px; color: var(--text-muted); }

.mx-certs { display: flex; flex-wrap: wrap; gap: 6px; }
.mx-certs span {
    display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 500; color: var(--text-2, var(--text));
    background: var(--surface-2); border-radius: 999px; padding: 5px 11px;
}
.mx-certs i { color: #d69e2e; font-size: 10px; }

.mx-setting { display: flex; align-items: center; justify-content: space-between; gap: 10px; min-height: 34px; }
.mx-setting-col { flex-direction: column; align-items: stretch; gap: 10px; }
.mx-setting-k { font-size: 13px; color: var(--text); display: inline-flex; align-items: center; gap: 9px; font-weight: 500; }
.mx-setting-k i { width: 16px; text-align: center; color: var(--text-muted); font-size: 12px; }
.mx-nick {
    display: inline-flex; align-items: center; gap: 7px; max-width: 60%; border: none; background: none; cursor: pointer;
    font-size: 13px; color: var(--text-muted); padding: 5px 8px; border-radius: 8px;
}
.mx-nick span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mx-nick.has-value span { color: var(--text); font-weight: 600; }
.mx-nick i { font-size: 10px; }
.mx-nick:hover { background: var(--surface-2); color: var(--chat-accent); }
.mx-nick-input {
    width: 60%; font: inherit; font-size: 13px; padding: 6px 10px; border-radius: 8px; outline: none;
    border: 1.5px solid var(--chat-accent); background: var(--surface); color: var(--text);
}
.mx-swatches { display: flex; gap: 8px; flex-wrap: wrap; }
.mx-swatch {
    width: 28px; height: 28px; border-radius: 50%; border: none; cursor: pointer; padding: 0; position: relative;
    transition: transform .12s;
}
.mx-swatch:hover { transform: scale(1.1); }
.mx-swatch.active { box-shadow: 0 0 0 2px var(--surface), 0 0 0 4px currentColor; }
.mx-swatch.active::after { content: '\f00c'; font-family: 'Font Awesome 6 Free'; font-weight: 900; color: #fff; font-size: 11px; position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; }

.mx-side-cta {
    margin-top: auto; display: flex; align-items: center; justify-content: center; gap: 8px;
    border: 1px solid var(--border); background: var(--surface); color: var(--text); cursor: pointer;
    font-size: 13.5px; font-weight: 600; padding: 11px; border-radius: 14px; transition: border-color .15s, color .15s, background .15s;
}
.mx-side-cta:hover { border-color: var(--chat-accent); color: var(--chat-accent); background: color-mix(in srgb, var(--chat-accent) 5%, var(--surface)); }
.mx-side-scrim { display: none; }

/* Lightbox */
.mx-lightbox {
    position: fixed; inset: 0; z-index: 3000; background: rgba(10,10,14,.86); backdrop-filter: blur(4px);
    display: flex; align-items: center; justify-content: center; padding: 32px; cursor: zoom-out; animation: mx-pop .18s ease both;
}
.mx-lightbox img { max-width: 100%; max-height: 100%; border-radius: 12px; box-shadow: 0 20px 60px rgba(0,0,0,.5); }
.mx-lightbox-x {
    position: absolute; top: 18px; right: 18px; width: 42px; height: 42px; border-radius: 50%; border: none;
    background: rgba(255,255,255,.14); color: #fff; font-size: 17px; cursor: pointer;
}
.mx-lightbox-x:hover { background: rgba(255,255,255,.26); }

/* Floating chat bubble is redundant (and covers Send) while this page is open */
body:has(#msgWrap) .jcw-wrap { display: none !important; }

/* ── Narrower screens: side panel becomes a slide-over ── */
@media (max-width: 1279px) {
    .mx, .mx.side-collapsed { grid-template-columns: minmax(0, 1fr); }
    .mx-side {
        position: absolute; top: 0; right: 0; bottom: 0; width: min(var(--mx-side-w), 100%); z-index: 30;
        transform: translateX(100%); visibility: hidden; transition: transform .25s ease, visibility .25s;
        box-shadow: -12px 0 32px rgba(0,0,0,.12);
    }
    .mx.side-open .mx-side { transform: none; visibility: visible; }
    .mx-side-scrim { display: block; position: absolute; inset: 0; z-index: 25; background: rgba(0,0,0,.25); opacity: 0; pointer-events: none; transition: opacity .2s; }
    .mx.side-open .mx-side-scrim { opacity: 1; pointer-events: auto; }
    .mx-side-close { display: flex; align-items: center; justify-content: center; background: var(--surface-2); color: var(--text-muted); }
}
@media (max-width: 576px) {
    .mx { border-radius: 18px; }
    .mx-head { padding: 10px 10px 10px 8px; }
    .mx-scroll { padding: 6px 12px 12px; }
    .mx-col { max-width: 82%; }
    .mx-bottom { padding: 8px 10px 10px; }
    .mx-cbtn { width: 40px; height: 40px; }
    .mx-send { width: 40px; height: 40px; }
    .mx-staged, .mx-error { margin-left: 0; margin-right: 0; }
    .mx-react-btn { display: none; }
    .mxl-card { padding: 32px 20px 24px; }
}
</style>

<?php if ($trainer): ?>
<script>
(function() {
    // This fragment is re-fetched every time the SPA navigates back to
    // Messages — tear down whatever a previous visit left running first
    // (poll loop, window/document listeners) so nothing stacks up.
    if (window._msgMemberPollTimer) { clearTimeout(window._msgMemberPollTimer); window._msgMemberPollTimer = null; }
    if (window._msgMemberCleanup) { window._msgMemberCleanup(); window._msgMemberCleanup = null; }

    var wrapEl = document.getElementById('msgWrap');
    if (!wrapEl) return;

    var MY_UID        = <?= (int)$user_id ?>;
    var TRAINER_ID    = <?= (int)$trainer['trainer_id'] ?>;
    var TRAINER_FIRST = <?= json_encode($trainer['trainer_first_name']) ?>;
    var TRAINER_AV    = <?= json_encode($trainerAvatarInner) ?>;
    var GIPHY_ENABLED = <?= GIPHY_API_KEY !== '' ? 'true' : 'false' ?>;
    var QUICK_REACTIONS = ['👍','❤️','😂','😮','😢','🙏'];
    var STARTERS = ['👋 Hi coach!', '📅 Can we move my next session?', '🏋️ Quick question about my workout', '🥗 Any nutrition tips for me?'];
    var GROUP_GAP_MS = 5 * 60 * 1000;
    var AJAX = { 'X-Requested-With': 'XMLHttpRequest' };

    var lastMessageId = 0;
    var allMessages   = [];
    var stagedFile    = null;

    var bubblesEl = document.getElementById('msgBubbles');
    var input     = document.getElementById('msgInput');
    var sendBtn   = document.getElementById('msgSendBtn');
    var picker    = document.getElementById('msgPicker');
    var sideEl    = document.getElementById('msgSide');
    var infoBtn   = document.getElementById('msgInfoBtn');

    function esc(s) {
        return (s == null ? '' : String(s)).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function alive() { return document.body.contains(wrapEl); }
    function fmtSize(b) {
        if (b == null || b === '') return '';
        b = +b;
        if (b < 1024) return b + ' B';
        if (b < 1048576) return (b / 1024).toFixed(b < 10240 ? 1 : 0) + ' KB';
        return (b / 1048576).toFixed(1) + ' MB';
    }
    // Documents the trainer shares (PDF plans, spreadsheets…) — same
    // card as trainer/messages.php.
    function fileCardHtml(m) {
        var ext = String(m.attachment_ext || '').toLowerCase();
        var t = ext === 'pdf' ? ['ft-pdf', 'fa-file-pdf']
              : (ext === 'doc' || ext === 'docx') ? ['ft-doc', 'fa-file-word']
              : (ext === 'xls' || ext === 'xlsx' || ext === 'csv') ? ['ft-xls', 'fa-file-excel']
              : (ext === 'ppt' || ext === 'pptx') ? ['ft-ppt', 'fa-file-powerpoint']
              : ['ft-txt', 'fa-file-lines'];
        var meta = [fmtSize(m.attachment_size), (ext || 'file').toUpperCase()].filter(Boolean).join(' · ');
        return '<a class="mx-file" href="' + esc(m.attachment_url) + '" download="' + esc(m.attachment_name || '') + '" title="Download">' +
                 '<span class="mx-file-ico ' + t[0] + '"><i class="fas ' + t[1] + '"></i><small>' + esc((ext || 'file').toUpperCase().slice(0, 4)) + '</small></span>' +
                 '<span class="mx-file-txt"><b>' + esc(m.attachment_name || 'File') + '</b><small>' + esc(meta) + '</small></span>' +
                 '<span class="mx-file-dl"><i class="fas fa-arrow-down"></i></span>' +
               '</a>';
    }
    function replyQuoteHtml(m, mine) {
        var r = m.reply_to, quotedMine = +r.sender_user_id === MY_UID;
        var label = mine
            ? (quotedMine ? 'You replied to yourself' : 'You replied to ' + TRAINER_FIRST)
            : (quotedMine ? TRAINER_FIRST + ' replied to you' : TRAINER_FIRST + ' replied to themself');
        return '<div class="mx-quote-wrap">' +
                 '<span class="mx-quote-label"><i class="fas fa-reply"></i>' + esc(label) + '</span>' +
                 '<div class="mx-quote">' + (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="">' : '') + '<span>' + esc(r.text || 'Message') + '</span></div>' +
               '</div>';
    }
    function post(fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function(k) { fd.append(k, fields[k]); });
        return fetch('messages.php', { method: 'POST', headers: AJAX, body: fd }).then(function(r) { return r.json(); });
    }

    // ── Size the card to the visible viewport ───────────────────────
    // Re-fit whenever the renewal banner (top) shows or hides, so the
    // composer is never pushed off-screen.
    function fit() {
        if (!alive()) { cleanup(); return; }
        var ca   = document.getElementById('content-area');
        var padB = ca ? (parseFloat(getComputedStyle(ca).paddingBottom) || 0) : 24;
        var top  = wrapEl.getBoundingClientRect().top + window.scrollY;
        wrapEl.style.height = Math.max(460, window.innerHeight - top - padB) + 'px';
    }
    var bannerObs = null;
    if (window.ResizeObserver) {
        bannerObs = new ResizeObserver(function() { fit(); });
        var banner = document.getElementById('renewalBanner');
        if (banner) bannerObs.observe(banner);
    }
    function onResize() { fit(); }
    window.addEventListener('resize', onResize);
    fit();
    setTimeout(fit, 350); // after the SPA's fadeUp transform settles

    // ── Time helpers ────────────────────────────────────────────────
    function parseTs(s) { return new Date(String(s).replace(' ', 'T')); }
    function dayKey(d) { return d.getFullYear() + '-' + d.getMonth() + '-' + d.getDate(); }
    function timeStr(d) { return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); }
    function dayLabel(d) {
        var today = new Date(); today.setHours(0, 0, 0, 0);
        var that  = new Date(d.getTime()); that.setHours(0, 0, 0, 0);
        var diff  = Math.round((today - that) / 86400000);
        if (diff === 0) return 'Today';
        if (diff === 1) return 'Yesterday';
        if (diff > 1 && diff < 7) return d.toLocaleDateString([], { weekday: 'long' });
        var opts = { month: 'short', day: 'numeric' };
        if (that.getFullYear() !== today.getFullYear()) opts.year = 'numeric';
        return d.toLocaleDateString([], opts);
    }
    function isMine(m) { return parseInt(m.sender_user_id, 10) === MY_UID; }
    function joins(a, b) {
        if (!a || !b || isMine(a) !== isMine(b) || b.reply_to) return false;
        var da = parseTs(a.created_at), db = parseTs(b.created_at);
        return dayKey(da) === dayKey(db) && Math.abs(db - da) < GROUP_GAP_MS;
    }

    // ── Rendering ───────────────────────────────────────────────────
    function emptyHtml() {
        return '<div class="mx-empty">' +
                 '<span class="mx-av mx-av-lg">' + TRAINER_AV + '</span>' +
                 '<h4>Say hello to ' + esc(TRAINER_FIRST) + '</h4>' +
                 '<p>This is your direct line to your coach. Ask about your program, your form, or your next session.</p>' +
                 '<div class="mx-chips">' + STARTERS.map(function(s) {
                     return '<button type="button" class="mx-chip" data-text="' + esc(s) + '">' + esc(s) + '</button>';
                 }).join('') + '</div>' +
               '</div>';
    }

    // Stay pinned to the newest message while the reader is at the bottom —
    // including when a photo/GIF finishes loading and grows the thread —
    // but never yank them down while they're reading back through history.
    var stickToBottom = true;
    function nearBottom() { return bubblesEl.scrollHeight - bubblesEl.scrollTop - bubblesEl.clientHeight < 120; }
    function scrollToEnd() { bubblesEl.scrollTop = bubblesEl.scrollHeight; }
    bubblesEl.addEventListener('scroll', function() { stickToBottom = nearBottom(); }, { passive: true });
    bubblesEl.addEventListener('load', function(e) { if (e.target.tagName === 'IMG' && stickToBottom) scrollToEnd(); }, true);

    function renderBubbles(forceScroll) {
        if (!allMessages.length) { bubblesEl.innerHTML = emptyHtml(); return; }

        var lastMineIdx = -1;
        allMessages.forEach(function(m, i) { if (isMine(m)) lastMineIdx = i; });

        var html = '';
        allMessages.forEach(function(m, i) {
            var prev = allMessages[i - 1], next = allMessages[i + 1];
            var d    = parseTs(m.created_at);
            var mine = isMine(m);
            if (!prev || dayKey(parseTs(prev.created_at)) !== dayKey(d)) {
                html += '<div class="mx-day"><span>' + esc(dayLabel(d)) + '</span></div>';
            }
            var jp = joins(prev, m), jn = joins(m, next);
            var pos = jp ? (jn ? 'mid' : 'end') : (jn ? 'start' : 'solo');

            var isFile = m.attachment_kind === 'file';
            var url = m.attachment_url && !isFile ? esc(m.attachment_url) : '';
            var inner = '';
            if (isFile) inner += fileCardHtml(m);
            if (url) inner += '<img class="mx-img" src="' + url + '" loading="lazy" alt="Photo">';
            if (m.body) inner += '<div class="mx-bubble-text' + (url || isFile ? ' has-img' : '') + '">' + esc(m.body) + '</div>';

            var reactions = '';
            if (m.reactions && m.reactions.length) {
                reactions = '<div class="mx-reactions">' + m.reactions.map(function(r) {
                    return '<span class="mx-reaction' + (r.reacted ? ' mine' : '') + '" data-emoji="' + esc(r.emoji) + '">' + esc(r.emoji) + (r.count > 1 ? ' ' + r.count : '') + '</span>';
                }).join('') + '</div>';
            }

            var meta = '';
            if (!jn) {
                var status = '';
                if (mine && i === lastMineIdx) {
                    if (parseInt(m.is_read, 10) === 1) status = ' · <span class="mx-seen"><i class="fas fa-check-double"></i> Seen</span>';
                    else status = ' · <i class="fas fa-check"></i> Sent';
                }
                meta = '<div class="mx-meta">' + timeStr(d) + status + '</div>';
            }

            html += '<div class="mx-row ' + (mine ? 'mine' : 'theirs') + ' ' + pos + '" data-message-id="' + parseInt(m.message_id, 10) + '">' +
                      '<div class="mx-col">' +
                        (m.reply_to ? replyQuoteHtml(m, mine) : '') +
                        '<div class="mx-bwrap">' +
                          (mine ? '' : '<span class="mx-av-slot">' + (jn ? '' : '<span class="mx-av mx-av-sm">' + TRAINER_AV + '</span>') + '</span>') +
                          '<div class="mx-react-bar">' + QUICK_REACTIONS.map(function(e) { return '<button type="button" data-emoji="' + e + '">' + e + '</button>'; }).join('') + '</div>' +
                          '<div class="mx-bubble' + (url && !m.body ? ' img-only' : '') + '" title="' + esc(d.toLocaleString()) + '">' + inner + '</div>' +
                          '<button type="button" class="mx-react-btn" title="React"><i class="far fa-face-smile"></i></button>' +
                        '</div>' +
                        reactions + meta +
                      '</div>' +
                    '</div>';
        });
        bubblesEl.innerHTML = html;
        if (forceScroll || stickToBottom) { scrollToEnd(); stickToBottom = true; }
    }

    function findMsg(id) { return allMessages.find(function(m) { return String(m.message_id) === String(id); }); }

    // Optimistic reaction update: a user has at most one reaction per message.
    function localSetReaction(messageId, emoji, adding) {
        var m = findMsg(messageId);
        if (!m) return;
        m.reactions = (m.reactions || []).map(function(r) {
            return r.reacted ? { emoji: r.emoji, count: r.count - 1, reacted: false } : r;
        }).filter(function(r) { return r.count > 0; });
        if (adding) {
            var existing = m.reactions.find(function(r) { return r.emoji === emoji; });
            if (existing) { existing.count += 1; existing.reacted = true; }
            else m.reactions.push({ emoji: emoji, count: 1, reacted: true });
        }
        renderBubbles();
    }
    function sendReact(id, emoji) { localSetReaction(id, emoji, true);  post({ action: 'react', message_id: id, emoji: emoji }).catch(function() {}); }
    function sendUnreact(id)      { localSetReaction(id, null, false);  post({ action: 'unreact', message_id: id }).catch(function() {}); }
    function closeReactBars(except) {
        wrapEl.querySelectorAll('.mx-bwrap.show-react').forEach(function(w) { if (w !== except) w.classList.remove('show-react'); });
    }

    bubblesEl.addEventListener('click', function(e) {
        var chip = e.target.closest('.mx-chip');
        if (chip) { setInput(chip.dataset.text); return; }

        var img = e.target.closest('.mx-img');
        if (img) { openLightbox(img.src); return; }
        if (e.target.closest('a')) return;   // file downloads

        var reactBtn = e.target.closest('.mx-react-bar button');
        if (reactBtn) {
            e.stopPropagation();
            var row = reactBtn.closest('.mx-row');
            sendReact(row.dataset.messageId, reactBtn.dataset.emoji);
            return;
        }
        var pill = e.target.closest('.mx-reaction');
        if (pill) {
            var row2 = pill.closest('.mx-row');
            if (pill.classList.contains('mine')) sendUnreact(row2.dataset.messageId);
            else sendReact(row2.dataset.messageId, pill.dataset.emoji);
            return;
        }
        var trigger = e.target.closest('.mx-react-btn, .mx-bubble');
        if (trigger) {
            e.stopPropagation();
            var bw = trigger.closest('.mx-bwrap');
            closeReactBars(bw);
            bw.classList.toggle('show-react');
        }
    });

    // ── Lightbox ────────────────────────────────────────────────────
    var lightbox = document.getElementById('msgLightbox');
    function openLightbox(src) { document.getElementById('msgLightboxImg').src = src; lightbox.hidden = false; }
    function closeLightbox() { lightbox.hidden = true; }
    lightbox.addEventListener('click', function() { closeLightbox(); });

    // ── Composer ────────────────────────────────────────────────────
    function autoGrow() {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 140) + 'px';
    }
    function updateSendState() { sendBtn.disabled = !input.value.trim() && !stagedFile; }
    function setInput(text) {
        input.value = text;
        input.focus();
        input.selectionStart = input.selectionEnd = input.value.length;
        autoGrow(); updateSendState();
    }
    input.addEventListener('input', function() { autoGrow(); updateSendState(); });
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); }
    });

    var errorEl = document.getElementById('msgError');
    var errorTimer = null;
    function showError(msg) {
        errorEl.innerHTML = '<i class="fas fa-circle-exclamation"></i>' + esc(msg);
        errorEl.hidden = false;
        clearTimeout(errorTimer);
        errorTimer = setTimeout(function() { errorEl.hidden = true; }, 4500);
    }

    // Photo staging — uploads, GIF files, paste and drag & drop all funnel here.
    var fileInput = document.getElementById('msgFileInput');
    var gifInput  = document.getElementById('msgGifInput');
    var stagedEl  = document.getElementById('msgStaged');
    function stageFile(f) {
        if (!f) return;
        if (!/^image\/(png|jpe?g|gif|webp)$/i.test(f.type)) { showError('Only JPG, PNG, GIF, or WEBP images are allowed.'); return; }
        stagedFile = f;
        var reader = new FileReader();
        reader.onload = function(ev) { document.getElementById('msgStagedImg').src = ev.target.result; stagedEl.hidden = false; };
        reader.readAsDataURL(f);
        updateSendState();
        input.focus();
    }
    function clearStaged() {
        stagedFile = null; fileInput.value = ''; gifInput.value = '';
        stagedEl.hidden = true; updateSendState();
    }
    document.getElementById('msgPhotoBtn').addEventListener('click', function() { fileInput.click(); });
    fileInput.addEventListener('change', function() { stageFile(fileInput.files[0]); });
    gifInput.addEventListener('change', function() { closePicker(); stageFile(gifInput.files[0]); });
    document.getElementById('msgStagedRemove').addEventListener('click', function() { clearStaged(); });
    input.addEventListener('paste', function(e) {
        var files = (e.clipboardData && e.clipboardData.files) || [];
        if (files.length && /^image\//.test(files[0].type)) { e.preventDefault(); stageFile(files[0]); }
    });
    var dragDepth = 0;
    var chatEl = wrapEl.querySelector('.mx-chat');
    chatEl.addEventListener('dragenter', function(e) { if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') > -1) { dragDepth++; wrapEl.classList.add('dragging'); } });
    chatEl.addEventListener('dragleave', function() { if (--dragDepth <= 0) { dragDepth = 0; wrapEl.classList.remove('dragging'); } });
    chatEl.addEventListener('dragover', function(e) { e.preventDefault(); });
    chatEl.addEventListener('drop', function(e) {
        e.preventDefault(); dragDepth = 0; wrapEl.classList.remove('dragging');
        if (e.dataTransfer && e.dataTransfer.files.length) stageFile(e.dataTransfer.files[0]);
    });

    function appendSent(msg) {
        allMessages.push(msg);
        lastMessageId = Math.max(lastMessageId, parseInt(msg.message_id, 10));
        renderBubbles(true);
    }

    function send() {
        var body = input.value.trim();
        if (!body && !stagedFile) return;
        var fields = { action: 'send' };
        if (body) fields.body = body;
        if (stagedFile) fields.photo = stagedFile;

        sendBtn.disabled = true;
        input.value = ''; autoGrow();
        var restore = { body: body, file: stagedFile };
        clearStaged();
        closePicker();

        // On failure, hand the draft back rather than losing it.
        function giveBack(msg) {
            showError(msg);
            if (!input.value) setInput(restore.body);
            if (restore.file && !stagedFile) stageFile(restore.file);
        }
        post(fields).then(function(data) {
            if (data.success) appendSent(data.message);
            else giveBack(data.message || 'Failed to send.');
        }).catch(function() {
            giveBack('Could not send — check your connection.');
        }).finally(function() { updateSendState(); });
    }
    sendBtn.addEventListener('click', function() { send(); });

    // ── Emoji / GIF picker ──────────────────────────────────────────
    // emoji-picker-element is a module script; chat_widget.php normally
    // registers it already, this only covers the case where it didn't.
    function loadEmojiPickerLib() {
        if (window.customElements && customElements.get('emoji-picker')) return;
        if (document.getElementById('jcEmojiPickerLib')) return;
        var s = document.createElement('script');
        s.type = 'module'; s.id = 'jcEmojiPickerLib';
        s.src = 'https://cdn.jsdelivr.net/npm/emoji-picker-element@1/index.js';
        document.head.appendChild(s);
    }
    var emojiBuilt = false, gifsLoaded = false;
    function buildEmojiPicker() {
        if (emojiBuilt) return;
        emojiBuilt = true;
        loadEmojiPickerLib();
        var el = document.createElement('emoji-picker');
        if (document.documentElement.getAttribute('data-theme') === 'dark') el.classList.add('dark');
        el.addEventListener('emoji-click', function(e) {
            var start = input.selectionStart != null ? input.selectionStart : input.value.length;
            var end   = input.selectionEnd != null ? input.selectionEnd : input.value.length;
            input.value = input.value.slice(0, start) + e.detail.unicode + input.value.slice(end);
            input.selectionStart = input.selectionEnd = start + e.detail.unicode.length;
            input.focus(); autoGrow(); updateSendState();
        });
        document.getElementById('msgEmojiPanel').appendChild(el);
    }
    function openPicker(tab) {
        var already = picker.classList.contains('open') && picker.dataset.tab === tab;
        document.getElementById('msgEmojiBtn').classList.remove('active');
        document.getElementById('msgGifBtn').classList.remove('active');
        if (already) { picker.classList.remove('open'); return; }
        picker.classList.add('open');
        picker.dataset.tab = tab;
        document.getElementById('msgEmojiPanel').style.display = tab === 'emoji' ? 'block' : 'none';
        document.getElementById('msgGifPanel').style.display   = tab === 'gif' ? 'flex' : 'none';
        document.getElementById('msgTabEmoji').classList.toggle('active', tab === 'emoji');
        document.getElementById('msgTabGif').classList.toggle('active', tab === 'gif');
        document.getElementById(tab === 'emoji' ? 'msgEmojiBtn' : 'msgGifBtn').classList.add('active');
        if (tab === 'emoji') buildEmojiPicker();
        if (tab === 'gif') {
            if (!gifsLoaded) loadGifs();
            if (GIPHY_ENABLED) setTimeout(function() { document.getElementById('msgGifSearchInput').focus(); }, 50);
        }
    }
    function closePicker() {
        picker.classList.remove('open');
        document.getElementById('msgEmojiBtn').classList.remove('active');
        document.getElementById('msgGifBtn').classList.remove('active');
    }
    document.getElementById('msgEmojiBtn').addEventListener('click', function(e) { e.stopPropagation(); openPicker('emoji'); });
    document.getElementById('msgGifBtn').addEventListener('click', function(e) { e.stopPropagation(); openPicker('gif'); });
    document.getElementById('msgTabEmoji').addEventListener('click', function() { openPicker('emoji'); });
    document.getElementById('msgTabGif').addEventListener('click', function() { openPicker('gif'); });

    var gifGrid = document.getElementById('msgGifGrid');
    var ADD_TILE = '<button type="button" class="mx-gif-add" data-add-gif="1"><i class="fas fa-plus"></i><span>Upload GIF</span></button>';
    function loadGifs() {
        gifsLoaded = true;
        if (GIPHY_ENABLED) {
            document.getElementById('msgGifSearchWrap').style.display = 'block';
            gifGrid.innerHTML = ADD_TILE + '<div class="mx-gif-note">Search for the perfect GIF</div>';
            var debounce = null;
            document.getElementById('msgGifSearchInput').addEventListener('input', function(e) {
                clearTimeout(debounce);
                var q = e.target.value.trim();
                if (!q) { gifGrid.innerHTML = ADD_TILE + '<div class="mx-gif-note">Search for the perfect GIF</div>'; return; }
                debounce = setTimeout(function() { searchGiphy(q); }, 400);
            });
            return;
        }
        loadSharedGifs();
    }
    // Fallback when no GIPHY_API_KEY is configured: GIFs already shared in chat.
    function loadSharedGifs() {
        gifGrid.innerHTML = '<div class="mx-gif-note">Loading…</div>';
        fetch('messages.php?action=list_gifs', { headers: AJAX })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                var gifs = (data.success && data.gifs) ? data.gifs : [];
                gifGrid.innerHTML = ADD_TILE + gifs.map(function(url) {
                    return '<button type="button" class="mx-gif-tile" data-existing="' + esc(url) + '"><img src="' + esc(url) + '" loading="lazy" alt=""></button>';
                }).join('') + (gifs.length ? '' : '<div class="mx-gif-note">No GIFs shared yet — upload the first!</div>');
            })
            .catch(function() { gifGrid.innerHTML = ADD_TILE + '<div class="mx-gif-note">Could not load GIFs.</div>'; });
    }
    function searchGiphy(q) {
        gifGrid.innerHTML = '<div class="mx-gif-note">Searching…</div>';
        fetch('messages.php?action=gif_search&q=' + encodeURIComponent(q), { headers: AJAX })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) { loadSharedGifs(); return; }
                var gifs = data.gifs || [];
                gifGrid.innerHTML = ADD_TILE + gifs.map(function(g) {
                    return '<button type="button" class="mx-gif-tile" data-giphy="' + esc(g.url) + '"><img src="' + esc(g.preview) + '" loading="lazy" alt=""></button>';
                }).join('') + (gifs.length ? '' : '<div class="mx-gif-note">No GIFs found.</div>');
            })
            .catch(function() { loadSharedGifs(); });
    }
    gifGrid.addEventListener('click', function(e) {
        if (e.target.closest('[data-add-gif]')) { gifInput.click(); return; }
        var tile = e.target.closest('.mx-gif-tile');
        if (!tile) return;
        var fields = { action: 'send' };
        if (tile.dataset.giphy) fields.giphy_url = tile.dataset.giphy;
        else {
            var base = <?= json_encode(BASE_PATH . '/') ?>, ex = tile.dataset.existing;   // base: '/JC/' locally, '/' at a domain root
            fields.existing_gif = ex.indexOf(base) === 0 ? ex.slice(base.length) : ex;
        }
        closePicker();
        post(fields).then(function(data) {
            if (data.success) appendSent(data.message);
            else showError(data.message || 'Failed to send.');
        }).catch(function() { showError('Could not send — check your connection.'); });
    });

    // ── Chat color ──────────────────────────────────────────────────
    var COLOR_MAP = {
        red:    { base: '#dc3545', dark: '#c82333' },
        blue:   { base: '#2563eb', dark: '#1d4ed8' },
        purple: { base: '#7c3aed', dark: '#6d28d9' },
        green:  { base: '#16a34a', dark: '#15803d' },
        orange: { base: '#ea580c', dark: '#c2410c' },
        pink:   { base: '#db2777', dark: '#be185d' },
        teal:   { base: '#0d9488', dark: '#0f766e' }
    };
    var swatchesEl = document.getElementById('msgColorSwatches');
    swatchesEl.innerHTML = Object.keys(COLOR_MAP).map(function(key) {
        return '<button type="button" class="mx-swatch" data-color="' + key + '" style="background:' + COLOR_MAP[key].base + ';color:' + COLOR_MAP[key].base + '" title="' + key.charAt(0).toUpperCase() + key.slice(1) + '"></button>';
    }).join('');
    function applyColor(colorKey) {
        var key = COLOR_MAP[colorKey] ? colorKey : 'red';
        wrapEl.style.setProperty('--chat-accent', COLOR_MAP[key].base);
        wrapEl.style.setProperty('--chat-accent-dark', COLOR_MAP[key].dark);
        swatchesEl.querySelectorAll('.mx-swatch').forEach(function(sw) { sw.classList.toggle('active', sw.dataset.color === key); });
    }
    swatchesEl.addEventListener('click', function(e) {
        var sw = e.target.closest('.mx-swatch');
        if (!sw) return;
        applyColor(sw.dataset.color);
        post({ action: 'set_color', color: sw.dataset.color }).catch(function() {});
    });

    // ── Nickname (client-side only) ─────────────────────────────────
    // Same localStorage key as member/chat_widget.php so both surfaces agree.
    var nickKey    = 'jc_nickname_trainer_' + TRAINER_ID;
    var headerName = document.getElementById('msgHeaderName');
    var nickBtn    = document.getElementById('msgNickBtn');
    var nickVal    = document.getElementById('msgNickVal');
    function getNick() { try { return localStorage.getItem(nickKey) || ''; } catch (e) { return ''; } }
    function loadNickname() {
        var saved = getNick();
        headerName.textContent = saved || headerName.dataset.realName;
        nickVal.textContent = saved || 'Add';
        nickBtn.classList.toggle('has-value', !!saved);
    }
    loadNickname();
    function onStorage(e) { if (e.key === nickKey) loadNickname(); }
    window.addEventListener('storage', onStorage);
    nickBtn.addEventListener('click', function() {
        var field = document.createElement('input');
        field.type = 'text'; field.className = 'mx-nick-input'; field.maxLength = 30;
        field.value = getNick(); field.placeholder = headerName.dataset.realName;
        nickBtn.replaceWith(field);
        field.focus();
        var done = false;
        function finish(save) {
            if (done) return; done = true;
            if (save) {
                var v = field.value.trim();
                try { if (v) localStorage.setItem(nickKey, v); else localStorage.removeItem(nickKey); } catch (e) {}
            }
            field.replaceWith(nickBtn);
            loadNickname();
        }
        field.addEventListener('blur', function() { finish(true); });
        field.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') finish(true);
            if (e.key === 'Escape') { e.stopPropagation(); finish(false); }
        });
    });

    // ── Side panel ──────────────────────────────────────────────────
    var SIDE_KEY = 'jc_msg_side_collapsed';
    function isWide() { return window.matchMedia('(min-width: 1280px)').matches; }
    function sideVisible() { return isWide() ? !wrapEl.classList.contains('side-collapsed') : wrapEl.classList.contains('side-open'); }
    function syncInfoBtn() { infoBtn.setAttribute('aria-expanded', sideVisible() ? 'true' : 'false'); }
    function toggleSide(force) {
        if (isWide()) {
            var collapse = force === undefined ? !wrapEl.classList.contains('side-collapsed') : !force;
            wrapEl.classList.toggle('side-collapsed', collapse);
            try { localStorage.setItem(SIDE_KEY, collapse ? '1' : '0'); } catch (e) {}
        } else {
            wrapEl.classList.toggle('side-open', force === undefined ? !wrapEl.classList.contains('side-open') : force);
        }
        syncInfoBtn();
    }
    try { if (localStorage.getItem(SIDE_KEY) === '1') wrapEl.classList.add('side-collapsed'); } catch (e) {}
    syncInfoBtn();
    infoBtn.addEventListener('click', function() { toggleSide(); });
    document.getElementById('msgPersonBtn').addEventListener('click', function() { toggleSide(true); });
    document.getElementById('msgSideClose').addEventListener('click', function() { toggleSide(false); });
    document.getElementById('msgSideScrim').addEventListener('click', function() { toggleSide(false); });

    // ── Global listeners (removed on the next visit / when navigated away) ─
    function onDocClick(e) {
        if (!alive()) { cleanup(); return; }
        if (!e.target.closest('.mx-bwrap')) closeReactBars(null);
        if (picker.classList.contains('open') && !picker.contains(e.target) && !e.target.closest('#msgEmojiBtn, #msgGifBtn')) closePicker();
    }
    function onKey(e) {
        if (!alive()) { cleanup(); return; }
        if (e.key !== 'Escape') return;
        if (!lightbox.hidden) closeLightbox();
        else if (picker.classList.contains('open')) closePicker();
        else if (wrapEl.classList.contains('side-open')) toggleSide(false);
        else closeReactBars(null);
    }
    document.addEventListener('click', onDocClick);
    document.addEventListener('keydown', onKey);

    function cleanup() {
        window.removeEventListener('resize', onResize);
        window.removeEventListener('storage', onStorage);
        document.removeEventListener('click', onDocClick);
        document.removeEventListener('keydown', onKey);
        if (bannerObs) bannerObs.disconnect();
        if (window._msgMemberPollTimer) { clearTimeout(window._msgMemberPollTimer); window._msgMemberPollTimer = null; }
    }
    window._msgMemberCleanup = cleanup;

    // ── Data / polling ──────────────────────────────────────────────
    // Opening the thread marks everything read — clear the unread badges now
    // instead of waiting for chat_widget.php's next 20s poll.
    function clearBadges() {
        ['sbMsgBadge', 'jcwBadge'].forEach(function(id) { var b = document.getElementById(id); if (b) b.style.display = 'none'; });
    }

    // Flip my messages up to seen_upto to read (they're already loaded, so an
    // incremental poll wouldn't otherwise learn the trainer has seen them).
    function applySeen(data) {
        var upto = parseInt(data.seen_upto, 10) || 0, changed = false;
        allMessages.forEach(function(m) {
            if (isMine(m) && parseInt(m.message_id, 10) <= upto && parseInt(m.is_read, 10) !== 1) { m.is_read = 1; changed = true; }
        });
        return changed;
    }

    function poll() {
        if (!alive()) { cleanup(); return; }
        fetch('messages.php?action=get_messages&after_id=' + lastMessageId, { headers: AJAX })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success || !alive()) return;
                var fresh = (data.messages || []).filter(function(m) { return !findMsg(m.message_id); });
                var seenChanged = applySeen(data);
                if (fresh.length) {
                    allMessages = allMessages.concat(fresh);
                    lastMessageId = Math.max(lastMessageId, parseInt(fresh[fresh.length - 1].message_id, 10));
                    clearBadges();
                }
                if (fresh.length || seenChanged) renderBubbles();
            })
            .catch(function() {})
            .finally(function() { if (alive()) window._msgMemberPollTimer = setTimeout(poll, 4000); });
    }

    fetch('messages.php?action=get_messages', { headers: AJAX })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                allMessages = data.messages || [];
                if (allMessages.length) lastMessageId = parseInt(allMessages[allMessages.length - 1].message_id, 10);
                applyColor(data.color);
                clearBadges();
            } else {
                allMessages = [];
            }
            renderBubbles(true);
        })
        .catch(function() {
            bubblesEl.innerHTML = '<div class="mx-empty"><p>Could not load messages. Retrying…</p></div>';
        })
        .finally(function() { if (alive()) window._msgMemberPollTimer = setTimeout(poll, 4000); });

    updateSendState();
})();
</script>
<?php endif; ?>
