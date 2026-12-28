<?php
// /project_manager/page_builder.php
// Visual Page Builder — fragment loaded by dashboard.php via loadContent()
// NOT a standalone page. No HTML/head/body wrapper.
// ============================================================

require_once '../includes/config.php';
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
// cms_functions.php retired — logCmsAction() now lives in page_builder_functions.php
require_once '../includes/page_builder_functions.php';

if (!isset($auth)) {
    $auth = class_exists('Auth')
        ? (method_exists('Auth', 'getInstance') ? Auth::getInstance() : new Auth())
        : null;
    if (!$auth) { header('HTTP/1.1 403 Forbidden'); exit('Auth unavailable.'); }
}
$auth->requireRole(['project_manager']);

if (!isset($session)) {
    $session = class_exists('Session')
        ? (method_exists('Session', 'getInstance') ? Session::getInstance() : new Session())
        : null;
}
$user_id   = $session ? $session->getUserId()   : 0;
$user_name = $session ? $session->getUserName()  : 'PM';
$db        = Database::getInstance();

// ── Page data ──────────────────────────────────────────────
// CMS-1 — $pb_slug now comes from the Pages tab's page selector (a
// ?slug= query param on this fragment's URL, via dashboard.php's
// loadContent()), validated against the pages table; falls back to
// 'homepage' for anything missing/unknown. Used in iframe src,
// JS pbSetView(), and $preview_url below.
$pb_slug     = resolvePageSlug($_GET['slug'] ?? null);
$pb_pages    = getPages();
$pb_sections = getAllPageSections($pb_slug);
$has_draft   = hasDraftChanges($pb_slug);
// Sections panel rows (pbRenderSectionRows() below), in page order, each with
// its Live / Draft / Archived status. Archived sections are off the canvas.
$pb_section_rows = pbSectionPanelRows($pb_sections);
$pb_on_page      = count(array_filter($pb_section_rows, fn($r) => $r['state'] !== 'archived'));

// CMS-3 — current nav/footer block_data (or null if never saved yet), fed
// into the Site tab's JS so it can render the existing rows on load.
$pb_site_nav_row    = getSiteSection('navigation');
$pb_site_footer_row = getSiteSection('footer');
$pb_site_nav    = $pb_site_nav_row    ? (json_decode($pb_site_nav_row['block_data'], true) ?: null) : null;
$pb_site_footer = $pb_site_footer_row ? (json_decode($pb_site_footer_row['block_data'], true) ?: null) : null;

$media_items = [];
try {
    $media_items = $db->query(
        "SELECT media_id, media_key, label, file_path, alt_text
         FROM cms_media WHERE is_active = 1 ORDER BY uploaded_at DESC"
    )->resultSet();
} catch (Exception $e) {
    error_log("page_builder: media_items " . $e->getMessage());
}

// Sprint 28 — shared with index.php so the inline insert-drawer (rendered
// inside the iframe) and this sidebar/panel never drift out of sync.
require_once '../includes/block_meta.php';
/** @var array<string,array{icon:string,label:string}> $block_meta populated by the require above */
/** @var string[] $pb_multi_instance populated by the require above */

// ⚠️ DO NOT redeclare $pb_multi_instance or $block_meta below this line.
// Both come from includes/block_meta.php — the single source of truth
// shared with index.php. A hardcoded override keeps getting re-added right
// here (three times now), each time wrongly listing singleton types
// (gallery, features, pricing, location...) as multi-instance, which
// breaks "Added" detection in the sidebar. If an IDE quick-fix or AI
// assistant suggests adding a fallback or redefinition here: REJECT IT.
// If $block_meta is ever genuinely undefined here, the require above
// failed and the correct fix is the file path, not a fallback.

$pb_type_counts = pbComputeTypeCounts($pb_sections);
$base_url    = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '..';
$preview_url = $base_url . '/index.php?pb_preview=1&pb_edit=1&slug=' . $pb_slug . '&_t=' . time();
$api_url     = defined('BASE_URL')
    ? BASE_URL . '/project_manager/page_builder_api.php?action='
    : 'page_builder_api.php?action=';
