/**
 * pb_edit.js — JC Fitness Page Builder inline editor
 * Sprint 3b.5: Inline "+" add-section buttons between/after canvas sections
 */
(function () {
'use strict';

// ══════════════════════════════════════════════════════════
//  CONFIG
// ══════════════════════════════════════════════════════════
var PB_BLOCKS = {
    hero: {
        fields: {
            headline:'text', subtext:'richtext', bg_image:'image',
            badge_text:'text', cta_primary_label:'text', cta_secondary_label:'text'
        },
        repeaters: { items: { value:'text', suffix:'text', label:'text' } },
        folder: 'hero'
    },
    quote:  { fields: { text:'richtext', cite:'text' }, folder:'general' },
    stats:  { fields:{}, repeaters:{ items:{ value:'text', suffix:'text', label:'text' } }, folder:'general' },
    text_image: {
        fields:{ eyebrow:'text', heading:'richtext', body:'richtext', image:'image', image_badge:'text' },
        folder:'general'
    },
    features: {
        fields:{ eyebrow:'text' },
        repeaters:{ cards:{ icon:'icon', title:'text', body:'text' } },
        folder:'general'
    },
    gallery: {
        fields:{ eyebrow:'text', heading:'text', cta_label:'text', cta_url:'text' },
        repeaters:{ images:{ src:'image', alt:'text', label:'text' } },
        maxItems:{ images:12 },
        folder:'gallery'
    },
    location: {
        fields:{ eyebrow:'text', heading:'text', address:'text', phone:'text',
                 hours:'text', map_embed:'url', directions_url:'text' },
        folder:'general'
    },
    spacer: { fields:{ height_px:'drag-resize' }, folder:null },
    pricing: {
        fields:{ eyebrow:'text', heading:'text' },
        repeaters:{ tiers:{ name:'text', price:'text', period:'text', cta_label:'text', is_featured:'flag' } },
        nestedRepeaters:{ tiers:'features' },
        minItems:{ tiers:2 }, maxItems:{ tiers:4 },
        folder:null
    }
};

// ══════════════════════════════════════════════════════════
//  STATE
// ══════════════════════════════════════════════════════════
var _undoStack   = [];
var _redoStack   = [];
var MAX_UNDO     = 200; // per-section baselines sit at the bottom — keep room above them
// Unified undo timeline — markers ('ff' | 'sec') so Ctrl+Z undoes the most recent
// action regardless of which subsystem produced it.
var _history     = [];
var _historyRedo = [];
var _inputTimers = {};
var _dropLineEl  = null;
var _dropTargetId = null;
var _isDragOver  = false;
var _sectionSortable = null;

// ── Sprint 3b.5 — inline "+" add-section buttons ──
var _gapObserver    = null;
var _gapInjectTimer = null;

// ══════════════════════════════════════════════════════════
//  postMessage helper
// ══════════════════════════════════════════════════════════
function toParent(msg) {
    try { if (window.parent && window.parent !== window) window.parent.postMessage(msg, '*'); }
    catch(e) {}
}

// ══════════════════════════════════════════════════════════
//  MOUSE-UP SAFETY NET
// ══════════════════════════════════════════════════════════
// Several drag/resize/rotate/pan interactions further down (freeform move
// + 8-handle resize + rotate + marquee + group-drag, the image-resize
// handle, the spacer height handle, the transformations focal-point pan)
// each track "currently dragging X" in a plain variable that's set on
// mousedown and only cleared by that same feature's own mouseup handler.
// If the mouse button is released while the cursor is outside this
// iframe's document — e.g. over the parent page_builder.php sidebar or
// topbar, which sits immediately next to the canvas and is an easy place
// to end a drag by accident — that mouseup never reaches us, so the state
// stays stuck. The very next mousemove over the canvas, even with no
// button held, then gets misread as a continuation of the drag, visibly
// snapping/resizing/panning the element with no click involved.
// Registered here, first, this runs before every other mousemove listener
// added later in the file (same-target DOM listeners fire in registration
// order) and synthesizes the missed mouseup the instant it notices the
// button is no longer down, so each feature's own cleanup/commit logic
// runs exactly as if the drag had ended normally. It's a no-op the rest of
// the time: every mouseup handler below either isn't attached until its
// own drag starts, or already guards itself with "if (!x) return" for the
// idle case, so dispatching one while nothing is being dragged does nothing.
document.addEventListener('mousemove', function(e) {
    if (e.buttons === 0) document.dispatchEvent(new MouseEvent('mouseup'));
});

// ══════════════════════════════════════════════════════════
//  HEIGHT SYNC
// ══════════════════════════════════════════════════════════
function syncHeight() {
    toParent({ type:'pb_height', height: document.documentElement.scrollHeight });
}
if (window.ResizeObserver) new ResizeObserver(syncHeight).observe(document.documentElement);
window.addEventListener('load', syncHeight);

// ══════════════════════════════════════════════════════════
//  COLLECT block_data
// ══════════════════════════════════════════════════════════
function parseImgWidthPercent(el) {
    if (!el.style.width || el.style.width.indexOf('%') === -1) return null;
    var v = parseFloat(el.style.width);
    return isNaN(v) ? null : v;
}

function collectImageFieldValue(el) {
    return {
        src:   el.getAttribute('src') || '',
        alt:   el.getAttribute('alt') || '',
        width: parseImgWidthPercent(el)
    };
}

// ── Text styles of section fields ──
// Every text of a pre-made section takes the same styling as Freeform text
// (font, size, color, bold/italic/underline, alignment). A field keeps its
// style as JSON in data-pb-style; collectBlockData() saves it in block_data
// (_styles[field] for top-level fields, item._styles[field] in repeaters)
// and index.php (pbTextStyleCss) draws it on the live site.
var PB_FONTS = {   // keep in step with PB_FONT_STACKS in page_builder_functions.php
    heading:   'var(--ff-disp), sans-serif',
    body:      'var(--ff-body), sans-serif',
    serif:     'Georgia, "Times New Roman", serif',
    sans:      'system-ui, -apple-system, Arial, sans-serif',
    mono:      '"Courier New", monospace',
    verdana:   'Verdana, Geneva, sans-serif',
    trebuchet: '"Trebuchet MS", Helvetica, sans-serif',
    palatino:  '"Palatino Linotype", Palatino, serif',
    impact:    'Impact, Haettenschweiler, sans-serif',
    comic:     '"Comic Sans MS", "Comic Sans", cursive'
};

// Sizes from 28px up shrink with the screen (never below 55%) — same formula
// as pbTextStyleCss() in PHP, so the canvas shows what the live site does.
function pbFontSizeCss(px) {
    px = parseFloat(px);
    if (!px) return '';
    if (px < 28) return px + 'px';
    return 'clamp(' + (Math.round(px * 5.5) / 10) + 'px,' + (Math.round(px / 12 * 1000) / 1000) + 'vw,' + px + 'px)';
}

function pbTextCss(ts) {
    ts = ts || {};
    var css = '';
    if (ts.font_family && PB_FONTS[ts.font_family]) css += 'font-family:' + PB_FONTS[ts.font_family] + ';';
    if (ts.font_size)       css += 'font-size:' + pbFontSizeCss(ts.font_size) + ';';
    if (ts.font_weight)     css += 'font-weight:' + ts.font_weight + ';';
    if (ts.font_style)      css += 'font-style:' + ts.font_style + ';';
    if (ts.text_decoration) css += 'text-decoration:' + ts.text_decoration + ';';
    if (ts.color)           css += 'color:' + ts.color + ';';
    if (ts.text_align)      css += 'text-align:' + ts.text_align + ';';
    if (ts.text_transform)  css += 'text-transform:' + ts.text_transform + ';';
    if (ts.letter_spacing !== undefined && ts.letter_spacing !== '') css += 'letter-spacing:' + parseFloat(ts.letter_spacing) + 'px;';
    if (ts.line_height)     css += 'line-height:' + ts.line_height + ';';
    return css;
}

function pbFieldStyleOf(el) {
    var raw = el.getAttribute('data-pb-style');
    if (!raw) return null;
    try { var o = JSON.parse(raw); return (o && typeof o === 'object' && Object.keys(o).length) ? o : null; }
    catch (e) { return null; }
}

// The element's own inline CSS (from the page), kept under any field style.
function pbFieldBaseCss(el) {
    if (!el.hasAttribute('data-pb-base-style')) {
        // first restyle of an element with no saved style: what it has now is its own
        el.setAttribute('data-pb-base-style', el.hasAttribute('data-pb-style') ? '' : (el.getAttribute('style') || ''));
    }
    var b = (el.getAttribute('data-pb-base-style') || '').trim();
    return (b && b.slice(-1) !== ';') ? b + ';' : b;
}

function applyFieldStyle(el, ts) {
    var has = ts && Object.keys(ts).length;
    var css = pbFieldBaseCss(el) + (has ? pbTextCss(ts) : '');
    if (css) el.setAttribute('style', css); else el.removeAttribute('style');
    if (has) el.setAttribute('data-pb-style', JSON.stringify(ts)); else el.removeAttribute('data-pb-style');
}

// Text of a field: rich keeps its HTML; multi-line (the address) keeps line breaks.
function pbFieldText(el) {
    if (el.dataset.pbRichtext) return el.innerHTML.trim();
    if (!el.dataset.pbMultiline) return el.textContent.trim();
    var out = '';
    (function walk(n) {
        n.childNodes.forEach(function(c) {
            if (c.nodeType === 3) out += c.nodeValue.replace(/\s+/g, ' ');
            else if (c.nodeName === 'BR') out += '\n';
            else if (c.nodeType === 1) {
                if (/^(DIV|P|LI)$/.test(c.nodeName) && out && out.slice(-1) !== '\n') out += '\n';
                walk(c);
            }
        });
    })(el);
    return out.replace(/ /g, ' ').replace(/ *\n */g, '\n').replace(/\n{3,}/g, '\n\n').trim();
}

function pbSetFieldText(el, val) {
    if (el.dataset.pbRichtext) { el.innerHTML = val; return; }
    if (!el.dataset.pbMultiline) { el.textContent = val; return; }
    el.textContent = '';
    String(val == null ? '' : val).split('\n').forEach(function(line, i) {
        if (i) el.appendChild(document.createElement('br'));
        el.appendChild(document.createTextNode(line));
    });
}

// Top-level text fields of a section: not inside a repeater, not the map's
// click catcher or the spacer's body (those carry data-pb-field for clicks).
function pbTopFields(sectionId) {
    return Array.prototype.filter.call(
        document.querySelectorAll('[data-pb-section="'+sectionId+'"][data-pb-field]'),
        function(el) {
            return !el.closest('[data-pb-repeater]:not(.pb-add-item)') &&
                   !el.classList.contains('pb-map-click-overlay') &&
                   !el.classList.contains('pb-spacer-body');
        });
}

function collectBlockData(sectionId, blockType) {
    var data = {};
    var styles = {};

    // Repeater item fields used to be read here too, so the LAST item's
    // title/label/src landed as stray top-level keys — and undo then wrote
    // them into the FIRST item. They're collected per item below.
    pbTopFields(sectionId).forEach(function(el) {
        var field = el.dataset.pbField;
        if (el.tagName === 'IMG') { data[field] = collectImageFieldValue(el); return; }
        if (el.tagName === 'IFRAME') { data[field] = el.getAttribute('src') || ''; return; } // the map
        data[field] = pbFieldText(el);
        var st = pbFieldStyleOf(el);
        if (st) styles[field] = st;
    });
    data._styles = styles;   // always sent, so clearing the last style saves too

    document.querySelectorAll('[data-pb-repeater][data-pb-section="'+sectionId+'"]:not(.pb-add-item)').forEach(function(container) {
        if (container.dataset.pbNested === 'true') return;

        var key = container.dataset.pbRepeater;
        var items = [];
        container.querySelectorAll(':scope > [data-pb-index]').forEach(function(itemEl) {
            var item = {}, itemStyles = {};
            var iconWrap = itemEl.querySelector('[data-pb-icon-picker][data-pb-current-icon]');
            if (iconWrap) item['icon'] = iconWrap.dataset.pbCurrentIcon || 'star';
            itemEl.querySelectorAll('[data-pb-field]').forEach(function(f) {
                if (f.dataset.pbField === 'icon') return;
                if (f.closest('[data-pb-nested="true"]')) return;
                if (f.tagName === 'IMG') {
                    item[f.dataset.pbField] = f.getAttribute('src') || '';
                    var w = parseImgWidthPercent(f);
                    if (w !== null) item.width = w;
                    return;
                }
                item[f.dataset.pbField] = f.textContent.trim();
                var fst = pbFieldStyleOf(f);
                if (fst) itemStyles[f.dataset.pbField] = fst;
            });
            if (Object.keys(itemStyles).length) item._styles = itemStyles;
            var flagEl = itemEl.querySelector('[data-pb-flag]');
            if (flagEl) item[flagEl.dataset.pbFlag] = flagEl.classList.contains('pb-flag-on');
            var nestedContainer = itemEl.querySelector(':scope > [data-pb-nested="true"]');
            if (nestedContainer) {
                var nestedKey = nestedContainer.dataset.pbRepeater;
                var nestedItems = [];
                nestedContainer.querySelectorAll(':scope > [data-pb-index]').forEach(function(nEl) {
                    var nItem = {}, nStyles = {};
                    nEl.querySelectorAll('[data-pb-field]').forEach(function(nf) {
                        // nested photos (News & Updates post photos) save their src
                        nItem[nf.dataset.pbField] = nf.tagName === 'IMG' ? (nf.getAttribute('src') || '') : nf.textContent.trim();
                        var nst = nf.tagName === 'IMG' ? null : pbFieldStyleOf(nf);
                        if (nst) nStyles[nf.dataset.pbField] = nst;
                    });
                    if (Object.keys(nStyles).length) nItem._styles = nStyles;
                    nestedItems.push(nItem);
                });
                item[nestedKey] = nestedItems;
            }
            items.push(item);
        });
        data[key] = items;
    });

    // The section itself: its background, and values the canvas keeps outside
    // text fields (a save replaces the whole block_data, so they must be sent).
    var secEl = document.querySelector('[data-pb-section-id="'+sectionId+'"]');
    if (secEl) {
        data._section = pbSectionStyle(secEl);
        var secType = secEl.dataset.pbSectionType;
        if (secType === 'freeform') data.canvas_height = parseInt(secEl.dataset.pbCanvasHeight, 10) || 400;
        if (secType === 'spacer')   data.height_px = parseInt(secEl.style.height, 10) || secEl.offsetHeight || 40;
    }

    return data;
}

// ══════════════════════════════════════════════════════════
//  BUILD + SEND change message
// ══════════════════════════════════════════════════════════
function buildMsg(sectionId, blockType) {
    return {
        type:          'pb_change',
        section_id:    parseInt(sectionId),
        block_type:    blockType,
        block_data:    collectBlockData(sectionId, blockType),
        page_slug:     window.PB_SLUG || 'homepage',
        display_order: 999,
        is_active:     1
    };
}

function pushChange(sectionId, blockType, ms) {
    var key = 'sec_' + sectionId;
    clearTimeout(_inputTimers[key]);
    _inputTimers[key] = setTimeout(function() {
        var msg = buildMsg(sectionId, blockType);
        pushUndo(msg);
        toParent(msg);
    }, ms || 400);
}
// Inline builder controls rendered by index.php (Transformations "Spacing",
// News & Updates "Show 3 / 6") save through this; they call window.pushChange.
window.pushChange = pushChange;

function sendNow(sectionId, blockType) {
    clearTimeout(_inputTimers['sec_' + sectionId]);
    var msg = buildMsg(sectionId, blockType);
    pushUndo(msg);
    toParent(msg);
}

// ══════════════════════════════════════════════════════════
//  UNDO / REDO
// ══════════════════════════════════════════════════════════
function pushUndo(snapshot) {
    var wasBaseline = (_undoStack.length === 0); // first push = baseline, nothing to undo yet
    _undoStack.push(JSON.parse(JSON.stringify(snapshot)));
    if (_undoStack.length > MAX_UNDO) _undoStack.shift();
    _redoStack = [];
    if (!wasBaseline) { _history.push('sec'); _historyRedo = []; }
    toParent({ type:'pb_undo_state', canUndo:_history.length > 0, canRedo:false });
}

function restoreImageElement(el, val) {
    if (val && typeof val === 'object') {
        if (val.src) { el.src = val.src; el.alt = val.alt || ''; }
        if (val.width) { el.style.width = val.width + '%'; el.style.height = 'auto'; }
        else { el.style.removeProperty('width'); el.style.removeProperty('height'); }
    } else if (typeof val === 'string' && val) {
        el.src = val;
        el.style.removeProperty('width');
        el.style.removeProperty('height');
    }
}

// Restore an icon field the way the icon picker does (swap SVG + data attr),
// instead of wiping it with textContent (which caused the icon corruption).
function restoreIconField(wrap, key) {
    key = key || 'star';
    wrap.dataset.pbCurrentIcon = key;
    var svg = wrap.querySelector('[data-pb-icon-svg]');
    if (svg) svg.innerHTML = (PB_ICON_SVGS[key] || PB_ICON_SVGS['star']);
}

function applySnapshot(snapshot) {
    if (!snapshot) return;
    var sid = snapshot.section_id;
    var bd  = snapshot.block_data;
    if (!bd) return;
    var styles = bd._styles || {};

    // top-level fields: text, images, icons and their text styles
    pbTopFields(sid).forEach(function(el) {
        if (el.tagName === 'IFRAME') return;   // the map changes only through its own picker
        var field = el.dataset.pbField, val = bd[field];
        if (val !== undefined && !Array.isArray(val)) {
            if (el.tagName === 'IMG') restoreImageElement(el, val);
            else if (el.hasAttribute('data-pb-icon-picker')) restoreIconField(el, val);
            else pbSetFieldText(el, val);
        }
        if (el.tagName !== 'IMG' && (styles[field] || el.hasAttribute('data-pb-style'))) applyFieldStyle(el, styles[field] || null);
    });

    // the section itself: background, spacer height
    var secEl = document.querySelector('[data-pb-section-id="'+sid+'"]');
    if (secEl) {
        var bg = (bd._section && bd._section.bg) || '';
        if (bg !== (pbSectionStyle(secEl).bg || '')) {
            if (bg) { secEl.setAttribute('data-pb-sec-style', JSON.stringify({ bg: bg })); secEl.style.background = bg; }
            else    { secEl.removeAttribute('data-pb-sec-style'); secEl.style.removeProperty('background'); }
        }
        if (secEl.dataset.pbSectionType === 'spacer' && bd.height_px) applySpacerHeight(secEl, parseInt(bd.height_px, 10));
    }

    Object.keys(bd).forEach(function(key) {
        if (!Array.isArray(bd[key])) return;
        var container = document.querySelector('[data-pb-repeater="'+key+'"][data-pb-section="'+sid+'"]:not(.pb-add-item)');
        if (!container) return;

        if (container.dataset.pbNestable === 'true') {
            rebuildTiersFromData(container, bd[key], sid);
            return;
        }

        // direct items only — a post's photos also carry data-pb-index
        container.querySelectorAll(':scope > [data-pb-index]').forEach(function(itemEl, i) {
            var itemData = bd[key][i];
            if (!itemData) return;
            var iStyles = itemData._styles || {};
            itemEl.querySelectorAll('[data-pb-field]').forEach(function(f) {
                if (f.closest('[data-pb-nested="true"]')) return;
                var name = f.dataset.pbField, v = itemData[name];
                if (v !== undefined) {
                    if (f.tagName === 'IMG') {
                        if (typeof v === 'string' && v) f.src = v;
                        if (itemData.width) { f.style.width = itemData.width + '%'; f.style.height = 'auto'; }
                        else { f.style.removeProperty('width'); f.style.removeProperty('height'); }
                        return;
                    }
                    if (f.hasAttribute('data-pb-icon-picker')) { restoreIconField(f, v); return; }
                    f.textContent = v;
                }
                if (f.tagName !== 'IMG' && (iStyles[name] || f.hasAttribute('data-pb-style'))) applyFieldStyle(f, iStyles[name] || null);
            });
        });
    });

    toParent(snapshot);
}

// Re-apply saved text styles to a repeater item drawn from data (pricing plans
// rebuilt by undo), including its nested rows (the plan's feature list).
function pbApplyItemStyles(itemEl, data) {
    var st = (data && data._styles) || {};
    Object.keys(st).forEach(function(f) {
        itemEl.querySelectorAll('[data-pb-field="'+f+'"]').forEach(function(el) {
            if (!el.closest('[data-pb-nested="true"]')) applyFieldStyle(el, st[f]);
        });
    });
    var nested = itemEl.querySelector(':scope > [data-pb-nested="true"]');
    var rows = nested && data ? data[nested.dataset.pbRepeater] : null;
    if (!Array.isArray(rows)) return;
    nested.querySelectorAll(':scope > [data-pb-index]').forEach(function(row, i) {
        var rs = (rows[i] && rows[i]._styles) || {};
        Object.keys(rs).forEach(function(f) {
            var el = row.querySelector('[data-pb-field="'+f+'"]');
            if (el) applyFieldStyle(el, rs[f]);
        });
    });
}

function rebuildTiersFromData(container, tiersData, sid) {
    container.innerHTML = '';
    (tiersData || []).forEach(function(tierData) {
        var item = cloneDefaultItem(container, tierData, 'pricing', sid, 'tiers');
        if (!item) return;
        container.appendChild(item);
        pbApplyItemStyles(item, tierData);
    });
    reindexRepeater(container);
    wireEditableFields();
    // (no wireNestedFeatureRepeaters() here — its listeners are document-level
    // and already bound; calling it again doubled every "Add Feature" click)
    withSortable(function() {
        attachSortable(container, sid, 'pricing');
        container.querySelectorAll('[data-pb-nested="true"]').forEach(function(nc) {
            attachSortable(nc, sid, 'pricing');
        });
    });
}

function doUndo() {                       // returns true if it handled an undo — see unifiedUndo()
    if (_undoStack.length < 2) return false;
    // Go back to the previous state of the SAME section. The stack holds every
    // section's snapshots in one list (each section's baseline from init()
    // first), so the entry just below can belong to another section — applying
    // that one left the edited section unchanged and re-saved a different one.
    var current = _undoStack[_undoStack.length - 1], prev = null;
    for (var i = _undoStack.length - 2; i >= 0; i--) {
        if (_undoStack[i].section_id === current.section_id) { prev = _undoStack[i]; break; }
    }
    if (!prev) return false;
    _undoStack.pop();
    _redoStack.push(current);
    applySnapshot(prev);
    if (window._pbSyncFieldToolbar) window._pbSyncFieldToolbar();
    toParent({ type:'pb_undo_state', canUndo:_undoStack.length > 1, canRedo:_redoStack.length > 0 });
    return true;
}

function doRedo() {                       // returns true if it handled a redo — see unifiedRedo()
    if (!_redoStack.length) return false;
    var next = _redoStack.pop();
    _undoStack.push(next);
    applySnapshot(next);
    if (window._pbSyncFieldToolbar) window._pbSyncFieldToolbar();
    toParent({ type:'pb_undo_state', canUndo:_undoStack.length > 1, canRedo:_redoStack.length > 0 });
    return true;
}

// ══════════════════════════════════════════════════════════
//  IMAGE CLICK
// ══════════════════════════════════════════════════════════
function wireImageFields() {
    document.querySelectorAll('[data-pb-image="true"][data-pb-section]').forEach(function(img) {
        if (img._pbImgFieldWired) return; // Sprint 26 — safe to re-call after injecting a new section
        img._pbImgFieldWired = true;
        img.style.cursor = 'pointer';
        img.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            // remembered so the picked photo lands on THIS image even when several
            // share a field + index (a News & Updates post's photo strip)
            window._pbPickTarget = img;
            var rect    = img.getBoundingClientRect();
            var sid     = img.dataset.pbSection;
            var field   = img.dataset.pbField;
            var type    = img.dataset.pbType;
            var folder  = img.dataset.pbFolder || 'general';
            var galleryIdx = img.dataset.pbGalleryIndex !== undefined
                ? parseInt(img.dataset.pbGalleryIndex) : null;
            toParent({
                type:          'pb_image_click',
                section_id:    parseInt(sid),
                block_type:    type,
                field:         field,
                folder:        folder,
                gallery_index: galleryIdx,
                rect: {
                    top:    rect.top    + window.scrollY,
                    left:   rect.left   + window.scrollX,
                    width:  rect.width,
                    height: rect.height
                }
            });
        });
    });

    document.querySelectorAll('.pb-map-click-overlay[data-pb-section]').forEach(function(overlay) {
        if (overlay._pbMapOverlayWired) return; // Sprint 26
        overlay._pbMapOverlayWired = true;
        overlay.addEventListener('click', function(e) {
            e.preventDefault();
            var rect = overlay.getBoundingClientRect();
            toParent({
                type:       'pb_map_click',
                section_id: parseInt(overlay.dataset.pbSection),
                block_type: overlay.dataset.pbType || 'location',
                field:      overlay.dataset.pbField || 'map_embed',
                rect: {
                    top:    rect.top    + window.scrollY,
                    left:   rect.left   + window.scrollX,
                    width:  rect.width,
                    height: rect.height
                }
            });
        });
    });
}

// ── F8 — Freeform undo via SNAPSHOTS (Memento pattern) ──
// After ANY freeform change we capture the full state of every freeform
// element. Ctrl+Z restores the previous snapshot — so it covers move,
// resize, text, add, delete, layer order and mobile order uniformly, with
// no per-operation gaps. (In-memory; resets on a full page reload.)
var _ffUndo = [];
var _ffRedo = [];               // F8.1 — states that were undone, available to redo
var FF_UNDO_MAX = 80;
var _ffSuspend = false; // guard: don't capture snapshots while applying one

// Read the current state of every freeform element, grouped by section.
function collectFfState() {
    var snap = {};
    document.querySelectorAll('.pb-ff-host[data-pb-ff-sid]').forEach(function(block) {
        var sid = block.getAttribute('data-pb-ff-sid');
        if (!sid) return;
        var els = [];
        block.querySelectorAll('.pb-ff-el').forEach(function(el) {
            var id = parseInt(el.dataset.pbElementId, 10);
            if (!id) return;
            var img = el.querySelector('.pb-ff-img');
            var txt = el.querySelector('.pb-ff-text');
            els.push({
                element_id:   id,
                element_type: img ? 'image' : 'text',
                pos_x:        parseInt(el.style.left, 10)   || 0,
                pos_y:        parseInt(el.style.top, 10)    || 0,
                width:        parseInt(el.style.width, 10)  || 0,
                height:       parseInt(el.style.height, 10) || 0,
                z_index:      parseInt(el.style.zIndex, 10) || 1,
                mobile_order: parseInt(el.style.order, 10)  || 1,
                content:      txt ? (txt.innerText || '').replace(/\u00a0/g, ' ') : '',
                image_src:    img ? (img.getAttribute('src') || '') : '',
                image_alt:    img ? (img.getAttribute('alt') || '') : '',
                text_style:   el.getAttribute('data-pb-text-style') || '{}'
            });
        });
        snap['sec_' + sid] = els;
    });
    return snap;
}

// Push the current state onto the undo stack (called AFTER each change).
function pushFfSnapshot() {
    if (_ffSuspend) return;
    var wasBaseline = (_ffUndo.length === 0); // first push = baseline
    _ffUndo.push(collectFfState());
    if (_ffUndo.length > FF_UNDO_MAX) _ffUndo.shift();
    _ffRedo = []; // F8.1 — a fresh change invalidates the redo history
    if (!wasBaseline) { _history.push('ff'); _historyRedo = []; }
}

// ── F6b — text styling helpers ──
function parseTextStyle(raw) {
    if (!raw) return {};
    if (typeof raw === 'object') return raw;
    try { return JSON.parse(raw) || {}; } catch (e) { return {}; }
}
function getTextStyle(el) { return parseTextStyle(el.getAttribute('data-pb-text-style')); }

// Phase 2.5 — shapes ride on the text element (content '' + shape style)
function pbIsShape(el) { return !!(el && el.querySelector('.pb-ff-text') && getTextStyle(el).shape); }
function pbShapePreset(kind) {
    if (kind === 'circle')       return { w: 120, h: 120, ts: { shape: 1, fill: '#dc3545', radius: 9999 } };
    if (kind === 'line')         return { w: 220, h: 6,   ts: { shape: 1, fill: '#111827', radius: 9999 } };
    if (kind === 'triangle')     return { w: 140, h: 124, ts: { shape: 1, fill: '#dc3545', shape_kind: 'triangle' } };
    if (kind === 'pentagon')     return { w: 130, h: 124, ts: { shape: 1, fill: '#2563eb', shape_kind: 'pentagon' } };
    if (kind === 'hexagon')      return { w: 140, h: 120, ts: { shape: 1, fill: '#16a34a', shape_kind: 'hexagon' } };
    if (kind === 'star')         return { w: 130, h: 124, ts: { shape: 1, fill: '#f59e0b', shape_kind: 'star' } };
    if (kind === 'arrow')        return { w: 170, h: 90,  ts: { shape: 1, fill: '#111827', shape_kind: 'arrow' } };
    // Sprint 21 — new shapes
    if (kind === 'diamond')      return { w: 120, h: 140, ts: { shape: 1, fill: '#7c3aed', shape_kind: 'diamond' } };
    if (kind === 'cross')        return { w: 120, h: 120, ts: { shape: 1, fill: '#dc3545', shape_kind: 'cross' } };
    if (kind === 'chevron')      return { w: 170, h: 80,  ts: { shape: 1, fill: '#0ea5e9', shape_kind: 'chevron' } };
    if (kind === 'parallelogram') return { w: 180, h: 90, ts: { shape: 1, fill: '#f97316', shape_kind: 'parallelogram' } };
    if (kind === 'badge')        return { w: 130, h: 150, ts: { shape: 1, fill: '#dc3545', shape_kind: 'badge' } };
    return { w: 180, h: 110, ts: { shape: 1, fill: '#dc3545', radius: 0 } }; // rectangle
}
// shape_kind → CSS clip-path, shared by the live editor and the SSR renderer
// (mirrored in index.php's PB_SHAPE_CLIP_PATHS). Shapes using these don't
// support radius/border — the clip-path defines the whole outline.
var PB_SHAPE_CLIP_PATHS = {
    triangle:      'polygon(50% 0%, 0% 100%, 100% 100%)',
    pentagon:      'polygon(50% 0%, 100% 38%, 82% 100%, 18% 100%, 0% 38%)',
    hexagon:       'polygon(25% 0%, 75% 0%, 100% 50%, 75% 100%, 25% 100%, 0% 50%)',
    star:          'polygon(50% 0%, 61% 35%, 98% 35%, 68% 57%, 79% 91%, 50% 70%, 21% 91%, 32% 57%, 2% 35%, 39% 35%)',
    arrow:         'polygon(0% 20%, 60% 20%, 60% 0%, 100% 50%, 60% 100%, 60% 80%, 0% 80%)',
    // Sprint 21 — new shapes
    diamond:       'polygon(50% 0%, 100% 50%, 50% 100%, 0% 50%)',
    cross:         'polygon(35% 0%,65% 0%,65% 35%,100% 35%,100% 65%,65% 65%,65% 100%,35% 100%,35% 65%,0% 65%,0% 35%,35% 35%)',
    chevron:       'polygon(0% 0%, 75% 0%, 100% 50%, 75% 100%, 0% 100%, 25% 50%)',
    parallelogram: 'polygon(20% 0%, 100% 0%, 80% 100%, 0% 100%)',
    badge:         'polygon(50% 0%,60% 15%,80% 10%,75% 30%,95% 40%,80% 55%,85% 78%,65% 78%,50% 100%,35% 78%,15% 78%,20% 55%,5% 40%,25% 30%,20% 10%,40% 15%)'
};
// Sprint 18 — BUG FIX: the Sprint 15 stroke hack stacked drop-shadow filters
// on the same element as clip-path + transform:rotate(). That combination is
// a known cross-browser rendering minefield — drop-shadow's paint region gets
// computed inconsistently when clip-path and a rotation transform are both on
// one element, which is exactly what produced the distorted/quad-looking
// "triangle" reported in testing. Fixed by dropping filter entirely and
// rendering the stroke as a second, slightly-larger clip-path layer behind
// the fill layer (see applyTextStyle / pbSyncShapeStroke below). Both layers
// get the identical rotation transform, so they rotate together as a rigid
// unit with zero risk of the filter/clip-path/transform interaction bug.
// pbStrokeFilter() is kept only so old saved text_style JSON referencing it
// doesn't throw if something still calls it; it is no longer used to render.
function pbStrokeFilter(w, color) {
    w = Math.max(1, Math.min(parseInt(w, 10) || 0, 20));
    var d = Math.round(w * 0.7071);
    var offsets = [[w,0], [-w,0], [0,w], [0,-w], [d,d], [d,-d], [-d,d], [-d,-d]];
    return offsets.map(function(o) { return 'drop-shadow(' + o[0] + 'px ' + o[1] + 'px 0 ' + color + ')'; }).join(' ');
}
// Sprint 15 — rotation applies to the inner content node (shape/text/img), not
// the outer .pb-ff-el wrapper, so the resize handle's bounding box stays axis-
// aligned and unaffected by the rotation. Mirrored in index.php.
// Sprint 18 — normalized to a plain 0–359 range (was wrapping into -180..180,
// which read as confusing when typed directly rather than clicked in steps).
// Sprint 29 — now composes flip alongside rotation, since CSS transform is a
// single property. Order matters for correctness: scale before/after rotate
// gives the same visual mirror either way here since both are centered on
// the element's own origin, so simple concatenation is fine.
function pbRotationStyle(ts) {
    var deg = pbNormalizeRotation(ts && ts.rotation);
    var parts = [];
    if (deg) parts.push('rotate(' + deg + 'deg)');
    if (ts && ts.flip_h) parts.push('scaleX(-1)');
    if (ts && ts.flip_v) parts.push('scaleY(-1)');
    return parts.join(' ');
}
function pbNormalizeRotation(v) {
    var deg = parseFloat(v);
    if (!deg || isNaN(deg)) return 0;
    deg = deg % 360;
    if (deg < 0) deg += 360;
    return deg;
}
// Sprint 18 — create/update/hide the stroke layer for a clip-path shape.
// Grows a second copy of the same clip-path by `w` px on every side (via
// negative inset + calc()), so the excess ring reads as an outline around
// the fill shape on top. Pure box geometry, no filter — immune to the
// clip-path+filter+transform bug above, and trivially stays correct under
// rotation since both layers share one transform value.
// Sprint 20 FIX: rotation is now applied to the outer .pb-ff-el wrapper,
// so neither the fill layer nor the stroke layer need their own transform.
// The stroke layer just needs to be correctly sized around the clip-path.
function pbSyncShapeStroke(el, t, sKind, w, color) {
    var stroke = el.querySelector('.pb-ff-shape-stroke');
    if (!w || w <= 0) {
        if (stroke) stroke.style.display = 'none';
        return;
    }
    if (!stroke) {
        stroke = document.createElement('div');
        stroke.className = 'pb-ff-shape-stroke';
        el.insertBefore(stroke, t); // behind the fill layer
    }
    w = Math.max(1, Math.min(parseInt(w, 10) || 0, 40));
    stroke.style.display = 'block';
    stroke.style.position = 'absolute';
    stroke.style.left = (-w) + 'px';
    stroke.style.top  = (-w) + 'px';
    stroke.style.width  = 'calc(100% + ' + (w * 2) + 'px)';
    stroke.style.height = 'calc(100% + ' + (w * 2) + 'px)';
    stroke.style.boxSizing = 'border-box';
    stroke.style.clipPath = PB_SHAPE_CLIP_PATHS[sKind];
    stroke.style.background = color || '#ffffff';
    stroke.style.transform = ''; // no rotation here — wrapper handles it
    el.style.overflow = 'visible';
}
// Sprint 22 — PHOTO FRAMES: pre-shaped image containers (like Canva frames).
// The frame_kind is stored in text_style on image elements. clip-path is applied
// to the <img> tag so the image is masked into the shape while the wrapper
// (and its selection/resize/rotation handles) stays axis-aligned and unaffected.
var PB_FRAME_CLIP_PATHS = {
    circle:      'circle(50% at 50% 50%)',
    arch:        'polygon(0% 100%,0% 45%,2% 28%,7% 15%,16% 5%,28% 1%,50% 0%,72% 1%,84% 5%,93% 15%,98% 28%,100% 45%,100% 100%)',
    diamond:     'polygon(50% 0%, 100% 50%, 50% 100%, 0% 50%)',
    hexagon:     'polygon(25% 0%, 75% 0%, 100% 50%, 75% 100%, 25% 100%, 0% 50%)',
    star:        'polygon(50% 0%,61% 35%,98% 35%,68% 57%,79% 91%,50% 70%,21% 91%,32% 57%,2% 35%,39% 35%)',
    triangle:    'polygon(50% 0%, 0% 100%, 100% 100%)',
    chevron:     'polygon(0% 0%, 75% 0%, 100% 50%, 75% 100%, 0% 100%, 25% 50%)',
    arrow:       'polygon(0% 20%, 60% 20%, 60% 0%, 100% 50%, 60% 100%, 60% 80%, 0% 80%)',
    badge:       'polygon(50% 0%,60% 15%,80% 10%,75% 30%,95% 40%,80% 55%,85% 78%,65% 78%,50% 100%,35% 78%,15% 78%,20% 55%,5% 40%,25% 30%,20% 10%,40% 15%)',
    parallelogram:'polygon(20% 0%, 100% 0%, 80% 100%, 0% 100%)',
};

