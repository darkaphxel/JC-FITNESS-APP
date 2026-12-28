<?php
// /project_manager/page_builder_api.php
// AJAX endpoints for the standalone Visual Page Builder (page_builder.php).
// Mirrors the proven logic from page_builder_tab.php — same functions,
// same audit trail (logCmsAction), just renamed actions to match the new UI.
// ══════════════════════════════════════════════════════════════

require_once '../includes/config.php';
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
// cms_functions.php retired — logCmsAction() now lives in page_builder_functions.php
require_once '../includes/page_builder_functions.php';
// PB-C2/C3: single source of truth for block types ($block_meta, $pb_multi_instance)
require_once '../includes/block_meta.php';
if (!isset($block_meta) || !is_array($block_meta)) {
    $block_meta = [];
}
if (!isset($pb_multi_instance) || !is_array($pb_multi_instance)) {
    $pb_multi_instance = [];
}

if (!$session || !$session->isLoggedIn() || $session->getUserRole() !== 'project_manager') {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

if (!isset($session)) {
    $session = class_exists('Session')
        ? (method_exists('Session', 'getInstance') ? Session::getInstance() : new Session())
        : null;
}
$user_id = $session ? $session->getUserId() : 0;
if (!$user_id) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
    exit;
}

header('Content-Type: application/json');
$action = $_GET['action'] ?? '';

// CMS-1 — resolve the page_slug for this request from $_GET['slug'] (GET
// actions) or a JSON payload's page_slug field (POST actions), validated
// against the pages table via resolvePageSlug(). The literal '__site__'
// (CMS-3 nav/footer pseudo-page) passes through unchanged, bypassing the
// pages-table lookup — it's never a real listed page.
function pbResolveRequestSlug(?string $raw): string {
    if ($raw === '__site__') return '__site__';
    return resolvePageSlug($raw);
}

