<?php
// DEPRECATED — moved out of project_manager/ on 2026-08-01, not deleted (no git
// history in this project, so this is the only recovery copy). Do not re-link.
//
// Why it was pulled: this page manages member_transformations, but the LIVE
// homepage "Transformations" section does not read that table at all — it
// renders from page_sections.block_data instead, edited inline directly on
// the Page Builder canvas (drag/click cards, "+ Add Transformation"), same
// mechanism as gallery.images or features.cards. index.php even says so
// explicitly at the top of that section's render block: "No separate admin
// table: publishing is just the page's own Publish button, matching every
// other automatic block."
//
// So this page was reachable and worked (saved rows, toggled publish state)
// but nothing it produced ever appeared on the live site — a PM using it
// would reasonably believe they were managing the homepage gallery and be
// wrong. It was briefly re-linked in the sidebar during cleanup before this
// was caught; that link has been removed again.
//
// member_transformations itself (and rating_admin_api.php's transformation
// actions) are untouched — still live code, just no longer reachable via
// this dead front-end.
//
// ── Original file follows, unmodified below this point ──────────────────────
// ============================================================
// PROJECT MANAGER — Content Manager (homepage content)
// Place in: E:\xampp\htdocs\JC\project_manager\homepage_content.php
//
// Manages homepage CONTENT DATA that the Visual Page Builder displays:
//   - Transformations (before/after gallery entries) — RS-8
// Division of labor: the Page Builder controls LAYOUT (which sections
// exist, where, headings); this page manages the DATA inside automatic
// sections. Feedback-derived content (testimonials) stays in
// Feedback & Ratings because it originates from member feedback.
// Backend: rating_admin_api.php (list/add/toggle/delete_transformation)
// + page_builder_api.php (media library for photos).
// ============================================================
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';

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
?>
<style>
/* ── hc theme layer: follows the PM shell light/dark via CSS variables ── */
.hc-page h2, .hc-page b, .hc-page h6 { color: var(--text); }
.hc-page .text-muted { color: var(--text-muted) !important; }
.hc-panel {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: 14px; margin-bottom: 16px; overflow: hidden;
}
.hc-panel-head {
    padding: 12px 18px; border-bottom: 1px solid var(--border);
    font-weight: 700; color: var(--text); font-size: 14px;
}
.hc-panel-head small { display: block; font-weight: 400; color: var(--text-muted); font-size: 12px; margin-top: 2px; }
.hc-panel-body { padding: 16px 18px; }
.hc-input, .hc-select {
    width: 100%; box-sizing: border-box; font-size: 13px;
    padding: 8px 12px; border-radius: 9px;
    border: 1px solid var(--border); background: var(--surface-2); color: var(--text);
}
.hc-input::placeholder { color: var(--text-light); }
.hc-input:focus, .hc-select:focus { outline: 2px solid rgba(220,53,69,.4); border-color: #dc3545; }
.hc-grid { display: grid; gap: 10px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
.hc-btn {
    display: inline-flex; align-items: center; gap: 7px; cursor: pointer;
    font-size: 13px; font-weight: 700; padding: 8px 18px; border-radius: 9px; border: none;
}
.hc-btn--red { background: #dc3545; color: #fff; }
.hc-btn--red:hover { background: #c82333; }
.hc-btn--ghost { background: transparent; color: var(--text-muted); border: 1px solid var(--border); }
.hc-btn--ghost:hover { background: var(--surface-2); color: var(--text); }
.hc-btn--sm { padding: 5px 12px; font-size: 12px; }
.hc-item {
    display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
    background: var(--surface); border: 1px solid var(--border);
    border-radius: 12px; padding: 12px 16px; margin-bottom: 10px;
}
.hc-item-thumbs { display: flex; gap: 4px; flex-shrink: 0; }
.hc-item-thumbs img {
    width: 44px; height: 56px; object-fit: cover; border-radius: 6px; border: 1px solid var(--border);
}
.hc-item-info b { display: block; font-size: 13.5px; color: var(--text); }
.hc-item-info span { font-size: 12px; color: var(--text-muted); }
.hc-item-info .hc-quote { display: block; font-size: 12px; font-style: italic; color: var(--text-muted); margin-top: 2px; }
.hc-chip { font-size: 10.5px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; padding: 3px 10px; border-radius: 20px; }
.hc-chip--pub   { background: rgba(34,197,94,.14); color: #22c55e; }
.hc-chip--draft { background: var(--surface-2); color: var(--text-muted); }
.hc-msg { font-size: 12.5px; margin-top: 10px; }
.hc-msg--ok  { color: #22c55e; }
.hc-msg--err { color: #dc3545; }
.hc-empty { text-align: center; color: var(--text-muted); padding: 30px 10px; font-size: 13.5px; }
</style>

<div class="hc-page">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h2 class="mb-1"><i class="fas fa-pen-to-square text-danger"></i> Content Manager</h2>
            <p class="text-muted mb-0">Homepage content data — layout &amp; sections are controlled in the Visual Page Builder</p>
        </div>
        <button class="hc-btn hc-btn--ghost" onclick="if(typeof loadContent==='function')loadContent('page_builder.php','Visual Page Builder')">
            <i class="fas fa-layer-group"></i> Open Page Builder
        </button>
    </div>

    <!-- ══ TRANSFORMATIONS (RS-8) ══ -->
    <div class="hc-panel">
        <div class="hc-panel-head">
            <i class="fas fa-bolt text-danger"></i> Transformations — before &amp; after gallery
            <small>Shown in the homepage "Transformations" section (add the section in the Page Builder). Photos come from the media library: upload in Page Builder → Media panel, then pick below. Use a masked public name, e.g. "A** Ma******a" or "Axl M."</small>
        </div>
        <div class="hc-panel-body">
            <div class="hc-grid">
                <input class="hc-input" id="hctName" placeholder="Public name (masked) *">
                <select class="hc-select" id="hctBefore"><option value="">Before photo * (loading…)</option></select>
                <select class="hc-select" id="hctAfter"><option value="">After photo * (loading…)</option></select>
            </div>
            <div class="hc-grid" style="margin-top:10px;">
                <input class="hc-input" id="hctResult" placeholder="Result e.g. -12 kg">
                <input class="hc-input" id="hctDuration" placeholder="Duration e.g. 4 months">
                <input class="hc-input" id="hctQuote" placeholder="Optional one-liner quote" maxlength="255">
            </div>
            <div style="margin-top:12px; display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <button class="hc-btn hc-btn--red" onclick="hctAdd()"><i class="fas fa-plus"></i> Add Transformation</button>
                <span class="hc-msg" id="hctMsg"></span>
            </div>
        </div>
    </div>

    <div id="hctList"><div class="hc-empty"><i class="fas fa-spinner fa-spin"></i> Loading…</div></div>
</div>

<script>
// ══════════════════════════════════════════════════════════════
// Content Manager — Transformations (backend: rating_admin_api.php)
// ══════════════════════════════════════════════════════════════
var HC_API = 'rating_admin_api.php';

function hcEsc(s) {
    var d = document.createElement('div');
    d.textContent = (s == null ? '' : String(s));
    return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// Media pickers — reuse the Page Builder media library (same PM role)
(function hctLoadMedia() {
    fetch('page_builder_api.php?action=list_media')
        .then(function(r){ if (r.redirected) { if (window.jcSessionExpired) { jcSessionExpired(r.url); } else { alert('Session expired \u2014 please log in to continue.'); window.location.href = r.url; } throw new Error('session expired'); } return r.json(); })
        .then(function(res){
            var items = res.items || res.media || [];
            ['hctBefore', 'hctAfter'].forEach(function(id, idx){
                var sel = document.getElementById(id);
                if (!sel) return;
                sel.innerHTML = '<option value="">' + (idx === 0 ? 'Before photo *' : 'After photo *') + '</option>';
                items.forEach(function(m){
                    var path = m.file_path || m.path || '';
                    var name = m.original_name || m.media_key || m.file_name || path.split('/').pop();
                    if (!path) return;
                    var o = document.createElement('option');
                    o.value = path; o.textContent = name;
                    sel.appendChild(o);
                });
                if (!items.length) sel.innerHTML = '<option value="">No media yet — upload in Page Builder first</option>';
            });
        })
        .catch(function(){ /* leave placeholders */ });
})();

window.hctAdd = function() {
    var msg = document.getElementById('hctMsg');
    var fd = new FormData();
    fd.append('action', 'add_transformation');
    fd.append('display_name',   (document.getElementById('hctName') || {}).value || '');
    fd.append('before_path',    (document.getElementById('hctBefore') || {}).value || '');
    fd.append('after_path',     (document.getElementById('hctAfter') || {}).value || '');
    fd.append('result_label',   (document.getElementById('hctResult') || {}).value || '');
    fd.append('duration_label', (document.getElementById('hctDuration') || {}).value || '');
    fd.append('quote',          (document.getElementById('hctQuote') || {}).value || '');
    fetch(HC_API, { method: 'POST', body: fd })
        .then(function(r){ if (r.redirected) { if (window.jcSessionExpired) { jcSessionExpired(r.url); } else { alert('Session expired \u2014 please log in to continue.'); window.location.href = r.url; } throw new Error('session expired'); } return r.json(); })
        .then(function(res){
            if (res.success) {
                msg.className = 'hc-msg hc-msg--ok';
                msg.textContent = 'Added as DRAFT — publish it below when ready.';
                ['hctName','hctResult','hctDuration','hctQuote'].forEach(function(id){ var e = document.getElementById(id); if (e) e.value = ''; });
                hctLoadList();
            } else {
                msg.className = 'hc-msg hc-msg--err';
                msg.textContent = res.message || 'Failed.';
            }
        })
        .catch(function(){ msg.className = 'hc-msg hc-msg--err'; msg.textContent = 'Network error.'; });
};

function hctLoadList() {
    var box = document.getElementById('hctList');
    fetch(HC_API + '?action=list_transformations')
        .then(function(r){ if (r.redirected) { if (window.jcSessionExpired) { jcSessionExpired(r.url); } else { alert('Session expired \u2014 please log in to continue.'); window.location.href = r.url; } throw new Error('session expired'); } return r.json(); })
        .then(function(res){
            if (!res.success) { box.innerHTML = '<div class="hc-empty" style="color:#dc3545;">' + hcEsc(res.message) + '</div>'; return; }
            if (!res.items.length) { box.innerHTML = '<div class="hc-empty">No transformations yet — add the first one above.</div>'; return; }
            var html = '';
            res.items.forEach(function(t){
                var pub = parseInt(t.is_published, 10) === 1;
                html += '<div class="hc-item">' +
                    '<div style="display:flex;align-items:center;gap:12px;min-width:0;">' +
                        '<div class="hc-item-thumbs">' +
                            '<img src="../' + hcEsc(t.before_path) + '" alt="before" onerror="this.style.display=\'none\'">' +
                            '<img src="../' + hcEsc(t.after_path)  + '" alt="after"  onerror="this.style.display=\'none\'">' +
                        '</div>' +
                        '<div class="hc-item-info">' +
                            '<b>' + hcEsc(t.display_name) + ' <span class="hc-chip ' + (pub ? 'hc-chip--pub">Published' : 'hc-chip--draft">Draft') + '</span></b>' +
                            '<span>' + (t.result_label ? hcEsc(t.result_label) + ' · ' : '') + (t.duration_label ? hcEsc(t.duration_label) + ' · ' : '') + 'added ' + hcEsc(t.created_at) + '</span>' +
                            (t.quote ? '<span class="hc-quote">&ldquo;' + hcEsc(t.quote) + '&rdquo;</span>' : '') +
                        '</div>' +
                    '</div>' +
                    '<div style="display:flex;gap:8px;flex-wrap:wrap;">' +
                        '<button class="hc-btn hc-btn--sm ' + (pub ? 'hc-btn--ghost' : 'hc-btn--red') + '" onclick="hctToggle(' + t.transformation_id + ')">' +
                            (pub ? '<i class="fas fa-eye-slash"></i> Unpublish' : '<i class="fas fa-check"></i> Publish') + '</button>' +
                        '<button class="hc-btn hc-btn--sm hc-btn--ghost" onclick="hctDelete(' + t.transformation_id + ')" title="Delete"><i class="fas fa-trash"></i></button>' +
                    '</div>' +
                '</div>';
            });
            box.innerHTML = html;
        })
        .catch(function(){ box.innerHTML = '<div class="hc-empty" style="color:#dc3545;">Network error.</div>'; });
}

window.hctToggle = function(id) {
    var fd = new FormData(); fd.append('action', 'toggle_transformation'); fd.append('transformation_id', id);
    fetch(HC_API, { method: 'POST', body: fd }).then(function(r){ if (r.redirected) { if (window.jcSessionExpired) { jcSessionExpired(r.url); } else { alert('Session expired \u2014 please log in to continue.'); window.location.href = r.url; } throw new Error('session expired'); } return r.json(); })
        .then(function(res){ res.success ? hctLoadList() : alert(res.message || 'Failed.'); })
        .catch(function(){ alert('Network error.'); });
};

window.hctDelete = function(id) {
    if (!confirm('Delete this transformation entry? (The photos stay in the media library.)')) return;
    var fd = new FormData(); fd.append('action', 'delete_transformation'); fd.append('transformation_id', id);
    fetch(HC_API, { method: 'POST', body: fd }).then(function(r){ if (r.redirected) { if (window.jcSessionExpired) { jcSessionExpired(r.url); } else { alert('Session expired \u2014 please log in to continue.'); window.location.href = r.url; } throw new Error('session expired'); } return r.json(); })
        .then(function(res){ res.success ? hctLoadList() : alert(res.message || 'Failed.'); })
        .catch(function(){ alert('Network error.'); });
};

hctLoadList();
</script>