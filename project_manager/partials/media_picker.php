<?php
// /project_manager/partials/media_picker.php
// Unified Media Library component — used in:
//   page_builder.php sidebar (context=builder, selectable=true)
// (previously also embedded in the now-removed cms.php Media Library tab)
// ══════════════════════════════════════════════════════════

/**
 * @param array $opts {
 *   items:         array   - media rows from DB (already filtered by caller)
 *   active_folder: string  - 'all'|'hero'|'gallery'|'general'
 *   api_base:      string  - e.g. 'page_builder_api.php?action='
 *   context:       string  - 'builder' (see header note above for the retired 'cms' context)
 *   selectable:    bool    - if true, clicking a thumbnail fires onMediaPicked(item)
 * }
 */
if (!function_exists('renderMediaPicker')):
function renderMediaPicker(array $opts): void {
    $items         = $opts['items']         ?? [];
    $active_folder = $opts['active_folder'] ?? 'all';
    $api_base      = $opts['api_base']      ?? 'page_builder_api.php?action=';
    $context       = $opts['context']       ?? 'builder';
    $selectable    = $opts['selectable']    ?? false;
    $uid           = 'mp_' . $context; // unique prefix per context

    $folders = ['all' => 'All', 'hero' => 'Hero', 'gallery' => 'Gallery', 'general' => 'General'];
    $counts  = ['all' => 0, 'hero' => 0, 'gallery' => 0, 'general' => 0];
    foreach ($items as $m) {
        $counts['all']++;
        $f = $m['folder'] ?? 'general';
        if (isset($counts[$f])) $counts[$f]++;
    }

    $app_url = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
?>
<!-- ═══ UNIFIED MEDIA PICKER [<?= $context ?>] ═══ -->
<div class="ml-picker" id="<?= $uid ?>_wrap" data-context="<?= $context ?>">

    <!-- Toolbar -->
    <div class="ml-toolbar">
        <button class="ml-upload-btn" onclick="mlOpenUpload('<?= $uid ?>')">
            <i class="fas fa-cloud-upload-alt"></i> Upload Image
        </button>
        <div class="ml-search-wrap">
            <i class="fas fa-search ml-search-icon"></i>
            <input type="text" class="ml-search" id="<?= $uid ?>_search"
                   placeholder="Search images…"
                   oninput="mlSearch('<?= $uid ?>')">
        </div>
        <span class="ml-count" id="<?= $uid ?>_count">
            <?= $counts['all'] ?> file<?= $counts['all'] !== 1 ? 's' : '' ?>
        </span>
    </div>

    <!-- Folder Tabs -->
    <div class="ml-folder-tabs" id="<?= $uid ?>_tabs">
        <?php foreach ($folders as $key => $label): ?>
        <button class="ml-folder-tab <?= $active_folder === $key ? 'active' : '' ?>"
                data-folder="<?= $key ?>"
                onclick="mlSwitchFolder('<?= $uid ?>', '<?= $key ?>')">
            <?= $label ?>
            <span class="ml-tab-count"><?= $counts[$key] ?></span>
        </button>
        <?php endforeach; ?>
    </div>

    <!-- Grid -->
    <div class="ml-grid" id="<?= $uid ?>_grid">
        <?php if ($items): ?>
        <?php foreach ($items as $m):
            $src      = $app_url . '/' . $m['file_path'];
            $folder   = $m['folder'] ?? 'general';
            $mid      = (int)$m['media_id'];
            $label    = htmlspecialchars($m['label']);
            $alt      = htmlspecialchars($m['alt_text'] ?? '');
            $key      = htmlspecialchars($m['media_key'] ?? '');
            $size     = number_format($m['file_size_kb']) . ' KB';
            $ext      = strtoupper(pathinfo($m['file_name'] ?? '', PATHINFO_EXTENSION));
        ?>
        <div class="ml-card <?= $selectable ? 'ml-selectable' : '' ?>"
             data-id="<?= $mid ?>"
             data-folder="<?= $folder ?>"
             data-label="<?= strtolower($label) ?>"
             data-src="<?= htmlspecialchars($src) ?>"
             data-alt="<?= $alt ?>"
             <?php if ($selectable): ?>
             onclick="mlPick('<?= $uid ?>', <?= $mid ?>, '<?= htmlspecialchars($src, ENT_QUOTES) ?>', '<?= htmlspecialchars($alt, ENT_QUOTES) ?>')"
             <?php endif; ?>>

            <div class="ml-thumb-wrap">
                <img class="ml-thumb" src="<?= htmlspecialchars($src) ?>"
                     alt="<?= $alt ?: $label ?>" loading="lazy"
                     onerror="this.parentNode.innerHTML='<div class=\'ml-thumb-err\'><i class=\'fas fa-broken-image\'></i></div>'">
                <div class="ml-thumb-overlay">
                    <?php if ($selectable): ?>
                    <button class="ml-pick-btn" title="Use this image">
                        <i class="fas fa-check"></i> Select
                    </button>
                    <?php endif; ?>
                    <button class="ml-copy-btn" title="Copy URL"
                            onclick="event.stopPropagation();mlCopy('<?= htmlspecialchars($src, ENT_QUOTES) ?>')">
                        <i class="fas fa-link"></i>
                    </button>
                    <button class="ml-del-btn" title="Delete"
                            onclick="event.stopPropagation();mlDelete('<?= $uid ?>', <?= $mid ?>, '<?= htmlspecialchars(addslashes($label)) ?>', '<?= $api_base ?>')">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>

            <div class="ml-card-body">
                <div class="ml-label" title="<?= $label ?>"><?= $label ?></div>
                <div class="ml-meta">
                    <span class="ml-folder-badge ml-folder-<?= $folder ?>"><?= ucfirst($folder) ?></span>
                    <?= $size ?> · <?= $ext ?>
                </div>
                <!-- Inline alt text edit -->
                <input type="text" class="ml-alt-input"
                       placeholder="Alt text…"
                       value="<?= $alt ?>"
                       title="Edit alt text"
                       onclick="event.stopPropagation()"
                       onblur="mlSaveAlt('<?= $uid ?>', <?= $mid ?>, this.value, '<?= $api_base ?>')">
            </div>

        </div>
        <?php endforeach; ?>
        <?php else: ?>
        <div class="ml-empty" id="<?= $uid ?>_empty">
            <i class="fas fa-images"></i>
            <p>No images <?= $active_folder !== 'all' ? 'in ' . ucfirst($active_folder) . ' folder' : 'uploaded yet' ?>.</p>
            <button class="ml-upload-btn" onclick="mlOpenUpload('<?= $uid ?>')">
                <i class="fas fa-cloud-upload-alt"></i> Upload Now
            </button>
        </div>
        <?php endif; ?>
    </div><!-- /ml-grid -->

</div><!-- /ml-picker -->

<!-- ═══ UPLOAD PANEL (inline, appears above grid) ═══ -->
<div class="ml-upload-panel" id="<?= $uid ?>_upload" style="display:none;">
    <div class="ml-upload-panel-head">
        <span><i class="fas fa-cloud-upload-alt"></i> Upload Image</span>
        <button class="ml-upload-close" onclick="mlCloseUpload('<?= $uid ?>')">
            <i class="fas fa-times"></i>
        </button>
    </div>
    <div class="ml-upload-body">
        <!-- Folder selector -->
        <div class="ml-upload-row">
            <label class="ml-upload-label">Folder</label>
            <div class="ml-folder-btns" id="<?= $uid ?>_folder_btns">
                <?php foreach (['hero','gallery','general'] as $f): ?>
                <button class="ml-folder-pick-btn <?= $active_folder === $f ? 'active' : ($active_folder === 'all' && $f === 'general' ? 'active' : '') ?>"
                        data-folder="<?= $f ?>"
                        onclick="mlSetUploadFolder('<?= $uid ?>', '<?= $f ?>')">
                    <?= ucfirst($f) ?>
                </button>
                <?php endforeach; ?>
            </div>
            <input type="hidden" id="<?= $uid ?>_upload_folder"
                   value="<?= $active_folder === 'all' ? 'general' : $active_folder ?>">
        </div>
        <!-- Label -->
        <div class="ml-upload-row">
            <label class="ml-upload-label">Label</label>
            <input type="text" class="ml-upload-input" id="<?= $uid ?>_upload_label"
                   placeholder="e.g. Hero Background">
        </div>
        <!-- Alt text -->
        <div class="ml-upload-row">
            <label class="ml-upload-label">Alt Text</label>
            <input type="text" class="ml-upload-input" id="<?= $uid ?>_upload_alt"
                   placeholder="Describe the image for accessibility">
        </div>
        <!-- Dropzone -->
        <div class="ml-dropzone" id="<?= $uid ?>_dropzone"
             onclick="document.getElementById('<?= $uid ?>_file_input').click()"
             ondragover="event.preventDefault();this.classList.add('drag-over')"
             ondragleave="this.classList.remove('drag-over')"
             ondrop="event.preventDefault();this.classList.remove('drag-over');mlHandleDrop('<?= $uid ?>',event)">
            <i class="fas fa-cloud-upload-alt"></i>
            <p>Drag &amp; drop or <strong>click to browse</strong></p>
            <p class="ml-dropzone-hint">jpg · png · gif · webp · max 5 MB</p>
            <div class="ml-preview-wrap" id="<?= $uid ?>_file_preview" style="display:none;">
                <img id="<?= $uid ?>_preview_img" src="" alt="">
                <span id="<?= $uid ?>_preview_name"></span>
            </div>
        </div>
        <input type="file" id="<?= $uid ?>_file_input" accept="image/*" style="display:none"
               onchange="mlPreviewFile('<?= $uid ?>', this)">

        <div class="ml-upload-actions">
            <button class="ml-cancel-btn" onclick="mlCloseUpload('<?= $uid ?>')">Cancel</button>
            <button class="ml-submit-btn" id="<?= $uid ?>_submit_btn"
                    onclick="mlSubmitUpload('<?= $uid ?>', '<?= $api_base ?>')">
                <i class="fas fa-cloud-upload-alt"></i> Upload
            </button>
        </div>
        <div class="ml-upload-progress" id="<?= $uid ?>_progress" style="display:none;">
            <div class="ml-progress-bar" id="<?= $uid ?>_progress_bar"></div>
        </div>
    </div>
</div>

<?php
} // end renderMediaPicker()
endif; // function_exists('renderMediaPicker')
?>