function pbFramePreset(kind) {
    var base = { object_fit: 'cover' };
    // round/pill use border-radius (handled by existing radius logic — no frame_kind needed)
    if (kind === 'rounded') return { w: 260, h: 200, ts: Object.assign({}, base, { radius: 24 }) };
    if (kind === 'pill')    return { w: 280, h: 160, ts: Object.assign({}, base, { radius: 9999 }) };
    // shaped frames use frame_kind → clip-path on the img element
    var sizeMap = {
        circle: [200,200], arch: [200,240], diamond: [200,220], hexagon: [220,200],
        star:   [210,200], triangle:[220,190], chevron:[240,140], arrow:[230,140],
        badge:  [190,220], parallelogram:[240,160]
    };
    var sz = sizeMap[kind] || [200, 200];
    return { w: sz[0], h: sz[1], ts: Object.assign({}, base, { frame_kind: kind }) };
}

// Build the pb_ff_add payload fields for a palette element type
// ('text' | 'image' | 'shape-*' | 'frame-*')
function pbAddSpec(type) {
    if (type === 'image') return { element_type: 'image' };
    if (type && type.indexOf('shape-') === 0) {
        var sp = pbShapePreset(type.slice(6));
        return { element_type: 'text', content: '', width: sp.w, height: sp.h, text_style: JSON.stringify(sp.ts) };
    }
    // Sprint 22 — frame types: image element with frame_kind pre-set.
    // Parent opens the media picker automatically (no image_src → picker fires).
    if (type && type.indexOf('frame-') === 0) {
        var fp = pbFramePreset(type.slice(6));
        return { element_type: 'image', width: fp.w, height: fp.h, text_style: JSON.stringify(fp.ts) };
    }
    return { element_type: 'text' };
}

function applyTextStyle(el, ts) {
    ts = ts || {};

    // ─── Sprint 20 FIX: rotation goes on the OUTER WRAPPER (el), not inner content.
    // Previously rotation was on .pb-ff-text which also has clip-path — that caused
    // the shape to spin inside a static rectangle (the "distorted triangle" bug).
    // Now the whole box + clip-path + stroke all rotate as one rigid unit.
    var rotStyle = pbRotationStyle(ts);
    el.style.transform = rotStyle;
    // When rotated, corners of the element extend past the wrapper's own CSS rect,
    // so overflow must be visible or the rotated content gets clipped by the parent.
    el.style.overflow = rotStyle ? 'visible' : '';

    // Sprint 29 — opacity (stored 0-100 for a natural slider UI, applied as
    // CSS 0-1) and the locked-state badge/handle-disabling class.
    el.style.opacity = (ts.opacity !== undefined && ts.opacity !== null && ts.opacity !== '' && Number(ts.opacity) !== 100)
        ? String(Math.max(0, Math.min(100, parseFloat(ts.opacity))) / 100) : '';
    el.classList.toggle('pb-ff-locked', !!ts.locked);

    var t = el.querySelector('.pb-ff-text');
    if (t && ts.shape) {
        t.textContent = '';
        t.style.width = '100%'; t.style.height = '100%';
        t.style.display = 'block'; t.style.boxSizing = 'border-box';
        t.style.background = ts.fill || '#dc3545';
        t.style.transform = ''; // rotation is on el — clear any stale inner value
        t.style.filter = '';
        var sKind = ts.shape_kind;
        if (sKind && PB_SHAPE_CLIP_PATHS[sKind]) {
            t.style.clipPath = PB_SHAPE_CLIP_PATHS[sKind];
            t.style.borderRadius = '';
            t.style.border = '';
            pbSyncShapeStroke(el, t, sKind, parseInt(ts.border_w, 10) || 0, ts.border_c);
        } else {
            t.style.clipPath = '';
            var srad = ts.radius;
            t.style.borderRadius = (srad !== undefined && srad !== null && srad !== '')
                ? (parseInt(srad, 10) >= 9999 ? '50%' : (parseInt(srad, 10) + 'px')) : '';
            var sbw = parseInt(ts.border_w, 10) || 0;
            t.style.border = sbw > 0 ? (sbw + 'px solid ' + (ts.border_c || '#ffffff')) : '';
            pbSyncShapeStroke(el, t, sKind, 0, null);
        }
        t.style.fontFamily = ''; t.style.fontSize = ''; t.style.fontWeight = '';
        t.style.fontStyle = ''; t.style.textDecoration = ''; t.style.color = '';
        t.style.textAlign = ''; t.style.letterSpacing = ''; t.style.lineHeight = '';
    } else if (t) {
        t.style.background = ''; t.style.borderRadius = ''; t.style.border = ''; t.style.clipPath = '';
        t.style.filter = ''; t.style.transform = '';
        var leftoverStroke = el.querySelector('.pb-ff-shape-stroke');
        if (leftoverStroke) leftoverStroke.style.display = 'none';
        t.style.fontFamily    = PB_FONTS[ts.font_family] || '';
        t.style.fontSize      = pbFontSizeCss(ts.font_size); // same responsive size as the live site
        t.style.fontWeight    = ts.font_weight || '';
        t.style.fontStyle     = ts.font_style || '';
        t.style.textDecoration= ts.text_decoration || '';
        t.style.color         = ts.color || '';
        t.style.textAlign     = ts.text_align || '';
        t.style.letterSpacing = (ts.letter_spacing != null && ts.letter_spacing !== '')
                                ? (parseFloat(ts.letter_spacing) + 'px') : '';
        t.style.lineHeight    = ts.line_height || '';
    }
    var img = el.querySelector('.pb-ff-img');
    if (img) {
        var rad = ts.radius;
        img.style.borderRadius = (rad !== undefined && rad !== null && rad !== '')
            ? (parseInt(rad, 10) >= 9999 ? '50%' : (parseInt(rad, 10) + 'px')) : '';
        var bw = parseInt(ts.border_w, 10) || 0;
        if (bw > 0) { img.style.border = bw + 'px solid ' + (ts.border_c || '#ffffff'); img.style.boxSizing = 'border-box'; }
        else { img.style.border = ''; }
        img.style.boxShadow = ts.shadow === 'soft'   ? '0 4px 14px rgba(0,0,0,.18)'
                            : ts.shadow === 'strong' ? '0 10px 30px rgba(0,0,0,.34)' : '';
        img.style.objectFit = (ts.object_fit === 'cover' || ts.object_fit === 'contain' || ts.object_fit === 'fill')
                            ? ts.object_fit : '';
        var fx = (ts.focal_x !== undefined && ts.focal_x !== null && ts.focal_x !== '') ? ts.focal_x : 50;
        var fy = (ts.focal_y !== undefined && ts.focal_y !== null && ts.focal_y !== '') ? ts.focal_y : 50;
        img.style.objectPosition = (fx != 50 || fy != 50) ? (fx + '% ' + fy + '%') : '';
        img.style.transform = ''; // rotation is on el — clear any stale inner value
        // Sprint 22 — frame_kind: apply a clip-path mask to the image so it renders
        // inside the chosen shape. Applied to the img element (not the wrapper) so
        // selection/resize/rotation handles remain on the unclipped wrapper.
        if (ts.frame_kind && PB_FRAME_CLIP_PATHS[ts.frame_kind]) {
            img.style.clipPath = PB_FRAME_CLIP_PATHS[ts.frame_kind];
            img.style.borderRadius = ''; // frame_kind and radius are mutually exclusive
            el.style.overflow = 'visible';
        } else {
            img.style.clipPath = '';
        }
        // Overflow already set from rotation above; extend it for border/shadow/frame too
        if (img.style.borderRadius || img.style.border || img.style.boxShadow) el.style.overflow = 'visible';
    }
    el.setAttribute('data-pb-text-style', JSON.stringify(ts));
}

// Set one style key, apply live, persist, and capture an undo snapshot.
function setTextStyleProp(el, key, value) {
    var ts = getTextStyle(el);
    if (value === null || value === undefined || value === '') delete ts[key];
    else ts[key] = value;
    applyTextStyle(el, ts);
    var eid = parseInt(el.dataset.pbElementId, 10);
    if (eid) {
        toParent({ type: 'pb_ff_style', element_id: eid, text_style: JSON.stringify(ts) });
        pushFfSnapshot();
    }
}

// Set several style keys at once (one save + one undo snapshot).
function setTextStyleProps(el, obj) {
    var ts = getTextStyle(el);
    Object.keys(obj).forEach(function(k) {
        var v = obj[k];
        if (v === null || v === undefined || v === '') delete ts[k];
        else ts[k] = v;
    });
    applyTextStyle(el, ts);
    var eid = parseInt(el.dataset.pbElementId, 10);
    if (eid) {
        toParent({ type: 'pb_ff_style', element_id: eid, text_style: JSON.stringify(ts) });
        pushFfSnapshot();
    }
}

function applyElProps(el, d) {
    el.style.left   = (d.pos_x || 0) + 'px';
    el.style.top    = (d.pos_y || 0) + 'px';
    el.style.width  = (d.width || 0) + 'px';
    el.style.height = (d.height || 0) + 'px';
    el.style.zIndex = (d.z_index || 1);
    el.style.order  = (d.mobile_order || 1);
    if (d.element_type === 'text') {
        var t = el.querySelector('.pb-ff-text');
        if (t) t.textContent = d.content || '';
    } else {
        var img = el.querySelector('.pb-ff-img');
        if (img) { img.src = d.image_src || ''; img.alt = d.image_alt || ''; }
    }
    applyTextStyle(el, parseTextStyle(d.text_style)); // restore styling (text + image frame)
}

// Restore the DOM (and persist) to a captured snapshot.
// Sprint 27 — the actual per-section reconciliation, factored out of
// applyFfSnapshot() so it can also run later, asynchronously, once a
// deleted section has been restored (see the missing-block branch below).
function reconcileFfSection(sid, want) {
    var block = document.querySelector('.pb-ff-host[data-pb-ff-sid="' + sid + '"]');
    if (!block) return; // still missing somehow — bail safely rather than throw
    want = want || [];
    var wantId = {};

    // 1 — update existing / re-inject missing (undo of a delete)
    want.forEach(function(d) {
        wantId[d.element_id] = true;
        var el = block.querySelector('.pb-ff-el[data-pb-element-id="' + d.element_id + '"]');
        if (!el) {
            pbInjectFfElement({
                section_id: sid, element_id: d.element_id, element_type: d.element_type,
                pos_x: d.pos_x, pos_y: d.pos_y, width: d.width, height: d.height,
                z_index: d.z_index, mobile_order: d.mobile_order,
                content: d.content, image_src: d.image_src, image_alt: d.image_alt
            });
            el = block.querySelector('.pb-ff-el[data-pb-element-id="' + d.element_id + '"]');
        }
        if (el) applyElProps(el, d);
    });

    // 2 — remove elements not in the snapshot (undo of an add)
    block.querySelectorAll('.pb-ff-el').forEach(function(el) {
        var id = parseInt(el.dataset.pbElementId, 10);
        if (id && !wantId[id] && el.parentNode) el.parentNode.removeChild(el);
    });

    // 3 — persist the reconciled block in one atomic call
    toParent({ type: 'pb_ff_snapshot', section_id: parseInt(sid, 10), elements: want });
}

// Restore `snapshot`, moving away from `leaving` (the state being undone or
// redone). Snapshots hold every section's elements, but one undo step only
// changed one section — so only sections whose elements differ between the
// two are touched. Reconciling all of them re-saved (and re-drafted) every
// section with elements on each Ctrl+Z.
// A section that has since left the canvas (archived or deleted) only gets its
// elements saved: undo never brings a section back (Sprint 27 used to restore
// and re-publish it, which would un-archive any section now that every section
// can hold elements).
function applyFfSnapshot(snapshot, leaving) {
    if (!snapshot) return;
    Object.keys(snapshot).forEach(function(key) {
        if (leaving && !leaving.hasOwnProperty(key)) return; // section wasn't a host then — leave it alone
        var want = snapshot[key] || [];
        if (leaving && JSON.stringify(want) === JSON.stringify(leaving[key] || [])) return; // unchanged by this step
        var sid   = key.replace('sec_', '');
        var block = document.querySelector('.pb-ff-host[data-pb-ff-sid="' + sid + '"]');
        if (!block) {
            toParent({ type: 'pb_ff_snapshot', section_id: parseInt(sid, 10), elements: want });
            return;
        }
        reconcileFfSection(sid, want);
    });
}

// Unified undo/redo — undo the most recent action whether it was a freeform op
// or a section edit, using one chronological marker timeline.
//
// _history/_historyRedo are never capped (they're just 'sec'/'ff' tags), but
// the two stacks they point into are: _undoStack maxes out at MAX_UNDO and
// _ffUndo at FF_UNDO_MAX, each shifting out its own oldest entry once full.
// Past that point _history can hold more 'sec' (or 'ff') markers than that
// stack actually still has snapshots for, so a marker popped here doesn't
// guarantee doUndo()/ffUndo() actually has anything to restore — check the
// bool they return (ffUndo already did; doUndo now does too) and fall
// through to the next marker down instead of quietly swallowing the
// keystroke, so a long editing session doesn't make Ctrl+Z/Ctrl+Y start
// silently no-op'ing once one subsystem runs out.
function unifiedUndo() {
    if (!_history.length) { toParent({ type: 'pb_ff_hint', text: 'Nothing to undo' }); return; }
    var kind = _history.pop();
    var handled = (kind === 'ff') ? ffUndo() : doUndo();
    if (handled) _historyRedo.push(kind);
    else unifiedUndo(); // stale marker — its snapshot is already gone, try the next one down
}
function unifiedRedo() {
    if (!_historyRedo.length) { toParent({ type: 'pb_ff_hint', text: 'Nothing to redo' }); return; }
    var kind = _historyRedo.pop();
    var handled = (kind === 'ff') ? ffRedo() : doRedo();
    if (handled) _history.push(kind);
    else unifiedRedo();
}

function ffUndo() {                       // returns true if it handled an undo
    if (_ffUndo.length < 2) { toParent({ type: 'pb_ff_hint', text: 'Nothing to undo' }); return false; }
    _ffSuspend = true;
    var leaving = _ffUndo.pop();
    _ffRedo.push(leaving);                // F8.1 — remember the undone state for redo
    applyFfSnapshot(_ffUndo[_ffUndo.length - 1], leaving); // restore the previous one
    _ffSuspend = false;
    toParent({ type: 'pb_ff_hint', text: '\u21A9 Undo' });
    return true;
}

function ffRedo() {                        // returns true if it handled a redo
    if (!_ffRedo.length) { toParent({ type: 'pb_ff_hint', text: 'Nothing to redo' }); return false; }
    _ffSuspend = true;
    var state = _ffRedo.pop();
    var leaving = _ffUndo[_ffUndo.length - 1];
    _ffUndo.push(state);
    applyFfSnapshot(state, leaving);
    _ffSuspend = false;
    toParent({ type: 'pb_ff_hint', text: '\u21AA Redo' });
    return true;
}

// Sprint 16 — Duplicate: when true, the next pb_ff_added message should
// select the newly injected clone instead of leaving selection untouched.
// Top-level scope because the pb_ff_added handler lives outside the
// freeform-drag IIFE that defines duplicateFfEl()/selectFfEl().
var _selectAfterAdd = false;

function pbInjectFfElement(row) {
    if (!row || !row.section_id) return;
    var block = document.querySelector('.pb-ff-host[data-pb-ff-sid="' + row.section_id + '"]');
    if (!block) { location.reload(); return; } // fallback if block not found
    var isImg = row.element_type === 'image';
    var el = document.createElement('div');
    el.className = 'pb-ff-el';
    el.setAttribute('data-pb-element-id', row.element_id);
    el.style.position = 'absolute';
    el.style.left   = (parseInt(row.pos_x, 10) || 24) + 'px';
    el.style.top    = (parseInt(row.pos_y, 10) || 24) + 'px';
    el.style.width  = (parseInt(row.width, 10) || (isImg ? 280 : 240)) + 'px';
    el.style.height = (parseInt(row.height, 10) || (isImg ? 200 : 60)) + 'px';
    el.style.zIndex = (parseInt(row.z_index, 10) || 1);
    el.style.order  = (parseInt(row.mobile_order, 10) || 1);
    if (isImg) {
        var img = document.createElement('img');
        img.className = 'pb-ff-img';
        img.src = row.image_src || '';
        img.alt = row.image_alt || '';
        el.appendChild(img);
        // Sprint 22 — frame placeholder: shown when no image has been picked yet
        var ts0 = parseTextStyle(row.text_style);
        if (!row.image_src && ts0.frame_kind) {
            var ph0 = document.createElement('div');
            ph0.className = 'pb-frame-empty';
            ph0.innerHTML = '<i class="fas fa-camera"></i>';
            el.appendChild(ph0);
        }
    } else {
        var t = document.createElement('div');
        t.className = 'pb-ff-text';
        var _its = parseTextStyle(row.text_style);
        if (_its.shape) t.textContent = '';
        else t.textContent = (row.content != null && row.content !== '') ? row.content : 'New text';
        el.appendChild(t);
    }
    block.appendChild(el);
    applyTextStyle(el, parseTextStyle(row.text_style)); // render text styling / image frame / shape
    var ph = block.querySelector('.pb-freeform-empty'); // drop the empty placeholder
    if (ph) ph.remove();
}

// ── Element hosts ──
// Text, images, shapes and frames can be placed on every section, not only on
// Freeform blocks. A host is `.pb-ff-host[data-pb-ff-sid]`: a Freeform block
// itself, or the element layer (.pb-overlay-layer) index.php draws over each
// pre-made section. All the freeform machinery (drag, resize, rotate, snap,
// styles, undo) works on hosts.

// The page-level section an element belongs to (the Quote is drawn inside
// Text + Image, so its section is the Text + Image one).
function pbTopSection(el) {
    var wrap = document.getElementById('pb-sections-flex');
    var s = (el && el.closest) ? el.closest('[data-pb-section-id]') : null;
    while (s && wrap && s.parentElement !== wrap) {
        s = s.parentElement ? s.parentElement.closest('[data-pb-section-id]') : null;
    }
    return s;
}

// The element host of a page-level section: a Freeform block is its own host.
function pbHostOf(section) {
    if (!section) return null;
    if (section.matches('.pb-ff-host[data-pb-ff-sid]')) return section;
    return section.querySelector(':scope > .pb-overlay-layer[data-pb-ff-sid]');
}

function pbHostSid(host) { return host ? (parseInt(host.getAttribute('data-pb-ff-sid'), 10) || 0) : 0; }

// Block type of the section a host belongs to (for labels like "Added to Hero").
function pbHostType(host) {
    if (!host) return '';
    var sec = host.classList.contains('pb-overlay-layer') ? host.parentElement : host;
    return (sec && sec.dataset.pbSectionType) || '';
}

// Phase 1 fix — pick which section a new element should go into.
// Priority: the section you last clicked or worked in, else the one most in view.
function pbPickTargetFreeform() {
    var blocks = Array.prototype.slice.call(
        document.querySelectorAll('.pb-ff-host[data-pb-ff-sid]'));
    if (!blocks.length) return null;
    // 1) last interacted section (clicked in it / selected an element inside it)
    if (window._pbLastFreeformId) {
        for (var i = 0; i < blocks.length; i++) {
            if (parseInt(blocks[i].getAttribute('data-pb-ff-sid'), 10) === window._pbLastFreeformId)
                return blocks[i];
        }
    }
    // 2) the section whose center is nearest the viewport center
    if (blocks.length === 1) {
        setActiveFreeformUI(blocks[0]);
        return blocks[0];
    }
    var viewCenter = window.scrollY + (window.innerHeight / 2);
    var best = null, bestDist = Infinity;
    blocks.forEach(function(b) {
        var r = b.getBoundingClientRect();
        if (!r.height) return; // hidden (e.g. an empty layer in the phone preview)
        var center = window.scrollY + r.top + (r.height / 2);
        var d = Math.abs(center - viewCenter);
        if (d < bestDist) { bestDist = d; best = b; }
    });
    if (best) setActiveFreeformUI(best);
    return best;
}

// Persistent active-target indicator (replaces the old 900ms flash as the
// primary feedback mechanism). Keeps window._pbLastFreeformId and the
// .pb-freeform-active class in sync.
function setActiveFreeformUI(block) {
    var all = document.querySelectorAll('.pb-ff-host[data-pb-ff-sid]');
    for (var i = 0; i < all.length; i++) all[i].classList.remove('pb-freeform-active');
    if (!block) return;
    block.classList.add('pb-freeform-active');
    var sid = parseInt(block.getAttribute('data-pb-ff-sid'), 10);
    if (sid) window._pbLastFreeformId = sid;
    window._pbActiveFreeform = block; // Sprint 18 — for Ctrl+A select-all
}

// Brief outline bounce so the user sees an element just landed — the
// persistent badge (via setActiveFreeformUI) is the real "which target is
// active" feedback now, this is just a little celebration on add.
function pbFlashFreeform(block) {
    if (!block) return;
    setActiveFreeformUI(block);
    var prevOutline = block.style.outline, prevOffset = block.style.outlineOffset;
    block.style.outline = '2px solid #dc3545';
    block.style.outlineOffset = '2px';
    setTimeout(function() {
        block.style.outline = prevOutline || '';
        block.style.outlineOffset = prevOffset || '';
    }, 900);
}

// Phase 1.5 — drag-into-freeform helpers
(function() {
    if (document.getElementById('pbElDropStyle')) return;
    var s = document.createElement('style');
    s.id = 'pbElDropStyle';
    s.textContent = '.pb-el-drop-hot{outline:2px dashed #dc3545 !important;outline-offset:-2px;'
                  + 'background:rgba(220,53,69,.05) !important;}';
    (document.head || document.documentElement).appendChild(s);
})();

// Find the element host of the section under a point (coords are relative to
// the iframe viewport). Hit-tests whole sections, so a drop in the margin
// beside a section's centred element layer still lands in that section.
function pbFreeformAtPoint(x, y) {
    var secs = getTopLevelSectionEls();
    for (var i = 0; i < secs.length; i++) {
        var r = secs[i].getBoundingClientRect();
        if (x >= r.left && x <= r.right && y >= r.top && y <= r.bottom) return pbHostOf(secs[i]);
    }
    return null;
}

// Where a drop at viewport (x, y) lands inside a host, kept inside its box.
function pbDropPointIn(host, x, y) {
    var r  = host.getBoundingClientRect();
    var px = Math.max(0, Math.round(x - r.left - 12));
    var py = Math.max(0, Math.round(y - r.top  - 12));
    return {
        x: Math.min(px, Math.max(0, Math.round(r.width  - 40))),
        y: Math.min(py, Math.max(0, Math.round(r.height - 40)))
    };
}

function pbSetElDropHighlight(block) {
    var cur = document.querySelectorAll('.pb-el-drop-hot');
    for (var i = 0; i < cur.length; i++) if (cur[i] !== block) cur[i].classList.remove('pb-el-drop-hot');
    if (block) block.classList.add('pb-el-drop-hot');
}

// Click anywhere in a section to make it the target for new elements/shapes
// from the sidebar (selecting an element inside already does this).
document.addEventListener('click', function(e) {
    if (!e.target || !e.target.closest) return;
    if (e.target.closest('.pb-ff-el')) return; // element clicks set the target via selection
    var ffb = e.target.closest('.pb-ff-host[data-pb-ff-sid]') || pbHostOf(pbTopSection(e.target));
    if (!ffb) return;
    setActiveFreeformUI(ffb);
});

window.addEventListener('message', function(e) {
    if (!e.data || !e.data.type) return;

    if (e.data.type === 'pb_undo') { unifiedUndo(); return; }
    if (e.data.type === 'pb_redo') { unifiedRedo(); return; }

    // Phase 1 — palette "Text Box" / "Image" / shapes / frames: add to the
    // section you're working in (any section — see pbPickTargetFreeform)
    if (e.data.type === 'pb_add_element') {
        var _ffb = pbPickTargetFreeform();
        var _fsid = pbHostSid(_ffb);
        if (!_fsid) { toParent({ type:'pb_no_freeform' }); return; }
        window._pbLastFreeformId = _fsid;
        // land it in the part of the section you can see, under the text toolbar
        var _hr = _ffb.getBoundingClientRect();
        var _inView = _hr.bottom > 60 && _hr.top < window.innerHeight - 40;
        var _ay = _inView ? Math.max(0, -_hr.top) + 64 : 24;
        if (!_inView) { try { _ffb.scrollIntoView({ behavior:'smooth', block:'start' }); } catch(_e) {} }
        pbFlashFreeform(_ffb);
        var _spec = pbAddSpec(e.data.element_type);
        _spec.type = 'pb_ff_add'; _spec.section_id = _fsid;
        _spec.pos_x = 24;
        _spec.pos_y = Math.max(0, Math.min(_ay, Math.round(_hr.height) - (_spec.height || 60)));
        toParent(_spec);
        toParent({ type: 'pb_ff_hint', text: 'Added to ' + pbSectionLabel(pbHostType(_ffb)) });
        return;
    }

    // Phase 1.5 — drag a Text Box / Image / shape from the palette onto any section
    if (e.data.type === 'pb_el_dragover') {
        pbSetElDropHighlight(pbFreeformAtPoint(e.data.x, e.data.y));
        return;
    }
    if (e.data.type === 'pb_el_dragcancel') {
        pbSetElDropHighlight(null);
        return;
    }
    if (e.data.type === 'pb_el_drop') {
        var _fb = pbFreeformAtPoint(e.data.x, e.data.y);
        pbSetElDropHighlight(null);
        var _dsid = pbHostSid(_fb);
        if (!_dsid) {
            var _anyFf = document.querySelector('.pb-ff-host[data-pb-ff-sid]');
            toParent({ type: _anyFf ? 'pb_drop_outside' : 'pb_no_freeform' });
            return;
        }
        window._pbLastFreeformId = _dsid;
        var _dp = pbDropPointIn(_fb, e.data.x, e.data.y);
        pbFlashFreeform(_fb);
        var _dspec = pbAddSpec(e.data.element_type);
        _dspec.type = 'pb_ff_add'; _dspec.section_id = _dsid;
        _dspec.pos_x = _dp.x; _dspec.pos_y = _dp.y;
        toParent(_dspec);
        return;
    }

    // Replace image — parent picked a new source; swap it in, persist, snapshot
    if (e.data.type === 'pb_img_replaced') {
        var _rel = document.querySelector('.pb-ff-el[data-pb-element-id="' + e.data.element_id + '"]');
        if (_rel) {
            var _rimg = _rel.querySelector('.pb-ff-img');
            if (_rimg) { _rimg.src = e.data.src || ''; _rimg.alt = e.data.alt || ''; }
            // Sprint 22 — remove frame placeholder once an image is chosen
            var _rph = _rel.querySelector('.pb-frame-empty');
            if (_rph && e.data.src) _rph.remove();
            toParent({ type: 'pb_ff_image', element_id: parseInt(e.data.element_id, 10),
                       image_src: e.data.src || '', image_alt: e.data.alt || '' });
            pushFfSnapshot();
            if (_selEl === _rel) syncTextToolbar(_rel);
        }
        return;
    }

    // F6.1 — reload-free add: inject the new freeform element node
    if (e.data.type === 'pb_ff_added') {
        pbInjectFfElement(e.data.element);
        pushFfSnapshot(); // F8 — capture post-add state
        if (_selectAfterAdd) {
            _selectAfterAdd = false;
            var newEid = e.data.element && e.data.element.element_id;
            var newEl = newEid ? document.querySelector('.pb-ff-el[data-pb-element-id="' + newEid + '"]') : null;
            if (newEl && window._pbSelectFfEl) window._pbSelectFfEl(newEl);
        }
        return;
    }

    if (e.data.type === 'pb_dragover_y') {
        handleDragOverY(e.data.y);
        return;
    }
    if (e.data.type === 'pb_dragleave') {
        hideDropLine();
        return;
    }
    if (e.data.type === 'pb_drop_block') {
        hideDropLine();
        return;
    }

    if (e.data.type === 'pb_format') {
        document.execCommand(e.data.command, false, e.data.value || null);
        var active = document.activeElement;
        if (active && active.dataset && active.dataset.pbSection) {
            pushChange(active.dataset.pbSection, active.dataset.pbType, 0);
        }
        return;
    }

    if (e.data.type === 'pb_image_selected') {
        var sid      = e.data.section_id;
        var field    = e.data.field;
        var src      = e.data.src;
        var alt      = e.data.alt || '';
        var gIdx     = e.data.gallery_index;
        // Transformations (RS-8): each repeated item has TWO independent images
        // (before/after), not gallery's one-image-per-index — kept as its own
        // early-return branch instead of folding into the gallery gIdx logic
        // below, which assumes a single "images[]" array. Nothing past this
        // block runs for this type; gallery/hero paths are untouched.
        // News & Updates posts use the same per-item image path; a post holds
        // several photos (same field + index), so the clicked image is the target.
        if (e.data.block_type === 'transformations' || e.data.block_type === 'newsfeed') {
            // collectBlockData() (used by plain buildMsg) already reads every
            // [data-pb-field] descendant straight from live DOM, images and text
            // alike — so updating the real <img src> here is enough; no override
            // map or buildMsgWithImages needed, and gallery's array-flattening
            // logic is never touched.
            var picked = window._pbPickTarget;
            if (e.data.block_type === 'newsfeed' && picked && picked.isConnected && picked.dataset.pbSection == sid) {
                picked.src = src; picked.alt = alt;
            } else if (gIdx !== null && gIdx !== undefined) {
                var tfImgEl = document.querySelector(
                    '[data-pb-image="true"][data-pb-section="'+sid+'"][data-pb-gallery-index="'+gIdx+'"][data-pb-field="'+field+'"]'
                );
                if (tfImgEl) { tfImgEl.src = src; tfImgEl.alt = alt; }
            }
            var tfMsg = buildMsg(parseInt(sid), e.data.block_type);
            pushUndo(tfMsg);
            toParent(tfMsg);
            return;
        }

        if (gIdx !== null && gIdx !== undefined) {
            var imgEl = document.querySelector(
                '[data-pb-image="true"][data-pb-section="'+sid+'"][data-pb-gallery-index="'+gIdx+'"]'
            );
            if (imgEl) { imgEl.src = src; imgEl.alt = alt; }
        } else {
            var imgEl2 = document.querySelector(
                '[data-pb-image="true"][data-pb-section="'+sid+'"][data-pb-field="'+field+'"]'
            );
            if (imgEl2) {
                imgEl2.src = src;
                imgEl2.alt = alt;
                if (field === 'bg_image') {
                    var bgImg = document.querySelector('.hero-bg img');
                    if (bgImg) { bgImg.src = src; }
                }
            }
        }

        if (!window._pbImageOverrides) window._pbImageOverrides = {};
        var key = sid + '_' + field + (gIdx !== null && gIdx !== undefined ? '_' + gIdx : '');
        window._pbImageOverrides[key] = { src: src, alt: alt, gallery_index: gIdx };

        var blockType = e.data.block_type || 'hero';
        var msg = buildMsgWithImages(parseInt(sid), blockType);
        pushUndo(msg);
        toParent(msg);
    }

    if (e.data.type === 'pb_map_selected') {
        var sid  = e.data.section_id;
        var url  = e.data.url;
        var mapFrame = document.querySelector(
            'iframe[data-pb-section="'+sid+'"][data-pb-field="map_embed"]'
        );
        if (mapFrame) mapFrame.src = url;
        if (!window._pbImageOverrides) window._pbImageOverrides = {};
        window._pbImageOverrides[sid + '_map_embed'] = { url: url };
        var msg2 = buildMsgWithImages(parseInt(sid), 'location');
        pushUndo(msg2);
        toParent(msg2);
    }
});

function buildMsgWithImages(sectionId, blockType) {
    var msg = buildMsg(sectionId, blockType);
    if (!window._pbImageOverrides) return msg;

    Object.keys(window._pbImageOverrides).forEach(function(key) {
        if (!key.startsWith(sectionId + '_')) return;
        var ov    = window._pbImageOverrides[key];
        var field = key.replace(sectionId + '_', '').replace(/_\d+$/, '');

        if (ov.url !== undefined) {
            msg.block_data[field] = ov.url;
        } else if (ov.gallery_index !== null && ov.gallery_index !== undefined) {
            if (!Array.isArray(msg.block_data.images)) msg.block_data.images = [];
            if (!msg.block_data.images[ov.gallery_index]) {
                msg.block_data.images[ov.gallery_index] = {};
            }
            msg.block_data.images[ov.gallery_index].src = ov.src;
            msg.block_data.images[ov.gallery_index].alt = ov.alt || '';
        } else {
            if (!msg.block_data[field] || typeof msg.block_data[field] !== 'object') {
                msg.block_data[field] = { src: '', alt: '', width: null };
            }
            msg.block_data[field].src = ov.src;
            msg.block_data[field].alt = ov.alt || '';
        }
    });
    return msg;
}

// ══════════════════════════════════════════════════════════
//  ICON SVG PATHS
// ══════════════════════════════════════════════════════════
var PB_ICON_SVGS = {
    barbell:  '<rect x="1" y="8" width="4" height="8" rx="1"/><rect x="19" y="8" width="4" height="8" rx="1"/><rect x="5" y="10" width="2" height="4" rx="0.5"/><rect x="17" y="10" width="2" height="4" rx="0.5"/><line x1="7" y1="12" x2="17" y2="12"/>',
    shield:   '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>',
    clock:    '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
    users:    '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    star:     '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
    heart:    '<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>',
    dumbbell: '<path d="M6.5 6.5h11M6.5 17.5h11M4 9.5h16M4 14.5h16"/><rect x="2" y="8" width="2.5" height="8" rx="1"/><rect x="19.5" y="8" width="2.5" height="8" rx="1"/>',
    fire:     '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>'
};

// ══════════════════════════════════════════════════════════
//  SORTABLEJS
// ══════════════════════════════════════════════════════════
var _sortableReady = false;
var _sortableCallbacks = [];

function withSortable(fn) {
    if (typeof Sortable !== 'undefined') { fn(); return; }
    _sortableCallbacks.push(fn);
    if (_sortableReady) return;
    _sortableReady = true;
    var s = document.createElement('script');
    s.src = 'https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js';
    s.onload = function() {
        _sortableCallbacks.forEach(function(cb) { cb(); });
        _sortableCallbacks = [];
    };
    document.head.appendChild(s);
}