// ── save_draft (INSERT or UPDATE → saves as DRAFT) ──────────
if ($action === 'save_draft' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        if (!$payload) throw new Exception('Invalid JSON payload.');

        $section_id = (int)($payload['section_id'] ?? 0);
        $block_type = sanitize($payload['block_type'] ?? '');
        $page_slug  = pbResolveRequestSlug($payload['page_slug'] ?? null);

        // PB-C3: allow-list derived from block_meta.php — new block types
        // (e.g. RS-6 top_trainer) become saveable by editing block_meta only.
        $allowed = array_keys($block_meta);
        if (!in_array($block_type, $allowed, true)) {
            throw new Exception('Unknown block type.');
        }

        // ── Singleton guard ──────────────────────────────────────────────
        // Only `spacer` and `stats` are legitimately multi-instance. Every
        // other type renders as a singleton in index.php (it dedups to the
        // first/lowest-display_order row). Without this guard, re-adding a
        // singleton from the sidebar/"+" creates a fresh row instead of
        // editing the existing one — that's how the table accumulated 21
        // duplicate Pricing rows. On INSERT (section_id == 0), if an active
        // row of that type already exists, point the PM at it instead of
        // silently creating a duplicate. Editing (section_id > 0) skips this.
        // PB-C3: multi-instance list from block_meta.php ($pb_multi_instance)
        $multi_instance = $pb_multi_instance;
        if (!$section_id && !in_array($block_type, $multi_instance, true)) {
            $existing = Database::getInstance()->query(
                "SELECT COUNT(*) AS cnt FROM page_sections
                 WHERE page_slug = :slug AND block_type = :type AND is_active = 1 AND is_deleted = 0"
            )->bind(':slug', $page_slug)->bind(':type', $block_type)->single();
            if ((int)($existing['cnt'] ?? 0) > 0) {
                throw new Exception('A ' . $block_type . ' block already exists on this page. Edit the existing one instead of adding a new one.');
            }
        }

        $block_data = $payload['block_data'] ?? [];
        array_walk_recursive($block_data, function (&$val) {
            if (is_string($val)) $val = trim($val);
        });

        $data = [
            'section_id'    => $section_id ?: null,
            'page_slug'     => $page_slug,
            'block_type'    => $block_type,
            'block_data'    => $block_data,
        ];
        // Position and on-page state are only set when a block is added. An edit
        // (section_id > 0) never moves, archives or restores a section — those have
        // their own actions (reorder, archive_sections, restore_sections).
        if (!$section_id) {
            $data['display_order'] = (int)($payload['display_order'] ?? 999);
            $data['is_active']     = (int)($payload['is_active']     ?? 1);
        }

        $id = savePageSection($data, $user_id);
        echo json_encode([
            'success'    => true,
            'section_id' => $id,
            'message'    => ($section_id ? 'Block updated' : 'Block added') . ' — click Publish to go live.',
            'has_draft'  => true,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── publish — push all drafts live ──────────────────────────
if ($action === 'publish' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $slug  = pbResolveRequestSlug($_GET['slug'] ?? null);
        $count = publishPageSections($slug, $user_id);
        echo json_encode([
            'success' => true,
            'message' => $count . ' section' . ($count !== 1 ? 's' : '') . ' published to live site.',
            'count'   => $count,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── reorder ──────────────────────────────────────────────────
if ($action === 'reorder' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        if (!isset($payload['order']) || !is_array($payload['order'])) {
            throw new Exception('Missing order array.');
        }
        $slug = pbResolveRequestSlug($_GET['slug'] ?? null);
        reorderPageSections($payload['order'], $slug, $user_id);
        echo json_encode(['success' => true, 'has_draft' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── archive_sections / restore_sections ─────────────────────
// The Sections panel's Archive and Restore — one row, a bulk selection, or
// the canvas toolbar's Archive. Only sections on the requested page (?slug=)
// are touched; has_draft is that page's real draft state afterwards.
if (in_array($action, ['archive_sections', 'restore_sections'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $slug    = pbResolveRequestSlug($_GET['slug'] ?? null);
        $payload = json_decode(trim(file_get_contents('php://input')), true) ?: [];
        $ids     = array_values(array_filter(array_map('intval', (array)($payload['section_ids'] ?? []))));
        if (!$ids) throw new Exception('No sections selected.');

        if ($action === 'archive_sections') {
            $result = ['archived' => archivePageSections($ids, $slug, $user_id)];
        } else {
            $result = restoreArchivedSections($ids, $slug, $pb_multi_instance, $user_id);
            foreach ($result['skipped'] as &$skip) $skip['label'] = $block_meta[$skip['block_type']]['label'] ?? $skip['block_type'];
            unset($skip);
        }
        echo json_encode(['success' => true, 'has_draft' => hasDraftChanges($slug)] + $result);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── section_states — the Sections panel's rows (Live / Draft / Archived for
// every section on a page), so it can re-sync after edits, reorders, publishes ──
if ($action === 'section_states' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $slug = pbResolveRequestSlug($_GET['slug'] ?? null);
        echo json_encode(['success' => true, 'rows' => pbSectionPanelRows(getAllPageSections($slug)), 'has_draft' => hasDraftChanges($slug)]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── delete_section ──────────────────────────────────────────
if ($action === 'delete_section' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $id = (int)($_POST['section_id'] ?? 0);
        if (!$id) {
            $raw    = trim(file_get_contents('php://input'));
            $parsed = json_decode($raw, true);
            $id     = (int)($parsed['section_id'] ?? 0);
        }
        if (!$id) throw new Exception('Invalid ID.');
        deletePageSection($id, $user_id);
        echo json_encode(['success' => true, 'message' => 'Section removed.', 'has_draft' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── restore_section (Sprint 27) — undo a delete_section ──────
// Used when the freeform undo stack (_ffUndo, in pb_edit.js) tries to
// restore a snapshot that references a section whose block was deleted
// since that snapshot was taken. See applyFfSnapshot()'s missing-block
// branch for the client side of this round trip.
if ($action === 'restore_section' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw    = trim(file_get_contents('php://input'));
        $parsed = json_decode($raw, true);
        $id     = (int)($parsed['section_id'] ?? 0);
        if (!$id) throw new Exception('Invalid ID.');
        $blockType = restorePageSection($id, $user_id);
        echo json_encode(['success' => true, 'section_id' => $id, 'block_type' => $blockType]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── ff_add_element — add a freeform child element (F3a) ──────
if ($action === 'ff_add_element' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        if (!$payload) throw new Exception('Invalid JSON payload.');

        $section_id   = (int)($payload['section_id'] ?? 0);
        $element_type = ($payload['element_type'] ?? 'text') === 'image' ? 'image' : 'text';
        // any section on the page: a Freeform block, or a pre-made section's element layer
        if (!$section_id || !isElementHostSection($section_id)) {
            throw new Exception('That section is no longer on the page.');
        }

        $data = ['element_type' => $element_type];
        foreach (['pos_x','pos_y','width','height','z_index','mobile_order'] as $k) {
            if (isset($payload[$k])) $data[$k] = (int)$payload[$k];
        }
        if (isset($payload['content']))   $data['content']   = trim((string)$payload['content']);
        if (isset($payload['image_src'])) $data['image_src'] = trim((string)$payload['image_src']);
        if (isset($payload['image_alt'])) $data['image_alt'] = trim((string)$payload['image_alt']);
        if (isset($payload['text_style'])) {
            $ts = $payload['text_style'];
            if (is_array($ts)) $ts = json_encode($ts);
            if (is_string($ts) && json_decode($ts) !== null) $data['text_style'] = $ts;
        }

        $id = addFreeformElement($section_id, $data, $user_id);
        echo json_encode([
            'success'    => true,
            'element_id' => $id,
            'element'    => getFreeformElementById($id), // for reload-free injection
            'message'    => 'Element added — click Publish to go live.',
            'has_draft'  => true,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── ff_update_element — move/resize a freeform element (F3b) ──
if ($action === 'ff_update_element' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        if (!$payload) throw new Exception('Invalid JSON payload.');

        $element_id = (int)($payload['element_id'] ?? 0);
        if (!$element_id) throw new Exception('Missing element_id.');

        $data = [];
        foreach (['pos_x','pos_y','width','height','z_index','mobile_order'] as $k) {
            if (isset($payload[$k])) $data[$k] = (int)$payload[$k];
        }
        // F6/F7 — content / styling / image
        if (isset($payload['content']))   $data['content']   = (string)$payload['content'];
        if (isset($payload['image_src'])) $data['image_src'] = (string)$payload['image_src'];
        if (isset($payload['image_alt'])) $data['image_alt'] = (string)$payload['image_alt'];
        if (isset($payload['text_style'])) {
            $ts = $payload['text_style'];
            if (is_array($ts)) $ts = json_encode($ts);
            if (is_string($ts) && json_decode($ts) !== null) $data['text_style'] = $ts;
        }
        if (empty($data)) throw new Exception('Nothing to update.');

        updateFreeformElement($element_id, $data, $user_id);
        echo json_encode(['success' => true, 'message' => 'Element updated.', 'has_draft' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── ff_delete_element — remove a freeform element (F3c) ──────
if ($action === 'ff_delete_element' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        if (!$payload) throw new Exception('Invalid JSON payload.');

        $element_id = (int)($payload['element_id'] ?? 0);
        if (!$element_id) throw new Exception('Missing element_id.');

        deleteFreeformElement($element_id, $user_id);
        echo json_encode(['success' => true, 'message' => 'Element deleted.', 'has_draft' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── ff_apply_snapshot — revert a freeform block to a snapshot (F8 undo) ──
if ($action === 'ff_apply_snapshot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        if (!$payload) throw new Exception('Invalid JSON payload.');

        $section_id = (int)($payload['section_id'] ?? 0);
        if (!$section_id) throw new Exception('Missing section_id.');
        $elements = isset($payload['elements']) && is_array($payload['elements'])
            ? $payload['elements'] : [];

        applyFreeformSnapshot($section_id, $elements, $user_id);
        echo json_encode(['success' => true, 'message' => 'Reverted.', 'has_draft' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── save_alt ──────────────────────────────────────────────
if ($action === 'save_alt' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        $mid = (int)($payload['media_id'] ?? 0);
        $alt = sanitize($payload['alt_text'] ?? '');
        if (!$mid) throw new Exception('Invalid ID.');
        Database::getInstance()->query("UPDATE cms_media SET alt_text = :a WHERE media_id = :id")
            ->bind(':a', $alt)->bind(':id', $mid)->execute();
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── upload_media ─────────────────────────────────────────────
if ($action === 'upload_media' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (empty($_FILES['file']['name'])) throw new Exception('No file uploaded.');
        $file    = $_FILES['file'];
        $allowed = ['jpg','jpeg','png','gif','webp'];
        $ext     = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed))        throw new Exception('Only jpg, png, gif, webp allowed.');
        if ($file['size'] > 5242880)          throw new Exception('File must be under 5 MB.');
        if ($file['error'] !== UPLOAD_ERR_OK) throw new Exception('Upload error ' . $file['error'] . '.');

        $finfo    = new finfo(FILEINFO_MIME_TYPE);
        $mime     = $finfo->file($file['tmp_name']);
        $ok_mimes = ['image/jpeg','image/png','image/gif','image/webp'];
        if (!in_array($mime, $ok_mimes)) throw new Exception('Invalid file type detected.');

        $folder  = in_array($_POST['folder'] ?? '', ['hero','gallery','general'])
                   ? $_POST['folder'] : 'general';
        $dir     = UPLOAD_PATH . 'cms/' . $folder . '/';
        if (!is_dir($dir)) mkdir($dir, 0755, true);

        $fname   = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $dest    = $dir . $fname;
        if (!move_uploaded_file($file['tmp_name'], $dest)) throw new Exception('Could not save file.');

        $label    = sanitize($_POST['label']    ?? pathinfo($file['name'], PATHINFO_FILENAME));
        $alt      = sanitize($_POST['alt_text'] ?? '');
        $size_kb  = (int)round($file['size'] / 1024);
        $rel_path = 'cms/' . $folder . '/' . $fname;         // relative to UPLOAD_PATH
        $pub_url  = UPLOAD_URL . $rel_path;                  // full public URL via UPLOAD_URL

        $db = Database::getInstance();
        $db->query(
            "INSERT INTO cms_media
             (media_key, label, file_path, file_name, mime_type, file_size_kb, alt_text, folder, uploaded_by)
             VALUES (:k, :l, :p, :fn, :m, :s, :a, :f, :u)"
        )->bind(':k',  'pb_' . time() . '_' . bin2hex(random_bytes(2)))
         ->bind(':l',  $label)
         ->bind(':p',  'assets/uploads/' . $rel_path)        // stored as path relative to app root
         ->bind(':fn', $fname)
         ->bind(':m',  $mime)
         ->bind(':s',  $size_kb)
         ->bind(':a',  $alt)
         ->bind(':f',  $folder)
         ->bind(':u',  $user_id)
         ->execute();
        $mid = $db->lastInsertId();

        logCmsAction('PB_UPLOAD_MEDIA', $mid, $user_id, ['folder' => $folder, 'file' => $fname]);
        echo json_encode([
            'success'  => true,
            'media_id' => $mid,
            'src'      => $pub_url,
            'rel_path' => 'assets/uploads/' . $rel_path,
            'folder'   => $folder,
            'label'    => $label,
            'alt'      => $alt,
            'message'  => 'Uploaded successfully.',
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── delete_media ─────────────────────────────────────────────
if ($action === 'delete_media' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        $mid     = (int)($payload['media_id'] ?? $_POST['media_id'] ?? 0);
        if (!$mid) throw new Exception('Invalid ID.');

        $db   = Database::getInstance();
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

        logCmsAction('PB_DELETE_MEDIA', $mid, $user_id);
        echo json_encode(['success' => true, 'message' => 'Image removed from library.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── list_media ────────────────────────────────────────────────
if ($action === 'list_media' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $folder = $_GET['folder'] ?? 'all';
        $db     = Database::getInstance();
        $where  = ($folder !== 'all' && in_array($folder, ['hero','gallery','general']))
                  ? "WHERE is_active = 1 AND folder = :f"
                  : "WHERE is_active = 1";
        $q = $db->query(
            "SELECT media_id, label, file_path, alt_text, folder, file_size_kb
             FROM cms_media $where ORDER BY uploaded_at DESC"
        );
        if ($folder !== 'all') $q->bind(':f', $folder);
        $items = $q->resultSet();
        foreach ($items as &$item) {
            $item['src'] = UPLOAD_URL . ltrim(str_replace('assets/uploads/', '', $item['file_path']), '/');
        }
        echo json_encode(['success' => true, 'items' => $items]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ════════════════════════════════════════════════════════════════
//  SPRINT 3b.5 — list_sections (returns available block types for picker)
// ════════════════════════════════════════════════════════════════
if ($action === 'list_sections' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        // PB-C2: block types built from block_meta.php — was a hardcoded copy
        // that had already drifted (it was missing 'freeform'). Now any type
        // added to block_meta appears in the picker automatically.
        $types = [];
        foreach ($block_meta as $type => $meta) {
            $types[] = [
                'type'  => $type,
                'label' => $meta['label'],
                'icon'  => $meta['icon'],
                'multi' => in_array($type, $pb_multi_instance, true),
            ];
        }
        echo json_encode(['success' => true, 'items' => $types]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── bulk_delete ──────────────────────────────────────────────
if ($action === 'bulk_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true);
        $ids = $payload['section_ids'] ?? [];
        if (empty($ids) || !is_array($ids)) throw new Exception('No section IDs provided.');
        $deleted = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id <= 0) continue;
            deletePageSection($id, $user_id);
            $deleted++;
        }
        echo json_encode(['success' => true, 'deleted' => $deleted]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ════════════════════════════════════════════════════════════════
//  CMS-1 — PAGES
// ════════════════════════════════════════════════════════════════
if ($action === 'list_pages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        echo json_encode(['success' => true, 'items' => getPages()]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'add_page' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true) ?: [];
        $page    = createPage((string)($payload['page_slug'] ?? ''), (string)($payload['page_title'] ?? ''), $user_id);
        echo json_encode(['success' => true, 'page' => $page, 'message' => 'Page created.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'delete_page' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw     = trim(file_get_contents('php://input'));
        $payload = json_decode($raw, true) ?: [];
        $id      = (int)($payload['id'] ?? 0);
        if (!$id) throw new Exception('Invalid page ID.');
        deletePage($id, $user_id);
        echo json_encode(['success' => true, 'message' => 'Page deleted.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ════════════════════════════════════════════════════════════════
//  CMS-2 — VERSION HISTORY
// ════════════════════════════════════════════════════════════════
if ($action === 'get_section_history' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $id = (int)($_GET['section_id'] ?? 0);
        if (!$id) throw new Exception('Invalid section ID.');
        echo json_encode(['success' => true, 'items' => getSectionVersions($id)]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'revert_section' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw        = trim(file_get_contents('php://input'));
        $payload    = json_decode($raw, true) ?: [];
        $version_id = (int)($payload['version_id'] ?? 0);
        if (!$version_id) throw new Exception('Invalid version ID.');
        $section = revertSectionToVersion($version_id, $user_id);
        echo json_encode(['success' => true, 'section' => $section, 'has_draft' => true, 'message' => 'Reverted — click Publish to go live.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ════════════════════════════════════════════════════════════════
//  CMS-3 — SITE NAV / FOOTER
// ════════════════════════════════════════════════════════════════
if ($action === 'save_site_section' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $raw        = trim(file_get_contents('php://input'));
        $payload    = json_decode($raw, true);
        if (!$payload) throw new Exception('Invalid JSON payload.');
        $block_type = (string)($payload['block_type'] ?? '');
        $block_data = is_array($payload['block_data'] ?? null) ? $payload['block_data'] : [];
        $section_id = saveSiteSection($block_type, $block_data, $user_id);
        echo json_encode(['success' => true, 'section_id' => $section_id, 'message' => ucfirst($block_type) . ' saved and published.']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);