<style>
/* ══ UNIFIED MEDIA PICKER STYLES ══════════════════════════════════════════ */
.ml-picker { display: flex; flex-direction: column; gap: 0; }

/* Toolbar */
.ml-toolbar {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 0 12px; flex-wrap: wrap;
}
.ml-upload-btn {
    display: flex; align-items: center; gap: 7px;
    padding: 8px 16px; border-radius: var(--radius-sm);
    background: var(--red); color: #fff; border: none;
    font-size: .82rem; font-weight: 600; cursor: pointer;
    transition: background var(--transition);
    font-family: inherit;
}
.ml-upload-btn:hover { background: var(--red-dark); }
.ml-search-wrap {
    position: relative; flex: 1; min-width: 160px; max-width: 280px;
}
.ml-search-icon {
    position: absolute; left: 10px; top: 50%; transform: translateY(-50%);
    color: var(--text-muted); font-size: .78rem; pointer-events: none;
}
.ml-search {
    width: 100%; padding: 7px 10px 7px 30px;
    border: 1px solid var(--border); border-radius: var(--radius-sm);
    background: var(--surface); color: var(--text); font-size: .82rem;
    font-family: inherit; transition: border-color var(--transition);
}
.ml-search:focus { outline: none; border-color: var(--red); }
.ml-count { font-size: .78rem; color: var(--text-muted); margin-left: auto; white-space: nowrap; }