// ══════════════════════════════════════════════════════════
//  RE-INDEX helper
// ══════════════════════════════════════════════════════════
function reindexRepeater(container) {
    container.querySelectorAll(':scope > [data-pb-index]').forEach(function(el, i) {
        el.dataset.pbIndex = i;
    });
    container.querySelectorAll(':scope > [data-pb-gallery-index]').forEach(function(el, i) {
        el.dataset.pbGalleryIndex = i;
        // querySelectorAll, not querySelector: gallery items carry one nested
        // image, transformations items carry two (before/after) — updating all
        // matches keeps both in sync after add/remove/reorder. No behavior change
        // for single-image items (forEach over one match === the old assignment).
        el.querySelectorAll('[data-pb-gallery-index]').forEach(function(img) {
            img.dataset.pbGalleryIndex = i;
        });
    });
    var addBtn = container.parentElement && container.parentElement.querySelector('.pb-add-item[data-pb-gallery-add]');
    if (!addBtn) addBtn = container.nextElementSibling;
    if (addBtn && addBtn.dataset.pbGalleryAdd) {
        var count = container.querySelectorAll(':scope > [data-pb-index]').length;
        var max   = parseInt(addBtn.dataset.pbMax || 12);
        addBtn.disabled = count >= max;
        addBtn.style.opacity = count >= max ? '0.45' : '1';
        addBtn.style.cursor  = count >= max ? 'not-allowed' : 'pointer';
        addBtn.lastChild.textContent = ' Add Image (' + count + '/' + max + ')';
    }
}

// ══════════════════════════════════════════════════════════
//  CLONE default item
// ══════════════════════════════════════════════════════════
function cloneDefaultItem(container, defaults, blockType, sectionId, repeaterKey) {
    var items  = container.querySelectorAll(':scope > [data-pb-index]');
    var newIdx = items.length;

    // 'stats' (the standalone Stats Row block) uses the exact same {value,
    // suffix, label} item shape as hero's stat repeater, just with different
    // CSS classes (stat-item/stat-n/stat-l vs hero-stat/n/l) — this branch
    // used to only match blockType === 'hero', so clicking "+ Add Stat" on a
    // Stats Row block silently returned null here and the caller's
    // `if (!newItem) return;` made the button a no-op.
    if (repeaterKey === 'items' && (blockType === 'hero' || blockType === 'stats')) {
        var isStatsRow = blockType === 'stats';
        var div = document.createElement('div');
        div.className = isStatsRow ? 'stat-item' : 'hero-stat';
        div.dataset.pbIndex = newIdx;
        div.style.position = 'relative';
        div.innerHTML =
            '<div class="' + (isStatsRow ? 'stat-n' : 'n') + '">' +
                '<span contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="value" data-pb-type="'+blockType+'">' + (defaults.value||'0') + '</span>' +
                '<sup contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="suffix" data-pb-type="'+blockType+'">' + (defaults.suffix||'%') + '</sup>' +
            '</div>' +
            '<div class="' + (isStatsRow ? 'stat-l' : 'l') + '" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="label" data-pb-type="'+blockType+'">' + (defaults.label||'Stat') + '</div>' +
            '<button class="pb-item-remove" title="Remove stat" style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
        return div;
    }

    if (repeaterKey === 'cards' && blockType === 'features') {
        var iconKey = defaults.icon || 'star';
        var div2 = document.createElement('div');
        div2.className = 'feat-card sr';
        div2.dataset.pbIndex = newIdx;
        div2.style.position = 'relative';
        div2.innerHTML =
            '<div class="feat-icon-wrap" data-pb-icon-picker="true" data-pb-field="icon" data-pb-current-icon="'+iconKey+'" title="Click to change icon" style="cursor:pointer;">' +
                '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" data-pb-icon-svg="true">' +
                    (PB_ICON_SVGS[iconKey] || PB_ICON_SVGS['star']) +
                '</svg>' +
            '</div>' +
            '<div class="feat-title" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="title" data-pb-type="features">' + (defaults.title||'New Feature') + '</div>' +
            '<p class="feat-text" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="body" data-pb-type="features">' + (defaults.body||'Description here.') + '</p>' +
            '<button class="pb-item-remove" title="Remove feature" style="position:absolute;top:10px;right:10px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
        return div2;
    }

    if (repeaterKey === 'tiers' && blockType === 'pricing') {
        var div3 = document.createElement('div');
        div3.className = 'price-card sr' + (defaults.is_featured ? ' price-card-featured' : '');
        div3.dataset.pbIndex = newIdx;
        div3.style.position = 'relative';

        var featureRows = (defaults.features || []).map(function(f) {
            return buildFeatureRowHtml(f.text || '', sectionId);
        }).join('');

        // Tiers synced from Settings → Payment Updates carry a payment_config_id
        // (see payments.php syncPricingTier()). Their price is edited there, so
        // it's rendered locked here instead of contenteditable. The hidden span
        // at the bottom is what lets payment_config_id survive collectBlockData()
        // re-serializing this tier on every unrelated canvas edit — without it
        // the link would be silently dropped the next time anything in this
        // block gets saved from the canvas.
        var isLinked = !!defaults.payment_config_id;
        var priceAttrs = isLinked
            ? 'data-pb-section="'+sectionId+'" data-pb-field="price" data-pb-type="pricing" data-pb-locked="true" title="Managed in Settings \u2192 Payment Updates" style="opacity:.65;cursor:not-allowed;"'
            : 'contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="price" data-pb-type="pricing"';
        var syncBadge = isLinked
            ? '<div class="price-sync-badge" title="Price is managed in Settings \u2192 Payment Updates" style="font-size:.7rem;color:#6c757d;margin:-8px 0 8px;display:flex;align-items:center;gap:4px;"><i class="fas fa-lock"></i> Synced from Payment Plans</div>'
            : '';

        div3.innerHTML =
            '<button class="pb-tier-flag' + (defaults.is_featured ? ' pb-flag-on' : '') + '" ' +
                'data-pb-flag="is_featured" title="Toggle Most Popular">' +
                (defaults.is_featured ? '\u2605 Most Popular' : 'Mark as Popular') +
            '</button>' +
            '<div class="price-tier-name" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="name" data-pb-type="pricing">' + (defaults.name||'New Plan') + '</div>' +
            '<div class="price-amount">' +
                '<span class="price-currency">\u20b1</span>' +
                '<span '+priceAttrs+'>' + (defaults.price||'0') + '</span>' +
                '<span class="price-period" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="period" data-pb-type="pricing">' + (defaults.period||'/month') + '</span>' +
            '</div>' +
            syncBadge +
            '<div class="price-features" data-pb-nested="true" data-pb-repeater="features" data-pb-section="'+sectionId+'" data-pb-type="pricing">' +
                featureRows +
            '</div>' +
            '<button class="pb-add-feature-row" data-pb-section="'+sectionId+'" title="Add feature row">' +
                '<span style="font-size:1rem;line-height:1;">+</span> Add Feature' +
            '</button>' +
            '<div class="price-cta" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="cta_label" data-pb-type="pricing">' + (defaults.cta_label||'Get Started') + '</div>' +
            '<span data-pb-field="payment_config_id" style="display:none;">' + (defaults.payment_config_id||'') + '</span>' +
            '<button class="pb-item-remove" title="Remove plan" style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
        return div3;
    }

    if (repeaterKey === 'items' && blockType === 'transformations') {
        var divTf = document.createElement('div');
        divTf.className = 'tfm-card sr';
        divTf.dataset.pbIndex = newIdx;
        divTf.dataset.pbGalleryIndex = newIdx;
        divTf.style.position = 'relative';
        divTf.innerHTML =
            '<div class="tfm-pair">' +
                '<img src="'+(defaults.before||'')+'" alt="" loading="lazy"' +
                ' title="Click to choose photo \u00b7 drag to reposition" style="object-position:50% 50%;"' +
                ' data-pb-image="true" data-pb-section="'+sectionId+'" data-pb-field="before"' +
                ' data-pb-type="transformations" data-pb-folder="transformations" data-pb-gallery-index="'+newIdx+'"/>' +
                '<span class="tfm-ph tfm-ph--b"><i class="fas fa-camera"></i>Before photo<small>click to choose</small></span>' +
                '<span data-pb-field="before_pos" style="display:none;">50% 50%</span>' +
                '<img src="'+(defaults.after||'')+'" alt="" loading="lazy"' +
                ' title="Click to choose photo \u00b7 drag to reposition" style="object-position:50% 50%;"' +
                ' data-pb-image="true" data-pb-section="'+sectionId+'" data-pb-field="after"' +
                ' data-pb-type="transformations" data-pb-folder="transformations" data-pb-gallery-index="'+newIdx+'"/>' +
                '<span class="tfm-ph tfm-ph--a"><i class="fas fa-camera"></i>After photo<small>click to choose</small></span>' +
                '<span data-pb-field="after_pos" style="display:none;">50% 50%</span>' +
                '<span class="tfm-ribbon tfm-ribbon--b">Before</span>' +
                '<span class="tfm-ribbon tfm-ribbon--a">After</span>' +
                '<span class="tfm-vs">VS</span>' +
            '</div>' +
            '<div class="tfm-body">' +
                '<div class="tfm-name" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="name" data-pb-type="transformations">' + (defaults.name||'A** Ma******a') + '</div>' +
                '<div class="tfm-chips">' +
                    '<span class="tfm-chip tfm-chip--result" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="result" data-pb-type="transformations">' + (defaults.result||'-12 kg') + '</span>' +
                    '<span class="tfm-chip tfm-chip--time" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="duration" data-pb-type="transformations">' + (defaults.duration||'4 months') + '</span>' +
                '</div>' +
                '<div class="tfm-quote" contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="quote" data-pb-type="transformations">' + (defaults.quote||'Optional quote') + '</div>' +
            '</div>' +
            '<button class="pb-item-remove" title="Remove transformation" style="position:absolute;top:-8px;right:-8px;width:20px;height:20px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
        return divTf;
    }

    // News & Updates post — same markup index.php renders in edit mode
    if (repeaterKey === 'items' && blockType === 'newsfeed') {
        var esc = function(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) { return '&#' + c.charCodeAt(0) + ';'; }); };
        var ed  = function(field) { return ' contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="'+field+'" data-pb-type="newsfeed"'; };
        var post = document.createElement('article');
        post.className = 'nf-post';
        post.dataset.pbIndex = newIdx;
        post.dataset.pbGalleryIndex = newIdx;
        post.innerHTML =
            '<div class="nf-media" title="Click to add photos">' +
                '<img class="nf-preview" src="" alt="">' +
                '<span class="nf-ph" aria-hidden="true"><i class="fas fa-camera"></i>Add photos</span>' +
                '<span class="nf-count" hidden></span>' +
            '</div>' +
            '<div class="nf-strip" data-pb-nested="true" data-pb-repeater="photos" data-pb-section="'+sectionId+'" data-pb-type="newsfeed">' +
                '<button type="button" class="pb-add-item nf-photo-add" title="Add a photo" aria-label="Add a photo"><i class="fas fa-plus"></i></button>' +
            '</div>' +
            '<div class="nf-body">' +
                '<div class="nf-meta"><span class="nf-tag"'+ed('tag')+'>' + esc(defaults.tag || 'News') + '</span>' +
                '<span class="nf-date"'+ed('date')+'>' + esc(defaults.date || '') + '</span></div>' +
                '<h3 class="nf-title"'+ed('title')+'>' + esc(defaults.title || 'New post title') + '</h3>' +
                '<p class="nf-excerpt"'+ed('body')+'>' + esc(defaults.body || 'Write a short update for your members.') + '</p>' +
            '</div>' +
            '<button class="pb-item-remove" title="Remove post" style="position:absolute;top:-8px;right:-8px;width:22px;height:22px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:13px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
        // the new post's photo strip reorders by drag like the posts themselves
        setTimeout(function() {
            var strip = post.querySelector('.nf-strip');
            if (strip) withSortable(function() { attachSortable(strip, sectionId, 'newsfeed'); });
        }, 0);
        return post;
    }

    return null;
}

function buildFeatureRowHtml(text, sectionId) {
    return '<div class="price-feature-row" data-pb-index="0" style="position:relative;">' +
        '<span class="price-feature-check">\u2713</span>' +
        '<span contenteditable="true" data-pb-section="'+sectionId+'" data-pb-field="text" data-pb-type="pricing">' + (text || 'New feature') + '</span>' +
        '<button class="pb-feature-remove" title="Remove" style="position:absolute;right:-6px;top:50%;transform:translateY(-50%);width:16px;height:16px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:11px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:5;">×</button>' +
    '</div>';
}

// ══════════════════════════════════════════════════════════
//  ICON PICKER
// ══════════════════════════════════════════════════════════
var _iconPickerEl = null;

function buildIconPicker() {
    var pop = document.createElement('div');
    pop.id  = 'pbIconPicker';
    pop.style.cssText =
        'position:absolute;z-index:99999;background:#1e1e1e;border:1px solid #444;' +
        'border-radius:8px;padding:10px;box-shadow:0 6px 24px rgba(0,0,0,.4);' +
        'display:none;flex-wrap:wrap;gap:6px;width:200px;' +
        'transform-origin:top left;transition:opacity .15s,transform .15s;';
    Object.keys(PB_ICON_SVGS).forEach(function(key) {
        var btn = document.createElement('button');
        btn.dataset.icon = key;
        btn.title = key.charAt(0).toUpperCase() + key.slice(1);
        btn.style.cssText = 'width:36px;height:36px;border-radius:6px;border:1px solid #555;background:transparent;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:background .1s;';
        btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#ccc" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' + PB_ICON_SVGS[key] + '</svg>';
        btn.addEventListener('mouseover', function() { btn.style.background = 'rgba(220,53,69,.25)'; });
        btn.addEventListener('mouseout',  function() { btn.style.background = 'transparent'; });
        pop.appendChild(btn);
    });
    document.body.appendChild(pop);
    return pop;
}

function openIconPicker(iconWrap, itemEl, sectionId, blockType) {
    var pop = document.getElementById('pbIconPicker') || buildIconPicker();

    var rect = iconWrap.getBoundingClientRect();
    pop.style.top     = (rect.bottom + window.scrollY + 6) + 'px';
    pop.style.left    = (rect.left   + window.scrollX) + 'px';
    pop.style.display = 'flex';
    pop.style.opacity = '0';
    pop.style.transform = 'scale(.92)';
    requestAnimationFrame(function() {
        pop.style.opacity   = '1';
        pop.style.transform = 'scale(1)';
    });

    _iconPickerEl = { wrap: iconWrap, item: itemEl, sid: sectionId, type: blockType };

    var newPop = pop.cloneNode(true);
    pop.parentNode.replaceChild(newPop, pop);
    Object.keys(PB_ICON_SVGS).forEach(function(key, i) {
        var btn = newPop.children[i];
        btn.addEventListener('mouseover', function() { btn.style.background = 'rgba(220,53,69,.25)'; });
        btn.addEventListener('mouseout',  function() { btn.style.background = 'transparent'; });
        btn.addEventListener('click', function(e) {
            e.stopPropagation();
            if (!_iconPickerEl) return;
            var w   = _iconPickerEl.wrap;
            var svg = w.querySelector('[data-pb-icon-svg]');
            if (svg)  svg.innerHTML = PB_ICON_SVGS[key];
            w.dataset.pbCurrentIcon = key;
            closeIconPicker();
            pushChange(_iconPickerEl.sid, _iconPickerEl.type, 0);
        });
    });
    newPop.addEventListener('click', function(e) { e.stopPropagation(); });
}

function closeIconPicker() {
    var pop = document.getElementById('pbIconPicker');
    if (pop) { pop.style.opacity = '0'; setTimeout(function(){ pop.style.display = 'none'; }, 150); }
    _iconPickerEl = null;
}

// ══════════════════════════════════════════════════════════
//  WIRE REPEATERS
// ══════════════════════════════════════════════════════════
window._pbFeaturesIconOverride = true;

