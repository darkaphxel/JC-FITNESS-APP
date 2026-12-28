<?php
// ============================================
// MEMBER — Floating Chat Widget (Messenger-style bubble)
// Place in: /JC/member/chat_widget.php
//
// Self-contained: markup + CSS + JS, following the same pattern as
// rating_popup_widget.php / gym_sentiment_widget.php. Uses $db and
// $user_id already established by the including page (dashboard.php) —
// renders nothing (via an early `return;`) when the member has no
// assigned trainer, so including it is always safe.
//
// INTEGRATION: one line in member/dashboard.php, next to the other
// widget includes:  include __DIR__ . '/chat_widget.php';
//
// Lives outside #content-area, so it survives every SPA navigation
// (loadContent() only swaps #content-area) — the script below runs
// exactly once per real page load, no re-init guard needed. It also
// owns the sidebar's Messages badge (#sbMsgBadge) so there's a single
// poll loop instead of two competing ones.
// ============================================

// Trainer chat is part of personal training: members with PT sessions left
// (or an old Premium plan) — includes/pt_packages.php. Others never get the bubble.
require_once __DIR__ . '/../includes/pt_packages.php';
$jcw_trainer = $db->query("
    SELECT m.member_id, t.trainer_id, CONCAT(u.first_name,' ',u.last_name) AS trainer_name, u.profile_photo
    FROM members m
    JOIN trainers t ON t.trainer_id = m.primary_trainer_id AND t.is_active = 1
    JOIN users u ON u.user_id = t.user_id
    WHERE m.user_id = :uid
")->bind(':uid', $user_id)->single();

if (!$jcw_trainer) return;
if (!jcMemberHasTrainerAccess((int)$jcw_trainer['member_id'])) return;

function jcw_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function jcw_photo_url($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    return '';
}
$jcw_initial   = strtoupper(substr($jcw_trainer['trainer_name'], 0, 1));
$jcw_photo_url = jcw_photo_url($jcw_trainer['profile_photo'] ?? '');
?>
<!-- Registers the <emoji-picker> custom element; the ~400KB emoji dataset
     it needs is only fetched once an <emoji-picker> is actually created
     (see buildEmojiPicker() below), not just from this tag being present. -->
<script type="module" src="https://cdn.jsdelivr.net/npm/emoji-picker-element@1/index.js"></script>
<div class="jcw-wrap" id="jcwWrap">
    <button class="jcw-bubble" id="jcwBubbleBtn" onclick="jcwToggle()" aria-label="Chat with your trainer">
        <i class="fas fa-comment-dots" id="jcwBubbleIconOpen"></i>
        <i class="fas fa-chevron-down" id="jcwBubbleIconClose" style="display:none;"></i>
        <span class="jcw-badge" id="jcwBadge" style="display:none;">0</span>
    </button>

    <div class="jcw-popup" id="jcwPopup">
        <div class="jcw-header">
            <div class="jcw-header-avatar">
                <?php if ($jcw_photo_url): ?>
                    <img src="<?= jcw_h($jcw_photo_url) ?>" alt="">
                <?php else: ?>
                    <?= jcw_h($jcw_initial) ?>
                <?php endif; ?>
            </div>
            <div class="jcw-header-info">
                <div class="jcw-header-name-row">
                    <div class="jcw-header-name" id="jcwHeaderName" data-real-name="<?= jcw_h($jcw_trainer['trainer_name']) ?>"><?= jcw_h($jcw_trainer['trainer_name']) ?></div>
                    <button class="jcw-nick-btn" id="jcwNickBtn" title="Set a nickname"><i class="fas fa-pen"></i></button>
                </div>
                <div class="jcw-header-sub"><span class="jcw-live-dot"></span> Your trainer</div>
            </div>
            <button class="jcw-header-btn" id="jcwColorBtn" title="Chat color"><i class="fas fa-palette"></i></button>
            <button class="jcw-header-btn" id="jcwExpandBtn" title="Open full page"><i class="fas fa-up-right-and-down-left-from-center"></i></button>
        </div>
        <div class="jcw-color-swatches" id="jcwColorSwatches"></div>

        <div class="jcw-bubbles" id="jcwBubbles">
            <div class="jcw-center-msg">Loading…</div>
        </div>

        <div class="jcw-staged" id="jcwStaged" style="display:none;">
            <img id="jcwStagedImg" src="" alt="Attachment preview">
            <button id="jcwStagedRemove" title="Remove"><i class="fas fa-times"></i></button>
        </div>

        <div class="jcw-picker" id="jcwPicker">
            <div class="jcw-picker-tabs">
                <button type="button" class="jcw-picker-tab active" id="jcwTabEmoji">😀 Emoji</button>
                <button type="button" class="jcw-picker-tab" id="jcwTabGif">GIF</button>
            </div>
            <div class="jcw-emoji-panel" id="jcwEmojiPanel"></div>
            <div class="jcw-gif-panel" id="jcwGifPanel" style="display:none;">
                <div class="jcw-gif-search-wrap" id="jcwGifSearchWrap" style="display:none;">
                    <input type="text" id="jcwGifSearchInput" class="jcw-gif-search-input" placeholder="Search GIFs…" autocomplete="off">
                </div>
                <div class="jcw-gif-grid" id="jcwGifGrid"></div>
            </div>
        </div>

        <div class="jcw-composer">
            <button class="jcw-icon-btn" id="jcwEmojiBtn" title="Emoji"><i class="far fa-face-smile"></i></button>
            <button class="jcw-icon-btn" id="jcwPhotoBtn" title="Photo"><i class="far fa-image"></i></button>
            <button class="jcw-icon-btn jcw-gif-btn" id="jcwGifBtn" title="GIF">GIF</button>
            <input type="file" id="jcwFileInput" accept="image/png,image/jpeg,image/webp" hidden>
            <input type="file" id="jcwGifInput" accept="image/gif" hidden>
            <textarea id="jcwInput" placeholder="Type a message…" rows="1" maxlength="2000"></textarea>
            <button class="jcw-send-btn" id="jcwSendBtn" title="Send"><i class="fas fa-paper-plane"></i></button>
        </div>
    </div>
</div>

<style>
.jcw-wrap { position: fixed; right: 22px; bottom: 22px; z-index: 2000; }

.jcw-bubble {
    width: 58px; height: 58px; border-radius: 50%; border: none; cursor: pointer;
    background: linear-gradient(135deg, var(--red, #dc3545), #ff6b7a);
    color: #fff; font-size: 22px; box-shadow: 0 6px 20px rgba(220,53,69,.4), 0 2px 6px rgba(0,0,0,.15);
    display: flex; align-items: center; justify-content: center; position: relative;
    transition: transform .18s ease, box-shadow .18s ease;
}
.jcw-bubble:hover { transform: translateY(-2px) scale(1.04); box-shadow: 0 10px 26px rgba(220,53,69,.48), 0 3px 8px rgba(0,0,0,.18); }
.jcw-bubble:active { transform: scale(.96); }
.jcw-badge {
    position: absolute; top: -4px; right: -4px; min-width: 22px; height: 22px; padding: 0 6px;
    background: #ffb020; color: #212529; border: 2px solid var(--bg, #f8f9fa); border-radius: 20px;
    font-size: 11px; font-weight: 800; display: flex; align-items: center; justify-content: center;
    animation: jcw-pop .25s cubic-bezier(.34,1.56,.64,1);
}
@keyframes jcw-pop { from { transform: scale(0); } to { transform: scale(1); } }

.jcw-popup {
    position: absolute; right: 0; bottom: 72px; width: 360px; max-width: calc(100vw - 32px);
    height: 480px; max-height: calc(100vh - 140px);
    background: var(--surface, #fff); border-radius: 18px; overflow: hidden;
    box-shadow: 0 16px 48px rgba(0,0,0,.22), 0 4px 14px rgba(0,0,0,.12);
    display: flex; flex-direction: column;
    opacity: 0; transform: translateY(16px) scale(.96); pointer-events: none;
    transform-origin: bottom right;
    transition: opacity .18s ease, transform .2s cubic-bezier(.2,.8,.3,1.1);
}
.jcw-wrap.open .jcw-popup { opacity: 1; transform: translateY(0) scale(1); pointer-events: auto; }

.jcw-header {
    display: flex; align-items: center; gap: 10px; padding: 13px 14px;
    background: linear-gradient(135deg, var(--chat-accent, var(--red, #dc3545)), var(--chat-accent-dark, #c82333)); color: #fff; flex-shrink: 0;
}
.jcw-header-avatar {
    width: 34px; height: 34px; border-radius: 50%; background: rgba(255,255,255,.22);
    display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; flex-shrink: 0;
    overflow: hidden;
}
.jcw-header-avatar img { width: 100%; height: 100%; object-fit: cover; }
.jcw-header-info { flex: 1; min-width: 0; }
.jcw-header-name-row { display: flex; align-items: center; gap: 5px; }
.jcw-header-name { font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.jcw-nick-btn { border: none; background: none; color: rgba(255,255,255,.7); font-size: 9.5px; cursor: pointer; padding: 2px; flex-shrink: 0; }
.jcw-nick-btn:hover { color: #fff; }
.jcw-nick-input {
    font-size: 13.5px; font-weight: 700; border: none; border-bottom: 1px solid rgba(255,255,255,.6);
    background: transparent; color: #fff; outline: none; width: 100%; padding: 0;
}
.jcw-nick-input::placeholder { color: rgba(255,255,255,.6); }
.jcw-header-sub { font-size: 11px; opacity: .85; display: flex; align-items: center; gap: 5px; }
.jcw-color-swatches { display: none; align-items: center; gap: 8px; padding: 10px 14px; border-bottom: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jcw-color-swatches.open { display: flex; }
.jcw-color-swatch { width: 22px; height: 22px; border-radius: 50%; border: 2px solid transparent; cursor: pointer; padding: 0; }
.jcw-color-swatch.active { border-color: var(--text, #212529); box-shadow: 0 0 0 1px var(--surface, #fff) inset; }
.jcw-live-dot { width: 6px; height: 6px; border-radius: 50%; background: #4ade80; display: inline-block; animation: jcw-blink 2s infinite; }
@keyframes jcw-blink { 0%,100% { opacity: 1; } 50% { opacity: .3; } }
.jcw-header-btn {
    width: 28px; height: 28px; border-radius: 8px; border: none; background: rgba(255,255,255,.16);
    color: #fff; cursor: pointer; font-size: 11px; display: flex; align-items: center; justify-content: center;
    transition: background .15s;
}
.jcw-header-btn:hover { background: rgba(255,255,255,.3); }

.jcw-bubbles { flex: 1; overflow-y: auto; padding: 14px; display: flex; flex-direction: column; gap: 7px; background: var(--bg, #f8f9fa); }
.jcw-bubbles::-webkit-scrollbar { width: 5px; }
.jcw-bubbles::-webkit-scrollbar-thumb { background: var(--border, #e9ecef); border-radius: 10px; }
.jcw-center-msg { margin: auto; text-align: center; color: var(--text-muted, #6c757d); font-size: 12px; padding: 20px; }

.jcw-row { display: flex; position: relative; }
.jcw-row.mine { justify-content: flex-end; }
.jcw-bubble-wrap { position: relative; }
.jcw-bubble-el {
    max-width: 76%; padding: 8px 12px; border-radius: 15px; font-size: 13.5px; line-height: 1.45;
    white-space: pre-wrap; word-break: break-word; cursor: pointer;
}
.jcw-row.theirs .jcw-bubble-el { background: var(--surface-2, #eef0f2); color: var(--text, #212529); border-bottom-left-radius: 4px; }
.jcw-row.mine .jcw-bubble-el { background: var(--chat-accent, var(--red, #dc3545)); color: #fff; border-bottom-right-radius: 4px; }
.jcw-row.mine .jcw-bubble-el.img-only { background: transparent; padding: 0; }
.jcw-row.theirs .jcw-bubble-el.img-only { background: transparent; padding: 0; }
.jcw-img { display: block; max-width: 100%; max-height: 220px; border-radius: 13px; cursor: zoom-in; box-shadow: 0 1px 4px rgba(0,0,0,.15); }
.jcw-bubble-text.has-img { margin-top: 6px; }
.jcw-quote { font-size: 11.5px; opacity: .75; border-left: 2px solid currentColor; padding-left: 7px; margin-bottom: 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 220px; }
.jcw-quote i { font-size: 9px; }
.jcw-file { display: flex; align-items: center; gap: 8px; min-width: 160px; max-width: 220px; color: inherit !important; text-decoration: none !important; font-weight: 600; }
.jcw-file span { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.jcw-file i:first-child { font-size: 18px; }
.jcw-file i:last-child { font-size: 11px; opacity: .8; }
.jcw-time { font-size: 9.5px; color: var(--text-light, #adb5bd); margin-top: 3px; }
.jcw-row.mine .jcw-time { text-align: right; }
.jcw-seen { font-size: 9.5px; color: var(--text-light, #adb5bd); text-align: right; margin-top: 2px; }

.jcw-reactions { display: flex; flex-wrap: wrap; gap: 3px; margin-top: 3px; }
.jcw-row.mine .jcw-reactions { justify-content: flex-end; }
.jcw-reaction-pill {
    display: inline-flex; align-items: center; gap: 2px; border: 1px solid var(--border, #e9ecef);
    background: var(--surface, #fff); border-radius: 20px; padding: 1px 6px; font-size: 10.5px; cursor: pointer;
}
.jcw-reaction-pill.mine { border-color: var(--chat-accent, var(--red, #dc3545)); background: color-mix(in srgb, var(--chat-accent, var(--red, #dc3545)) 12%, transparent); }

.jcw-react-bar {
    display: none; position: absolute; top: -34px; background: var(--surface, #fff); border: 1px solid var(--border, #e9ecef);
    border-radius: 20px; padding: 3px 5px; gap: 2px; box-shadow: 0 4px 12px rgba(0,0,0,.15); z-index: 3;
}
.jcw-row.theirs .jcw-react-bar { left: 0; }
.jcw-row.mine .jcw-react-bar { right: 0; }
.jcw-bubble-wrap:hover .jcw-react-bar, .jcw-bubble-wrap.show-react .jcw-react-bar { display: flex; }
.jcw-react-bar button { border: none; background: none; font-size: 15px; padding: 2px 4px; cursor: pointer; border-radius: 50%; line-height: 1; }
.jcw-react-bar button:hover { background: var(--surface-2, #f3f4f6); transform: scale(1.15); }

.jcw-staged { display: flex; align-items: center; gap: 8px; padding: 8px 14px; border-top: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jcw-staged img { width: 44px; height: 44px; object-fit: cover; border-radius: 8px; }
.jcw-staged button { margin-left: auto; width: 26px; height: 26px; border-radius: 50%; border: none; background: var(--surface-2, #f3f4f6); color: var(--text-muted, #6c757d); cursor: pointer; }
.jcw-staged button:hover { background: #fee2e2; color: #dc3545; }

.jcw-picker { display: none; flex-direction: column; border-top: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jcw-picker.open { display: flex; }
.jcw-picker-tabs { display: flex; gap: 4px; padding: 6px 10px 0; flex-shrink: 0; }
.jcw-picker-tab { flex: 1; text-align: center; padding: 6px 0; border: none; background: none; font-size: 12px; font-weight: 700; color: var(--text-muted, #6c757d); cursor: pointer; border-bottom: 2px solid transparent; }
.jcw-picker-tab.active { color: var(--chat-accent, var(--red, #dc3545)); border-bottom-color: var(--chat-accent, var(--red, #dc3545)); }
.jcw-emoji-panel { padding: 0; }
.jcw-emoji-panel emoji-picker {
    width: 100%; height: 300px; display: block;
    --background: var(--surface, #fff);
    --border-color: var(--border, #e9ecef);
    --indicator-color: var(--chat-accent, var(--red, #dc3545));
    --input-border-color: var(--border, #e9ecef);
    --input-font-color: var(--text, #212529);
    --outline-color: var(--chat-accent, var(--red, #dc3545));
    --text-color: var(--text, #212529);
    --category-font-color: var(--text-muted, #6c757d);
    --button-active-background: var(--surface-2, #f3f4f6);
    --button-hover-background: var(--surface-2, #f3f4f6);
}
.jcw-gif-panel { display: flex; flex-direction: column; }
.jcw-gif-search-wrap { padding: 8px 10px 0; }
.jcw-gif-search-input {
    width: 100%; box-sizing: border-box; border: 1px solid var(--border, #e9ecef); border-radius: 20px;
    padding: 7px 12px; font-size: 12.5px; background: var(--surface-2, #f3f4f6); color: var(--text, #212529); outline: none;
}
.jcw-gif-search-input:focus { border-color: var(--red, #dc3545); }
.jcw-gif-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; padding: 8px 10px; max-height: 220px; overflow-y: auto; }
.jcw-gif-tile { border: none; padding: 0; border-radius: 8px; overflow: hidden; cursor: pointer; aspect-ratio: 1; background: var(--surface-2, #f3f4f6); }
.jcw-gif-tile img { width: 100%; height: 100%; object-fit: cover; display: block; }
.jcw-gif-upload-tile {
    border: 1.5px dashed var(--border, #e9ecef); border-radius: 8px; aspect-ratio: 1; background: none; cursor: pointer;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
    color: var(--text-muted, #6c757d); font-size: 10px; font-weight: 600;
}
.jcw-gif-upload-tile:hover { border-color: var(--red, #dc3545); color: var(--red, #dc3545); }
.jcw-gif-upload-tile i { font-size: 14px; }
.jcw-gif-empty, .jcw-gif-loading { grid-column: 1 / -1; text-align: center; color: var(--text-muted, #6c757d); font-size: 11.5px; padding: 16px 6px; }

.jcw-composer { display: flex; align-items: flex-end; gap: 4px; padding: 10px 12px; border-top: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jcw-icon-btn {
    width: 32px; height: 32px; border-radius: 50%; border: none; background: transparent; color: var(--text-muted, #6c757d);
    cursor: pointer; font-size: 15px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: background .15s, color .15s;
}
.jcw-icon-btn:hover { background: var(--red-soft, #fff1f0); color: var(--red, #dc3545); }
.jcw-icon-btn.active { background: var(--red-soft, #fff1f0); color: var(--red, #dc3545); }
.jcw-gif-btn { width: auto; padding: 0 6px; border-radius: 8px; font-size: 10px; font-weight: 800; letter-spacing: .03em; border: 1.5px solid var(--text-muted, #6c757d); }
.jcw-gif-btn:hover { border-color: var(--red, #dc3545); }
.jcw-composer textarea {
    flex: 1; resize: none; border: 1px solid var(--border, #e9ecef); border-radius: 18px; padding: 8px 14px;
    font-size: 13px; font-family: inherit; max-height: 90px; background: var(--surface-2, #f3f4f6); color: var(--text, #212529); outline: none;
}
.jcw-composer textarea:focus { border-color: var(--chat-accent, var(--red, #dc3545)); background: var(--surface, #fff); }
.jcw-send-btn {
    width: 34px; height: 34px; border-radius: 50%; border: none; background: var(--chat-accent, var(--red, #dc3545)); color: #fff;
    cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 13px; transition: background .15s, transform .1s;
}
.jcw-send-btn:hover { background: var(--chat-accent-dark, var(--red-dark, #c82333)); }
.jcw-send-btn:active { transform: scale(.92); }
.jcw-send-btn:disabled { background: #e9ecef; cursor: default; }

[data-theme="dark"] .jcw-bubbles { background: var(--bg, #18181c); }
[data-theme="dark"] .jcw-row.theirs .jcw-bubble-el { background: var(--surface-2, #28282f); }
[data-theme="dark"] .jcw-composer textarea { background: var(--surface-2, #28282f); }
[data-theme="dark"] .jcw-badge { border-color: var(--bg, #18181c); }

@media (max-width: 520px) {
    .jcw-wrap { right: 14px; bottom: 14px; }
    .jcw-bubble { width: 52px; height: 52px; font-size: 20px; }
    .jcw-popup { width: calc(100vw - 20px); height: calc(100vh - 110px); right: -8px; bottom: 64px; }
}
</style>

<script>
(function() {
    var MY_UID     = <?= (int)$user_id ?>;
    var TRAINER_ID = <?= (int)$jcw_trainer['trainer_id'] ?>;
    var GIPHY_ENABLED = <?= GIPHY_API_KEY !== '' ? 'true' : 'false' ?>;
    var lastMessageId = 0;
    var isOpen = false;
    var stagedFile = null;
    var pollTimer = null;
    var opened = false;


    function esc(s) {
        return (s == null ? '' : String(s)).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    var wrap    = document.getElementById('jcwWrap');
    var bubbles = document.getElementById('jcwBubbles');
    var input   = document.getElementById('jcwInput');
    var badge   = document.getElementById('jcwBadge');

    // ── Custom chat color ───────────────────────────────────────────
    var COLOR_MAP = {
        red:    { base: '#dc3545', dark: '#c82333' },
        blue:   { base: '#2563eb', dark: '#1d4ed8' },
        purple: { base: '#7c3aed', dark: '#6d28d9' },
        green:  { base: '#16a34a', dark: '#15803d' },
        orange: { base: '#ea580c', dark: '#c2410c' },
        pink:   { base: '#db2777', dark: '#be185d' },
        teal:   { base: '#0d9488', dark: '#0f766e' }
    };
    var currentColor = 'red';
    var popupEl = document.getElementById('jcwPopup');

    function applyColor(colorKey) {
        currentColor = COLOR_MAP[colorKey] ? colorKey : 'red';
        var c = COLOR_MAP[currentColor];
        popupEl.style.setProperty('--chat-accent', c.base);
        popupEl.style.setProperty('--chat-accent-dark', c.dark);
        document.querySelectorAll('.jcw-color-swatch').forEach(function(sw) {
            sw.classList.toggle('active', sw.dataset.color === currentColor);
        });
    }

    var swatchesEl = document.getElementById('jcwColorSwatches');
    swatchesEl.innerHTML = Object.keys(COLOR_MAP).map(function(key) {
        return '<button type="button" class="jcw-color-swatch" data-color="' + key + '" style="background:' + COLOR_MAP[key].base + '" title="' + key + '"></button>';
    }).join('');
    swatchesEl.addEventListener('click', function(e) {
        var sw = e.target.closest('.jcw-color-swatch');
        if (!sw) return;
        applyColor(sw.dataset.color);
        var fd = new FormData();
        fd.append('action', 'set_color');
        fd.append('color', sw.dataset.color);
        fetch('messages.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd }).catch(function(){});
    });
    document.getElementById('jcwColorBtn').addEventListener('click', function() {
        swatchesEl.classList.toggle('open');
    });

    // ── Nickname (client-side only, localStorage) ───────────────────
    // Shared key format (jc_nickname_trainer_*) so this widget and the full
    // member/messages.php inbox — which edit the same "my nickname for this
    // trainer" concept — read/write the identical localStorage entry instead
    // of drifting out of sync with each other.
    var nickKey = 'jc_nickname_trainer_' + TRAINER_ID;
    var headerNameEl = document.getElementById('jcwHeaderName');
    function loadNickname() {
        var saved = null;
        try { saved = localStorage.getItem(nickKey); } catch (e) {}
        headerNameEl.textContent = saved || headerNameEl.dataset.realName;
    }
    loadNickname();
    window.addEventListener('storage', function(e) { if (e.key === nickKey) loadNickname(); });
    document.getElementById('jcwNickBtn').addEventListener('click', function() {
        var current = headerNameEl.textContent;
        var input2 = document.createElement('input');
        input2.type = 'text';
        input2.className = 'jcw-nick-input';
        input2.maxLength = 30;
        input2.value = current === headerNameEl.dataset.realName ? '' : current;
        input2.placeholder = headerNameEl.dataset.realName;
        headerNameEl.replaceWith(input2);
        input2.focus();
        function save() {
            var val = input2.value.trim();
            try {
                if (val) localStorage.setItem(nickKey, val);
                else localStorage.removeItem(nickKey);
            } catch (e) {}
            input2.replaceWith(headerNameEl);
            loadNickname();
        }
        input2.addEventListener('blur', save);
        input2.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') input2.blur();
            if (e.key === 'Escape') { input2.value = current === headerNameEl.dataset.realName ? '' : current; input2.blur(); }
        });
    });

    // ── Emoji / GIF picker (tabbed, Messenger-style) ───────────────
    // Emoji panel is the emoji-picker-element web component (full Unicode
    // set, categories, search, recents — see <script type="module"> above),
    // built lazily on first open so its ~400KB dataset is never fetched on
    // pages where chat never gets opened.
    var emojiPickerBuilt = false;
    function buildEmojiPicker() {
        if (emojiPickerBuilt) return;
        emojiPickerBuilt = true;
        var emojiEl = document.createElement('emoji-picker');
        emojiEl.addEventListener('emoji-click', function(e) {
            insertAtCursor(input, e.detail.unicode);
        });
        document.getElementById('jcwEmojiPanel').appendChild(emojiEl);
    }

    var picker = document.getElementById('jcwPicker');
    var gifsLoaded = false;

    function openPicker(tab) {
        var alreadyOnTab = picker.classList.contains('open') && picker.dataset.tab === tab;
        document.getElementById('jcwEmojiBtn').classList.remove('active');
        document.getElementById('jcwGifBtn').classList.remove('active');
        if (alreadyOnTab) { picker.classList.remove('open'); return; }
        picker.classList.add('open');
        picker.dataset.tab = tab;
        document.getElementById('jcwEmojiPanel').style.display = tab === 'emoji' ? 'block' : 'none';
        document.getElementById('jcwGifPanel').style.display = tab === 'gif' ? 'flex' : 'none';
        if (tab === 'emoji') buildEmojiPicker();
        document.getElementById('jcwTabEmoji').classList.toggle('active', tab === 'emoji');
        document.getElementById('jcwTabGif').classList.toggle('active', tab === 'gif');
        document.getElementById(tab === 'emoji' ? 'jcwEmojiBtn' : 'jcwGifBtn').classList.add('active');
        if (tab === 'gif' && !gifsLoaded) loadGifs();
    }
    function closePicker() { picker.classList.remove('open'); }

    document.getElementById('jcwEmojiBtn').addEventListener('click', function() { openPicker('emoji'); });
    document.getElementById('jcwGifBtn').addEventListener('click', function() { openPicker('gif'); });
    document.getElementById('jcwTabEmoji').addEventListener('click', function() { openPicker('emoji'); });
    document.getElementById('jcwTabGif').addEventListener('click', function() { openPicker('gif'); });

    var gifSearchDebounce = null;

    function loadGifs() {
        gifsLoaded = true;
        if (GIPHY_ENABLED) {
            document.getElementById('jcwGifSearchWrap').style.display = 'block';
            document.getElementById('jcwGifGrid').innerHTML = '<div class="jcw-gif-empty">Type to search GIFs…</div>';
            document.getElementById('jcwGifSearchInput').addEventListener('input', function(e) {
                clearTimeout(gifSearchDebounce);
                var q = e.target.value.trim();
                if (!q) { document.getElementById('jcwGifGrid').innerHTML = '<div class="jcw-gif-empty">Type to search GIFs…</div>'; return; }
                gifSearchDebounce = setTimeout(function() { searchGiphyGifs(q); }, 400);
            });
            return;
        }
        loadSharedGifs();
    }

    // Fallback (no GIPHY_API_KEY configured): reuse GIFs already shared in
    // chat before, same as the picker behaved before GIPHY search existed.
    function loadSharedGifs() {
        var grid = document.getElementById('jcwGifGrid');
        grid.innerHTML = '<div class="jcw-gif-loading">Loading…</div>';
        fetch('messages.php?action=list_gifs', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                var gifs = (data.success && data.gifs) ? data.gifs : [];
                var tiles = '<button type="button" class="jcw-gif-upload-tile" id="jcwGifUploadTile"><i class="fas fa-plus"></i><span>Add GIF</span></button>' +
                    gifs.map(function(url) {
                        return '<button type="button" class="jcw-gif-tile" data-url="' + esc(url) + '"><img src="' + esc(url) + '" loading="lazy" alt=""></button>';
                    }).join('');
                grid.innerHTML = tiles;
                if (!gifs.length) grid.insertAdjacentHTML('beforeend', '<div class="jcw-gif-empty">No GIFs shared yet — be the first!</div>');
                document.getElementById('jcwGifUploadTile').addEventListener('click', function() { gifInput.click(); });
                grid.querySelectorAll('.jcw-gif-tile').forEach(function(tile) {
                    tile.addEventListener('click', function() { sendExistingGif(tile.dataset.url); });
                });
            })
            .catch(function() { grid.innerHTML = '<div class="jcw-gif-empty">Could not load GIFs.</div>'; });
    }

    function searchGiphyGifs(query) {
        var grid = document.getElementById('jcwGifGrid');
        grid.innerHTML = '<div class="jcw-gif-loading">Loading…</div>';
        fetch('messages.php?action=gif_search&q=' + encodeURIComponent(query), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (!data.success) { loadSharedGifs(); return; }
                var gifs = data.gifs || [];
                var tiles = '<button type="button" class="jcw-gif-upload-tile" id="jcwGifUploadTile"><i class="fas fa-plus"></i><span>Add GIF</span></button>' +
                    gifs.map(function(g) {
                        return '<button type="button" class="jcw-gif-tile" data-url="' + esc(g.url) + '"><img src="' + esc(g.preview) + '" loading="lazy" alt=""></button>';
                    }).join('');
                grid.innerHTML = tiles;
                if (!gifs.length) grid.insertAdjacentHTML('beforeend', '<div class="jcw-gif-empty">No GIFs found.</div>');
                document.getElementById('jcwGifUploadTile').addEventListener('click', function() { gifInput.click(); });
                grid.querySelectorAll('.jcw-gif-tile').forEach(function(tile) {
                    tile.addEventListener('click', function() { sendGiphyGif(tile.dataset.url); });
                });
            })
            .catch(function() { loadSharedGifs(); });
    }

    function sendExistingGif(url) {
        var base = <?= json_encode(BASE_PATH . '/') ?>;   // '/JC/' locally, '/' at a domain root
        sendGifPayload({ existing_gif: url.indexOf(base) === 0 ? url.slice(base.length) : url });
    }

    function sendGiphyGif(url) {
        sendGifPayload({ giphy_url: url });
    }

    function sendGifPayload(extraFields) {
        closePicker();
        var fd = new FormData();
        fd.append('action', 'send');
        Object.keys(extraFields).forEach(function(k) { fd.append(k, extraFields[k]); });
        fetch('messages.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (retireIfBlocked(data)) return;
                if (data.success) {
                    allMessages.push(data.message);
                    renderBubbles();
                    lastMessageId = data.message.message_id;
                } else if (typeof showToast === 'function') {
                    showToast(data.message || 'Failed to send', 'error');
                }
            });
    }

    function insertAtCursor(el, text) {
        var start = el.selectionStart ?? el.value.length;
        var end   = el.selectionEnd ?? el.value.length;
        el.value = el.value.slice(0, start) + text + el.value.slice(end);
        el.selectionStart = el.selectionEnd = start + text.length;
        el.focus();
        autoGrow(el);
    }

    function autoGrow(el) {
        el.style.height = 'auto';
        el.style.height = Math.min(el.scrollHeight, 90) + 'px';
    }
    input.addEventListener('input', function() { autoGrow(input); });
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); }
    });

    // ── Photo / GIF staging (same pipeline — a .gif is just an image
    // mime type, so the GIF button just opens a file picker filtered to
    // .gif instead of running a whole separate upload path) ───────────
    function stageFile(f) {
        if (!f) return;
        stagedFile = f;
        var reader = new FileReader();
        reader.onload = function(ev) {
            document.getElementById('jcwStagedImg').src = ev.target.result;
            document.getElementById('jcwStaged').style.display = 'flex';
        };
        reader.readAsDataURL(f);
    }
    var fileInput = document.getElementById('jcwFileInput');
    var gifInput  = document.getElementById('jcwGifInput');
    document.getElementById('jcwPhotoBtn').addEventListener('click', function() { fileInput.click(); });
    // jcwGifBtn opens the GIF tab of the picker (handled above); the
    // "+ Add GIF" tile inside that tab is what triggers gifInput.click().
    fileInput.addEventListener('change', function() { stageFile(fileInput.files[0]); });
    gifInput.addEventListener('change', function() { closePicker(); stageFile(gifInput.files[0]); });
    document.getElementById('jcwStagedRemove').addEventListener('click', function() {
        stagedFile = null;
        fileInput.value = '';
        gifInput.value = '';
        document.getElementById('jcwStaged').style.display = 'none';
    });

    // ── Toggle open/close ────────────────────────────────────────
    window.jcwToggle = function() {
        isOpen = !isOpen;
        wrap.classList.toggle('open', isOpen);
        document.getElementById('jcwBubbleIconOpen').style.display  = isOpen ? 'none' : '';
        document.getElementById('jcwBubbleIconClose').style.display = isOpen ? '' : 'none';
        if (isOpen) {
            if (!opened) { opened = true; loadMessages(); }
            else markReadNow();
            clearInterval(pollTimer);
            pollTimer = setInterval(pollNew, 3500);
            setTimeout(function() { input.focus(); }, 200);
        } else {
            clearInterval(pollTimer);
            pollTimer = setInterval(pollUnreadOnly, 20000);
        }
    };

    document.getElementById('jcwExpandBtn').addEventListener('click', function() {
        isOpen = false;
        wrap.classList.remove('open');
        if (typeof loadContent === 'function') loadContent('messages.php', 'Messages');
        else window.location.href = 'messages.php';
    });

    document.addEventListener('click', function(e) {
        if (isOpen && !wrap.contains(e.target)) window.jcwToggle();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && isOpen) window.jcwToggle();
    });

    // ── Rendering ────────────────────────────────────────────────
    var allMessages = [];
    var QUICK_REACTIONS = ['👍','❤️','😂','😮','😢','🙏'];

    function renderBubbles() {
        var lastMineIndex = -1;
        allMessages.forEach(function(m, i) { if (parseInt(m.sender_user_id, 10) === MY_UID) lastMineIndex = i; });

        var html = allMessages.map(function(m, idx) {
            var mine = parseInt(m.sender_user_id, 10) === MY_UID;
            // The trainer can send documents and replies (trainer/messages.php;
            // attachment_kind/reply_to come from includes/chat_helpers.php).
            var isFile = m.attachment_kind === 'file';
            var imgOnly = m.attachment_url && !isFile && !m.body;
            var inner = '';
            if (m.reply_to) inner += '<div class="jcw-quote"><i class="fas fa-reply"></i> ' + esc(m.reply_to.text || 'Message') + '</div>';
            if (isFile) {
                inner += '<a class="jcw-file" href="' + esc(m.attachment_url) + '" download="' + esc(m.attachment_name || '') + '">' +
                           '<i class="fas fa-file-lines"></i><span>' + esc(m.attachment_name || 'File') + '</span><i class="fas fa-arrow-down"></i></a>';
            } else if (m.attachment_url) {
                inner += '<img class="jcw-img" src="' + esc(m.attachment_url) + '" loading="lazy" onclick="window.open(this.src,\'_blank\')">';
            }
            if (m.body) inner += '<div class="jcw-bubble-text' + (m.attachment_url ? ' has-img' : '') + '">' + esc(m.body) + '</div>';
            var t = new Date(m.created_at.replace(' ','T'));
            var timeStr = t.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});

            var reactBar = '<div class="jcw-react-bar">' + QUICK_REACTIONS.map(function(e) {
                return '<button type="button" data-emoji="' + e + '">' + e + '</button>';
            }).join('') + '</div>';

            var reactionsHtml = '';
            if (m.reactions && m.reactions.length) {
                reactionsHtml = '<div class="jcw-reactions">' + m.reactions.map(function(r) {
                    return '<span class="jcw-reaction-pill' + (r.reacted ? ' mine' : '') + '" data-emoji="' + r.emoji + '">' + r.emoji + ' ' + r.count + '</span>';
                }).join('') + '</div>';
            }

            var seenHtml = '';
            if (mine && idx === lastMineIndex && parseInt(m.is_read, 10) === 1) {
                var rt = m.read_at ? new Date(m.read_at.replace(' ','T')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '';
                seenHtml = '<div class="jcw-seen">Seen' + (rt ? ' ' + rt : '') + '</div>';
            }

            return '<div class="jcw-row ' + (mine ? 'mine' : 'theirs') + '" data-message-id="' + m.message_id + '">' +
                     '<div class="jcw-bubble-wrap">' +
                       reactBar +
                       '<div class="jcw-bubble-el' + (imgOnly ? ' img-only' : '') + '">' + inner + '</div>' +
                       '<div class="jcw-time">' + timeStr + '</div>' +
                       reactionsHtml +
                       seenHtml +
                     '</div>' +
                   '</div>';
        }).join('');
        bubbles.innerHTML = html || '<div class="jcw-center-msg">Say hi to your trainer 👋</div>';
        bubbles.scrollTop = bubbles.scrollHeight;
    }

    function findMsg(id) { return allMessages.find(function(m){ return String(m.message_id) === String(id); }); }

    function localSetReaction(messageId, emoji, adding) {
        var m = findMsg(messageId);
        if (!m) return;
        m.reactions = (m.reactions || []).map(function(r) {
            if (r.reacted) { return { emoji: r.emoji, count: r.count - 1, reacted: false }; }
            return r;
        }).filter(function(r) { return r.count > 0; });
        if (adding) {
            var existing = m.reactions.find(function(r) { return r.emoji === emoji; });
            if (existing) { existing.count += 1; existing.reacted = true; }
            else { m.reactions.push({ emoji: emoji, count: 1, reacted: true }); }
        }
        renderBubbles();
    }

    function sendReact(messageId, emoji) {
        localSetReaction(messageId, emoji, true);
        var fd = new FormData();
        fd.append('action', 'react');
        fd.append('message_id', messageId);
        fd.append('emoji', emoji);
        fetch('messages.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd }).catch(function(){});
    }
    function sendUnreact(messageId) {
        localSetReaction(messageId, null, false);
        var fd = new FormData();
        fd.append('action', 'unreact');
        fd.append('message_id', messageId);
        fetch('messages.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd }).catch(function(){});
    }

    bubbles.addEventListener('click', function(e) {
        var reactBtn = e.target.closest('.jcw-react-bar button');
        if (reactBtn) {
            e.stopPropagation();
            var row = reactBtn.closest('.jcw-row');
            sendReact(row.dataset.messageId, reactBtn.dataset.emoji);
            row.querySelector('.jcw-bubble-wrap').classList.remove('show-react');
            return;
        }
        var pill = e.target.closest('.jcw-reaction-pill');
        if (pill) {
            e.stopPropagation();
            var row2 = pill.closest('.jcw-row');
            if (pill.classList.contains('mine')) sendUnreact(row2.dataset.messageId);
            else sendReact(row2.dataset.messageId, pill.dataset.emoji);
            return;
        }
        var bubbleEl = e.target.closest('.jcw-bubble-el');
        if (bubbleEl && !e.target.closest('img, a')) {
            var wrap = bubbleEl.closest('.jcw-bubble-wrap');
            document.querySelectorAll('.jcw-bubble-wrap.show-react').forEach(function(w) { if (w !== wrap) w.classList.remove('show-react'); });
            wrap.classList.toggle('show-react');
        }
    });

    // ── Data ─────────────────────────────────────────────────────
    // messages.php answers chat_allowed:false once chat isn't available any
    // more (PT sessions used up, trainer unassigned) — take the bubble
    // and the sidebar link away instead of leaving a dead chat box open.
    function retireIfBlocked(data) {
        if (!data || data.chat_allowed !== false) return false;
        isOpen = false; // so the outside-click / Esc handlers never re-toggle (and re-poll) it
        clearInterval(pollTimer);
        wrap.remove();
        var link = document.querySelector('.sb-link[data-page="messages"]');
        if (link) link.remove();
        return true;
    }

    function loadMessages() {
        fetch('messages.php?action=get_messages', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (retireIfBlocked(data)) return;
                if (data.success) {
                    allMessages = data.messages;
                    renderBubbles();
                    if (data.messages.length) lastMessageId = data.messages[data.messages.length - 1].message_id;
                    applyColor(data.color);
                    updateBadge(0);
                } else {
                    bubbles.innerHTML = '<div class="jcw-center-msg">' + esc(data.message || 'Could not load messages.') + '</div>';
                }
            })
            .catch(function() {
                bubbles.innerHTML = '<div class="jcw-center-msg">Could not load messages. Retrying…</div>';
            });
    }

    function pollNew() {
        fetch('messages.php?action=get_messages&after_id=' + lastMessageId, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (retireIfBlocked(data)) return;
                if (data.success) {
                    if (data.messages.length) {
                        allMessages = allMessages.concat(data.messages);
                        lastMessageId = data.messages[data.messages.length - 1].message_id;
                    }
                    // Reaction/seen state on existing messages can change without a
                    // new message arriving (someone reacted, or read the thread) —
                    // refresh those in place from the freshest fetch we just got.
                    if (allMessages.length) renderBubbles();
                }
            }).catch(function(){});
    }

    function markReadNow() {
        // get_messages marks the member's unread messages as read as a side
        // effect — cheapest way to flush read state without a dedicated endpoint.
        fetch('messages.php?action=get_messages&after_id=' + lastMessageId, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).catch(function(){});
        updateBadge(0);
    }

    function updateBadge(count) {
        if (count > 0) { badge.textContent = count > 9 ? '9+' : count; badge.style.display = 'flex'; }
        else { badge.style.display = 'none'; }
        var sb = document.getElementById('sbMsgBadge');
        if (sb) {
            if (count > 0) { sb.textContent = count > 9 ? '9+' : count; sb.style.display = ''; }
            else { sb.style.display = 'none'; }
        }
    }

    function pollUnreadOnly() {
        fetch('messages.php?action=get_count', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r){ return r.json(); })
            .then(function(data) { if (!retireIfBlocked(data) && data.success) updateBadge(data.count); })
            .catch(function(){});
    }

    // ── Send ─────────────────────────────────────────────────────
    var sendBtn = document.getElementById('jcwSendBtn');
    sendBtn.addEventListener('click', send);
    function send() {
        var text = input.value.trim();
        if (!text && !stagedFile) return;

        var fd = new FormData();
        fd.append('action', 'send');
        if (text) fd.append('body', text);
        if (stagedFile) fd.append('photo', stagedFile);

        sendBtn.disabled = true;
        input.value = ''; autoGrow(input);
        var wasStaged = stagedFile;
        stagedFile = null; fileInput.value = ''; gifInput.value = '';
        document.getElementById('jcwStaged').style.display = 'none';
        closePicker();

        fetch('messages.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                sendBtn.disabled = false;
                if (retireIfBlocked(data)) return;
                if (data.success) {
                    allMessages.push(data.message);
                    renderBubbles();
                    lastMessageId = data.message.message_id;
                } else if (typeof showToast === 'function') {
                    showToast(data.message || 'Failed to send', 'error');
                }
            })
            .catch(function() { sendBtn.disabled = false; });
    }

    // Kick off badge polling immediately (popup closed state).
    pollUnreadOnly();
    pollTimer = setInterval(pollUnreadOnly, 20000);
})();
</script>