/* Folder tabs */
.ml-folder-tabs {
    display: flex; gap: 4px; padding-bottom: 12px;
    border-bottom: 1px solid var(--border); flex-wrap: wrap;
}
.ml-folder-tab {
    display: flex; align-items: center; gap: 5px;
    padding: 5px 12px; border-radius: 20px;
    border: 1px solid var(--border); background: var(--surface);
    color: var(--text-muted); font-size: .78rem; cursor: pointer;
    transition: var(--transition); font-family: inherit;
}
.ml-folder-tab:hover { border-color: var(--red-mid); color: var(--red); background: var(--red-soft); }
.ml-folder-tab.active { background: var(--red); color: #fff; border-color: var(--red); }
.ml-tab-count {
    background: rgba(255,255,255,.25); color: inherit;
    font-size: .68rem; padding: 1px 5px; border-radius: 8px;
}
.ml-folder-tab:not(.active) .ml-tab-count { background: var(--surface-2); }

/* Grid */
.ml-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 10px; padding: 14px 0;
    min-height: 120px;
}
.ml-card {
    border: 1px solid var(--border); border-radius: var(--radius-sm);
    background: var(--surface); overflow: hidden;
    transition: box-shadow var(--transition), border-color var(--transition);
}
.ml-card:hover { box-shadow: var(--shadow-sm); border-color: var(--red-mid); }
.ml-selectable { cursor: pointer; }
.ml-selectable:hover { border-color: var(--red); }
.ml-selectable.selected { border: 2px solid var(--red); box-shadow: 0 0 0 2px var(--red-mid); }