// News & Updates: one photo tile in a post's strip. Its <img> is a nested
// repeater field (collectBlockData saves src), opened in the builder's picker.
function nfPhotoHtml(sectionId, postIdx, photoIdx, src) {
    return '<div class="nf-photo" data-pb-index="' + photoIdx + '">' +
        '<img src="' + String(src || '').replace(/"/g, '&quot;') + '" alt="" title="Click to replace · drag to reorder"' +
        ' data-pb-image="true" data-pb-section="' + sectionId + '" data-pb-field="src" data-pb-type="newsfeed"' +
        ' data-pb-folder="news" data-pb-gallery-index="' + postIdx + '">' +
        '<button class="pb-item-remove" title="Remove photo" style="position:absolute;top:-6px;right:-6px;width:18px;height:18px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:11px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>' +
    '</div>';
}

function wireRepeaters() {
    // "+" in a post's photo strip: add an empty photo tile and open the picker for it
    document.addEventListener('click', function(e) {
        var add = e.target.closest ? e.target.closest('.nf-photo-add') : null;
        if (!add) return;
        e.preventDefault(); e.stopPropagation();
        var strip = add.closest('[data-pb-repeater="photos"]'), post = strip && strip.closest('[data-pb-index]');
        if (!strip || !post) return;
        var n = strip.querySelectorAll(':scope > [data-pb-index]').length;
        add.insertAdjacentHTML('beforebegin', nfPhotoHtml(strip.dataset.pbSection, post.dataset.pbIndex || 0, n, ''));
        wireImageFields();
        var img = add.previousElementSibling && add.previousElementSibling.querySelector('img');
        if (img) img.click();
    });

    document.addEventListener('click', function(e) {
        var btn = e.target.closest('.pb-item-remove');
        if (!btn) return;
        e.stopPropagation();
        var item      = btn.closest('[data-pb-index]');
        var container = item && item.parentElement;
        if (!item || !container) return;
        var sid       = container.dataset.pbSection;
        var btype     = container.dataset.pbType;
        item.remove();
        reindexRepeater(container);
        sendNow(sid, btype);
    });

    document.addEventListener('click', function(e) {
        var btn = e.target.closest('.pb-add-item');
        if (!btn || btn.disabled) return;
        e.stopPropagation();
        var sid       = btn.dataset.pbSection;
        var btype     = btn.dataset.pbType;
        var rkey      = btn.dataset.pbRepeater;
        var defaults  = {};
        try { defaults = JSON.parse(btn.dataset.pbDefaults || '{}'); } catch(_) {}

        if (btn.dataset.pbGalleryAdd) {
            var container2 = document.querySelector('[data-pb-repeater="images"][data-pb-section="'+sid+'"]');
            if (!container2) return;
            var count = container2.querySelectorAll(':scope > [data-pb-index]').length;
            var max   = parseInt(btn.dataset.pbMax || 12);
            if (count >= max) return;
            toParent({
                type:          'pb_image_click',
                section_id:    parseInt(sid),
                block_type:    'gallery',
                field:         'src',
                folder:        'gallery',
                gallery_index: count,
                gallery_add:   true,
                rect:          { top: btn.getBoundingClientRect().top + window.scrollY, left: 0, width: 300, height: 200 }
            });
            return;
        }

        var container3 = document.querySelector('[data-pb-repeater="'+rkey+'"][data-pb-section="'+sid+'"]');
        if (!container3) return;
        var newItem = cloneDefaultItem(container3, defaults, btype, sid, rkey);
        if (!newItem) return;
        container3.appendChild(newItem);
        // Features/Pricing/Transformations items render with the .sr
        // (scroll-reveal) class, which starts at opacity:0 and only flips
        // visible once observed by the IntersectionObserver index.php sets
        // up once at page load. A freshly-appended item was never in that
        // initial pass, so without this it stayed invisible until reload.
        if (window.pbObserveScrollReveal) window.pbObserveScrollReveal(newItem);
        reindexRepeater(container3);
        wireEditableFields();
        wireIconPickers();
        // Transformations' items each carry two photo slots (before/after) —
        // no existing repeater needed per-item images added this way, so this
        // call was never here. wireImageFields() only attaches a listener to
        // images that haven't been wired yet (its own internal guard), so this
        // is a safe no-op for hero/features/pricing, which have no image
        // fields in their item templates.
        wireImageFields();
        var firstField = newItem.querySelector('[contenteditable="true"]');
        if (firstField) { firstField.focus(); selectAll(firstField); }
        sendNow(sid, btype);

        withSortable(function() { attachSortable(container3, sid, btype); });
    });

    document.querySelectorAll('[data-pb-repeater]').forEach(function(container) {
        var sid   = container.dataset.pbSection;
        var btype = container.dataset.pbType;
        withSortable(function() { attachSortable(container, sid, btype); });
    });

    wireIconPickers();

    document.addEventListener('click', function(e) {
        var pop = document.getElementById('pbIconPicker');
        if (pop && pop.style.display !== 'none' && !pop.contains(e.target)) closeIconPicker();
    });
}

function wireIconPickers() {
    document.querySelectorAll('[data-pb-icon-picker="true"]:not([data-pb-icon-wired])').forEach(function(wrap) {
        wrap.dataset.pbIconWired = '1';
        wrap.addEventListener('click', function(e) {
            e.stopPropagation();
            var item = wrap.closest('[data-pb-index]');
            var container = item && item.parentElement;
            var sid   = container ? container.dataset.pbSection : '';
            var btype = container ? container.dataset.pbType    : 'features';
            openIconPicker(wrap, item, sid, btype);
        });
    });
}

// ══════════════════════════════════════════════════════════
//  NESTED FEATURE REPEATER
// ══════════════════════════════════════════════════════════
function wireNestedFeatureRepeaters() {
    document.addEventListener('click', function(e) {
        var btn = e.target.closest('.pb-tier-flag');
        if (!btn) return;
        e.stopPropagation();
        var tierItem = btn.closest('[data-pb-index]');
        var container = tierItem && tierItem.closest('[data-pb-repeater="tiers"]');
        if (!tierItem || !container) return;
        var isOn = btn.classList.toggle('pb-flag-on');
        btn.textContent = isOn ? '\u2605 Most Popular' : 'Mark as Popular';
        tierItem.classList.toggle('price-card-featured', isOn);
        sendNow(container.dataset.pbSection, container.dataset.pbType);
    });

    document.addEventListener('click', function(e) {
        var btn = e.target.closest('.pb-add-feature-row');
        if (!btn) return;
        e.stopPropagation();
        var tierItem = btn.closest('[data-pb-index]');
        var tiersContainer = tierItem && tierItem.closest('[data-pb-repeater="tiers"]');
        var featuresContainer = tierItem && tierItem.querySelector(':scope > [data-pb-nested="true"]');
        if (!tierItem || !tiersContainer || !featuresContainer) return;

        var row = document.createElement('div');
        row.innerHTML = buildFeatureRowHtml('New feature', tiersContainer.dataset.pbSection);
        var rowEl = row.firstChild;
        featuresContainer.appendChild(rowEl);
        reindexRepeater(featuresContainer);
        wireEditableFields();

        var firstField = rowEl.querySelector('[contenteditable="true"]');
        if (firstField) { firstField.focus(); selectAll(firstField); }

        sendNow(tiersContainer.dataset.pbSection, tiersContainer.dataset.pbType);
        withSortable(function() { attachSortable(featuresContainer, tiersContainer.dataset.pbSection, tiersContainer.dataset.pbType); });
    });

    document.addEventListener('click', function(e) {
        var btn = e.target.closest('.pb-feature-remove');
        if (!btn) return;
        e.stopPropagation();
        var row = btn.closest('[data-pb-index]');
        var featuresContainer = row && row.closest('[data-pb-nested="true"]');
        var tiersContainer = featuresContainer && featuresContainer.closest('[data-pb-repeater="tiers"]');
        if (!row || !featuresContainer || !tiersContainer) return;
        row.remove();
        reindexRepeater(featuresContainer);
        sendNow(tiersContainer.dataset.pbSection, tiersContainer.dataset.pbType);
    });
}

function attachSortable(container, sid, btype) {
    if (!container || container._pbSortable) return;
    container._pbSortable = true;
    new Sortable(container, {
        animation:    150,
        handle:       '[data-pb-index]',
        filter:       '.pb-add-item,.pb-item-remove',
        ghostClass:   'pb-sortable-ghost',
        chosenClass:  'pb-sortable-chosen',
        onEnd: function() {
            reindexRepeater(container);
            sendNow(sid, btype);
        }
    });
}

window.addEventListener('message', function(e) {
    if (!e.data || e.data.type !== 'pb_image_selected' || !e.data.gallery_add) return;
    var sid  = e.data.section_id;
    var src  = e.data.src;
    var alt  = e.data.alt || '';
    var gIdx = e.data.gallery_index;

    var container = document.querySelector('[data-pb-repeater="images"][data-pb-section="'+sid+'"]');
    if (!container) return;

    var div = document.createElement('div');
    div.className = 'showcase-item sr';
    div.dataset.pbIndex        = gIdx;
    div.dataset.pbGalleryIndex = gIdx;
    div.style.position = 'relative';
    div.innerHTML =
        '<img src="'+src+'" alt="'+alt+'" loading="lazy"' +
        ' data-pb-section="'+sid+'" data-pb-field="src" data-pb-type="gallery"' +
        ' data-pb-image="true" data-pb-folder="gallery" data-pb-gallery-index="'+gIdx+'"/>' +
        '<span class="showcase-label" contenteditable="true"' +
        ' data-pb-section="'+sid+'" data-pb-field="label" data-pb-type="gallery">New Image</span>' +
        '<button class="pb-item-remove" title="Remove image"' +
        ' style="position:absolute;top:4px;right:4px;width:22px;height:22px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:14px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
    container.appendChild(div);
    reindexRepeater(container);
    wireEditableFields();
    wireImageFields();
    wireImageResize();

    if (!window._pbImageOverrides) window._pbImageOverrides = {};
    window._pbImageOverrides[sid + '_src_' + gIdx] = { src: src, alt: alt, gallery_index: gIdx };
    var msg = buildMsgWithImages(parseInt(sid), 'gallery');
    pushUndo(msg);
    toParent(msg);
}, false);

// ══════════════════════════════════════════════════════════
//  SPRINT 3b.2 — DRAG IMAGE FROM UPLOADS PANEL ONTO CANVAS
// ══════════════════════════════════════════════════════════
var _imgDragActive    = false;
var _pendingDropImage = null;   // { src, alt }
var _imgDropTargetId  = null;   // currently highlighted section_id
var _imgDropToastTimer = null;
var _hoveredFrame     = null;   // Sprint 23 — frame element currently highlighted for fill

// Sprint 23 — find the topmost frame element (.pb-ff-img with frame_kind) whose
// bounding rect contains the given viewport coordinates. Only searches within
// the given block (or the whole document if block is null).
function pbFindFrameAt(x, y, block) {
    var candidates = (block || document).querySelectorAll('.pb-ff-el');
    // Walk in reverse z-order (last child = highest z)
    var arr = Array.prototype.slice.call(candidates);
    for (var ci = arr.length - 1; ci >= 0; ci--) {
        var cel = arr[ci];
        var img = cel.querySelector('.pb-ff-img');
        if (!img) continue;
        var ts0 = parseTextStyle(cel.getAttribute('data-pb-text-style') || '{}');
        if (!ts0.frame_kind && !ts0.radius) continue; // only frames (frame_kind or rounded image)
        var br = cel.getBoundingClientRect();
        if (x >= br.left && x <= br.right && y >= br.top && y <= br.bottom) return cel;
    }
    return null;
}

// Add / remove the frame-fill hover highlight CSS class
(function() {
    var fst = document.createElement('style');
    fst.textContent = '.pb-frame-drag-over{outline:3px solid #a78bfa!important;outline-offset:3px;}';
    document.head.appendChild(fst);
})();
function pbSetFrameHover(el) {
    if (_hoveredFrame && _hoveredFrame !== el) _hoveredFrame.classList.remove('pb-frame-drag-over');
    _hoveredFrame = el;
    if (el) el.classList.add('pb-frame-drag-over');
}

// Direct children of the sections wrapper only — getPageSections() also
// returns the nested Quote div (lives inside the About section's markup,
// not as a sibling), same caveat documented in injectInsertGaps(). Mirror
// that filter here so the nested Quote div can't win an image drop hit-test.
function getTopLevelSectionEls() {
    var sections = getPageSections();
    if (!sections.length) return sections;
    var wrapper = document.getElementById('pb-sections-flex') || sections[0].parentElement;
    if (!wrapper) return sections;
    return sections.filter(function(el) { return el.parentElement === wrapper; });
}

function clearImgDropTargetHighlight() {
    document.querySelectorAll('.pb-img-drop-target').forEach(function(el) {
        el.classList.remove('pb-img-drop-target');
    });
}

function showImgDropToast(text) {
    var t = document.getElementById('pbImgDropToast');
    if (!t) {
        t = document.createElement('div');
        t.id = 'pbImgDropToast';
        t.style.cssText =
            'position:fixed;left:50%;bottom:28px;transform:translateX(-50%);' +
            'background:#1e1e1e;color:#fff;font-family:sans-serif;font-size:.8rem;' +
            'font-weight:600;padding:8px 16px;border-radius:8px;z-index:999999;' +
            'box-shadow:0 4px 16px rgba(0,0,0,.35);pointer-events:none;' +
            'opacity:0;transition:opacity .15s ease;white-space:nowrap;';
        document.body.appendChild(t);
    }
    t.textContent = text;
    clearTimeout(_imgDropToastTimer);
    requestAnimationFrame(function() { t.style.opacity = '1'; });
    _imgDropToastTimer = setTimeout(function() {
        t.style.opacity = '0';
    }, 2200);
}

// Append a new gallery card from a dropped image — mirrors the DOM the
// gallery_add pb_image_selected listener builds above (same markup,
// classes, and re-wiring calls), since drop must land in the same
// editable/visible state as the existing click-to-add flow.
function appendGalleryImageFromDrop(sid, src, alt) {
    var container = document.querySelector('[data-pb-repeater="images"][data-pb-section="'+sid+'"]');
    if (!container) return false;

    var count = container.querySelectorAll(':scope > [data-pb-index]').length;
    var addBtn = container.parentElement && container.parentElement.querySelector('.pb-add-item[data-pb-gallery-add]');
    var max = addBtn ? parseInt(addBtn.dataset.pbMax || 12) : 12;
    if (count >= max) {
        showImgDropToast('Gallery is full (max ' + max + ')');
        return false;
    }

    var gIdx = count;
    var div = document.createElement('div');
    div.className = 'showcase-item sr';
    div.dataset.pbIndex        = gIdx;
    div.dataset.pbGalleryIndex = gIdx;
    div.style.position = 'relative';
    div.innerHTML =
        '<img src="'+src+'" alt="'+(alt||'')+'" loading="lazy"' +
        ' data-pb-section="'+sid+'" data-pb-field="src" data-pb-type="gallery"' +
        ' data-pb-image="true" data-pb-folder="gallery" data-pb-gallery-index="'+gIdx+'"/>' +
        '<span class="showcase-label" contenteditable="true"' +
        ' data-pb-section="'+sid+'" data-pb-field="label" data-pb-type="gallery">New Image</span>' +
        '<button class="pb-item-remove" title="Remove image"' +
        ' style="position:absolute;top:4px;right:4px;width:22px;height:22px;border-radius:50%;background:#dc3545;color:#fff;border:none;font-size:14px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;">×</button>';
    container.appendChild(div);
    reindexRepeater(container);
    wireEditableFields();
    wireImageFields();
    wireImageResize();

    if (!window._pbImageOverrides) window._pbImageOverrides = {};
    window._pbImageOverrides[sid + '_src_' + gIdx] = { src: src, alt: alt || '', gallery_index: gIdx };
    var msg = buildMsgWithImages(parseInt(sid), 'gallery');
    pushUndo(msg);
    toParent(msg);
    return true;
}

// Set a single-image field (hero bg_image, text_image image) — same
// override + element-update + save path as the existing pb_image_selected
// (non-gallery) handler above, just entered from a drop instead of a click.
function setSingleImageFieldFromDrop(sid, blockType, field, src, alt) {
    var imgEl = document.querySelector(
        '[data-pb-image="true"][data-pb-section="'+sid+'"][data-pb-field="'+field+'"]'
    );
    if (imgEl) {
        imgEl.src = src;
        imgEl.alt = alt || '';
        if (field === 'bg_image') {
            var bgImg = document.querySelector('.hero-bg img');
            if (bgImg) { bgImg.src = src; }
        }
    }

    if (!window._pbImageOverrides) window._pbImageOverrides = {};
    window._pbImageOverrides[sid + '_' + field] = { src: src, alt: alt || '', gallery_index: null };
    var msg = buildMsgWithImages(parseInt(sid), blockType);
    pushUndo(msg);
    toParent(msg);
}

window.addEventListener('message', function(e) {
    if (!e.data || !e.data.type) return;

    if (e.data.type === 'pb_img_drag_start') {
        _imgDragActive    = true;
        _pendingDropImage = { src: e.data.src, alt: e.data.alt || '' };
        return;
    }

    if (e.data.type === 'pb_img_dragover_y') {
        if (!_imgDragActive) return;
        var y = e.data.y, x = e.data.x;
        var sections = getTopLevelSectionEls();
        var matchEl  = null;
        for (var i = 0; i < sections.length; i++) {
            var r = sections[i].getBoundingClientRect();
            if (y >= r.top && y <= r.bottom) { matchEl = sections[i]; break; }
        }
        clearImgDropTargetHighlight();
        if (matchEl) {
            matchEl.classList.add('pb-img-drop-target');
            _imgDropTargetId = matchEl.dataset.pbSectionId;
            // Sprint 23 — also check if cursor is hovering a frame element inside this section
            // so we can highlight it as the fill target instead of adding a new element.
            var hoveredFrame = (x !== undefined && y !== undefined)
                ? pbFindFrameAt(x, y, matchEl)
                : null;
            pbSetFrameHover(hoveredFrame);
        } else {
            _imgDropTargetId = null;
            pbSetFrameHover(null);
        }
        return;
    }

    if (e.data.type === 'pb_img_drag_end') {
        _imgDragActive    = false;
        _pendingDropImage = null;
        clearImgDropTargetHighlight();
        pbSetFrameHover(null);
        return;
    }

    if (e.data.type === 'pb_img_drop') {
        var targetEl = _imgDropTargetId
            ? document.querySelector('[data-pb-section-id="'+_imgDropTargetId+'"]')
            : null;
        clearImgDropTargetHighlight();
        pbSetFrameHover(null);

        if (!_imgDropTargetId || !targetEl) {
            _imgDropTargetId = null;
            return;
        }

        var dropSid       = _imgDropTargetId;
        var dropBlockType = targetEl.dataset.pbSectionType;
        var dropSrc       = e.data.src;
        var dropAlt       = e.data.alt || '';
        _imgDropTargetId  = null;

        // Sprint 23 — check if the drop landed on a frame element (image with frame_kind),
        // in a Freeform block or placed on any other section. If so, fill that frame
        // with the dragged image instead of adding a new element.
        if (e.data.x !== undefined && e.data.y !== undefined) {
            var hitFrame = pbFindFrameAt(e.data.x, e.data.y, targetEl);
            if (hitFrame) {
                var feid = parseInt(hitFrame.dataset.pbElementId, 10);
                var fimg = hitFrame.querySelector('.pb-ff-img');
                if (fimg) { fimg.src = dropSrc; fimg.alt = dropAlt; }
                // Remove placeholder if present
                var fph = hitFrame.querySelector('.pb-frame-empty');
                if (fph) fph.remove();
                toParent({ type: 'pb_ff_image', element_id: feid, image_src: dropSrc, image_alt: dropAlt });
                pushFfSnapshot();
                return;
            }
        }

        switch (dropBlockType) {
            case 'hero':
                setSingleImageFieldFromDrop(dropSid, 'hero', 'bg_image', dropSrc, dropAlt);
                break;
            case 'text_image':
                setSingleImageFieldFromDrop(dropSid, 'text_image', 'image', dropSrc, dropAlt);
                break;
            case 'gallery':
                appendGalleryImageFromDrop(dropSid, dropSrc, dropAlt);
                break;
            default:
                // Freeform, and every section without its own photo slot: place the
                // photo where it was dropped, as an element on that section
                var dHost = pbHostOf(targetEl), dHid = pbHostSid(dHost);
                if (!dHid) break;
                var dPt = (e.data.x !== undefined) ? pbDropPointIn(dHost, e.data.x, e.data.y) : { x: 24, y: 24 };
                window._pbLastFreeformId = dHid;
                pbFlashFreeform(dHost);
                toParent({ type: 'pb_ff_add', section_id: dHid,
                           element_type: 'image', image_src: dropSrc, image_alt: dropAlt,
                           pos_x: dPt.x, pos_y: dPt.y });
                break;
        }
        return;
    }
});

// ══════════════════════════════════════════════════════════
//  SECTION HOVER TOOLBAR
// ══════════════════════════════════════════════════════════
var _toolbarEl    = null;
var _toolbarTimer = null;
var BLOCK_LABELS  = {
    hero:'Hero', stats:'Stats', text_image:'About / Text+Image',
    quote:'Quote', features:'Features', gallery:'Gallery',
    location:'Location', spacer:'Spacer', pricing:'Pricing Table',
    freeform:'Freeform'
};
// Label for a block type: block_meta.php's label (window.PB_BLOCK_META, set by
// index.php), so newer blocks never show a raw key like "top_trainer".
function pbSectionLabel(type) {
    var m = window.PB_BLOCK_META && window.PB_BLOCK_META[type];
    return (m && m.label) || BLOCK_LABELS[type] || type || 'Section';
}

// Hover toolbar: label, drag handle, freeform add buttons and "⋯", which opens
// the same section menu as right-clicking the section (Move / Archive / Delete).
function buildToolbar() {
    var el = document.createElement('div');
    el.id = 'pbSectionToolbar';
    el.innerHTML =
        '<span class="pb-tb-label" id="pbTbLabel"></span>' +
        '<button class="pb-tb-btn pb-tb-drag-handle" title="Drag to reorder" style="cursor:grab;"><i class="fas fa-grip-vertical"></i></button>' +
        '<span class="pb-tb-sep pb-tb-ff" style="display:none;"></span>' +
        '<button class="pb-tb-btn pb-tb-ff" id="pbTbAddText" title="Add text element" style="display:none;"><i class="fas fa-font"></i> Text</button>' +
        '<button class="pb-tb-btn pb-tb-ff" id="pbTbAddImage" title="Add image element" style="display:none;"><i class="fas fa-image"></i> Image</button>' +
        '<span class="pb-tb-sep"></span>' +
        '<button class="pb-tb-btn pb-tb-more" id="pbTbMore" title="Section actions (or right-click the section)" aria-haspopup="menu" aria-label="Section actions"><i class="fas fa-ellipsis"></i></button>';
    document.body.appendChild(el);

    document.getElementById('pbTbMore').addEventListener('click', function(e) {
        e.stopPropagation();
        if (!_toolbarEl) return;
        var r = this.getBoundingClientRect();
        pbOpenSectionMenu(_toolbarEl, r.left, r.bottom + 6);
    });

    // F3a — "add element" buttons: a text box or image placed on this section
    // (a Freeform block, or the element layer of any other section)
    function addToHovered(type) {
        var host = pbHostOf(pbTopSection(_toolbarEl)), hid = pbHostSid(host);
        if (!hid) return;
        window._pbLastFreeformId = hid;
        pbFlashFreeform(host);
        toParent({ type:'pb_ff_add', section_id: hid, element_type: type });
    }
    document.getElementById('pbTbAddText').addEventListener('click', function() { addToHovered('text'); });
    document.getElementById('pbTbAddImage').addEventListener('click', function() { addToHovered('image'); });

    return el;
}

function positionToolbar(section) {
    var tb   = document.getElementById('pbSectionToolbar');
    if (!tb) tb = buildToolbar();
    var rect = section.getBoundingClientRect();
    var type = section.dataset.pbSectionType;

    var lbl = document.getElementById('pbTbLabel');
    if (lbl) lbl.textContent = pbSectionLabel(type);

    // F3a — "+ Text / + Image" on every section that can hold elements
    var canAdd = !!pbHostOf(pbTopSection(section));
    var ffEls = document.querySelectorAll('#pbSectionToolbar .pb-tb-ff');
    for (var fi = 0; fi < ffEls.length; fi++) {
        ffEls[fi].style.display = canAdd ? '' : 'none';
    }

    var top  = rect.top + window.scrollY - 42;
    var left = rect.left + window.scrollX + 12;
    tb.style.top     = Math.max(8, top) + 'px';
    tb.style.left    = left + 'px';
    tb.style.display = 'flex';
    tb.style.opacity = '1';

    _toolbarEl = section;
    // (Hovering no longer picks the target for sidebar adds — every section can
    // take elements now, and the mouse crosses several on its way to the
    // sidebar. A click in a section does; see pbPickTargetFreeform.)
}

function hideToolbar(immediate) {
    var tb = document.getElementById('pbSectionToolbar');
    if (!tb) return;
    if (immediate) {
        tb.style.display = 'none';
    } else {
        tb.style.opacity = '0';
        setTimeout(function() { if (tb) tb.style.display = 'none'; }, 150);
    }
    _toolbarEl = null;
}

// ══════════════════════════════════════════════════════════
//  SECTION MENU — right-click a section, or its toolbar's "⋯"
// ══════════════════════════════════════════════════════════
// Move up / down post the same {pb_reorder} message a toolbar drag does;
// Archive / Delete post {pb_archive} / {pb_delete} (page_builder.php).
// The parent deletes without asking, so Delete confirms inside the menu.
var _secMenu = null, _secMenuTarget = null;

function pbSectionsInOrder() {
    // visual order: sections render by flex `order`, not DOM position
    return getPageSections().sort(function(a, b) {
        return a.getBoundingClientRect().top - b.getBoundingClientRect().top;
    });
}

function pbMoveSection(section, dir) {
    var list = pbSectionsInOrder(), i = list.indexOf(section), j = i + dir;
    if (i < 0 || j < 0 || j >= list.length) return;
    list.splice(j, 0, list.splice(i, 1)[0]);
    var order = list.map(function(s, k) {
        s.style.order = (k + 1) * 10;
        return { section_id: parseInt(s.dataset.pbSectionId, 10), display_order: (k + 1) * 10 };
    });
    toParent({ type: 'pb_reorder', order: order });
    scheduleGapInjection();
    section.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

function pbSecMenuItem(act, icon, label, opts) {
    opts = opts || {};
    return '<button type="button" role="menuitem" class="pb-sm-item' + (opts.danger ? ' pb-sm-item--danger' : '') + '" data-sec-act="' + act + '"' +
           (opts.disabled ? ' disabled' : '') + '><i class="fas ' + icon + '" aria-hidden="true"></i><span>' + label +
           (opts.note ? '<small>' + opts.note + '</small>' : '') + '</span></button>';
}

function pbRenderSectionMenu(confirming) {
    var sec = _secMenuTarget;
    if (!sec || !_secMenu) return;
    var type = sec.dataset.pbSectionType;
    var meta = window.PB_BLOCK_META && window.PB_BLOCK_META[type];
    var label = String(pbSectionLabel(type)).replace(/[&<>"']/g, function(c) { return '&#' + c.charCodeAt(0) + ';'; });
    var html = '<div class="pb-sm-head"><i class="fas ' + ((meta && meta.icon) || 'fa-square') + '" aria-hidden="true"></i><span>' + label + '</span></div>';
    if (confirming) {
        html += '<div class="pb-sm-confirm"><strong>Delete this section?</strong>It comes off the page for good. Archive it instead to keep it for later.</div>' +
                '<div class="pb-sm-actions">' +
                    '<button type="button" class="pb-sm-btn" data-sec-act="cancel">Cancel</button>' +
                    '<button type="button" class="pb-sm-btn pb-sm-btn--danger" data-sec-act="confirm-delete">Delete</button>' +
                '</div>';
    } else {
        var list = pbSectionsInOrder(), i = list.indexOf(sec);
        html += pbSecMenuItem('up', 'fa-arrow-up', 'Move up', { disabled: i <= 0 }) +
                pbSecMenuItem('down', 'fa-arrow-down', 'Move down', { disabled: i < 0 || i >= list.length - 1 });
        if (pbHostOf(pbTopSection(sec))) {
            html += '<hr>' + pbSecMenuItem('add-text', 'fa-font', 'Add text') + pbSecMenuItem('add-image', 'fa-image', 'Add image');
        }
        // Background color of the section (saved in its block_data as _section.bg)
        var curBg = (pbSectionStyle(sec).bg || '').toLowerCase();
        html += '<hr><div class="pb-sm-label">Background</div><div class="pb-sm-swatches">';
        PB_SECTION_BGS.forEach(function(s) {
            html += '<button type="button" class="pb-sm-sw' + (s[0] === '' ? ' pb-sm-sw--none' : '') +
                    (s[0] === curBg ? ' is-on' : '') + '" data-sec-bg="' + s[0] + '" title="' + s[1] + '"' +
                    (s[0] ? ' style="background:' + s[0] + '"' : '') + '></button>';
        });
        html += '<label class="pb-sm-sw pb-sm-sw--custom' + (curBg && !PB_SECTION_BGS.some(function(s) { return s[0] === curBg; }) ? ' is-on' : '') +
                '" title="Custom color"><input type="color" data-sec-bg-custom value="' + (curBg || '#ffffff') + '"></label></div>';
        html += '<hr>' +
                pbSecMenuItem('archive', 'fa-box-archive', 'Archive', { note: 'Off the live site. Restore it from Sections.' }) +
                pbSecMenuItem('delete', 'fa-trash-can', 'Delete…', { danger: true });
    }
    _secMenu.innerHTML = html;
    var first = _secMenu.querySelector('button:not([disabled])' + (confirming ? '[data-sec-act="cancel"]' : ''));
    if (first) first.focus({ preventScroll: true });
}

function pbBuildSectionMenu() {
    var m = document.createElement('div');
    m.id = 'pbSecMenu';
    m.setAttribute('role', 'menu');
    m.setAttribute('aria-label', 'Section actions');
    document.body.appendChild(m);

    m.addEventListener('mousedown', function(e) { e.stopPropagation(); });
    m.addEventListener('click', function(e) {
        e.stopPropagation();
        var sw = e.target.closest ? e.target.closest('[data-sec-bg]') : null;
        if (sw && _secMenuTarget) {   // background swatch — the menu stays open to try others
            pbSetSectionBg(_secMenuTarget, sw.getAttribute('data-sec-bg'));
            pbRenderSectionMenu(false);
            return;
        }
        var b = e.target.closest ? e.target.closest('[data-sec-act]') : null;
        if (!b || b.disabled || !_secMenuTarget) return;
        var sec = _secMenuTarget, sid = parseInt(sec.dataset.pbSectionId, 10), act = b.getAttribute('data-sec-act');
        if (act === 'delete') { pbRenderSectionMenu(true); return; }
        if (act === 'cancel') { pbRenderSectionMenu(false); return; }
        pbCloseSectionMenu();
        if (act === 'up' || act === 'down') { pbMoveSection(sec, act === 'up' ? -1 : 1); return; }
        if (act === 'add-text' || act === 'add-image') {
            var host = pbHostOf(pbTopSection(sec)), hid = pbHostSid(host);
            if (!hid) return;
            window._pbLastFreeformId = hid;
            pbFlashFreeform(host);
            toParent({ type: 'pb_ff_add', section_id: hid, element_type: act === 'add-text' ? 'text' : 'image' });
            return;
        }
        hideToolbar(true);
        removeSectionOutline(sec);
        if (act === 'archive') toParent({ type: 'pb_archive', section_id: sid });
        else if (act === 'confirm-delete') toParent({ type: 'pb_delete', section_id: sid });
    });
    m.addEventListener('keydown', function(e) {
        var items = Array.prototype.slice.call(m.querySelectorAll('button:not([disabled])'));
        var i = items.indexOf(document.activeElement);
        if (e.key === 'Escape' || e.key === 'Tab') { e.preventDefault(); pbCloseSectionMenu(); return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            var n = items.length; if (!n) return;
            items[e.key === 'ArrowDown' ? (i + 1) % n : (i - 1 + n) % n].focus();
        }
    });
    // custom background color: shown live while picking, saved once it settles
    m.addEventListener('input', function(e) {
        var inp = e.target.closest ? e.target.closest('[data-sec-bg-custom]') : null;
        if (!inp || !_secMenuTarget) return;
        pbSetSectionBg(_secMenuTarget, inp.value, 500);
        m.querySelectorAll('.pb-sm-sw').forEach(function(s) { s.classList.toggle('is-on', s.contains(inp)); });
    });
    return m;
}

// Section background swatches: [color, name] — '' = the section's own design.
var PB_SECTION_BGS = [
    ['', 'Default'], ['#ffffff', 'White'], ['#f8f8f8', 'Light gray'], ['#fef2f2', 'Soft red'],
    ['#dc3545', 'Red'], ['#1f2937', 'Charcoal'], ['#0d0d0d', 'Black']
];

function pbSectionStyle(sec) {
    try { return JSON.parse(sec.getAttribute('data-pb-sec-style') || '{}') || {}; } catch (e) { return {}; }
}

// Set (or with '' clear) a section's background; saved with the section's content.
function pbSetSectionBg(sec, color, delay) {
    var sid = sec.dataset.pbSectionId, type = sec.dataset.pbSectionType;
    if (!sid || sid === '0' || !type) return;
    color = /^#[0-9a-f]{6}$/i.test(color || '') ? color.toLowerCase() : '';
    if (color) {
        sec.setAttribute('data-pb-sec-style', JSON.stringify({ bg: color }));
        sec.style.background = color;
    } else {
        sec.removeAttribute('data-pb-sec-style');
        sec.style.removeProperty('background');
    }
    if (delay) pushChange(sid, type, delay); // the custom picker fires while you drag in it
    else sendNow(sid, type);
}

function pbOpenSectionMenu(section, x, y) {
    if (!_secMenu) _secMenu = pbBuildSectionMenu();
    if (_secMenuTarget && _secMenuTarget !== section && _secMenuTarget !== _toolbarEl) removeSectionOutline(_secMenuTarget);
    _secMenuTarget = section;
    addSectionOutline(section);
    pbRenderSectionMenu(false);
    _secMenu.classList.add('is-open');
    _secMenu.style.left = '0'; _secMenu.style.top = '0'; // measure first, then keep it on screen
    var w = _secMenu.offsetWidth, h = _secMenu.offsetHeight;
    _secMenu.style.left = Math.max(8, Math.min(x, window.innerWidth  - w - 8)) + 'px';
    _secMenu.style.top  = Math.max(8, Math.min(y, window.innerHeight - h - 8)) + 'px';
}

function pbCloseSectionMenu() {
    if (!_secMenu || !_secMenu.classList.contains('is-open')) return;
    _secMenu.classList.remove('is-open');
    if (_secMenuTarget && _secMenuTarget !== _toolbarEl) removeSectionOutline(_secMenuTarget);
    _secMenuTarget = null;
}

function wireSectionToolbars() {
    document.querySelectorAll('[data-pb-section-id]').forEach(function(section) {
        if (section._pbToolbarWired) return; // Sprint 26 — safe to re-call after injecting a new section
        section._pbToolbarWired = true;
        section.style.position = 'relative';

        section.addEventListener('mouseenter', function() {
            clearTimeout(_toolbarTimer);
            positionToolbar(section);
            addSectionOutline(section);
        });

        section.addEventListener('mouseleave', function(e) {
            var tb = document.getElementById('pbSectionToolbar');
            if (tb && tb.contains(e.relatedTarget)) return;
            _toolbarTimer = setTimeout(function() {
                hideToolbar();
                removeSectionOutline(section);
            }, 200);
        });
    });

    // Sprint 26 — these two are global delegated listeners, only ever bound
    // once (a static flag on the function itself, so re-calling this after
    // injecting a new section only re-runs the per-element loop above).
    if (wireSectionToolbars._globalWired) return;
    wireSectionToolbars._globalWired = true;

    // Right-click anywhere on a section opens the section menu. Freeform
    // elements keep their own menu, and text being typed keeps the browser's
    // (spelling, copy, paste).
    document.addEventListener('contextmenu', function(e) {
        var t = e.target;
        if (!t || !t.closest) return;
        if (t.closest('#pbSecMenu, #pbSectionToolbar')) { e.preventDefault(); return; }
        if (t.closest('.pb-ff-el')) { pbCloseSectionMenu(); return; }
        var ed = t.closest('[contenteditable="true"]');
        if (ed && document.activeElement === ed) { pbCloseSectionMenu(); return; }
        var sec = t.closest('[data-pb-section-id]');
        if (!sec) { pbCloseSectionMenu(); return; }
        e.preventDefault();
        pbOpenSectionMenu(sec, e.clientX, e.clientY);
    });
    document.addEventListener('mousedown', function(e) {
        if (_secMenu && !_secMenu.contains(e.target)) pbCloseSectionMenu();
    });
    document.addEventListener('keydown', function(e) { if (e.key === 'Escape') pbCloseSectionMenu(); });
    window.addEventListener('resize', pbCloseSectionMenu);
    window.addEventListener('blur', function() {
        // the native color picker of the Background row takes focus — keep the menu
        if (_secMenu && _secMenu.contains(document.activeElement)) return;
        pbCloseSectionMenu();
    });

    document.addEventListener('mouseover', function(e) {
        var tb = document.getElementById('pbSectionToolbar');
        if (!tb) return;
        if (tb.contains(e.target)) {
            clearTimeout(_toolbarTimer);
        }
    });
    document.addEventListener('mouseout', function(e) {
        var tb = document.getElementById('pbSectionToolbar');
        if (!tb || !_toolbarEl) return;
        if (tb.contains(e.target) && !tb.contains(e.relatedTarget)) {
            if (!_toolbarEl.contains(e.relatedTarget)) {
                _toolbarTimer = setTimeout(function() {
                    hideToolbar();
                    if (_toolbarEl) removeSectionOutline(_toolbarEl);
                }, 200);
            }
        }
    });
}

function addSectionOutline(section) {
    section.style.outline = '2px dashed rgba(220,53,69,.6)';
    section.style.outlineOffset = '-2px';
}
function removeSectionOutline(section) {
    section.style.outline = '';
    section.style.outlineOffset = '';
}

// ══════════════════════════════════════════════════════════
//  WIRE contenteditable ELEMENTS
// ══════════════════════════════════════════════════════════
function wireEditableFields() {
    document.querySelectorAll('[contenteditable="true"][data-pb-section][data-pb-field]').forEach(function(el) {
        if (el._pbFieldWired) return; // Sprint 26 — safe to re-call after injecting a new section
        el._pbFieldWired = true;
        var sid  = el.dataset.pbSection;
        var type = el.dataset.pbType;

        if (!el.dataset.pbRichtext) {
            el.addEventListener('keydown', function(e) {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                // the address keeps line breaks; other one-line texts finish on Enter
                if (el.dataset.pbMultiline) document.execCommand('insertLineBreak');
                else el.blur();
            });
        }

        el.addEventListener('input',  function() { pushChange(sid, type, 400); });
        el.addEventListener('focus',  function() { el._pbFocusText = pbFieldText(el); });
        el.addEventListener('blur',   function() {
            // save only when the text changed — clicking a text to style it (or
            // just looking) used to save it and flag the page "Unpublished changes"
            if (pbFieldText(el) !== el._pbFocusText) sendNow(sid, type);
            setTimeout(function() { toParent({ type: 'pb_toolbar_hide' }); }, 180);
        });

        el.addEventListener('paste', function(e) {
            if (el.dataset.pbRichtext) return;
            e.preventDefault();
            var text = (e.clipboardData || window.clipboardData).getData('text/plain');
            document.execCommand('insertText', false, text);
        });
    });

    // Sprint 26 — global delegated listener, bind once only (static flag).
    if (wireEditableFields._selChangeWired) return;
    wireEditableFields._selChangeWired = true;

    document.addEventListener('selectionchange', function() {
        var sel = window.getSelection();
        if (!sel || sel.isCollapsed || !sel.rangeCount) {
            toParent({ type: 'pb_toolbar_hide' });
            return;
        }
        var range    = sel.getRangeAt(0);
        var ancestor = range.commonAncestorContainer;
        var el       = ancestor.nodeType === 3 ? ancestor.parentElement : ancestor;
        var richEl   = el ? el.closest('[contenteditable="true"][data-pb-richtext]') : null;
        if (!richEl) {
            toParent({ type: 'pb_toolbar_hide' });
            return;
        }
        var rect = range.getBoundingClientRect();
        if (!rect || !rect.width) {
            toParent({ type: 'pb_toolbar_hide' });
            return;
        }
        var activeFormats = {
            bold:       document.queryCommandState('bold'),
            italic:     document.queryCommandState('italic'),
            underline:  document.queryCommandState('underline')
        };
        toParent({
            type: 'pb_toolbar_show',
            rect: { top: rect.top, left: rect.left, width: rect.width, height: rect.height, bottom: rect.bottom },
            activeFormats: activeFormats
        });
    });
}

// ══════════════════════════════════════════════════════════
//  KEYBOARD SHORTCUTS
// ══════════════════════════════════════════════════════════
// Make sure the canvas (this iframe) holds keyboard focus, so Ctrl+Z is
// captured HERE. The drag handler calls preventDefault(), which otherwise
// stops the iframe from taking focus — and window.focus() alone is unreliable
// in Chrome, so we focus a real focusable element (the body).
document.addEventListener('mousedown', function(e) {
    if (e && e.target && e.target.closest && e.target.closest('#pbTextToolbar')) return; // toolbar keeps its own focus
    var ae = document.activeElement;
    // don't steal focus while the user is typing in a field / editing text
    if (ae && (ae.isContentEditable || ae.tagName === 'INPUT' ||
               ae.tagName === 'TEXTAREA' || ae.tagName === 'SELECT')) return;
    try {
        window.focus();
        if (document.body) {
            if (!document.body.hasAttribute('tabindex')) {
                document.body.setAttribute('tabindex', '-1');
                document.body.style.outline = 'none';
            }
            document.body.focus();
        }
    } catch (e) {}
}, true);

document.addEventListener('keydown', function(e) {
    var ctrl = e.ctrlKey || e.metaKey;
    var k    = (e.key || '').toLowerCase(); // Shift makes e.key 'Z'; normalize

    if (ctrl && !e.shiftKey && k === 'z')                  { e.preventDefault(); unifiedUndo(); return; }
    if (ctrl && (k === 'y' || (e.shiftKey && k === 'z')))  { e.preventDefault(); unifiedRedo(); return; }

    if (e.key === 'Escape') {
        var a = document.activeElement;
        if (a && a.contentEditable === 'true') { a.blur(); return; }
        // Sprint 18 — clear the element selection. The selection lives in the
        // freeform IIFE below; reaching _selEls from here threw a ReferenceError.
        if (window._pbDeselectFfEl) window._pbDeselectFfEl();
        return;
    }

    if (e.key === 'Tab') {
        var active = document.activeElement;
        if (!active || active.contentEditable !== 'true') return;
        e.preventDefault();

        var parentItem = active.closest('[data-pb-index]');
        if (parentItem) {
            var itemFields = Array.from(parentItem.querySelectorAll('[contenteditable="true"]'));
            var iIdx = itemFields.indexOf(active);
            if (iIdx !== -1) {
                var nextField = e.shiftKey ? itemFields[iIdx - 1] : itemFields[iIdx + 1];
                if (nextField) { nextField.focus(); selectAll(nextField); return; }
                var siblingItem = e.shiftKey
                    ? parentItem.previousElementSibling
                    : parentItem.nextElementSibling;
                while (siblingItem && !siblingItem.hasAttribute('data-pb-index')) {
                    siblingItem = e.shiftKey ? siblingItem.previousElementSibling : siblingItem.nextElementSibling;
                }
                if (siblingItem) {
                    var sibFields = Array.from(siblingItem.querySelectorAll('[contenteditable="true"]'));
                    var target = e.shiftKey ? sibFields[sibFields.length - 1] : sibFields[0];
                    if (target) { target.focus(); selectAll(target); return; }
                }
            }
        }

        var all = Array.from(document.querySelectorAll('[contenteditable="true"][data-pb-section]'));
        var idx = all.indexOf(active);
        if (idx === -1) return;
        var next = e.shiftKey ? all[(idx - 1 + all.length) % all.length] : all[(idx + 1) % all.length];
        if (next) { next.focus(); selectAll(next); }
    }
});

function selectAll(el) {
    try {
        var r = document.createRange(); r.selectNodeContents(el);
        var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
    } catch(e) {}
}

// ══════════════════════════════════════════════════════════
//  SPRINT 2e — DRAG-DROP BLOCK PLACEMENT
// ══════════════════════════════════════════════════════════
function ensureDropLine() {
    if (_dropLineEl) return _dropLineEl;
    _dropLineEl = document.createElement('div');
    _dropLineEl.id = 'pbDropLine';
    _dropLineEl.style.cssText =
        'position:fixed;left:0;right:0;height:3px;background:#dc3545;z-index:99997;' +
        'pointer-events:none;display:none;border-radius:2px;' +
        'box-shadow:0 0 8px rgba(220,53,69,.6);' +
        'transition:top .06s ease,opacity .15s;';
    document.body.appendChild(_dropLineEl);
    return _dropLineEl;
}

function getPageSections() {
    return Array.from(document.querySelectorAll('[data-pb-section-id]'));
}

function findDropPosition(viewportY) {
    var sections = getPageSections();
    if (!sections.length) return { insertBeforeId: null, lineY: 100 };

    var mids = sections.map(function(s) {
        var r = s.getBoundingClientRect();
        return { id: parseInt(s.dataset.pbSectionId), mid: r.top + r.height / 2, top: r.top, bottom: r.bottom };
    });
    // Sections render via flex `order` now, not DOM position — getPageSections()
    // returns DOM order, which is no longer guaranteed to match visual (top-to-
    // bottom) order. Sort by actual screen position before doing the sequential
    // viewportY comparison below, which assumes mids[0] is topmost.
    mids.sort(function(a, b) { return a.top - b.top; });

    if (viewportY < mids[0].mid) {
        return { insertBeforeId: mids[0].id, lineY: mids[0].top };
    }

    for (var i = 0; i < mids.length - 1; i++) {
        if (viewportY >= mids[i].mid && viewportY < mids[i + 1].mid) {
            return { insertBeforeId: mids[i + 1].id, lineY: mids[i].bottom };
        }
    }

    return { insertBeforeId: null, lineY: mids[mids.length - 1].bottom };
}

function handleDragOverY(viewportY) {
    _isDragOver = true;
    var line = ensureDropLine();
    var pos  = findDropPosition(viewportY);
    _dropTargetId = pos.insertBeforeId;

    var clampedY = Math.max(4, Math.min(window.innerHeight - 8, pos.lineY));
    line.style.top     = clampedY + 'px';
    line.style.display = 'block';
    line.style.opacity = '1';

    toParent({ type: 'pb_drop_hint', insert_before_section_id: _dropTargetId });
}

function hideDropLine() {
    _isDragOver = false;
    _dropTargetId = null;
    if (_dropLineEl) {
        _dropLineEl.style.opacity = '0';
        setTimeout(function() {
            if (_dropLineEl) _dropLineEl.style.display = 'none';
        }, 150);
    }
}

// ══════════════════════════════════════════════════════════
//  SPRINT 2e — SECTION SORTABLE
// ══════════════════════════════════════════════════════════
function wireSectionSortable() {
    var sections = getPageSections();
    if (!sections.length) return;

    var wrapper = sections[0].parentElement;
    if (!wrapper || wrapper._pbSectionSortable) return;
    wrapper._pbSectionSortable = true;

    withSortable(function() {
        _sectionSortable = new Sortable(wrapper, {
            animation: 150,
            handle: '.pb-tb-drag-handle',
            ghostClass: 'pb-section-ghost',
            chosenClass: 'pb-section-chosen',
            filter: function(e, target) {
                return target.contentEditable === 'true';
            },
            onStart: function() {
                hideToolbar(true);
            },
            onEnd: function() {
                // Sections render via flex `order`, not DOM position, so raw DOM
                // order (getPageSections()'s natural order) is only guaranteed to
                // match what's on screen for the two nodes Sortable itself just
                // moved — any other section injected via the "+" gap drawer is
                // appended as the LAST DOM child by design (see
                // pbInjectSectionReloadFree in page_builder.php) regardless of
                // where its `order` value visually places it. Sorting by actual
                // rendered position (same fix already applied in
                // findDropPosition() above) before assigning new order values
                // keeps an untouched, out-of-DOM-order section from being pushed
                // to the wrong place the next time the page loads.
                var newSections = getPageSections().sort(function(a, b) {
                    return a.getBoundingClientRect().top - b.getBoundingClientRect().top;
                });
                var order = newSections.map(function(s, i) {
                    return { section_id: parseInt(s.dataset.pbSectionId), display_order: (i + 1) * 10 };
                });
                // Apply the new values immediately instead of waiting on the
                // server round-trip + iframe refresh.
                newSections.forEach(function(s, i) {
                    s.style.order = (i + 1) * 10;
                });
                toParent({ type: 'pb_reorder', order: order });
                // Re-inject gaps after reorder
                scheduleGapInjection();
            }
        });
    });
}

// ══════════════════════════════════════════════════════════
//  SPRINT 3b.5 — INLINE "+" ADD-SECTION BUTTONS
// ══════════════════════════════════════════════════════════

function getSectionVisualOrder(el) {
    // Visual position is governed by the flex `order` CSS property (sections
    // are positioned via $pb_order in index.php, not DOM position) — read
    // the inline style first, falling back to computed style.
    var inline = parseInt(el.style.order, 10);
    if (!isNaN(inline)) return inline;
    var computed = parseInt(getComputedStyle(el).order, 10);
    return isNaN(computed) ? 0 : computed;
}

// Sprint 28 — the old flow posted 'pb_insert_request' to the parent, which
// opened a floating position:fixed modal with its own X-close button (the
// source of a recurring, never-fully-diagnosed close bug). This gap div
// already gets its own precise flex `order` value between its visual
// neighbors (see injectInsertGaps() below) — so instead of asking the
// parent to open something elsewhere, the gap just expands itself. No
// modal, no backdrop, no X button to break; closing is: click the same +
// again, pick a block, or click anywhere else on the canvas.
var _gapOutsideHandler = function(e) {
    var openGapEl = document.querySelector('.pb-insert-gap.pb-gap-open');
    if (openGapEl && !openGapEl.contains(e.target)) collapseGap(openGapEl);
};

function collapseGap(gapEl) {
    gapEl.classList.remove('pb-gap-open');
    // Closing before the grow transition's transitionend has fired (a quick
    // open/close) would otherwise leave openGap()'s temporary overflow:hidden
    // stuck in the inline style, clipping the round + button that's supposed
    // to peek out above the box in the closed state.
    gapEl.style.overflow = '';
    var btn = gapEl.querySelector('.pb-insert-btn');
    if (btn) { btn.classList.remove('pb-insert-btn-open'); btn.style.opacity = ''; }
    var grid = gapEl.querySelector('.pb-gap-grid');
    if (grid) grid.remove();
    document.removeEventListener('click', _gapOutsideHandler);
}

function buildGapGrid(gapEl) {
    var grid = document.createElement('div');
    grid.className = 'pb-gap-grid';

    // Live counts read straight from the DOM — every section wrapper
    // already carries data-pb-section-type, so this is always current with
    // zero separate state to keep in sync (unlike the old popup, which
    // needed a whole parallel PB_TYPE_COUNTS mirror in the parent frame).
    var counts = {};
    document.querySelectorAll('[data-pb-section-type]').forEach(function(el) {
        var t = el.dataset.pbSectionType;
        counts[t] = (counts[t] || 0) + 1;
    });

    Object.keys(PB_BLOCK_META).forEach(function(type) {
        var meta      = PB_BLOCK_META[type];
        var isMulti   = PB_MULTI_INSTANCE.indexOf(type) !== -1;
        // Sprint 29.1 — already-added singletons are hidden entirely, matching
        // the sidebar's `if ($disabled) continue;` behavior, instead of the
        // previous greyed-out-with-"Added"-tag treatment. Both surfaces now
        // present availability identically.
        if (!isMulti && (counts[type] || 0) > 0) return;

        var card = document.createElement('button');
        card.type = 'button';
        card.className = 'pb-gap-card';
        card.dataset.blockType = type;
        card.draggable = true;
        card.title = 'Add ' + meta.label;
        card.innerHTML =
            '<i class="fas ' + meta.icon + '"></i><span>' + meta.label + '</span>';

        var commit = function() {
            var insertBefore = gapEl.dataset.insertBefore || null;
            if (insertBefore === '') insertBefore = null;
            collapseGap(gapEl); // optimistic close — avoids double-submit while the
                                 // parent's save+reorder+inject round trip is in flight
            toParent({ type: 'pb_insert_block_at', block_type: type, insert_before_section_id: insertBefore });
        };

        card.addEventListener('click', function(e) { e.stopPropagation(); commit(); });
        // This drawer is anchored to one specific gap already (that's the
        // whole point of it being inline) — there's no other valid drop
        // target to drag *to*, so dragging a card out commits the same way
        // a click does, just with the tactile drag gesture some people
        // reach for out of habit.
        card.addEventListener('dragstart', function(e) {
            e.dataTransfer.effectAllowed = 'copy';
            e.dataTransfer.setData('text/plain', type);
            commit();
        });

        grid.appendChild(card);
    });

    return grid;
}

function openGap(gapEl) {
    var grid = buildGapGrid(gapEl);
    gapEl.appendChild(grid);
    // The grid renders at its full natural height the instant it's appended,
    // while the box it's sitting in is still animating its max-height up
    // from the collapsed 14px (over .22s) — .pb-insert-gap's base overflow:
    // visible (needed so the round + button can peek out of that 14px
    // sliver while closed) would otherwise let the grid spill out and
    // visibly overlap the section below for most of that transition. Clip
    // it just for the grow animation, then hand overflow back to the CSS
    // rule (empty string) once it's done growing.
    gapEl.style.overflow = 'hidden';
    gapEl.addEventListener('transitionend', function onGrown(e) {
        if (e.target !== gapEl || e.propertyName !== 'max-height') return;
        gapEl.removeEventListener('transitionend', onGrown);
        if (gapEl.classList.contains('pb-gap-open')) gapEl.style.overflow = '';
    });
    gapEl.classList.add('pb-gap-open');
    var btn = gapEl.querySelector('.pb-insert-btn');
    if (btn) { btn.style.opacity = '1'; btn.classList.add('pb-insert-btn-open'); }
    setTimeout(function() { document.addEventListener('click', _gapOutsideHandler); }, 10);
}

function toggleGapDrawer(gapEl) {
    var wasOpen = gapEl.classList.contains('pb-gap-open');
    // Only one drawer open at a time
    document.querySelectorAll('.pb-insert-gap.pb-gap-open').forEach(function(g) {
        if (g !== gapEl) collapseGap(g);
    });
    if (wasOpen) { collapseGap(gapEl); return; }
    openGap(gapEl);
}

function createGap(insertBeforeId, visualOrder) {
    var div = document.createElement('div');
    div.className = 'pb-insert-gap';
    div.dataset.insertBefore = insertBeforeId !== null && insertBeforeId !== undefined ? String(insertBeforeId) : '';
    if (typeof visualOrder === 'number' && !isNaN(visualOrder)) {
        div.style.order = visualOrder;
    }

    var btn = document.createElement('button');
    btn.className = 'pb-insert-btn';
    btn.innerHTML = '<i class="fas fa-plus"></i>';
    btn.style.opacity = '0';
    div.appendChild(btn);

    div.addEventListener('mouseenter', function() {
        if (div.classList.contains('pb-gap-open')) return;
        var b = this.querySelector('.pb-insert-btn');
        if (b) b.style.opacity = '1';
    });
    div.addEventListener('mouseleave', function() {
        if (div.classList.contains('pb-gap-open')) return;
        var b = this.querySelector('.pb-insert-btn');
        if (b) b.style.opacity = '0';
    });

    btn.addEventListener('click', function(e) {
        e.stopPropagation();
        toggleGapDrawer(div);
    });

    return div;
}

function injectInsertGaps() {
    // Remove existing gaps
    document.querySelectorAll('.pb-insert-gap').forEach(function(el) { el.remove(); });

    var sections = getPageSections();
    var wrapper = document.getElementById('pb-sections-flex')
        || (sections.length ? sections[0].parentElement : null)
        || document.body;
    if (!wrapper) return;

    if (!sections.length) {
        // No sections - just show one gap in the wrapper
        wrapper.appendChild(createGap(null, 0));
        return;
    }

    // Sections render via flex `order`, not DOM position, so "direct
    // children in DOM order" is no longer the same thing as "sections in
    // visual top-to-bottom order". Sort by visual order before placing
    // gaps between visual neighbors — but only among DIRECT CHILDREN of
    // wrapper: getPageSections() also returns the nested Quote div (it
    // lives inside the About section's markup, not as a sibling), which
    // must stay excluded here exactly as before.
    var directSections = sections.filter(function(el) {
        return el.parentElement === wrapper;
    }).sort(function(a, b) {
        return getSectionVisualOrder(a) - getSectionVisualOrder(b);
    });

    if (!directSections.length) {
        wrapper.appendChild(createGap(null, 0));
        return;
    }

    // Each gap gets its OWN `order` value sitting between its visual
    // neighbors, so it's positioned correctly by the same flex layout no
    // matter where it physically lands in the DOM (appending is fine).

    // Before first section
    var firstOrder = getSectionVisualOrder(directSections[0]);
    wrapper.appendChild(createGap(directSections[0].dataset.pbSectionId, firstOrder - 1));

    // Between sections
    for (var i = 0; i < directSections.length - 1; i++) {
        var oA = getSectionVisualOrder(directSections[i]);
        var oB = getSectionVisualOrder(directSections[i + 1]);
        wrapper.appendChild(createGap(directSections[i + 1].dataset.pbSectionId, oA + (oB - oA) / 2));
    }

    // After last section
    var lastOrder = getSectionVisualOrder(directSections[directSections.length - 1]);
    wrapper.appendChild(createGap(null, lastOrder + 1));
}

function scheduleGapInjection() {
    clearTimeout(_gapInjectTimer);
    _gapInjectTimer = setTimeout(function() {
        injectInsertGaps();
    }, 300);
}

function watchForSectionChanges() {
    if (_gapObserver) {
        _gapObserver.disconnect();
        _gapObserver = null;
    }

    var sections = getPageSections();
    if (!sections.length) return;

    var wrapper = sections[0].parentElement;
    if (!wrapper) return;

    _gapObserver = new MutationObserver(function(mutations) {
        var changed = false;
        for (var i = 0; i < mutations.length; i++) {
            var m = mutations[i];
            if (m.type === 'childList') {
                for (var j = 0; j < m.addedNodes.length; j++) {
                    var node = m.addedNodes[j];
                    if (node.nodeType === 1 && node.hasAttribute && node.hasAttribute('data-pb-section-id')) {
                        changed = true;
                        break;
                    }
                }
                for (var k = 0; k < m.removedNodes.length; k++) {
                    var node2 = m.removedNodes[k];
                    if (node2.nodeType === 1 && node2.hasAttribute && node2.hasAttribute('data-pb-section-id')) {
                        changed = true;
                        break;
                    }
                }
            }
            if (changed) break;
        }
        if (changed) scheduleGapInjection();
    });

    _gapObserver.observe(wrapper, { childList: true, subtree: false });
}

// ══════════════════════════════════════════════════════════
//  STYLES
// ══════════════════════════════════════════════════════════
var style = document.createElement('style');
style.textContent =
    '.pb-edit-bar{position:fixed;top:0;left:0;right:0;z-index:99999;height:3px;background:#dc3545;pointer-events:none;}' +
    '.pb-edit-label{position:fixed;top:3px;left:12px;background:#dc3545;color:#fff;font-size:10px;font-weight:700;letter-spacing:.06em;padding:2px 8px;border-radius:0 0 4px 4px;pointer-events:none;z-index:99999;font-family:sans-serif;}' +

    '[contenteditable="true"][data-pb-section]{outline:none;border-radius:3px;transition:box-shadow .15s,background .15s;cursor:text;}' +
    '[contenteditable="true"][data-pb-section]:not([data-pb-richtext]):hover{box-shadow:0 0 0 2px rgba(220,53,69,.45);background:rgba(220,53,69,.03);}' +
    '[contenteditable="true"][data-pb-section]:not([data-pb-richtext]):focus{box-shadow:0 0 0 2px #dc3545;background:rgba(220,53,69,.05);}' +
    '[contenteditable="true"][data-pb-richtext]:hover{box-shadow:0 0 0 2px rgba(59,130,246,.4);background:rgba(59,130,246,.05);}' +
    '[contenteditable="true"][data-pb-richtext]:focus{box-shadow:0 0 0 2px rgba(59,130,246,.7);background:rgba(59,130,246,.07);}' +
    '[contenteditable="true"]{outline:none;}' +

    '.pb-sortable-ghost{opacity:.35!important;background:rgba(220,53,69,.1)!important;outline:2px dashed rgba(220,53,69,.5)!important;}' +
    '.pb-sortable-chosen{outline:2px solid #dc3545!important;}' +

    '#pbSectionToolbar{position:absolute;z-index:99998;display:none;align-items:center;gap:4px;' +
        'background:#1e1e1e;border:1px solid #444;border-radius:6px;padding:5px 8px;' +
        'box-shadow:0 4px 16px rgba(0,0,0,.35);font-family:sans-serif;' +
        'transition:opacity .15s ease;white-space:nowrap;}' +
    '.pb-tb-label{font-size:.72rem;font-weight:700;color:#aaa;margin-right:6px;text-transform:uppercase;letter-spacing:.05em;}' +
    '.pb-tb-sep{width:1px;height:16px;background:#444;margin:0 4px;}' +
    '.pb-tb-btn{display:flex;align-items:center;gap:5px;padding:4px 10px;border-radius:4px;' +
        'border:none;background:rgba(255,255,255,.08);color:#fff;font-size:.75rem;cursor:pointer;' +
        'transition:background .12s;font-family:inherit;}' +
    '.pb-tb-btn:hover{background:rgba(255,255,255,.18);}' +
    '.pb-tb-more{padding:4px 8px;}' +

    /* Section menu (right-click a section / toolbar "⋯") */
    '#pbSecMenu{position:fixed;z-index:100000;display:none;min-width:228px;max-width:272px;padding:6px;' +
        'background:#1e1e1e;border:1px solid #3a3a3a;border-radius:10px;box-shadow:0 14px 36px rgba(0,0,0,.38);' +
        'font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#f3f4f6;}' +
    '#pbSecMenu.is-open{display:block;animation:pbSmIn .12s ease-out;}' +
    '@keyframes pbSmIn{from{opacity:0;transform:translateY(-4px);}to{opacity:1;transform:none;}}' +
    '#pbSecMenu .pb-sm-head{display:flex;align-items:center;gap:8px;padding:6px 10px 8px;font-size:11px;font-weight:700;' +
        'letter-spacing:.06em;text-transform:uppercase;color:#9ca3af;}' +
    '#pbSecMenu .pb-sm-head i{color:#dc3545;font-size:12px;}' +
    '#pbSecMenu hr{border:0;border-top:1px solid #333;margin:5px 4px;}' +
    '#pbSecMenu .pb-sm-item{display:flex;align-items:flex-start;gap:10px;width:100%;padding:8px 10px;border:0;border-radius:6px;' +
        'background:none;color:inherit;font-family:inherit;font-size:13px;font-weight:500;line-height:1.3;text-align:left;cursor:pointer;}' +
    '#pbSecMenu .pb-sm-item i{width:16px;margin-top:1px;text-align:center;color:#9ca3af;font-size:13px;flex-shrink:0;}' +
    '#pbSecMenu .pb-sm-item:hover,#pbSecMenu .pb-sm-item:focus-visible{background:rgba(255,255,255,.09);outline:none;}' +
    '#pbSecMenu .pb-sm-item:disabled{opacity:.35;cursor:default;background:none;}' +
    '#pbSecMenu .pb-sm-item small{display:block;margin-top:3px;font-size:11px;font-weight:400;color:#9ca3af;}' +
    '#pbSecMenu .pb-sm-item--danger,#pbSecMenu .pb-sm-item--danger i{color:#fca5a5;}' +
    '#pbSecMenu .pb-sm-item--danger:hover,#pbSecMenu .pb-sm-item--danger:focus-visible{background:rgba(220,53,69,.22);}' +
    '#pbSecMenu .pb-sm-confirm{padding:2px 10px 12px;font-size:12.5px;line-height:1.5;color:#d1d5db;}' +
    '#pbSecMenu .pb-sm-confirm strong{display:block;margin-bottom:3px;font-size:13px;color:#fff;}' +
    '#pbSecMenu .pb-sm-actions{display:flex;justify-content:flex-end;gap:6px;padding:0 4px 4px;}' +
    '#pbSecMenu .pb-sm-btn{padding:6px 14px;border-radius:6px;border:1px solid #474747;background:transparent;color:#e5e7eb;' +
        'font-family:inherit;font-size:12px;font-weight:600;cursor:pointer;}' +
    '#pbSecMenu .pb-sm-btn:hover,#pbSecMenu .pb-sm-btn:focus-visible{background:rgba(255,255,255,.08);outline:none;}' +
    '#pbSecMenu .pb-sm-btn--danger{background:#dc3545;border-color:#dc3545;color:#fff;}' +
    '#pbSecMenu .pb-sm-btn--danger:hover,#pbSecMenu .pb-sm-btn--danger:focus-visible{background:#c82333;}' +
    '#pbSecMenu .pb-sm-label{padding:4px 10px 6px;font-size:11px;font-weight:600;color:#9ca3af;}' +
    '#pbSecMenu .pb-sm-swatches{display:flex;flex-wrap:wrap;gap:6px;padding:0 10px 8px;}' +
    '#pbSecMenu .pb-sm-sw{position:relative;width:22px;height:22px;padding:0;border-radius:6px;border:1px solid rgba(255,255,255,.22);' +
        'cursor:pointer;overflow:hidden;flex-shrink:0;}' +
    '#pbSecMenu .pb-sm-sw:hover{border-color:rgba(255,255,255,.6);}' +
    '#pbSecMenu .pb-sm-sw.is-on{box-shadow:0 0 0 2px #1e1e1e,0 0 0 4px #f3f4f6;}' +
    '#pbSecMenu .pb-sm-sw--none{background:linear-gradient(135deg,transparent 45%,#ef4444 45%,#ef4444 55%,transparent 55%),#2a2a2a;}' +
    '#pbSecMenu .pb-sm-sw--custom{background:conic-gradient(red,orange,yellow,lime,cyan,blue,magenta,red);}' +
    '#pbSecMenu .pb-sm-sw--custom input{position:absolute;inset:-6px;width:200%;height:200%;border:0;padding:0;opacity:0;cursor:pointer;}' +

    '.pb-section-ghost{opacity:.25!important;outline:2px dashed rgba(220,53,69,.5)!important;}' +
    '.pb-section-chosen{outline:2px solid #dc3545!important;}' +
    '.pb-tb-drag-handle{cursor:grab!important;}' +
    '.pb-tb-drag-handle:active{cursor:grabbing!important;}' +

    '#pbDropLine{transition:top .15s ease,opacity .15s ease;}' +
    '#pbIconPicker{transform-origin:top left;transition:opacity .15s ease,transform .15s ease;}' +

    /* ══ SPRINT 3b.5 — INLINE "+" GAPS ══ */
    '.pb-insert-gap{' +
        'position:relative;' +
        'max-height:14px;' +      /* closed height — must NOT change on hover, that causes layout jump */
        'cursor:default;' +
        'display:flex;' +
        'flex-direction:column;' +
        'align-items:center;' +
        'justify-content:center;' +
        'z-index:2;' +
        'overflow:visible;' +
        'transition:max-height .22s ease,background .15s ease;' +
    '}' +
    '.pb-insert-gap:hover{' +
        'background:rgba(220,53,69,.06);' +
    '}' +
    '.pb-insert-btn{' +
        'width:28px;' +
        'height:28px;' +
        'border-radius:50%;' +
        'background:#dc3545;' +
        'color:#fff;' +
        'border:none;' +
        'cursor:pointer;' +
        'display:flex;' +
        'align-items:center;' +
        'justify-content:center;' +
        'font-size:.8rem;' +
        'box-shadow:0 2px 6px rgba(0,0,0,.2);' +
        'transition:opacity .15s ease,transform .15s ease;' +
        'opacity:0;' +
        'pointer-events:auto;' +
        'z-index:3;' +
        'flex-shrink:0;' +
    '}' +
    '.pb-insert-btn:hover{' +
        'transform:scale(1.1);' +
        'box-shadow:0 2px 10px rgba(220,53,69,.4);' +
    '}' +
    '.pb-insert-gap:hover .pb-insert-btn{' +
        'opacity:1 !important;' +
    '}' +

    /* Sprint 28 — inline drawer (replaces the old floating insert-picker
       modal). Expanding this same gap element pushes the sections above/
       below it apart via the normal flex layout — no separate positioning
       math, since the gap already carries its own precise `order` value. */
    '.pb-insert-gap.pb-gap-open{' +
        'max-height:280px;' +
        'background:rgba(220,53,69,.045);' +
        'padding:14px 20px 18px;' +
        'z-index:50;' +
    '}' +
    '.pb-insert-btn.pb-insert-btn-open{' +
        'transform:rotate(45deg);' +
        'margin-bottom:10px;' +
        'flex-shrink:0;' +
    '}' +
    '.pb-insert-btn.pb-insert-btn-open:hover{' +
        'transform:rotate(45deg) scale(1.1);' +
    '}' +
    '.pb-gap-grid{' +
        'display:grid;' +
        'grid-template-columns:repeat(auto-fit,minmax(84px,1fr));' +
        'gap:8px;' +
        'width:100%;' +
        'max-width:600px;' +
        'animation:pbGapGridIn .18s ease;' +
    '}' +
    '@keyframes pbGapGridIn{' +
        'from{opacity:0;transform:translateY(-6px);}' +
        'to{opacity:1;transform:translateY(0);}' +
    '}' +
    '.pb-gap-card{' +
        'display:flex;' +
        'flex-direction:column;' +
        'align-items:center;' +
        'justify-content:center;' +
        'gap:4px;' +
        'padding:10px 6px;' +
        'border-radius:8px;' +
        'border:1px solid rgba(0,0,0,.1);' +
        'background:#fff;' +
        'cursor:pointer;' +
        'font-family:sans-serif;' +
        'font-size:.64rem;' +
        'font-weight:600;' +
        'color:#333;' +
        'transition:border-color .12s,box-shadow .12s,background .12s;' +
    '}' +
    '.pb-gap-card:hover{' +
        'border-color:#dc3545;' +
        'background:#fff5f5;' +
        'box-shadow:0 0 0 2px rgba(200,40,30,.12);' +
    '}' +
    // Sprint 29.1 — the :disabled and `em` (Added-tag) rules that lived here
    // are gone: added singletons are now hidden from the drawer entirely
    // (matching the sidebar), so no disabled card is ever rendered.
    '.pb-gap-card{cursor:grab;}' +
    '.pb-gap-card:active{cursor:grabbing;}' +
    '.pb-gap-card i{' +
        'font-size:1.05rem;' +
        'color:#dc3545;' +
    '}' +

    /* ══ SPRINT 3b.2 — DRAG IMAGE DROP TARGET ══ */
    '.pb-img-drop-target{outline:2px dashed var(--red, #dc3545);outline-offset:-3px;transition:outline .1s;}' +

    '';
document.head.appendChild(style);

// ══════════════════════════════════════════════════════════
//  SPRINT 3b — IMAGE DRAG-RESIZE
// ══════════════════════════════════════════════════════════
function getImageResizeRange(img) {
    var field = img.dataset.pbField;
    if (field === 'bg_image') return null;
    if (field === 'image_accent') return null;
    if (img.dataset.pbGalleryIndex !== undefined) return { min: 50, max: 100 };
    return { min: 30, max: 100 };
}

var _imgResizeLabel = null;
function ensureImgResizeLabel() {
    if (_imgResizeLabel) return _imgResizeLabel;
    _imgResizeLabel = document.createElement('div');
    _imgResizeLabel.id = 'pbImgResizeLabel';
    _imgResizeLabel.style.cssText =
        'position:fixed;z-index:99999;background:#dc3545;color:#fff;' +
        'font-size:.72rem;font-weight:700;font-family:sans-serif;' +
        'padding:3px 10px;border-radius:10px;pointer-events:none;display:none;' +
        'box-shadow:0 2px 8px rgba(220,53,69,.4);letter-spacing:.03em;';
    document.body.appendChild(_imgResizeLabel);
    return _imgResizeLabel;
}

function wireImageResize() {
    document.querySelectorAll('[data-pb-image="true"][data-pb-section]').forEach(function(img) {
        if (img._pbResizeWired) return;

        var range = getImageResizeRange(img);
        if (!range) { img._pbResizeWired = true; return; }

        var wrap = img.parentElement;
        if (!wrap) return;
        img._pbResizeWired = true;

        var handle = document.createElement('div');
        handle.className = 'pb-resize-handle';
        handle.title = 'Drag to resize';
        wrap.appendChild(handle);

        handle.addEventListener('mousedown', function(e) {
            e.preventDefault();
            e.stopPropagation();

            var startX      = e.clientX;
            var parentWidth = wrap.clientWidth;
            var startWidth  = img.getBoundingClientRect().width;
            var minPx       = parentWidth * (range.min / 100);
            var maxPx       = parentWidth * (range.max / 100);
            var label       = ensureImgResizeLabel();
            label.style.display = 'block';

            document.body.style.cursor   = 'ew-resize';
            document.body.style.userSelect = 'none';

            function clampPx(px) { return Math.max(minPx, Math.min(maxPx, px)); }

            function onMove(ev) {
                var dx  = ev.clientX - startX;
                var w   = clampPx(startWidth + dx);
                img.style.width  = w + 'px';
                img.style.height = 'auto';
                label.textContent = Math.round((w / parentWidth) * 100) + '%';
                label.style.top  = (ev.clientY - 28) + 'px';
                label.style.left = (ev.clientX + 12) + 'px';
            }

            function onUp() {
                document.removeEventListener('mousemove', onMove);
                document.removeEventListener('mouseup', onUp);
                document.body.style.cursor     = '';
                document.body.style.userSelect = '';
                label.style.display = 'none';

                var finalPct = Math.round((img.getBoundingClientRect().width / parentWidth) * 100);
                finalPct = Math.max(range.min, Math.min(range.max, finalPct));
                img.style.width  = finalPct + '%';
                img.style.height = 'auto';

                pushChange(img.dataset.pbSection, img.dataset.pbType, 0);
                syncHeight();
                scheduleGapInjection();
            }

            document.addEventListener('mousemove', onMove);
            document.addEventListener('mouseup', onUp);
        });
    });
}

// ══════════════════════════════════════════════════════════
//  SPRINT 2f — SPACER DRAG-RESIZE
// ══════════════════════════════════════════════════════════
var SPACER_MIN = 10;
var SPACER_MAX = 400;
var SPACER_SNAP = 10;

var _spacerLabel = null;
function ensureSpacerLabel() {
    if (_spacerLabel) return _spacerLabel;
    _spacerLabel = document.createElement('div');
    _spacerLabel.id = 'pbSpacerLabel';
    _spacerLabel.style.cssText =
        'position:fixed;z-index:99999;background:#dc3545;color:#fff;' +
        'font-size:.72rem;font-weight:700;font-family:sans-serif;' +
        'padding:3px 10px;border-radius:10px;pointer-events:none;display:none;' +
        'box-shadow:0 2px 8px rgba(220,53,69,.4);letter-spacing:.03em;';
    document.body.appendChild(_spacerLabel);
    return _spacerLabel;
}

function snapHeight(h) {
    return Math.max(SPACER_MIN, Math.min(SPACER_MAX, Math.round(h / SPACER_SNAP) * SPACER_SNAP));
}

function applySpacerHeight(block, height) {
    block.style.height = height + 'px';
    var hint = block.querySelector('.pb-spacer-hint');
    if (hint) hint.textContent = 'Spacer — ' + height + 'px';
}

function wireSpacers() {
    document.querySelectorAll('[data-pb-spacer-handle="true"]').forEach(function(handle) {
        if (handle._pbSpacerWired) return;
        handle._pbSpacerWired = true;

        var sid   = handle.dataset.pbSection;
        var block = handle.closest('[data-pb-section-id="' + sid + '"]');
        if (!block) return;

        handle.addEventListener('mousedown', function(e) {
            e.preventDefault();
            var startY  = e.clientY;
            var startH  = block.offsetHeight;
            var label   = ensureSpacerLabel();
            label.style.display = 'block';

            document.body.style.cursor = 'ns-resize';
            document.body.style.userSelect = 'none';

            function onMove(ev) {
                var dy  = ev.clientY - startY;
                var raw = startH + dy;
                var h   = snapHeight(raw);
                applySpacerHeight(block, h);
                label.textContent = 'Height: ' + h + 'px';
                label.style.top  = (ev.clientY - 28) + 'px';
                label.style.left = (ev.clientX + 12) + 'px';
            }

            function onUp(ev) {
                document.removeEventListener('mousemove', onMove);
                document.removeEventListener('mouseup', onUp);
                document.body.style.cursor = '';
                document.body.style.userSelect = '';
                label.style.display = 'none';

                var h = snapHeight(block.offsetHeight);
                applySpacerHeight(block, h);

                // the whole block_data (height + background), not just the height
                var msg = buildMsg(sid, 'spacer');
                pushUndo(msg);
                toParent(msg);
                syncHeight();
                scheduleGapInjection();
            }

            document.addEventListener('mousemove', onMove);
            document.addEventListener('mouseup', onUp);
        });

        handle.addEventListener('keydown', function(e) {
            if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
            e.preventDefault();
            var current = block.offsetHeight;
            var h = snapHeight(current + (e.key === 'ArrowUp' ? -SPACER_SNAP : SPACER_SNAP));
            applySpacerHeight(block, h);

            var msg = buildMsg(sid, 'spacer');
            pushUndo(msg);
            toParent(msg);
            syncHeight();
            scheduleGapInjection();
        });
    });
}

// ══════════════════════════════════════════════════════════
//  EDIT BAR
// ══════════════════════════════════════════════════════════
function injectEditBar() {
    var bar = document.createElement('div'); bar.className = 'pb-edit-bar';
    document.body.insertBefore(bar, document.body.firstChild);
    var lbl = document.createElement('div'); lbl.className = 'pb-edit-label';
    lbl.textContent = '\u25CF Edit Mode';
    document.body.insertBefore(lbl, document.body.firstChild);
    document.body.style.marginTop = '3px';
}

// ══════════════════════════════════════════════════════════
//  INIT
// ══════════════════════════════════════════════════════════
function init() {
    injectEditBar();
    wireEditableFields();
    wireSectionToolbars();
    wireImageFields();
    wireImageResize();
    wireRepeaters();
    wireNestedFeatureRepeaters();
    wireSectionSortable();
    wireSpacers();

    // ══ SPRINT 3b.5 — inject gaps and watch for changes ══
    injectInsertGaps();
    watchForSectionChanges();

    syncHeight();

    // undo baseline of every section (also ones with no text fields, e.g. a
    // Freeform block, whose background can still change)
    var seen = {};
    document.querySelectorAll('[data-pb-section-id]').forEach(function(el) {
        var sid = el.dataset.pbSectionId;
        if (sid && sid !== '0' && el.dataset.pbSectionType && !seen[sid]) seen[sid] = el.dataset.pbSectionType;
    });
    Object.keys(seen).forEach(function(sid) {
        _undoStack.push(buildMsg(sid, seen[sid]));
    });

    // F8 — capture the initial freeform state as the undo baseline
    _ffUndo = [];
    pushFfSnapshot();

    // Tell parent the new iframe is fully live — clears the reload lock so
    // pb_change messages are accepted again. Must be last in init().
    toParent({ type: 'pb_iframe_ready' });
}

// ══════════════════════════════════════════════════════════
//  Sprint 26 — RELOAD-FREE SECTION ADD
// ══════════════════════════════════════════════════════════
// When the parent adds a new page-level block (Hero, Stats Row, etc.), it
// fetches the freshly rendered page HTML, imports just the one new section
// node, and splices it into this document directly — no iframe reload, so
// _ffUndo/_undoStack (and everything else in memory) survive intact. Once
// the node is in the DOM, the parent posts this message so the new
// section's interactive bits (editable fields, image click-to-replace,
// image resize handle, hover toolbar, spacer handle) get wired up.
//
// Deliberately NOT calling init() — init() also resets _ffUndo to a fresh
// baseline and re-pushes every section's undo baseline, which is exactly
// the state loss this sprint exists to avoid. Each function below is
// idempotent (guards per element, or a static one-time flag for the few
// globally-delegated listeners), so calling them again only wires the
// newly injected section — everything already wired is skipped.
// watchForSectionChanges()'s MutationObserver already picks up the new
// section automatically and re-runs injectInsertGaps() on its own.
function wireNewSection() {
    wireEditableFields();
    wireSectionToolbars();
    wireImageFields();
    wireImageResize();
    wireSpacers();
    // Icon pickers (per-element listener, guarded by data-pb-icon-wired) and
    // repeater drag-reorder (per-container, guarded by _pbSortable) both need
    // explicit setup for a freshly-injected section's own elements — unlike
    // the add/remove-item buttons, which are wired once via a single
    // document-level delegated listener in wireRepeaters() and so already
    // work for new sections without re-wiring.
    wireIconPickers();
    document.querySelectorAll('[data-pb-repeater]').forEach(function(container) {
        var sid   = container.dataset.pbSection;
        var btype = container.dataset.pbType;
        withSortable(function() { attachSortable(container, sid, btype); });
    });
}

window.addEventListener('message', function(e) {
    if (!e.data || e.data.type !== 'pb_section_injected') return;
    wireNewSection();

    // undo baseline for the new section, so its first edit can be undone
    var sid = e.data.section_id;
    var sec = (sid !== undefined && sid !== null) ? document.querySelector('[data-pb-section-id="' + sid + '"]') : null;
    if (sec && sec.dataset.pbSectionType &&
        !_undoStack.some(function(s) { return String(s.section_id) === String(sid); })) {
        _undoStack.push(buildMsg(sid, sec.dataset.pbSectionType));
    }
});

// ══════════════════════════════════════════════════════════
//  F3b — DRAG freeform elements to reposition (same-document)
// ══════════════════════════════════════════════════════════
(function initFreeformDrag() {
    // Drag affordance — injected here so it only applies in edit mode
    // (this script runs only when pb_edit=1).
    var st = document.createElement('style');
    st.textContent =
        '.pb-ff-el{cursor:move;}' +
        // Sprint 22 — empty frame placeholder: when a frame element has no image src
        // yet, show a dark tinted box with a camera icon so the user knows to add one.
        '.pb-frame-empty{background:rgba(30,34,48,.85);display:flex;align-items:center;justify-content:center;' +
            'width:100%;height:100%;position:absolute;top:0;left:0;pointer-events:none;' +
            'color:#6b7280;font-size:1.2rem;}' +
        '.pb-ff-el:hover{outline:1px dashed rgba(99,102,241,.6);outline-offset:2px;}' +
        '.pb-ff-dragging{outline:2px solid rgba(99,102,241,.95)!important;opacity:.92;z-index:9999!important;}' +
        '.pb-ff-selected{outline:2px solid rgba(220,53,69,.9)!important;outline-offset:2px;}' +
        '.pb-ff-multisel{outline:2px dashed rgba(99,102,241,.95)!important;outline-offset:2px;}' +
        '.pb-marquee{position:absolute;border:1px dashed #6366f1;background:rgba(99,102,241,.12);' +
            'z-index:9998;pointer-events:none;display:none;}' +
        // Sprint 19 — 8-direction resize handles replace the single SE handle.
        // All 8 are absolute-positioned children of .pb-ff-el.
        '.pb-ff-rh{position:absolute;width:10px;height:10px;background:#fff;border:2px solid #dc3545;' +
            'border-radius:2px;z-index:10002;box-sizing:border-box;}' +
        '.pb-ff-rh-nw{top:-5px;left:-5px;cursor:nwse-resize;}' +
        '.pb-ff-rh-n{top:-5px;left:calc(50% - 5px);cursor:ns-resize;}' +
        '.pb-ff-rh-ne{top:-5px;right:-5px;cursor:nesw-resize;}' +
        '.pb-ff-rh-e{top:calc(50% - 5px);right:-5px;cursor:ew-resize;}' +
        '.pb-ff-rh-se{bottom:-5px;right:-5px;cursor:nwse-resize;}' +
        '.pb-ff-rh-s{bottom:-5px;left:calc(50% - 5px);cursor:ns-resize;}' +
        '.pb-ff-rh-sw{bottom:-5px;left:-5px;cursor:nesw-resize;}' +
        '.pb-ff-rh-w{top:calc(50% - 5px);left:-5px;cursor:ew-resize;}' +
        // Sprint 19 — rotation handle: a small circle above each corner of the
        // selection frame. Grabbing it and dragging rotates the element content
        // around its center. Placed outside the element box (negative offset) so
        // it never occludes the element itself.
        '.pb-ff-rot-handle{position:absolute;width:16px;height:16px;background:#6366f1;border:2px solid #fff;' +
            'border-radius:50%;z-index:10003;cursor:grab;box-sizing:border-box;}' +
        '.pb-ff-rot-handle:active{cursor:grabbing;}' +
        '.pb-ff-rot-handle-tl{top:-22px;left:-22px;}' +
        '.pb-ff-rot-handle-tr{top:-22px;right:-22px;}' +
        '.pb-ff-rot-handle-br{bottom:-22px;right:-22px;}' +
        '.pb-ff-rot-handle-bl{bottom:-22px;left:-22px;}' +
        '#pbFfCtxMenu{position:fixed;z-index:10010;display:none;background:#1f2937;border-radius:8px;' +
            'padding:6px 0;box-shadow:0 4px 20px rgba(0,0,0,.5);min-width:200px;font-family:sans-serif;}' +
        '#pbFfCtxMenu .pb-ctx-section{padding:4px 12px 2px;font-size:10px;color:#6b7280;' +
            'text-transform:uppercase;letter-spacing:.06em;}' +
        '#pbFfCtxMenu .pb-ctx-item{display:block;width:100%;text-align:left;background:none;border:none;' +
            'color:#fff;padding:7px 12px;font-size:13px;cursor:pointer;border-radius:0;}' +
        '#pbFfCtxMenu .pb-ctx-item:hover{background:#374151;}' +
        '#pbFfCtxMenu .pb-ctx-del{color:#fca5a5;}' +
        '#pbFfCtxMenu .pb-ctx-del:hover{background:#7f1d1d;color:#fff;}' +
        '#pbFfCtxMenu .pb-ctx-swatches{display:flex;flex-wrap:wrap;gap:5px;padding:5px 12px 8px;}' +
        '#pbFfCtxMenu .pb-ctx-sw{width:18px;height:18px;border-radius:3px;cursor:pointer;border:2px solid transparent;flex-shrink:0;}' +
        '#pbFfCtxMenu .pb-ctx-sw:hover{border-color:#9ca3af;}' +
        '#pbFfCtxMenu .pb-ctx-sw.active{border-color:#fff;}' +
        '#pbFfCtxMenu .pb-ctx-row{display:flex;align-items:center;gap:6px;padding:4px 12px 6px;}' +
        '#pbFfCtxMenu .pb-ctx-row label{color:#9ca3af;font-size:11px;flex-shrink:0;}' +
        '#pbFfCtxMenu .pb-ctx-row input[type=number]{width:54px;background:#374151;border:1px solid #4b5563;' +
            'color:#fff;border-radius:4px;padding:3px 6px;font-size:12px;}' +
        '#pbFfCtxMenu .pb-ctx-row input[type=color]{width:30px;height:22px;background:none;border:1px solid #4b5563;' +
            'border-radius:4px;cursor:pointer;padding:0;}' +
        '#pbFfCtxMenu hr{border:none;border-top:1px solid #374151;margin:4px 0;}' +
        '.pb-ff-dragging,.pb-ff-dragging *{user-select:none!important;}' +
        '.pb-snap-guide{position:absolute;background:#6366f1;pointer-events:none;z-index:10000;display:none;}' +
        '.pb-snap-guide-v{width:1px;top:0;bottom:0;}' +
        '.pb-snap-guide-h{height:1px;left:0;right:0;}' +
        // Sprint 29 — Lock: dim + disable the resize/rotate handles (CSS backstop;
        // the mousedown handlers themselves also check the locked flag, this just
        // makes it visually obvious dragging/resizing won't do anything) and show
        // a small badge so it's clear *why* the element won't move.
        '.pb-ff-el.pb-ff-locked .pb-ff-rh,.pb-ff-el.pb-ff-locked .pb-ff-rot-handle{' +
            'pointer-events:none;opacity:.25;}' +
        '.pb-ff-el.pb-ff-locked::after{content:"\\f023";font-family:"Font Awesome 5 Free";' +
            'font-weight:900;position:absolute;top:-20px;right:-2px;font-size:9px;color:#171b24;' +
            'background:#f59e0b;padding:2px 5px;border-radius:3px;pointer-events:none;z-index:10004;}' +
        // Sprint 29 — opacity slider row, same visual language as the rotation row
        '#pbFfCtxMenu .pb-ctx-row input[type=range]{width:110px;accent-color:#dc3545;}' +
        '#pbFfCtxMenu .pb-ctx-opacity-val{color:#9ca3af;font-size:11px;width:32px;text-align:right;flex-shrink:0;}';
    document.head.appendChild(st);

    // Sprint 26 — floating badge that follows the cursor during resize/rotate/
    // move, showing the live value (dimensions, degrees, or position). Same
    // visual language as the existing image-resize and spacer-height labels
    // elsewhere in this file — one shared element, reused for all three.
    var _ffDimLabel = null;
    function ensureFfDimLabel() {
        if (_ffDimLabel) return _ffDimLabel;
        _ffDimLabel = document.createElement('div');
        _ffDimLabel.id = 'pbFfDimLabel';
        _ffDimLabel.style.cssText =
            'position:fixed;z-index:99999;background:#dc3545;color:#fff;' +
            'font-size:.72rem;font-weight:700;font-family:sans-serif;' +
            'padding:3px 10px;border-radius:10px;pointer-events:none;display:none;' +
            'box-shadow:0 2px 8px rgba(220,53,69,.4);letter-spacing:.03em;white-space:nowrap;';
        document.body.appendChild(_ffDimLabel);
        return _ffDimLabel;
    }
    function showFfDimLabel(text, clientX, clientY) {
        var lb = ensureFfDimLabel();
        lb.textContent = text;
        lb.style.display = 'block';
        lb.style.top  = (clientY - 28) + 'px';
        lb.style.left = (clientX + 14) + 'px';
    }
    function hideFfDimLabel() { if (_ffDimLabel) _ffDimLabel.style.display = 'none'; }

    var dragEl = null, startX = 0, startY = 0,
        origLeft = 0, origTop = 0, bW = 0, bH = 0, elW = 0, elH = 0, moved = false, dragShift = false;
    // F4 — resize state
    var resizeEl = null, rStartX = 0, rStartY = 0, rOrigW = 0, rOrigH = 0, rMaxW = 0, rMaxH = 0, rDir = 'se', rOrigLeft = 0, rOrigTop = 0;
    // Sprint 15 — focal-point pan state (Alt+drag inside a cover-fit image)
    var panImg = null, panEl = null, panStartX = 0, panStartY = 0, panOrigX = 50, panOrigY = 50, panW = 0, panH = 0;
    // Sprint 19 — rotation handle drag state
    var rotEl = null, rotStartAngle = 0, rotOrigRot = 0, rotCX = 0, rotCY = 0, rotCurrentDeg = 0;
    // Sprint 18 — marquee (rubber-band) multi-select state
    var marqueeBlock = null, marqueeStartX = 0, marqueeStartY = 0, marqueeEl = null, marqueeShift = false;
    var marqueeX = 0, marqueeY = 0, marqueeW = 0, marqueeH = 0; // current rect, updated live during drag
    // Sprint 18 — group-drag state: every selected element's own start position/
    // bounds, so a multi-select drag moves them all together in one gesture.
    var groupDrag = null;
    // Sprint 17 — snap-to-guides state
    var SNAP_PX = 6; // threshold, in block-local px, for a guide to "catch"
    var _guideV = null, _guideH = null, _guideBlock = null;

    function ensureSnapGuides(block) {
        if (_guideBlock !== block) {
            if (_guideV && _guideV.parentNode) _guideV.parentNode.removeChild(_guideV);
            if (_guideH && _guideH.parentNode) _guideH.parentNode.removeChild(_guideH);
            _guideV = document.createElement('div'); _guideV.className = 'pb-snap-guide pb-snap-guide-v';
            _guideH = document.createElement('div'); _guideH.className = 'pb-snap-guide pb-snap-guide-h';
            block.appendChild(_guideV); block.appendChild(_guideH);
            _guideBlock = block;
        }
    }
    function hideSnapGuides() {
        if (_guideV) _guideV.style.display = 'none';
        if (_guideH) _guideH.style.display = 'none';
    }
    function showGuideV(x) { if (_guideV) { _guideV.style.left = x + 'px'; _guideV.style.display = 'block'; } }
    function showGuideH(y) { if (_guideH) { _guideH.style.top = y + 'px'; _guideH.style.display = 'block'; } }

    // Collect candidate snap positions (in block-local px) from sibling elements'
    // edges/centers plus the block's own edges/center. `exclude` is the element
    // being dragged/resized, so it never snaps against itself.
    function collectSnapTargets(block, exclude, bw, bh) {
        var xs = [0, bw / 2, bw], ys = [0, bh / 2, bh];
        var sibs = block.querySelectorAll('.pb-ff-el');
        for (var i = 0; i < sibs.length; i++) {
            var s = sibs[i];
            if (s === exclude) continue;
            var sl = parseInt(s.style.left, 10) || 0, st = parseInt(s.style.top, 10) || 0;
            var sw = s.offsetWidth, sh = s.offsetHeight;
            xs.push(sl, sl + sw / 2, sl + sw);
            ys.push(st, st + sh / 2, st + sh);
        }
        return { xs: xs, ys: ys };
    }
    // Find the closest target to `val` within SNAP_PX; returns the target or null.
    function nearestSnap(val, targets) {
        var best = null, bestDist = SNAP_PX + 1;
        for (var i = 0; i < targets.length; i++) {
            var d = Math.abs(targets[i] - val);
            if (d < bestDist) { bestDist = d; best = targets[i]; }
        }
        return best;
    }

    // Sprint 18 — begin a rubber-band marquee. Coordinates are block-local
    // (same convention as everything else here), computed from the block's
    // own bounding rect so it works regardless of page scroll position.
    function startMarquee(e, block) {
        marqueeBlock = block;
        var br = block.getBoundingClientRect();
        marqueeStartX = e.clientX - br.left;
        marqueeStartY = e.clientY - br.top;
        marqueeShift = e.shiftKey;
        if (!marqueeEl) { marqueeEl = document.createElement('div'); marqueeEl.className = 'pb-marquee'; }
        block.appendChild(marqueeEl);
        marqueeEl.style.left = marqueeStartX + 'px';
        marqueeEl.style.top  = marqueeStartY + 'px';
        marqueeEl.style.width = '0px'; marqueeEl.style.height = '0px';
        marqueeEl.style.display = 'block';
        marqueeX = marqueeStartX; marqueeY = marqueeStartY; marqueeW = 0; marqueeH = 0;
    }

    // Sprint 18 — begin dragging every element in the current multi-selection
    // together. Each one tracks its own block bounds independently (in the
    // common case they're all in the same freeform block, but this stays
    // correct even if a future feature lets selection span blocks).
    function startGroupDrag(e) {
        groupDrag = [];
        startX = e.clientX; startY = e.clientY;
        for (var i = 0; i < _selEls.length; i++) {
            var gel = _selEls[i];
            if (getTextStyle(gel).locked) continue; // Sprint 29 — locked members sit out the group drag entirely
            var gblock = gel.closest('.pb-ff-host');
            var gbr = gblock ? gblock.getBoundingClientRect() : { width: 99999, height: 99999 };
            groupDrag.push({
                el: gel,
                left: parseInt(gel.style.left, 10) || 0,
                top:  parseInt(gel.style.top, 10)  || 0,
                w: gel.offsetWidth, h: gel.offsetHeight,
                bW: gbr.width, bH: gbr.height
            });
            gel.classList.add('pb-ff-dragging');
        }
    }

    document.addEventListener('mousedown', function(e) {
        if (e.button !== 0) return; // left button only — right-click opens the menu
        if (isMobile()) return;     // F5: no desktop drag while in mobile preview
        if (_editingEl) return;     // F6: no drag while editing text
        var el = (e.target && e.target.closest) ? e.target.closest('.pb-ff-el') : null;
        if (!el) {
            // Sprint 18 — clicking empty space inside a freeform block starts a
            // marquee select instead of doing nothing.
            var mblock = (e.target && e.target.closest) ? e.target.closest('.pb-ff-host') : null;
            if (mblock) { startMarquee(e, mblock); e.preventDefault(); }
            return;
        }
        var block = el.closest('.pb-ff-host');
        if (!block) return;
        dragShift = e.shiftKey;
        // Sprint 29 — locked elements can't be dragged, solo or as part of a
        // multi-select group drag. They can still be selected/right-clicked
        // (this handler doesn't do selection itself), just not moved.
        if (getTextStyle(el).locked) return;
        // Sprint 18 — dragging any already-multi-selected element (without Shift,
        // which is reserved for toggling membership) moves the whole set together.
        if (_selEls.length > 1 && _selEls.indexOf(el) !== -1 && !e.shiftKey) {
            startGroupDrag(e);
            e.preventDefault();
            return;
        }
        // Sprint 15 — Alt+drag directly on a cover-fit image repositions the crop
        // focal point instead of moving the element. Only kicks in on the element
        // that's already selected, so a stray Alt-click elsewhere can't trigger it.
        var pimg = el.querySelector('.pb-ff-img');
        if (e.altKey && pimg && _selEl === el && pimg.style.objectFit === 'cover') {
            var ts0 = getTextStyle(el);
            panImg = pimg; panEl = el;
            panStartX = e.clientX; panStartY = e.clientY;
            panOrigX = (ts0.focal_x !== undefined && ts0.focal_x !== '') ? parseFloat(ts0.focal_x) : 50;
            panOrigY = (ts0.focal_y !== undefined && ts0.focal_y !== '') ? parseFloat(ts0.focal_y) : 50;
            var ibr = pimg.getBoundingClientRect();
            panW = ibr.width; panH = ibr.height;
            e.preventDefault();
            return;
        }
        dragEl   = el;
        startX   = e.clientX; startY = e.clientY;
        origLeft = parseInt(el.style.left, 10) || 0;
        origTop  = parseInt(el.style.top, 10)  || 0;
        var br   = block.getBoundingClientRect();
        bW = br.width; bH = br.height;
        elW = el.offsetWidth; elH = el.offsetHeight;
        moved = false;
        el.classList.add('pb-ff-dragging');
        e.preventDefault(); // stop text/image selection-drag
    });

    document.addEventListener('mousemove', function(e) {
        if (marqueeBlock) {
            var mbr = marqueeBlock.getBoundingClientRect();
            var curX = e.clientX - mbr.left, curY = e.clientY - mbr.top;
            var mx = Math.min(curX, marqueeStartX), my = Math.min(curY, marqueeStartY);
            var mw = Math.abs(curX - marqueeStartX), mh = Math.abs(curY - marqueeStartY);
            marqueeX = mx; marqueeY = my; marqueeW = mw; marqueeH = mh;
            marqueeEl.style.left = mx + 'px'; marqueeEl.style.top = my + 'px';
            marqueeEl.style.width = mw + 'px'; marqueeEl.style.height = mh + 'px';
            var cand = marqueeBlock.querySelectorAll('.pb-ff-el');
            for (var ci = 0; ci < cand.length; ci++) {
                var c = cand[ci];
                var ccl = parseInt(c.style.left, 10) || 0, cct = parseInt(c.style.top, 10) || 0;
                var ccw = c.offsetWidth, cch = c.offsetHeight;
                var hit = !(ccl > mx + mw || ccl + ccw < mx || cct > my + mh || cct + cch < my);
                c.classList.toggle('pb-ff-multisel', hit);
            }
            return;
        }
        if (groupDrag) {
            var gdx = e.clientX - startX, gdy = e.clientY - startY;
            for (var gi = 0; gi < groupDrag.length; gi++) {
                var g = groupDrag[gi];
                var gnl = Math.max(0, Math.min(g.left + gdx, Math.max(0, g.bW - g.w)));
                var gnt = Math.max(0, Math.min(g.top + gdy, Math.max(0, g.bH - g.h)));
                g.el.style.left = gnl + 'px'; g.el.style.top = gnt + 'px';
            }
            return;
        }
        // Sprint 20 — rotation drag: rotate the outer wrapper (not inner content)
        if (rotEl) {
            var curAngle = Math.atan2(e.clientY - rotCY, e.clientX - rotCX) * 180 / Math.PI;
            var delta = curAngle - rotStartAngle;
            var newRot = pbNormalizeRotation(rotOrigRot + delta);
            if (e.shiftKey) newRot = Math.round(newRot / 15) * 15;
            rotCurrentDeg = newRot;
            rotEl.style.transform = newRot ? 'rotate(' + newRot + 'deg)' : '';
            showFfDimLabel(newRot + '°' + (e.shiftKey ? ' (snapped)' : ''), e.clientX, e.clientY);
            return;
        }
        if (panImg) {
            var pdx = e.clientX - panStartX, pdy = e.clientY - panStartY;
            var fx = panW > 0 ? panOrigX - (pdx / panW) * 100 : panOrigX;
            var fy = panH > 0 ? panOrigY - (pdy / panH) * 100 : panOrigY;
            fx = Math.max(0, Math.min(100, fx));
            fy = Math.max(0, Math.min(100, fy));
            panImg.style.objectPosition = fx + '% ' + fy + '%';
            return;
        }
        if (resizeEl) {
            var rdx = e.clientX - rStartX, rdy = e.clientY - rStartY;
            // Sprint 20 — if the element is rotated, the resize handles are at rotated
            // positions in viewport space. We must un-rotate the mouse delta back into
            // the element's own local coordinate system before applying it.
            var resRot = pbNormalizeRotation(getTextStyle(resizeEl).rotation);
            if (resRot) {
                var resRad = resRot * Math.PI / 180;
                var cosr = Math.cos(resRad), sinr = Math.sin(resRad);
                var rdxL = rdx * cosr + rdy * sinr;
                var rdyL = -rdx * sinr + rdy * cosr;
                rdx = rdxL; rdy = rdyL;
            }
            var nw = rOrigW, nh = rOrigH, nl2 = rOrigLeft, nt2 = rOrigTop;
            var minW = 24, minH = 16;
            // Each direction adjusts width/height and optionally top/left
            if (rDir === 'se') { nw = rOrigW + rdx; nh = rOrigH + rdy; }
            else if (rDir === 's') { nh = rOrigH + rdy; }
            else if (rDir === 'e') { nw = rOrigW + rdx; }
            else if (rDir === 'sw') { nw = rOrigW - rdx; nl2 = rOrigLeft + rdx; nh = rOrigH + rdy; }
            else if (rDir === 'w') { nw = rOrigW - rdx; nl2 = rOrigLeft + rdx; }
            else if (rDir === 'n') { nh = rOrigH - rdy; nt2 = rOrigTop + rdy; }
            else if (rDir === 'ne') { nw = rOrigW + rdx; nh = rOrigH - rdy; nt2 = rOrigTop + rdy; }
            else if (rDir === 'nw') { nw = rOrigW - rdx; nl2 = rOrigLeft + rdx; nh = rOrigH - rdy; nt2 = rOrigTop + rdy; }
            // Proportional lock (Shift)
            if (e.shiftKey && rOrigW > 0 && rOrigH > 0) {
                var ratio = rOrigW / rOrigH;
                var growsW = rDir === 'e' || rDir === 'se' || rDir === 'ne' || rDir === 'sw' || rDir === 'nw';
                if (growsW) { nh = nw / ratio; if (rDir === 'n' || rDir === 'nw') nt2 = rOrigTop + rOrigH - nh; }
                else { nw = nh * ratio; if (rDir === 'w' || rDir === 'sw' || rDir === 'nw') nl2 = rOrigLeft + rOrigW - nw; }
            }
            // Clamp
            if (nw < minW) { var dw = minW - nw; nw = minW; if (rDir === 'w' || rDir === 'sw' || rDir === 'nw') nl2 -= dw; }
            if (nh < minH) { var dh = minH - nh; nh = minH; if (rDir === 'n' || rDir === 'ne' || rDir === 'nw') nt2 -= dh; }
            nl2 = Math.max(0, nl2); nt2 = Math.max(0, nt2);
            nw = Math.min(nw, rMaxW - nl2); nh = Math.min(nh, rMaxH - nt2);
            // Snap on SE resize
            if (!e.shiftKey && (rDir === 'se' || rDir === 'e' || rDir === 's')) {
                var rBlock2 = resizeEl.closest('.pb-ff-host');
                var rTgt = collectSnapTargets(rBlock2, resizeEl, rMaxW, rMaxH);
                if (rDir !== 's') {
                    var rSnX = nearestSnap(nl2 + nw, rTgt.xs);
                    if (rSnX !== null) { nw = rSnX - nl2; showGuideV(rSnX); } else if (_guideV) _guideV.style.display = 'none';
                }
                if (rDir !== 'e') {
                    var rSnY = nearestSnap(nt2 + nh, rTgt.ys);
                    if (rSnY !== null) { nh = rSnY - nt2; showGuideH(rSnY); } else if (_guideH) _guideH.style.display = 'none';
                }
            }
            resizeEl.style.width  = Math.max(minW, nw) + 'px';
            resizeEl.style.height = Math.max(minH, nh) + 'px';
            resizeEl.style.left   = nl2 + 'px';
            resizeEl.style.top    = nt2 + 'px';
            showFfDimLabel(Math.round(Math.max(minW, nw)) + ' × ' + Math.round(Math.max(minH, nh)) + ' px', e.clientX, e.clientY);
            return;
        }
        if (!dragEl) return;
        var dx = e.clientX - startX, dy = e.clientY - startY;
        if (!moved && (Math.abs(dx) > 2 || Math.abs(dy) > 2)) moved = true;
        var nl = origLeft + dx, nt = origTop + dy;
        nl = Math.max(0, Math.min(nl, Math.max(0, bW - elW)));
        nt = Math.max(0, Math.min(nt, Math.max(0, bH - elH)));
        if (moved && !e.altKey) {
            var block = dragEl.closest('.pb-ff-host');
            var targets = collectSnapTargets(block, dragEl, bW, bH);
            var leftSnap = nearestSnap(nl, targets.xs);
            var centerSnap = nearestSnap(nl + elW / 2, targets.xs);
            var rightSnap = nearestSnap(nl + elW, targets.xs);
            var topSnap = nearestSnap(nt, targets.ys);
            var midSnap = nearestSnap(nt + elH / 2, targets.ys);
            var botSnap = nearestSnap(nt + elH, targets.ys);
            ensureSnapGuides(block);
            var snappedX = false, snappedY = false;
            if (leftSnap !== null)        { nl = leftSnap; showGuideV(leftSnap); snappedX = true; }
            else if (centerSnap !== null) { nl = centerSnap - elW / 2; showGuideV(centerSnap); snappedX = true; }
            else if (rightSnap !== null)  { nl = rightSnap - elW; showGuideV(rightSnap); snappedX = true; }
            if (topSnap !== null)        { nt = topSnap; showGuideH(topSnap); snappedY = true; }
            else if (midSnap !== null)   { nt = midSnap - elH / 2; showGuideH(midSnap); snappedY = true; }
            else if (botSnap !== null)   { nt = botSnap - elH; showGuideH(botSnap); snappedY = true; }
            if (_guideV && !snappedX) _guideV.style.display = 'none';
            if (_guideH && !snappedY) _guideH.style.display = 'none';
        } else {
            hideSnapGuides();
        }
        dragEl.style.left = nl + 'px';
        dragEl.style.top  = nt + 'px';
        if (moved) showFfDimLabel('X: ' + Math.round(nl) + '  Y: ' + Math.round(nt), e.clientX, e.clientY);
    });

    document.addEventListener('mouseup', function() {
        hideSnapGuides();
        hideFfDimLabel();
        if (marqueeBlock) {
            var hits = [];
            var allEls = marqueeBlock.querySelectorAll('.pb-ff-el');
            for (var hi = 0; hi < allEls.length; hi++) {
                var he = allEls[hi];
                he.classList.remove('pb-ff-multisel');
                var hl = parseInt(he.style.left, 10) || 0, ht = parseInt(he.style.top, 10) || 0;
                var hw = he.offsetWidth, hh = he.offsetHeight;
                if (!(hl > marqueeX + marqueeW || hl + hw < marqueeX || ht > marqueeY + marqueeH || ht + hh < marqueeY)) {
                    hits.push(he);
                }
            }
            if (marqueeEl) marqueeEl.style.display = 'none';
            var wasShiftM = marqueeShift;
            marqueeBlock = null;
            if (hits.length) {
                if (wasShiftM) {
                    var union = _selEls.length ? _selEls.slice() : (_selEl ? [_selEl] : []);
                    hits.forEach(function(h) { if (union.indexOf(h) === -1) union.push(h); });
                    setSelection(union);
                } else {
                    setSelection(hits);
                }
            } else if (!wasShiftM) {
                setSelection([]);
            }
            return;
        }
        if (groupDrag) {
            var gd = groupDrag; groupDrag = null;
            gd.forEach(function(g) {
                g.el.classList.remove('pb-ff-dragging');
                var geid = parseInt(g.el.dataset.pbElementId, 10);
                var gl = parseInt(g.el.style.left, 10) || 0, gt = parseInt(g.el.style.top, 10) || 0;
                if (geid) toParent({ type: 'pb_ff_move', element_id: geid, pos_x: gl, pos_y: gt });
            });
            pushFfSnapshot();
            return;
        }
        if (rotEl) {
            var finalRot = pbNormalizeRotation(rotCurrentDeg);
            setTextStyleProp(rotEl, 'rotation', finalRot === 0 ? '' : finalRot);
            syncTextToolbar(rotEl);
            rotEl = null; rotCurrentDeg = 0;
            return;
        }
        if (panImg) {
            var pel = panEl; panImg = null; panEl = null;
            var pos = pel.querySelector('.pb-ff-img').style.objectPosition;
            var pm = /^([\d.]+)%\s+([\d.]+)%$/.exec(pos || '');
            var fxOut = pm ? parseFloat(pm[1]) : 50, fyOut = pm ? parseFloat(pm[2]) : 50;
            setTextStyleProps(pel, {
                focal_x: Math.round(fxOut) === 50 ? '' : Math.round(fxOut),
                focal_y: Math.round(fyOut) === 50 ? '' : Math.round(fyOut)
            });
            return;
        }
        if (resizeEl) {
            var rel = resizeEl; resizeEl = null;
            var rid = parseInt(rel.dataset.pbElementId, 10);
            var w = parseInt(rel.style.width, 10)  || rel.offsetWidth;
            var h = parseInt(rel.style.height, 10) || rel.offsetHeight;
            var rl = parseInt(rel.style.left, 10)  || 0;
            var rt = parseInt(rel.style.top, 10)   || 0;
            if (rid) {
                toParent({ type: 'pb_ff_resize', element_id: rid, width: w, height: h });
                // If top/left changed (N/W/NW/SW/NE handles), also save the new position
                if (rl !== rOrigLeft || rt !== rOrigTop) {
                    toParent({ type: 'pb_ff_move', element_id: rid, pos_x: rl, pos_y: rt });
                }
                pushFfSnapshot();
            }
            return;
        }
        if (!dragEl) return;
        var el = dragEl; dragEl = null;
        el.classList.remove('pb-ff-dragging');
        if (!moved) {
            if (dragShift) { toggleSelection(el); }
            else { selectFfEl(el); }
            return;
        }
        var eid = parseInt(el.dataset.pbElementId, 10);
        var nl  = parseInt(el.style.left, 10) || 0;
        var nt  = parseInt(el.style.top, 10)  || 0;
        if (eid) {
            toParent({ type: 'pb_ff_move', element_id: eid, pos_x: nl, pos_y: nt });
            pushFfSnapshot();
        }
        if (_selEl === el) syncTextToolbar(el); // refresh X/Y inputs
    });

    // ── F4.1/F5 — selection (resize grip) + right-click context menu ──
    var _selEl = null, _ctxMenu = null, _editingEl = null, _editOldContent = '';
    // Sprint 18 — multi-select set, always kept consistent with _selEl: empty
    // when nothing's selected, [_selEl] for an ordinary single selection, and
    // the full set when more than one element is selected via marquee/Shift-click.
    var _selEls = [];

    function isMobile() { return window.innerWidth <= 768; } // 375px preview → true

    // F5 — reorder the mobile stack (mobile_order). dir: -1 up, +1 down.
    // Re-normalizes mobile_order to 1..N and posts only what changed.
    function ffMobileMove(el, dir) {
        var block = el.closest('.pb-ff-host');
        if (!block) return;
        var els = Array.prototype.slice.call(block.querySelectorAll('.pb-ff-el'));
        els.sort(function(a, b) {
            return ((parseInt(a.style.order, 10) || 0) - (parseInt(b.style.order, 10) || 0));
        });
        var idx = els.indexOf(el);
        var swap = idx + dir;
        if (swap < 0 || swap >= els.length) return; // already at the edge
        var t = els[idx]; els[idx] = els[swap]; els[swap] = t;
        for (var i = 0; i < els.length; i++) {
            var no = i + 1;
            if ((parseInt(els[i].style.order, 10) || 0) !== no) {
                els[i].style.order = no;
                var eid = parseInt(els[i].dataset.pbElementId, 10);
                if (eid) toParent({ type: 'pb_ff_mobile', element_id: eid, mobile_order: no });
            }
        }
        pushFfSnapshot(); // F8 — capture post-reorder state
    }

    // Re-normalize the whole stack to z = 1..N (always positive, so an element
    // can never drop behind the block). Moves el to front or back, then posts
    // only the elements whose z actually changed.
    function ffRestack(el, toFront) {
        var block = el.closest('.pb-ff-host');
        if (!block) return;
        var els = Array.prototype.slice.call(block.querySelectorAll('.pb-ff-el'));
        els.sort(function(a, b) {
            return ((parseInt(a.style.zIndex, 10) || 0) - (parseInt(b.style.zIndex, 10) || 0));
        });
        var idx = els.indexOf(el);
        if (idx >= 0) els.splice(idx, 1);
        if (toFront) els.push(el); else els.unshift(el);
        for (var i = 0; i < els.length; i++) {
            var nz = i + 1; // 1..N, never 0/negative
            if ((parseInt(els[i].style.zIndex, 10) || 0) !== nz) {
                els[i].style.zIndex = nz;
                var eid = parseInt(els[i].dataset.pbElementId, 10);
                if (eid) toParent({ type: 'pb_ff_z', element_id: eid, z_index: nz });
            }
        }
        pushFfSnapshot(); // F8 — capture post-restack state
    }

    // Sprint 19 — create all selection handles: 8-direction resize + 4 corner
    // rotation handles. Appended to the element as children so they move with it.
    var RESIZE_DIRS = ['nw','n','ne','e','se','s','sw','w'];
    function makeSelectionHandles() {
        var frag = document.createDocumentFragment();

        // — 8 resize handles —
        RESIZE_DIRS.forEach(function(dir) {
            var h = document.createElement('div');
            h.className = 'pb-ff-rh pb-ff-rh-' + dir;
            h.dataset.rhDir = dir;
            h.title = 'Drag to resize' + (dir === 'se' ? ' (Shift = proportional)' : '');
            h.addEventListener('mousedown', function(e) {
                if (e.button !== 0) return;
                e.stopPropagation(); e.preventDefault();
                if (!_selEl) return;
                if (getTextStyle(_selEl).locked) return; // Sprint 29 — locked elements can't be resized
                resizeEl = _selEl; rDir = dir;
                rStartX = e.clientX; rStartY = e.clientY;
                rOrigW = resizeEl.offsetWidth; rOrigH = resizeEl.offsetHeight;
                rOrigLeft = parseInt(resizeEl.style.left, 10) || 0;
                rOrigTop  = parseInt(resizeEl.style.top,  10) || 0;
                var block = resizeEl.closest('.pb-ff-host');
                var br = block ? block.getBoundingClientRect() : { width: 99999, height: 99999 };
                rMaxW = br.width; rMaxH = br.height;
            });
            frag.appendChild(h);
        });

        // — 4 corner rotation handles —
        ['tl','tr','br','bl'].forEach(function(corner) {
            var r = document.createElement('div');
            r.className = 'pb-ff-rot-handle pb-ff-rot-handle-' + corner;
            r.title = 'Drag to rotate';
            r.addEventListener('mousedown', function(e) {
                if (e.button !== 0) return;
                e.stopPropagation(); e.preventDefault();
                if (!_selEl) return;
                if (getTextStyle(_selEl).locked) return; // Sprint 29 — locked elements can't be rotated
                rotEl = _selEl;
                // Center of the wrapper in viewport coords
                var wr = rotEl.getBoundingClientRect();
                rotCX = wr.left + wr.width  / 2;
                rotCY = wr.top  + wr.height / 2;
                // Angle from center to the initial mouse position
                rotStartAngle = Math.atan2(e.clientY - rotCY, e.clientX - rotCX) * 180 / Math.PI;
                rotOrigRot = pbNormalizeRotation(getTextStyle(rotEl).rotation);
            });
            frag.appendChild(r);
        });

        return frag;
    }

    // Thin compatibility shim — still called in a couple of legacy paths
    function makeResizeHandle() { return makeSelectionHandles(); }

    // Sprint 18 — setSelection is the single source of truth for selection state.
    // Pass an array; it will handle deselecting old, selecting new, updating
    // both _selEl and _selEls, attaching/removing the resize handle, and arming
    // the toolbar. Single-element results keep full backward compatibility.
    function setSelection(els) {
        if (els && els.length) _fieldEl = null; // an element is now the toolbar's target
        // 1 — clear previous state
        if (_selEl) {
            _selEl.classList.remove('pb-ff-selected');
            _selEl.querySelectorAll('.pb-ff-rh,.pb-ff-rot-handle').forEach(function(h) { h.remove(); });
        }
        _selEls.forEach(function(e) {
            e.classList.remove('pb-ff-selected');
            e.classList.remove('pb-ff-multisel');
            e.querySelectorAll('.pb-ff-rh,.pb-ff-rot-handle').forEach(function(h) { h.remove(); });
        });
        _selEl = null; _selEls = [];
        hideCtxMenu();
        hideStyleBar();

        if (!els || !els.length) return;

        _selEls = els.slice();
        _selEl  = _selEls[_selEls.length - 1];

        for (var i = 0; i < _selEls.length; i++) {
            var e = _selEls[i];
            if (e === _selEl) {
                e.classList.add('pb-ff-selected');
                e.style.overflow = 'visible'; // rotation + resize handles are outside the box
                if (!isMobile()) e.appendChild(makeSelectionHandles());
            } else {
                e.classList.add('pb-ff-multisel');
            }
        }

        var selFf = _selEl.closest('.pb-ff-host');
        if (selFf) setActiveFreeformUI(selFf);
        syncTextToolbar(_selEl);
    }

    // Convenience wrappers that keep existing call-sites working unchanged
    function selectFfEl(el) {
        if (_selEls.length === 1 && _selEl === el) return; // already sole selection
        setSelection([el]);
    }
    // Sprint 16 — expose for the top-level pb_ff_added handler (Duplicate auto-select)
    window._pbSelectFfEl = selectFfEl;

    function deselectFfEl() { setSelection([]); }
    window._pbDeselectFfEl = function() { if (_selEls.length) deselectFfEl(); };

    // Sprint 18 — Shift-click on an already-selected element removes it from
    // the set; Shift-click on an unselected one adds it.
    function toggleSelection(el) {
        var idx = _selEls.indexOf(el);
        var newSet;
        if (idx !== -1) {
            newSet = _selEls.filter(function(e) { return e !== el; });
        } else {
            newSet = (_selEls.length ? _selEls : (_selEl ? [_selEl] : [])).concat([el]);
        }
        setSelection(newSet);
    }

    // ── F6b — floating text format bar ──
    var _ttbar = null;
    function ensureTextToolbar() {
        if (_ttbar) return _ttbar;
        if (!document.body) return null;
        var bar = document.createElement('div');
        bar.id = 'pbTextToolbar';
        bar.innerHTML =
            '<div class="pb-tt-wrap">'
          + '<button data-tt="undo" class="pb-tt pb-tt-icn" title="Undo (Ctrl+Z)">&#8617;</button>'
          + '<button data-tt="redo" class="pb-tt pb-tt-icn" title="Redo (Ctrl+Y)">&#8618;</button>'
          + '<i class="pb-tt-sep"></i>'
          + '<span class="pb-tt-target" data-tt-target>Click any text to style it</span>'
          + '<i class="pb-tt-sep"></i>'
          + '<button data-ff="bold" class="pb-tt pb-tt-txt" title="Bold (Ctrl+B)" style="font-weight:800">B</button>'
          + '<button data-ff="italic" class="pb-tt pb-tt-txt" title="Italic (Ctrl+I)" style="font-style:italic;font-family:serif">I</button>'
          + '<button data-ff="underline" class="pb-tt pb-tt-txt" title="Underline" style="text-decoration:underline">U</button>'
          + '<i class="pb-tt-sep"></i>'
          + '<select data-ff-font class="pb-tt-sel pb-tt-txt" title="Font family">'
          +   '<option value="">Default font</option>'
          +   '<option value="heading">\u2605 Display \u2014 Bebas Neue</option>'
          +   '<option value="body">\u2605 Body \u2014 Outfit</option>'
          +   '<option value="sans">Sans</option>'
          +   '<option value="serif">Serif</option>'
          +   '<option value="mono">Mono</option>'
          +   '<option value="verdana">Verdana</option>'
          +   '<option value="trebuchet">Trebuchet</option>'
          +   '<option value="palatino">Palatino</option>'
          +   '<option value="impact">Impact</option>'
          +   '<option value="comic">Comic Sans</option>'
          + '</select>'
          + '<i class="pb-tt-sep"></i>'
          + '<button data-ff="size:dec" class="pb-tt pb-tt-txt" title="Smaller">A&minus;</button>'
          + '<input type="number" min="6" max="200" step="1" data-ff-size class="pb-tt-sel pb-tt-txt pb-tt-size" title="Font size (px)">'
          + '<button data-ff="size:inc" class="pb-tt pb-tt-txt" title="Larger">A+</button>'
          + '<i class="pb-tt-sep"></i>'
          + '<button data-ff="align:left" class="pb-tt pb-tt-txt" title="Align left"><svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor"><rect x="1" y="3" width="14" height="2" rx="1"/><rect x="1" y="7" width="9" height="2" rx="1"/><rect x="1" y="11" width="12" height="2" rx="1"/></svg></button>'
          + '<button data-ff="align:center" class="pb-tt pb-tt-txt" title="Align center"><svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor"><rect x="1" y="3" width="14" height="2" rx="1"/><rect x="3.5" y="7" width="9" height="2" rx="1"/><rect x="2" y="11" width="12" height="2" rx="1"/></svg></button>'
          + '<button data-ff="align:right" class="pb-tt pb-tt-txt" title="Align right"><svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor"><rect x="1" y="3" width="14" height="2" rx="1"/><rect x="6" y="7" width="9" height="2" rx="1"/><rect x="3" y="11" width="12" height="2" rx="1"/></svg></button>'
          + '<i class="pb-tt-sep"></i>'
          + '<span data-ff="color:#111827" class="pb-tt-sw pb-tt-txt" style="background:#111827" title="Dark"></span>'
          + '<span data-ff="color:#ffffff" class="pb-tt-sw pb-tt-txt" style="background:#fff;border:1px solid #c7c7c7" title="White"></span>'
          + '<span data-ff="color:#6b7280" class="pb-tt-sw pb-tt-txt" style="background:#6b7280" title="Gray"></span>'
          + '<span data-ff="color:#dc3545" class="pb-tt-sw pb-tt-txt" style="background:#dc3545" title="Red"></span>'
          + '<span data-ff="color:#ea580c" class="pb-tt-sw pb-tt-txt" style="background:#ea580c" title="Orange"></span>'
          + '<span data-ff="color:#f59e0b" class="pb-tt-sw pb-tt-txt" style="background:#f59e0b" title="Amber"></span>'
          + '<span data-ff="color:#16a34a" class="pb-tt-sw pb-tt-txt" style="background:#16a34a" title="Green"></span>'
          + '<span data-ff="color:#2563eb" class="pb-tt-sw pb-tt-txt" style="background:#2563eb" title="Blue"></span>'
          + '<span data-ff="color:#7c3aed" class="pb-tt-sw pb-tt-txt" style="background:#7c3aed" title="Purple"></span>'
          + '<label class="pb-tt-sw pb-tt-txt pb-tt-custom" title="Custom color"><input type="color" data-ff-color></label>'
          + '<i class="pb-tt-sep pb-tt-img"></i>'
          + '<button data-tt="replace" class="pb-tt pb-tt-img" title="Replace this image">Replace</button>'
          + '<button data-ff="fit:cover" class="pb-tt pb-tt-img" title="Fill the box (crop to fit)">Fill</button>'
          + '<button data-ff="fit:contain" class="pb-tt pb-tt-img" title="Fit inside (no crop)">Fit</button>'
          + '<button data-ff="focal:reset" class="pb-tt pb-tt-img" title="Hold Alt and drag the image to reposition the crop. Click to recenter.">Center&nbsp;crop</button>'
          + '<i class="pb-tt-sep pb-tt-img"></i>'
          + '<button data-ff="radius:0" class="pb-tt pb-tt-img" title="Square corners"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="2.5" y="2.5" width="11" height="11"/></svg></button>'
          + '<button data-ff="radius:16" class="pb-tt pb-tt-img" title="Rounded corners"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="2.5" y="2.5" width="11" height="11" rx="4"/></svg></button>'
          + '<button data-ff="radius:9999" class="pb-tt pb-tt-img" title="Circle"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="8" cy="8" r="5.6"/></svg></button>'
          + '<i class="pb-tt-sep pb-tt-img"></i>'
          + '<span data-ff="imgborder:none" class="pb-tt-sw pb-tt-img" style="background:transparent;border:1px dashed #999" title="No border"></span>'
          + '<span data-ff="imgborder:white" class="pb-tt-sw pb-tt-img" style="background:#fff;box-shadow:inset 0 0 0 1px #bbb" title="White border"></span>'
          + '<span data-ff="imgborder:dark" class="pb-tt-sw pb-tt-img" style="background:#111827" title="Dark border"></span>'
          + '<i class="pb-tt-sep pb-tt-img"></i>'
          + '<button data-ff="imgshadow:none" class="pb-tt pb-tt-img" title="No shadow">No&nbsp;sh.</button>'
          + '<button data-ff="imgshadow:soft" class="pb-tt pb-tt-img" title="Soft shadow">Soft</button>'
          + '<button data-ff="imgshadow:strong" class="pb-tt pb-tt-img" title="Strong shadow">Strong</button>'
          + '<i class="pb-tt-sep pb-tt-shape"></i>'
          + '<span data-ff="fill:#dc3545" class="pb-tt-sw pb-tt-shape" style="background:#dc3545" title="Red fill"></span>'
          + '<span data-ff="fill:#111827" class="pb-tt-sw pb-tt-shape" style="background:#111827" title="Dark fill"></span>'
          + '<span data-ff="fill:#ffffff" class="pb-tt-sw pb-tt-shape" style="background:#fff;border:1px solid #c7c7c7" title="White fill"></span>'
          + '<span data-ff="fill:#f59e0b" class="pb-tt-sw pb-tt-shape" style="background:#f59e0b" title="Amber fill"></span>'
          + '<span data-ff="fill:#16a34a" class="pb-tt-sw pb-tt-shape" style="background:#16a34a" title="Green fill"></span>'
          + '<span data-ff="fill:#2563eb" class="pb-tt-sw pb-tt-shape" style="background:#2563eb" title="Blue fill"></span>'
          + '<label class="pb-tt-sw pb-tt-shape pb-tt-custom" title="Custom fill"><input type="color" data-ff-fill></label>'
          + '<i class="pb-tt-sep pb-tt-shape pb-tt-radius"></i>'
          + '<button data-ff="radius:0" class="pb-tt pb-tt-shape pb-tt-radius" title="Square corners"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="2.5" y="2.5" width="11" height="11"/></svg></button>'
          + '<button data-ff="radius:16" class="pb-tt pb-tt-shape pb-tt-radius" title="Rounded corners"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="2.5" y="2.5" width="11" height="11" rx="4"/></svg></button>'
          + '<button data-ff="radius:9999" class="pb-tt pb-tt-shape pb-tt-radius" title="Circle / pill"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="8" cy="8" r="5.6"/></svg></button>'
          + '<i class="pb-tt-sep pb-tt-shape"></i>'
          + '<span data-ff="imgborder:none" class="pb-tt-sw pb-tt-shape" title="No outline" style="background:transparent;border:1px dashed #999">∅</span>'
          + '<span data-ff="imgborder:white" class="pb-tt-sw pb-tt-shape" style="background:#fff;box-shadow:inset 0 0 0 1px #bbb" title="White outline"></span>'
          + '<span data-ff="imgborder:dark" class="pb-tt-sw pb-tt-shape" style="background:#111827" title="Dark outline"></span>'
          + '<i class="pb-tt-sep pb-tt-rot"></i>'
          + '<button data-ff="rotate:-15" class="pb-tt pb-tt-rot" title="Rotate -15°"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M3 8a5 5 0 1 1 1.6 3.7M3 8V4M3 8h4"/></svg></button>'
          + '<input type="number" min="0" max="359" step="1" data-ff-rotate-input class="pb-tt-sel pb-tt-rot" style="width:52px;text-align:center;" title="Rotation in degrees (0–359)">'
          + '<button data-ff="rotate:15" class="pb-tt pb-tt-rot" title="Rotate +15°"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" style="transform:scaleX(-1)"><path d="M3 8a5 5 0 1 1 1.6 3.7M3 8V4M3 8h4"/></svg></button>'
          + '<button data-ff="rotate:0" class="pb-tt pb-tt-rot" title="Reset rotation">0°</button>'
          + '<i class="pb-tt-sep pb-tt-elsel"></i>'
          + '<span class="pb-tt-dim-label pb-tt-elsel">W</span><input type="number" min="20" step="1" data-dim="w" class="pb-tt-sel pb-tt-dim pb-tt-elsel" title="Width (px)">'
          + '<span class="pb-tt-dim-label pb-tt-elsel">H</span><input type="number" min="12" step="1" data-dim="h" class="pb-tt-sel pb-tt-dim pb-tt-elsel" title="Height (px)">'
          + '<span class="pb-tt-dim-label pb-tt-elsel">X</span><input type="number" min="0" step="1" data-dim="x" class="pb-tt-sel pb-tt-dim pb-tt-elsel" title="X position (px)">'
          + '<span class="pb-tt-dim-label pb-tt-elsel">Y</span><input type="number" min="0" step="1" data-dim="y" class="pb-tt-sel pb-tt-dim pb-tt-elsel" title="Y position (px)">'
          + '<i class="pb-tt-sep pb-tt-el"></i>'
          + '<button data-tt="front" class="pb-tt pb-tt-el" title="Bring forward"><svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor"><path d="M8 2l5 5h-3v6H6V7H3z"/></svg></button>'
          + '<button data-tt="back" class="pb-tt pb-tt-el" title="Send back"><svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor"><path d="M8 14l5-5h-3V3H6v6H3z"/></svg></button>'
          + '<button data-tt="duplicate" class="pb-tt pb-tt-el" title="Duplicate (Ctrl+D)"><svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="2" y="2" width="9" height="9" rx="1.5"/><rect x="5.5" y="5.5" width="9" height="9" rx="1.5" fill="#171b24"/></svg></button>'
          + '<button data-tt="delete" class="pb-tt pb-tt-el" title="Delete element (Del)"><svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor"><path d="M6 1h4l1 1h3v2H2V2h3zM3.5 5h9l-.8 9.2a1 1 0 0 1-1 .8H5.3a1 1 0 0 1-1-.8z"/></svg></button>'
          + '<i class="pb-tt-sep"></i>'
          + '<button data-ff="clear:1" class="pb-tt pb-tt-el" title="Reset styling">Reset</button>'
          + '<span class="pb-tt-frame-hint">Corners don\'t apply — use the outline swatches for a stroke</span>'
          + '</div>';
        document.body.appendChild(bar);
        var st = document.createElement('style');
        st.textContent =
            '#pbTextToolbar{position:fixed;top:0;left:0;right:0;z-index:2147483000;background:#171b24;'
          + 'border-bottom:1px solid rgba(255,255,255,.1);box-shadow:0 2px 14px rgba(0,0,0,.35);font-family:sans-serif;}'
          + '#pbTextToolbar .pb-tt-wrap{display:flex;align-items:center;gap:4px;padding:6px 10px;flex-wrap:wrap;}'
          + '#pbTextToolbar .pb-tt{background:#2b313f;color:#e6e9ef;border:1px solid rgba(255,255,255,.12);'
          + 'border-radius:6px;padding:4px 7px;font-size:12px;cursor:pointer;line-height:1.5;min-width:28px;text-align:center;}'
          + '#pbTextToolbar .pb-tt:hover{background:#3a4150;}'
          + '#pbTextToolbar .pb-tt.active{background:#dc3545;border-color:#dc3545;color:#fff;}'
          + '#pbTextToolbar .pb-tt-icn{font-size:16px;line-height:1;padding:3px 9px;}'
          + '#pbTextToolbar .pb-tt-sel{background:#2b313f;color:#e6e9ef;border:1px solid rgba(255,255,255,.12);'
          + 'border-radius:6px;padding:4px 6px;font-size:12px;cursor:pointer;max-width:170px;}'
          + '#pbTextToolbar .pb-tt-sep{width:1px;height:18px;background:rgba(255,255,255,.14);display:inline-block;}'
          + '#pbTextToolbar .pb-tt-sw{width:20px;height:20px;border-radius:4px;cursor:pointer;display:inline-block;}'
          + '#pbTextToolbar .pb-tt-sw:hover{outline:2px solid rgba(255,255,255,.55);}'
          + '#pbTextToolbar .pb-tt-custom{position:relative;overflow:hidden;padding:0;'
          + 'background:conic-gradient(red,orange,yellow,lime,cyan,blue,magenta,red);border:1px solid rgba(255,255,255,.35);}'
          + '#pbTextToolbar .pb-tt-custom input{position:absolute;inset:-6px;width:200%;height:200%;border:none;padding:0;margin:0;cursor:pointer;opacity:0;}'
          + '#pbTextToolbar .pb-tt-dim{width:48px;text-align:center;}'
          + '#pbTextToolbar .pb-tt-dim-label{color:#9ca3af;font-size:10px;font-weight:700;margin-left:4px;}'
          + '#pbTextToolbar:not(.pb-tt-elsel) .pb-tt-dim{display:none;}'
          + '#pbTextToolbar:not(.pb-tt-elsel) .pb-tt-dim-label{display:none;}'
          + '#pbTextToolbar .pb-tt-frame-hint{color:#8b93a7;font-size:11px;margin-left:6px;display:none;}'
          + '#pbTextToolbar:not(.pb-tt-armed) .pb-tt-txt{opacity:.35;pointer-events:none;}'
          + '#pbTextToolbar:not(.pb-tt-elsel) .pb-tt-el{opacity:.35;pointer-events:none;}'
          + '#pbTextToolbar:not(.pb-tt-imgsel) .pb-tt-img{opacity:.35;pointer-events:none;}'
          + '#pbTextToolbar:not(.pb-tt-shapesel) .pb-tt-shape{opacity:.35;pointer-events:none;}'
          + '#pbTextToolbar.pb-tt-shapeclip .pb-tt-radius{opacity:.25;pointer-events:none;}'
          + '#pbTextToolbar:not(.pb-tt-imgsel):not(.pb-tt-shapesel) .pb-tt-rot{opacity:.35;pointer-events:none;}'
          + '#pbTextToolbar.pb-tt-armed .pb-tt-rot{display:none;}'
          + '#pbTextToolbar.pb-tt-shapeclip .pb-tt-frame-hint{display:inline;}'
          + '#pbTextToolbar.pb-tt-armed .pb-tt-img,#pbTextToolbar.pb-tt-armed .pb-tt-shape{display:none;}'
          + '#pbTextToolbar.pb-tt-imgsel .pb-tt-txt,#pbTextToolbar.pb-tt-imgsel .pb-tt-shape{display:none;}'
          + '#pbTextToolbar.pb-tt-shapesel .pb-tt-txt,#pbTextToolbar.pb-tt-shapesel .pb-tt-img{display:none;}'
          // what the toolbar is styling right now (a section text, or an element)
          // layer / duplicate / delete only mean something for a selected element —
          // hidden otherwise, so the bar stays one row on a laptop-width canvas
          + '#pbTextToolbar:not(.pb-tt-elsel) .pb-tt-el:not([data-ff="clear:1"]){display:none;}'
          + '#pbTextToolbar [data-ff-font]{width:136px;}'
          + '#pbTextToolbar .pb-tt-target{color:#9ca3af;font-size:11.5px;font-weight:600;max-width:150px;'
          + 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis;padding:0 2px;}'
          + '#pbTextToolbar.pb-tt-armed .pb-tt-target,#pbTextToolbar.pb-tt-elsel .pb-tt-target{color:#f3f4f6;}'
          + '#pbTextToolbar .pb-tt-size{width:54px;text-align:center;cursor:text;}'
          // a section text: text tools + Reset; no element tools (layers, duplicate, delete)
          + '#pbTextToolbar.pb-tt-fieldsel [data-ff="clear:1"]{opacity:1;pointer-events:auto;}';
        document.head.appendChild(st);
        bar.addEventListener('mousedown', function(e) {
            if (e.target.closest('select, input, .pb-tt-custom')) { e.stopPropagation(); return; } // let dropdown / color picker open
            e.preventDefault(); e.stopPropagation();
        });
        bar.addEventListener('change', function(e) {
            e.stopPropagation();
            var t = e.target;
            // Sprint 21 — dimension inputs: directly set size/position
            if (t.dataset && t.dataset.dim && _selEl) {
                var val = parseInt(t.value, 10);
                if (isNaN(val)) return;
                var block = _selEl.closest('.pb-ff-host');
                var bw = block ? block.offsetWidth  : 9999;
                var bh = block ? block.offsetHeight : 9999;
                var eid = parseInt(_selEl.dataset.pbElementId, 10);
                if (t.dataset.dim === 'w') {
                    var nw = Math.max(20, Math.min(val, bw));
                    _selEl.style.width = nw + 'px';
                    if (eid) { toParent({ type: 'pb_ff_resize', element_id: eid, width: nw, height: _selEl.offsetHeight }); pushFfSnapshot(); }
                } else if (t.dataset.dim === 'h') {
                    var nh = Math.max(12, Math.min(val, bh));
                    _selEl.style.height = nh + 'px';
                    if (eid) { toParent({ type: 'pb_ff_resize', element_id: eid, width: _selEl.offsetWidth, height: nh }); pushFfSnapshot(); }
                } else if (t.dataset.dim === 'x') {
                    var nx = Math.max(0, Math.min(val, bw - _selEl.offsetWidth));
                    _selEl.style.left = nx + 'px';
                    if (eid) { toParent({ type: 'pb_ff_move', element_id: eid, pos_x: nx, pos_y: parseInt(_selEl.style.top, 10) || 0 }); pushFfSnapshot(); }
                } else if (t.dataset.dim === 'y') {
                    var ny = Math.max(0, Math.min(val, bh - _selEl.offsetHeight));
                    _selEl.style.top = ny + 'px';
                    if (eid) { toParent({ type: 'pb_ff_move', element_id: eid, pos_x: parseInt(_selEl.style.left, 10) || 0, pos_y: ny }); pushFfSnapshot(); }
                }
                return;
            }
            // Sprint 18 — degree input applies to images too, which have no .pb-ff-text,
            // so this branch runs before the text-element guard below.
            if (t.matches && t.matches('[data-ff-rotate-input]')) {
                if (_selEl && (_selEl.querySelector('.pb-ff-img') || pbIsShape(_selEl))) {
                    var deg = pbNormalizeRotation(t.value);
                    setTextStyleProp(_selEl, 'rotation', deg === 0 ? '' : deg);
                    syncTextToolbar(_selEl);
                }
                return;
            }
            // a section's text (headline, button label, …) is being styled
            if (!_selEl && _fieldEl) {
                if (t.closest && t.closest('[data-ff-font]'))   handleFieldStyleAction(_fieldEl, 'font', t.value);
                else if (t.matches && t.matches('[data-ff-color]')) handleFieldStyleAction(_fieldEl, 'color', t.value);
                else if (t.matches && t.matches('[data-ff-size]'))  handleFieldStyleAction(_fieldEl, 'size', t.value);
                return;
            }
            if (!_selEl || !_selEl.querySelector('.pb-ff-text')) return;
            if (t.matches && t.matches('[data-ff-size]')) {
                var fs = parseFloat(t.value);
                if (fs >= 6 && fs <= 200 && !pbIsShape(_selEl)) setTextStyleProp(_selEl, 'font_size', fs);
                syncTextToolbar(_selEl);
            } else if (t.closest && t.closest('[data-ff-font]')) {
                setTextStyleProp(_selEl, 'font_family', t.value); syncTextToolbar(_selEl);
            } else if (t.matches && t.matches('[data-ff-color]')) {
                setTextStyleProp(_selEl, 'color', t.value); syncTextToolbar(_selEl);
            } else if (t.matches && t.matches('[data-ff-fill]')) {
                if (pbIsShape(_selEl)) { setTextStyleProp(_selEl, 'fill', t.value); syncTextToolbar(_selEl); }
            }
        });
        bar.addEventListener('click', function(e) {
            e.stopPropagation();
            var b = e.target.closest ? e.target.closest('[data-tt],[data-ff]') : null;
            if (!b) return;
            var tt = b.getAttribute('data-tt');
            if (tt === 'undo') { unifiedUndo(); return; }
            if (tt === 'redo') { unifiedRedo(); return; }
            if (tt === 'front')  { if (_selEl) ffRestack(_selEl, true);  return; }
            if (tt === 'back')   { if (_selEl) ffRestack(_selEl, false); return; }
            if (tt === 'duplicate') {
                if (_selEls.length) { _selEls.slice().forEach(function(el) { duplicateFfEl(el); }); }
                return;
            }
            if (tt === 'delete') {
                if (_selEls.length) {
                    var toD = _selEls.slice(); deselectFfEl();
                    toD.forEach(function(el) {
                        var deid = parseInt(el.dataset.pbElementId, 10);
                        if (el.parentNode) el.parentNode.removeChild(el);
                        if (deid) toParent({ type: 'pb_ff_delete', element_id: deid });
                    });
                    pushFfSnapshot();
                }
                return;
            }
            if (tt === 'replace') {
                if (_selEl && _selEl.querySelector('.pb-ff-img')) {
                    var rid = parseInt(_selEl.dataset.pbElementId, 10);
                    if (rid) toParent({ type: 'pb_ff_replace_image', element_id: rid });
                }
                return;
            }
            var parts = (b.getAttribute('data-ff') || '').split(':');
            var act = parts[0];
            // a section's text: B/I/U, size, alignment, color and Reset style it
            if (!_selEl && _fieldEl) {
                handleFieldStyleAction(_fieldEl, act, parts.slice(1).join(':'));
                return;
            }
            // Reset works for any selected element (text or image)
            if (act === 'clear') {
                if (_selEl) {
                    applyTextStyle(_selEl, {});
                    var ceid = parseInt(_selEl.dataset.pbElementId, 10);
                    if (ceid) { toParent({ type:'pb_ff_style', element_id: ceid, text_style:'{}' }); pushFfSnapshot(); }
                    syncTextToolbar(_selEl);
                }
                return;
            }
            // Shape fill (shape elements only)
            if (act === 'fill') {
                if (_selEl && pbIsShape(_selEl)) { setTextStyleProp(_selEl, 'fill', parts.slice(1).join(':')); syncTextToolbar(_selEl); }
                return;
            }
            // Object-fit / shadow — image elements only
            if (act === 'fit' || act === 'imgshadow') {
                if (_selEl && _selEl.querySelector('.pb-ff-img')) handleImageStyleAction(_selEl, act, parts[1]);
                return;
            }
            // Corners / border — shared by images and shapes
            if (act === 'radius' || act === 'imgborder') {
                if (_selEl && (_selEl.querySelector('.pb-ff-img') || pbIsShape(_selEl))) handleImageStyleAction(_selEl, act, parts[1]);
                return;
            }
            // Sprint 15/18 — rotation, shared by images and shapes. Plain 0–359
            // range (no more wrapping into -180..180) so the number always
            // matches what you'd type into the degree field.
            if (act === 'rotate') {
                if (_selEl && (_selEl.querySelector('.pb-ff-img') || pbIsShape(_selEl))) {
                    var curRot = pbNormalizeRotation(getTextStyle(_selEl).rotation);
                    var step = parseFloat(parts[1]);
                    var nextRot = (step === 0) ? 0 : pbNormalizeRotation(curRot + step);
                    setTextStyleProp(_selEl, 'rotation', nextRot === 0 ? '' : nextRot);
                    syncTextToolbar(_selEl);
                }
                return;
            }
            // Sprint 15 — recenter the crop focal point (companion to Alt+drag panning)
            if (act === 'focal') {
                if (_selEl && _selEl.querySelector('.pb-ff-img')) {
                    setTextStyleProps(_selEl, { focal_x: '', focal_y: '' });
                    syncTextToolbar(_selEl);
                }
                return;
            }
            // Text tools need a TEXT element that is NOT a shape
            if (!_selEl || !_selEl.querySelector('.pb-ff-text') || pbIsShape(_selEl)) return;
            handleStyleAction(_selEl, act, parts[1]);
        });
        _ttbar = bar;
        return bar;
    }

    function syncTextToolbar(el) {
        if (!ensureTextToolbar()) return;
        var tsAll   = el ? getTextStyle(el) : {};
        var isShape = !!(el && el.querySelector('.pb-ff-text') && tsAll.shape && !isMobile());
        var armed   = !!(el && el.querySelector('.pb-ff-text') && !tsAll.shape && !isMobile());
        var isImg   = !!(el && el.querySelector('.pb-ff-img') && !isMobile());
        // Phase 2.5b — clip-path shapes (triangle/pentagon/hexagon/star/arrow) define
        // their own outline; radius and border controls don't apply to them.
        var isClipShape = isShape && !!PB_SHAPE_CLIP_PATHS[tsAll.shape_kind];
        _ttbar.classList.toggle('pb-tt-armed', armed);
        _ttbar.classList.toggle('pb-tt-imgsel', isImg);
        _ttbar.classList.toggle('pb-tt-shapesel', isShape);
        _ttbar.classList.toggle('pb-tt-shapeclip', isClipShape);
        _ttbar.classList.toggle('pb-tt-elsel', !!el); // any element → element tools usable
        _ttbar.classList.remove('pb-tt-fieldsel');
        var ts = (armed || isImg || isShape) ? tsAll : {};
        function mark(sel, on) { var b = _ttbar.querySelector(sel); if (b) b.classList.toggle('active', !!on); }
        pbSetToolbarTarget(!el ? '' : (_selEls.length > 1 ? _selEls.length + ' elements'
                          : isImg ? 'Image' : isShape ? 'Shape' : 'Text box'));
        var sizeInp = _ttbar.querySelector('[data-ff-size]');
        if (sizeInp && document.activeElement !== sizeInp) {
            var tEl = armed ? el.querySelector('.pb-ff-text') : null;
            sizeInp.value = !armed ? '' : (parseFloat(ts.font_size) || Math.round(parseFloat(getComputedStyle(tEl).fontSize)) || '');
        }
        mark('[data-ff="bold"]',          ts.font_weight === '700' || ts.font_weight === 'bold');
        mark('[data-ff="italic"]',        ts.font_style === 'italic');
        mark('[data-ff="underline"]',     ts.text_decoration === 'underline');
        mark('[data-ff="align:left"]',    ts.text_align === 'left');
        mark('[data-ff="align:center"]',  ts.text_align === 'center');
        mark('[data-ff="align:right"]',   ts.text_align === 'right');
        var fontSel = _ttbar.querySelector('[data-ff-font]');
        if (fontSel) fontSel.value = ts.font_family || '';
        var colorInput = _ttbar.querySelector('[data-ff-color]');
        if (colorInput && /^#[0-9a-f]{6}$/i.test(ts.color || '')) colorInput.value = ts.color;
        // Phase 2 — image-frame active states
        var rad = (ts.radius === undefined || ts.radius === null) ? '' : String(ts.radius);
        mark('[data-ff="fit:cover"]',     ts.object_fit === 'cover');
        mark('[data-ff="fit:contain"]',   ts.object_fit === 'contain');
        mark('[data-ff="radius:0"]',      (isImg || (isShape && !isClipShape)) && (rad === '' || rad === '0'));
        mark('[data-ff="radius:16"]',     !isClipShape && rad === '16');
        mark('[data-ff="radius:9999"]',   !isClipShape && rad === '9999');
        var ibw = parseInt(ts.border_w, 10) || 0;
        var ibc = (ts.border_c || '').toLowerCase();
        mark('[data-ff="imgborder:none"]',  (isImg || isShape) && ibw === 0);
        mark('[data-ff="imgborder:white"]', ibw > 0 && (ibc === '#ffffff' || ibc === ''));
        mark('[data-ff="imgborder:dark"]',  ibw > 0 && ibc === '#111827');
        mark('[data-ff="imgshadow:none"]',  isImg && !ts.shadow);
        mark('[data-ff="imgshadow:soft"]',  ts.shadow === 'soft');
        mark('[data-ff="imgshadow:strong"]', ts.shadow === 'strong');
        // Sprint 18 — rotation: keep the degree input showing 0-359, in sync
        var rot = pbNormalizeRotation(ts.rotation);
        mark('[data-ff="rotate:0"]', rot === 0);
        var rotInput = _ttbar.querySelector('[data-ff-rotate-input]');
        if (rotInput && document.activeElement !== rotInput) rotInput.value = (isImg || isShape) ? rot : '';
        // Phase 2.5 — shape fill active states
        var fillc = (ts.fill || '').toLowerCase();
        ['#dc3545','#111827','#ffffff','#f59e0b','#16a34a','#2563eb'].forEach(function(c) {
            mark('[data-ff="fill:' + c + '"]', isShape && fillc === c);
        });
        var fillInput = _ttbar.querySelector('[data-ff-fill]');
        if (fillInput && /^#[0-9a-f]{6}$/i.test(ts.fill || '')) fillInput.value = ts.fill;
        // Sprint 21 — dimension inputs: W/H/X/Y, always live for any selected element
        if (el && document.activeElement) {
            var dimInputs = _ttbar.querySelectorAll('[data-dim]');
            dimInputs.forEach(function(inp) {
                if (document.activeElement === inp) return; // don't clobber while user is typing
                var dim = inp.dataset.dim;
                if (dim === 'w') inp.value = Math.round(el.offsetWidth)  || '';
                if (dim === 'h') inp.value = Math.round(el.offsetHeight) || '';
                if (dim === 'x') inp.value = Math.round(parseInt(el.style.left, 10) || 0);
                if (dim === 'y') inp.value = Math.round(parseInt(el.style.top,  10) || 0);
            });
        }
    }

    // names kept for select/deselect call sites
    function showStyleBar(el) { syncTextToolbar(el); }
    // with no element selected, the toolbar keeps styling the section text you picked
    function hideStyleBar()   { if (_fieldEl && _fieldEl.isConnected) syncFieldToolbar(_fieldEl); else syncTextToolbar(null); }

    function pbSetToolbarTarget(text) {
        var lbl = _ttbar && _ttbar.querySelector('[data-tt-target]');
        if (lbl) lbl.textContent = text || 'Click any text to style it';
    }

    function handleStyleAction(el, kind, val) {
        var ts = getTextStyle(el);
        if (kind === 'preset')      setTextStyleProp(el, 'font_family', val);
        else if (kind === 'align')  setTextStyleProp(el, 'text_align', val);
        else if (kind === 'color')  setTextStyleProp(el, 'color', val);
        else if (kind === 'bold')   setTextStyleProp(el, 'font_weight', (ts.font_weight === '700' || ts.font_weight === 'bold') ? '' : '700');
        else if (kind === 'italic') setTextStyleProp(el, 'font_style', ts.font_style === 'italic' ? '' : 'italic');
        else if (kind === 'underline') setTextStyleProp(el, 'text_decoration', ts.text_decoration === 'underline' ? '' : 'underline');
        else if (kind === 'size') {
            var cur = parseFloat(ts.font_size);
            if (!cur) {
                var t = el.querySelector('.pb-ff-text');
                cur = t ? parseFloat(window.getComputedStyle(t).fontSize) || 16 : 16;
            }
            setTextStyleProp(el, 'font_size', val === 'inc' ? cur + 2 : Math.max(8, cur - 2));
        } else if (kind === 'clear') {
            applyTextStyle(el, {});
            var eid = parseInt(el.dataset.pbElementId, 10);
            if (eid) { toParent({ type: 'pb_ff_style', element_id: eid, text_style: '{}' }); pushFfSnapshot(); }
        }
        syncTextToolbar(el);
    }

    // ════════════════════════════════════════════════════════════
    //  SECTION TEXT STYLING — the same toolbar on every section
    // ════════════════════════════════════════════════════════════
    // Clicking a text of a pre-made section (hero headline, card title, button
    // label, price…) makes it the toolbar's target: font, size, color, B/I/U,
    // alignment and Reset restyle that whole text, saved with its section
    // (applyFieldStyle / collectBlockData). Partial formatting of rich texts
    // (bold a few words) stays on the floating bar that appears over a selection.
    var _fieldEl = null;

    var PB_FIELD_NAMES = {
        headline: 'Headline', subtext: 'Text', badge_text: 'Badge', body: 'Text', eyebrow: 'Small title',
        heading: 'Heading', subtitle: 'Subtitle', lead: 'Intro', cta_primary_label: 'Main button',
        cta_secondary_label: 'Second button', cta_label: 'Button', cta_sub: 'Button intro',
        directions_label: 'Directions button', card_pill: 'Card tag', card_name: 'Card title',
        card_sub: 'Card subtitle', card_title: 'Card title', image_badge: 'Photo badge', motivation: 'Quote',
        text: 'Text', cite: 'Name', value: 'Number', suffix: 'Number suffix', label: 'Label',
        title: 'Title', name: 'Name', price: 'Price', period: 'Period', tag: 'Tag', date: 'Date',
        result: 'Result', duration: 'Duration', quote: 'Quote', address: 'Address', phone: 'Phone',
        hours: 'Hours', address_label: 'Address label', phone_label: 'Phone label', hours_label: 'Hours label'
    };

    function pbIsStylableField(el) {
        if (!el || !el.matches || !el.matches('[data-pb-section][data-pb-field]')) return false;
        if (el.tagName === 'IMG' || el.tagName === 'IFRAME' || el.closest('.pb-ff-el')) return false;
        if (el.classList.contains('pb-spacer-body') || el.classList.contains('pb-map-click-overlay')) return false;
        return el.isContentEditable || el.hasAttribute('data-pb-locked');
    }

    function pbFieldLabel(el) {
        var sec  = el.closest('[data-pb-section-id]');
        var f    = el.dataset.pbField || '';
        var name = PB_FIELD_NAMES[f] || (f.charAt(0).toUpperCase() + f.slice(1)).replace(/_/g, ' ');
        return pbSectionLabel(sec ? sec.dataset.pbSectionType : el.dataset.pbType) + ' · ' + name;
    }

    function pbRgbToHex(c) {
        var m = /rgba?\((\d+),\s*(\d+),\s*(\d+)/.exec(c || '');
        if (!m) return /^#[0-9a-f]{6}$/i.test(c || '') ? c : '#111827';
        return '#' + [m[1], m[2], m[3]].map(function(n) { return ('0' + parseInt(n, 10).toString(16)).slice(-2); }).join('');
    }

    // Is the text bold / italic / underlined right now (its own look plus any style)?
    function pbFieldFlag(el, key) {
        var c = getComputedStyle(el);
        if (key === 'font_weight') return (parseInt(c.fontWeight, 10) || 400) >= 600;
        if (key === 'font_style')  return c.fontStyle === 'italic';
        return (c.textDecorationLine || c.textDecoration || '').indexOf('underline') !== -1;
    }

    function selectField(el) {
        _fieldEl = el;
        if (_selEls.length) setSelection([]); // an element and a text are never both the target
        syncFieldToolbar(el);
    }

    function clearField() {
        if (!_fieldEl) return;
        _fieldEl = null;
        if (!_selEl) syncTextToolbar(null);
    }

    function syncFieldToolbar(el) {
        if (!ensureTextToolbar() || !el) return;
        var cs = getComputedStyle(el), ts = pbFieldStyleOf(el) || {};
        _ttbar.classList.add('pb-tt-armed', 'pb-tt-fieldsel');
        ['pb-tt-imgsel', 'pb-tt-shapesel', 'pb-tt-shapeclip', 'pb-tt-elsel'].forEach(function(c) { _ttbar.classList.remove(c); });
        function mark(sel, on) { var b = _ttbar.querySelector(sel); if (b) b.classList.toggle('active', !!on); }
        mark('[data-ff="bold"]',      pbFieldFlag(el, 'font_weight'));
        mark('[data-ff="italic"]',    pbFieldFlag(el, 'font_style'));
        mark('[data-ff="underline"]', pbFieldFlag(el, 'text_decoration'));
        var align = ts.text_align || (cs.textAlign === 'start' ? 'left' : cs.textAlign);
        mark('[data-ff="align:left"]',   align === 'left');
        mark('[data-ff="align:center"]', align === 'center');
        mark('[data-ff="align:right"]',  align === 'right');
        var fontSel = _ttbar.querySelector('[data-ff-font]');
        if (fontSel) fontSel.value = ts.font_family || '';
        var colorInput = _ttbar.querySelector('[data-ff-color]');
        if (colorInput) colorInput.value = ts.color || pbRgbToHex(cs.color);
        var sizeInp = _ttbar.querySelector('[data-ff-size]');
        if (sizeInp && document.activeElement !== sizeInp) sizeInp.value = parseFloat(ts.font_size) || Math.round(parseFloat(cs.fontSize)) || '';
        pbSetToolbarTarget(pbFieldLabel(el) + (el.hasAttribute('data-pb-locked') ? ' (style only)' : ''));
    }

    function handleFieldStyleAction(el, act, val) {
        if (!el || !el.isConnected) return;
        var ts = pbFieldStyleOf(el) || {};
        // B / I / U: drop our own value when the text's own look already gives
        // the wanted state (so toggling off a bold heading's bold, then on again,
        // leaves no style behind); otherwise set it explicitly.
        function toggle(key, onVal, offVal) {
            var want  = !pbFieldFlag(el, key);
            var trial = Object.assign({}, ts); delete trial[key];
            applyFieldStyle(el, trial);
            ts = trial;
            if (pbFieldFlag(el, key) !== want) ts[key] = want ? onVal : offVal;
        }
        if (act === 'bold')           toggle('font_weight', '700', '400');
        else if (act === 'italic')    toggle('font_style', 'italic', 'normal');
        else if (act === 'underline') toggle('text_decoration', 'underline', 'none');
        else if (act === 'align')     { if (ts.text_align === val) delete ts.text_align; else ts.text_align = val; }
        else if (act === 'color')     { if (/^#[0-9a-f]{6}$/i.test(val || '')) ts.color = val.toLowerCase(); }
        else if (act === 'font')      { if (val && PB_FONTS[val]) ts.font_family = val; else delete ts.font_family; }
        else if (act === 'size') {
            var cur = parseFloat(ts.font_size) || Math.round(parseFloat(getComputedStyle(el).fontSize)) || 16;
            var nx  = val === 'inc' ? cur + 2 : val === 'dec' ? cur - 2 : parseFloat(val);
            if (!nx) return;
            ts.font_size = Math.max(6, Math.min(200, Math.round(nx)));
        }
        else if (act === 'clear')     ts = {};
        else return;                  // image / shape tools don't apply to text
        applyFieldStyle(el, ts);
        sendNow(el.dataset.pbSection, el.dataset.pbType); // each click is one undo step
        syncFieldToolbar(el);
    }

    // after an undo/redo the target text's look may have changed
    window._pbSyncFieldToolbar = function() { if (_fieldEl && !_selEl) syncFieldToolbar(_fieldEl); };

    // Pick the text you click or tab into; prices synced from Payment Plans
    // aren't editable here but can still be styled, so a click picks them too.
    document.addEventListener('focusin', function(e) {
        var f = e.target && e.target.closest ? e.target.closest('[data-pb-section][data-pb-field]') : null;
        if (pbIsStylableField(f)) selectField(f);
    });
    document.addEventListener('mousedown', function(e) {
        var t = e.target;
        if (!t || !t.closest || t.closest('#pbTextToolbar, #pbSecMenu, #pbFfCtxMenu')) return;
        var locked = t.closest('[data-pb-locked][data-pb-field]');
        if (pbIsStylableField(locked)) { selectField(locked); return; }
        if (pbIsStylableField(t.closest('[data-pb-section][data-pb-field]'))) return; // focusin picks it
        clearField();
    }, true);
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && _fieldEl && document.activeElement !== _fieldEl) clearField();
    });

    // Phase 2 — apply an image-frame action to a selected image element
    function handleImageStyleAction(el, act, val) {
        var ts = getTextStyle(el);
        if (act === 'radius' && PB_SHAPE_CLIP_PATHS[ts.shape_kind]) return; // clip-path shapes: radius doesn't apply (use outline/border for a stroke)
        if (act === 'fit') {
            setTextStyleProp(el, 'object_fit', ts.object_fit === val ? '' : val);
        } else if (act === 'radius') {
            setTextStyleProp(el, 'radius', (String(ts.radius) === String(val) && val !== '0') ? '' : val);
        } else if (act === 'imgborder') {
            if (val === 'none') setTextStyleProps(el, { border_w: '', border_c: '' });
            else setTextStyleProps(el, { border_w: 3, border_c: (val === 'white' ? '#ffffff' : '#111827') });
        } else if (act === 'imgshadow') {
            setTextStyleProp(el, 'shadow', val === 'none' ? '' : val);
        }
        syncTextToolbar(el);
    }

    // Sprint 25 — Align a multi-selected group. Reads positions from
    // style.left/top (block-relative, absolute-positioned), so this only
    // makes sense for a selection within one freeform block — exactly what
    // marquee/Shift-click normally produce. Posts pb_ff_move only for
    // elements that actually moved, then snapshots once.
    function alignSelection(mode) {
        var els = _selEls.slice();
        if (els.length < 2) return;
        var i, e, l, t, w, h;
        var minL = Infinity, maxR = -Infinity, minT = Infinity, maxB = -Infinity;
        for (i = 0; i < els.length; i++) {
            e = els[i];
            l = parseInt(e.style.left, 10) || 0;
            t = parseInt(e.style.top, 10) || 0;
            w = e.offsetWidth; h = e.offsetHeight;
            if (l < minL) minL = l;
            if (l + w > maxR) maxR = l + w;
            if (t < minT) minT = t;
            if (t + h > maxB) maxB = t + h;
        }
        var changed = [];
        for (i = 0; i < els.length; i++) {
            e = els[i];
            if (getTextStyle(e).locked) continue; // Sprint 29 — still counts toward the bounding box above, just doesn't move
            l = parseInt(e.style.left, 10) || 0;
            t = parseInt(e.style.top, 10) || 0;
            w = e.offsetWidth; h = e.offsetHeight;
            var nl = l, nt = t;
            if (mode === 'left')          nl = minL;
            else if (mode === 'hcenter')  nl = Math.round(minL + (maxR - minL) / 2 - w / 2);
            else if (mode === 'right')    nl = maxR - w;
            else if (mode === 'top')      nt = minT;
            else if (mode === 'vcenter')  nt = Math.round(minT + (maxB - minT) / 2 - h / 2);
            else if (mode === 'bottom')   nt = maxB - h;
            if (nl !== l) e.style.left = nl + 'px';
            if (nt !== t) e.style.top  = nt + 'px';
            if (nl !== l || nt !== t) changed.push(e);
        }
        if (!changed.length) return;
        changed.forEach(function(ce) {
            var eid = parseInt(ce.dataset.pbElementId, 10);
            if (eid) toParent({ type: 'pb_ff_move', element_id: eid,
                pos_x: parseInt(ce.style.left, 10) || 0,
                pos_y: parseInt(ce.style.top, 10) || 0 });
        });
        pushFfSnapshot();
        if (_selEl) syncTextToolbar(_selEl); // refresh X/Y inputs for the active handle
    }

    // Sprint 25 — Equal-gap distribution along one axis. The first and last
    // elements (by position) act as fixed endpoints; everything between them
    // is spaced with equal edge-to-edge gaps. Needs 3+ elements — with 2
    // there's only a single gap and nothing to equalize.
    function distributeSelection(axis) {
        var els = _selEls.slice();
        if (els.length < 3) return;
        var isH = (axis === 'h');
        els.sort(function(a, b) {
            var pa = isH ? (parseInt(a.style.left, 10) || 0) : (parseInt(a.style.top, 10) || 0);
            var pb = isH ? (parseInt(b.style.left, 10) || 0) : (parseInt(b.style.top, 10) || 0);
            return pa - pb;
        });
        var first = els[0], last = els[els.length - 1], i;
        var sizeSum = 0;
        for (i = 1; i < els.length - 1; i++) sizeSum += isH ? els[i].offsetWidth : els[i].offsetHeight;
        var span = isH
            ? (parseInt(last.style.left, 10) || 0) - ((parseInt(first.style.left, 10) || 0) + first.offsetWidth)
            : (parseInt(last.style.top,  10) || 0) - ((parseInt(first.style.top,  10) || 0) + first.offsetHeight);
        var gap = (span - sizeSum) / (els.length - 1);
        var cursor = isH
            ? ((parseInt(first.style.left, 10) || 0) + first.offsetWidth  + gap)
            : ((parseInt(first.style.top,  10) || 0) + first.offsetHeight + gap);
        var changed = [];
        for (i = 1; i < els.length - 1; i++) {
            var e = els[i];
            var eLocked = getTextStyle(e).locked; // Sprint 29 — skip moving, but the
                                                    // cursor below still advances by its
                                                    // current size so later elements'
                                                    // spacing stays consistent
            if (isH) {
                var nl = Math.round(cursor);
                if (!eLocked && (parseInt(e.style.left, 10) || 0) !== nl) { e.style.left = nl + 'px'; changed.push(e); }
                cursor += e.offsetWidth + gap;
            } else {
                var nt = Math.round(cursor);
                if (!eLocked && (parseInt(e.style.top, 10) || 0) !== nt) { e.style.top = nt + 'px'; changed.push(e); }
                cursor += e.offsetHeight + gap;
            }
        }
        if (!changed.length) return;
        changed.forEach(function(ce) {
            var eid = parseInt(ce.dataset.pbElementId, 10);
            if (eid) toParent({ type: 'pb_ff_move', element_id: eid,
                pos_x: parseInt(ce.style.left, 10) || 0,
                pos_y: parseInt(ce.style.top, 10) || 0 });
        });
        pushFfSnapshot();
        if (_selEl) syncTextToolbar(_selEl);
    }

    // ════════════════════════════════════════════════════════════
    //  SPRINT 29 — CONTEXT MENU ADDITIONS
    // ════════════════════════════════════════════════════════════

    // Lock — the resize/rotate handle mousedown guards and the main drag-start
    // handler above are what actually enforce this; this just flips the flag
    // and re-renders (applyTextStyle toggles the .pb-ff-locked class + badge).
    function toggleElLock(el) {
        var ts = getTextStyle(el);
        setTextStyleProp(el, 'locked', ts.locked ? '' : true);
    }

    function toggleFlip(el, axis) {
        var ts = getTextStyle(el);
        var key = axis === 'h' ? 'flip_h' : 'flip_v';
        setTextStyleProp(el, key, ts[key] ? '' : true);
    }

    // Opacity — applied live on the slider's 'input' event for real-time
    // preview (see the ctx-menu 'input' listener), but only persisted +
    // snapshotted on 'change' (mouseup/release), same debounce pattern the
    // rotation number input already uses for 'change'. This function is the
    // committing half.
    function commitOpacity(el, val) {
        var pct = Math.max(0, Math.min(100, parseInt(val, 10) || 100));
        setTextStyleProp(el, 'opacity', pct === 100 ? '' : pct);
    }

    // Copy/Paste style — a curated whitelist, not the whole text_style
    // object. Deliberately excludes: rotation/flip (transform, not style —
    // pasting a rotation onto an unrelated element is surprising), locked
    // (per-element, shouldn't propagate), and shape/frame/focal fields
    // (structural/type-specific — blindly copying shape_kind from a shape
    // onto a text element would silently turn the text into a shape).
    var _copiedStyle = null;
    var PB_STYLE_PASTE_KEYS = [
        'fill', 'border_w', 'border_c', 'shadow', 'radius',
        'color', 'font_family', 'font_size', 'font_weight', 'font_style',
        'text_decoration', 'text_align', 'letter_spacing', 'line_height',
        'object_fit', 'opacity'
    ];
    function copyElStyle(el) {
        var ts = getTextStyle(el);
        var copy = {};
        PB_STYLE_PASTE_KEYS.forEach(function(k) {
            if (ts[k] !== undefined && ts[k] !== null && ts[k] !== '') copy[k] = ts[k];
        });
        _copiedStyle = copy;
        toParent({ type: 'pb_ff_hint', text: 'Style copied' });
    }
    function pasteElStyle(el) {
        if (!_copiedStyle) return;
        // Clear every whitelisted key first so pasting a style that e.g. has
        // no border correctly removes an existing border on the target,
        // rather than only ever adding/overwriting present keys.
        var toApply = {};
        PB_STYLE_PASTE_KEYS.forEach(function(k) { toApply[k] = _copiedStyle[k] !== undefined ? _copiedStyle[k] : ''; });
        setTextStyleProps(el, toApply);
    }

    // Reset transform — rotation + flip back to none, size back to a fixed
    // sensible default per element type. There's no stored "original size"
    // per element to revert to (add-time dimensions aren't persisted
    // separately from the live width/height), so this uses fixed defaults
    // rather than pretending to restore a value that was never kept.
    var RESET_DEFAULT_SIZE = {
        text:  { w: 200, h: 60  },
        image: { w: 240, h: 240 },
        shape: { w: 140, h: 140 }
    };
    function resetElTransform(el) {
        if (getTextStyle(el).locked) return; // locked = no size/position changes
        var kind = pbIsShape(el) ? 'shape' : (el.querySelector('.pb-ff-img') ? 'image' : 'text');
        var def = RESET_DEFAULT_SIZE[kind];
        setTextStyleProps(el, { rotation: '', flip_h: '', flip_v: '' });
        el.style.width  = def.w + 'px';
        el.style.height = def.h + 'px';
        var eid = parseInt(el.dataset.pbElementId, 10);
        if (eid) toParent({ type: 'pb_ff_move', element_id: eid,
            pos_x: parseInt(el.style.left, 10) || 0, pos_y: parseInt(el.style.top, 10) || 0 });
        // setTextStyleProps already pushed one snapshot for rotation/flip;
        // the size change needs its own since it goes through a different
        // channel (pb_ff_move, not pb_ff_style).
        pushFfSnapshot();
        syncTextToolbar(el);
    }

    // Center on canvas — single-element convenience version of Sprint 25's
    // multi-select align, centering relative to the parent freeform block's
    // own dimensions instead of a selection's bounding box.
    function centerElement(el, axis) {
        if (getTextStyle(el).locked) return;
        var block = el.closest('.pb-ff-host');
        if (!block) return;
        var bw = block.clientWidth, bh = block.clientHeight;
        var w = el.offsetWidth, h = el.offsetHeight;
        if (axis === 'h' || axis === 'both') el.style.left = Math.round((bw - w) / 2) + 'px';
        if (axis === 'v' || axis === 'both') el.style.top  = Math.round((bh - h) / 2) + 'px';
        var eid = parseInt(el.dataset.pbElementId, 10);
        if (eid) toParent({ type: 'pb_ff_move', element_id: eid,
            pos_x: parseInt(el.style.left, 10) || 0, pos_y: parseInt(el.style.top, 10) || 0 });
        pushFfSnapshot();
        syncTextToolbar(el);
    }

    // Delete the given freeform element (reload-free; undo restores it)
    function deleteFfEl(el) {
        if (!el) return;
        var eid = parseInt(el.dataset.pbElementId, 10);
        if (!eid) return;
        if (el.parentNode) el.parentNode.removeChild(el);
        deselectFfEl();
        toParent({ type: 'pb_ff_delete', element_id: eid });
        pushFfSnapshot();
    }

    // Sprint 16 — Duplicate the given freeform element (Ctrl+D / context menu).
    // Reuses the exact same pb_ff_add round trip as the palette "add" flow —
    // no new API endpoint needed. The clone lands 20px down-right of the
    // original so it's never hidden directly underneath it, and gets selected
    // once the parent confirms the new element_id and pbInjectFfElement runs.
    function duplicateFfEl(el) {
        if (!el) return;
        var block = el.closest('.pb-ff-host');
        var sid = block ? parseInt(block.getAttribute('data-pb-ff-sid'), 10) : 0;
        if (!sid) return;
        var isImg = !!el.querySelector('.pb-ff-img');
        var ts = getTextStyle(el);
        var payload = {
            type: 'pb_ff_add',
            section_id: sid,
            element_type: isImg ? 'image' : 'text',
            pos_x: (parseInt(el.style.left, 10) || 0) + 20,
            pos_y: (parseInt(el.style.top, 10)  || 0) + 20,
            width: el.offsetWidth,
            height: el.offsetHeight,
            text_style: JSON.stringify(ts)
        };
        if (isImg) {
            var img = el.querySelector('.pb-ff-img');
            payload.image_src = img.getAttribute('src') || '';
            payload.image_alt = img.getAttribute('alt') || '';
        } else {
            var t = el.querySelector('.pb-ff-text');
            payload.content = ts.shape ? '' : (t ? t.textContent : '');
        }
        _selectAfterAdd = true;
        toParent(payload);
        // No pushFfSnapshot() here — the pb_ff_added handler already snapshots
        // once the clone is actually injected, same as a normal palette add.
    }

    // Ctrl+B / Ctrl+I — element-level bold/italic on the selected text element
    document.addEventListener('keydown', function(e) {
        var ctrl = e.ctrlKey || e.metaKey;
        if (!ctrl) return;
        var k = (e.key || '').toLowerCase();
        if (k === 'd') {
            if (!_selEls.length) return;
            e.preventDefault();
            _selEls.slice().forEach(function(el) { duplicateFfEl(el); });
            return;
        }
        // Sprint 18 — Ctrl+A selects every element in the active freeform block
        if (k === 'a') {
            // typing in a text or a toolbar box: Ctrl+A selects its text as usual
            var aae = document.activeElement;
            if (aae && (aae.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(aae.tagName))) return;
            var ablock = _selEl ? _selEl.closest('.pb-ff-host')
                                 : (window._pbActiveFreeform || null);
            if (!ablock) return;
            e.preventDefault();
            var aels = Array.prototype.slice.call(ablock.querySelectorAll('.pb-ff-el'));
            if (aels.length) setSelection(aels);
            return;
        }
        if (k !== 'b' && k !== 'i' && k !== 'u') return;
        // a one-line section text: whole-text B/I/U (what the browser would add
        // inside it isn't saved). Rich texts keep the browser's own, for a selection.
        if (!_selEl && _fieldEl && document.activeElement === _fieldEl && !_fieldEl.dataset.pbRichtext) {
            e.preventDefault();
            handleFieldStyleAction(_fieldEl, k === 'b' ? 'bold' : k === 'i' ? 'italic' : 'underline');
            return;
        }
        if (k === 'u') return;
        if (!_selEl || !_selEl.querySelector('.pb-ff-text')) return;
        e.preventDefault();
        handleStyleAction(_selEl, k === 'b' ? 'bold' : 'italic');
    });

    // Delete / Backspace — remove selected element(s), but NOT while editing
    // text or typing in a field (so you can still delete characters normally)
    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Delete' && e.key !== 'Backspace') return;
        if (_editingEl) return; // mid text-edit → let the keystroke delete characters
        var ae = document.activeElement;
        if (ae && (ae.isContentEditable || ae.tagName === 'INPUT' ||
                   ae.tagName === 'TEXTAREA' || ae.tagName === 'SELECT')) return;
        if (!_selEls.length) return;
        e.preventDefault();
        // Sprint 18 — delete the whole selection set, snapshot once at the end
        var toDelete = _selEls.slice();
        deselectFfEl();
        toDelete.forEach(function(el) {
            var eid = parseInt(el.dataset.pbElementId, 10);
            if (el.parentNode) el.parentNode.removeChild(el);
            if (eid) toParent({ type: 'pb_ff_delete', element_id: eid });
        });
        pushFfSnapshot();
    });

    // build the bar now (undo/redo always visible); wait for body if needed
    if (document.body) ensureTextToolbar();
    else document.addEventListener('DOMContentLoaded', ensureTextToolbar);

    // ── right-click context menu (items adapt to desktop vs mobile preview) ──
    // Sprint 19 — rich right-click context menu with live style controls.
    // Built fresh each time showCtxMenu() is called so it always reflects the
    // current element's state (fill color active, shadow active, etc.).
    function buildCtxMenu() {
        var m = document.createElement('div');
        m.id = 'pbFfCtxMenu';
        document.body.appendChild(m);
        m.addEventListener('mousedown', function(e) { e.stopPropagation(); });
        // Delegate all button clicks through a single handler
        m.addEventListener('click', function(e) {
            e.stopPropagation();
            if (!_selEl) { hideCtxMenu(); return; }
            var btn = e.target.closest ? e.target.closest('[data-act]') : null;
            var sw  = e.target.closest ? e.target.closest('[data-ctx-fill],[data-ctx-border],[data-ctx-shadow],[data-ctx-fit]') : null;
            if (sw) {
                if (sw.dataset.ctxFill !== undefined)   {
                    setTextStyleProp(_selEl, 'fill', sw.dataset.ctxFill);
                }
                if (sw.dataset.ctxBorder !== undefined) {
                    var isNone = (sw.dataset.ctxBorder === 'transparent' || sw.dataset.ctxBorder === 'none');
                    if (isNone) { setTextStyleProps(_selEl, { border_w: 0, border_c: '' }); }
                    else { setTextStyleProps(_selEl, { border_w: 3, border_c: sw.dataset.ctxBorder }); }
                }
                if (sw.dataset.ctxShadow !== undefined) {
                    setTextStyleProp(_selEl, 'shadow', sw.dataset.ctxShadow);
                }
                if (sw.dataset.ctxFit !== undefined) {
                    setTextStyleProp(_selEl, 'object_fit', sw.dataset.ctxFit);
                }
                refreshCtxSwatches();
                syncTextToolbar(_selEl);
                return; // keep menu open while clicking swatches
            }
            if (!btn) return;
            var act = btn.dataset.act;
            if (act === 'front')     ffRestack(_selEl, true);
            else if (act === 'back') ffRestack(_selEl, false);
            else if (act === 'up')   ffMobileMove(_selEl, -1);
            else if (act === 'down') ffMobileMove(_selEl, 1);
            else if (act === 'dup')  { _selEls.slice().forEach(function(el) { duplicateFfEl(el); }); }
            else if (act === 'align-left')    alignSelection('left');
            else if (act === 'align-hcenter') alignSelection('hcenter');
            else if (act === 'align-right')   alignSelection('right');
            else if (act === 'align-top')     alignSelection('top');
            else if (act === 'align-vcenter') alignSelection('vcenter');
            else if (act === 'align-bottom')  alignSelection('bottom');
            else if (act === 'dist-h')        distributeSelection('h');
            else if (act === 'dist-v')        distributeSelection('v');
            else if (act === 'lock')          _selEls.slice().forEach(function(el) { toggleElLock(el); });
            else if (act === 'flip-h')        toggleFlip(_selEl, 'h');
            else if (act === 'flip-v')        toggleFlip(_selEl, 'v');
            else if (act === 'copy-style')    copyElStyle(_selEl);
            else if (act === 'paste-style')   pasteElStyle(_selEl);
            else if (act === 'reset-transform') resetElTransform(_selEl);
            else if (act === 'center-h')      centerElement(_selEl, 'h');
            else if (act === 'center-v')      centerElement(_selEl, 'v');
            else if (act === 'del') {
                var toD3 = _selEls.slice(); deselectFfEl();
                toD3.forEach(function(el) {
                    var eid3 = parseInt(el.dataset.pbElementId, 10);
                    if (el.parentNode) el.parentNode.removeChild(el);
                    if (eid3) toParent({ type: 'pb_ff_delete', element_id: eid3 });
                });
                pushFfSnapshot();
            }
            hideCtxMenu();
        });
        // Rotation input committed on change
        m.addEventListener('change', function(e) {
            e.stopPropagation();
            if (!_selEl) return;
            var inp = e.target.closest ? e.target.closest('[data-ctx-rot]') : null;
            if (inp) {
                var deg = pbNormalizeRotation(inp.value);
                setTextStyleProp(_selEl, 'rotation', deg === 0 ? '' : deg);
                syncTextToolbar(_selEl);
                refreshCtxSwatches();
            }
            var fillInp = e.target.closest ? e.target.closest('[data-ctx-fill-custom]') : null;
            if (fillInp) {
                setTextStyleProp(_selEl, 'fill', fillInp.value);
                syncTextToolbar(_selEl);
                refreshCtxSwatches();
            }
            // Sprint 29 — opacity commits (persists + snapshots) only on
            // release, matching the rotation input's debounce pattern above.
            var opInp = e.target.closest ? e.target.closest('[data-ctx-opacity]') : null;
            if (opInp) {
                commitOpacity(_selEl, opInp.value);
                syncTextToolbar(_selEl);
            }
        });
        // Sprint 29 — opacity live preview while dragging the slider, no
        // persistence/snapshot until 'change' above fires on release.
        m.addEventListener('input', function(e) {
            var opInp = e.target.closest ? e.target.closest('[data-ctx-opacity]') : null;
            if (!opInp || !_selEl) return;
            _selEl.style.opacity = String(Math.max(0, Math.min(100, parseInt(opInp.value, 10) || 0)) / 100);
            var lbl = _ctxMenu ? _ctxMenu.querySelector('[data-ctx-opacity-val]') : null;
            if (lbl) lbl.textContent = opInp.value + '%';
        });
        return m;
    }

    var FILL_COLORS = ['#dc3545','#111827','#ffffff','#f59e0b','#16a34a','#2563eb','#7c3aed','#db2777'];

    function refreshCtxSwatches() {
        if (!_ctxMenu || !_selEl) return;
        var ts = getTextStyle(_selEl);
        var isShape = pbIsShape(_selEl);
        var isImg   = !!_selEl.querySelector('.pb-ff-img');
        // Fill swatches
        var curFill = (ts.fill || '').toLowerCase();
        _ctxMenu.querySelectorAll('[data-ctx-fill]').forEach(function(sw) {
            sw.classList.toggle('active', sw.dataset.ctxFill.toLowerCase() === curFill);
        });
        // Border swatches
        var curBc = (ts.border_c || '').toLowerCase(); var bw = parseInt(ts.border_w, 10) || 0;
        _ctxMenu.querySelectorAll('[data-ctx-border]').forEach(function(sw) {
            sw.classList.toggle('active', bw > 0 && sw.dataset.ctxBorder.toLowerCase() === curBc);
        });
        // Shadow
        _ctxMenu.querySelectorAll('[data-ctx-shadow]').forEach(function(sw) {
            sw.classList.toggle('active', (ts.shadow || '') === sw.dataset.ctxShadow);
        });
        // Rotation
        var rotInp = _ctxMenu.querySelector('[data-ctx-rot]');
        if (rotInp) rotInp.value = pbNormalizeRotation(ts.rotation);
        // Fit
        _ctxMenu.querySelectorAll('[data-ctx-fit]').forEach(function(sw) {
            sw.classList.toggle('active', (ts.object_fit || '') === sw.dataset.ctxFit);
        });
    }

    function showCtxMenu(x, y) {
        if (!_ctxMenu) _ctxMenu = buildCtxMenu();
        if (!_selEl) { hideCtxMenu(); return; }
        var ts = getTextStyle(_selEl);
        var isShape = pbIsShape(_selEl);
        var isImg   = !!_selEl.querySelector('.pb-ff-img');
        var isMob   = isMobile();
        var html = '';

        // Sprint 25 — Align/Distribute: only meaningful with 2+ elements
        // selected (marquee or Shift-click). Distribute additionally needs
        // 3+ (with 2, there's only one gap — nothing to equalize).
        if (_selEls.length > 1) {
            html += '<div class="pb-ctx-section">Align (' + _selEls.length + ' selected)</div>';
            html += '<div class="pb-ctx-swatches">';
            html += '<div class="pb-ctx-sw" data-act="align-left" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Align left">L</div>';
            html += '<div class="pb-ctx-sw" data-act="align-hcenter" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Align center">C</div>';
            html += '<div class="pb-ctx-sw" data-act="align-right" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Align right">R</div>';
            html += '<div class="pb-ctx-sw" data-act="align-top" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Align top">T</div>';
            html += '<div class="pb-ctx-sw" data-act="align-vcenter" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Align middle">M</div>';
            html += '<div class="pb-ctx-sw" data-act="align-bottom" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Align bottom">B</div>';
            html += '</div>';
            if (_selEls.length > 2) {
                html += '<div class="pb-ctx-swatches" style="padding-top:0;">';
                html += '<div class="pb-ctx-sw" data-act="dist-h" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Distribute horizontally">Dist H</div>';
                html += '<div class="pb-ctx-sw" data-act="dist-v" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Distribute vertically">Dist V</div>';
                html += '</div>';
            }
            html += '<hr>';
        }

        if (isShape) {
            html += '<div class="pb-ctx-section">Fill</div><div class="pb-ctx-swatches">';
            FILL_COLORS.forEach(function(c) {
                html += '<div class="pb-ctx-sw" data-ctx-fill="' + c + '" style="background:' + c +
                        (c === '#ffffff' ? ';border-color:#d1d5db' : '') + '"></div>';
            });
            html += '<label style="cursor:pointer;display:flex;align-items:center;margin-left:2px;" title="Custom color">' +
                    '<input type="color" data-ctx-fill-custom value="' + (ts.fill || '#dc3545') + '"></label>';
            html += '</div>';
            html += '<div class="pb-ctx-section">Outline</div><div class="pb-ctx-swatches">';
            [['none','transparent','∅'],['#ffffff','#fff',''],['#111827','#111827',''],['#f59e0b','#f59e0b','']].forEach(function(row) {
                var bg = row[0] === 'none' ? 'transparent;border:1px dashed #555' : 'background:' + row[1];
                html += '<div class="pb-ctx-sw" data-ctx-border="' + row[1] + '" style="' +
                        (row[0] === 'none' ? 'background:transparent;border:1px dashed #555' : 'background:' + row[1]) +
                        '" title="' + (row[0] === 'none' ? 'No outline' : row[1]) + '">' + row[2] + '</div>';
            });
            html += '</div><hr>';
        }

        if (isImg) {
            html += '<div class="pb-ctx-section">Crop</div><div class="pb-ctx-swatches">';
            html += '<div class="pb-ctx-sw" data-ctx-fit="cover" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 5px;line-height:18px;border-radius:3px;">Fill</div>';
            html += '<div class="pb-ctx-sw" data-ctx-fit="contain" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 5px;line-height:18px;border-radius:3px;">Fit</div>';
            html += '</div>';
            html += '<div class="pb-ctx-section">Shadow</div><div class="pb-ctx-swatches">';
            html += '<div class="pb-ctx-sw" data-ctx-shadow="" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 5px;line-height:18px;border-radius:3px;">None</div>';
            html += '<div class="pb-ctx-sw" data-ctx-shadow="soft" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 5px;line-height:18px;border-radius:3px;">Soft</div>';
            html += '<div class="pb-ctx-sw" data-ctx-shadow="strong" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 5px;line-height:18px;border-radius:3px;">Strong</div>';
            html += '</div><hr>';
        }

        html += '<div class="pb-ctx-section">Rotation</div>' +
                '<div class="pb-ctx-row"><label>°</label>' +
                '<input type="number" data-ctx-rot min="0" max="359" step="1" value="' + pbNormalizeRotation(ts.rotation) + '">' +
                '<span style="color:#6b7280;font-size:11px;margin-left:4px;">Shift+drag corner = 15° snap</span></div>';

        // Sprint 29 — Opacity (live preview while dragging, committed on release)
        var curOpacity = (ts.opacity !== undefined && ts.opacity !== null && ts.opacity !== '') ? parseInt(ts.opacity, 10) : 100;
        html += '<div class="pb-ctx-section">Opacity</div>' +
                '<div class="pb-ctx-row"><input type="range" data-ctx-opacity min="0" max="100" step="1" value="' + curOpacity + '">' +
                '<span class="pb-ctx-opacity-val" data-ctx-opacity-val>' + curOpacity + '%</span></div>';

        // Sprint 29 — Flip. Not meaningful for plain text (nothing visually
        // changes flipping a left-aligned word), so only shown for images
        // and shapes.
        if (isImg || isShape) {
            html += '<div class="pb-ctx-section">Flip</div><div class="pb-ctx-swatches">';
            html += '<div class="pb-ctx-sw' + (ts.flip_h ? ' active' : '') + '" data-act="flip-h" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Flip horizontal"><i class="fas fa-arrows-alt-h"></i></div>';
            html += '<div class="pb-ctx-sw' + (ts.flip_v ? ' active' : '') + '" data-act="flip-v" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Flip vertical"><i class="fas fa-arrows-alt-v"></i></div>';
            html += '</div>';
        }
        html += '<hr>';

        // Sprint 29 — Center on canvas: single-element only, the Align
        // section above already covers "center relative to each other" once
        // 2+ elements are selected.
        if (_selEls.length <= 1) {
            html += '<div class="pb-ctx-section">Center on Canvas</div><div class="pb-ctx-swatches">';
            html += '<div class="pb-ctx-sw" data-act="center-h" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Center horizontally">H</div>';
            html += '<div class="pb-ctx-sw" data-act="center-v" style="background:#374151;color:#fff;font-size:9px;width:auto;padding:0 6px;line-height:18px;border-radius:3px;" title="Center vertically">V</div>';
            html += '</div><hr>';
        }

        // Sprint 29 — Lock applies to the whole selection (like Duplicate/
        // Delete already do); everything else here is single-element.
        var allLocked = _selEls.length && _selEls.every(function(e) { return !!getTextStyle(e).locked; });
        html += '<button class="pb-ctx-item" data-act="lock"><i class="fas fa-' + (allLocked ? 'unlock' : 'lock') + '"></i>&nbsp; ' + (allLocked ? 'Unlock' : 'Lock') + '</button>';
        html += '<button class="pb-ctx-item" data-act="copy-style"><i class="fas fa-paint-brush"></i>&nbsp; Copy style</button>';
        html += '<button class="pb-ctx-item"' + (_copiedStyle ? '' : ' disabled style="opacity:.4;cursor:not-allowed;"') + ' data-act="paste-style"><i class="fas fa-fill-drip"></i>&nbsp; Paste style</button>';
        html += '<button class="pb-ctx-item" data-act="reset-transform"><i class="fas fa-undo"></i>&nbsp; Reset size &amp; rotation</button>';
        html += '<hr>';

        if (isMob) {
            html += '<button class="pb-ctx-item" data-act="up"><i class="fas fa-arrow-up"></i>&nbsp; Move up</button>';
            html += '<button class="pb-ctx-item" data-act="down"><i class="fas fa-arrow-down"></i>&nbsp; Move down</button>';
        } else {
            html += '<button class="pb-ctx-item" data-act="front"><i class="fas fa-layer-group"></i>&nbsp; Bring forward</button>';
            html += '<button class="pb-ctx-item" data-act="back"><i class="fas fa-layer-group" style="transform:scaleY(-1);display:inline-block"></i>&nbsp; Send back</button>';
        }
        html += '<button class="pb-ctx-item" data-act="dup"><i class="fas fa-clone"></i>&nbsp; Duplicate <span style="opacity:.5;font-size:11px;">Ctrl+D</span></button>';
        html += '<hr><button class="pb-ctx-item pb-ctx-del" data-act="del"><i class="fas fa-trash"></i>&nbsp; Delete</button>';

        _ctxMenu.innerHTML = html;
        refreshCtxSwatches();

        // Position — keep inside viewport
        _ctxMenu.style.display = 'block';
        _ctxMenu.style.left = '0'; _ctxMenu.style.top = '0'; // measure first
        var mw = _ctxMenu.offsetWidth, mh = _ctxMenu.offsetHeight;
        _ctxMenu.style.left = Math.min(x, window.innerWidth  - mw - 6) + 'px';
        _ctxMenu.style.top  = Math.min(y, window.innerHeight - mh - 6) + 'px';
    }
    function hideCtxMenu() { if (_ctxMenu) _ctxMenu.style.display = 'none'; }

    document.addEventListener('contextmenu', function(e) {
        var el = (e.target && e.target.closest) ? e.target.closest('.pb-ff-el') : null;
        if (!el) { hideCtxMenu(); return; }
        e.preventDefault();
        selectFfEl(el);
        showCtxMenu(e.clientX, e.clientY);
    });

    // left-click: close menu; plain click outside an element deselects
    document.addEventListener('click', function(e) {
        hideCtxMenu();
        if (e.target && e.target.closest && e.target.closest('.pb-ff-el')) return;
        if (e.shiftKey) return; // Sprint 18 — Shift-click on canvas starts/ends marquee; don't deselect
        deselectFfEl();
    });

    // ── F6a — double-click a text element to edit its content inline ──
    document.addEventListener('dblclick', function(e) {
        var el = (e.target && e.target.closest) ? e.target.closest('.pb-ff-el') : null;
        if (!el) return;
        var txt = el.querySelector('.pb-ff-text');
        if (!txt) return; // image elements aren't text-editable
        if (pbIsShape(el)) return; // shapes aren't text-editable
        e.preventDefault();
        startTextEdit(el, txt);
    });

    function startTextEdit(el, txt) {
        if (_editingEl) finishTextEdit();
        _editingEl = el;
        _editOldContent = (txt.innerText || '').replace(/\u00a0/g, ' ').trim(); // F7 — for undo
        deselectFfEl();
        el.classList.add('pb-ff-editing');
        txt.setAttribute('contenteditable', 'true');
        txt.style.cursor = 'text';
        txt.style.outline = '2px solid rgba(37,99,235,.9)';
        txt.focus();
        // select all current text
        try {
            var range = document.createRange(); range.selectNodeContents(txt);
            var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(range);
        } catch (err) {}
        txt.addEventListener('blur', finishTextEdit);
        txt.addEventListener('keydown', editKeyHandler);
    }

    function editKeyHandler(e) {
        if (e.key === 'Escape') { e.preventDefault(); finishTextEdit(); }
        // Enter inserts a newline (multi-line text allowed); Esc or blur saves.
        e.stopPropagation();
    }

    function finishTextEdit() {
        if (!_editingEl) return;
        var el = _editingEl; _editingEl = null;
        var txt = el.querySelector('.pb-ff-text');
        el.classList.remove('pb-ff-editing');
        if (txt) {
            txt.removeEventListener('blur', finishTextEdit);
            txt.removeEventListener('keydown', editKeyHandler);
            txt.removeAttribute('contenteditable');
            txt.style.cursor = '';
            txt.style.outline = '';
            var content = (txt.innerText || '').replace(/\u00a0/g, ' ').trim();
            var eid = parseInt(el.dataset.pbElementId, 10);
            if (eid) {
                toParent({ type: 'pb_ff_text', element_id: eid, content: content });
                if (content !== _editOldContent) pushFfSnapshot(); // F8
            }
        }
    }
})();

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
else init();

})();

// ══════════════════════════════════════════════════════════
//  TRANSFORMATIONS (RS-8) — drag-to-reposition photo focal point
//  Same objectPosition percentage math as the freeform photo pan
//  (see the panImg branch in the freeform mousemove handler).
//  Click still opens the media picker; a drag past 4px suppresses
//  the click via one capture-phase listener. Saved per photo as a
//  hidden [data-pb-field="before_pos"/"after_pos"] span, which
//  collectBlockData() already reads generically as item text.
// ══════════════════════════════════════════════════════════
(function() {
    var drag = null;          // { img, startX, startY, origX, origY, w, h, moved, sid }
    var suppressNextClick = false;

    function parsePos(str) {
        var m = /([\d.]+)%\s+([\d.]+)%/.exec(str || '');
        return m ? [parseFloat(m[1]), parseFloat(m[2])] : [50, 50];
    }

    document.addEventListener('mousedown', function(e) {
        var img = e.target.closest('img[data-pb-type="transformations"][data-pb-image]');
        if (img && (!img.src || img.src.endsWith('/'))) img = null; // skip empty slots
        if (!img || !img.getAttribute('src')) return;   // empty slot: click-to-pick only
        var p = parsePos(img.style.objectPosition);
        drag = {
            img: img, startX: e.clientX, startY: e.clientY,
            origX: p[0], origY: p[1],
            w: img.clientWidth, h: img.clientHeight,
            moved: false, sid: img.dataset.pbSection
        };
        e.preventDefault();  // stop native image ghost-drag
    });

    document.addEventListener('mousemove', function(e) {
        if (!drag) return;
        var dx = e.clientX - drag.startX, dy = e.clientY - drag.startY;
        if (!drag.moved && Math.abs(dx) < 4 && Math.abs(dy) < 4) return;
        drag.moved = true;
        drag.img.style.cursor = 'grabbing';
        var fx = drag.w > 0 ? drag.origX - (dx / drag.w) * 100 : drag.origX;
        var fy = drag.h > 0 ? drag.origY - (dy / drag.h) * 100 : drag.origY;
        fx = Math.max(0, Math.min(100, fx));
        fy = Math.max(0, Math.min(100, fy));
        drag.img.style.objectPosition = fx.toFixed(1) + '% ' + fy.toFixed(1) + '%';
    });

    document.addEventListener('mouseup', function() {
        if (!drag) return;
        var d = drag; drag = null;
        d.img.style.cursor = '';
        if (!d.moved) return;                 // plain click → picker handles it
        suppressNextClick = true;             // a real drag: eat the click
        setTimeout(function(){ suppressNextClick = false; }, 100); // never linger
        // persist: write the hidden pos span, then save through the normal pipeline
        var posField = d.img.dataset.pbField + '_pos';
        var item = d.img.closest('[data-pb-index]');
        var span = item && item.querySelector('[data-pb-field="' + posField + '"]');
        if (span) span.textContent = d.img.style.objectPosition;
        pushChange(d.sid, 'transformations', 400);
    });

    // capture phase runs before wireImageFields' bubble-phase click on the img
    document.addEventListener('click', function(e) {
        if (!suppressNextClick) return;
        suppressNextClick = false;
        e.stopPropagation();
        e.preventDefault();
    }, true);
})();