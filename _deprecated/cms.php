<?php
// DEPRECATED — moved out of project_manager/ on 2026-08-01, not deleted (no git
// history in this project, so this is the only recovery copy). Do not re-link.
//
// Why it was pulled:
//  1. Fatally broken: required ../includes/cms_functions.php, which was already
//     deleted in an earlier refactor ("cms_functions.php retired — logCmsAction()
//     now lives in page_builder_functions.php", see page_builder.php/page_builder_api.php).
//     Every request to this page fatal-errored on line 9 before anything else ran.
//  2. Not linked from project_manager/dashboard.php's sidebar — unreachable even
//     if it worked.
//  3. Its "Announcements" feature wrote to cms_content, but no member/trainer/admin
//     dashboard ever reads that table, despite the UI claiming announcements would
//     show there — the feature had no consumer even with real data in it.
//  4. Its "Page Content" tab (query + edit modal + CSS) had no tab button and never
//     rendered its own grid — built but never wired up.
//  5. Its Media Library tab duplicated project_manager/page_builder.php, which
//     already owns cms_media management (upload/delete/alt-text) and is the one
//     actually linked in navigation and kept current with page_builder_functions.php.
//
// cms_content (5 seed rows, all text/html — zero announcements were ever created,
// since the page never ran) and cms_media are untouched in the DB.
//
// ── Original file follows, unmodified below this point ──────────────────────
// /project_manager/cms.php
// Fragment — loaded into dashboard.php #content-area via loadContent().
// NO DOCTYPE / html / head / body tags — Bootstrap, FA, SweetAlert2 already in shell.

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/cms_functions.php';
// Ensure $auth is defined (included file may expose an Auth class/instance)
if (!isset($auth)) {
    if (class_exists('Auth') && method_exists('Auth', 'getInstance')) {
        $auth = Auth::getInstance();
    } elseif (class_exists('Auth')) {
        $auth = new Auth();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Authentication service unavailable.');
    }
}

$auth->requireRole(['project_manager']);
$db      = Database::getInstance();
$pdo     = $db->getConnection();   // raw PDO for LIMIT/OFFSET binding
// Ensure $session is defined (included file may expose a Session class/instance)
if (!isset($session)) {
    if (class_exists('Session') && method_exists('Session', 'getInstance')) {
        $session = Session::getInstance();
    } elseif (class_exists('Session')) {
        $session = new Session();
    } else {
        header('HTTP/1.1 403 Forbidden');
        exit('Session service unavailable.');
    }
}
$auth->requireRole(['project_manager']);
$db      = Database::getInstance();
$user_id = $session->getUserId();