/* Thumbnail */
.ml-thumb-wrap { position: relative; aspect-ratio: 4/3; overflow: hidden; background: var(--surface-2); }
.ml-thumb { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .2s; }
.ml-card:hover .ml-thumb { transform: scale(1.04); }
.ml-thumb-err { width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:var(--text-muted);font-size:1.5rem; }
.ml-thumb-overlay {
    position: absolute; inset: 0;
    background: rgba(0,0,0,.55);
    display: flex; align-items: center; justify-content: center; gap: 6px;
    opacity: 0; transition: opacity .15s;
    flex-wrap: wrap; padding: 6px;
}
.ml-card:hover .ml-thumb-overlay { opacity: 1; }
.ml-pick-btn, .ml-copy-btn, .ml-del-btn {
    padding: 5px 8px; border-radius: var(--radius-xs);
    border: none; font-size: .72rem; cursor: pointer;
    font-family: inherit; display: flex; align-items: center; gap: 4px;
    transition: background var(--transition);
}
.ml-pick-btn { background: var(--red); color: #fff; font-weight: 600; }
.ml-pick-btn:hover { background: var(--red-dark); }
.ml-copy-btn { background: rgba(255,255,255,.15); color: #fff; }
.ml-copy-btn:hover { background: rgba(255,255,255,.3); }
.ml-del-btn { background: rgba(220,53,69,.8); color: #fff; }
.ml-del-btn:hover { background: #dc3545; }

/* Card body */
.ml-card-body { padding: 7px 8px 8px; }
.ml-label {
    font-size: .78rem; font-weight: 600; color: var(--text);
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    margin-bottom: 3px;
}
.ml-meta { display: flex; align-items: center; gap: 5px; flex-wrap: wrap; margin-bottom: 5px; }
.ml-folder-badge {
    font-size: .62rem; font-weight: 700; padding: 1px 6px;
    border-radius: 8px; text-transform: uppercase; letter-spacing: .04em;
}
.ml-folder-hero    { background: #ffe4e6; color: #be123c; }
.ml-folder-gallery { background: #dbeafe; color: #1d4ed8; }
.ml-folder-general { background: var(--surface-2); color: var(--text-muted); }
.ml-meta > span:last-child { font-size: .7rem; color: var(--text-muted); }
.ml-alt-input {
    width: 100%; font-size: .72rem; padding: 3px 6px;
    border: 1px solid var(--border); border-radius: var(--radius-xs);
    background: var(--surface-2); color: var(--text-muted);
    font-family: inherit;
    transition: border-color var(--transition), background var(--transition);
}
.ml-alt-input:focus { outline: none; border-color: var(--red); background: var(--surface); color: var(--text); }

/* Empty state */
.ml-empty {
    grid-column: 1/-1; text-align: center; padding: 50px 20px;
    color: var(--text-muted);
}
.ml-empty i { font-size: 2.5rem; color: var(--border); margin-bottom: 12px; display: block; }
.ml-empty p { font-size: .85rem; margin-bottom: 14px; }

/* Upload Panel */
.ml-upload-panel {
    border: 1px solid var(--border); border-radius: var(--radius-sm);
    background: var(--surface); margin-bottom: 14px;
    overflow: hidden;
}
.ml-upload-panel-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 10px 14px; border-bottom: 1px solid var(--border);
    font-size: .82rem; font-weight: 600; color: var(--text);
    background: var(--surface-2);
}
.ml-upload-close {
    background: none; border: none; color: var(--text-muted);
    cursor: pointer; font-size: .9rem; padding: 2px 6px;
    transition: color var(--transition);
}
.ml-upload-close:hover { color: var(--red); }
.ml-upload-body { padding: 14px 16px; display: flex; flex-direction: column; gap: 10px; }
.ml-upload-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.ml-upload-label { font-size: .78rem; font-weight: 600; color: var(--text); min-width: 60px; }
.ml-upload-input {
    flex: 1; min-width: 160px; padding: 6px 10px;
    border: 1px solid var(--border); border-radius: var(--radius-xs);
    background: var(--surface); color: var(--text); font-size: .82rem;
    font-family: inherit; transition: border-color var(--transition);
}
.ml-upload-input:focus { outline: none; border-color: var(--red); }
.ml-folder-btns { display: flex; gap: 5px; flex-wrap: wrap; }
.ml-folder-pick-btn {
    padding: 4px 12px; border-radius: 16px;
    border: 1px solid var(--border); background: var(--surface);
    color: var(--text-muted); font-size: .78rem; cursor: pointer;
    font-family: inherit; transition: var(--transition);
}
.ml-folder-pick-btn:hover { border-color: var(--red-mid); color: var(--red); }
.ml-folder-pick-btn.active { background: var(--red); color: #fff; border-color: var(--red); }
.ml-dropzone {
    border: 2px dashed var(--border); border-radius: var(--radius-sm);
    padding: 24px 20px; text-align: center; cursor: pointer;
    transition: border-color var(--transition), background var(--transition);
    background: var(--surface-2);
}
.ml-dropzone:hover, .ml-dropzone.drag-over {
    border-color: var(--red); background: var(--red-soft);
}
.ml-dropzone i { font-size: 1.8rem; color: var(--text-muted); margin-bottom: 8px; display: block; }
.ml-dropzone p { font-size: .82rem; color: var(--text-muted); margin: 0 0 4px; }
.ml-dropzone-hint { font-size: .72rem !important; color: var(--text-light) !important; }
.ml-preview-wrap { margin-top: 10px; display: flex; align-items: center; gap: 10px; justify-content: center; }
.ml-preview-wrap img { max-height: 80px; max-width: 120px; border-radius: var(--radius-xs); object-fit: cover; }
.ml-preview-wrap span { font-size: .78rem; color: var(--text-muted); }
.ml-upload-actions { display: flex; gap: 8px; justify-content: flex-end; }
.ml-cancel-btn {
    padding: 7px 16px; border-radius: var(--radius-xs);
    border: 1px solid var(--border); background: var(--surface);
    color: var(--text-muted); font-size: .82rem; cursor: pointer;
    font-family: inherit; transition: var(--transition);
}
.ml-cancel-btn:hover { border-color: var(--red-mid); color: var(--red); }
.ml-submit-btn {
    padding: 7px 18px; border-radius: var(--radius-xs);
    border: none; background: var(--red); color: #fff;
    font-size: .82rem; font-weight: 600; cursor: pointer;
    font-family: inherit; transition: background var(--transition);
    display: flex; align-items: center; gap: 6px;
}
.ml-submit-btn:hover { background: var(--red-dark); }
.ml-submit-btn:disabled { opacity: .5; cursor: not-allowed; }
.ml-upload-progress { height: 4px; border-radius: 2px; background: var(--surface-2); overflow: hidden; }
.ml-progress-bar { height: 100%; background: var(--red); width: 0; transition: width .3s; }
/* ══ END MEDIA PICKER STYLES ══ */
</style>

<script>
/* ══ UNIFIED MEDIA PICKER JS ════════════════════════════════════════════ */
(function() {

// Switch folder tab — filters grid client-side
window.mlSwitchFolder = function(uid, folder) {
    // Update tab active state
    document.querySelectorAll('#' + uid + '_tabs .ml-folder-tab').forEach(function(t) {
        t.classList.toggle('active', t.dataset.folder === folder);
    });
    // Filter cards
    var cards = document.querySelectorAll('#' + uid + '_grid .ml-card');
    var visible = 0;
    cards.forEach(function(c) {
        var show = folder === 'all' || c.dataset.folder === folder;
        c.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    var countEl = document.getElementById(uid + '_count');
    if (countEl) countEl.textContent = visible + ' file' + (visible !== 1 ? 's' : '');
    // Show empty state if needed
    var empty = document.getElementById(uid + '_empty');
    if (empty) empty.style.display = visible === 0 ? 'block' : 'none';
    // Update upload panel default folder
    var fInput = document.getElementById(uid + '_upload_folder');
    if (fInput && folder !== 'all') {
        fInput.value = folder;
        document.querySelectorAll('#' + uid + '_folder_btns .ml-folder-pick-btn').forEach(function(b) {
            b.classList.toggle('active', b.dataset.folder === folder);
        });
    }
};

// Search filter — client-side
window.mlSearch = function(uid) {
    var q = (document.getElementById(uid + '_search').value || '').toLowerCase().trim();
    var cards = document.querySelectorAll('#' + uid + '_grid .ml-card');
    var visible = 0;
    // Get active folder
    var activeTab = document.querySelector('#' + uid + '_tabs .ml-folder-tab.active');
    var folder = activeTab ? activeTab.dataset.folder : 'all';
    cards.forEach(function(c) {
        var matchFolder = folder === 'all' || c.dataset.folder === folder;
        var matchSearch = !q || (c.dataset.label || '').includes(q);
        var show = matchFolder && matchSearch;
        c.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    var countEl = document.getElementById(uid + '_count');
    if (countEl) countEl.textContent = visible + ' file' + (visible !== 1 ? 's' : '');
};

// Open/close upload panel
window.mlOpenUpload = function(uid) {
    var panel = document.getElementById(uid + '_upload');
    if (panel) { panel.style.display = 'block'; panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
};
window.mlCloseUpload = function(uid) {
    var panel = document.getElementById(uid + '_upload');
    if (panel) panel.style.display = 'none';
    // Reset
    var fi = document.getElementById(uid + '_file_input');
    if (fi) fi.value = '';
    var prev = document.getElementById(uid + '_file_preview');
    if (prev) prev.style.display = 'none';
    var bar = document.getElementById(uid + '_progress_bar');
    if (bar) { bar.style.width = '0'; bar.parentNode.style.display = 'none'; }
};

// Set upload folder
window.mlSetUploadFolder = function(uid, folder) {
    var input = document.getElementById(uid + '_upload_folder');
    if (input) input.value = folder;
    document.querySelectorAll('#' + uid + '_folder_btns .ml-folder-pick-btn').forEach(function(b) {
        b.classList.toggle('active', b.dataset.folder === folder);
    });
};

// Preview file before upload
window.mlPreviewFile = function(uid, input) {
    if (!input.files || !input.files[0]) return;
    var file = input.files[0];
    var prev = document.getElementById(uid + '_file_preview');
    var img  = document.getElementById(uid + '_preview_img');
    var name = document.getElementById(uid + '_preview_name');
    if (!prev || !img) return;
    var reader = new FileReader();
    reader.onload = function(e) {
        img.src = e.target.result;
        if (name) name.textContent = file.name + ' (' + Math.round(file.size / 1024) + ' KB)';
        prev.style.display = 'flex';
    };
    reader.readAsDataURL(file);
    // Auto-fill label if empty
    var labelInput = document.getElementById(uid + '_upload_label');
    if (labelInput && !labelInput.value) {
        labelInput.value = file.name.replace(/\.[^.]+$/, '').replace(/[-_]/g, ' ');
    }
};

// Handle drop onto dropzone
window.mlHandleDrop = function(uid, event) {
    var fi = document.getElementById(uid + '_file_input');
    if (fi && event.dataTransfer.files.length) {
        fi.files = event.dataTransfer.files;
        mlPreviewFile(uid, fi);
    }
};

// Submit upload
window.mlSubmitUpload = function(uid, apiBase) {
    var fi     = document.getElementById(uid + '_file_input');
    var folder = (document.getElementById(uid + '_upload_folder') || {}).value || 'general';
    var label  = (document.getElementById(uid + '_upload_label') || {}).value || '';
    var alt    = (document.getElementById(uid + '_upload_alt')   || {}).value || '';
    var btn    = document.getElementById(uid + '_submit_btn');
    var prog   = document.getElementById(uid + '_progress');
    var bar    = document.getElementById(uid + '_progress_bar');

    if (!fi || !fi.files || !fi.files[0]) {
        alert('Please select a file first.'); return;
    }

    var fd = new FormData();
    fd.append('file', fi.files[0]);
    fd.append('folder', folder);
    fd.append('label', label);
    fd.append('alt_text', alt);

    if (btn) btn.disabled = true;
    if (prog) prog.style.display = 'block';
    if (bar)  bar.style.width = '30%';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', apiBase + 'upload_media');
    xhr.upload.onprogress = function(e) {
        if (e.lengthComputable && bar) bar.style.width = Math.round(e.loaded / e.total * 90) + '%';
    };
    xhr.onload = function() {
        if (bar) bar.style.width = '100%';
        try {
            var res = JSON.parse(xhr.responseText);
            if (res.success) {
                mlCloseUpload(uid);
                mlAddCardToGrid(uid, res);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Uploaded!', timer: 2000, showConfirmButton: false });
                }
            } else {
                alert(res.message || 'Upload failed.');
                if (btn) btn.disabled = false;
                if (prog) prog.style.display = 'none';
            }
        } catch(e) { alert('Unexpected response.'); if (btn) btn.disabled = false; }
    };
    xhr.onerror = function() { alert('Network error.'); if (btn) btn.disabled = false; };
    xhr.send(fd);
};

// Add newly uploaded card to grid (no page reload)
window.mlAddCardToGrid = function(uid, res) {
    var grid = document.getElementById(uid + '_grid');
    if (!grid) return;
    var empty = document.getElementById(uid + '_empty');
    if (empty) empty.style.display = 'none';

    var folder  = res.folder || 'general';
    var label   = (res.label || 'Untitled').replace(/</g,'&lt;');
    var src     = (res.src  || '').replace(/"/g,'&quot;');
    var alt     = (res.alt  || '').replace(/"/g,'&quot;');
    var mid     = parseInt(res.media_id) || 0;
    var apiBase = res._apiBase || ''; // set by caller context if needed

    var selectable = document.getElementById(uid + '_wrap') &&
                     document.getElementById(uid + '_wrap').dataset.context === 'builder';

    var card = document.createElement('div');
    card.className = 'ml-card' + (selectable ? ' ml-selectable' : '');
    card.dataset.id     = mid;
    card.dataset.folder = folder;
    card.dataset.label  = label.toLowerCase();
    card.dataset.src    = src;
    card.dataset.alt    = alt;
    if (selectable) card.onclick = function() { mlPick(uid, mid, src, alt); };

    card.innerHTML =
        '<div class="ml-thumb-wrap">' +
            '<img class="ml-thumb" src="' + src + '" alt="' + alt + '" loading="lazy">' +
            '<div class="ml-thumb-overlay">' +
                (selectable ? '<button class="ml-pick-btn"><i class="fas fa-check"></i> Select</button>' : '') +
                '<button class="ml-copy-btn" onclick="event.stopPropagation();mlCopy(\'' + src + '\')"><i class="fas fa-link"></i></button>' +
                '<button class="ml-del-btn" onclick="event.stopPropagation();mlDelete(\'' + uid + '\',' + mid + ',\'' + label + '\',\'' + (apiBase||'') + '\')"><i class="fas fa-trash"></i></button>' +
            '</div>' +
        '</div>' +
        '<div class="ml-card-body">' +
            '<div class="ml-label">' + label + '</div>' +
            '<div class="ml-meta">' +
                '<span class="ml-folder-badge ml-folder-' + folder + '">' + folder.charAt(0).toUpperCase() + folder.slice(1) + '</span>' +
            '</div>' +
            '<input type="text" class="ml-alt-input" placeholder="Alt text…" value="' + alt + '"' +
                ' onclick="event.stopPropagation()"' +
                ' onblur="mlSaveAlt(\'' + uid + '\',' + mid + ',this.value,\'' + (apiBase||'') + '\')">' +
        '</div>';

    grid.insertBefore(card, grid.firstChild);

    // Update count
    var countEl = document.getElementById(uid + '_count');
    if (countEl) {
        var n = grid.querySelectorAll('.ml-card').length;
        countEl.textContent = n + ' file' + (n !== 1 ? 's' : '');
    }
    // Update tab count
    var allTab = document.querySelector('#' + uid + '_tabs .ml-folder-tab[data-folder="all"] .ml-tab-count');
    var fTab   = document.querySelector('#' + uid + '_tabs .ml-folder-tab[data-folder="' + folder + '"] .ml-tab-count');
    if (allTab) allTab.textContent = parseInt(allTab.textContent||0) + 1;
    if (fTab)   fTab.textContent   = parseInt(fTab.textContent||0) + 1;
};

// Delete media
window.mlDelete = function(uid, mid, label, apiBase) {
    if (!confirm('Delete "' + label + '"? This cannot be undone.')) return;
    fetch(apiBase + 'delete_media', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ media_id: mid })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res.success) {
            var card = document.querySelector('#' + uid + '_grid .ml-card[data-id="' + mid + '"]');
            if (card) {
                var folder = card.dataset.folder || 'general';
                card.remove();
                // Update counts
                var allTab = document.querySelector('#' + uid + '_tabs .ml-folder-tab[data-folder="all"] .ml-tab-count');
                var fTab   = document.querySelector('#' + uid + '_tabs .ml-folder-tab[data-folder="' + folder + '"] .ml-tab-count');
                if (allTab) allTab.textContent = Math.max(0, parseInt(allTab.textContent||0) - 1);
                if (fTab)   fTab.textContent   = Math.max(0, parseInt(fTab.textContent||0) - 1);
                var countEl = document.getElementById(uid + '_count');
                if (countEl) {
                    var n = document.querySelectorAll('#' + uid + '_grid .ml-card').length;
                    countEl.textContent = n + ' file' + (n !== 1 ? 's' : '');
                }
            }
        } else {
            alert(res.message || 'Delete failed.');
        }
    })
    .catch(function() { alert('Network error.'); });
};

// Save alt text inline
window.mlSaveAlt = function(uid, mid, alt, apiBase) {
    fetch(apiBase + 'save_alt', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ media_id: mid, alt_text: alt })
    });
    // No toast — silent save
};

// Copy URL to clipboard
window.mlCopy = function(src) {
    navigator.clipboard.writeText(src).then(function() {
        if (typeof Swal !== 'undefined') {
            Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'URL copied!', timer: 1500, showConfirmButton: false });
        }
    });
};

// Pick image (builder context only) — fires callback
window.mlPick = function(uid, mid, src, alt) {
    // Highlight selected
    document.querySelectorAll('#' + uid + '_grid .ml-card').forEach(function(c) {
        c.classList.remove('selected');
    });
    var card = document.querySelector('#' + uid + '_grid .ml-card[data-id="' + mid + '"]');
    if (card) card.classList.add('selected');

    // Fire global callback if set (page_builder.php sets this)
    if (typeof window.onMediaPicked === 'function') {
        window.onMediaPicked({ media_id: mid, src: src, alt: alt });
    }
};

})();
/* ══ END MEDIA PICKER JS ══ */
</script>