// Fragment — no HTML/head/body wrapper. Loaded via loadContent() into dashboard.php shell.
?>
<style>
        /* ══ PB-SHELL — fills #content-area when loaded as fragment ══ */
        .pb-shell {
            display: flex;
            flex-direction: column;
            flex: 1;
            min-height: 0;
            overflow: hidden;
        }

        /* JC Modal System — moved to assets/css/jc-modal.css (shared across the app) */

        /* ══ BUILDER LAYOUT ══ */
        .pb-shell {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /* .pb-wrap never had a base rule — only .pb-wrap.sidebar-collapsed
           descendant-combinator modifiers existed. Its two children
           (.pb-sidebar, .pb-iframe-wrap) are both position:absolute, so
           without position:relative here they anchor to whatever the
           nearest positioned ancestor happens to be outside this fragment
           (e.g. dashboard.php's own layout) instead of to this box —
           landing at that ancestor's top:0 and visually covering
           .pb-topbar, which sits correctly above .pb-wrap in the flex
           column above. flex:1/min-height:0 mirrors .pb-shell's own
           pattern: absolutely-positioned children contribute nothing to
           natural content height, so .pb-wrap needs an explicit flex-grow
           to actually fill the space below .pb-topbar rather than
           collapsing to zero height. */
        .pb-wrap {
            position: relative;
            flex: 1;
            min-height: 0;
        }

        /* Status badges */
        .pb-draft-badge {
            display: inline-flex; align-items: center; gap: 5px;
            font-size: .72rem; font-weight: 700;
            padding: 3px 9px; border-radius: 20px;
            background: #fff3cd; color: #856404; border: 1px solid #ffc107;
            animation: pbPulse 2s ease-in-out infinite;
        }
        [data-theme="dark"] .pb-draft-badge { background: #3d2e00; color: #ffc107; border-color: #6d5000; }
        .pb-published-badge {
            display: inline-flex; align-items: center; gap: 5px;
            font-size: .72rem; font-weight: 700;
            padding: 3px 9px; border-radius: 20px;
            background: #d1e7dd; color: #0f5132; border: 1px solid #a3cfbb;
        }
        [data-theme="dark"] .pb-published-badge { background: #0a2e1a; color: #22c55e; border-color: #0f5132; }
        @keyframes pbPulse { 0%,100% { opacity: 1; } 50% { opacity: .6; } }

        /* Buttons */
        .pb-btn {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 8px 16px; border: none;
            border-radius: var(--radius-xs);
            font-size: .83rem; font-weight: 600;
            cursor: pointer; transition: var(--transition);
            font-family: inherit;
        }
        .pb-btn-red { background: var(--red); color: #fff; }
        .pb-btn-red:hover { background: var(--red-dark); }
        .pb-btn-red:disabled { opacity: .6; cursor: not-allowed; }
        .pb-btn-outline { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
        .pb-btn-outline:hover { border-color: var(--red); color: var(--red); }
        .pb-btn-publish-dirty {
            background: #d97706; color: #fff;
            animation: pbPulse 2s ease-in-out infinite;
        }
        .pb-btn-publish-dirty:hover { background: #b45309; animation: none; }
        .pb-btn-publish-clean { background: #198754; color: #fff; }
        .pb-btn-publish-clean:hover { background: #157347; }

        /* ══ SIDEBAR — Sprint 24 complete visual refresh ══ */
        .pb-sidebar {
            position: absolute; top: 0; left: 0; bottom: 0;
            width: 216px;
            background: #0c0e13;
            border-right: 1px solid rgba(255,255,255,.06);
            display: flex; flex-direction: column;
            overflow: hidden; /* clip both axes */
            z-index: 10;
            transform: translateX(0);
            transition: transform .25s cubic-bezier(.4,0,.2,1);
        }
        .pb-sidebar.collapsed { transform: translateX(-216px); }

        /* ── Light mode: sidebar goes fully light to match the app theme ── */
        [data-theme="light"] .pb-sidebar {
            background: #f3f4f6;
            border-right-color: rgba(0,0,0,.09);
        }
        [data-theme="light"] .pb-sidebar-head {
            background: #ffffff;
            border-bottom-color: rgba(0,0,0,.08);
        }
        [data-theme="light"] .pb-sidebar-head-title { color: #111827; }
        [data-theme="light"] .pb-sidebar-head-sub   { color: #9ca3af; }
        [data-theme="light"] .pb-sidebar-toggle {
            background: #ffffff;
            border-color: rgba(0,0,0,.08);
            color: #9ca3af;
        }
        [data-theme="light"] .pb-sidebar-toggle:hover { background: #f9fafb; color: #dc3545; }
        [data-theme="light"] .pb-sidebar-tabs {
            background: #ffffff;
            border-bottom-color: rgba(0,0,0,.08);
        }
        [data-theme="light"] .pb-tab-btn { color: #9ca3af; }
        [data-theme="light"] .pb-tab-btn:hover { color: #4b5563; background: rgba(0,0,0,.03); }
        [data-theme="light"] .pb-tab-btn.active { color: #111827; background: rgba(220,53,69,.06); }
        [data-theme="light"] .pb-tab-panel  { background: #f3f4f6; }
        [data-theme="light"] .pb-blocks-grid { background: #f3f4f6; }
        [data-theme="light"] .pb-sections-panel { background: #f3f4f6; }
        [data-theme="light"] .pb-grid-divider { color: #9ca3af; }
        /* Page block rows */
        [data-theme="light"] .pb-add-btn { color: #6b7280; }
        [data-theme="light"] .pb-add-btn:hover:not(:disabled) {
            background: #ffffff; border-color: rgba(0,0,0,.08); color: #111827;
        }
        [data-theme="light"] .pb-add-btn .pb-block-preview { background: rgba(0,0,0,.04); }
        [data-theme="light"] .pb-add-btn .pb-block-preview i { color: #9ca3af; }
        /* Element + frame + shape cards */
        [data-theme="light"] .pb-el-card {
            background: #ffffff; border-color: rgba(0,0,0,.07);
        }
        [data-theme="light"] .pb-el-card:hover { background: #f9fafb; border-color: rgba(0,0,0,.14); }
        [data-theme="light"] .pb-el-card .pb-ec-thumb { background: rgba(0,0,0,.04); }
        [data-theme="light"] .pb-el-card .pb-ec-name { color: #9ca3af; }
        [data-theme="light"] .pb-shape-card {
            background: #ffffff; border-color: rgba(0,0,0,.07);
        }
        [data-theme="light"] .pb-shape-card:hover { background: #f9fafb; border-color: rgba(0,0,0,.14); }
        [data-theme="light"] .pb-sc-name { color: #9ca3af; }
        [data-theme="light"] .pb-shape-thumb.s-rect,
        [data-theme="light"] .pb-shape-thumb.s-circle,
        [data-theme="light"] .pb-shape-thumb.s-line,
        [data-theme="light"] .pb-shape-thumb.s-tri,
        [data-theme="light"] .pb-shape-thumb.s-pent,
        [data-theme="light"] .pb-shape-thumb.s-hex,
        [data-theme="light"] .pb-shape-thumb.s-star,
        [data-theme="light"] .pb-shape-thumb.s-arrow,
        [data-theme="light"] .pb-shape-thumb.s-diamond,
        [data-theme="light"] .pb-shape-thumb.s-cross,
        [data-theme="light"] .pb-shape-thumb.s-chev,
        [data-theme="light"] .pb-shape-thumb.s-para,
        [data-theme="light"] .pb-shape-thumb.s-badge { background: #d1d5db; }
        [data-theme="light"] .f-circle,
        [data-theme="light"] .f-rounded,
        [data-theme="light"] .f-pill,
        [data-theme="light"] .f-arch { border-color: #d1d5db; background: rgba(0,0,0,.04); }
        [data-theme="light"] .f-diamond,
        [data-theme="light"] .f-hex,
        [data-theme="light"] .f-star,
        [data-theme="light"] .f-tri,
        [data-theme="light"] .f-chev,
        [data-theme="light"] .f-para { background: rgba(0,0,0,.12); }
        /* Sections panel items */
        [data-theme="light"] .pb-overview-item { color: #6b7280; }
        [data-theme="light"] .pb-overview-item:hover { background: #ffffff; color: #111827; }
        [data-theme="light"] .pb-ov-type-icon { background: rgba(0,0,0,.05); }
        [data-theme="light"] .pb-ov-toggle { color: #9ca3af; }
        [data-theme="light"] .pb-blocks-grid::-webkit-scrollbar-thumb { background: rgba(0,0,0,.12); }

        /* ── Sidebar header (logo area) ── */
        .pb-sidebar-head {
            display: flex; align-items: center; gap: 8px;
            padding: 11px 12px 10px;
            background: #0c0e13; /* explicit — prevents light-theme parent bleeding in */
            border-bottom: 1px solid rgba(255,255,255,.05);
            flex-shrink: 0;
        }
        .pb-sidebar-head-icon {
            width: 26px; height: 26px; background: #dc3545;
            border-radius: 6px; display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }
        .pb-sidebar-head-icon i { color: #fff; font-size: .7rem; }
        .pb-sidebar-head-title { font-size: .72rem; font-weight: 700; color: #d1d5db; letter-spacing: .04em; }
        .pb-sidebar-head-sub { font-size: .6rem; color: #374151; margin-top: 1px; }

        /* ── Toggle tab ── */
        .pb-sidebar-toggle {
            position: absolute; top: 50%; right: -22px;
            transform: translateY(-50%);
            width: 22px; height: 44px;
            background: #0c0e13;
            border: 1px solid rgba(255,255,255,.07); border-left: none;
            border-radius: 0 7px 7px 0;
            display: flex; align-items: center; justify-content: center;
            cursor: pointer; color: #374151; font-size: .65rem;
            transition: color .15s, background .15s;
        }
        .pb-sidebar-toggle:hover { color: #dc3545; background: #111318; }

        /* ── Tab bar — icon-only, compact ── */
        .pb-sidebar-tabs {
            display: flex; border-bottom: 1px solid rgba(255,255,255,.05);
            flex-shrink: 0; background: #0c0e13;
        }
        .pb-tab-btn {
            flex: 1; display: flex; flex-direction: column;
            align-items: center; justify-content: center; gap: 2px;
            padding: 9px 4px 8px;
            background: none; border: none; border-bottom: 2px solid transparent;
            color: #374151; font-size: .58rem; font-weight: 700;
            letter-spacing: .05em; text-transform: uppercase;
            cursor: pointer; transition: color .13s, border-color .13s, background .13s;
            font-family: inherit; position: relative;
        }
        .pb-tab-btn i { font-size: .85rem; }
        .pb-tab-btn:hover { color: #6b7280; background: rgba(255,255,255,.02); }
        .pb-tab-btn.active { color: #fff; border-bottom-color: #dc3545; background: rgba(220,53,69,.05); }
        .pb-tab-btn.active i { color: #dc3545; }

        /* Tab panels */
        .pb-tab-panel { display: none; flex: 1; flex-direction: column; overflow: hidden; min-height: 0; background: #0c0e13; }
        .pb-tab-panel.active { display: flex; }

        /* ── Scroll container inside panels ── */
        .pb-blocks-grid {
            flex: 1; overflow-y: auto; overflow-x: hidden; padding: 8px 8px 16px;
            display: flex; flex-direction: column; gap: 0;
            min-width: 0; /* prevent flex child from overflowing parent */
        }
        .pb-blocks-grid::-webkit-scrollbar { width: 3px; }
        .pb-blocks-grid::-webkit-scrollbar-track { background: transparent; }
        .pb-blocks-grid::-webkit-scrollbar-thumb { background: rgba(255,255,255,.08); border-radius: 2px; }

        /* ── Category dividers ── */
        .pb-grid-divider {
            font-size: .58rem; font-weight: 800; letter-spacing: 1.1px;
            text-transform: uppercase; color: #1f2937;
            padding: 16px 2px 5px; margin-top: 0;
            display: flex; align-items: center; gap: 0;
        }
        .pb-grid-divider:first-child { padding-top: 8px; }


        /* ── Page Block rows ── */
        .pb-add-btn {
            display: flex; align-items: center; gap: 9px;
            width: 100%; padding: 7px 8px; margin-bottom: 2px;
            background: transparent; border: 1px solid transparent;
            border-radius: 7px; font-size: .74rem; color: #6b7280;
            cursor: pointer; transition: background .13s, border-color .13s, color .13s;
            text-align: left; font-family: inherit;
        }
        .pb-add-btn:hover:not(:disabled) {
            background: #1a1d26; border-color: rgba(255,255,255,.06); color: #d1d5db;
        }
        .pb-add-btn:disabled { opacity: .25; cursor: not-allowed; }
        .pb-add-btn[draggable="true"] { cursor: grab; }
        .pb-add-btn .pb-block-preview {
            width: 28px; height: 28px; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center;
            background: rgba(255,255,255,.03); border-radius: 5px;
        }
        .pb-add-btn .pb-block-preview i { font-size: .85rem; color: #4b5563; }
        .pb-add-btn .pb-block-label {
            flex: 1; display: flex; align-items: center; justify-content: space-between;
            font-size: .72rem; font-weight: 600; color: inherit;
        }
        .pb-add-btn .pb-grip { color: #1f2937; font-size: .65rem; }
        /* Per-type icon accent on hover */
        .pb-add-btn:hover[data-block-type] .pb-block-preview i { color: #dc3545; }
        .pb-add-btn[data-block-type="stats"]:hover .pb-block-preview i { color: #6366f1; }
        .pb-add-btn[data-block-type="gallery"]:hover .pb-block-preview i { color: #22c55e; }
        .pb-add-btn[data-block-type="pricing"]:hover .pb-block-preview i { color: #f97316; }
        .pb-add-btn[data-block-type="freeform"]:hover .pb-block-preview i { color: #a78bfa; }

        /* ── Element cards (2-col) ── */
        .pb-el-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 5px; margin-bottom: 2px; }
        .pb-el-card {
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            gap: 4px; padding: 8px 4px 6px;
            background: #13161d; border: 1px solid rgba(255,255,255,.05);
            border-radius: 7px; cursor: grab;
            transition: background .12s, border-color .12s;
            font-family: inherit; text-align: center;
        }
        .pb-el-card:hover { background: #1c2030; border-color: rgba(255,255,255,.14); }
        .pb-el-card .pb-ec-thumb {
            width: 28px; height: 28px; display: flex; align-items: center; justify-content: center;
            background: rgba(255,255,255,.03); border-radius: 5px;
        }
        .pb-el-card .pb-ec-thumb i { font-size: .88rem; }
        .pb-el-card .pb-ec-name { font-size: .57rem; font-weight: 700; letter-spacing: .3px; color: #374151; text-transform: uppercase; }
        .pb-el-card[data-element-type="text"]  .pb-ec-thumb i { color: #38bdf8; }
        .pb-el-card[data-element-type="image"] .pb-ec-thumb i { color: #4ade80; }
        .pb-el-hint { margin: -2px 2px 7px; font-size: .64rem; line-height: 1.45; color: #6b7280; }


        .pb-frame-icon { display: block; }
        .f-circle   { width:24px; height:24px; border-radius:50%; border:1.5px solid #4b5563; background:rgba(107,114,128,.08); }
        .f-rounded  { width:26px; height:19px; border-radius:5px; border:1.5px solid #4b5563; background:rgba(107,114,128,.08); }
        .f-pill     { width:28px; height:15px; border-radius:999px; border:1.5px solid #4b5563; background:rgba(107,114,128,.08); }
        .f-arch     { width:20px; height:25px; border-radius:50% 50% 0 0; border:1.5px solid #4b5563; background:rgba(107,114,128,.08); }
        .f-diamond  { width:22px; height:24px; background:rgba(107,114,128,.2); clip-path:polygon(50% 0%,100% 50%,50% 100%,0% 50%); }
        .f-hex      { width:25px; height:22px; background:rgba(107,114,128,.2); clip-path:polygon(25% 0%,75% 0%,100% 50%,75% 100%,25% 100%,0% 50%); }
        .f-star     { width:23px; height:22px; background:rgba(107,114,128,.2); clip-path:polygon(50% 0%,61% 35%,98% 35%,68% 57%,79% 91%,50% 70%,21% 91%,32% 57%,2% 35%,39% 35%); }
        .f-tri      { width:25px; height:21px; background:rgba(107,114,128,.2); clip-path:polygon(50% 0%,0% 100%,100% 100%); }
        .f-chev     { width:27px; height:17px; background:rgba(107,114,128,.2); clip-path:polygon(0% 0%,75% 0%,100% 50%,75% 100%,0% 100%,25% 50%); }
        .f-para     { width:27px; height:17px; background:rgba(107,114,128,.2); clip-path:polygon(20% 0%,100% 0%,80% 100%,0% 100%); }

        /* ── Shape mini-grid (3-col) ── */
        .pb-shape-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 3px; margin-bottom: 6px; min-width: 0; }
        .pb-shape-card {
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            gap: 3px; padding: 6px 2px 5px;
            background: #13161d; border: 1px solid rgba(255,255,255,.04);
            border-radius: 6px; cursor: grab;
            transition: background .12s, border-color .12s;
            font-family: inherit; min-width: 0; overflow: hidden;
        }
        .pb-shape-card:hover { background: #1c2030; border-color: rgba(255,255,255,.12); }
        .pb-sc-name {
            font-size: .5rem; font-weight: 700; letter-spacing: .15px; color: #374151;
            text-transform: uppercase; white-space: nowrap; overflow: hidden;
            text-overflow: ellipsis; max-width: 100%;
        }
        .pb-frame-sc:hover { border-color: rgba(167,139,250,.25) !important; }
        .pb-frame-sc .pb-frame-icon { flex-shrink: 0; display: block; }
        /* Shape thumbs — uniform gray */
        .pb-shape-thumb { display: block; flex-shrink: 0; }
        .pb-shape-thumb.s-rect   { background:#2d3748; border-radius:2px; width:24px; height:14px; }
        .pb-shape-thumb.s-circle { background:#2d3748; border-radius:50%; width:20px; height:20px; }
        .pb-shape-thumb.s-line   { background:#2d3748; border-radius:2px; width:24px; height:3px; margin:7px 0; }
        .pb-shape-thumb.s-tri    { background:#2d3748; clip-path:polygon(50% 0%,0% 100%,100% 100%); width:22px; height:18px; }
        .pb-shape-thumb.s-pent   { background:#2d3748; clip-path:polygon(50% 0%,100% 38%,82% 100%,18% 100%,0% 38%); width:20px; height:19px; }
        .pb-shape-thumb.s-hex    { background:#2d3748; clip-path:polygon(25% 0%,75% 0%,100% 50%,75% 100%,25% 100%,0% 50%); width:22px; height:18px; }
        .pb-shape-thumb.s-star   { background:#2d3748; clip-path:polygon(50% 0%,61% 35%,98% 35%,68% 57%,79% 91%,50% 70%,21% 91%,32% 57%,2% 35%,39% 35%); width:20px; height:19px; }
        .pb-shape-thumb.s-arrow  { background:#2d3748; clip-path:polygon(0% 20%,60% 20%,60% 0%,100% 50%,60% 100%,60% 80%,0% 80%); width:24px; height:14px; }
        .pb-shape-thumb.s-diamond { background:#2d3748; clip-path:polygon(50% 0%,100% 50%,50% 100%,0% 50%); width:20px; height:22px; }
        .pb-shape-thumb.s-cross  { background:#2d3748; clip-path:polygon(35% 0%,65% 0%,65% 35%,100% 35%,100% 65%,65% 65%,65% 100%,35% 100%,35% 65%,0% 65%,0% 35%,35% 35%); width:20px; height:20px; }
        .pb-shape-thumb.s-chev   { background:#2d3748; clip-path:polygon(0% 0%,75% 0%,100% 50%,75% 100%,0% 100%,25% 50%); width:24px; height:14px; }
        .pb-shape-thumb.s-para   { background:#2d3748; clip-path:polygon(20% 0%,100% 0%,80% 100%,0% 100%); width:24px; height:14px; }
        .pb-shape-thumb.s-badge  { background:#2d3748; clip-path:polygon(50% 0%,60% 15%,80% 10%,75% 30%,95% 40%,80% 55%,85% 78%,65% 78%,50% 100%,35% 78%,15% 78%,20% 55%,5% 40%,25% 30%,20% 10%,40% 15%); width:20px; height:22px; }

        /* ── Sections tab ── */
        .pb-media-tab-scroll { flex: 1; overflow-y: auto; padding: 8px 6px; min-height: 0; }
        .pb-sections-panel { flex: 1; overflow-y: auto; padding: 5px; }
        .pb-overview-item {
            display: flex; align-items: center; gap: 7px;
            padding: 6px 8px; border-radius: 6px;
            font-size: .73rem; color: #6b7280; cursor: default;
            transition: background .12s;
        }
        .pb-overview-item:hover { background: #13161d; color: #9ca3af; }
        .pb-overview-item .pb-ov-label { flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pb-overview-item.pb-ov-selected { background: rgba(220,53,69,.1); color: #fca5a5; }
        .pb-ov-type-icon { width: 24px; height: 24px; flex-shrink: 0; border-radius: 5px; background: rgba(255,255,255,.04); display: flex; align-items: center; justify-content: center; }
        .pb-ov-type-icon i { color: #dc3545; font-size: .64rem; }
        .pb-ov-checkbox { width: 13px; height: 13px; flex-shrink: 0; cursor: pointer; accent-color: #dc3545; display: none; }
        .pb-sections-selecting .pb-ov-checkbox { display: block; }
        .pb-sections-selecting .pb-ov-toggle { display: none; }
        .pb-bulk-bar { display: none; align-items: center; gap: 6px; padding: 6px 8px; border-bottom: 1px solid rgba(255,255,255,.05); background: rgba(220,53,69,.06); flex-shrink: 0; }
        .pb-bulk-bar.visible { display: flex; }
        .pb-bulk-count { font-size: .72rem; font-weight: 700; color: #dc3545; flex: 1; }
        .pb-bulk-delete-btn { display: flex; align-items: center; gap: 4px; padding: 4px 9px; border-radius: 5px; background: #dc3545; color: #fff; border: none; font-size: .72rem; font-weight: 700; cursor: pointer; font-family: inherit; }
        .pb-select-toggle-btn { display: flex; align-items: center; gap: 4px; padding: 3px 7px; border-radius: 5px; background: rgba(255,255,255,.04); border: 1px solid rgba(255,255,255,.06); color: #374151; font-size: .65rem; cursor: pointer; font-family: inherit; transition: .13s; }
        .pb-select-toggle-btn:hover { border-color: rgba(220,53,69,.35); color: #dc3545; }
        .pb-ov-toggle { background: none; border: none; cursor: pointer; color: #1f2937; font-size: .68rem; padding: 2px 3px; transition: color .12s; flex-shrink: 0; border-radius: 4px; }
        .pb-ov-toggle:hover { color: #dc3545; background: rgba(220,53,69,.06); }
        .pb-ov-badge { background: rgba(253,200,48,.1); color: #fbbf24; border: 1px solid rgba(253,200,48,.2); font-size: .54rem; padding: 1px 4px; border-radius: 5px; }

        /* ── iframe canvas / wrap ── */
        .pb-iframe-wrap {
            position: absolute; top: 0; left: 216px; right: 0; bottom: 0;
            background: #e5e7eb; display: flex; flex-direction: column;
            transition: left .25s cubic-bezier(.4,0,.2,1); overflow: hidden;
        }
        .pb-sidebar.collapsed ~ .pb-iframe-wrap,
        .pb-wrap.sidebar-collapsed .pb-iframe-wrap { left: 0; }

        /* ── Media tab ── */
        .pb-media-tab-scroll {
            flex: 1; overflow-y: auto; padding: 10px 8px; min-height: 0;
        }

        /* ── Sections tab ── */
        .pb-overview-item {
            display: flex; align-items: center; gap: 7px;
            padding: 6px 8px; border-radius: 7px;
            font-size: .76rem; color: #d1d5db; cursor: default;
            transition: background .13s;
        }
        .pb-overview-item:hover { background: #1a1d26; }
        .pb-overview-item .pb-ov-label { flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #9ca3af; }
        .pb-overview-item.pb-ov-selected { background: rgba(220,53,69,.12); outline: 1px solid rgba(220,53,69,.3); }
        .pb-ov-type-icon {
            width: 26px; height: 26px; flex-shrink: 0; border-radius: 6px;
            background: rgba(255,255,255,.05);
            display: flex; align-items: center; justify-content: center;
        }
        .pb-ov-type-icon i { color: #dc3545; font-size: .68rem; }
        .pb-ov-checkbox { width: 14px; height: 14px; flex-shrink: 0; cursor: pointer; accent-color: #dc3545; display: none; }
        .pb-sections-selecting .pb-ov-checkbox { display: block; }
        .pb-sections-selecting .pb-ov-toggle { display: none; }
        .pb-bulk-bar { display: none; align-items: center; gap: 8px; padding: 7px 10px; border-bottom: 1px solid rgba(255,255,255,.07); background: rgba(220,53,69,.08); flex-shrink: 0; }
        .pb-bulk-bar.visible { display: flex; }
        .pb-bulk-count { font-size: .76rem; font-weight: 600; color: #dc3545; flex: 1; }
        .pb-bulk-delete-btn { display: flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 6px; background: #dc3545; color: #fff; border: none; font-size: .76rem; font-weight: 600; cursor: pointer; font-family: inherit; }
        .pb-select-toggle-btn { display: flex; align-items: center; gap: 4px; padding: 4px 8px; border-radius: 6px; background: rgba(255,255,255,.05); border: 1px solid rgba(255,255,255,.08); color: #6b7280; font-size: .7rem; cursor: pointer; font-family: inherit; transition: .15s; }
        .pb-select-toggle-btn:hover { border-color: rgba(220,53,69,.4); color: #dc3545; }
        .pb-ov-toggle { background: none; border: none; cursor: pointer; color: #4b5563; font-size: .72rem; padding: 2px 4px; transition: color .13s; flex-shrink: 0; border-radius: 4px; }
        .pb-ov-toggle:hover { color: #dc3545; background: rgba(220,53,69,.08); }
        .pb-ov-badge { background: rgba(253,200,48,.15); color: #fbbf24; border: 1px solid rgba(253,200,48,.3); font-size: .56rem; padding: 1px 5px; border-radius: 6px; }

        /* ── Iframe canvas ── */
        .pb-iframe-wrap {
            position: absolute; top: 0; left: 216px; right: 0; bottom: 0;
            background: #e5e7eb; display: flex; flex-direction: column;
            transition: left .25s cubic-bezier(.4,0,.2,1); overflow: hidden;
        }
        .pb-sidebar.collapsed ~ .pb-iframe-wrap,
        .pb-wrap.sidebar-collapsed .pb-iframe-wrap { left: 0; }

        /* ── Dark overrides (already dark, mostly no-ops) ── */
        [data-theme="dark"] .pb-canvas-url { background: #1a1d26; }

        .pb-overview-item {
            display: flex; align-items: center; gap: 8px;
            padding: 6px 8px; border-radius: var(--radius-xs);
            font-size: .8rem; color: var(--text);
            cursor: default;
            transition: background var(--transition);
        }
        .pb-overview-item:hover { background: var(--surface-2); }
        .pb-overview-item .pb-ov-label { flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pb-overview-item.pb-ov-selected { background: var(--red-soft); outline: 1px solid var(--red-mid); }
        .pb-ov-checkbox {
            width: 15px; height: 15px; flex-shrink: 0; cursor: pointer;
            accent-color: var(--red); display: none;
        }
        .pb-sections-selecting .pb-ov-checkbox { display: block; }
        .pb-sections-selecting .pb-ov-toggle { display: none; }
        .pb-bulk-bar {
            display: none; align-items: center; gap: 8px;
            padding: 7px 10px; border-bottom: 1px solid var(--border);
            background: var(--red-soft); flex-shrink: 0;
        }
        .pb-bulk-bar.visible { display: flex; }
        .pb-bulk-count { font-size: .78rem; font-weight: 600; color: var(--red); flex: 1; }
        .pb-bulk-delete-btn {
            display: flex; align-items: center; gap: 5px;
            padding: 5px 12px; border-radius: var(--radius-xs);
            background: #dc3545; color: #fff; border: none;
            font-size: .78rem; font-weight: 600; cursor: pointer; font-family: inherit;
        }
        .pb-bulk-delete-btn:hover { background: #c82333; }
        .pb-select-toggle-btn {
            display: flex; align-items: center; gap: 5px;
            padding: 4px 10px; border-radius: var(--radius-xs);
            background: var(--surface-2); border: 1px solid var(--border);
            color: var(--text-muted); font-size: .75rem; cursor: pointer; font-family: inherit;
            transition: var(--transition);
        }
        .pb-select-toggle-btn:hover { border-color: var(--red-mid); color: var(--red); }
        .pb-ov-toggle {
            background: none; border: none; cursor: pointer;
            color: var(--text-muted); font-size: .75rem; padding: 2px 4px;
            transition: color var(--transition); flex-shrink: 0;
        }
        .pb-ov-toggle:hover { color: var(--red); }

        /* ── Full iframe canvas ── */
        .pb-iframe-wrap {
            position: absolute;
            top: 0; left: 216px; right: 0; bottom: 0;
            background: #e5e7eb;
            display: flex; flex-direction: column;
            transition: left .25s cubic-bezier(.4,0,.2,1);
            overflow: hidden;
        }
        .pb-sidebar.collapsed ~ .pb-iframe-wrap,
        .pb-wrap.sidebar-collapsed .pb-iframe-wrap {
            left: 0;
        }
        .pb-canvas-bar {
            display: flex; align-items: center; gap: 8px;
            padding: 7px 14px;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
            font-size: .75rem; color: var(--text-muted);
        }
        .pb-canvas-bar-left { display: flex; align-items: center; gap: 8px; flex: 1; }
        .pb-canvas-bar-right { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }
        .pb-preview-dots { display: flex; gap: 5px; }
        .pb-preview-dots span { width: 10px; height: 10px; border-radius: 50%; }
        .pb-preview-dots span:nth-child(1) { background: #ff5f57; }
        .pb-preview-dots span:nth-child(2) { background: #febc2e; }
        .pb-preview-dots span:nth-child(3) { background: #28c840; }
        .pb-canvas-url {
            font-size: .72rem; background: var(--surface-2);
            border: 1px solid var(--border); border-radius: 20px;
            padding: 3px 12px; color: var(--text-muted);
            flex: 1; max-width: 300px; white-space: nowrap;
            overflow: hidden; text-overflow: ellipsis;
        }
        .pb-preview-refresh {
            background: none; border: 1px solid var(--border);
            border-radius: var(--radius-xs); color: var(--text-muted);
            width: 26px; height: 26px;
            display: flex; align-items: center; justify-content: center;
            font-size: .75rem; cursor: pointer; transition: var(--transition); flex-shrink: 0;
        }
        .pb-preview-refresh:hover { color: var(--red); border-color: var(--red-mid); background: var(--red-soft); }
        #pbCanvas {
            flex: 1; width: 100%; border: none;
            background: #fff; display: block;
            min-height: 0;
        }
        /* Mobile preview mode */
        .pb-iframe-wrap.mobile-preview {
            align-items: center;
            background: #374151;
            padding: 20px;
        }
        .pb-iframe-wrap.mobile-preview #pbCanvas {
            width: 375px;
            flex: none;
            height: 100%;
            border-radius: 12px;
            box-shadow: 0 0 0 2px #1f2937, 0 20px 60px rgba(0,0,0,.5);
        }
        .pb-preview-loading {
            position: absolute; inset: 0;
            display: flex; align-items: center; justify-content: center;
            flex-direction: column; gap: 10px;
            color: var(--text-muted); font-size: .82rem;
            background: var(--surface); z-index: 5;
            pointer-events: none;
        }
        .pb-preview-loading i { font-size: 1.5rem; color: var(--border); }
        .pb-preview-loading.hidden { display: none; }

        /* iframe load error */
        .pb-canvas-error {
            position: absolute; inset: 0;
            display: none; align-items: center; justify-content: center;
            flex-direction: column; gap: 12px;
            background: var(--surface); z-index: 5;
        }
        .pb-canvas-error.visible { display: flex; }
        .pb-canvas-error i { font-size: 2rem; color: var(--red); }
        .pb-canvas-error p { font-size: .85rem; color: var(--text-muted); }

        /* Section cards — kept for section overview only, not canvas */
        .pb-drag-handle {
            cursor: grab; color: var(--text-muted);
            font-size: .9rem; flex-shrink: 0;
            padding: 2px 4px; border-radius: 4px;
            transition: color var(--transition);
        }
        .pb-drag-handle:hover { color: var(--red); }
        .pb-drag-handle:active { cursor: grabbing; }
        .pb-icon-btn {
            width: 28px; height: 28px;
            display: flex; align-items: center; justify-content: center;
            border: 1px solid var(--border); border-radius: var(--radius-xs);
            background: var(--surface); color: var(--text-muted);
            cursor: pointer; font-size: .76rem; transition: var(--transition);
            font-family: inherit;
        }
        .pb-icon-btn:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }
        .pb-icon-btn.pb-delete:hover { background: #fff1f0; color: #dc3545; border-color: #fecdd3; }

        /* ══ DARK OVERRIDES ══ */
        [data-theme="dark"] .pb-canvas-url { background: #343a40; }

        /* ══ MEDIA PICKER OVERLAY ══ */
        .pb-media-overlay {
            position: absolute;
            top: 0; left: 0; bottom: 0;
            width: 220px;
            background: var(--surface);
            z-index: 20;
            display: flex; flex-direction: column;
            border-right: 1px solid var(--border);
        }
        .pb-media-overlay-head {
            display: flex; align-items: center; justify-content: space-between;
            padding: 12px 16px; border-bottom: 1px solid var(--border);
            font-size: .85rem; font-weight: 600; color: var(--text);
            background: var(--surface); flex-shrink: 0;
        }
        .pb-media-overlay-close {
            background: none; border: 1px solid var(--border);
            border-radius: var(--radius-xs); color: var(--text-muted);
            width: 30px; height: 30px; cursor: pointer; font-size: .85rem;
            display: flex; align-items: center; justify-content: center;
            transition: var(--transition);
        }
        .pb-media-overlay-close:hover { background: var(--red-soft); color: var(--red); border-color: var(--red-mid); }
        .pb-media-overlay-body {
            flex: 1; overflow-y: auto; padding: 14px 16px; min-height: 0;
        }

        /* ══ MODAL FIELDS — reused from page_builder_tab.php ══ */
        .pb-modal-body { padding: 24px; max-height: 72vh; overflow-y: auto; }
        .pb-field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .pb-field-grid .span-2 { grid-column: 1 / -1; }
        .pb-field { display: flex; flex-direction: column; gap: 4px; }
        .pb-label { font-size: .8rem; font-weight: 600; color: var(--text); }
        .pb-input, .pb-select, .pb-textarea {
            border: 1px solid var(--border); border-radius: var(--radius-xs);
            padding: 8px 11px; font-size: .875rem;
            background: var(--surface); color: var(--text);
            width: 100%; min-width: 0; transition: border-color var(--transition);
            font-family: inherit;
        }
        /* Narrow sidebar fields: fade long values to "…" instead of a hard
           mid-word clip once the value outgrows the input (still scrolls
           to full text while focused/editing). */
        .pb-input { overflow: hidden; text-overflow: ellipsis; }
        .pb-input:focus, .pb-select:focus, .pb-textarea:focus {
            outline: none; border-color: var(--red);
            box-shadow: 0 0 0 3px rgba(220,53,69,.1);
        }
        .pb-textarea { resize: vertical; min-height: 80px; }
        .pb-hint { font-size: .72rem; color: var(--text-muted); margin-top: 2px; }

        /* (Quill removed — Sprint 2g cleanup) */

        /* Sub-cards (stats / features / gallery repeaters) */
        .pb-sub-list { display: flex; flex-direction: column; gap: 8px; margin-top: 8px; }
        .pb-sub-card {
            background: var(--surface-2); border: 1px solid var(--border);
            border-radius: var(--radius-xs); padding: 10px 12px;
            display: flex; align-items: flex-start; gap: 8px;
        }
        .pb-sub-card .pb-drag-handle { margin-top: 2px; }
        .pb-sub-fields { flex: 1; display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .pb-sub-fields.cols-1 { grid-template-columns: 1fr; }
        .pb-sub-remove {
            color: var(--text-muted); background: none; border: none;
            cursor: pointer; padding: 2px 5px; font-size: .85rem;
            transition: color var(--transition); flex-shrink: 0;
        }
        .pb-sub-remove:hover { color: #dc3545; }
        .pb-sub-add-btn {
            display: flex; align-items: center; gap: 6px;
            font-size: .82rem; color: var(--red);
            background: var(--red-soft); border: 1px dashed var(--red-mid);
            border-radius: var(--radius-xs); padding: 7px 12px;
            cursor: pointer; transition: var(--transition);
            margin-top: 4px; width: 100%; font-family: inherit;
        }
        .pb-sub-add-btn:hover { background: var(--red-mid); }

        /* Nav item repeater (SITE tab) — stacked rows so nothing overflows the narrow sidebar */
        .pb-nav-head { display: flex; align-items: center; gap: 8px; }
        .pb-nav-head .pb-input { flex: 1; min-width: 0; }
        .pb-nav-head .pb-drag-handle { margin-top: 0; }
        .pb-seg {
            display: inline-flex; align-self: flex-start;
            background: var(--surface); border: 1px solid var(--border);
            border-radius: 999px; padding: 2px; gap: 2px;
        }
        .pb-seg button {
            border: none; background: none; cursor: pointer; font-family: inherit;
            font-size: .68rem; font-weight: 600; padding: 4px 12px; border-radius: 999px;
            color: var(--text-muted); transition: var(--transition);
        }
        .pb-seg button.active { background: var(--red); color: #fff; }
        .pb-switch-row {
            display: flex; align-items: center; justify-content: space-between;
            cursor: pointer;
        }
        .pb-switch-row .pb-switch-label { font-size: .72rem; color: var(--text-muted); font-weight: 600; }
        .pb-switch { position: relative; display: inline-block; width: 30px; height: 17px; flex-shrink: 0; }
        .pb-switch input { position: absolute; opacity: 0; width: 0; height: 0; }
        .pb-switch .pb-switch-slider {
            position: absolute; inset: 0; background: var(--border); border-radius: 999px;
            transition: var(--transition);
        }
        .pb-switch .pb-switch-slider::before {
            content: ''; position: absolute; width: 13px; height: 13px; left: 2px; top: 2px;
            background: #fff; border-radius: 50%; transition: var(--transition);
        }
        .pb-switch input:checked + .pb-switch-slider { background: var(--red); }
        .pb-switch input:checked + .pb-switch-slider::before { transform: translateX(13px); }

        /* Footer column links — stacked rows (label / type / target), separated
           by a hairline since a footer column can hold several of these. */
        .pb-footer-link-row { padding: 8px 0; border-top: 1px dashed var(--border); }
        .pb-footer-link-row:first-child { border-top: none; padding-top: 0; }

        /* Media picker */
        .pb-media-grid {
            display: grid; grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
            gap: 6px; max-height: 200px; overflow-y: auto;
            border: 1px solid var(--border); border-radius: var(--radius-xs);
            padding: 7px; background: var(--surface-2);
        }
        .pb-media-thumb {
            aspect-ratio: 1; border-radius: 4px; overflow: hidden;
            cursor: pointer; border: 2px solid transparent;
            transition: border-color var(--transition); position: relative;
        }
        .pb-media-thumb:hover, .pb-media-thumb.selected { border-color: var(--red); }
        .pb-media-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .pb-media-thumb.selected::after {
            content: '✓'; position: absolute; inset: 0;
            background: rgba(220,53,69,.5); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.1rem; font-weight: 700;
        }
        .pb-media-path {
            font-size: .71rem; font-family: monospace;
            background: var(--surface-2); padding: 4px 8px; border-radius: 4px;
            color: var(--text-muted); margin-top: 4px; word-break: break-all;
        }

        /* ══ DARK OVERRIDES ══ */
        [data-theme="dark"] .pb-add-btn   { background: #343a40; }
        [data-theme="dark"] .pb-sub-card  { background: #343a40; }
        [data-theme="dark"] .pb-input,
        [data-theme="dark"] .pb-select,
        [data-theme="dark"] .pb-textarea  { background: #2c3034; border-color: #3d4349; }
        [data-theme="dark"] .pb-media-grid { background: #212529; }

        /* ══ CROP UI ══ */
        #pbCropModal { position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center; }
        .pb-crop-backdrop { position:absolute;inset:0;background:rgba(0,0,0,.6);backdrop-filter:blur(3px); }
        .pb-crop-box { position:relative;background:var(--surface);border-radius:var(--radius);box-shadow:var(--shadow-md);width:min(700px,90vw);display:flex;flex-direction:column;overflow:hidden;max-height:90vh; }
        .pb-crop-head { display:flex;align-items:center;gap:10px;padding:14px 18px;border-bottom:1px solid var(--border);font-size:.85rem;font-weight:600;color:var(--text);flex-shrink:0; }
        .pb-crop-close { margin-left:auto;background:none;border:1px solid var(--border);border-radius:var(--radius-xs);color:var(--text-muted);width:28px;height:28px;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:var(--transition); }
        .pb-crop-close:hover { background:var(--red-soft);color:var(--red); }
        .pb-crop-body { padding:16px 18px;display:flex;flex-direction:column;gap:12px;overflow-y:auto;flex:1; }
        .pb-crop-ratios { display:flex;gap:6px;flex-wrap:wrap; }
        .pb-ratio-btn { padding:4px 12px;border-radius:16px;border:1px solid var(--border);background:var(--surface);color:var(--text-muted);font-size:.78rem;cursor:pointer;font-family:inherit;transition:var(--transition); }
        .pb-ratio-btn:hover { border-color:var(--red-mid);color:var(--red); }
        .pb-ratio-btn.active { background:var(--red);color:#fff;border-color:var(--red); }
        .pb-crop-canvas-wrap { position:relative;background:#111;border-radius:var(--radius-xs);overflow:hidden;height:320px;display:flex;align-items:center;justify-content:center; }
        #pbCropImg { max-width:100%;max-height:100%;object-fit:contain;display:block;user-select:none; }
        .pb-crop-region { position:absolute;border:2px solid #fff;box-shadow:0 0 0 9999px rgba(0,0,0,.45);cursor:move;box-sizing:border-box; }
        .pb-crop-handle { position:absolute;width:10px;height:10px;background:#fff;border-radius:2px; }
        .pb-crop-handle.nw { top:-5px;left:-5px;cursor:nw-resize; }
        .pb-crop-handle.ne { top:-5px;right:-5px;cursor:ne-resize; }
        .pb-crop-handle.sw { bottom:-5px;left:-5px;cursor:sw-resize; }
        .pb-crop-handle.se { bottom:-5px;right:-5px;cursor:se-resize; }
        .pb-crop-alt-row { display:flex;align-items:center;gap:10px;flex-wrap:wrap; }
        .pb-crop-alt-row label { font-size:.78rem;font-weight:600;color:var(--text);min-width:55px; }
        #pbCropAlt { flex:1;min-width:160px;padding:6px 10px;border:1px solid var(--border);border-radius:var(--radius-xs);background:var(--surface);color:var(--text);font-size:.82rem;font-family:inherit; }
        #pbCropAlt:focus { outline:none;border-color:var(--red); }
        .pb-crop-foot { display:flex;justify-content:flex-end;gap:8px;padding:12px 18px;border-top:1px solid var(--border);flex-shrink:0; }

        /* ══ MAP POPOVER ══ */
        #pbMapPopover { background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow-md);width:min(500px,90vw);overflow:hidden; }
        .pb-map-pop-head { display:flex;align-items:center;gap:8px;padding:12px 16px;border-bottom:1px solid var(--border);font-size:.84rem;font-weight:600;color:var(--text); }
        .pb-map-pop-body { padding:14px 16px;display:flex;flex-direction:column;gap:10px; }
        .pb-map-pop-hint { font-size:.78rem;color:var(--text-muted);line-height:1.5;margin:0; }
        .pb-map-pop-hint code { background:var(--surface-2);padding:1px 5px;border-radius:3px;font-size:.75rem; }
        .pb-map-pop-input { width:100%;padding:8px 12px;border:1px solid var(--border);border-radius:var(--radius-xs);background:var(--surface);color:var(--text);font-size:.82rem;font-family:inherit; }
        .pb-map-pop-input:focus { outline:none;border-color:var(--red); }
        .pb-map-pop-preview { margin-top:6px;border-radius:var(--radius-xs);overflow:hidden; }
        .pb-map-pop-foot { display:flex;justify-content:flex-end;gap:8px;padding:10px 16px;border-top:1px solid var(--border); }

        /* ══ VIEW TOGGLE (Draft / Published) ══ */
        .pb-view-toggle {
            display: flex; gap: 2px;
            background: var(--surface-2); border: 1px solid var(--border);
            border-radius: var(--radius-sm); padding: 3px;
        }
        .pb-view-btn {
            display: flex; align-items: center; gap: 5px;
            padding: 5px 12px; border-radius: calc(var(--radius-sm) - 2px);
            border: none; background: transparent;
            color: var(--text-muted); font-size: .78rem; cursor: pointer;
            font-family: inherit; transition: var(--transition);
        }
        .pb-view-btn:hover { color: var(--text); background: var(--surface); }
        .pb-view-btn.active { background: var(--surface); color: var(--text); font-weight: 600; box-shadow: var(--shadow-xs); }
        .pb-view-btn.active i { color: var(--red); }

        /* Read-only banner inside iframe (shown in published view) */
        .pb-readonly-bar {
            position: fixed; top: 0; left: 0; right: 0; z-index: 99999;
            height: 28px; background: #1e40af;
            display: flex; align-items: center; justify-content: center;
            font-size: .72rem; font-weight: 600; color: #fff;
            pointer-events: none; letter-spacing: .04em;
            font-family: sans-serif;
        }

        /* ══ AUTOSAVE STATUS ══ */
        #pbSaveStatus { display: none; align-items: center; gap: 5px; font-size: .78rem; }
        #pbSaveStatus.saving { display: flex !important; color: var(--text-muted); }
        #pbSaveStatus.saved  { display: flex !important; color: #198754; }
        #pbSaveStatus.error  { display: flex !important; color: #dc3545; }
        @keyframes pbSavedFade { 0%,70%{opacity:1} 100%{opacity:0} }
        #pbSaveStatus.saved  { animation: pbSavedFade 2.5s forwards; }

        .pb-retry-banner {
            position: fixed; bottom: 16px; left: 50%; transform: translateX(-50%);
            background: #dc3545; color: #fff; padding: 10px 18px;
            border-radius: var(--radius-sm); font-size: .82rem;
            display: flex; align-items: center; gap: 10px;
            box-shadow: var(--shadow-md); z-index: 9999;
            animation: slideUp .2s ease;
        }
        @keyframes slideUp { from{transform:translateX(-50%) translateY(20px);opacity:0} to{transform:translateX(-50%) translateY(0);opacity:1} }
        .pb-retry-banner button {
            background: rgba(255,255,255,.25); border: 1px solid rgba(255,255,255,.4);
            color: #fff; padding: 4px 10px; border-radius: var(--radius-xs);
            font-size: .78rem; cursor: pointer; font-family: inherit;
            transition: background .15s;
        }
        .pb-retry-banner button:hover { background: rgba(255,255,255,.4); }

        /* ══ RESPONSIVE ══ */
        @media (max-width: 900px) {
            .pb-sidebar { transform: translateX(-216px); box-shadow: none; }
            .pb-iframe-wrap { left: 0; }
            .pb-sidebar.open { transform: translateX(0); box-shadow: 4px 0 20px rgba(0,0,0,.15); }
        }

        /* ══ SPRINT 2g — RICH TEXT FORMAT TOOLBAR ══ */
        #pbFormatBar {
            position: fixed; z-index: 99999;
            background: #1e1e1e; border: 1px solid #444; border-radius: 7px;
            padding: 4px 6px; display: flex; align-items: center; gap: 3px;
            box-shadow: 0 4px 18px rgba(0,0,0,.45);
            animation: pbFmtIn .12s ease;
            transform-origin: bottom center;
            white-space: nowrap;
            font-family: sans-serif;
        }
        @keyframes pbFmtIn {
            from { opacity: 0; transform: translateY(6px) scale(.95); }
            to   { opacity: 1; transform: translateY(0)   scale(1);   }
        }
        .pb-fmt-btn {
            min-width: 28px; height: 26px; padding: 0 7px;
            border: none; border-radius: 4px;
            background: transparent; color: #ddd;
            font-size: .8rem; cursor: pointer; font-family: inherit;
            display: flex; align-items: center; justify-content: center;
            transition: background .1s, color .1s;
        }
        .pb-fmt-btn:hover  { background: rgba(255,255,255,.14); color: #fff; }
        .pb-fmt-btn.active { background: rgba(220,53,69,.35);  color: #ff8080; }
        .pb-fmt-sep { width: 1px; height: 18px; background: #444; margin: 0 3px; }

        /* ══ SPRINT 2g — MOBILE PREVIEW DEVICE FRAME ══ */
        .pb-iframe-wrap.mobile-preview {
            align-items: center;
            background: #1a1f2b;
            justify-content: center;
        }
        .pb-device-frame {
            display: none;
            position: relative;
            width: 393px;
            height: 100%;
            max-height: calc(100% - 40px);
            border: 8px solid #2a2e3d;
            border-radius: 40px;
            box-shadow: 0 0 0 2px #3d4358, 0 24px 80px rgba(0,0,0,.6),
                        inset 0 0 0 1px rgba(255,255,255,.07);
            overflow: hidden;
            flex-shrink: 0;
        }
        .pb-device-frame::before {
            content: '';
            position: absolute; top: 0; left: 50%; transform: translateX(-50%);
            width: 120px; height: 28px;
            background: #2a2e3d; border-radius: 0 0 18px 18px;
            z-index: 2;
        }
        .pb-iframe-wrap.mobile-preview .pb-device-frame { display: block; }
        .pb-iframe-wrap.mobile-preview #pbCanvas {
            width: 375px !important; height: 100% !important;
            border-radius: 0; flex: none;
            box-shadow: none; border: none;
        }

        /* ══ SPRINT 2g — POLISH ══ */

        /* Drop-line: slide + fade */
        /* (defined inline in pb_edit.js; transition enhanced there) */

        /* Saved ✓ green pulse */
        @keyframes pbSavedPulse {
            0%   { color: #22c55e; opacity: 1; }
            60%  { color: #22c55e; opacity: 1; }
            100% { color: var(--text-muted); opacity: .55; }
        }
        #pbSaveStatus.saved {
            animation: pbSavedPulse 2s forwards;
        }
        #pbSaveStatus.saved .pb-status-icon { color: #22c55e; }

        /* Publish button amber pulse + green clean */
        @keyframes pbAmberPulse {
            0%, 100% { background: #d97706; box-shadow: 0 0 0 0 rgba(217,119,6,.5); }
            50%       { background: #b45309; box-shadow: 0 0 0 6px rgba(217,119,6,0); }
        }
        .pb-btn-publish-dirty {
            background: #d97706 !important; color: #fff !important;
            animation: pbAmberPulse 2s ease-in-out infinite !important;
            border-color: transparent !important;
        }
        .pb-btn-publish-dirty:hover { animation: none !important; background: #b45309 !important; }
        .pb-btn-publish-clean {
            background: #16a34a !important; color: #fff !important;
            animation: none !important; box-shadow: none !important;
        }
        .pb-btn-publish-clean:hover { background: #15803d !important; }

        /* Skeleton shimmer on iframe load */
        @keyframes pbShimmer {
            0%   { background-position: -600px 0; }
            100% { background-position:  600px 0; }
        }
        #pbCanvasShimmer {
            position: absolute; inset: 0; pointer-events: none; z-index: 5;
            background: linear-gradient(90deg,
                rgba(255,255,255,0)   0%,
                rgba(255,255,255,.08) 50%,
                rgba(255,255,255,0)   100%);
            background-size: 600px 100%;
            animation: pbShimmer 1.2s linear infinite;
            display: none;
            border-radius: 0;
        }
        #pbCanvasShimmer.active { display: block; }
        /* Base grey placeholder while loading */
        #pbCanvasShimmer.active::before {
            content: '';
            position: absolute; inset: 0;
            background: var(--surface-2, #f3f4f6);
        }
        /* ══ TOPBAR REDESIGN ══ */
        .pb-topbar {
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            align-items: center;
            padding: 8px 16px;
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
            gap: 12px;
        }
        .pb-topbar-left {
            display: flex; align-items: center; gap: 10px; min-width: 0;
        }
        .pb-topbar-center {
            display: flex; align-items: center; gap: 8px;
            background: var(--surface-2);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 4px 10px 4px 8px;
            min-width: 0; max-width: 340px;
        }
        .pb-topbar-right {
            display: flex; align-items: center; gap: 8px; flex-shrink: 0;
            justify-content: flex-end;
        }

        /* JC brand chip */
        .pb-brand-chip {
            display: inline-flex; align-items: center; gap: 0;
            background: #1a1a1f; color: #fff;
            border-radius: 6px; padding: 3px 8px;
            font-size: .73rem; font-weight: 700; letter-spacing: .01em;
            flex-shrink: 0; white-space: nowrap;
        }
        .pb-brand-chip .jc-red { color: var(--red); }
        .pb-brand-chip .jc-pipe { color: #444; margin: 0 5px; }
        .pb-brand-chip .jc-title { color: #bbb; font-weight: 500; }

        /* Section count text */
        #pbSectionCount { font-size: .75rem; color: var(--text-muted); white-space: nowrap; }

        /* Center URL bar */
        .pb-topbar-center .pb-preview-dots { display: flex; gap: 4px; flex-shrink: 0; }
        .pb-topbar-center .pb-preview-dots span { width: 9px; height: 9px; border-radius: 50%; }
        .pb-topbar-center .pb-preview-dots span:nth-child(1) { background: #ff5f57; }
        .pb-topbar-center .pb-preview-dots span:nth-child(2) { background: #febc2e; }
        .pb-topbar-center .pb-preview-dots span:nth-child(3) { background: #28c840; }
        .pb-topbar-url {
            font-size: .71rem; color: var(--text-muted);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            flex: 1; min-width: 0;
        }

        /* Publish button prominent */
        #pbPublishBtn {
            padding: 8px 20px !important;
            font-weight: 700 !important;
            border-radius: 8px !important;
            font-size: .85rem !important;
        }
        .pb-btn-publish-clean {
            background: #16a34a !important; color: #fff !important;
        }
        .pb-btn-publish-dirty {
            background: #d97706 !important; color: #fff !important;
        }

        /* Status badge container */
        #pbStatusBadge { flex-shrink: 0; }

        /* ══ SECTIONS TAB — LAYER LIST ══ */
        /* Type icon badge */
        .pb-ov-type-icon {
            width: 28px; height: 28px; flex-shrink: 0;
            border-radius: 6px;
            background: var(--red-soft);
            display: flex; align-items: center; justify-content: center;
        }
        .pb-ov-type-icon i { color: var(--red); font-size: .72rem; }

        /* Toggle / delete button hover improvements */
        .pb-ov-toggle { border-radius: 5px; }
        .pb-ov-toggle:hover { background: var(--red-soft); }
        .pb-ov-toggle.pb-delete:hover { background: #fff1f0; color: #dc3545; }

        /* Draft badge restyle */
        .pb-overview-item .pb-ov-badge {
            background: #fff3cd; color: #92400e;
            border: 1px solid #fcd34d; font-size: .58rem;
            padding: 1px 5px; border-radius: 8px;
        }

        /* Sprint 28 — the old floating "+" insert-picker popover CSS lived
           here (#pbInsertPicker, .pb-picker-*). Replaced by the inline
           insert-drawer, which is a normal part of the page layout inside
           the iframe (see the "SPRINT 3b.5 — INLINE + GAPS" CSS block in
           pb_edit.js), so there's no floating overlay to style here anymore. */

        [data-theme="dark"] .pb-brand-chip { background: #0d0d12; }
        [data-theme="dark"] .pb-topbar-center { background: #343a40; }
        [data-theme="dark"] .pb-tab-btn { background: none; }
        [data-theme="dark"] .pb-block-preview { background: #2c3034; }
        [data-theme="dark"] .pb-block-label { color: var(--text); }
        [data-theme="dark"] .pb-ov-toggle.pb-delete:hover { background: #3d1212; }
        [data-theme="dark"] .pb-overview-item .pb-ov-badge { background: #3d2e00; color: #fcd34d; border-color: #6d5000; }

        /* ══ SECTIONS PANEL — On page / Archived views, Live · Draft · Archived status ══
           One list holds every section in page order (rows from pbRenderSectionRows);
           data-view on the list shows either the on-page rows or the archived ones, so
           drag-to-reorder still saves the full order. Row actions show on hover/focus,
           in place of the status chip, so labels keep the width. */
        .pb-sec-head { display: flex; align-items: center; gap: 6px; padding: 8px 8px 6px; flex-shrink: 0; }
        .pb-sec-views.jc-pills {
            flex: 1; display: flex; flex-wrap: nowrap; gap: 2px; padding: 3px; width: auto;
            background: var(--jc-surface); border: 1px solid var(--jc-border); border-radius: 9px;
        }
        .pb-sec-views .jc-pill {
            flex: 1; min-width: 0; height: 26px; padding: 0 6px; gap: 5px; border-radius: 6px;
            display: inline-flex; align-items: center; justify-content: center; font-size: 11.5px;
        }
        .pb-sec-views .jc-pill .jc-tabbar-count { margin: 0; font-size: 10.5px; font-weight: 600; }
        .pb-sec-views .jc-pill[aria-pressed="true"] .jc-tabbar-count { color: inherit; }
        .pb-sec-head .pb-select-toggle-btn { width: 32px; height: 32px; padding: 0; justify-content: center; flex-shrink: 0; }
        .pb-sec-head .pb-select-toggle-btn:disabled { opacity: .45; cursor: default; }
        .pb-sec-head .pb-select-toggle-btn[aria-pressed="true"] { border-color: var(--red-mid); color: var(--red); }
        .pb-sec-hint { margin: 0; padding: 0 10px 6px; font-size: 11px; line-height: 1.4; color: var(--jc-muted); flex-shrink: 0; }

        #pbSectionOverview[data-view="page"] .pb-overview-item[data-state="archived"],
        #pbSectionOverview[data-view="archived"] .pb-overview-item:not([data-state="archived"]) { display: none; }
        #pbSectionOverview[data-view="archived"] .pb-drag-handle { display: none; }
        .pb-overview-item[data-state="archived"] .pb-ov-type-icon { filter: grayscale(1); opacity: .6; }
        .pb-overview-item[data-state="archived"] [data-act="history"] { display: none; }

        .pb-ov-status.jc-badge { flex-shrink: 0; gap: 4px; padding: 0 7px; font-size: 10px; line-height: 17px; }
        .pb-ov-status.jc-badge::before { width: 5px; height: 5px; }
        /* Actions sit over the chip, transparent until hover/focus — still in the
           tab order, so keyboard users reach them (focus-within reveals them). */
        #pbSectionOverview .pb-overview-item { position: relative; }
        #pbSectionOverview .pb-overview-item:focus-within { background: var(--surface-2); }
        [data-theme="light"] #pbSectionOverview .pb-overview-item:focus-within { background: #ffffff; }
        .pb-ov-actions {
            position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
            display: flex; align-items: center; gap: 1px; padding-left: 6px;
            background: inherit; opacity: 0; pointer-events: none; transition: opacity .12s;
        }
        .pb-overview-item:hover .pb-ov-actions,
        .pb-overview-item:focus-within .pb-ov-actions { opacity: 1; pointer-events: auto; }
        .pb-overview-item:hover .pb-ov-status,
        .pb-overview-item:focus-within .pb-ov-status { visibility: hidden; }
        @media (hover: none) {
            .pb-ov-actions { opacity: 1; pointer-events: auto; }
            .pb-ov-status.jc-badge { visibility: hidden; }
        }
        .pb-sections-selecting .pb-ov-actions { display: none; }
        .pb-sections-selecting .pb-ov-status.jc-badge { visibility: visible; }
        .pb-sections-selecting .pb-drag-handle { display: none; }

        .pb-sec-empty {
            display: flex; flex-direction: column; align-items: center; gap: 4px;
            padding: 28px 18px; text-align: center; font-size: 11.5px; line-height: 1.45; color: var(--jc-muted);
        }
        .pb-sec-empty[hidden] { display: none; }
        .pb-sec-empty > i { font-size: 20px; color: var(--jc-faint); margin-bottom: 6px; }
        .pb-sec-empty strong { font-size: 12.5px; font-weight: 600; color: var(--jc-text); }

        /* Bulk bar: the count on its own line, the two actions sharing the next */
        .pb-bulk-bar.visible { flex-wrap: wrap; row-gap: 6px; }
        .pb-bulk-bar .pb-bulk-count { flex: 1 1 100%; }
        .pb-bulk-bar .pb-bulk-archive-btn, .pb-bulk-bar .pb-bulk-delete-btn { flex: 1; justify-content: center; }
        .pb-bulk-archive-btn {
            display: flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: var(--radius-xs);
            background: var(--jc-surface); color: var(--jc-text); border: 1px solid var(--jc-border);
            font-size: .76rem; font-weight: 600; cursor: pointer; font-family: inherit;
        }
        .pb-bulk-archive-btn:hover { border-color: var(--red-mid); color: var(--red); }
        .pb-bulk-bar button:disabled { opacity: .5; cursor: default; }

    </style>

<!-- ══ BUILDER SHELL ══ -->
<div class="pb-shell">

            <!-- Action bar -->
            <div class="pb-topbar">
                <!-- LEFT: brand chip + section count -->
                <div class="pb-topbar-left">
                    <button class="pb-icon-btn" id="pbHamburgerBtn" title="Toggle sidebar">
                        <i class="fas fa-bars"></i>
                    </button>
                    <div class="pb-brand-chip">
                        <span class="jc-red">JC</span>
                        <span class="jc-pipe">|</span>
                        <span class="jc-title">Page Builder</span>
                    </div>
                    <span id="pbSectionCount">
                        <?= $pb_on_page ?> section<?= $pb_on_page !== 1 ? 's' : '' ?> on canvas
                    </span>
                </div>

                <!-- CENTER: browser-chrome URL bar -->
                <div class="pb-topbar-center">
                    <div class="pb-preview-dots">
                        <span></span><span></span><span></span>
                    </div>
                    <span class="pb-topbar-url"><?= htmlspecialchars($base_url . '/index.php') ?></span>
                </div>

                <!-- RIGHT: autosave status, view toggle, publish -->
                <div class="pb-topbar-right">
                    <span id="pbSaveStatus" style="display:none;font-size:.78rem;"></span>
                    <div id="pbStatusBadge">
                        <?php if ($has_draft): ?>
                        <span class="pb-draft-badge"><i class="fas fa-circle" style="font-size:.45rem;"></i> Unpublished changes</span>
                        <?php else: ?>
                        <span class="pb-published-badge"><i class="fas fa-check-circle"></i> All changes published</span>
                        <?php endif; ?>
                    </div>
                    <!-- Draft / Published view toggle -->
                    <div class="pb-view-toggle" id="pbViewToggle">
                        <button class="pb-view-btn active" id="pbViewDraft"
                                onclick="pbSetView('draft')">
                            <i class="fas fa-pencil-alt"></i> Draft
                        </button>
                        <button class="pb-view-btn" id="pbViewPublished"
                                onclick="pbSetView('published')">
                            <i class="fas fa-eye"></i> Published
                        </button>
                    </div>
                    <button id="pbPublishBtn"
                            class="pb-btn <?= $has_draft ? 'pb-btn-publish-dirty' : 'pb-btn-publish-clean' ?>"
                            onclick="pbPublish(this)">
                        <?php if ($has_draft): ?>
                        <i class="fas fa-exclamation-circle"></i> Publish Changes
                        <?php else: ?>
                        <i class="fas fa-check-circle"></i> Published
                        <?php endif; ?>
                    </button>
                </div>
            </div>

            <!-- 2-panel layout: floating sidebar + full iframe canvas -->
            <div class="pb-wrap" id="pbWrap">

                <!-- ── FLOATING TOOLS SIDEBAR ── -->
                <div class="pb-sidebar" id="pbSidebar">

                    <!-- Toggle tab -->
                    <button class="pb-sidebar-toggle" id="pbSidebarToggle" title="Toggle sidebar">
                        <i class="fas fa-chevron-left" id="pbSidebarToggleIcon"></i>
                    </button>

                    <!-- Sidebar header -->
                    <div class="pb-sidebar-head">
                        <div class="pb-sidebar-head-icon"><i class="fas fa-layer-group"></i></div>
                        <div>
                            <div class="pb-sidebar-head-title">Page Builder</div>
                            <div class="pb-sidebar-head-sub">Drag or click to add</div>
                        </div>
                    </div>

                    <!-- Tab buttons -->
                    <div class="pb-sidebar-tabs">
                        <button class="pb-tab-btn active" id="pbTabBlocks"
                                onclick="pbTabSwitch(this, 'blocks')">
                            <i class="fas fa-plus-square"></i>
                            Add Block
                        </button>
                        <button class="pb-tab-btn" id="pbTabSections"
                                onclick="pbTabSwitch(this, 'sections')">
                            <i class="fas fa-layer-group"></i>
                            Sections
                        </button>
                        <button class="pb-tab-btn" id="pbTabMedia"
                                onclick="pbTabSwitch(this, 'media')">
                            <i class="fas fa-images"></i>
                            Media
                        </button>
                        <button class="pb-tab-btn" id="pbTabPages"
                                onclick="pbTabSwitch(this, 'pages')">
                            <i class="fas fa-file-alt"></i>
                            Pages
                        </button>
                        <button class="pb-tab-btn" id="pbTabSite"
                                onclick="pbTabSwitch(this, 'site')">
                            <i class="fas fa-cog"></i>
                            Site
                        </button>
                    </div>

                    <!-- ADD BLOCK panel -->
                    <div class="pb-tab-panel active" id="pbPanelBlocks">
                        <div class="pb-blocks-grid">

                            <!-- ── Page Blocks ── -->
                            <div class="pb-grid-divider">
                                <i class="fas fa-th-large" style="margin-right:5px;color:#dc3545"></i>Page Blocks
                            </div>
                            <?php foreach ($block_meta as $type => $meta):
                                $disabled = !in_array($type, $pb_multi_instance, true)
                                         && (($pb_type_counts[$type] ?? 0) > 0);
                                if ($disabled) continue;
                            ?>
                            <button class="pb-add-btn" draggable="true"
                                    data-block-type="<?= $type ?>"
                                    title="Drag onto canvas or click to add">
                                <div class="pb-block-preview">
                                    <i class="fas <?= $meta['icon'] ?>"></i>
                                </div>
                                <div class="pb-block-label">
                                    <span><?= $meta['label'] ?></span>
                                    <i class="fas fa-grip-vertical pb-grip"></i>
                                </div>
                            </button>
                            <?php endforeach; ?>

                            <!-- ── Free Elements ── -->
                            <div class="pb-grid-divider" id="pbElementsGridDivider">
                                <i class="fas fa-vector-square" style="margin-right:5px;color:#38bdf8"></i>Elements
                            </div>
                            <p class="pb-el-hint">Click a section on the page, then add — or drag onto any section.</p>
                            <div class="pb-el-grid">
                                <button type="button" class="pb-el-card" data-element-type="text"
                                        draggable="true" onclick="pbAddElement('text')"
                                        title="Text Box">
                                    <div class="pb-ec-thumb"><i class="fas fa-font" style="color:#38bdf8"></i></div>
                                    <span class="pb-ec-name">Text Box</span>
                                </button>
                                <button type="button" class="pb-el-card" data-element-type="image"
                                        draggable="true" onclick="pbAddElement('image')"
                                        title="Image">
                                    <div class="pb-ec-thumb"><i class="fas fa-image" style="color:#22c55e"></i></div>
                                    <span class="pb-ec-name">Image</span>
                                </button>
                            </div>

                            <!-- ── Photo Frames ── -->
                            <div class="pb-grid-divider">
                                <i class="fas fa-crop-alt" style="margin-right:5px;color:#a78bfa"></i>Frames
                            </div>
                            <div class="pb-shape-grid">
                                <?php
                                $frames = [
                                    ['frame-circle',       'f-circle',  'Circle'],
                                    ['frame-rounded',      'f-rounded', 'Rounded'],
                                    ['frame-pill',         'f-pill',    'Pill'],
                                    ['frame-arch',         'f-arch',    'Arch'],
                                    ['frame-diamond',      'f-diamond', 'Diamond'],
                                    ['frame-hexagon',      'f-hex',     'Hexagon'],
                                    ['frame-star',         'f-star',    'Star'],
                                    ['frame-triangle',     'f-tri',     'Tri.'],
                                    ['frame-chevron',      'f-chev',    'Chevron'],
                                    ['frame-parallelogram','f-para',    'Para.'],
                                ];
                                foreach ($frames as $f): ?>
                                <button type="button" class="pb-shape-card pb-frame-sc"
                                        data-element-type="<?= $f[0] ?>"
                                        draggable="true"
                                        onclick="pbAddElement('<?= $f[0] ?>')"
                                        title="<?= $f[2] ?> frame — drag a photo onto this shape to fill it">
                                    <span class="pb-frame-icon <?= $f[1] ?>"></span>
                                    <span class="pb-sc-name"><?= $f[2] ?></span>
                                </button>
                                <?php endforeach; ?>
                            </div>

                            <!-- ── Shapes ── 3-col mini grid -->
                            <div class="pb-grid-divider">
                                <i class="fas fa-shapes" style="margin-right:5px;color:#f59e0b"></i>Shapes
                            </div>
                            <div class="pb-shape-grid">
                                <?php
                                $shapes = [
                                    ['shape-rect',         's-rect',    'Rect'],
                                    ['shape-circle',       's-circle',  'Circle'],
                                    ['shape-line',         's-line',    'Line'],
                                    ['shape-triangle',     's-tri',     'Triangle'],
                                    ['shape-pentagon',     's-pent',    'Pentagon'],
                                    ['shape-hexagon',      's-hex',     'Hexagon'],
                                    ['shape-star',         's-star',    'Star'],
                                    ['shape-arrow',        's-arrow',   'Arrow'],
                                    ['shape-diamond',      's-diamond', 'Diamond'],
                                    ['shape-cross',        's-cross',   'Cross'],
                                    ['shape-chevron',      's-chev',    'Chevron'],
                                    ['shape-parallelogram','s-para',    'Parall.'],
                                    ['shape-badge',        's-badge',   'Badge'],
                                ];
                                foreach ($shapes as $s): ?>
                                <button type="button" class="pb-shape-card"
                                        data-element-type="<?= $s[0] ?>"
                                        draggable="true"
                                        onclick="pbAddElement('<?= $s[0] ?>')"
                                        title="<?= $s[2] ?>">
                                    <span class="pb-shape-thumb <?= $s[1] ?>"></span>
                                    <span class="pb-sc-name"><?= $s[2] ?></span>
                                </button>
                                <?php endforeach; ?>
                            </div>

                        </div>
                    </div>

                    <!-- SECTIONS panel — On page / Archived views. Rows come from
                         PB_SECTION_ROWS via pbRenderSectionRows() (one template for
                         initial load, added blocks and restores). -->
                    <div class="pb-tab-panel" id="pbPanelSections">
                        <div class="pb-bulk-bar" id="pbBulkBar">
                            <span class="pb-bulk-count" id="pbBulkCount">0 selected</span>
                            <button type="button" class="pb-bulk-archive-btn" id="pbBulkArchiveBtn" onclick="pbBulkArchive()">
                                <i class="fas fa-box-archive"></i> Archive
                            </button>
                            <button type="button" class="pb-bulk-delete-btn" onclick="pbBulkDelete()">
                                <i class="fas fa-trash"></i> Delete
                            </button>
                        </div>
                        <div class="pb-sec-head">
                            <div class="jc-pills pb-sec-views" id="pbSecViews" role="group" aria-label="Show sections">
                                <button type="button" class="jc-pill" data-view="page" aria-pressed="true" onclick="pbSetSectionView('page')">
                                    On page <span class="jc-tabbar-count" id="pbSecCountPage"><?= $pb_on_page ?></span>
                                </button>
                                <button type="button" class="jc-pill" data-view="archived" aria-pressed="false" onclick="pbSetSectionView('archived')">
                                    Archived <span class="jc-tabbar-count" id="pbSecCountArchived"><?= count($pb_section_rows) - $pb_on_page ?></span>
                                </button>
                            </div>
                            <button type="button" class="pb-select-toggle-btn" id="pbSelectToggleBtn" onclick="pbToggleSelectMode()"
                                    title="Select sections" aria-label="Select sections" aria-pressed="false">
                                <i class="fas fa-check-square"></i>
                            </button>
                        </div>
                        <p class="pb-sec-hint" id="pbSecHint" hidden>Off the live site. Restore puts a section back on the page as a draft.</p>
                        <div class="pb-sections-panel" id="pbSectionOverview" data-view="page"></div>
                        <div class="pb-sec-empty" id="pbSecEmpty" hidden></div>
                    </div>

                    <!-- MEDIA panel (Canva-style Uploads tab) -->
                    <div class="pb-tab-panel" id="pbPanelMedia">
                        <div class="pb-media-tab-scroll" id="pbMediaPickerBody">
                            <?php
                            // Load all media for builder picker
                            $builder_media = [];
                            try {
                                $builder_media = Database::getInstance()->query(
                                    "SELECT media_id, media_key, label, file_path, file_name,
                                            mime_type, file_size_kb, alt_text, folder
                                     FROM cms_media WHERE is_active = 1 ORDER BY uploaded_at DESC"
                                )->resultSet();
                            } catch (Exception $e) { $builder_media = []; }

                            $ml_api_base = defined('BASE_URL')
                                ? rtrim(BASE_URL, '/') . '/project_manager/page_builder_api.php?action='
                                : 'page_builder_api.php?action=';
                            require_once __DIR__ . '/partials/media_picker.php';
                            /** @noinspection PhpUndefinedFunctionInspection */
                            renderMediaPicker([
                                'items'         => $builder_media,
                                'active_folder' => 'all',
                                'api_base'      => $ml_api_base,
                                'context'       => 'builder',
                                'selectable'    => true,
                            ]);
                            ?>
                        </div>
                    </div>

                    <!-- PAGES panel (CMS-1) -->
                    <div class="pb-tab-panel" id="pbPanelPages">
                        <div class="pb-media-tab-scroll">
                            <div id="pbPagesList" style="display:flex;flex-direction:column;gap:6px;margin-bottom:10px;"></div>
                            <div class="pb-grid-divider" style="padding-top:4px;">
                                <i class="fas fa-plus" style="margin-right:5px;color:#dc3545"></i>Add Page
                            </div>
                            <div class="pb-field" style="padding:4px 2px;">
                                <label class="pb-label" style="font-size:.72rem;">Slug</label>
                                <input type="text" class="pb-input" id="pbNewPageSlug" placeholder="e.g. classes" style="font-size:.78rem;padding:6px 9px;">
                                <label class="pb-label" style="font-size:.72rem;margin-top:6px;">Title</label>
                                <input type="text" class="pb-input" id="pbNewPageTitle" placeholder="e.g. Our Classes" style="font-size:.78rem;padding:6px 9px;">
                                <button class="pb-btn pb-btn-red" style="margin-top:8px;width:100%;justify-content:center;" onclick="pbAddPage()">
                                    <i class="fas fa-plus"></i> Add Page
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- SITE panel (CMS-3 — nav / footer, page_slug='__site__') -->
                    <div class="pb-tab-panel" id="pbPanelSite">
                        <div class="pb-media-tab-scroll">
                            <div class="pb-grid-divider" style="padding-top:0;">
                                <i class="fas fa-image" style="margin-right:5px;color:#dc3545"></i>Logo
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;padding:2px;">
                                <img id="pbNavLogoPreview" src="<?= htmlspecialchars($pb_site_nav['logo_src'] ?? '') ?>" alt=""
                                     style="width:36px;height:36px;object-fit:contain;background:var(--surface-2);border-radius:6px;<?= empty($pb_site_nav['logo_src']) ? 'display:none;' : '' ?>">
                                <button class="pb-btn pb-btn-outline" style="font-size:.76rem;padding:6px 12px;" onclick="pbPickLogo()">
                                    <i class="fas fa-image"></i> Choose Logo
                                </button>
                            </div>

                            <div class="pb-grid-divider">
                                <i class="fas fa-bars" style="margin-right:5px;color:#dc3545"></i>Nav Items
                            </div>
                            <div id="pbNavItemsList" style="display:flex;flex-direction:column;gap:8px;"></div>
                            <button class="pb-sub-add-btn" onclick="pbAddNavItem()">
                                <i class="fas fa-plus"></i> Add Nav Item
                            </button>
                            <button class="pb-btn pb-btn-red" style="margin-top:10px;width:100%;justify-content:center;" onclick="pbSaveNav()">
                                <i class="fas fa-save"></i> Save Nav
                            </button>

                            <div class="pb-grid-divider">
                                <i class="fas fa-shoe-prints" style="margin-right:5px;color:#dc3545"></i>Footer
                            </div>
                            <div class="pb-field" style="padding:4px 2px;">
                                <label class="pb-label" style="font-size:.72rem;">Brand Blurb</label>
                                <textarea class="pb-textarea" id="pbFooterBrandText" style="font-size:.78rem;min-height:50px;"></textarea>
                                <label class="pb-label" style="font-size:.72rem;margin-top:6px;">Contact Email</label>
                                <input type="email" class="pb-input" id="pbFooterContactEmail" placeholder="admin@jcfitness.com" style="font-size:.78rem;padding:6px 9px;">
                                <label class="pb-label" style="font-size:.72rem;margin-top:6px;">Copyright Line</label>
                                <textarea class="pb-textarea" id="pbFooterCopyright" placeholder="&copy; 2026 JC Fitness. All rights reserved." style="font-size:.76rem;min-height:40px;padding:6px 9px;resize:vertical;"></textarea>
                            </div>
                            <div id="pbFooterColumnsList" style="display:flex;flex-direction:column;gap:10px;margin-top:6px;"></div>
                            <button class="pb-sub-add-btn" onclick="pbAddFooterColumn()">
                                <i class="fas fa-plus"></i> Add Footer Column
                            </button>
                            <button class="pb-btn pb-btn-red" style="margin-top:10px;width:100%;justify-content:center;" onclick="pbSaveFooter()">
                                <i class="fas fa-save"></i> Save Footer
                            </button>
                        </div>
                    </div>

                </div><!-- /.pb-sidebar -->

                <!-- ── FULL IFRAME CANVAS ── -->
                <div class="pb-iframe-wrap" id="pbIframeWrap">

                    <!-- Browser-style bar -->
                    <div class="pb-canvas-bar">
                        <div class="pb-canvas-bar-right" style="margin-left:auto;">
                            <button class="pb-preview-refresh pb-btn pb-btn-outline"
                                    id="pbMobileToggle"
                                    title="Toggle mobile preview"
                                    onclick="pbToggleMobile()"
                                    style="width:auto;padding:4px 10px;font-size:.72rem;gap:5px;">
                                <i class="fas fa-mobile-alt" id="pbMobileIcon"></i>
                                <span id="pbMobileLabel">Mobile</span>
                            </button>
                            <button class="pb-preview-refresh" title="Refresh" onclick="pbRefreshPreview()">
                                <i class="fas fa-sync-alt" id="pbPreviewRefreshIcon"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Loading overlay -->
                    <div class="pb-preview-loading" id="pbPreviewLoading">
                        <i class="fas fa-spinner fa-spin"></i>
                        <span>Loading preview…</span>
                    </div>

                    <!-- Error overlay -->
                    <div class="pb-canvas-error" id="pbCanvasError">
                        <i class="fas fa-exclamation-circle"></i>
                        <p>Could not load the page preview.</p>
                        <button class="pb-btn pb-btn-outline" onclick="pbRefreshPreview()">
                            <i class="fas fa-sync-alt"></i> Retry
                        </button>
                    </div>

                    <!-- Skeleton shimmer (shown while iframe loads) -->
                    <div id="pbCanvasShimmer"></div>

                    <!-- The real homepage — sits directly in pb-iframe-wrap for desktop mode.
                         pbToggleMobile() moves it inside pb-device-frame when mobile preview
                         is activated, and moves it back out when deactivated. -->
                    <iframe id="pbCanvas"
                            src="<?= htmlspecialchars($base_url . '/index.php?pb_preview=1&pb_edit=1&slug=' . ($pb_slug ?? 'homepage')) ?>"
                            onload="pbOnIframeLoad()"
                            onerror="pbOnIframeError()"
                            referrerpolicy="same-origin">
                    </iframe>

                    <!-- Device frame for mobile preview (empty until pbToggleMobile moves iframe in) -->
                    <div class="pb-device-frame" id="pbDeviceFrame"></div>

                </div><!-- /.pb-iframe-wrap -->

            </div><!-- /.pb-wrap -->
        </div><!-- /.pb-shell -->

<!-- ══ RICH TEXT FORMAT TOOLBAR ══ -->
<div id="pbFormatBar" style="display:none;">
    <button class="pb-fmt-btn" id="pbFmtBold"   data-cmd="bold"          title="Bold (Ctrl+B)"><b>B</b></button>
    <button class="pb-fmt-btn" id="pbFmtItalic" data-cmd="italic"        title="Italic (Ctrl+I)"><i>I</i></button>
    <button class="pb-fmt-btn" id="pbFmtUnder"  data-cmd="underline"     title="Underline (Ctrl+U)"><u>U</u></button>
    <span class="pb-fmt-sep"></span>
    <button class="pb-fmt-btn" id="pbFmtLink"   data-cmd="link"          title="Insert link"><i class="fas fa-link" style="font-size:10px;"></i></button>
    <button class="pb-fmt-btn" id="pbFmtClear"  data-cmd="removeFormat"  title="Clear formatting"><i class="fas fa-times" style="font-size:10px;"></i></button>
    <!-- Inline link URL input -->
    <span id="pbFmtLinkInput" style="display:none;align-items:center;gap:4px;">
        <input id="pbFmtLinkUrl" type="url" placeholder="https://" autocomplete="off"
               style="font-size:.75rem;padding:2px 6px;border-radius:4px;border:1px solid #555;
                      background:#2a2a2a;color:#fff;width:160px;outline:none;">
        <button id="pbFmtLinkApply" style="padding:2px 8px;border-radius:4px;border:none;
                background:#dc3545;color:#fff;font-size:.72rem;cursor:pointer;">Apply</button>
        <button id="pbFmtLinkCancel" style="padding:2px 6px;border-radius:4px;border:1px solid #555;
                background:transparent;color:#aaa;font-size:.72rem;cursor:pointer;">✕</button>
    </span>
</div>

<!-- ══ SPRINT 3b.5 — INLINE "+" PICKER MODAL ══ -->
<!-- ══ JAVASCRIPT ══ -->
<script>
(function () {
'use strict';

// ── Config ────────────────────────────────────────────────────
window.PB_API      = <?= json_encode($api_url) ?>;
window.PREVIEW_URL = <?= json_encode($preview_url) ?>;
window.PB_BASE_URL = <?= json_encode(defined('BASE_URL') ? rtrim(BASE_URL,'/') : '') ?>;

// Sprint 27 — live mirror of $pb_type_counts/$pb_multi_instance/$block_meta.
// The PHP versions are computed once at page load and go stale the moment a
// block is added or deleted without a full page_builder.php reload (only the
// iframe reloads/re-renders — this parent script never does). The sidebar
// "Blocks" panel reads from these mirrors, kept in sync by pbBumpTypeCount()
// on every add/delete. (Sprint 28 — the old insert-picker popup that used to
// also read from these is gone; its replacement, the inline insert-drawer,
// lives inside the iframe and computes its own counts live from the DOM.)
window.PB_TYPE_COUNTS    = <?= json_encode($pb_type_counts) ?>;
window.PB_MULTI_INSTANCE = <?= json_encode($pb_multi_instance) ?>;
window.PB_BLOCK_META     = <?= json_encode($block_meta) ?>;

// CMS-1/CMS-3 — current page slug (for save_draft/publish/reorder calls),
// the full page list (Pages tab + nav/footer page-link dropdowns), and the
// current nav/footer block_data (Site tab initial render).
window.PB_PAGE_SLUG  = <?= json_encode($pb_slug) ?>;
window.PB_PAGES      = <?= json_encode($pb_pages) ?>;
// Sections panel rows in page order: { id, type, state: 'live' | 'draft' | 'archived' }
window.PB_SECTION_ROWS = <?= json_encode($pb_section_rows) ?>;
window.PB_SITE_NAV    = <?= json_encode($pb_site_nav) ?>;
window.PB_SITE_FOOTER = <?= json_encode($pb_site_footer) ?>;

// ════════════════════════════════════════════════════════════
//  AUTOSAVE STATE
// ════════════════════════════════════════════════════════════
// Keyed by section_id — a single shared timer/slot would let a fast edit in
// section B clear section A's pending debounce (clearTimeout) and overwrite
// its _pendingChange before A's 600ms elapsed, silently dropping A's save.
var _saveTimers     = {};
var _pendingChanges = {};  // held in memory for retry on failure
var _retryBanner    = null;
var _reloadLock     = false;   // true while iframe is reloading — discard stale pb_change messages
var _reloadLockTimer = null;

function pbSetReloadLock() {
    _reloadLock = true;
    clearTimeout(_reloadLockTimer);
    // Safety fallback: unlock after 2s even if pb_iframe_ready never fires
    _reloadLockTimer = setTimeout(function() { _reloadLock = false; }, 2000);
}
function pbClearReloadLock() {
    _reloadLock = false;
    clearTimeout(_reloadLockTimer);
}

function pbShowStatus(state, msg) {
    var el = document.getElementById('pbSaveStatus');
    if (!el) return;
    el.className = state;
    el.style.display = 'flex';
    if (state === 'saving') {
        el.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving\u2026';
    } else if (state === 'saved') {
        el.innerHTML = '<i class="fas fa-check-circle"></i> Saved \u2713';
        setTimeout(function() { el.style.display = 'none'; }, 2500);
    } else if (state === 'error') {
        el.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + (msg || 'Save failed');
    }
}

function pbShowRetryBanner(changeData) {
    pbDismissRetryBanner();
    _retryBanner = document.createElement('div');
    _retryBanner.className = 'pb-retry-banner';
    _retryBanner.innerHTML =
        '<i class="fas fa-exclamation-circle"></i>' +
        '<span>Changes not saved.</span>' +
        '<button onclick="pbRetrySave()"><i class="fas fa-redo me-1"></i>Retry</button>' +
        '<button onclick="pbDismissRetryBanner()" style="background:transparent;border:none;padding:4px 6px;font-size:.9rem;">&#x2715;</button>';
    document.body.appendChild(_retryBanner);
}

function pbDismissRetryBanner() {
    if (_retryBanner) { _retryBanner.remove(); _retryBanner = null; }
}

window.pbRetrySave = function() {
    var ids = Object.keys(_pendingChanges);
    if (!ids.length) return;
    pbDismissRetryBanner();
    ids.forEach(function(id) { pbDoSave(_pendingChanges[id]); });
};

function pbDoSave(changeData) {
    pbShowStatus('saving');
    fetch(PB_API + 'save_draft', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            section_id:    changeData.section_id,
            block_type:    changeData.block_type,
            block_data:    changeData.block_data,
            display_order: changeData.display_order || 999,
            is_active:     changeData.is_active !== undefined ? changeData.is_active : 1,
            page_slug:     changeData.page_slug || 'homepage'
        })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res.success) {
            delete _pendingChanges[changeData.section_id];
            if (!Object.keys(_pendingChanges).length) pbDismissRetryBanner();
            pbShowStatus('saved');
            pbSetDirty();
        } else {
            pbShowStatus('error', res.message || 'Save failed');
            pbShowRetryBanner(changeData);
        }
    })
    .catch(function() {
        pbShowStatus('error', 'Network error');
        pbShowRetryBanner(changeData);
    });
}

// ════════════════════════════════════════════════════════════
//  postMessage LISTENER — receives messages from iframe (pb_edit.js)
// ════════════════════════════════════════════════════════════
// F3a — POST a new freeform element, then refresh the canvas.
function pbFfAddElement(sid, payload) {
    payload = payload || {};
    payload.section_id = sid;
    fetch(PB_API + 'ff_add_element', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res.success) {
            pbSetDirty();
            // F6.1 — reload-free: hand the new element to the iframe to inject
            var canvas = document.getElementById('pbCanvas');
            if (canvas && canvas.contentWindow && res.element) {
                canvas.contentWindow.postMessage({ type: 'pb_ff_added', element: res.element }, '*');
            }
        } else {
            if (typeof Toast !== 'undefined')
                Toast.fire({ icon: 'error', title: res.message || 'Add failed.' });
        }
    })
    .catch(function() {
        if (typeof Toast !== 'undefined')
            Toast.fire({ icon: 'error', title: 'Network error adding element.' });
    });
}

window.addEventListener('message', function(e) {
    // Security: only accept messages from our own origin
    if (PB_BASE_URL && e.origin !== PB_BASE_URL &&
        !PB_BASE_URL.startsWith(e.origin) && !e.origin.startsWith(PB_BASE_URL.split('/').slice(0,3).join('/'))) {
        return;
    }
    var data = e.data;
    if (!data || !data.type) return;

    switch (data.type) {

        case 'pb_change':
            // Drop stale messages from the dying old iframe during reload
            if (_reloadLock) break;
            // Inline edit change — debounce 600ms then save, keyed per-section
            // so an edit in one section can't clear/overwrite another
            // section's still-pending debounce+save.
            var chSid = data.section_id;
            _pendingChanges[chSid] = data;
            clearTimeout(_saveTimers[chSid]);
            pbShowStatus('saving');
            _saveTimers[chSid] = setTimeout(function() { pbDoSave(data); }, 600);
            pbSetDirty();
            break;

        case 'pb_iframe_ready':
            // New iframe has fully initialized — safe to accept pb_change again
            pbClearReloadLock();
            break;

        case 'pb_height':
            // Resize iframe to match content height
            var iframe = document.getElementById('pbCanvas');
            if (iframe && data.height) {
                iframe.style.height = Math.max(400, data.height) + 'px';
            }
            break;

        case 'pb_archive':
            // Canvas toolbar "Archive" — same path as the Sections panel
            pbArchiveSections([parseInt(data.section_id, 10)]);
            break;

        case 'pb_image_click':
            pbOpenImagePicker(data);
            break;

        case 'pb_map_click':
            pbOpenMapPopover(data);
            break;

        case 'pb_delete':
            // Delete a section — call delete API then remove it from the
            // live iframe DOM directly (Sprint 27 — no more full reload)
            (function(sid) {
                var delItem = overviewList
                    ? overviewList.querySelector('.pb-overview-item[data-id="' + sid + '"]')
                    : null;
                var delBlockType = delItem ? delItem.dataset.blockType : null;
                fetch(PB_API + 'delete_section', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ section_id: sid })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        pbRemoveSectionReloadFree(sid);
                        if (delBlockType) pbBumpTypeCount(delBlockType, -1);
                        // Remove from sidebar overview
                        var item = overviewList
                            ? overviewList.querySelector('.pb-overview-item[data-id="' + sid + '"]')
                            : null;
                        if (item) item.remove();
                        pbRefreshSectionViews();
                        // A delete leaves the live site at once — re-read the real
                        // draft state rather than assuming "unpublished changes".
                        pbSyncSectionStates();
                        if (typeof Toast !== 'undefined')
                            Toast.fire({ icon: 'success', title: 'Section deleted.' });
                    } else {
                        if (typeof Toast !== 'undefined')
                            Toast.fire({ icon: 'error', title: res.message || 'Delete failed.' });
                    }
                });
            })(data.section_id);
            break;

        // Sprint 27 — the freeform undo stack hit a snapshot referencing a
        // section that's been deleted since. Restore the DB row (soft-delete,
        // so this is just flipping flags back) then splice the section back
        // into the iframe DOM the same reload-free way a fresh add works.
        case 'pb_section_restore_request':
            (function(sid) {
                fetch(PB_API + 'restore_section', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ section_id: sid })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (!res.success) {
                        if (typeof Toast !== 'undefined')
                            Toast.fire({ icon: 'error', title: res.message || 'Could not restore section.' });
                        return;
                    }
                    pbSetDirty();
                    pbBumpTypeCount(res.block_type, 1);
                    // restorePageSection() republishes the un-deleted section
                    pbAddOverviewItem(sid, res.block_type, 'live');
                    // pbInjectSectionReloadFree posts 'pb_section_injected' once
                    // the node is back in the DOM — that's what lets pb_edit.js
                    // retry the pending element reconciliation for this section.
                    pbInjectSectionReloadFree(sid, res.block_type);
                })
                .catch(function() {
                    if (typeof Toast !== 'undefined')
                        Toast.fire({ icon: 'error', title: 'Network error restoring section.' });
                });
            })(data.section_id);
            break;

        // ══ F3a — FREEFORM: add a text/image element to a block ══
        case 'pb_ff_add':
            (function(d) {
                var sid   = d.section_id;
                var etype = (d.element_type === 'image') ? 'image' : 'text';
                var payload = { element_type: etype };
                ['pos_x','pos_y','width','height','content','text_style'].forEach(function(k) {
                    if (d[k] !== undefined && d[k] !== null) payload[k] = d[k];
                });
                if (d.element_type === 'image') {
                    if (d.image_src) {
                        // Image already chosen (e.g. dragged from the Media library)
                        payload.image_src = d.image_src; payload.image_alt = d.image_alt || '';
                        pbFfAddElement(sid, payload);
                    } else {
                        pbOpenMediaPicker({
                            callback: function(src, alt) {
                                payload.image_src = src; payload.image_alt = alt || '';
                                pbFfAddElement(sid, payload);
                            }
                        });
                    }
                } else {
                    pbFfAddElement(sid, payload);
                }
            })(data);
            break;

        case 'pb_ff_replace_image':
            (function(eid) {
                pbOpenMediaPicker({
                    callback: function(src, alt) {
                        var canvas = document.getElementById('pbCanvas');
                        if (canvas && canvas.contentWindow) {
                            canvas.contentWindow.postMessage({ type: 'pb_img_replaced', element_id: eid, src: src, alt: alt || '' }, '*');
                        }
                    }
                });
            })(data.element_id);
            break;

        case 'pb_ff_image':
            (function(eid, isrc, ialt) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, image_src: isrc, image_alt: ialt })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) { pbSetDirty(); }
                    else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Image update failed.' });
                    }
                })
                .catch(function() {});
            })(data.element_id, data.image_src, data.image_alt);
            break;

        case 'pb_no_freeform':
            if (typeof Toast !== 'undefined')
                Toast.fire({ icon: 'info', title: 'Add a section first, then place text, images or shapes on it.' });
            break;

        case 'pb_drop_outside':
            if (typeof Toast !== 'undefined')
                Toast.fire({ icon: 'info', title: 'Drop it onto a section to place it there.' });
            break;

        // ══ F3b — FREEFORM: persist an element's new position after drag ══
        case 'pb_ff_move':
            (function(eid, x, y) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, pos_x: x, pos_y: y })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        pbSetDirty(); // element already moved visually — no reload
                    } else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Move failed.' });
                    }
                })
                .catch(function() {
                    if (typeof Toast !== 'undefined')
                        Toast.fire({ icon: 'error', title: 'Network error saving position.' });
                });
            })(data.element_id, data.pos_x, data.pos_y);
            break;

        // ══ F6b — FREEFORM: save a text element's style ══
        case 'pb_ff_style':
            (function(eid, ts) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, text_style: ts })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) pbSetDirty();
                    else if (typeof Toast !== 'undefined')
                        Toast.fire({ icon: 'error', title: res.message || 'Style update failed.' });
                })
                .catch(function() {});
            })(data.element_id, data.text_style);
            break;

        // ══ F8.1 — brief undo/redo feedback from the canvas ══
        case 'pb_ff_hint':
            if (typeof Toast !== 'undefined')
                Toast.fire({ icon: 'info', title: data.text || '', timer: 800, showConfirmButton: false });
            break;

        // ══ F8 — FREEFORM: revert a whole block to a snapshot (undo) ══
        case 'pb_ff_snapshot':
            (function(sid, els) {
                fetch(PB_API + 'ff_apply_snapshot', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ section_id: sid, elements: els })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        pbSetDirty(); // DOM already reverted in the iframe — no reload
                    } else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Undo failed.' });
                    }
                })
                .catch(function() {
                    if (typeof Toast !== 'undefined')
                        Toast.fire({ icon: 'error', title: 'Network error during undo.' });
                });
            })(data.section_id, data.elements);
            break;

        // ══ F3c — FREEFORM: delete an element ══
        case 'pb_ff_delete':
            (function(eid) {
                fetch(PB_API + 'ff_delete_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        pbSetDirty(); // F6.1 — iframe already removed the node; no reload
                    } else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Delete failed.' });
                    }
                })
                .catch(function() {
                    if (typeof Toast !== 'undefined')
                        Toast.fire({ icon: 'error', title: 'Network error deleting element.' });
                });
            })(data.element_id);
            break;

        // ══ F4 — FREEFORM: resize an element ══
        case 'pb_ff_resize':
            (function(eid, w, h) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, width: w, height: h })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) { pbSetDirty(); } // already resized visually
                    else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Resize failed.' });
                    }
                })
                .catch(function() {});
            })(data.element_id, data.width, data.height);
            break;

        // ══ F4 — FREEFORM: change element stacking (z-index) ══
        case 'pb_ff_z':
            (function(eid, z) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, z_index: z })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) { pbSetDirty(); } // already restacked visually
                    else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Restack failed.' });
                    }
                })
                .catch(function() {});
            })(data.element_id, data.z_index);
            break;

        // ══ F5 — FREEFORM: reorder element in the mobile stack ══
        case 'pb_ff_mobile':
            (function(eid, mo) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, mobile_order: mo })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) { pbSetDirty(); } // already reordered visually
                    else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Reorder failed.' });
                    }
                })
                .catch(function() {});
            })(data.element_id, data.mobile_order);
            break;

        // ══ F6 — FREEFORM: update a text element's content ══
        case 'pb_ff_text':
            (function(eid, content) {
                fetch(PB_API + 'ff_update_element', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ element_id: eid, content: content })
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res.success) {
                        pbSetDirty(); // already edited visually
                    }
                    else if (typeof Toast !== 'undefined') {
                        Toast.fire({ icon: 'error', title: res.message || 'Text update failed.' });
                    }
                })
                .catch(function() {});
            })(data.element_id, data.content);
            break;

        // Sprint 28 — the inline insert-drawer (createGap() in pb_edit.js)
        // replaced the old floating insert-picker modal (pb_insert_request /
        // pbOpenInsertPicker), which is why this looks so much simpler than
        // it used to: the iframe already picked the block type itself, so
        // there's nothing left to do here but hand off to the exact same
        // add pipeline the sidebar drag-drop already uses.
        case 'pb_insert_block_at':
            pbCreateBlockAt(data.block_type, data.insert_before_section_id);
            break;
    }
});

var Toast = Swal.mixin({
    toast: true, position: 'top-end',
    showConfirmButton: false, timer: 3500, timerProgressBar: true
});

// ════════════════════════════════════════════════════════════
//  IMAGE PICKER (Sprint 2c)
// ════════════════════════════════════════════════════════════
var _pickerContext = null; // { section_id, block_type, field, folder, gallery_index }

window.pbOpenImagePicker = function(data) {
    _pickerContext = {
        section_id:    data.section_id,
        block_type:    data.block_type,
        field:         data.field,
        folder:        data.folder || 'general',
        gallery_index: data.gallery_index !== undefined ? data.gallery_index : null
    };

    // Open media overlay and switch to correct folder tab
    pbOpenMediaPicker({
        folder: _pickerContext.folder,
        callback: function(src, alt) {
            pbHandleImageSelected(src, alt);
        }
    });
};

function pbHandleImageSelected(src, alt) {
    if (!_pickerContext) return;
    // Show crop UI before confirming
    pbOpenCropUI(src, alt, function(finalSrc, finalAlt) {
        // Send to iframe
        var canvas = document.getElementById('pbCanvas');
        if (canvas && canvas.contentWindow) {
            canvas.contentWindow.postMessage({
                type:          'pb_image_selected',
                section_id:    _pickerContext.section_id,
                block_type:    _pickerContext.block_type,
                field:         _pickerContext.field,
                src:           finalSrc,
                alt:           finalAlt || alt,
                gallery_index: _pickerContext.gallery_index
            }, '*');
        }
        _pickerContext = null;
    });
}

// ════════════════════════════════════════════════════════════
//  CROP UI
// ════════════════════════════════════════════════════════════
function pbOpenCropUI(src, alt, callback) {
    // Remove any existing crop modal
    var existing = document.getElementById('pbCropModal');
    if (existing) existing.remove();

    var modal = document.createElement('div');
    modal.id = 'pbCropModal';
    modal.innerHTML =
        '<div class="pb-crop-backdrop"></div>' +
        '<div class="pb-crop-box">' +
            '<div class="pb-crop-head">' +
                '<span><i class="fas fa-crop-alt me-2"></i>Crop / Confirm Image</span>' +
                '<button class="pb-crop-close" onclick="pbCloseCropUI()"><i class="fas fa-times"></i></button>' +
            '</div>' +
            '<div class="pb-crop-body">' +
                '<div class="pb-crop-ratios">' +
                    '<button class="pb-ratio-btn active" data-ratio="free"   onclick="pbSetRatio(this,\'free\')">Free</button>' +
                    '<button class="pb-ratio-btn"        data-ratio="16:9"   onclick="pbSetRatio(this,\'16:9\')">16:9</button>' +
                    '<button class="pb-ratio-btn"        data-ratio="4:3"    onclick="pbSetRatio(this,\'4:3\')">4:3</button>' +
                    '<button class="pb-ratio-btn"        data-ratio="1:1"    onclick="pbSetRatio(this,\'1:1\')">1:1</button>' +
                '</div>' +
                '<div class="pb-crop-canvas-wrap" id="pbCropWrap">' +
                    '<img id="pbCropImg" src="' + src + '" alt="' + (alt||'') + '" draggable="false">' +
                    '<div class="pb-crop-region" id="pbCropRegion">' +
                        '<div class="pb-crop-handle nw"></div><div class="pb-crop-handle ne"></div>' +
                        '<div class="pb-crop-handle sw"></div><div class="pb-crop-handle se"></div>' +
                    '</div>' +
                '</div>' +
                '<div class="pb-crop-alt-row">' +
                    '<label>Alt text</label>' +
                    '<input type="text" id="pbCropAlt" value="' + (alt||'') + '" placeholder="Describe the image…">' +
                '</div>' +
            '</div>' +
            '<div class="pb-crop-foot">' +
                '<button class="pb-btn pb-btn-outline" onclick="pbSkipCrop()">Skip crop — use original</button>' +
                '<button class="pb-btn pb-btn-red"     onclick="pbConfirmCrop()"><i class="fas fa-check me-1"></i>Confirm</button>' +
            '</div>' +
        '</div>';
    document.body.appendChild(modal);

    // Store callback for confirm/skip
    modal._callback = callback;
    modal._src = src;

    // Init crop region after image loads
    var img = document.getElementById('pbCropImg');
    img.onload = function() { pbInitCropRegion(); };
    if (img.complete) pbInitCropRegion();

    // Close backdrop click
    modal.querySelector('.pb-crop-backdrop').addEventListener('click', pbCloseCropUI);
}

window.pbCloseCropUI = function() {
    var m = document.getElementById('pbCropModal');
    if (m) m.remove();
    _pickerContext = null;
};

window.pbSkipCrop = function() {
    var m = document.getElementById('pbCropModal');
    if (!m) return;
    var alt = document.getElementById('pbCropAlt').value;
    var cb  = m._callback;
    var src = m._src;
    m.remove();
    if (cb) cb(src, alt);
};

window.pbConfirmCrop = function() {
    var m = document.getElementById('pbCropModal');
    if (!m) return;
    var cb  = m._callback;
    var alt = document.getElementById('pbCropAlt').value;
    // For now: use original src (server-side cropping is a future enhancement)
    // The crop region visually shows selection but we pass original src
    var src = m._src;
    m.remove();
    if (cb) cb(src, alt);
};

window.pbSetRatio = function(btn, ratio) {
    document.querySelectorAll('.pb-ratio-btn').forEach(function(b) { b.classList.remove('active'); });
    btn.classList.add('active');
    // Adjust crop region proportions
    var region = document.getElementById('pbCropRegion');
    var wrap   = document.getElementById('pbCropWrap');
    if (!region || !wrap) return;
    var w = wrap.offsetWidth, h = wrap.offsetHeight;
    if (ratio === 'free') {
        region.style.width = '80%'; region.style.height = '80%';
        region.style.left  = '10%'; region.style.top    = '10%';
    } else {
        var parts = ratio.split(':');
        var rw = parseFloat(parts[0]), rh = parseFloat(parts[1]);
        var newW = w * 0.8;
        var newH = newW * rh / rw;
        if (newH > h * 0.9) { newH = h * 0.9; newW = newH * rw / rh; }
        region.style.width  = newW + 'px'; region.style.height = newH + 'px';
        region.style.left   = ((w - newW) / 2) + 'px';
        region.style.top    = ((h - newH) / 2) + 'px';
    }
};

function pbInitCropRegion() {
    var region = document.getElementById('pbCropRegion');
    var wrap   = document.getElementById('pbCropWrap');
    if (!region || !wrap) return;
    region.style.width = '80%'; region.style.height = '80%';
    region.style.left  = '10%'; region.style.top    = '10%';
    pbMakeCropDraggable(region, wrap);
}

function pbMakeCropDraggable(region, wrap) {
    var startX, startY, startL, startT, isDragging = false;
    region.addEventListener('mousedown', function(e) {
        if (e.target.classList.contains('pb-crop-handle')) return;
        isDragging = true;
        startX = e.clientX; startY = e.clientY;
        startL = region.offsetLeft; startT = region.offsetTop;
        e.preventDefault();
    });
    document.addEventListener('mousemove', function(e) {
        if (!isDragging) return;
        var dx = e.clientX - startX, dy = e.clientY - startY;
        var maxL = wrap.offsetWidth  - region.offsetWidth;
        var maxT = wrap.offsetHeight - region.offsetHeight;
        region.style.left = Math.max(0, Math.min(maxL, startL + dx)) + 'px';
        region.style.top  = Math.max(0, Math.min(maxT, startT + dy)) + 'px';
    });
    document.addEventListener('mouseup', function() { isDragging = false; });
}

// ════════════════════════════════════════════════════════════
//  MAP URL POPOVER (Sprint 2c)
// ════════════════════════════════════════════════════════════
var _mapContext = null;

window.pbOpenMapPopover = function(data) {
    _mapContext = data;
    var existing = document.getElementById('pbMapPopover');
    if (existing) existing.remove();

    var pop = document.createElement('div');
    pop.id = 'pbMapPopover';
    pop.innerHTML =
        '<div class="pb-map-pop-head">' +
            '<i class="fas fa-map-marker-alt me-2" style="color:var(--red)"></i>' +
            '<span>Edit Map Embed URL</span>' +
            '<button onclick="pbCloseMapPopover()" style="margin-left:auto;background:none;border:none;cursor:pointer;color:var(--text-muted);font-size:.9rem;"><i class="fas fa-times"></i></button>' +
        '</div>' +
        '<div class="pb-map-pop-body">' +
            '<p class="pb-map-pop-hint">Paste a Google Maps <strong>embed</strong> URL.<br>' +
                '<small>On Google Maps → Share → Embed a map → copy the <code>src="..."</code> URL</small>' +
            '</p>' +
            '<input type="url" id="pbMapUrlInput" class="pb-map-pop-input" ' +
                'placeholder="https://www.google.com/maps/embed?pb=...">' +
            '<div id="pbMapPreview" class="pb-map-pop-preview" style="display:none;">' +
                '<iframe id="pbMapPreviewFrame" src="" width="100%" height="160" style="border:0;border-radius:6px;" loading="lazy"></iframe>' +
            '</div>' +
        '</div>' +
        '<div class="pb-map-pop-foot">' +
            '<button class="pb-btn pb-btn-outline" onclick="pbPreviewMap()"><i class="fas fa-eye me-1"></i>Preview</button>' +
            '<button class="pb-btn pb-btn-red"     onclick="pbConfirmMap()"><i class="fas fa-check me-1"></i>Save Map</button>' +
        '</div>';

    // Position near the canvas — fixed center bottom
    pop.style.cssText = 'position:fixed;bottom:80px;left:50%;transform:translateX(-50%);z-index:9999;';
    document.body.appendChild(pop);
};

window.pbCloseMapPopover = function() {
    var p = document.getElementById('pbMapPopover');
    if (p) p.remove();
    _mapContext = null;
};

window.pbPreviewMap = function() {
    var url = (document.getElementById('pbMapUrlInput').value || '').trim();
    if (!url) return;
    var preview = document.getElementById('pbMapPreview');
    var frame   = document.getElementById('pbMapPreviewFrame');
    if (frame) frame.src = url;
    if (preview) preview.style.display = 'block';
};

window.pbConfirmMap = function() {
    var url = (document.getElementById('pbMapUrlInput').value || '').trim();
    if (!url) { alert('Please enter a map embed URL.'); return; }
    if (!url.includes('google.com/maps')) {
        if (!confirm('This doesn\'t look like a Google Maps URL. Use it anyway?')) return;
    }
    var canvas = document.getElementById('pbCanvas');
    if (canvas && canvas.contentWindow && _mapContext) {
        canvas.contentWindow.postMessage({
            type:       'pb_map_selected',
            section_id: _mapContext.section_id,
            block_type: _mapContext.block_type || 'location',
            field:      'map_embed',
            url:        url
        }, '*');
    }
    pbCloseMapPopover();
};

var _currentSectionId = 0;
var _currentBlockType = '';
var _currentIsActive  = 1;
var _currentDispOrder = 999;
var _hasDraft  = <?= $has_draft ? 'true' : 'false' ?>;

var _mediaItems = <?= json_encode(array_map(function($m) {
    return ['id' => $m['media_id'], 'key' => $m['media_key'],
            'label' => $m['label'],
            'src' => UPLOAD_URL . ltrim(str_replace('assets/uploads/', '', $m['file_path']), '/'),
            'alt' => $m['alt_text']];
}, $media_items), JSON_HEX_TAG | JSON_HEX_AMP) ?>;

var canvas = document.getElementById('pbCanvas');

// ════════════════════════════════════════════════════════════
//  MEDIA PICKER
// ════════════════════════════════════════════════════════════
var _pbMediaCallback = null; // set when image picker is opened for a specific field
var _pbPrevTabBtn   = null;  // tab button active before the picker took over
var _pbPrevTab      = null;  // tab name ('blocks'|'sections'|'media') to return to

window.pbOpenMediaPicker = function(opts) {
    // opts = { folder, callback: fn(src, alt) }
    _pbMediaCallback = opts && opts.callback ? opts.callback : null;

    // ── Media-as-sidebar-tab ──
    // Remember which tab was active so a pick can return the user to it.
    var activeBtn = document.querySelector('.pb-tab-btn.active');
    if (activeBtn) {
        _pbPrevTabBtn = activeBtn;
        _pbPrevTab    = activeBtn.id === 'pbTabBlocks'   ? 'blocks'
                      : activeBtn.id === 'pbTabSections' ? 'sections'
                      : activeBtn.id === 'pbTabPages'    ? 'pages'
                      : activeBtn.id === 'pbTabSite'     ? 'site'
                      : 'media';
    } else {
        _pbPrevTabBtn = null;
        _pbPrevTab    = null;
    }

    // If the sidebar is collapsed, expand it so the Media tab is visible.
    // Reuse the existing toggle handler so _sidebarCollapsed, the class, the
    // icon, and the canvas offset all stay in sync (don't duplicate that logic).
    if (_sidebarCollapsed) {
        var toggle = document.getElementById('pbSidebarToggle');
        if (toggle) toggle.click();
    }

    // Switch the sidebar to the Media tab.
    var mediaBtn = document.getElementById('pbTabMedia');
    if (mediaBtn) pbTabSwitch(mediaBtn, 'media');

    // Switch to the right folder tab
    if (opts && opts.folder && opts.folder !== 'all') {
        mlSwitchFolder('mp_builder', opts.folder);
    }

    // Override onMediaPicked for this session
    window.onMediaPicked = function(item) {
        if (_pbMediaCallback) _pbMediaCallback(item.src, item.alt || '');
        pbCloseMediaPicker();
    };

    // ══ wire drag-from-thumbnail-to-canvas (unchanged) ══
    pbWireMediaGridDrag();
};

window.pbCloseMediaPicker = function() {
    window.onMediaPicked = null;
    _pbMediaCallback = null;

    // ── Media-as-sidebar-tab ──
    // Return to whichever tab was active before the picker took over. If the
    // user manually browsed to Media (no prior tab captured), stay put.
    if (_pbPrevTabBtn && _pbPrevTab) {
        pbTabSwitch(_pbPrevTabBtn, _pbPrevTab);
    }
    _pbPrevTabBtn = null;
    _pbPrevTab    = null;
};

// ════════════════════════════════════════════════════════════
//  SPRINT 3b.2 — DRAG IMAGE FROM UPLOADS PANEL ONTO CANVAS
// ════════════════════════════════════════════════════════════
var _pbDragImage = null; // { src, alt } while a .ml-card thumbnail is being dragged

function pbWireMediaGridDrag() {
    var grid = document.getElementById('mp_builder_grid');
    if (!grid) return;

    // Existing card onclick (mlPick) and draggable must coexist — this only
    // adds dragstart/dragend, never touches onclick.
    // .ml-card may not have draggable="true" yet (it's rendered by the
    // un-modified media_picker.php partial). Enforce it here on first wire,
    // and keep enforcing it for cards added later by mlAddCardToGrid via
    // the MutationObserver below — avoids needing to edit that partial.
    grid.querySelectorAll('.ml-card.ml-selectable').forEach(function(card) {
        card.setAttribute('draggable', 'true');
    });

    if (grid._pbDragWired) return;
    grid._pbDragWired = true;

    grid.addEventListener('dragstart', function(e) {
        var card = e.target.closest('.ml-card.ml-selectable');
        if (!card) { e.preventDefault(); return; }
        var src = card.dataset.src;
        var alt = card.dataset.alt || '';
        if (!src) { e.preventDefault(); return; }

        _pbDragImage = { src: src, alt: alt };
        e.dataTransfer.effectAllowed = 'copy';
        try { e.dataTransfer.setData('text/plain', src); } catch(_) {}
        card.style.opacity = '0.5';

        var canvas = document.getElementById('pbCanvas');
        if (canvas && canvas.contentWindow) {
            canvas.contentWindow.postMessage({ type: 'pb_img_drag_start', src: src, alt: alt }, '*');
        }
    });

    grid.addEventListener('dragend', function(e) {
        var card = e.target.closest('.ml-card.ml-selectable');
        if (card) card.style.opacity = '';
        _pbDragImage = null;

        var canvas = document.getElementById('pbCanvas');
        if (canvas && canvas.contentWindow) {
            canvas.contentWindow.postMessage({ type: 'pb_img_drag_end' }, '*');
        }
    });

    // Keep newly-added thumbnails (mlAddCardToGrid, on upload) draggable too —
    // mlAddCardToGrid lives in partials/media_picker.php (not modified by
    // this sprint), so observe the grid instead of touching that function.
    if (!grid._pbDragObserver) {
        grid._pbDragObserver = new MutationObserver(function(mutations) {
            mutations.forEach(function(m) {
                m.addedNodes && m.addedNodes.forEach(function(node) {
                    if (node.nodeType !== 1) return;
                    if (node.matches && node.matches('.ml-card.ml-selectable')) {
                        node.setAttribute('draggable', 'true');
                    }
                    if (node.querySelectorAll) {
                        node.querySelectorAll('.ml-card.ml-selectable').forEach(function(c) {
                            c.setAttribute('draggable', 'true');
                        });
                    }
                });
            });
        });
        grid._pbDragObserver.observe(grid, { childList: true, subtree: true });
    }
}

// ── dragover / drop on the canvas wrap while an image thumbnail is being dragged ──
(function() {
    var iframeWrap2 = document.getElementById('pbIframeWrap');
    var canvas2      = document.getElementById('pbCanvas');
    if (!iframeWrap2 || !canvas2) return;

    iframeWrap2.addEventListener('dragover', function(e) {
        if (!_pbDragImage) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'copy';

        var iframeRect = canvas2.getBoundingClientRect();
        var viewportY  = e.clientY - iframeRect.top;
        var viewportX  = e.clientX - iframeRect.left; // Sprint 23 — needed for frame detection

        try {
            canvas2.contentWindow.postMessage({ type: 'pb_img_dragover_y', y: viewportY, x: viewportX }, '*');
        } catch(_) {}
    });

    iframeWrap2.addEventListener('drop', function(e) {
        if (!_pbDragImage) return;
        e.preventDefault();
        var img = _pbDragImage;
        _pbDragImage = null;
        var iframeRect2 = canvas2.getBoundingClientRect();
        var dropX = e.clientX - iframeRect2.left;
        var dropY = e.clientY - iframeRect2.top;
        try {
            canvas2.contentWindow.postMessage({ type: 'pb_img_drop', src: img.src, alt: img.alt, x: dropX, y: dropY }, '*');
        } catch(_) {}
    });
})();

// Wire mlAddCardToGrid to use builder api base
(function() {
    var _orig = window.mlAddCardToGrid;
    window.mlAddCardToGrid = function(uid, res) {
        if (uid === 'mp_builder') {
            res._apiBase = '<?= defined("BASE_URL") ? rtrim(BASE_URL,"/")."/project_manager/page_builder_api.php?action=" : "page_builder_api.php?action=" ?>';
        }
        _orig(uid, res);
    };
})();
var _sidebarCollapsed = false;
var pbSidebarEl     = document.getElementById('pbSidebar');
var pbIframeWrapEl  = document.getElementById('pbIframeWrap');
var pbToggleIconEl  = document.getElementById('pbSidebarToggleIcon');

// Shared by both the edge tab (chevron) and the topbar hamburger button —
// same collapse/expand, two places to trigger it from.
function pbToggleSidebarPanel() {
    _sidebarCollapsed = !_sidebarCollapsed;
    pbSidebarEl.classList.toggle('collapsed', _sidebarCollapsed);
    pbIframeWrapEl.style.left = _sidebarCollapsed ? '0' : '216px';
    pbToggleIconEl.className  = _sidebarCollapsed ? 'fas fa-chevron-right' : 'fas fa-chevron-left';
}
document.getElementById('pbSidebarToggle').addEventListener('click', pbToggleSidebarPanel);
var pbHamburgerBtn = document.getElementById('pbHamburgerBtn');
if (pbHamburgerBtn) pbHamburgerBtn.addEventListener('click', pbToggleSidebarPanel);

// ════════════════════════════════════════════════════════════
//  DRAFT / PUBLISHED VIEW TOGGLE
// ════════════════════════════════════════════════════════════
var _currentView = 'draft';
window.pbSetView = function(view) {
    _currentView = view;
    var draftBtn     = document.getElementById('pbViewDraft');
    var publishedBtn = document.getElementById('pbViewPublished');
    var canvas       = document.getElementById('pbCanvas');
    var loading      = document.getElementById('pbPreviewLoading');

    if (draftBtn)     draftBtn.classList.toggle('active',     view === 'draft');
    if (publishedBtn) publishedBtn.classList.toggle('active', view === 'published');
    if (!canvas) return;

    var base = <?= json_encode(defined('BASE_URL') ? rtrim(BASE_URL,'/') : '') ?>;
    var slug = <?= json_encode($pb_slug ?? 'homepage') ?>;
    if (loading) loading.classList.remove('hidden');

    if (view === 'draft') {
        canvas.src = base + '/index.php?pb_preview=1&pb_edit=1&slug=' + slug + '&_t=' + Date.now();
    } else {
        // Read-only live render (index.php pb_view=published): links and forms stay
        // inert and the public site's "still logged in \u2014 log out?" prompt never runs,
        // so viewing published content can't end or switch the PM's session.
        canvas.src = base + '/index.php?pb_view=published&slug=' + slug + '&_t=' + Date.now();
    }
    canvas.onload = pbOnIframeLoad;
};

// ════════════════════════════════════════════════════════════
//  MOBILE PREVIEW TOGGLE
// ════════════════════════════════════════════════════════════
var _mobilePreview = false;
window.pbToggleMobile = function() {
    _mobilePreview = !_mobilePreview;
    var wrap   = pbIframeWrapEl;
    var frame  = document.getElementById('pbDeviceFrame');
    var canvas = document.getElementById('pbCanvas');
    var icon   = document.getElementById('pbMobileIcon');
    var label  = document.getElementById('pbMobileLabel');

    wrap.classList.toggle('mobile-preview', _mobilePreview);

    if (_mobilePreview) {
        // 📱 Mobile: wrap canvas in device frame, 375px centred
        icon.className    = 'fas fa-desktop';
        label.textContent = 'Desktop';
        if (frame && canvas && canvas.parentNode !== frame) {
            frame.appendChild(canvas);
        }
        if (frame) {
            frame.style.display = 'block';
        }
    } else {
        // 🖥 Desktop: move canvas back out, full width
        icon.className    = 'fas fa-mobile-alt';
        label.textContent = 'Mobile';
        if (frame && canvas && canvas.parentNode === frame) {
            // insert canvas after frame
            frame.parentNode.insertBefore(canvas, frame.nextSibling);
        }
        if (frame) frame.style.display = 'none';
        canvas.style.width = '';
    }
};

// ════════════════════════════════════════════════════════════
//  DRAFT STATE UI
// ════════════════════════════════════════════════════════════
// Topbar badge + Publish button for the page's draft state. pbSetDirty() /
// pbSetClean() are called after every change, so they also queue a re-read of
// each section's Live / Draft / Archived status for the Sections panel.
function pbPaintDraftState(hasDraft) {
    _hasDraft = !!hasDraft;
    var btn = document.getElementById('pbPublishBtn');
    if (btn) {
        btn.className = 'pb-btn ' + (_hasDraft ? 'pb-btn-publish-dirty' : 'pb-btn-publish-clean');
        btn.innerHTML = _hasDraft
            ? '<i class="fas fa-exclamation-circle"></i> Publish Changes'
            : '<i class="fas fa-check-circle"></i> Published';
    }
    var badge = document.getElementById('pbStatusBadge');
    if (badge) badge.innerHTML = _hasDraft
        ? '<span class="pb-draft-badge"><i class="fas fa-circle" style="font-size:.45rem;"></i> Unpublished changes</span>'
        : '<span class="pb-published-badge"><i class="fas fa-check-circle"></i> All changes published</span>';
}
function pbSetDirty() { pbPaintDraftState(true);  pbQueueSectionSync(); }
function pbSetClean() { pbPaintDraftState(false); pbQueueSectionSync(); }

// ════════════════════════════════════════════════════════════
//  UNDO / REDO keyboard shortcuts (parent-side)
// ════════════════════════════════════════════════════════════
document.addEventListener('keydown', function(e) {
    // Don't steal keys from inputs/textareas/contenteditable
    var tag = document.activeElement && document.activeElement.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    if (document.activeElement && document.activeElement.isContentEditable) return;

    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key === 'z') {
        e.preventDefault();
        var canvas = document.getElementById('pbCanvas');
        if (canvas && canvas.contentWindow) canvas.contentWindow.postMessage({ type: 'pb_undo' }, '*');
    }
    if ((e.ctrlKey || e.metaKey) && ((e.shiftKey && (e.key === 'z' || e.key === 'Z')) || e.key === 'y' || e.key === 'Y')) {
        e.preventDefault();
        var canvas = document.getElementById('pbCanvas');
        if (canvas && canvas.contentWindow) canvas.contentWindow.postMessage({ type: 'pb_redo' }, '*');
    }
});

// Phase 1 — palette "Text Box" / "Image": tell the canvas to add a free element
var pbAddElement = function(elementType) {
    console.log('🔍 pbAddElement called with:', elementType);
    var canvas = document.getElementById('pbCanvas');
    console.log('🔍 Canvas found?', !!canvas);
    if (canvas) {
        console.log('🔍 Canvas contentWindow accessible?', !!canvas.contentWindow);
    }
    if (canvas && canvas.contentWindow) {
        console.log('🔍 Posting pb_add_element message to iframe');
        canvas.contentWindow.postMessage({ type: 'pb_add_element', element_type: elementType }, '*');
        console.log('✓ Message posted successfully');
    } else {
        console.error('✗ Cannot post message - canvas or contentWindow missing');
    }
};

// Register with parent dashboard (if loaded via AJAX)
if (window.parent && window.parent.registerPageBuilderFunctions) {
    window.parent.registerPageBuilderFunctions({
        pbAddElement: pbAddElement,
        pbToggleSection: window.pbToggleSection,
        pbPublish: window.pbPublish,
        pbSaveDraft: window.pbSaveDraft
    });
}

// ════════════════════════════════════════════════════════════
//  IFRAME LOAD / REFRESH
// ════════════════════════════════════════════════════════════
function pbShowShimmer() {
    var sh = document.getElementById('pbCanvasShimmer');
    if (sh) sh.classList.add('active');
}
function pbHideShimmer() {
    var sh = document.getElementById('pbCanvasShimmer');
    if (sh) sh.classList.remove('active');
}

window.pbOnIframeLoad = function() {
    document.getElementById('pbPreviewLoading').classList.add('hidden');
    document.getElementById('pbCanvasError').classList.remove('visible');
    pbHideShimmer();
};
window.pbOnIframeError = function() {
    document.getElementById('pbPreviewLoading').classList.add('hidden');
    document.getElementById('pbCanvasError').classList.add('visible');
    pbHideShimmer();
};
window.pbRefreshPreview = function() {
    var iframe  = document.getElementById('pbCanvas');
    if (!iframe) return;   // guard: DOM may not be ready yet
    // In the Published view, reload that view — the draft URL below would swap
    // the editor in behind a toggle that still says "Published".
    if (_currentView === 'published') { pbSetView('published'); return; }
    var loading = document.getElementById('pbPreviewLoading');
    var error   = document.getElementById('pbCanvasError');
    var icon    = document.getElementById('pbPreviewRefreshIcon');
    if (error)   error.classList.remove('visible');
    if (loading) loading.classList.remove('hidden');
    if (icon)    icon.classList.add('fa-spin');
    pbShowShimmer();

    // Always build a fresh URL from parts — never mutate the stale baked-in
    // PREVIEW_URL string (its _t= was set at PHP render time; regex replace
    // fails silently if the string has been modified elsewhere, leaving the
    // browser ignoring the src-set because it matches the current src).
    var freshUrl = PB_BASE_URL + '/index.php?pb_preview=1&pb_edit=1&slug=<?= $pb_slug ?>&_t=' + Date.now();

    // Capture scroll position BEFORE reload — iframe.src = ... always resets the
    // iframe's internal document scroll to 0. Without this, every toggle/save/
    // delete snaps the canvas back to the top, so a section you just hid/shown
    // far down the page appears to "disappear" even though it's still there —
    // you just can't see it without scrolling all the way back down.
    var savedScrollY = 0;
    try { savedScrollY = iframe.contentWindow.scrollY || 0; } catch (e) {}

    iframe.onload = function() {
        if (loading) loading.classList.add('hidden');
        pbHideShimmer();
        if (icon) icon.classList.remove('fa-spin');
        try {
            if (savedScrollY > 0) iframe.contentWindow.scrollTo(0, savedScrollY);
        } catch (e) {}
    };
    pbSetReloadLock();
    iframe.src = freshUrl;
};
function pbRefreshPreviewSilent() { setTimeout(pbRefreshPreview, 600); }

// ════════════════════════════════════════════════════════════
//  PUBLISH
// ════════════════════════════════════════════════════════════
window.pbPublish = function(btn) {
    if (!_hasDraft) {
        Toast.fire({ icon: 'info', title: 'Everything is already published.' });
        return;
    }
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    Swal.fire({
        title: 'Publish changes?',
        html: 'The <strong>live homepage</strong> will update immediately for all visitors.',
        icon: 'question', showCancelButton: true,
        confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d',
        confirmButtonText: '<i class="fas fa-globe"></i> Yes, publish now',
        cancelButtonText: 'Cancel',
        background: dark ? '#2c3034' : '#fff',
        color: dark ? '#f8f9fa' : '#212529',
        // Prevent clicks on the SweetAlert backdrop from bubbling up to the
        // dashboard's nav router, which would navigate away to #announcements
        // and blank the preview canvas.
        allowOutsideClick: false,
        backdrop: true
    }).then(function(r) {
        if (!r.isConfirmed) return;
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Publishing…'; }
        pbSaveOrder(function() {
            fetch(PB_API + 'publish&slug=' + encodeURIComponent(window.PB_PAGE_SLUG || 'homepage'), { method: 'POST' })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (btn) btn.disabled = false;
                    if (res.success) {
                        pbSetClean();   // also re-syncs the Sections panel: drafts → Live
                        Toast.fire({ icon: 'success', title: res.message });
                        pbRefreshPreview();
                    } else {
                        if (btn) btn.innerHTML = '<i class="fas fa-exclamation-circle"></i> Publish Changes';
                        Toast.fire({ icon: 'error', title: res.message || 'Publish failed.' });
                    }
                })
                .catch(function() {
                    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fas fa-exclamation-circle"></i> Publish Changes'; }
                    Toast.fire({ icon: 'error', title: 'Network error. Try again.' });
                });
        });
    });
};

// ════════════════════════════════════════════════════════════
//  DRAG-TO-REORDER (SortableJS on section overview list)
// ════════════════════════════════════════════════════════════
var overviewList = document.getElementById('pbSectionOverview');
if (overviewList && typeof Sortable !== 'undefined') {
    Sortable.create(overviewList, {
        handle: '.pb-drag-handle', animation: 150,
        draggable: '.pb-overview-item',
        filter: 'button',
        onEnd: function() { pbSaveOrder(); pbSetDirty(); }
    });
}
function pbSaveOrder(callback) {
    var items = overviewList ? overviewList.querySelectorAll('.pb-overview-item[data-id]') : [];
    var order = [];
    items.forEach(function(item, i) {
        order.push({ section_id: parseInt(item.dataset.id), display_order: (i + 1) * 10 });
    });
    if (!order.length) { if (callback) callback(); return; }
    fetch(PB_API + 'reorder&slug=' + encodeURIComponent(window.PB_PAGE_SLUG || 'homepage'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order: order })
    }).then(function() {
        if (callback) callback();
        // Every section renders with a plain inline `order:N` flex style tied
        // 1:1 to display_order (see index.php), so reordering the canvas is
        // just updating that one property per node — no fresh HTML needed.
        // Drag-to-reorder used to always end in pbRefreshPreviewSilent() (a
        // full iframe reload), which — like toggle — is common enough to make
        // "undo history keeps vanishing" a constant complaint.
        if (!pbReorderCanvasReloadFree(order)) pbRefreshPreviewSilent();
    }).catch(function() { if (callback) callback(); });
}

// Update each section's flex `order` in place. Returns false (caller should
// fall back to a full reload) if the iframe or any target node isn't there.
function pbReorderCanvasReloadFree(order) {
    var iframe = document.getElementById('pbCanvas');
    if (!iframe || !iframe.contentDocument) return false;
    var iframeDoc = iframe.contentDocument;
    var allFound = true;
    order.forEach(function(o) {
        var node = iframeDoc.querySelector('[data-pb-section-id="' + o.section_id + '"]');
        if (node) node.style.order = o.display_order;
        else allFound = false;
    });
    return allFound;
}

// XSS-safe escape
function _esc(str) {
    if (str === null || str === undefined) return '';
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// ════════════════════════════════════════════════════════════
//  SECTIONS PANEL — On page / Archived views
// ════════════════════════════════════════════════════════════
// Every section is one row in one list, in page order. data-state on a row
// (live | draft | archived) and data-view on the list decide which rows show,
// so the On page view's drag-to-reorder still saves the full order. Archive
// takes a section off the live site and the canvas at once; Restore puts it
// back on the page as a draft (live again with the next Publish).
var PB_STATE_META = {
    live:     { badge: 'jc-badge--success', text: 'Live',     tip: 'Live — published on the site' },
    draft:    { badge: 'jc-badge--warning', text: 'Draft',    tip: 'Draft — changes not published yet' },
    archived: { badge: 'jc-badge--neutral', text: 'Archived', tip: 'Archived — off the live site' }
};
var _pbSecView      = 'page';
var _bulkSelectMode = false;
var _pbSyncTimer    = null;
var _pbStateSeq     = 0;   // bumped when an archive/restore lands; a sync answered after that is stale

function pbRow(id) {
    return overviewList ? overviewList.querySelector('.pb-overview-item[data-id="' + parseInt(id, 10) + '"]') : null;
}
function pbBlockLabel(blockType) {
    return (PB_BLOCK_META[blockType] || {}).label || blockType;
}

function pbRowHtml(row) {
    var meta  = PB_BLOCK_META[row.type] || { icon: 'fa-cube', label: row.type };
    var label = _esc(meta.label);
    return '<div class="pb-overview-item" data-id="' + parseInt(row.id, 10) + '" data-block-type="' + _esc(row.type) + '">' +
        '<input type="checkbox" class="pb-ov-checkbox" aria-label="Select ' + label + '">' +
        '<i class="fas fa-grip-vertical pb-drag-handle" title="Drag to reorder" aria-hidden="true"></i>' +
        '<div class="pb-ov-type-icon"><i class="fas ' + _esc(meta.icon) + '" aria-hidden="true"></i></div>' +
        '<span class="pb-ov-label" title="' + label + '">' + label + '</span>' +
        '<span class="jc-badge pb-ov-status"></span>' +
        '<div class="pb-ov-actions">' +
            '<button type="button" class="pb-ov-toggle" data-act="history" title="Version history" aria-label="Version history of ' + label + '"><i class="fas fa-history"></i></button>' +
            '<button type="button" class="pb-ov-toggle" data-act="archive"></button>' +
            '<button type="button" class="pb-ov-toggle pb-delete" data-act="delete" title="Delete" aria-label="Delete ' + label + '"><i class="fas fa-trash"></i></button>' +
        '</div>' +
    '</div>';
}

// Status chip + the Archive/Restore button follow the row's state. hiddenBy is
// set for a nested block (the Quote) whose section is archived: it's on the page
// in its own right but can't show, so the chip says so instead of "Live".
function pbSetRowState(row, state, hiddenBy) {
    if (!row || !PB_STATE_META[state]) return;
    var m = PB_STATE_META[state], archived = state === 'archived';
    row.dataset.state = state;
    var chip = row.querySelector('.pb-ov-status');
    if (chip) {
        chip.className = 'jc-badge pb-ov-status ' + (hiddenBy ? 'jc-badge--neutral' : m.badge);
        chip.textContent = hiddenBy ? 'Not shown' : m.text;
        chip.title = hiddenBy
            ? 'Shows inside ' + pbBlockLabel(hiddenBy) + ', which is archived — restore it to show this'
            : m.tip;
    }
    var btn = row.querySelector('[data-act="archive"], [data-act="restore"]');
    if (btn) {
        btn.dataset.act = archived ? 'restore' : 'archive';
        btn.title = archived ? 'Restore to the page as a draft' : 'Archive — take it off the live site';
        btn.setAttribute('aria-label', (archived ? 'Restore ' : 'Archive ') + pbBlockLabel(row.dataset.blockType));
        btn.innerHTML = '<i class="fas ' + (archived ? 'fa-rotate-left' : 'fa-box-archive') + '"></i>';
    }
}

function pbAppendRow(row) {
    if (!overviewList) return null;
    overviewList.insertAdjacentHTML('beforeend', pbRowHtml(row));
    var el = overviewList.lastElementChild;
    pbSetRowState(el, row.state, row.hidden_by);
    return el;
}

function pbRenderSectionRows() {
    if (!overviewList) return;
    overviewList.innerHTML = '';
    (window.PB_SECTION_ROWS || []).forEach(pbAppendRow);
    pbRefreshSectionViews();
}

// Counts, which rows show, the empty state and the topbar count
function pbRefreshSectionViews() {
    if (!overviewList) return;
    var total    = overviewList.querySelectorAll('.pb-overview-item').length;
    var archived = overviewList.querySelectorAll('.pb-overview-item[data-state="archived"]').length;
    var onPage   = total - archived;
    var shown    = _pbSecView === 'archived' ? archived : onPage;
    var setText  = function(id, v) { var el = document.getElementById(id); if (el) el.textContent = v; };
    setText('pbSecCountPage', onPage);
    setText('pbSecCountArchived', archived);

    overviewList.dataset.view = _pbSecView;
    overviewList.hidden = shown === 0;
    var hint = document.getElementById('pbSecHint');
    if (hint) hint.hidden = !(_pbSecView === 'archived' && archived > 0);
    var empty = document.getElementById('pbSecEmpty');
    if (empty) {
        empty.hidden = shown > 0;
        empty.innerHTML = _pbSecView === 'archived'
            ? '<i class="fas fa-box-archive" aria-hidden="true"></i><strong>Nothing archived</strong>' +
              '<span>Archive a section to take it off the live site without deleting it. It waits here until you restore it.</span>'
            : '<i class="fas fa-layer-group" aria-hidden="true"></i><strong>No sections on this page</strong>' +
              '<span>Add blocks from the Add Block tab.</span>';
    }
    var selBtn = document.getElementById('pbSelectToggleBtn');
    if (selBtn) selBtn.disabled = shown === 0 && !_bulkSelectMode;
    pbUpdateSectionCount();
}

window.pbSetSectionView = function(view) {
    _pbSecView = view === 'archived' ? 'archived' : 'page';
    document.querySelectorAll('#pbSecViews [data-view]').forEach(function(b) {
        b.setAttribute('aria-pressed', b.dataset.view === _pbSecView ? 'true' : 'false');
    });
    pbBulkCancel();
    pbRefreshSectionViews();
};

// ── Status sync — pbSetDirty()/pbSetClean() queue this after every change
// (edits, freeform changes, reorders, reverts, publishes), so each row's
// Live / Draft / Archived chip always matches the server ──
function pbQueueSectionSync() {
    clearTimeout(_pbSyncTimer);
    _pbSyncTimer = setTimeout(pbSyncSectionStates, 400);
}
function pbSyncSectionStates() {
    clearTimeout(_pbSyncTimer);
    var seq = _pbStateSeq;
    fetch(PB_API + 'section_states&slug=' + encodeURIComponent(window.PB_PAGE_SLUG || 'homepage'), { cache: 'no-store' })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (!res || !res.success) return;
            if (seq !== _pbStateSeq) { pbQueueSectionSync(); return; }   // an archive/restore landed meanwhile
            res.rows.forEach(function(r) { pbSetRowState(pbRow(r.id), r.state, r.hidden_by); });
            pbPaintDraftState(res.has_draft);
            pbRefreshSectionViews();
        })
        .catch(function() { /* the next change re-syncs */ });
}

// ── Archive / Restore ──
function pbPostSections(action, ids) {
    return fetch(PB_API + action + '&slug=' + encodeURIComponent(window.PB_PAGE_SLUG || 'homepage'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ section_ids: ids })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res && res.success) return res;
        Toast.fire({ icon: 'error', title: (res && res.message) || 'Something went wrong — nothing was changed.' });
        return null;
    })
    .catch(function() {
        Toast.fire({ icon: 'error', title: 'Network error — nothing was changed.' });
        return null;
    });
}

window.pbArchiveSections = function(ids) {
    pbPostSections('archive_sections', ids).then(function(res) {
        if (!res) return;
        _pbStateSeq++;
        res.archived.forEach(function(id) {
            var row = pbRow(id);
            if (row) { pbSetRowState(row, 'archived'); pbBumpTypeCount(row.dataset.blockType, -1); }
        });
        // Archived sections are off the canvas too
        if (_currentView === 'published') { if (res.archived.length) pbRefreshPreview(); }
        else res.archived.forEach(function(id) { pbRemoveSectionReloadFree(id); });
        pbBulkCancel();
        pbPaintDraftState(res.has_draft);
        pbRefreshSectionViews();
        pbSyncSectionStates();   // e.g. a Quote inside an archived Text + Image → "Not shown"
        var n = res.archived.length;
        if (!n) {
            // Nothing matched: it was already archived or deleted (another tab, a
            // stale canvas). Say so and drop the stale canvas copy, not a silent no-op.
            if (_currentView !== 'published') ids.forEach(function(id) { pbRemoveSectionReloadFree(id); });
            Toast.fire({ icon: 'info', title: 'That section was already archived or deleted. The canvas is up to date now.' });
            return;
        }
        var first = pbRow(res.archived[0]);
        Toast.fire({ icon: 'success', title: (n === 1
            ? '“' + pbBlockLabel(first ? first.dataset.blockType : '') + '” archived'
            : n + ' sections archived') + ' — off the live site.' });
    });
};

window.pbRestoreSections = function(ids) {
    pbPostSections('restore_sections', ids).then(function(res) {
        if (!res) return;
        _pbStateSeq++;
        res.restored.forEach(function(id) {
            var row = pbRow(id);
            if (row) { pbSetRowState(row, 'draft'); pbBumpTypeCount(row.dataset.blockType, 1); }
        });
        if (_currentView === 'published') { if (res.restored.length) pbRefreshPreview(); }
        else res.restored.forEach(function(id) {
            var row = pbRow(id);
            pbInjectSectionReloadFree(id, row ? row.dataset.blockType : '');
        });
        pbBulkCancel();
        pbPaintDraftState(res.has_draft);
        pbRefreshSectionViews();
        pbSyncSectionStates();

        var n = res.restored.length;
        var restoredText = (n === 1 ? 'Section' : n + ' sections') + ' restored as a draft — publish to put ' + (n === 1 ? 'it' : 'them') + ' back on the live site.';
        if (res.skipped.length) {
            // One-per-page blocks (Hero, Gallery…) can't come back while another is on the page
            var label = res.skipped[0].label;
            Toast.fire({ icon: 'warning', title: (n ? n + ' restored. ' : '') +
                'This page already has a ' + label + ' section — archive or delete it first, then restore this one.' });
        } else if (n) {
            Toast.fire({ icon: 'success', title: restoredText });
        }
    });
};

// ════════════════════════════════════════════════════════════
//  DELETE
// ════════════════════════════════════════════════════════════
window.pbDelete = function(id, label) {
    var row      = pbRow(id);
    var archived = !!row && row.dataset.state === 'archived';
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    Swal.fire({
        title: 'Delete "' + label + '" section?',
        text: archived
            ? 'It will be removed from the builder for good.'
            : 'It comes off the page and the live site. To keep it for later, archive it instead.',
        icon: 'warning', showCancelButton: true,
        confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, delete',
        background: dark ? '#2c3034' : '#fff', color: dark ? '#f8f9fa' : '#212529',
        allowOutsideClick: false
    }).then(function(r) {
        if (!r.isConfirmed) return;
        var delBlockType = row ? row.dataset.blockType : null;
        var fd = new FormData(); fd.append('section_id', id);
        fetch(PB_API + 'delete_section', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res.success) {
                    var item = pbRow(id);
                    if (item) item.remove();
                    // Archived sections are neither counted as on the page nor on the canvas
                    if (!archived) {
                        if (delBlockType) pbBumpTypeCount(delBlockType, -1);
                        pbRemoveSectionReloadFree(id);
                    }
                    pbRefreshSectionViews();
                    pbSyncSectionStates();
                    Toast.fire({ icon: 'success', title: 'Section deleted.' });
                } else { Toast.fire({ icon: 'error', title: res.message || 'Delete failed.' }); }
            })
            .catch(function() { Toast.fire({ icon: 'error', title: 'Network error — nothing was deleted.' }); });
    });
};

// ════════════════════════════════════════════════════════════
//  BULK SELECT — Archive / Restore / Delete
// ════════════════════════════════════════════════════════════
function pbSelectedIds() {
    var ids = [];
    if (overviewList) overviewList.querySelectorAll('.pb-ov-checkbox:checked').forEach(function(cb) {
        var row = cb.closest('.pb-overview-item');
        if (row) ids.push(parseInt(row.dataset.id, 10));
    });
    return ids;
}

function pbPaintSelectToggle() {
    var btn = document.getElementById('pbSelectToggleBtn');
    if (!btn) return;
    btn.setAttribute('aria-pressed', _bulkSelectMode ? 'true' : 'false');
    btn.title = _bulkSelectMode ? 'Cancel selection' : 'Select sections';
    btn.setAttribute('aria-label', btn.title);
    btn.innerHTML = '<i class="fas ' + (_bulkSelectMode ? 'fa-xmark' : 'fa-check-square') + '"></i>';
}

window.pbToggleSelectMode = function() {
    if (_bulkSelectMode) { pbBulkCancel(); return; }
    _bulkSelectMode = true;
    if (overviewList) overviewList.classList.add('pb-sections-selecting');
    var bar = document.getElementById('pbBulkBar');
    if (bar) bar.classList.add('visible');
    var bulkBtn = document.getElementById('pbBulkArchiveBtn');
    if (bulkBtn) bulkBtn.innerHTML = _pbSecView === 'archived'
        ? '<i class="fas fa-rotate-left"></i> Restore'
        : '<i class="fas fa-box-archive"></i> Archive';
    pbPaintSelectToggle();
    pbBulkUpdateCount();
};

window.pbBulkCancel = function() {
    _bulkSelectMode = false;
    if (overviewList) overviewList.classList.remove('pb-sections-selecting');
    var bar = document.getElementById('pbBulkBar');
    if (bar) bar.classList.remove('visible');
    pbPaintSelectToggle();
    pbBulkClearChecks();
    pbBulkUpdateCount();
};

function pbBulkClearChecks() {
    if (!overviewList) return;
    overviewList.querySelectorAll('.pb-ov-checkbox').forEach(function(cb) { cb.checked = false; });
    overviewList.querySelectorAll('.pb-overview-item').forEach(function(el) { el.classList.remove('pb-ov-selected'); });
}

function pbBulkCheckChange(cb) {
    var item = cb.closest('.pb-overview-item');
    if (item) item.classList.toggle('pb-ov-selected', cb.checked);
    pbBulkUpdateCount();
}

function pbBulkUpdateCount() {
    var count = pbSelectedIds().length;
    var countEl = document.getElementById('pbBulkCount');
    if (countEl) countEl.textContent = count + ' selected';
    document.querySelectorAll('#pbBulkBar button').forEach(function(b) { b.disabled = count === 0; });
}

// Archive in the On page view, Restore in the Archived view
window.pbBulkArchive = function() {
    var ids = pbSelectedIds();
    if (!ids.length) return;
    if (_pbSecView === 'archived') pbRestoreSections(ids); else pbArchiveSections(ids);
};

window.pbBulkDelete = function() {
    var ids = pbSelectedIds();
    if (!ids.length) return;
    var archivedView = _pbSecView === 'archived';
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    Swal.fire({
        title: 'Delete ' + ids.length + ' section' + (ids.length > 1 ? 's' : '') + '?',
        text: archivedView
            ? 'They will be removed from the builder for good.'
            : 'They come off the page and the live site. To keep them for later, archive them instead.',
        icon: 'warning', showCancelButton: true,
        confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, delete all',
        background: dark ? '#2c3034' : '#fff', color: dark ? '#f8f9fa' : '#212529',
        allowOutsideClick: false
    }).then(function(r) {
        if (!r.isConfirmed) return;
        fetch(PB_API + 'bulk_delete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ section_ids: ids })
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (res.success) {
                ids.forEach(function(id) {
                    var item = pbRow(id);
                    if (item) {
                        // Same bump pbDelete() does for a single delete — without
                        // it, a deleted singleton block (Hero, Quote, etc.) stays
                        // marked "present" in PB_TYPE_COUNTS and can't be re-added
                        // from the sidebar palette until the page is reloaded.
                        // Archived rows were never counted.
                        var bt = item.dataset.blockType;
                        if (bt && item.dataset.state !== 'archived') pbBumpTypeCount(bt, -1);
                        item.remove();
                    }
                });
                pbBulkCancel();
                // Same reload-free removal single delete uses, just looped —
                // bulk delete used to always end in a full iframe reload too.
                if (!archivedView) ids.forEach(function(id) { pbRemoveSectionReloadFree(id); });
                pbRefreshSectionViews();
                pbSyncSectionStates();
                Toast.fire({ icon: 'success', title: 'Deleted ' + res.deleted + ' section' + (res.deleted > 1 ? 's' : '') + '.' });
            } else {
                Toast.fire({ icon: 'error', title: res.message || 'Bulk delete failed.' });
            }
        })
        .catch(function() { Toast.fire({ icon: 'error', title: 'Network error on bulk delete.' }); });
    });
};

// Initial render + row actions (delegated — rows are added and re-rendered at runtime)
pbRenderSectionRows();
if (overviewList) {
    overviewList.addEventListener('click', function(e) {
        var btn = e.target.closest ? e.target.closest('[data-act]') : null;
        var row = btn ? btn.closest('.pb-overview-item') : null;
        if (!row) return;
        var id = parseInt(row.dataset.id, 10), label = pbBlockLabel(row.dataset.blockType);
        switch (btn.dataset.act) {
            case 'history': pbOpenHistory(id, label); break;
            case 'archive': pbArchiveSections([id]); break;
            case 'restore': pbRestoreSections([id]); break;
            case 'delete':  pbDelete(id, label); break;
        }
    });
    overviewList.addEventListener('change', function(e) {
        if (e.target.classList && e.target.classList.contains('pb-ov-checkbox')) pbBulkCheckChange(e.target);
    });
}

// ════════════════════════════════════════════════════════════
//  SPRINT 2e — SIDEBAR DRAG-TO-IFRAME BLOCK PLACEMENT
// ════════════════════════════════════════════════════════════

// Skeleton default block_data per block type (spec §Sprint 2e)
var PB_SKELETON = {
    hero: {
        headline: 'Your Headline Here',
        subtext: 'Add your tagline or description here.',
        badge_text: 'Your Badge',
        bg_image: '',
        cta_primary_label: 'Join Now', cta_primary_url: '#inquiry',
        cta_secondary_label: 'Learn More', cta_secondary_url: '#about'
    },
    stats: {
        items: [
            { value: '0', suffix: '',  label: 'Label' },
            { value: '0', suffix: '',  label: 'Label' },
            { value: '0', suffix: '',  label: 'Label' }
        ]
    },
    text_image: {
        eyebrow: 'About', heading: 'Your Heading',
        body: 'Add your description here.',
        image: '', image_alt: '', image_badge: 'PBA Standard', image_side: 'left'
    },
    quote: { text: 'Your quote here.', cite: '— Author Name' },
    features: {
        eyebrow: 'Why Choose Us',
        cards: [
            { icon: 'star',    title: 'Feature Title', body: 'Description here.' },
            { icon: 'shield',  title: 'Feature Title', body: 'Description here.' },
            { icon: 'clock',   title: 'Feature Title', body: 'Description here.' },
            { icon: 'users',   title: 'Feature Title', body: 'Description here.' }
        ]
    },
    gallery: {
        eyebrow: 'Inside Our Gym', heading: 'Our Gym',
        cta_label: 'Join Today', cta_url: '#inquiry',
        images: [
            { src: '', alt: 'Gallery image 1', label: '' },
            { src: '', alt: 'Gallery image 2', label: '' },
            { src: '', alt: 'Gallery image 3', label: '' },
            { src: '', alt: 'Gallery image 4', label: '' }
        ]
    },
    location: {
        eyebrow: 'Find Us', heading: 'Visit The Gym',
        address: '', phone: '', hours: 'Open 24/7',
        map_embed: '', directions_url: ''
    },
    spacer: { height_px: 40 },
    pricing: {
        eyebrow: 'Membership Plans', heading: 'Choose Your Plan',
        // Samples from the price list (Settings › Payment plans keeps the homepage table in sync)
        tiers: [
            {
                name: 'Monthly · 12-month contract', price: '1,800', period: '/month', cta_label: 'Get Started',
                is_featured: true,
                features: [ { text: '12-month contract' }, { text: 'Billed every month' }, { text: 'Full gym floor access' } ]
            },
            {
                name: 'Monthly · 6-month contract', price: '2,100', period: '/month', cta_label: 'Get Started',
                is_featured: false,
                features: [ { text: '6-month contract' }, { text: 'Billed every month' }, { text: 'Full gym floor access' } ]
            },
            {
                name: 'Paid in full · 3 months', price: '6,000', period: '/ 3 months', cta_label: 'Get Started',
                is_featured: false,
                features: [ { text: 'Pay once for 3 months' }, { text: '₱2,000 a month' }, { text: 'Full gym floor access' } ]
            }
        ]
    },
    freeform: { canvas_height: 400 }
};

var _activeDragBlockType = null; // set on dragstart, cleared on dragend/drop
// Sprint 28 — the global dragend safety net that used to live here was for
// the old insert-picker popup's drag support (Sprint 27). That popup is
// gone now (replaced by the inline drawer, which doesn't use
// _activeDragBlockType at all — it's self-contained inside the iframe), so
// the sidebar's own dragend listener (in initDragDrop() below) is the only
// place this needs resetting again.

(function initDragDrop() {
    var sidebar       = document.getElementById('pbSidebar');
    var iframeWrap    = document.getElementById('pbIframeWrap');
    var canvas        = document.getElementById('pbCanvas');
    if (!sidebar || !iframeWrap || !canvas) return;

    // ── dragstart on sidebar buttons ──────────────────────
    sidebar.addEventListener('dragstart', function(e) {
        if (e.target.closest('[data-element-type]')) return; // free-element cards handled separately
        if (e.target.closest('.pb-overview-item')) return; // section-reorder drag (SortableJS) — don't cancel it
        var btn = e.target.closest('[data-block-type]');
        if (!btn || btn.disabled) { e.preventDefault(); return; }
        _activeDragBlockType = btn.dataset.blockType;
        e.dataTransfer.effectAllowed = 'copy';
        e.dataTransfer.setData('text/plain', _activeDragBlockType);
        btn.style.opacity = '0.5';
        // The iframe is a separate browsing context — while the cursor is over
        // it, dragover/drop never reach this wrapper's listeners unless we let
        // pointer events fall through to us instead of into the iframe doc.
        canvas.style.pointerEvents = 'none';
    });

    sidebar.addEventListener('dragend', function(e) {
        var btn = e.target.closest('[data-block-type]');
        if (btn) btn.style.opacity = '';
        _activeDragBlockType = null;
        canvas.style.pointerEvents = '';
        // Tell iframe to hide drop line
        try { canvas.contentWindow.postMessage({ type: 'pb_dragleave' }, '*'); } catch(_) {}
    });

    // ── dragover the iframe-wrap area ────────────────────
    iframeWrap.addEventListener('dragover', function(e) {
        if (!_activeDragBlockType) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'copy';

        // Convert mouse position to iframe viewport Y
        // iframe left edge offset within iframeWrap
        var iframeRect   = canvas.getBoundingClientRect();
        var viewportY    = e.clientY - iframeRect.top;  // Y relative to iframe viewport

        try {
            canvas.contentWindow.postMessage({ type: 'pb_dragover_y', y: viewportY }, '*');
        } catch(_) {}
    });

    iframeWrap.addEventListener('dragleave', function(e) {
        if (!_activeDragBlockType) return;
        // Only hide if we're leaving the iframe-wrap entirely
        if (!iframeWrap.contains(e.relatedTarget)) {
            try { canvas.contentWindow.postMessage({ type: 'pb_dragleave' }, '*'); } catch(_) {}
        }
    });

    // ── drop on the iframe-wrap ───────────────────────────
    iframeWrap.addEventListener('drop', function(e) {
        if (!_activeDragBlockType) return;
        e.preventDefault();
        var blockType = _activeDragBlockType;
        _activeDragBlockType = null;
        canvas.style.pointerEvents = '';

        // The iframe already knows _dropTargetId from the last dragover_y
        // We need to read it back — ask iframe to respond, but it's simpler to
        // store it in a shared variable via the last pb_reorder_hint message.
        // Instead: parent tracks insert_before from the last pb_dragover_y round-trip.
        // Since we can't do synchronous cross-frame reads, we sent dragover_y
        // continuously, so we'll use the last reported position stored in
        // _lastDropTargetId (set via a 'pb_drop_hint' message from iframe).
        pbDropBlock(blockType, _lastDropTargetId);

        // Tell iframe to hide the line
        try { canvas.contentWindow.postMessage({ type: 'pb_drop_block' }, '*'); } catch(_) {}
    });
})();

// ── Phase 1.5 — drag a free element (Text Box / Image) from the palette into a Freeform block ──
var _pbElDragType = null;
(function initElementDrag() {
    var sidebar    = document.getElementById('pbSidebar');
    var iframeWrap = document.getElementById('pbIframeWrap');
    var canvas     = document.getElementById('pbCanvas');
    if (!sidebar || !iframeWrap || !canvas) return;

    function post(type, extra) {
        try { canvas.contentWindow.postMessage(Object.assign({ type: type }, extra || {}), '*'); } catch(_) {}
    }
    function coords(e) {
        var r = canvas.getBoundingClientRect();
        return { x: e.clientX - r.left, y: e.clientY - r.top };
    }

    sidebar.addEventListener('dragstart', function(e) {
        var card = e.target.closest('[data-element-type]');
        if (!card) return;
        _pbElDragType = card.dataset.elementType;
        e.dataTransfer.effectAllowed = 'copy';
        e.dataTransfer.setData('text/plain', 'el:' + _pbElDragType);
        card.style.opacity = '0.5';
        // Same iframe pointer-capture issue as block drag — let events fall
        // through to iframeWrap instead of being swallowed by the iframe doc.
        canvas.style.pointerEvents = 'none';
    });
    sidebar.addEventListener('dragend', function(e) {
        var card = e.target.closest('[data-element-type]');
        if (card) card.style.opacity = '';
        if (_pbElDragType) post('pb_el_dragcancel');
        _pbElDragType = null;
        canvas.style.pointerEvents = '';
    });
    iframeWrap.addEventListener('dragover', function(e) {
        if (!_pbElDragType) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'copy';
        post('pb_el_dragover', coords(e));
    });
    iframeWrap.addEventListener('dragleave', function(e) {
        if (!_pbElDragType) return;
        if (!iframeWrap.contains(e.relatedTarget)) post('pb_el_dragcancel');
    });
    iframeWrap.addEventListener('drop', function(e) {
        if (!_pbElDragType) return;
        e.preventDefault();
        var type = _pbElDragType; _pbElDragType = null;
        canvas.style.pointerEvents = '';
        var c = coords(e);
        post('pb_el_drop', { x: c.x, y: c.y, element_type: type });
    });
})();

// Extend the postMessage listener (declared above) for pb_drop_hint and pb_reorder
(function() {
    var _origListener = window._pbMsgListener;
    window.addEventListener('message', function(e) {
        if (!e.data || !e.data.type) return;

        // Drop hint — iframe tells parent current drop target
        if (e.data.type === 'pb_drop_hint') {
            _lastDropTargetId = e.data.insert_before_section_id;  // null = append
            return;
        }

        // Section reorder from iframe SortableJS
        if (e.data.type === 'pb_reorder') {
            pbApplyReorder(e.data.order);
            return;
        }
    });
})();

// ── Save a new skeleton block and reorder ─────────────────
function pbDropBlock(blockType, insertBeforeSectionId) {
    if (!blockType) return;
    pbCreateBlockAt(blockType, insertBeforeSectionId);
}

// ════════════════════════════════════════════════════════════
//  SPRINT 3b.5 — EXTRACTED BLOCK CREATION (reused by drag-drop AND inline "+")
// ════════════════════════════════════════════════════════════
window.pbCreateBlockAt = function(blockType, insertBeforeSectionId) {
    if (!blockType) return;

    var skeleton = PB_SKELETON[blockType] || {};

    var payload = {
        section_id:    0,
        page_slug:     <?= json_encode($pb_slug ?? 'homepage') ?>,
        block_type:    blockType,
        block_data:    skeleton,
        display_order: 999,
        is_active:     1
    };

    pbShowStatus('saving');

    fetch(PB_API + 'save_draft', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (!res.success) {
            pbShowStatus('error', res.message || 'Could not add block.');
            return;
        }
        var newId = res.section_id;
        pbShowStatus('saved');
        pbSetDirty();
        pbBumpTypeCount(blockType, 1);

        // Build a new order array inserting newId before insertBeforeSectionId
        pbReorderWithNewBlock(newId, insertBeforeSectionId, function() {
            Toast.fire({ icon: 'success', title: 'Block added', timer: 1400 });
            // Sprint 26 — splice the new section into the live iframe DOM
            // instead of reloading it, so freeform undo history and any
            // other in-memory iframe state survive. Falls back to the old
            // full reload if anything about the fetch/parse/inject fails.
            pbInjectSectionReloadFree(newId, blockType);
            // Add the block to sidebar overview
            pbAddOverviewItem(newId, blockType);
        });
    })
    .catch(function() {
        pbShowStatus('error', 'Network error adding block.');
    });
};

// ════════════════════════════════════════════════════════════
//  SPRINT 26 — RELOAD-FREE SECTION INJECTION
// ════════════════════════════════════════════════════════════
// Adding a page-level block used to always end with pbRefreshPreview(),
// a hard `iframe.src = ...` reload. That re-executes pb_edit.js from
// scratch, wiping _ffUndo/_undoStack — any freeform undo history built up
// in the session was silently lost the moment you added a Hero or Stats
// Row block. This fetches the freshly rendered page HTML (same URL
// pbRefreshPreview already used), pulls out just the one new section's
// node, and imports it directly into the live iframe document. No reload,
// so nothing else in the iframe's memory is touched.
function pbInjectSectionReloadFree(newId, blockType) {
    var iframe = document.getElementById('pbCanvas');
    // The Published view is a live render, not the editor — reload that view
    // instead of splicing editor markup into it.
    if (!iframe || !iframe.contentDocument || _currentView === 'published') { pbRefreshPreview(); return; }

    var freshUrl = PB_BASE_URL + '/index.php?pb_preview=1&pb_edit=1&slug=<?= $pb_slug ?>&_t=' + Date.now();

    fetch(freshUrl, { credentials: 'same-origin' })
        .then(function(r) { return r.text(); })
        .then(function(html) {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var freshNode = doc.querySelector('[data-pb-section-id="' + newId + '"]');
            var iframeDoc = iframe.contentDocument;
            var wrapper   = iframeDoc.getElementById('pb-sections-flex');

            if (!freshNode || !wrapper) {
                // Something about the fresh render didn't match what we
                // expected (template change, section deleted mid-flight,
                // etc.) — fall back to the reliable full reload rather
                // than leaving the canvas out of sync.
                pbRefreshPreview();
                return;
            }

            var imported = iframeDoc.importNode(freshNode, true);
            wrapper.appendChild(imported);

            // Features/Pricing/Transformations cards render with the .sr
            // scroll-reveal class (opacity:0 until an IntersectionObserver
            // sees them). That observer only ever scanned the document once
            // at initial iframe load, so a section spliced in here — with
            // its cards already carrying .sr — would otherwise sit invisible
            // until a real reload re-ran that initial scan.
            if (iframe.contentWindow && iframe.contentWindow.pbObserveScrollReveal) {
                iframe.contentWindow.pbObserveScrollReveal(imported);
            }

            // Tell the iframe to wire up the new section's interactive
            // bits (click-to-edit fields, image click/resize, hover
            // toolbar, spacer handle). watchForSectionChanges() inside
            // the iframe already auto-detects the new node and refreshes
            // the "+" insert gaps on its own — no extra message needed
            // for that part.
            if (iframe.contentWindow) {
                iframe.contentWindow.postMessage({ type: 'pb_section_injected', section_id: newId }, '*');
            }
        })
        .catch(function() {
            // Network hiccup or parse failure — fall back rather than
            // leaving the new block invisible until the next manual refresh.
            pbRefreshPreview();
        });
}

// ════════════════════════════════════════════════════════════
//  SPRINT 27 — RELOAD-FREE SECTION REMOVAL
// ════════════════════════════════════════════════════════════
// Same reasoning as pbInjectSectionReloadFree above, but simpler — removing
// a node needs no fetch, just find it in the live iframe document and take
// it out. watchForSectionChanges()'s MutationObserver (inside the iframe)
// already watches for removed [data-pb-section-id] nodes too, so the "+"
// insert gaps refresh themselves — nothing else to wire here.
//
// Known edge case: if the deleted section was a freeform block that still
// has undo history pointing at it (_ffUndo), undoing back past this delete
// won't resurrect the section itself — there's no parent block left to
// re-inject its elements into. Before this sprint that scenario never came
// up because ANY delete wiped all undo history via the full reload; now
// most history survives, this one specific case just doesn't roll back
// the section deletion itself. Worth knowing, not blocking.
function pbRemoveSectionReloadFree(sectionId) {
    var iframe = document.getElementById('pbCanvas');
    if (!iframe || !iframe.contentDocument || _currentView === 'published') { pbRefreshPreview(); return; }

    var node = iframe.contentDocument.querySelector('[data-pb-section-id="' + sectionId + '"]');
    if (!node) { pbRefreshPreview(); return; }

    node.remove();
}

// Build reorder array with newId inserted before insertBeforeSectionId
function pbReorderWithNewBlock(newId, insertBeforeSectionId, callback) {
    // Collect current sidebar overview IDs in order
    var items = overviewList ? overviewList.querySelectorAll('.pb-overview-item[data-id]') : [];
    var order = [];
    var inserted = false;
    var pos = 1;

    items.forEach(function(item) {
        var id = parseInt(item.dataset.id);
        if (insertBeforeSectionId !== null && insertBeforeSectionId !== undefined &&
            id === parseInt(insertBeforeSectionId) && !inserted) {
            order.push({ section_id: newId, display_order: pos * 10 }); pos++;
            inserted = true;
        }
        order.push({ section_id: id, display_order: pos * 10 }); pos++;
    });
    if (!inserted) {
        order.push({ section_id: newId, display_order: pos * 10 });
    }

    fetch(PB_API + 'reorder', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order: order })
    })
    .then(function() { if (callback) callback(); })
    .catch(function() { if (callback) callback(); });
}

// Add a new item to the sidebar overview list — a block added this session
// (new, so a draft) or an undone delete. Same row template as the initial list.
function pbAddOverviewItem(sectionId, blockType, state) {
    pbAppendRow({ id: sectionId, type: blockType, state: state || 'draft' });
    pbRefreshSectionViews();
}

// Same staleness problem pbBumpTypeCount() exists to fix (see comment below),
// but for the topbar's "N section(s) on canvas" count: it's rendered once
// server-side from $pb_sections at initial page load and otherwise never
// touched, so it silently goes stale after any add/delete for the rest of
// the session. Reads the live count straight off the sidebar list, the same
// source of truth the rest of the sidebar already trusts.
function pbUpdateSectionCount() {
    var el = document.getElementById('pbSectionCount');
    if (!el || !overviewList) return;
    var n = overviewList.querySelectorAll('.pb-overview-item:not([data-state="archived"])').length;
    el.textContent = n + ' section' + (n !== 1 ? 's' : '') + ' on canvas';
}

// ════════════════════════════════════════════════════════════
//  SPRINT 27 — LIVE BLOCK-AVAILABILITY TRACKING
// ════════════════════════════════════════════════════════════
// Fixes the "Added" tag / disabled state going stale mid-session: both the
// sidebar Blocks panel and the "+" insert-picker popup were computed once
// server-side from $pb_type_counts at initial page load, and never updated
// again — add a Hero and it still looked addable; delete it and it still
// looked "Added". PB_TYPE_COUNTS (declared near PB_API above) is the live
// mirror; call pbBumpTypeCount() after any successful add/delete and both
// surfaces repaint from it immediately, no reload involved.

function pbBumpTypeCount(blockType, delta) {
    if (!blockType) return;
    PB_TYPE_COUNTS[blockType] = Math.max(0, (PB_TYPE_COUNTS[blockType] || 0) + delta);
    pbRepaintBlockAvailability();
}

function pbIsTypeDisabled(blockType) {
    var isMulti = PB_MULTI_INSTANCE.indexOf(blockType) !== -1;
    return !isMulti && (PB_TYPE_COUNTS[blockType] || 0) > 0;
}

function pbBuildSidebarAddBtn(blockType, meta) {
    var btn = document.createElement('button');
    btn.className = 'pb-add-btn';
    btn.draggable = true;
    btn.dataset.blockType = blockType;
    btn.title = 'Drag onto canvas or click to add';
    btn.innerHTML =
        '<div class="pb-block-preview"><i class="fas ' + meta.icon + '"></i></div>' +
        '<div class="pb-block-label"><span>' + meta.label + '</span>' +
        '<i class="fas fa-grip-vertical pb-grip"></i></div>';
    return btn;
}

function pbRepaintBlockAvailability() {
    var sidebarGrid = document.querySelector('#pbPanelBlocks .pb-blocks-grid');

    Object.keys(PB_BLOCK_META).forEach(function(type) {
        var meta     = PB_BLOCK_META[type];
        var disabled = pbIsTypeDisabled(type);

        // ── Sidebar: disabled types are removed entirely (matches the
        // server-rendered behavior of `if ($disabled) continue;`) ──
        if (sidebarGrid) {
            var sideBtn = sidebarGrid.querySelector('.pb-add-btn[data-block-type="' + type + '"]');
            if (disabled && sideBtn) {
                sideBtn.remove();
            } else if (!disabled && !sideBtn) {
                // Insert before the "Elements" divider, not at the end of the
                // whole grid — .pb-blocks-grid also contains the Free
                // Elements section, and appendChild would drop new Page
                // Blocks buttons after it.
                var elementsDivider = document.getElementById('pbElementsGridDivider');
                if (elementsDivider) {
                    sidebarGrid.insertBefore(pbBuildSidebarAddBtn(type, meta), elementsDivider);
                } else {
                    sidebarGrid.appendChild(pbBuildSidebarAddBtn(type, meta));
                }
            }
        }
        // Sprint 28 — the old insert-picker popup that used to also get
        // repainted here is gone. Its replacement (the inline insert-drawer,
        // createGap()/buildGapGrid() in pb_edit.js) lives inside the iframe
        // and computes its own live counts from the DOM every time it opens
        // — nothing to repaint from here.
    });
}

// ── Apply reorder from iframe SortableJS ──────────────────
function pbApplyReorder(order) {
    if (!order || !order.length) return;

    fetch(PB_API + 'reorder', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order: order })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (res.success) {
            pbSetDirty();
            // Re-sort the sidebar overview list to match the new order
            pbSyncOverviewOrder(order);
        } else {
            if (typeof Toast !== 'undefined')
                Toast.fire({ icon: 'error', title: res.message || 'Reorder failed.' });
        }
    })
    .catch(function() {});
}

// Reorder sidebar overview items DOM to match the given order array (a canvas
// drag, so on-page sections only). The on-page rows are re-dealt into the slots
// they already hold, so archived rows keep their places in the list — and the
// display_order a later sidebar drag saves for them.
function pbSyncOverviewOrder(order) {
    if (!overviewList) return;
    var slots = Array.prototype.slice.call(overviewList.querySelectorAll('.pb-overview-item:not([data-state="archived"])'));
    var rows  = [];
    order.forEach(function(entry) {
        var item = pbRow(entry.section_id);
        if (item && slots.indexOf(item) !== -1 && rows.indexOf(item) === -1) rows.push(item);
    });
    slots.forEach(function(s) { if (rows.indexOf(s) === -1) rows.push(s); });
    var marks = slots.map(function(s) { var m = document.createComment(''); overviewList.insertBefore(m, s); return m; });
    marks.forEach(function(m, i) { overviewList.insertBefore(rows[i], m); m.remove(); });
}

// ════════════════════════════════════════════════════════════
//  SPRINT 2g — RICH TEXT FORMAT TOOLBAR
// ════════════════════════════════════════════════════════════
var _fmtBarVisible = false;
var _fmtBarHideTimer = null;
var _fmtCanvas = document.getElementById('pbCanvas');

// postMessage → iframe: execute a format command
function pbSendFormat(cmd, value) {
    try {
        _fmtCanvas.contentWindow.postMessage({ type: 'pb_format', command: cmd, value: value || null }, '*');
    } catch(_) {}
}

// Position and show the format bar above selection rect
// rect is in iframe viewport coords — convert to parent page coords
function pbShowFormatBar(rect, activeFormats) {
    var bar       = document.getElementById('pbFormatBar');
    var linkInput = document.getElementById('pbFmtLinkInput');
    if (!bar) return;

    clearTimeout(_fmtBarHideTimer);

    // Convert iframe-relative rect to parent coords
    var iframeRect = _fmtCanvas.getBoundingClientRect();
    var absTop     = iframeRect.top  + rect.top;
    var absLeft    = iframeRect.left + rect.left;
    var absWidth   = rect.width;

    // Position bar centred above selection, clamped to viewport
    bar.style.display = 'flex';
    bar.offsetHeight; // force reflow so animation replays
    bar.style.animation = 'none';
    requestAnimationFrame(function() {
        bar.style.animation = '';
    });

    var barW = bar.offsetWidth || 220;
    var left = absLeft + absWidth / 2 - barW / 2;
    left = Math.max(8, Math.min(window.innerWidth - barW - 8, left));
    var top  = Math.max(8, absTop - bar.offsetHeight - 8);

    bar.style.left = left + 'px';
    bar.style.top  = top  + 'px';

    // Update active states
    ['Bold','Italic','Under'].forEach(function(fmt) {
        var btn = document.getElementById('pbFmt' + fmt);
        if (!btn) return;
        var cmd = btn.dataset.cmd;
        if (btn) btn.classList.toggle('active', !!(activeFormats && activeFormats[cmd]));
    });

    // Reset link input state
    if (linkInput) linkInput.style.display = 'none';
    _fmtBarVisible = true;
}

function pbHideFormatBar(immediate) {
    var bar = document.getElementById('pbFormatBar');
    if (!bar) return;
    clearTimeout(_fmtBarHideTimer);
    if (immediate) {
        bar.style.display = 'none';
        _fmtBarVisible = false;
    } else {
        _fmtBarHideTimer = setTimeout(function() {
            bar.style.display = 'none';
            _fmtBarVisible = false;
        }, 200);
    }
}

// Wire format bar buttons (done once)
(function wireFormatBar() {
    var bar = document.getElementById('pbFormatBar');
    if (!bar) return;

    // Bold / Italic / Underline / Clear — direct commands
    ['pbFmtBold','pbFmtItalic','pbFmtUnder','pbFmtClear'].forEach(function(id) {
        var btn = document.getElementById(id);
        if (!btn) return;
        btn.addEventListener('mousedown', function(e) {
            e.preventDefault(); // prevent blur on the contenteditable
            pbSendFormat(btn.dataset.cmd, null);
        });
    });

    // Link button — toggle inline URL input
    var linkBtn    = document.getElementById('pbFmtLink');
    var linkInput  = document.getElementById('pbFmtLinkInput');
    var linkUrl    = document.getElementById('pbFmtLinkUrl');
    var linkApply  = document.getElementById('pbFmtLinkApply');
    var linkCancel = document.getElementById('pbFmtLinkCancel');

    if (linkBtn && linkInput) {
        linkBtn.addEventListener('mousedown', function(e) {
            e.preventDefault();
            var shown = linkInput.style.display === 'flex';
            linkInput.style.display = shown ? 'none' : 'flex';
            if (!shown && linkUrl) { linkUrl.value = ''; linkUrl.focus(); }
        });
    }
    if (linkApply) {
        linkApply.addEventListener('click', function(e) {
            e.preventDefault();
            var url = (linkUrl ? linkUrl.value.trim() : '') || '#';
            pbSendFormat('createLink', url);
            if (linkInput) linkInput.style.display = 'none';
        });
    }
    if (linkCancel) {
        linkCancel.addEventListener('click', function(e) {
            e.preventDefault();
            if (linkInput) linkInput.style.display = 'none';
        });
    }
    if (linkUrl) {
        linkUrl.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') { e.preventDefault(); linkApply && linkApply.click(); }
            if (e.key === 'Escape') { if (linkInput) linkInput.style.display = 'none'; }
        });
    }

    // Keep bar visible when hovering over it
    bar.addEventListener('mouseenter', function() { clearTimeout(_fmtBarHideTimer); });
    bar.addEventListener('mouseleave', function() { pbHideFormatBar(); });
})();

// Handle pb_toolbar_show / pb_toolbar_hide from iframe
// (injected into the existing postMessage listener via the window.addEventListener below)
window.addEventListener('message', function(e) {
    if (!e.data || !e.data.type) return;
    if (e.data.type === 'pb_toolbar_show') {
        pbShowFormatBar(e.data.rect, e.data.activeFormats);
    }
    if (e.data.type === 'pb_toolbar_hide') {
        pbHideFormatBar();
    }
});

// Theme and sidebar handled by dashboard.php shell

// ════════════════════════════════════════════════════════════
//  SIDEBAR TAB SWITCH
// ════════════════════════════════════════════════════════════
window.pbTabSwitch = function(btn, tab) {
    // Toggle active on tab buttons
    document.querySelectorAll('.pb-tab-btn').forEach(function(b) { b.classList.remove('active'); });
    btn.classList.add('active');
    // Show the matching panel, hide the others
    document.querySelectorAll('.pb-tab-panel').forEach(function(p) { p.classList.remove('active'); });
    var panelMap = { blocks: 'pbPanelBlocks', sections: 'pbPanelSections', media: 'pbPanelMedia', pages: 'pbPanelPages', site: 'pbPanelSite' };
    var panel = document.getElementById(panelMap[tab] || 'pbPanelBlocks');
    if (panel) panel.classList.add('active');
    if (tab === 'pages' && typeof pbRenderPagesList === 'function') pbRenderPagesList();
    if (tab === 'site'  && typeof pbRenderSiteTab   === 'function') pbRenderSiteTab();
};

// Sprint 28 — the old floating insert-picker popover (pbOpenInsertPicker/
// pbCloseInsertPicker, ~230 lines) lived here. Replaced entirely by the
// inline insert-drawer inside the iframe (createGap() in pb_edit.js) —
// no modal, no backdrop, no X button, so nothing left to wire up on this
// side except handing off the actual add to pbCreateBlockAt() (see the
// pb_insert_block_at message case above).

// ════════════════════════════════════════════════════════════
//  CMS-2 — VERSION HISTORY MODAL
//  Reuses the .pb-crop-box/.pb-crop-head/.pb-crop-body/.pb-crop-close
//  classes (defined for the crop UI) as a generic small-modal shell
//  instead of writing a parallel set of modal CSS.
// ════════════════════════════════════════════════════════════
window.pbOpenHistory = function(sectionId, label) {
    pbCloseHistory();
    var modal = document.createElement('div');
    modal.id = 'pbHistoryModal';
    modal.style.cssText = 'position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;';
    modal.innerHTML =
        '<div class="pb-crop-backdrop" onclick="pbCloseHistory()"></div>' +
        '<div class="pb-crop-box" style="width:min(480px,90vw);max-height:80vh;">' +
            '<div class="pb-crop-head"><i class="fas fa-history"></i> History — ' + label +
                '<button class="pb-crop-close" onclick="pbCloseHistory()"><i class="fas fa-times"></i></button></div>' +
            '<div class="pb-crop-body" id="pbHistoryBody" style="min-height:80px;">' +
                '<p style="text-align:center;color:var(--text-muted);font-size:.82rem;"><i class="fas fa-spinner fa-spin"></i> Loading…</p>' +
            '</div>' +
        '</div>';
    document.body.appendChild(modal);

    fetch(PB_API + 'get_section_history&section_id=' + sectionId)
        .then(function(r) { return r.json(); })
        .then(function(res) {
            var body = document.getElementById('pbHistoryBody');
            if (!body) return;
            if (!res.success || !res.items || !res.items.length) {
                body.innerHTML = '<p style="text-align:center;color:var(--text-muted);font-size:.82rem;">No saved versions yet — edit this block a few times to build history.</p>';
                return;
            }
            body.innerHTML = res.items.map(function(v) {
                var when = new Date((v.saved_at || '').replace(' ', 'T')).toLocaleString();
                var who  = (v.saved_by_name || '').trim() || 'Unknown';
                return '<div style="display:flex;align-items:center;gap:10px;padding:9px 4px;border-bottom:1px solid var(--border);">' +
                    '<div style="flex:1;min-width:0;">' +
                        '<div style="font-size:.82rem;font-weight:600;color:var(--text);">' + when + '</div>' +
                        '<div style="font-size:.74rem;color:var(--text-muted);">by ' + who + '</div>' +
                    '</div>' +
                    '<button class="jc-btn jc-btn--secondary" style="padding:.4rem .8rem;font-size:.76rem;" onclick="pbRevertVersion(' + v.id + ', ' + sectionId + ')"><i class="fas fa-undo"></i> Revert</button>' +
                '</div>';
            }).join('');
        })
        .catch(function() {
            var body = document.getElementById('pbHistoryBody');
            if (body) body.innerHTML = '<p style="text-align:center;color:#dc3545;font-size:.82rem;">Could not load history.</p>';
        });
};

window.pbCloseHistory = function() {
    var m = document.getElementById('pbHistoryModal');
    if (m) m.remove();
};

window.pbRevertVersion = function(versionId, sectionId) {
    fetch(PB_API + 'revert_section', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ version_id: versionId })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (!res.success) {
            if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: res.message || 'Revert failed.' });
            return;
        }
        pbCloseHistory();
        pbSetDirty();
        // block_data shape from an old version may not line up 1:1 with what's
        // already in the canvas DOM (fields added/removed since it was saved),
        // so a reload-free patch isn't safe here — a full iframe refresh is.
        pbRefreshPreview();
        if (typeof Toast !== 'undefined') Toast.fire({ icon: 'success', title: 'Reverted — click Publish to go live.' });
    })
    .catch(function() {
        if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: 'Network error reverting.' });
    });
};

// ════════════════════════════════════════════════════════════
//  CMS-1 — PAGES TAB
// ════════════════════════════════════════════════════════════
window.pbRenderPagesList = function() {
    var el = document.getElementById('pbPagesList');
    if (!el) return;
    var pages = window.PB_PAGES || [];
    el.innerHTML = pages.map(function(p) {
        var active = p.page_slug === window.PB_PAGE_SLUG;
        var titleEsc = (p.page_title || '').replace(/</g, '&lt;');
        return '<div class="pb-overview-item' + (active ? ' pb-ov-selected' : '') + '" style="cursor:pointer;" onclick="pbSwitchPage(\'' + p.page_slug + '\')">' +
            '<div class="pb-ov-type-icon"><i class="fas fa-file-alt"></i></div>' +
            '<span class="pb-ov-label">' + titleEsc + '<div style="font-size:.65rem;color:var(--text-muted);font-weight:400;">/' + p.page_slug + '</div></span>' +
            (parseInt(p.is_published, 10) ? '' : '<span class="pb-ov-badge">unpublished</span>') +
            (p.page_slug !== 'homepage'
                ? '<button class="pb-ov-toggle pb-delete" title="Delete page" onclick="event.stopPropagation();pbDeletePage(' + p.id + ', \'' + titleEsc.replace(/'/g, "\\'") + '\')"><i class="fas fa-trash"></i></button>'
                : '') +
        '</div>';
    }).join('') || '<p style="font-size:.78rem;color:var(--text-muted);padding:8px;">No pages yet.</p>';
};

window.pbSwitchPage = function(slug) {
    if (slug === window.PB_PAGE_SLUG) return;
    var lc = typeof loadContent === 'function' ? loadContent : (window.parent && window.parent.loadContent);
    if (typeof lc === 'function') lc('page_builder.php?slug=' + encodeURIComponent(slug), 'Visual Page Builder');
};

window.pbAddPage = function() {
    var slugEl  = document.getElementById('pbNewPageSlug');
    var titleEl = document.getElementById('pbNewPageTitle');
    var slug  = (slugEl ? slugEl.value : '').trim();
    var title = (titleEl ? titleEl.value : '').trim();
    if (!slug) { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'warning', title: 'Enter a page slug.' }); return; }
    fetch(PB_API + 'add_page', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ page_slug: slug, page_title: title })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (!res.success) { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: res.message || 'Could not add page.' }); return; }
        if (typeof Toast !== 'undefined') Toast.fire({ icon: 'success', title: 'Page created.' });
        pbSwitchPage(res.page.page_slug);
    })
    .catch(function() { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: 'Network error.' }); });
};

window.pbDeletePage = function(id, title) {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    Swal.fire({
        title: 'Delete "' + title + '"?',
        text: 'This page will no longer be reachable. Its content is kept, not erased.',
        icon: 'warning', showCancelButton: true,
        confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d',
        confirmButtonText: 'Delete', cancelButtonText: 'Cancel',
        background: dark ? '#2c3034' : '#fff', color: dark ? '#f8f9fa' : '#212529'
    }).then(function(r) {
        if (!r.isConfirmed) return;
        fetch(PB_API + 'delete_page', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: id })
        })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (!res.success) { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: res.message || 'Delete failed.' }); return; }
            if (typeof Toast !== 'undefined') Toast.fire({ icon: 'success', title: 'Page deleted.' });
            var wasActive = false;
            window.PB_PAGES = (window.PB_PAGES || []).filter(function(p) {
                if (p.id === id) { if (p.page_slug === window.PB_PAGE_SLUG) wasActive = true; return false; }
                return true;
            });
            if (wasActive) { pbSwitchPage('homepage'); } else { pbRenderPagesList(); }
        })
        .catch(function() { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: 'Network error.' }); });
    });
};

// ════════════════════════════════════════════════════════════
//  CMS-3 — SITE TAB (nav + footer)
// ════════════════════════════════════════════════════════════
var _pbNavItems   = null; // working copy of window.PB_SITE_NAV.items
var _pbFooterCols = null; // working copy of window.PB_SITE_FOOTER.columns
var _pbNavSortable = null;

function pbEnsureSiteState() {
    if (_pbNavItems === null) {
        _pbNavItems = (window.PB_SITE_NAV && window.PB_SITE_NAV.items) ? window.PB_SITE_NAV.items.slice() : [];
    }
    if (_pbFooterCols === null) {
        _pbFooterCols = (window.PB_SITE_FOOTER && window.PB_SITE_FOOTER.columns) ? JSON.parse(JSON.stringify(window.PB_SITE_FOOTER.columns)) : [];
    }
}

window.pbRenderSiteTab = function() {
    pbEnsureSiteState();

    var brandEl = document.getElementById('pbFooterBrandText');
    var emailEl = document.getElementById('pbFooterContactEmail');
    var copyEl  = document.getElementById('pbFooterCopyright');
    if (brandEl && !brandEl.dataset.pbInit) {
        brandEl.value = (window.PB_SITE_FOOTER && window.PB_SITE_FOOTER.brand_text) || '';
        brandEl.dataset.pbInit = '1';
    }
    if (emailEl && !emailEl.dataset.pbInit) {
        emailEl.value = (window.PB_SITE_FOOTER && window.PB_SITE_FOOTER.contact_email) || '';
        emailEl.dataset.pbInit = '1';
    }
    if (copyEl && !copyEl.dataset.pbInit) {
        copyEl.value = (window.PB_SITE_FOOTER && window.PB_SITE_FOOTER.copyright_text) || '';
        copyEl.dataset.pbInit = '1';
    }

    pbRenderNavItems();
    pbRenderFooterColumns();
};

// ── Logo picker — reuses the existing Media-tab picker flow as-is ──
window.pbPickLogo = function() {
    pbOpenMediaPicker({
        folder: 'general',
        callback: function(src, alt) {
            if (!window.PB_SITE_NAV) window.PB_SITE_NAV = { logo_media_id: null, logo_src: '', items: [] };
            window.PB_SITE_NAV.logo_src = src;
            var img = document.getElementById('pbNavLogoPreview');
            if (img) { img.src = src; img.style.display = ''; }
        }
    });
};

// ── Nav items repeater ──
function pbNavRowHtml(item, idx) {
    // Every onXXX="..." attribute below uses &quot; for the JS string-literal
    // arguments it needs (e.g. &quot;label&quot;) — browsers HTML-decode an
    // attribute value before parsing it as JS, so onclick="f(&quot;x&quot;)"
    // runs as f("x"). This lets every template piece here stay a single-quoted
    // JS string with zero nested-quote escaping to get wrong.
    var isPage = item.link_type === 'page';
    var pageOptions = (window.PB_PAGES || []).map(function(p) {
        return '<option value="' + p.page_slug + '"' + (item.page_slug === p.page_slug ? ' selected' : '') + '>' + p.page_title + '</option>';
    }).join('');
    var labelEsc = (item.label || '').replace(/"/g, '&quot;');
    var urlEsc   = (item.url   || '').replace(/"/g, '&quot;');
    return '<div class="pb-sub-card" data-idx="' + idx + '" style="flex-direction:column;align-items:stretch;gap:8px;">' +
        '<div class="pb-nav-head">' +
            '<i class="fas fa-grip-vertical pb-drag-handle"></i>' +
            '<input type="text" class="pb-input" placeholder="Label" value="' + labelEsc + '" oninput="pbNavUpdateField(' + idx + ', &quot;label&quot;, this.value)" style="font-size:.78rem;padding:6px 8px;">' +
            '<button class="pb-sub-remove" onclick="pbRemoveNavItem(' + idx + ')" title="Remove item"><i class="fas fa-times"></i></button>' +
        '</div>' +
        '<div class="pb-seg">' +
            '<button type="button" class="' + (isPage ? 'active' : '') + '" onclick="pbNavUpdateField(' + idx + ', &quot;link_type&quot;, &quot;page&quot;)">Page</button>' +
            '<button type="button" class="' + (!isPage ? 'active' : '') + '" onclick="pbNavUpdateField(' + idx + ', &quot;link_type&quot;, &quot;url&quot;)">URL</button>' +
        '</div>' +
        (isPage
            ? '<select class="pb-select" style="font-size:.76rem;padding:5px 8px;" onchange="pbNavUpdateField(' + idx + ', &quot;page_slug&quot;, this.value)">' + pageOptions + '</select>'
            : '<input type="text" class="pb-input" placeholder="https:// or #anchor" value="' + urlEsc + '" oninput="pbNavUpdateField(' + idx + ', &quot;url&quot;, this.value)" style="font-size:.76rem;padding:5px 8px;">') +
        '<label class="pb-switch-row">' +
            '<span class="pb-switch-label">Published</span>' +
            '<span class="pb-switch"><input type="checkbox" ' + (item.is_published ? 'checked' : '') + ' onchange="pbNavUpdateField(' + idx + ', &quot;is_published&quot;, this.checked)"><span class="pb-switch-slider"></span></span>' +
        '</label>' +
    '</div>';
}

function pbRenderNavItems() {
    var el = document.getElementById('pbNavItemsList');
    if (!el) return;
    el.innerHTML = _pbNavItems.map(pbNavRowHtml).join('') || '<p style="font-size:.76rem;color:var(--text-muted);">No nav items yet.</p>';
    if (typeof Sortable !== 'undefined') {
        if (_pbNavSortable) _pbNavSortable.destroy();
        _pbNavSortable = Sortable.create(el, {
            handle: '.pb-drag-handle', animation: 150,
            onEnd: function() {
                var newOrder = [];
                el.querySelectorAll('[data-idx]').forEach(function(row) {
                    newOrder.push(_pbNavItems[parseInt(row.dataset.idx, 10)]);
                });
                _pbNavItems = newOrder;
                pbRenderNavItems(); // re-render so data-idx stays in sync with the new order
            }
        });
    }
}

window.pbNavUpdateField = function(idx, field, value) {
    if (!_pbNavItems[idx]) return;
    _pbNavItems[idx][field] = value;
    if (field === 'link_type') pbRenderNavItems(); // swap page-select <-> url-input
};

window.pbRemoveNavItem = function(idx) {
    _pbNavItems.splice(idx, 1);
    pbRenderNavItems();
};

window.pbAddNavItem = function() {
    pbEnsureSiteState();
    _pbNavItems.push({ label: 'New Link', link_type: 'page', page_slug: 'homepage', url: '', is_published: true });
    pbRenderNavItems();
};

window.pbSaveNav = function() {
    var items = _pbNavItems.map(function(it, i) {
        return {
            label: it.label || '',
            link_type: it.link_type === 'page' ? 'page' : 'url',
            page_slug: it.page_slug || 'homepage',
            url: it.url || '',
            display_order: (i + 1) * 10,
            is_published: it.is_published ? 1 : 0
        };
    });
    var payload = {
        logo_media_id: (window.PB_SITE_NAV && window.PB_SITE_NAV.logo_media_id) || null,
        logo_src: (window.PB_SITE_NAV && window.PB_SITE_NAV.logo_src) || '',
        items: items
    };
    fetch(PB_API + 'save_site_section', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ block_type: 'navigation', block_data: payload })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (!res.success) { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: res.message || 'Save failed.' }); return; }
        window.PB_SITE_NAV = payload;
        if (typeof Toast !== 'undefined') Toast.fire({ icon: 'success', title: 'Nav saved and live.' });
    })
    .catch(function() { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: 'Network error.' }); });
};

// ── Footer columns repeater ──
function pbFooterLinkRowHtml(colIdx, link, linkIdx) {
    var isPage = link.link_type === 'page';
    var pageOptions = (window.PB_PAGES || []).map(function(p) {
        return '<option value="' + p.page_slug + '"' + (link.page_slug === p.page_slug ? ' selected' : '') + '>' + p.page_title + '</option>';
    }).join('');
    var labelEsc = (link.label || '').replace(/"/g, '&quot;');
    var urlEsc   = (link.url   || '').replace(/"/g, '&quot;');
    return '<div class="pb-footer-link-row">' +
        '<div class="pb-nav-head">' +
            '<input type="text" class="pb-input" placeholder="Label" value="' + labelEsc + '" oninput="pbFooterLinkUpdate(' + colIdx + ',' + linkIdx + ', &quot;label&quot;, this.value)" style="font-size:.74rem;padding:5px 7px;">' +
            '<button class="pb-sub-remove" onclick="pbFooterLinkRemove(' + colIdx + ',' + linkIdx + ')" title="Remove link"><i class="fas fa-times"></i></button>' +
        '</div>' +
        '<div class="pb-seg" style="margin-top:5px;">' +
            '<button type="button" class="' + (!isPage ? 'active' : '') + '" onclick="pbFooterLinkTypeChange(' + colIdx + ',' + linkIdx + ', &quot;url&quot;)">URL</button>' +
            '<button type="button" class="' + (isPage ? 'active' : '') + '" onclick="pbFooterLinkTypeChange(' + colIdx + ',' + linkIdx + ', &quot;page&quot;)">Page</button>' +
        '</div>' +
        (isPage
            ? '<select class="pb-select" style="font-size:.72rem;padding:5px 7px;margin-top:5px;" onchange="pbFooterLinkUpdate(' + colIdx + ',' + linkIdx + ', &quot;page_slug&quot;, this.value)">' + pageOptions + '</select>'
            : '<input type="text" class="pb-input" placeholder="URL (blank = plain text)" value="' + urlEsc + '" oninput="pbFooterLinkUpdate(' + colIdx + ',' + linkIdx + ', &quot;url&quot;, this.value)" style="font-size:.72rem;padding:5px 7px;margin-top:5px;">') +
    '</div>';
}

function pbFooterColHtml(col, colIdx) {
    var links = col.links || [];
    var titleEsc = (col.title || '').replace(/"/g, '&quot;');
    return '<div class="pb-sub-card" style="flex-direction:column;align-items:stretch;">' +
        '<div style="display:flex;gap:6px;align-items:center;margin-bottom:6px;">' +
            '<input type="text" class="pb-input" placeholder="Column title" value="' + titleEsc + '" oninput="pbFooterColUpdate(' + colIdx + ', this.value)" style="font-size:.78rem;padding:6px 8px;flex:1;">' +
            '<button class="pb-sub-remove" onclick="pbFooterColRemove(' + colIdx + ')"><i class="fas fa-trash"></i></button>' +
        '</div>' +
        '<div id="pbFooterLinks' + colIdx + '">' + links.map(function(l, i) { return pbFooterLinkRowHtml(colIdx, l, i); }).join('') + '</div>' +
        '<button class="pb-sub-add-btn" style="margin-top:4px;padding:5px 8px;font-size:.72rem;" onclick="pbFooterLinkAdd(' + colIdx + ')"><i class="fas fa-plus"></i> Add Link</button>' +
    '</div>';
}

function pbRenderFooterColumns() {
    var el = document.getElementById('pbFooterColumnsList');
    if (!el) return;
    el.innerHTML = _pbFooterCols.map(pbFooterColHtml).join('') || '<p style="font-size:.76rem;color:var(--text-muted);">No footer columns yet.</p>';
}

window.pbFooterColUpdate = function(colIdx, val) { if (_pbFooterCols[colIdx]) _pbFooterCols[colIdx].title = val; };
window.pbFooterColRemove = function(colIdx) { _pbFooterCols.splice(colIdx, 1); pbRenderFooterColumns(); };
window.pbAddFooterColumn = function() { pbEnsureSiteState(); _pbFooterCols.push({ title: 'New Column', links: [] }); pbRenderFooterColumns(); };
window.pbFooterLinkUpdate = function(colIdx, linkIdx, field, val) { if (_pbFooterCols[colIdx] && _pbFooterCols[colIdx].links[linkIdx]) _pbFooterCols[colIdx].links[linkIdx][field] = val; };
window.pbFooterLinkTypeChange = function(colIdx, linkIdx, val) {
    if (_pbFooterCols[colIdx] && _pbFooterCols[colIdx].links[linkIdx]) _pbFooterCols[colIdx].links[linkIdx].link_type = val;
    pbRenderFooterColumns();
};
window.pbFooterLinkRemove = function(colIdx, linkIdx) { _pbFooterCols[colIdx].links.splice(linkIdx, 1); pbRenderFooterColumns(); };
window.pbFooterLinkAdd = function(colIdx) {
    if (!_pbFooterCols[colIdx].links) _pbFooterCols[colIdx].links = [];
    _pbFooterCols[colIdx].links.push({ label: 'New Link', link_type: 'url', page_slug: 'homepage', url: '' });
    pbRenderFooterColumns();
};

window.pbSaveFooter = function() {
    var brandEl = document.getElementById('pbFooterBrandText');
    var emailEl = document.getElementById('pbFooterContactEmail');
    var copyEl  = document.getElementById('pbFooterCopyright');
    var payload = {
        brand_text: brandEl ? brandEl.value : '',
        contact_email: emailEl ? emailEl.value : '',
        copyright_text: copyEl ? copyEl.value : '',
        columns: _pbFooterCols
    };
    fetch(PB_API + 'save_site_section', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ block_type: 'footer', block_data: payload })
    })
    .then(function(r) { return r.json(); })
    .then(function(res) {
        if (!res.success) { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: res.message || 'Save failed.' }); return; }
        window.PB_SITE_FOOTER = payload;
        if (typeof Toast !== 'undefined') Toast.fire({ icon: 'success', title: 'Footer saved and live.' });
    })
    .catch(function() { if (typeof Toast !== 'undefined') Toast.fire({ icon: 'error', title: 'Network error.' }); });
};

})();
</script>

<?php
// ── PHP helper: section summary for canvas cards ──────────
function pbSummary(string $type, array $d): string {
    switch ($type) {
        case 'hero':       return ($d['headline'] ?? '') ?: 'Hero section';
        case 'stats':
            $items = $d['items'] ?? [];
            return implode(' · ', array_map(fn($i) => ($i['value']??'').($i['suffix']??'').' '.($i['label']??''), $items));
        case 'text_image': return ($d['eyebrow'] ?? '') . ' — ' . mb_substr(strip_tags($d['body'] ?? ''), 0, 60);
        case 'quote':      return '"' . mb_substr(strip_tags($d['text'] ?? ''), 0, 70) . '…"';
        case 'features':   $cards = $d['cards'] ?? []; return count($cards) . ' card' . (count($cards) !== 1 ? 's' : '') . ' — ' . ($d['eyebrow'] ?? '');
        case 'gallery':    $imgs = $d['images'] ?? []; return ($d['heading'] ?? '') . ' · ' . count($imgs) . ' image' . (count($imgs) !== 1 ? 's' : '');
        case 'location':   return ($d['address'] ?? '') ?: 'Location block';
        case 'spacer':     return 'Height: ' . ($d['height_px'] ?? 40) . 'px';
        default:           return $type;
    }
}
?>