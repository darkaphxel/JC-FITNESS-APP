<?php
// ============================================
// Shared helpers for the member ↔ trainer chat.
//
// trainer/messages.php, member/messages.php and both floating chat widgets
// all read the same chat_messages rows, so anything about how a stored
// message is *described* — photo vs GIF vs document, reply quotes, one-line
// previews, links — lives here once instead of drifting between copies.
// ============================================

// Documents that can be sent besides photos/GIFs: extension => the MIME
// types finfo may report for it. Office OOXML files are zip containers
// (older libmagic builds say plain application/zip); legacy .doc/.xls/.ppt
// are OLE compound files, reported under several names.
const CHAT_DOC_TYPES = [
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'ppt'  => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    'txt'  => ['text/plain'],
    'csv'  => ['text/plain', 'text/csv', 'application/csv'],
];
const CHAT_DOC_MAX_BYTES = 10485760; // 10MB

// attachment_path is either a local relative path (uploads) or — since
// GIPHY picks are stored as-is, never re-hosted — a full https:// URL.
function chat_attachment_url($path) {
    if (!$path) return null;
    return preg_match('#^https?://#i', $path) ? $path : BASE_PATH . '/' . $path;
}

function chat_attachment_ext($path) {
    if (!$path) return '';
    $p = parse_url($path, PHP_URL_PATH) ?: $path;
    return strtolower(pathinfo($p, PATHINFO_EXTENSION));
}

// 'gif' | 'image' | 'file' | null
function chat_attachment_kind($path) {
    if (!$path) return null;
    $ext = chat_attachment_ext($path);
    if ($ext === 'gif') return 'gif';
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) return 'image';
    return 'file';
}

// Adds the derived attachment fields every client renders from.
function chat_decorate_message(array $m) {
    $path = $m['attachment_path'] ?? null;
    $m['attachment_url']  = chat_attachment_url($path);
    $m['attachment_kind'] = chat_attachment_kind($path);
    $m['attachment_size'] = isset($m['attachment_size']) ? (int)$m['attachment_size'] : null;
    if ($m['attachment_kind'] === 'file') {
        $m['attachment_ext'] = strtoupper(chat_attachment_ext($path));
        if (empty($m['attachment_name'])) $m['attachment_name'] = basename($path);
    }
    return $m;
}

// One-line description of a message — inbox previews, reply quotes and
// bell notifications all use it, so "📎 plan.pdf" reads the same everywhere.
function chat_preview_text($body, $path, $name = null, $max = 80) {
    $body = trim((string)$body);
    if ($body !== '') return mb_strlen($body) > $max ? mb_substr($body, 0, $max) . '…' : $body;
    switch (chat_attachment_kind($path)) {
        case 'gif':   return 'GIF';
        case 'image': return '📷 Photo';
        case 'file':  return '📎 ' . ($name ?: 'File');
    }
    return '';
}

// Attach a compact `reply_to` quote ({message_id, sender_user_id, text,
// kind, thumb}) to every message in $messages that answers another one.
// Scoped to $conversation_id so a crafted reply_to_id can never surface a
// message from somebody else's chat.
function chat_attach_replies(array &$messages, $db, $conversation_id) {
    $ids = [];
    foreach ($messages as $m) {
        if (!empty($m['reply_to_id'])) $ids[(int)$m['reply_to_id']] = true;
    }
    $by = [];
    if ($ids) {
        $in = implode(',', array_keys($ids));
        $rows = $db->query("SELECT message_id, sender_user_id, body, attachment_path, attachment_name
                            FROM chat_messages WHERE conversation_id = :cid AND message_id IN ($in)")
                   ->bind(':cid', (int)$conversation_id)->resultSet();
        foreach ($rows as $r) {
            $kind = chat_attachment_kind($r['attachment_path']);
            $by[(int)$r['message_id']] = [
                'message_id'     => (int)$r['message_id'],
                'sender_user_id' => (int)$r['sender_user_id'],
                'text'           => chat_preview_text($r['body'], $r['attachment_path'], $r['attachment_name'], 120),
                'kind'           => $kind,
                'thumb'          => in_array($kind, ['image', 'gif'], true) ? chat_attachment_url($r['attachment_path']) : null,
            ];
        }
    }
    foreach ($messages as &$m) {
        $rid = (int)($m['reply_to_id'] ?? 0);
        $m['reply_to'] = ($rid && isset($by[$rid])) ? $by[$rid] : null;
    }
    unset($m);
}

function chat_clean_filename($name, $ext) {
    $name = basename(str_replace('\\', '/', (string)$name));
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));
    if ($name === '' || $name === '.' . $ext) $name = 'file.' . $ext;
    if (mb_strlen($name) > 120) $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 110) . '.' . $ext;
    return $name;
}

// Validate + store a document attachment (see CHAT_DOC_TYPES).
// Returns [dbPath, originalName, bytes, error]; all null when no file was sent.
// The stored name is random — only the validated extension is kept, so
// nothing executable or HTML-like can ever land in the uploads folder.
function chat_store_document($file) {
    if (empty($file) || $file['error'] === UPLOAD_ERR_NO_FILE) return [null, null, null, null];
    if ($file['error'] !== UPLOAD_ERR_OK) return [null, null, null, 'Upload failed.'];
    if ($file['size'] > CHAT_DOC_MAX_BYTES) return [null, null, null, 'Files must be under 10MB.'];

    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if (!isset(CHAT_DOC_TYPES[$ext])) {
        return [null, null, null, 'That file type isn\'t supported — send a PDF, Word, Excel, PowerPoint, TXT or CSV file.'];
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, CHAT_DOC_TYPES[$ext], true)) {
        return [null, null, null, 'This doesn\'t look like a valid .' . $ext . ' file.'];
    }

    $dir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/uploads/chat_attachments/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $filename = 'chatdoc_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) return [null, null, null, 'Failed to save file.'];

    return ['uploads/chat_attachments/' . $filename, chat_clean_filename($file['name'], $ext), (int)$file['size'], null];
}

// URLs in a message body (http/https or bare www.) for the "Links" tab.
// The client-side linkifier uses the same pattern.
function chat_extract_links($body) {
    if (!preg_match_all('~\b(?:https?://|www\.)[^\s<>"\']+~i', (string)$body, $mm)) return [];
    $out = [];
    foreach ($mm[0] as $u) {
        $u    = rtrim($u, '.,!?;:)]}\'"');
        $href = preg_match('~^https?://~i', $u) ? $u : 'https://' . $u;
        $host = parse_url($href, PHP_URL_HOST);
        if (!$host) continue;
        $out[] = ['url' => $u, 'href' => $href, 'domain' => preg_replace('/^www\./i', '', strtolower($host))];
    }
    return $out;
}