// ═══════════════════════════════════════════════════════════════════════════════
//  AJAX BLOCK — Pattern A: ?action= (same as settings.php)
//  Must be BEFORE any HTML output.
// ═══════════════════════════════════════════════════════════════════════════════
if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $action = $_GET['action'];

    // ── save_content (INSERT or UPDATE) ────────────────────────────────────────
    if ($action === 'save_content' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $data = [
                'content_id'    => (int)($_POST['content_id'] ?? 0) ?: null,
                'content_key'   => sanitize($_POST['content_key']   ?? ''),
                'content_type'  => sanitize($_POST['content_type']  ?? 'announcement'),
                'title'         => sanitize($_POST['title']         ?? ''),
                'content_value' => trim($_POST['content_value']     ?? ''),
                'target_role'   => sanitize($_POST['target_role']   ?? 'all'),
                'is_active'     => (int)($_POST['is_active']        ?? 1),
                'display_order' => (int)($_POST['display_order']    ?? 0),
                'start_date'    => $_POST['start_date'] ?: null,
                'end_date'      => $_POST['end_date']   ?: null,
            ];
            if (empty($data['title']))         throw new Exception('Title is required.');
            if (empty($data['content_value'])) throw new Exception('Message body is required.');
            // Auto-generate content_key on INSERT if not provided
            if (empty($data['content_id']) && empty($data['content_key'])) {
                $prefix = $data['content_type'] === 'announcement' ? 'ann' : 'pg';
                $data['content_key'] = $prefix . '_' . time() . '_' . bin2hex(random_bytes(3));
            }
            $id  = saveCmsContent($data, $user_id);
            $msg = $data['content_type'] === 'announcement' ? 'Announcement saved.' : 'Content saved.';
            echo json_encode(['success' => true, 'message' => $msg, 'id' => $id]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // ── delete_content (soft-delete: set is_active = 0) ────────────────────────
    if ($action === 'delete_content' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $id = (int)($_POST['content_id'] ?? 0);
            if (!$id) throw new Exception('Invalid ID.');
            $db->query(
                "UPDATE cms_content SET is_active = 0, updated_by = :uid WHERE content_id = :id"
            )->bind(':uid', $user_id)->bind(':id', $id)->execute();
            logCmsAction('DELETE', $id, $user_id);
            echo json_encode(['success' => true, 'message' => 'Announcement deleted.']);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // ── toggle_content (flip is_active) ────────────────────────────────────────
    if ($action === 'toggle_content' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $id = (int)($_POST['content_id'] ?? 0);
            if (!$id) throw new Exception('Invalid ID.');
            $db->query(
                "UPDATE cms_content SET is_active = 1 - is_active, updated_by = :uid WHERE content_id = :id"
            )->bind(':uid', $user_id)->bind(':id', $id)->execute();
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // ── upload_media ────────────────────────────────────────────────────────
    if ($action === 'upload_media' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            // The Media Library tab renders the shared media_picker.php component,
            // whose upload panel posts the file under the 'file' field (same as
            // page_builder_api.php's upload_media handler) — not 'media_file'.
            if (empty($_FILES['file']['name'])) throw new Exception('No file uploaded.');
            $file    = $_FILES['file'];
            $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $ext     = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed))      throw new Exception('Only jpg, png, gif, webp allowed.');
            if ($file['size'] > 5242880)        throw new Exception('File must be under 5 MB.');
            if ($file['error'] !== UPLOAD_ERR_OK) throw new Exception('Upload error ' . $file['error'] . '.');

            $finfo    = new finfo(FILEINFO_MIME_TYPE);
            $mime     = $finfo->file($file['tmp_name']);
            $ok_mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            if (!in_array($mime, $ok_mimes)) throw new Exception('Invalid file type detected.');

            $folder   = in_array($_POST['folder'] ?? '', ['hero','gallery','general'])
                        ? $_POST['folder'] : 'general';
            $dir      = UPLOAD_PATH . 'cms/' . $folder . '/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);

            $fname    = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $dest     = $dir . $fname;
            if (!move_uploaded_file($file['tmp_name'], $dest)) throw new Exception('Could not save file.');

            $key      = sanitize($_POST['media_key']  ?? '');
            $label    = sanitize($_POST['label']      ?? pathinfo($file['name'], PATHINFO_FILENAME));
            $alt      = sanitize($_POST['alt_text']   ?? '');
            $size_kb  = (int)round($file['size'] / 1024);
            $rel_path = 'assets/uploads/cms/' . $folder . '/' . $fname;

            $existing = $key ? $db->query("SELECT media_id, file_path FROM cms_media WHERE media_key = :k")
                               ->bind(':k', $key)->single() : null;

            if ($existing) {
                $old = defined('UPLOAD_PATH') ? rtrim(UPLOAD_PATH, '/') . '/cms/' . basename($existing['file_path'])
                       : $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $existing['file_path'];
                if (file_exists($old)) @unlink($old);
                $db->query("UPDATE cms_media SET label=:l, file_path=:p, file_name=:fn, mime_type=:m,
                             file_size_kb=:s, alt_text=:a, folder=:f, is_active=1, uploaded_by=:u, uploaded_at=NOW()
                             WHERE media_key=:k")
                   ->bind(':l', $label)->bind(':p', $rel_path)->bind(':fn', $fname)
                   ->bind(':m', $mime)->bind(':s', $size_kb)->bind(':a', $alt)
                   ->bind(':f', $folder)->bind(':u', $user_id)->bind(':k', $key)->execute();
                $mid = $existing['media_id'];
            } else {
                $key = $key ?: 'media_' . time() . '_' . bin2hex(random_bytes(2));
                $db->query("INSERT INTO cms_media (media_key, label, file_path, file_name, mime_type, file_size_kb, alt_text, folder, uploaded_by)
                             VALUES (:k, :l, :p, :fn, :m, :s, :a, :f, :u)")
                   ->bind(':k', $key)->bind(':l', $label)->bind(':p', $rel_path)->bind(':fn', $fname)
                   ->bind(':m', $mime)->bind(':s', $size_kb)->bind(':a', $alt)
                   ->bind(':f', $folder)->bind(':u', $user_id)->execute();
                $mid = $db->lastInsertId();
            }

            $pub_url = defined('APP_URL') ? rtrim(APP_URL, '/') . '/' . $rel_path : '/' . $rel_path;
            logCmsAction('UPLOAD_MEDIA', $mid, $user_id, ['key' => $key, 'file' => $fname, 'folder' => $folder]);
            echo json_encode(['success' => true, 'path' => $rel_path, 'src' => $pub_url, 'media_id' => $mid, 'message' => 'Uploaded successfully.']);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // ── save_alt ─────────────────────────────────────────────────────────────
    if ($action === 'save_alt' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $raw     = trim(file_get_contents('php://input'));
            $payload = json_decode($raw, true);
            $mid     = (int)($payload['media_id'] ?? 0);
            $alt     = sanitize($payload['alt_text'] ?? '');
            if (!$mid) throw new Exception('Invalid ID.');
            $db->query("UPDATE cms_media SET alt_text = :a WHERE media_id = :id")
               ->bind(':a', $alt)->bind(':id', $mid)->execute();
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }
    if ($action === 'delete_media' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $mid = (int)($_POST['media_id'] ?? 0);
            if (!$mid) throw new Exception('Invalid ID.');

            // Check if in use in any page_sections block_data
            $item = $db->query("SELECT file_path FROM cms_media WHERE media_id = :id AND is_active = 1")
                       ->bind(':id', $mid)->single();
            if (!$item) throw new Exception('Media not found.');

            $inUse = $db->query(
                "SELECT COUNT(*) AS cnt FROM page_sections
                 WHERE is_active = 1 AND block_data LIKE :path"
            )->bind(':path', '%' . $item['file_path'] . '%')->single();

            if ((int)($inUse['cnt'] ?? 0) > 0) {
                throw new Exception('This image is used on the live page. Remove it from the Page Builder first.');
            }

            $db->query("UPDATE cms_media SET is_active = 0 WHERE media_id = :id")
               ->bind(':id', $mid)->execute();
            logCmsAction('DELETE_MEDIA', $mid, $user_id);
            echo json_encode(['success' => true, 'message' => 'Media removed.']);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action.']);
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════════
//  PAGE DATA — Announcements tab filter + pagination
// ═══════════════════════════════════════════════════════════════════════════════
$page      = max(1, (int)($_GET['page']   ?? 1));
$limit     = ITEMS_PER_PAGE;   // 20
$offset    = ($page - 1) * $limit;
$search    = isset($_GET['search']) ? sanitize(trim($_GET['search'])) : '';
$filter_status = isset($_GET['status']) ? sanitize($_GET['status']) : '';   // '' | 'active' | 'inactive'

// Build WHERE for announcements only
$where = "WHERE content_type = 'announcement'";
$binds = [];
if ($search !== '') {
    $where .= " AND (title LIKE :search OR content_value LIKE :search)";
    $binds[':search'] = "%{$search}%";
}
if ($filter_status === 'active') {
    $where .= " AND is_active = 1";
} elseif ($filter_status === 'inactive') {
    $where .= " AND is_active = 0";
}

// Count query
$cq = $db->query("SELECT COUNT(*) AS total FROM cms_content {$where}");
foreach ($binds as $k => $v) $cq->bind($k, $v);
$total       = (int)($cq->single()['total'] ?? 0);
$total_pages = max(1, (int)ceil($total / $limit));

// Data query — use raw PDO for typed LIMIT / OFFSET bindings
$pdo = $db->getConnection();
$sql = "SELECT c.*,
               CONCAT(u.first_name, ' ', u.last_name) AS created_by_name
        FROM cms_content c
        JOIN users u ON c.created_by = u.user_id
        {$where}
        ORDER BY c.display_order ASC, c.created_at DESC
        LIMIT :offset, :lim";
$stmt = $pdo->prepare($sql);
foreach ($binds as $k => $v) $stmt->bindValue($k, $v);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->bindValue(':lim',    $limit,  PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Active tab (persists across loadContent calls via ?tab= param)
$active_tab = in_array($_GET['tab'] ?? '', ['announcements','media'])
    ? ($_GET['tab'])
    : 'announcements';

// ── Media Library tab data ────────────────────────────────────────────────────
$media_items = [];
$media_folder_filter = in_array($_GET['mf'] ?? '', ['hero','gallery','general']) ? $_GET['mf'] : 'all';
try {
    $mwhere = $media_folder_filter !== 'all' ? "AND m.folder = :mf" : "";
    $mq = $db->query(
        "SELECT m.*, CONCAT(u.first_name, ' ', u.last_name) AS uploaded_by_name
         FROM cms_media m
         JOIN users u ON m.uploaded_by = u.user_id
         WHERE m.is_active = 1 $mwhere
         ORDER BY m.uploaded_at DESC"
    );
    if ($media_folder_filter !== 'all') $mq->bind(':mf', $media_folder_filter);
    $media_items = $mq->resultSet();
} catch (Exception $e) {
    error_log("cms.php media_items: " . $e->getMessage());
}

// ── PAGE CONTENT tab data (text + html blocks, all rows incl. inactive) ──────
$page_content_rows = [];
try {
    $page_content_rows = $db->query(
        "SELECT c.*,
                CONCAT(u.first_name, ' ', u.last_name)                             AS created_by_name,
                CONCAT(COALESCE(u2.first_name,''), ' ', COALESCE(u2.last_name,'')) AS updated_by_name
         FROM cms_content c
         JOIN users u ON c.created_by = u.user_id
         LEFT JOIN users u2 ON c.updated_by = u2.user_id
         WHERE c.content_type IN ('text','html')
         ORDER BY c.display_order ASC, c.created_at ASC"
    )->resultSet();
} catch (Exception $e) {
    error_log("cms.php page_content_rows: " . $e->getMessage());
}
?>
<!-- ═══════════════════════════════════════════════════════════════════════════
     STYLES
══════════════════════════════════════════════════════════════════════════════ -->
<style>
/* ── Fragment wrapper ────────────────────────────────────────────────────── */
.settings-container{width:100%;padding:0;margin:0;animation:fadeIn .3s ease-in;overflow-x:hidden;}
@keyframes fadeIn{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:translateY(0)}}

/* ── Page header ─────────────────────────────────────────────────────────── */
.page-header{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;
    padding:24px 28px 0;margin-bottom:24px;}
.page-title{font-size:1.45rem;font-weight:700;color:var(--text);margin:0;}
.page-subtitle{font-size:.87rem;color:var(--text-muted);margin:4px 0 0;}
.btn-save{display:inline-flex;align-items:center;gap:7px;padding:10px 20px;background:var(--red);
    color:#fff;border:none;border-radius:var(--radius-sm);font-size:.88rem;font-weight:600;
    cursor:pointer;transition:var(--transition);}
.btn-save:hover{background:var(--red-dark);}

/* ── Tab bar ─────────────────────────────────────────────────────────────── */
.settings-tabs{display:flex;gap:4px;padding:0 28px;border-bottom:2px solid var(--border);margin-bottom:24px;}
.tab-btn{background:none;border:none;padding:10px 18px;font-size:.9rem;font-weight:500;
    color:var(--text-muted);cursor:pointer;border-bottom:2px solid transparent;
    margin-bottom:-2px;transition:var(--transition);border-radius:var(--radius-xs) var(--radius-xs) 0 0;}
.tab-btn:hover{color:var(--text);}
.tab-btn.active{color:var(--red);border-bottom-color:var(--red);font-weight:600;}
.tab-content{display:none;padding:0 28px 28px;}
.tab-content.active{display:block;}

/* ── Settings card ───────────────────────────────────────────────────────── */
.settings-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);
    box-shadow:var(--shadow-sm);overflow:hidden;margin-bottom:24px;}
.card-header{padding:20px 24px 16px;border-bottom:1px solid var(--border);}
.card-title{font-size:1rem;font-weight:700;color:var(--text);display:flex;align-items:center;gap:8px;}
.card-title i{color:var(--red);}
.card-subtitle{font-size:.83rem;color:var(--text-muted);margin:4px 0 0;}
.card-body{padding:20px 24px;}

/* ── Toolbar (search + filter) ───────────────────────────────────────────── */
.cms-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:18px;}
.cms-toolbar .form-control,.cms-toolbar .form-select{
    border:1px solid var(--border);border-radius:var(--radius-xs);
    background:var(--surface);color:var(--text);font-size:.87rem;padding:7px 12px;}
.cms-toolbar .form-control:focus,.cms-toolbar .form-select:focus{
    outline:none;border-color:var(--red);box-shadow:0 0 0 3px rgba(220,53,69,.12);}

/* ── Table ───────────────────────────────────────────────────────────────── */
.at-table{width:100%;border-collapse:collapse;font-size:.875rem;}
.at-table thead th{background:var(--surface-2);color:var(--text-muted);font-weight:600;font-size:.78rem;
    text-transform:uppercase;letter-spacing:.04em;padding:10px 14px;border-bottom:2px solid var(--border);white-space:nowrap;}
.at-table tbody tr{border-bottom:1px solid var(--border);transition:background var(--transition);}
.at-table tbody tr:last-child{border-bottom:none;}
.at-table tbody tr:hover{background:var(--surface-2);}
.at-table td{padding:12px 14px;color:var(--text);vertical-align:middle;}

/* ── Badges ─────────────────────────────────────────────────────────────── */
.at-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:20px;
    font-size:11px;font-weight:600;white-space:nowrap;}
.at-green{background:#e8f8ee;color:#16a34a;}
.at-blue {background:#e8f0fe;color:#1a56db;}
.at-amber{background:#fef3c7;color:#d97706;}
.at-red  {background:#fff1f0;color:#dc3545;}
.at-gray {background:#f1f3f5;color:#495057;}
[data-theme="dark"] .at-green{background:#0a2e1a;color:#22c55e;}
[data-theme="dark"] .at-blue {background:#0a1a3a;color:#3b82f6;}
[data-theme="dark"] .at-amber{background:#2e1a0a;color:#fbbf24;}
[data-theme="dark"] .at-red  {background:#2a0a0a;color:#f87171;}
[data-theme="dark"] .at-gray {background:#2a2a2a;color:#9ca3af;}

/* ── Action buttons ─────────────────────────────────────────────────────── */
.bm-icon-btn{width:32px;height:32px;border:none;border-radius:var(--radius-xs);display:inline-flex;
    align-items:center;justify-content:center;cursor:pointer;font-size:.8rem;transition:var(--transition);}
.bm-icon-btn-edit  {background:#e8f0fe;color:#1a56db;}
.bm-icon-btn-edit:hover {background:#1a56db;color:#fff;}
.bm-icon-btn-delete{background:#fff1f0;color:#dc3545;}
.bm-icon-btn-delete:hover{background:#dc3545;color:#fff;}
.bm-icon-btn-toggle{background:#e8f8ee;color:#16a34a;}
.bm-icon-btn-toggle:hover{background:#16a34a;color:#fff;}
[data-theme="dark"] .bm-icon-btn-edit  {background:#0a1a3a;color:#3b82f6;}
[data-theme="dark"] .bm-icon-btn-delete{background:#2a0a0a;color:#f87171;}
[data-theme="dark"] .bm-icon-btn-toggle{background:#0a2e1a;color:#22c55e;}

/* ── Pagination ─────────────────────────────────────────────────────────── */
.at-pagination{display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding-top:18px;}
.at-pg{min-width:34px;height:34px;border:1px solid var(--border);background:var(--surface);
    color:var(--text);border-radius:var(--radius-xs);cursor:pointer;font-size:.83rem;
    font-weight:500;transition:var(--transition);padding:0 10px;}
.at-pg:hover:not(:disabled){background:var(--red);color:#fff;border-color:var(--red);}
.at-pg.active{background:var(--red);color:#fff;border-color:var(--red);font-weight:700;}
.at-pg:disabled{opacity:.4;cursor:not-allowed;}
.at-pg-info{font-size:.82rem;color:var(--text-muted);margin-left:6px;}

/* ── Empty state ────────────────────────────────────────────────────────── */
.mbr-empty{padding:48px 20px;text-align:center;color:var(--text-muted);}
.mbr-empty-icon{font-size:2.6rem;color:var(--border);margin-bottom:14px;}
.mbr-empty h4{font-size:1.05rem;font-weight:600;color:var(--text);margin-bottom:6px;}
.mbr-empty p{font-size:.87rem;}

/* ── Modals ─────────────────────────────────────────────────────────────── */
.jc-modal{border:none;border-radius:var(--radius);overflow:hidden;box-shadow:var(--shadow-md);
    background:var(--surface);color:var(--text);}
.jc-modal-header{padding:18px 24px;display:flex;align-items:center;justify-content:space-between;}
.jc-modal-header--red{background:linear-gradient(135deg,var(--red) 0%,var(--red-dark) 100%);color:#fff;}
.jc-modal-title{font-size:1.05rem;font-weight:700;display:flex;align-items:center;gap:8px;}
.jc-modal-close{background:rgba(255,255,255,.15);border:none;color:#fff;width:30px;height:30px;
    border-radius:50%;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;
    font-size:.85rem;transition:var(--transition);}
.jc-modal-close:hover{background:rgba(255,255,255,.3);}
.jc-modal-body{padding:24px;}
.jc-modal-footer{padding:16px 24px;border-top:1px solid var(--border);display:flex;
    justify-content:flex-end;gap:10px;}
.jc-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;}
.jc-form-grid .span-2{grid-column:1/-1;}
.jc-form-group{display:flex;flex-direction:column;gap:5px;}
.jc-label{font-size:.83rem;font-weight:600;color:var(--text);}
.jc-required{color:var(--red);}
.jc-input,.jc-select,.jc-textarea{
    border:1px solid var(--border);border-radius:var(--radius-xs);padding:9px 12px;
    font-size:.875rem;background:var(--surface);color:var(--text);transition:var(--transition);width:100%;}
.jc-input:focus,.jc-select:focus,.jc-textarea:focus{
    outline:none;border-color:var(--red);box-shadow:0 0 0 3px rgba(220,53,69,.12);}
.jc-textarea{resize:vertical;min-height:90px;}
.jc-hint{font-size:.77rem;color:var(--text-muted);margin-top:2px;}
.jc-btn{display:inline-flex;align-items:center;gap:6px;padding:9px 20px;border:none;
    border-radius:var(--radius-xs);font-size:.875rem;font-weight:600;cursor:pointer;transition:var(--transition);}
.jc-btn--red{background:var(--red);color:#fff;}
.jc-btn--red:hover{background:var(--red-dark);}
.jc-btn--secondary{background:var(--surface-2);color:var(--text);border:1px solid var(--border);}
.jc-btn--secondary:hover{background:var(--border);}
/* Dark-mode modal body */
[data-theme="dark"] .jc-modal{background:#1e2022;}
[data-theme="dark"] .jc-input,[data-theme="dark"] .jc-select,[data-theme="dark"] .jc-textarea{
    background:#2c3034;border-color:#3d4349;color:#f8f9fa;}
[data-theme="dark"] .jc-modal-footer{border-color:#3d4349;}

/* ── Date range badge ────────────────────────────────────────────────────── */
.date-range{font-size:.78rem;color:var(--text-muted);display:flex;align-items:center;gap:4px;}
.date-range i{font-size:.7rem;}

/* ── Page Content cards ──────────────────────────────────────────────────── */
.pc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:20px;}
.pc-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);
    box-shadow:var(--shadow-xs);display:flex;flex-direction:column;overflow:hidden;
    transition:box-shadow var(--transition);}
.pc-card:hover{box-shadow:var(--shadow-sm);}
.pc-card-header{padding:14px 18px 12px;border-bottom:1px solid var(--border);
    display:flex;align-items:flex-start;justify-content:space-between;gap:10px;}
.pc-card-meta{flex:1;min-width:0;}
.pc-card-key{font-size:.72rem;font-family:monospace;color:var(--text-muted);
    background:var(--surface-2);padding:2px 7px;border-radius:4px;display:inline-block;
    margin-bottom:5px;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.pc-card-title{font-size:.95rem;font-weight:700;color:var(--text);margin:0;
    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.pc-card-body{padding:14px 18px;flex:1;}
.pc-preview{font-size:.83rem;color:var(--text-muted);line-height:1.5;
    display:-webkit-box;line-clamp:3;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;}
.pc-card-footer{padding:10px 18px;border-top:1px solid var(--border);
    display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;}
.pc-footer-meta{font-size:.76rem;color:var(--text-muted);}
.pc-edit-btn{display:inline-flex;align-items:center;gap:5px;padding:6px 14px;
    background:var(--red);color:#fff;border:none;border-radius:var(--radius-xs);
    font-size:.8rem;font-weight:600;cursor:pointer;transition:var(--transition);}
.pc-edit-btn:hover{background:var(--red-dark);}
.pc-toggle-btn{display:inline-flex;align-items:center;gap:5px;padding:6px 12px;
    background:var(--surface-2);color:var(--text-muted);border:1px solid var(--border);
    border-radius:var(--radius-xs);font-size:.78rem;font-weight:500;cursor:pointer;transition:var(--transition);}
.pc-toggle-btn:hover{border-color:var(--red);color:var(--red);}
/* inactive card dim */
.pc-card.pc-inactive{opacity:.6;}
.pc-card.pc-inactive .pc-card-header{background:var(--surface-2);}
[data-theme="dark"] .pc-card{background:#1e2022;}
[data-theme="dark"] .pc-card-header{border-color:#3d4349;}
[data-theme="dark"] .pc-card-footer{border-color:#3d4349;}
[data-theme="dark"] .pc-card-key{background:#2c3034;}

/* ── Media Library ───────────────────────────────────────────────────────── */
.ml-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:20px;}
.ml-upload-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;
    background:var(--red);color:#fff;border:none;border-radius:var(--radius-xs);
    font-size:.875rem;font-weight:600;cursor:pointer;transition:var(--transition);}
.ml-upload-btn:hover{background:var(--red-dark);}
.ml-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:18px;}
.ml-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);
    box-shadow:var(--shadow-xs);overflow:hidden;display:flex;flex-direction:column;
    transition:box-shadow var(--transition);}
.ml-card:hover{box-shadow:var(--shadow-sm);}
.ml-thumb{width:100%;aspect-ratio:4/3;object-fit:cover;display:block;background:var(--surface-2);}
.ml-thumb-placeholder{width:100%;aspect-ratio:4/3;display:flex;align-items:center;justify-content:center;
    background:var(--surface-2);color:var(--border);font-size:2rem;}
.ml-card-body{padding:10px 12px;flex:1;}
.ml-label{font-size:.85rem;font-weight:600;color:var(--text);
    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:3px;}
.ml-key{font-size:.72rem;font-family:monospace;color:var(--text-muted);
    background:var(--surface-2);padding:2px 6px;border-radius:4px;
    display:inline-block;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.ml-meta{font-size:.75rem;color:var(--text-muted);margin-top:5px;}
.ml-card-footer{padding:8px 12px;border-top:1px solid var(--border);
    display:flex;gap:6px;justify-content:flex-end;}
[data-theme="dark"] .ml-card{background:#1e2022;}
[data-theme="dark"] .ml-card-footer{border-color:#3d4349;}
[data-theme="dark"] .ml-thumb-placeholder{background:#2c3034;}
[data-theme="dark"] .ml-key{background:#2c3034;}

/* ── Upload drop zone ────────────────────────────────────────────────────── */
.ml-dropzone{border:2px dashed var(--border);border-radius:var(--radius);padding:40px 20px;
    text-align:center;cursor:pointer;transition:var(--transition);background:var(--surface-2);}
.ml-dropzone:hover,.ml-dropzone.drag-over{border-color:var(--red);background:var(--red-soft);}
.ml-dropzone i{font-size:2.2rem;color:var(--border);margin-bottom:10px;display:block;}
.ml-dropzone p{margin:0;font-size:.87rem;color:var(--text-muted);}
.ml-dropzone strong{color:var(--red);}
#ml_file_input{display:none;}
.ml-preview-wrap{margin-top:14px;display:none;}
.ml-preview-img{max-height:160px;max-width:100%;border-radius:var(--radius-xs);
    border:1px solid var(--border);object-fit:contain;}

/* ── Responsive ──────────────────────────────────────────────────────────── */
@media(max-width:640px){
    .page-header{padding:16px 16px 0;}
    .settings-tabs{padding:0 16px;}
    .tab-content{padding:0 16px 20px;}
    .jc-form-grid{grid-template-columns:1fr;}
    .ml-grid{grid-template-columns:repeat(auto-fill,minmax(150px,1fr));}
}
</style>

<!-- ═══════════════════════════════════════════════════════════════════════════
     FRAGMENT HTML
══════════════════════════════════════════════════════════════════════════════ -->
<div class="settings-container">

    <!-- Page Header -->
    <div class="page-header">
        <div>
            <h1 class="page-title">
                <i class="fas fa-pen-to-square me-2" style="color:var(--red);"></i>Content Manager
            </h1>
            <p class="page-subtitle">Manage announcements, page content, and media assets</p>
        </div>
        <button class="btn-save" onclick="openAddAnnouncementModal()">
            <i class="fas fa-plus me-1"></i> Add New
        </button>
    </div>

    <!-- Tab Bar -->
    <div class="settings-tabs">
        <button class="tab-btn <?= $active_tab === 'announcements' ? 'active' : '' ?>"
                data-tab="announcements">
            <i class="fas fa-bullhorn me-1"></i> Announcements
        </button>
        <button class="tab-btn <?= $active_tab === 'media' ? 'active' : '' ?>"
                data-tab="media">
            <i class="fas fa-images me-1"></i> Media Library
        </button>
    </div>

    <!-- ── ANNOUNCEMENTS TAB ──────────────────────────────────────────────── -->
    <div class="tab-content <?= $active_tab === 'announcements' ? 'active' : '' ?>"
         id="announcements-tab">
        <div class="settings-card">
            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-bullhorn"></i> Announcements
                </div>
                <p class="card-subtitle">
                    Time-bound display banners shown on member, trainer, or admin dashboards.
                    These are separate from push notifications in Communications.
                </p>
            </div>
            <div class="card-body">

                <!-- Toolbar -->
                <form id="cmsFilterForm" method="GET" onsubmit="triggerFilter(); return false;"
                      style="display:contents;">
                    <input type="hidden" name="tab" value="announcements">
                    <div class="cms-toolbar">
                        <input type="text" name="search" id="cmsSearch"
                               value="<?= htmlspecialchars($search) ?>"
                               placeholder="Search title or message…"
                               class="form-control"
                               style="max-width:280px;">
                        <select name="status" id="cmsStatus" class="form-select" style="max-width:150px;"
                                onchange="triggerFilter()">
                            <option value=""        <?= $filter_status === ''         ? 'selected' : '' ?>>All Status</option>
                            <option value="active"  <?= $filter_status === 'active'   ? 'selected' : '' ?>>Active</option>
                            <option value="inactive"<?= $filter_status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                        <a href="#" onclick="loadContent('cms.php','CMS');return false;"
                           class="btn btn-outline-secondary btn-sm" title="Reset filters">
                            <i class="fas fa-redo-alt"></i> Reset
                        </a>
                        <span class="ms-auto" style="font-size:.83rem;color:var(--text-muted);">
                            <?= $total ?> record<?= $total !== 1 ? 's' : '' ?> found
                        </span>
                    </div>
                </form>

                <!-- Table -->
                <div style="overflow-x:auto;">
                    <table class="at-table">
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Message</th>
                                <th>Target</th>
                                <th>Date Range</th>
                                <th>Status</th>
                                <th>Created By</th>
                                <th style="text-align:center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($rows): foreach ($rows as $row): ?>
                        <tr>
                            <!-- Title -->
                            <td style="font-weight:600;max-width:200px;">
                                <?= htmlspecialchars($row['title']) ?>
                            </td>

                            <!-- Message preview -->
                            <td style="max-width:260px;">
                                <span style="color:var(--text-muted);font-size:.83rem;
                                    display:-webkit-box;-webkit-line-clamp:2;line-clamp:2;-webkit-box-orient:vertical;
                                    overflow:hidden;">
                                    <?= htmlspecialchars(strip_tags($row['content_value'])) ?>
                                </span>
                            </td>

                            <!-- Target role -->
                            <td>
                                <?php
                                $role_classes = [
                                    'all'     => 'at-blue',
                                    'member'  => 'at-green',
                                    'trainer' => 'at-amber',
                                    'admin'   => 'at-red',
                                ];
                                $rc = $role_classes[$row['target_role']] ?? 'at-gray';
                                ?>
                                <span class="at-badge <?= $rc ?>">
                                    <?= ucfirst(htmlspecialchars($row['target_role'])) ?>
                                </span>
                            </td>

                            <!-- Date range -->
                            <td>
                                <?php if ($row['start_date'] || $row['end_date']): ?>
                                <span class="date-range">
                                    <i class="fas fa-calendar-alt"></i>
                                    <?= $row['start_date'] ? htmlspecialchars($row['start_date']) : '—' ?>
                                    &rarr;
                                    <?= $row['end_date'] ? htmlspecialchars($row['end_date']) : '∞' ?>
                                </span>
                                <?php else: ?>
                                <span style="color:var(--text-muted);font-size:.82rem;">Always</span>
                                <?php endif; ?>
                            </td>

                            <!-- Status -->
                            <td>
                                <?php if ($row['is_active']): ?>
                                <span class="at-badge at-green">
                                    <i class="fas fa-circle" style="font-size:7px;"></i> Active
                                </span>
                                <?php else: ?>
                                <span class="at-badge at-gray">
                                    <i class="fas fa-circle" style="font-size:7px;"></i> Inactive
                                </span>
                                <?php endif; ?>
                            </td>

                            <!-- Created By -->
                            <td style="font-size:.82rem;color:var(--text-muted);">
                                <?= htmlspecialchars($row['created_by_name']) ?><br>
                                <span style="font-size:.78rem;">
                                    <?= formatDate($row['created_at']) ?>
                                </span>
                            </td>

                            <!-- Actions -->
                            <td style="text-align:center;">
                                <div style="display:flex;gap:5px;justify-content:center;">
                                    <!-- Toggle active/inactive -->
                                    <button class="bm-icon-btn bm-icon-btn-toggle"
                                            title="<?= $row['is_active'] ? 'Deactivate' : 'Activate' ?>"
                                            onclick="toggleContent(<?= (int)$row['content_id'] ?>, 'announcements')">
                                        <i class="fas fa-<?= $row['is_active'] ? 'eye-slash' : 'eye' ?>"></i>
                                    </button>
                                    <!-- Edit -->
                                    <button class="bm-icon-btn bm-icon-btn-edit edit-btn"
                                            title="Edit"
                                            data-item='<?= json_encode($row, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>'>
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <!-- Delete -->
                                    <button class="bm-icon-btn bm-icon-btn-delete"
                                            title="Delete"
                                            onclick="deleteContent(<?= (int)$row['content_id'] ?>)">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; else: ?>
                        <tr><td colspan="7">
                            <div class="mbr-empty">
                                <div class="mbr-empty-icon"><i class="fas fa-bullhorn"></i></div>
                                <h4>No announcements found</h4>
                                <p>
                                    <?= $search ? 'Try a different search term, or ' : '' ?>
                                    Click <strong>Add New</strong> to create your first announcement.
                                </p>
                            </div>
                        </td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div><!-- /overflow-x -->

                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                <div class="at-pagination">
                    <button class="at-pg" onclick="goToPage(1)"
                            <?= $page <= 1 ? 'disabled' : '' ?>>
                        <i class="fas fa-angle-double-left"></i>
                    </button>
                    <button class="at-pg" onclick="goToPage(<?= $page - 1 ?>)"
                            <?= $page <= 1 ? 'disabled' : '' ?>>
                        <i class="fas fa-angle-left"></i>
                    </button>
                    <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                    <button class="at-pg <?= $i === $page ? 'active' : '' ?>"
                            onclick="goToPage(<?= $i ?>)"><?= $i ?></button>
                    <?php endfor; ?>
                    <button class="at-pg" onclick="goToPage(<?= $page + 1 ?>)"
                            <?= $page >= $total_pages ? 'disabled' : '' ?>>
                        <i class="fas fa-angle-right"></i>
                    </button>
                    <button class="at-pg" onclick="goToPage(<?= $total_pages ?>)"
                            <?= $page >= $total_pages ? 'disabled' : '' ?>>
                        <i class="fas fa-angle-double-right"></i>
                    </button>
                    <span class="at-pg-info">Page <?= $page ?> of <?= $total_pages ?></span>
                </div>
                <?php endif; ?>

            </div><!-- /card-body -->
        </div><!-- /settings-card -->
    </div><!-- /announcements-tab -->

    <!-- ── MEDIA LIBRARY TAB ─────────────────────────────────────────────── -->
    <div class="tab-content <?= $active_tab === 'media' ? 'active' : '' ?>"
         id="media-tab">
        <div class="settings-card">
            <div class="card-header">
                <div class="card-title"><i class="fas fa-images"></i> Media Library</div>
                <p class="card-subtitle">
                    Upload and manage images used across the platform.
                    Max 5 MB per file — jpg, png, gif, webp only.
                </p>
            </div>
            <div class="card-body">

                <!-- Unified Media Picker Component -->
                <?php
                $ml_api_base = 'cms.php?action=';
                $ml_context  = 'cms'; // vs 'builder' in page_builder.php
                $media_picker_file = __DIR__ . '/partials/media_picker.php';
                if (file_exists($media_picker_file)) {
                    require_once $media_picker_file;
                    if (function_exists('renderMediaPicker')) {
                        renderMediaPicker([
                            'items'         => $media_items,
                            'active_folder' => $media_folder_filter,
                            'api_base'      => $ml_api_base,
                            'context'       => $ml_context,
                            'selectable'    => false,
                        ]);
                    } else {
                        echo '<p class="alert alert-warning">Media Picker component not available.</p>';
                    }
                } else {
                    echo '<p class="alert alert-warning">Media Picker file not found.</p>';
                }
                ?>

            </div>
        </div>
    </div>

</div><!-- /settings-container -->


<!-- ═══════════════════════════════════════════════════════════════════════════
     UPLOAD MEDIA MODAL
══════════════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="uploadMediaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">

            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title">
                    <i class="fas fa-cloud-upload-alt me-2"></i>
                    <span id="um_modal_title">Upload Image</span>
                </div>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="jc-modal-body">
                <!-- hidden: populated by openReplaceModal -->
                <input type="hidden" id="um_media_id" value="">

                <div class="jc-form-grid">

                    <!-- Media Key -->
                    <div class="jc-form-group">
                        <label class="jc-label">
                            Media Key <span class="jc-required">*</span>
                        </label>
                        <input type="text" id="um_media_key" class="jc-input"
                               placeholder="e.g. hero_banner">
                        <span class="jc-hint">Unique identifier referenced in code (no spaces)</span>
                    </div>

                    <!-- Label -->
                    <div class="jc-form-group">
                        <label class="jc-label">
                            Label <span class="jc-required">*</span>
                        </label>
                        <input type="text" id="um_label" class="jc-input"
                               placeholder="e.g. Hero Banner Image">
                    </div>

                    <!-- Alt text -->
                    <div class="jc-form-group span-2">
                        <label class="jc-label">Alt Text</label>
                        <input type="text" id="um_alt_text" class="jc-input"
                               placeholder="Describe the image for accessibility">
                    </div>

                    <!-- Drop zone -->
                    <div class="jc-form-group span-2">
                        <label class="jc-label">
                            File <span class="jc-required">*</span>
                        </label>
                        <div class="ml-dropzone" id="ml_dropzone"
                             onclick="document.getElementById('ml_file_input').click()"
                             ondragover="event.preventDefault();this.classList.add('drag-over')"
                             ondragleave="this.classList.remove('drag-over')"
                             ondrop="handleDrop(event)">
                            <i class="fas fa-cloud-upload-alt"></i>
                            <p>
                                <strong>Click to browse</strong> or drag &amp; drop here<br>
                                <span style="font-size:.78rem;">jpg, png, gif, webp &bull; max 2 MB</span>
                            </p>
                        </div>
                        <input type="file" id="ml_file_input" accept="image/jpeg,image/png,image/gif,image/webp"
                               onchange="previewMedia(this)">
                        <div class="ml-preview-wrap" id="ml_preview_wrap">
                            <img id="ml_preview_img" class="ml-preview-img" src="" alt="Preview">
                            <div style="margin-top:6px;font-size:.8rem;color:var(--text-muted);"
                                 id="ml_preview_name"></div>
                        </div>
                    </div>

                </div>
            </div>

            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button type="button" class="jc-btn jc-btn--red" id="umSaveBtn"
                        onclick="saveMedia(this)">
                    <i class="fas fa-upload"></i> Upload
                </button>
            </div>

        </div>
    </div>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     EDIT PAGE CONTENT MODAL
══════════════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="editPageContentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">

            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title">
                    <i class="fas fa-edit"></i>
                    Edit: <span id="pc_modal_title" style="font-weight:400;margin-left:4px;"></span>
                </div>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="jc-modal-body">
                <input type="hidden" id="pc_content_id">
                <input type="hidden" id="pc_content_key">
                <input type="hidden" id="pc_content_type">

                <div class="jc-form-grid">

                    <!-- Key (read-only display) -->
                    <div class="jc-form-group span-2">
                        <label class="jc-label">Content Key <span style="color:var(--text-muted);font-weight:400;">(fixed — cannot change)</span></label>
                        <input type="text" id="pc_key_display" class="jc-input"
                               readonly style="background:var(--surface-2);cursor:not-allowed;font-family:monospace;font-size:.82rem;">
                    </div>

                    <!-- Title -->
                    <div class="jc-form-group span-2">
                        <label class="jc-label">Title <span class="jc-required">*</span></label>
                        <input type="text" id="pc_title" class="jc-input">
                    </div>

                    <!-- Content value — textarea for text, larger for html -->
                    <div class="jc-form-group span-2">
                        <label class="jc-label">
                            Content Value <span class="jc-required">*</span>
                            <span id="pc_type_hint" style="color:var(--text-muted);font-weight:400;"></span>
                        </label>
                        <textarea id="pc_content_value" class="jc-textarea" rows="6"
                                  placeholder="Enter content…"></textarea>
                    </div>

                    <!-- Target role | Status -->
                    <div class="jc-form-group">
                        <label class="jc-label">Target Audience</label>
                        <select id="pc_target_role" class="jc-select">
                            <option value="all">All</option>
                            <option value="member">Members only</option>
                            <option value="trainer">Trainers only</option>
                            <option value="admin">Admin only</option>
                        </select>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label">Status</label>
                        <select id="pc_is_active" class="jc-select">
                            <option value="1">Active</option>
                            <option value="0">Inactive</option>
                        </select>
                    </div>

                    <!-- Display order -->
                    <div class="jc-form-group">
                        <label class="jc-label">Display Order</label>
                        <input type="number" id="pc_display_order" class="jc-input" min="0" max="999">
                        <span class="jc-hint">Lower number = shown first</span>
                    </div>

                </div>
            </div>

            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button type="button" class="jc-btn jc-btn--red" id="pcSaveBtn"
                        onclick="savePageContent(this)">
                    <i class="fas fa-save"></i> Save Changes
                </button>
            </div>

        </div>
    </div>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     ADD ANNOUNCEMENT MODAL
══════════════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="addContentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">

            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title">
                    <i class="fas fa-plus-circle"></i> Add Announcement
                </div>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="jc-modal-body">
                <div id="addAnnForm">
                    <!-- Row 1: Title (full width) -->
                    <div class="jc-form-grid">
                        <div class="jc-form-group span-2">
                            <label class="jc-label">Title <span class="jc-required">*</span></label>
                            <input type="text" id="add_title" class="jc-input"
                                   placeholder="e.g. Gym Closed on December 25">
                        </div>

                        <!-- Row 2: Message body (full width) -->
                        <div class="jc-form-group span-2">
                            <label class="jc-label">Message <span class="jc-required">*</span></label>
                            <textarea id="add_content_value" class="jc-textarea" rows="4"
                                      placeholder="Announcement body text shown to the selected audience…"></textarea>
                        </div>

                        <!-- Row 3: Target role | Status -->
                        <div class="jc-form-group">
                            <label class="jc-label">Target Audience <span class="jc-required">*</span></label>
                            <select id="add_target_role" class="jc-select">
                                <option value="all">All (Members + Trainers)</option>
                                <option value="member">Members only</option>
                                <option value="trainer">Trainers only</option>
                                <option value="admin">Admin only</option>
                            </select>
                        </div>
                        <div class="jc-form-group">
                            <label class="jc-label">Status</label>
                            <select id="add_is_active" class="jc-select">
                                <option value="1">Active</option>
                                <option value="0">Inactive (draft)</option>
                            </select>
                        </div>

                        <!-- Row 4: Start date | End date -->
                        <div class="jc-form-group">
                            <label class="jc-label">Start Date</label>
                            <input type="date" id="add_start_date" class="jc-input">
                            <span class="jc-hint">Leave blank to show immediately</span>
                        </div>
                        <div class="jc-form-group">
                            <label class="jc-label">End Date</label>
                            <input type="date" id="add_end_date" class="jc-input">
                            <span class="jc-hint">Leave blank to show indefinitely</span>
                        </div>

                        <!-- Row 5: Display order -->
                        <div class="jc-form-group">
                            <label class="jc-label">Display Order</label>
                            <input type="number" id="add_display_order" class="jc-input"
                                   value="0" min="0" max="999">
                            <span class="jc-hint">Lower number = shown first</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button type="button" class="jc-btn jc-btn--red" id="addSaveBtn"
                        onclick="saveAnnouncement(this, 'add')">
                    <i class="fas fa-save"></i> Save Announcement
                </button>
            </div>

        </div>
    </div>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     EDIT ANNOUNCEMENT MODAL
══════════════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="editContentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">

            <div class="jc-modal-header jc-modal-header--red">
                <div class="jc-modal-title">
                    <i class="fas fa-edit"></i> Edit Announcement
                </div>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="jc-modal-body">
                <!-- Hidden fields carry the content_id and immutable fields -->
                <input type="hidden" id="edit_content_id">
                <input type="hidden" id="edit_content_key">
                <input type="hidden" id="edit_content_type" value="announcement">

                <div class="jc-form-grid">
                    <div class="jc-form-group span-2">
                        <label class="jc-label">Title <span class="jc-required">*</span></label>
                        <input type="text" id="edit_title" class="jc-input">
                    </div>

                    <div class="jc-form-group span-2">
                        <label class="jc-label">Message <span class="jc-required">*</span></label>
                        <textarea id="edit_content_value" class="jc-textarea" rows="4"></textarea>
                    </div>

                    <div class="jc-form-group">
                        <label class="jc-label">Target Audience <span class="jc-required">*</span></label>
                        <select id="edit_target_role" class="jc-select">
                            <option value="all">All (Members + Trainers)</option>
                            <option value="member">Members only</option>
                            <option value="trainer">Trainers only</option>
                            <option value="admin">Admin only</option>
                        </select>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label">Status</label>
                        <select id="edit_is_active" class="jc-select">
                            <option value="1">Active</option>
                            <option value="0">Inactive (draft)</option>
                        </select>
                    </div>

                    <div class="jc-form-group">
                        <label class="jc-label">Start Date</label>
                        <input type="date" id="edit_start_date" class="jc-input">
                        <span class="jc-hint">Leave blank to show immediately</span>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label">End Date</label>
                        <input type="date" id="edit_end_date" class="jc-input">
                        <span class="jc-hint">Leave blank to show indefinitely</span>
                    </div>

                    <div class="jc-form-group">
                        <label class="jc-label">Display Order</label>
                        <input type="number" id="edit_display_order" class="jc-input"
                               min="0" max="999">
                        <span class="jc-hint">Lower number = shown first</span>
                    </div>
                </div>
            </div>

            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">
                    Cancel
                </button>
                <button type="button" class="jc-btn jc-btn--red" id="editSaveBtn"
                        onclick="saveAnnouncement(this, 'edit')">
                    <i class="fas fa-save"></i> Save Changes
                </button>
            </div>

        </div>
    </div>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     JAVASCRIPT
══════════════════════════════════════════════════════════════════════════════ -->
<script>
// ============================================
// CMS MANAGER - CLEAN VERSION
// ============================================

(function() {
    'use strict';
    
    // Only initialize once
    if (window._cmsInitialized) return;
    window._cmsInitialized = true;
    
    // Toast notification
    const Toast = Swal.mixin({
        toast: true, position: 'top-end',
        showConfirmButton: false, timer: 3000, timerProgressBar: true
    });
    
    // Make functions globally available
    window.cmsToast = Toast;
    
    // ============================================
    // TAB SWITCHING
    // ============================================
    function switchToTab(tabName) {
        const container = document.querySelector('.settings-container');
        if (!container) return;
        
        container.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
        container.querySelectorAll('.tab-content').forEach(content => content.classList.remove('active'));
        
        const activeBtn = container.querySelector(`.tab-btn[data-tab="${tabName}"]`);
        if (activeBtn) activeBtn.classList.add('active');
        
        const activeContent = document.getElementById(`${tabName}-tab`);
        if (activeContent) activeContent.classList.add('active');
        
        window.location.hash = tabName;
    }
    
    // Event delegation for tabs
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.tab-btn');
        if (btn) {
            e.preventDefault();
            const tab = btn.getAttribute('data-tab');
            if (tab) switchToTab(tab);
        }
    });
    
    // Restore active tab from hash
    function restoreActiveTab() {
        const hash = window.location.hash.replace('#', '');
        const validTabs = ['announcements', 'media'];
        const activeTab = validTabs.includes(hash) ? hash : 'announcements';
        setTimeout(() => switchToTab(activeTab), 50);
    }
    
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restoreActiveTab);
    } else {
        restoreActiveTab();
    }
    
    // ============================================
    // FILTER & PAGINATION
    // ============================================
    window.triggerFilter = function() {
        const form = document.getElementById('cmsFilterForm');
        if (!form) return;
        const params = new URLSearchParams(new FormData(form)).toString();
        const currentTab = document.querySelector('.tab-btn.active')?.getAttribute('data-tab') || 'announcements';
        if (typeof window.loadContent === 'function') {
            window.loadContent(`cms.php?tab=${currentTab}&${params}`, 'CMS');
        }
    };
    
    window.goToPage = function(page) {
        const form = document.getElementById('cmsFilterForm');
        const params = form ? new URLSearchParams(new FormData(form)) : new URLSearchParams();
        params.set('page', page);
        const currentTab = document.querySelector('.tab-btn.active')?.getAttribute('data-tab') || 'announcements';
        if (typeof window.loadContent === 'function') {
            window.loadContent(`cms.php?tab=${currentTab}&${params.toString()}`, 'CMS');
        }
    };
    
    // Search debounce
    const searchInput = document.getElementById('cmsSearch');
    if (searchInput) {
        let searchTimer;
        searchInput.addEventListener('input', function() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(window.triggerFilter, 350);
        });
    }
    
    // ============================================
    // AJAX HELPER
    // ============================================
    window.cmsAjax = function(action, formData, onSuccess) {
        fetch(`cms.php?action=${action}`, {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                Toast.fire({ icon: 'success', title: data.message || 'Done.' });
                if (typeof onSuccess === 'function') onSuccess(data);
            } else {
                Toast.fire({ icon: 'error', title: data.message || 'Something went wrong.' });
            }
        })
        .catch(err => {
            Toast.fire({ icon: 'error', title: 'Network error: ' + err.message });
        });
    };
    
    // ============================================
    // ANNOUNCEMENTS
    // ============================================
    window.openAddAnnouncementModal = function() {
        document.getElementById('add_title').value = '';
        document.getElementById('add_content_value').value = '';
        document.getElementById('add_target_role').value = 'all';
        document.getElementById('add_is_active').value = '1';
        document.getElementById('add_start_date').value = '';
        document.getElementById('add_end_date').value = '';
        document.getElementById('add_display_order').value = '0';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('addContentModal')).show();
    };
    
    window.saveAnnouncement = function(btn, mode) {
        const isEdit = mode === 'edit';
        const prefix = isEdit ? 'edit_' : 'add_';
        const title = document.getElementById(prefix + 'title').value.trim();
        const body = document.getElementById(prefix + 'content_value').value.trim();
        
        if (!title) { Toast.fire({ icon: 'warning', title: 'Title is required.' }); return; }
        if (!body) { Toast.fire({ icon: 'warning', title: 'Message is required.' }); return; }
        
        const fd = new FormData();
        fd.append('content_type', 'announcement');
        fd.append('title', title);
        fd.append('content_value', body);
        fd.append('target_role', document.getElementById(prefix + 'target_role').value);
        fd.append('is_active', document.getElementById(prefix + 'is_active').value);
        fd.append('start_date', document.getElementById(prefix + 'start_date').value);
        fd.append('end_date', document.getElementById(prefix + 'end_date').value);
        fd.append('display_order', document.getElementById(prefix + 'display_order').value);
        
        if (isEdit) {
            fd.append('content_id', document.getElementById('edit_content_id').value);
            fd.append('content_key', document.getElementById('edit_content_key').value);
        }
        
        const originalHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving…';
        
        window.cmsAjax('save_content', fd, function() {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            const modalId = isEdit ? 'editContentModal' : 'addContentModal';
            bootstrap.Modal.getInstance(document.getElementById(modalId))?.hide();
            if (typeof window.loadContent === 'function') {
                window.loadContent('cms.php', 'CMS');
            }
        });
    };
    
    window.deleteContent = function(id) {
        const dark = document.documentElement.getAttribute('data-theme') === 'dark';
        Swal.fire({
            title: 'Delete Announcement?',
            text: 'This announcement will be deactivated and hidden.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Yes, delete',
            cancelButtonText: 'Cancel',
            background: dark ? '#2c3034' : '#fff',
            color: dark ? '#f8f9fa' : '#212529'
        }).then(result => {
            if (!result.isConfirmed) return;
            const fd = new FormData();
            fd.append('content_id', id);
            window.cmsAjax('delete_content', fd, function() {
                if (typeof window.loadContent === 'function') {
                    window.loadContent('cms.php', 'CMS');
                }
            });
        });
    };
    
    window.toggleContent = function(id, context) {
        const fd = new FormData();
        fd.append('content_id', id);
        window.cmsAjax('toggle_content', fd, function() {
            const tab = context === 'content' ? 'content' : 'announcements';
            if (typeof window.loadContent === 'function') {
                window.loadContent(`cms.php?tab=${tab}`, 'CMS');
            }
        });
    };
    
    // ============================================
    // PAGE CONTENT
    // ============================================
    window.savePageContent = function(btn) {
        const title = document.getElementById('pc_title').value.trim();
        const val = document.getElementById('pc_content_value').value.trim();
        
        if (!title) { Toast.fire({ icon: 'warning', title: 'Title is required.' }); return; }
        if (!val) { Toast.fire({ icon: 'warning', title: 'Content value is required.' }); return; }
        
        const fd = new FormData();
        fd.append('content_id', document.getElementById('pc_content_id').value);
        fd.append('content_key', document.getElementById('pc_content_key').value);
        fd.append('content_type', document.getElementById('pc_content_type').value);
        fd.append('title', title);
        fd.append('content_value', val);
        fd.append('target_role', document.getElementById('pc_target_role').value);
        fd.append('is_active', document.getElementById('pc_is_active').value);
        fd.append('display_order', document.getElementById('pc_display_order').value);
        
        const originalHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving…';
        
        window.cmsAjax('save_content', fd, function() {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            bootstrap.Modal.getInstance(document.getElementById('editPageContentModal'))?.hide();
            if (typeof window.loadContent === 'function') {
                window.loadContent('cms.php?tab=content', 'CMS');
            }
        });
    };
    
    // ============================================
    // EDIT BUTTON HANDLERS
    // ============================================
    document.addEventListener('click', function(e) {
        // Edit announcement button
        const editBtn = e.target.closest('.edit-btn');
        if (editBtn) {
            const item = JSON.parse(editBtn.getAttribute('data-item'));
            document.getElementById('edit_content_id').value = item.content_id;
            document.getElementById('edit_content_key').value = item.content_key;
            document.getElementById('edit_title').value = item.title;
            document.getElementById('edit_content_value').value = item.content_value;
            document.getElementById('edit_target_role').value = item.target_role;
            document.getElementById('edit_is_active').value = item.is_active;
            document.getElementById('edit_start_date').value = item.start_date || '';
            document.getElementById('edit_end_date').value = item.end_date || '';
            document.getElementById('edit_display_order').value = item.display_order || 0;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('editContentModal')).show();
        }
        
        // Edit page content button
        const pcBtn = e.target.closest('.pc-edit-trigger');
        if (pcBtn) {
            const item = JSON.parse(pcBtn.getAttribute('data-item'));
            document.getElementById('pc_content_id').value = item.content_id;
            document.getElementById('pc_content_key').value = item.content_key;
            document.getElementById('pc_content_type').value = item.content_type;
            document.getElementById('pc_key_display').value = item.content_key;
            document.getElementById('pc_title').value = item.title;
            document.getElementById('pc_content_value').value = item.content_value;
            document.getElementById('pc_target_role').value = item.target_role;
            document.getElementById('pc_is_active').value = item.is_active;
            document.getElementById('pc_display_order').value = item.display_order || 0;
            document.getElementById('pc_modal_title').textContent = item.title;
            
            const hint = document.getElementById('pc_type_hint');
            if (item.content_type === 'html') {
                hint.textContent = '— HTML allowed';
                document.getElementById('pc_content_value').rows = 10;
            } else {
                hint.textContent = '— plain text only';
                document.getElementById('pc_content_value').rows = 5;
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('editPageContentModal')).show();
        }
    });
    
})();
</script>