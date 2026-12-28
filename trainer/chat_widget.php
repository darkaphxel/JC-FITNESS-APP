<?php
// ============================================
// TRAINER — Floating Chat Widget (Messenger-style bubble)
// Place in: /JC/trainer/chat_widget.php
//
// Self-contained: markup + CSS + JS. Uses $user_id already established by
// the including page (dashboard.php, already gated behind
// requireRole(['trainer'])) — no extra auth/role query needed here.
//
// Two views inside one popup: a conversation list (left-panel equivalent
// of messages.php) and a thread view, toggled via a class on the popup.
// Both fetch data lazily through messages.php's existing AJAX endpoints,
// so there's no server-side duplication of that page's queries here.
//
// INTEGRATION: one line in trainer/dashboard.php, right before </body>:
//     include __DIR__ . '/chat_widget.php';
//
// Lives outside #content-area, so it survives every SPA navigation
// (loadContent() only swaps #content-area) — the script below runs
// exactly once per real page load. Also owns the sidebar's Messages
// badge (#sbMsgBadge) so there's a single poll loop, not two.
// ============================================
?>
<!-- Registers the <emoji-picker> custom element; the ~400KB emoji dataset
     it needs is only fetched once an <emoji-picker> is actually created
     (see buildEmojiPicker() below), not just from this tag being present. -->
<script type="module" src="https://cdn.jsdelivr.net/npm/emoji-picker-element@1/index.js"></script>
<div class="jct-wrap" id="jctWrap">
    <button class="jct-bubble" id="jctBubbleBtn" onclick="jctToggle()" aria-label="Messages">
        <i class="fas fa-comment-dots" id="jctBubbleIconOpen"></i>
        <i class="fas fa-chevron-down" id="jctBubbleIconClose" style="display:none;"></i>
        <span class="jct-badge" id="jctBadge" style="display:none;">0</span>
    </button>

    <div class="jct-popup" id="jctPopup">

        <!-- LIST VIEW -->
        <div class="jct-list-view" id="jctListView">
            <div class="jct-header">
                <div class="jct-header-title"><i class="fas fa-comments"></i> Messages</div>
                <button class="jct-header-btn" id="jctExpandBtnList" title="Open full page"><i class="fas fa-up-right-and-down-left-from-center"></i></button>
            </div>
            <div class="jct-search">
                <i class="fas fa-search"></i>
                <input type="text" id="jctSearchInput" placeholder="Search members…">
            </div>
            <div class="jct-list" id="jctList">
                <div class="jct-center-msg">Loading…</div>
            </div>
        </div>

        <!-- THREAD VIEW -->
        <div class="jct-thread-view" id="jctThreadView">
            <div class="jct-header">
                <button class="jct-header-btn" id="jctBackBtn" title="Back"><i class="fas fa-arrow-left"></i></button>
                <div class="jct-header-avatar" id="jctThreadAvatar">?</div>
                <div class="jct-header-info">
                    <div class="jct-header-name-row">
                        <div class="jct-header-name" id="jctThreadName" data-real-name="">—</div>
                        <button class="jct-nick-btn" id="jctNickBtn" title="Set a nickname"><i class="fas fa-pen"></i></button>
                    </div>
                    <div class="jct-header-sub"><span class="jct-live-dot"></span> Member</div>
                </div>
                <button class="jct-header-btn" id="jctColorBtn" title="Chat color"><i class="fas fa-palette"></i></button>
                <button class="jct-header-btn" id="jctExpandBtnThread" title="Open full page"><i class="fas fa-up-right-and-down-left-from-center"></i></button>
            </div>
            <div class="jct-color-swatches" id="jctColorSwatches"></div>
            <div class="jct-bubbles" id="jctBubbles"></div>
            <div class="jct-staged" id="jctStaged" style="display:none;">
                <img id="jctStagedImg" src="" alt="Attachment preview">
                <button id="jctStagedRemove" title="Remove"><i class="fas fa-times"></i></button>
            </div>
            <div class="jct-picker" id="jctPicker">
                <div class="jct-picker-tabs">
                    <button type="button" class="jct-picker-tab active" id="jctTabEmoji">😀 Emoji</button>
                    <button type="button" class="jct-picker-tab" id="jctTabGif">GIF</button>
                </div>
                <div class="jct-emoji-panel" id="jctEmojiPanel"></div>
                <div class="jct-gif-panel" id="jctGifPanel" style="display:none;">
                    <div class="jct-gif-search-wrap" id="jctGifSearchWrap" style="display:none;">
                        <input type="text" id="jctGifSearchInput" class="jct-gif-search-input" placeholder="Search GIFs…" autocomplete="off">
                    </div>
                    <div class="jct-gif-grid" id="jctGifGrid"></div>
                </div>
            </div>
            <div class="jct-composer">
                <button class="jct-icon-btn" id="jctEmojiBtn" title="Emoji"><i class="far fa-face-smile"></i></button>
                <button class="jct-icon-btn" id="jctPhotoBtn" title="Photo"><i class="far fa-image"></i></button>
                <button class="jct-icon-btn jct-gif-btn" id="jctGifBtn" title="GIF">GIF</button>
                <input type="file" id="jctFileInput" accept="image/png,image/jpeg,image/webp" hidden>
                <input type="file" id="jctGifInput" accept="image/gif" hidden>
                <textarea id="jctInput" placeholder="Type a message…" rows="1" maxlength="2000"></textarea>
                <button class="jct-send-btn" id="jctSendBtn" title="Send"><i class="fas fa-paper-plane"></i></button>
            </div>
        </div>

    </div>
</div>

<style>
.jct-wrap { position: fixed; right: 22px; bottom: 22px; z-index: 2000; }

.jct-bubble {
    width: 58px; height: 58px; border-radius: 50%; border: none; cursor: pointer;
    background: linear-gradient(135deg, var(--red, #dc3545), #ff6b7a);
    color: #fff; font-size: 22px; box-shadow: 0 6px 20px rgba(220,53,69,.4), 0 2px 6px rgba(0,0,0,.15);
    display: flex; align-items: center; justify-content: center; position: relative;
    transition: transform .18s ease, box-shadow .18s ease;
}
.jct-bubble:hover { transform: translateY(-2px) scale(1.04); box-shadow: 0 10px 26px rgba(220,53,69,.48), 0 3px 8px rgba(0,0,0,.18); }
.jct-bubble:active { transform: scale(.96); }
.jct-badge {
    position: absolute; top: -4px; right: -4px; min-width: 22px; height: 22px; padding: 0 6px;
    background: #ffb020; color: #212529; border: 2px solid var(--bg, #f8f9fa); border-radius: 20px;
    font-size: 11px; font-weight: 800; display: flex; align-items: center; justify-content: center;
    animation: jct-pop .25s cubic-bezier(.34,1.56,.64,1);
}
@keyframes jct-pop { from { transform: scale(0); } to { transform: scale(1); } }

.jct-popup {
    position: absolute; right: 0; bottom: 72px; width: 360px; max-width: calc(100vw - 32px);
    height: 500px; max-height: calc(100vh - 140px);
    background: var(--surface, #fff); border-radius: 18px; overflow: hidden;
    box-shadow: 0 16px 48px rgba(0,0,0,.22), 0 4px 14px rgba(0,0,0,.12);
    display: flex; flex-direction: column;
    opacity: 0; transform: translateY(16px) scale(.96); pointer-events: none;
    transform-origin: bottom right;
    transition: opacity .18s ease, transform .2s cubic-bezier(.2,.8,.3,1.1);
}
.jct-wrap.open .jct-popup { opacity: 1; transform: translateY(0) scale(1); pointer-events: auto; }

.jct-list-view, .jct-thread-view { display: none; flex-direction: column; height: 100%; min-height: 0; }
.jct-list-view { display: flex; }
.jct-popup.thread-mode .jct-list-view { display: none; }
.jct-popup.thread-mode .jct-thread-view { display: flex; }

.jct-header {
    display: flex; align-items: center; gap: 10px; padding: 13px 14px;
    background: linear-gradient(135deg, var(--chat-accent, var(--red, #dc3545)), var(--chat-accent-dark, #c82333)); color: #fff; flex-shrink: 0;
}
.jct-header-title { font-size: 14px; font-weight: 700; flex: 1; display: flex; align-items: center; gap: 8px; }
.jct-header-avatar {
    width: 34px; height: 34px; border-radius: 50%; background: rgba(255,255,255,.22);
    display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; flex-shrink: 0;
    overflow: hidden;
}
.jct-header-info { flex: 1; min-width: 0; }
.jct-header-name-row { display: flex; align-items: center; gap: 5px; }
.jct-header-name { font-size: 13.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.jct-nick-btn { border: none; background: none; color: rgba(255,255,255,.7); font-size: 9.5px; cursor: pointer; padding: 2px; flex-shrink: 0; }
.jct-nick-btn:hover { color: #fff; }
.jct-nick-input {
    font-size: 13.5px; font-weight: 700; border: none; border-bottom: 1px solid rgba(255,255,255,.6);
    background: transparent; color: #fff; outline: none; width: 100%; padding: 0;
}
.jct-nick-input::placeholder { color: rgba(255,255,255,.6); }
.jct-header-sub { font-size: 11px; opacity: .85; display: flex; align-items: center; gap: 5px; }
.jct-color-swatches { display: none; align-items: center; gap: 8px; padding: 10px 14px; border-bottom: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jct-color-swatches.open { display: flex; }
.jct-color-swatch { width: 22px; height: 22px; border-radius: 50%; border: 2px solid transparent; cursor: pointer; padding: 0; }
.jct-color-swatch.active { border-color: var(--text, #212529); box-shadow: 0 0 0 1px var(--surface, #fff) inset; }
.jct-live-dot { width: 6px; height: 6px; border-radius: 50%; background: #4ade80; display: inline-block; animation: jct-blink 2s infinite; }
@keyframes jct-blink { 0%,100% { opacity: 1; } 50% { opacity: .3; } }
.jct-header-btn {
    width: 28px; height: 28px; border-radius: 8px; border: none; background: rgba(255,255,255,.16);
    color: #fff; cursor: pointer; font-size: 11px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    transition: background .15s;
}
.jct-header-btn:hover { background: rgba(255,255,255,.3); }

.jct-search { padding: 10px 12px; border-bottom: 1px solid var(--border, #e9ecef); position: relative; flex-shrink: 0; }
.jct-search i { position: absolute; left: 22px; top: 50%; transform: translateY(-50%); color: var(--text-muted, #6c757d); font-size: 11px; }
.jct-search input {
    width: 100%; padding: 7px 10px 7px 28px; border-radius: 20px; border: 1px solid var(--border, #e9ecef);
    background: var(--surface-2, #f3f4f6); color: var(--text, #212529); font-size: 12.5px; outline: none;
}
.jct-search input:focus { border-color: var(--red, #dc3545); }

.jct-list { flex: 1; overflow-y: auto; }
.jct-item { display: flex; align-items: center; gap: 10px; padding: 10px 13px; cursor: pointer; border-bottom: 1px solid var(--border, #e9ecef); transition: background .15s; }
.jct-item:hover { background: var(--surface-2, #f3f4f6); }
.jct-item-avatar { width: 36px; height: 36px; border-radius: 50%; flex-shrink: 0; background: linear-gradient(135deg,#dc3545,#ff6b7a); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 700; overflow: hidden; }
.jct-item-avatar img, .jct-header-avatar img { width: 100%; height: 100%; object-fit: cover; }
.jct-item-body { flex: 1; min-width: 0; }
.jct-item-top { display: flex; justify-content: space-between; align-items: baseline; gap: 6px; }
.jct-item-name { font-size: 12.5px; font-weight: 600; color: var(--text, #212529); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.jct-item-time { font-size: 10px; color: var(--text-muted, #6c757d); flex-shrink: 0; }
.jct-item-preview { font-size: 11.5px; color: var(--text-muted, #6c757d); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 1px; }
.jct-item.has-unread .jct-item-preview { color: var(--text, #212529); font-weight: 600; }
.jct-item-dot { min-width: 17px; height: 17px; border-radius: 20px; background: #dc3545; color: #fff; font-size: 9.5px; font-weight: 700; display: flex; align-items: center; justify-content: center; padding: 0 4px; }

.jct-center-msg { margin: auto; text-align: center; color: var(--text-muted, #6c757d); font-size: 12px; padding: 30px 20px; }

.jct-bubbles { flex: 1; overflow-y: auto; padding: 14px; display: flex; flex-direction: column; gap: 7px; background: var(--bg, #f8f9fa); min-height: 0; }
.jct-bubbles::-webkit-scrollbar { width: 5px; }
.jct-bubbles::-webkit-scrollbar-thumb { background: var(--border, #e9ecef); border-radius: 10px; }

.jct-row { display: flex; position: relative; }
.jct-row.mine { justify-content: flex-end; }
.jct-bubble-wrap { position: relative; }
.jct-bubble-el { max-width: 76%; padding: 8px 12px; border-radius: 15px; font-size: 13.5px; line-height: 1.45; white-space: pre-wrap; word-break: break-word; cursor: pointer; }
.jct-row.theirs .jct-bubble-el { background: var(--surface-2, #eef0f2); color: var(--text, #212529); border-bottom-left-radius: 4px; }
.jct-row.mine .jct-bubble-el { background: var(--chat-accent, var(--red, #dc3545)); color: #fff; border-bottom-right-radius: 4px; }
.jct-bubble-el.img-only { background: transparent !important; padding: 0; }
.jct-img { display: block; max-width: 100%; max-height: 220px; border-radius: 13px; cursor: zoom-in; box-shadow: 0 1px 4px rgba(0,0,0,.15); }
.jct-bubble-text.has-img { margin-top: 6px; }
.jct-quote { font-size: 11.5px; opacity: .75; border-left: 2px solid currentColor; padding-left: 7px; margin-bottom: 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 220px; }
.jct-quote i { font-size: 9px; }
.jct-file { display: flex; align-items: center; gap: 8px; min-width: 160px; max-width: 220px; color: inherit !important; text-decoration: none !important; font-weight: 600; }
.jct-file span { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.jct-file i:first-child { font-size: 18px; }
.jct-file i:last-child { font-size: 11px; opacity: .8; }
.jct-time { font-size: 9.5px; color: var(--text-light, #adb5bd); margin-top: 3px; }
.jct-seen { font-size: 9.5px; color: var(--text-light, #adb5bd); text-align: right; margin-top: 2px; }

.jct-reactions { display: flex; flex-wrap: wrap; gap: 3px; margin-top: 3px; }
.jct-row.mine .jct-reactions { justify-content: flex-end; }
.jct-reaction-pill {
    display: inline-flex; align-items: center; gap: 2px; border: 1px solid var(--border, #e9ecef);
    background: var(--surface, #fff); border-radius: 20px; padding: 1px 6px; font-size: 10.5px; cursor: pointer;
}
.jct-reaction-pill.mine { border-color: var(--chat-accent, var(--red, #dc3545)); background: color-mix(in srgb, var(--chat-accent, var(--red, #dc3545)) 12%, transparent); }

.jct-react-bar {
    display: none; position: absolute; top: -34px; background: var(--surface, #fff); border: 1px solid var(--border, #e9ecef);
    border-radius: 20px; padding: 3px 5px; gap: 2px; box-shadow: 0 4px 12px rgba(0,0,0,.15); z-index: 3;
}
.jct-row.theirs .jct-react-bar { left: 0; }
.jct-row.mine .jct-react-bar { right: 0; }
.jct-bubble-wrap:hover .jct-react-bar, .jct-bubble-wrap.show-react .jct-react-bar { display: flex; }
.jct-react-bar button { border: none; background: none; font-size: 15px; padding: 2px 4px; cursor: pointer; border-radius: 50%; line-height: 1; }
.jct-react-bar button:hover { background: var(--surface-2, #f3f4f6); transform: scale(1.15); }
.jct-row.mine .jct-time { text-align: right; }

.jct-staged { display: flex; align-items: center; gap: 8px; padding: 8px 14px; border-top: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jct-staged img { width: 44px; height: 44px; object-fit: cover; border-radius: 8px; }
.jct-staged button { margin-left: auto; width: 26px; height: 26px; border-radius: 50%; border: none; background: var(--surface-2, #f3f4f6); color: var(--text-muted, #6c757d); cursor: pointer; }
.jct-staged button:hover { background: #fee2e2; color: #dc3545; }

.jct-picker { display: none; flex-direction: column; border-top: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jct-picker.open { display: flex; }
.jct-picker-tabs { display: flex; gap: 4px; padding: 6px 10px 0; flex-shrink: 0; }
.jct-picker-tab { flex: 1; text-align: center; padding: 6px 0; border: none; background: none; font-size: 12px; font-weight: 700; color: var(--text-muted, #6c757d); cursor: pointer; border-bottom: 2px solid transparent; }
.jct-picker-tab.active { color: var(--chat-accent, var(--red, #dc3545)); border-bottom-color: var(--chat-accent, var(--red, #dc3545)); }
.jct-emoji-panel { padding: 0; }
.jct-emoji-panel emoji-picker {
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
.jct-gif-panel { display: flex; flex-direction: column; }
.jct-gif-search-wrap { padding: 8px 10px 0; }
.jct-gif-search-input {
    width: 100%; box-sizing: border-box; border: 1px solid var(--border, #e9ecef); border-radius: 20px;
    padding: 7px 12px; font-size: 12.5px; background: var(--surface-2, #f3f4f6); color: var(--text, #212529); outline: none;
}
.jct-gif-search-input:focus { border-color: var(--red, #dc3545); }
.jct-gif-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; padding: 8px 10px; max-height: 220px; overflow-y: auto; }
.jct-gif-tile { border: none; padding: 0; border-radius: 8px; overflow: hidden; cursor: pointer; aspect-ratio: 1; background: var(--surface-2, #f3f4f6); }
.jct-gif-tile img { width: 100%; height: 100%; object-fit: cover; display: block; }
.jct-gif-upload-tile {
    border: 1.5px dashed var(--border, #e9ecef); border-radius: 8px; aspect-ratio: 1; background: none; cursor: pointer;
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
    color: var(--text-muted, #6c757d); font-size: 10px; font-weight: 600;
}
.jct-gif-upload-tile:hover { border-color: var(--red, #dc3545); color: var(--red, #dc3545); }
.jct-gif-upload-tile i { font-size: 14px; }
.jct-gif-empty, .jct-gif-loading { grid-column: 1 / -1; text-align: center; color: var(--text-muted, #6c757d); font-size: 11.5px; padding: 16px 6px; }

.jct-composer { display: flex; align-items: flex-end; gap: 4px; padding: 10px 12px; border-top: 1px solid var(--border, #e9ecef); flex-shrink: 0; }
.jct-icon-btn { width: 32px; height: 32px; border-radius: 50%; border: none; background: transparent; color: var(--text-muted, #6c757d); cursor: pointer; font-size: 15px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: background .15s, color .15s; }
.jct-icon-btn:hover { background: var(--red-soft, #fff1f0); color: var(--red, #dc3545); }
.jct-icon-btn.active { background: var(--red-soft, #fff1f0); color: var(--red, #dc3545); }
.jct-gif-btn { width: auto; padding: 0 6px; border-radius: 8px; font-size: 10px; font-weight: 800; letter-spacing: .03em; border: 1.5px solid var(--text-muted, #6c757d); }
.jct-gif-btn:hover { border-color: var(--red, #dc3545); }
.jct-composer textarea { flex: 1; resize: none; border: 1px solid var(--border, #e9ecef); border-radius: 18px; padding: 8px 14px; font-size: 13px; font-family: inherit; max-height: 90px; background: var(--surface-2, #f3f4f6); color: var(--text, #212529); outline: none; }
.jct-composer textarea:focus { border-color: var(--chat-accent, var(--red, #dc3545)); background: var(--surface, #fff); }
.jct-send-btn { width: 34px; height: 34px; border-radius: 50%; border: none; background: var(--chat-accent, var(--red, #dc3545)); color: #fff; cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 13px; transition: background .15s, transform .1s; }
.jct-send-btn:hover { background: var(--chat-accent-dark, var(--red-dark, #c82333)); }
.jct-send-btn:active { transform: scale(.92); }
.jct-send-btn:disabled { background: #e9ecef; cursor: default; }

[data-theme="dark"] .jct-bubbles { background: var(--bg, #18181c); }
[data-theme="dark"] .jct-row.theirs .jct-bubble-el { background: var(--surface-2, #28282f); }
[data-theme="dark"] .jct-composer textarea { background: var(--surface-2, #28282f); }
[data-theme="dark"] .jct-search input { background: var(--surface-2, #28282f); }
[data-theme="dark"] .jct-badge { border-color: var(--bg, #18181c); }

@media (max-width: 520px) {
    .jct-wrap { right: 14px; bottom: 14px; }
    .jct-bubble { width: 52px; height: 52px; font-size: 20px; }
    .jct-popup { width: calc(100vw - 20px); height: calc(100vh - 110px); right: -8px; bottom: 64px; }
}
</style>

<script>
(function() {
    var MY_UID = <?= (int)$user_id ?>;
    var GIPHY_ENABLED = <?= GIPHY_API_KEY !== '' ? 'true' : 'false' ?>;
    var conversations = [];
    var activeMemberId = null;
    var lastMessageId = 0;
    var allMessages = [];
    var isOpen = false;
    var opened = false;
    var searchTerm = '';
    var stagedFile = null;
    var listPollTimer = null;
    var threadPollTimer = null;
    var badgePollTimer = null;


    function esc(s) {
        return (s == null ? '' : String(s)).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function initials(name) {
        return (name || '?').split(' ').map(function(w){ return w[0]; }).slice(0,2).join('').toUpperCase();
    }
    function avatarHtml(name, photoUrl) {
        return photoUrl ? '<img src="' + esc(photoUrl) + '" alt="">' : initials(name);
    }
    function timeAgoShort(iso) {
        var diff = (Date.now() - new Date(iso.replace(' ','T')).getTime()) / 1000;
        if (diff < 60) return 'now';
        if (diff < 3600) return Math.floor(diff/60) + 'm';
        if (diff < 86400) return Math.floor(diff/3600) + 'h';
        if (diff < 604800) return Math.floor(diff/86400) + 'd';
        var d = new Date(iso.replace(' ','T'));
        return (d.getMonth()+1) + '/' + d.getDate();
    }

    var wrap    = document.getElementById('jctWrap');
    var popup   = document.getElementById('jctPopup');
    var badge   = document.getElementById('jctBadge');
    var input   = document.getElementById('jctInput');
    var bubbles = document.getElementById('jctBubbles');

    // ── Custom chat color (per member) ──────────────────────────────
    var COLOR_MAP = {
        red:    { base: '#dc3545', dark: '#c82333' },
        blue:   { base: '#2563eb', dark: '#1d4ed8' },
        purple: { base: '#7c3aed', dark: '#6d28d9' },
        green:  { base: '#16a34a', dark: '#15803d' },
        orange: { base: '#ea580c', dark: '#c2410c' },
        pink:   { base: '#db2777', dark: '#be185d' },
        teal:   { base: '#0d9488', dark: '#0f766e' }
    };

    function applyColor(colorKey) {
        var key = COLOR_MAP[colorKey] ? colorKey : 'red';
        var c = COLOR_MAP[key];
        popup.style.setProperty('--chat-accent', c.base);
        popup.style.setProperty('--chat-accent-dark', c.dark);
        document.querySelectorAll('.jct-color-swatch').forEach(function(sw) {
            sw.classList.toggle('active', sw.dataset.color === key);
        });
    }
    function resetColor() {
        popup.style.removeProperty('--chat-accent');
        popup.style.removeProperty('--chat-accent-dark');
    }

    var swatchesEl = document.getElementById('jctColorSwatches');
    swatchesEl.innerHTML = Object.keys(COLOR_MAP).map(function(key) {
        return '<button type="button" class="jct-color-swatch" data-color="' + key + '" style="background:' + COLOR_MAP[key].base + '" title="' + key + '"></button>';
    }).join('');
    swatchesEl.addEventListener('click', function(e) {
        var sw = e.target.closest('.jct-color-swatch');
        if (!sw || !activeMemberId) return;
        applyColor(sw.dataset.color);
        var fd = new FormData();
        fd.append('action', 'set_color');
        fd.append('member_id', activeMemberId);
        fd.append('color', sw.dataset.color);
        fetch('messages.php', { method: 'POST', body: fd }).catch(function(){});
    });
    document.getElementById('jctColorBtn').addEventListener('click', function() {
        swatchesEl.classList.toggle('open');
    });

    // ── Nickname (client-side only, localStorage, per member) ───────
    // Shared key format (jc_nickname_member_*) so this widget and the full
    // trainer/messages.php inbox — which edit the same "my nickname for this
    // member" concept — read/write the identical localStorage entry instead
    // of drifting out of sync with each other.
    var headerNameEl = document.getElementById('jctThreadName');
    function nickKey(memberId) { return 'jc_nickname_member_' + memberId; }
    function getNickname(memberId) {
        try { return localStorage.getItem(nickKey(memberId)); } catch (e) { return null; }
    }
    function loadNickname(memberId, realName) {
        headerNameEl.dataset.realName = realName;
        headerNameEl.textContent = getNickname(memberId) || realName;
    }
    window.addEventListener('storage', function(e) {
        if (activeMemberId && e.key === nickKey(activeMemberId)) {
            loadNickname(activeMemberId, headerNameEl.dataset.realName);
        }
        if (e.key && e.key.indexOf('jc_nickname_member_') === 0) renderList();
    });
    document.getElementById('jctNickBtn').addEventListener('click', function() {
        if (!activeMemberId) return;
        var current = headerNameEl.textContent;
        var input2 = document.createElement('input');
        input2.type = 'text';
        input2.className = 'jct-nick-input';
        input2.maxLength = 30;
        input2.value = current === headerNameEl.dataset.realName ? '' : current;
        input2.placeholder = headerNameEl.dataset.realName;
        headerNameEl.replaceWith(input2);
        input2.focus();
        function save() {
            var val = input2.value.trim();
            try {
                if (val) localStorage.setItem(nickKey(activeMemberId), val);
                else localStorage.removeItem(nickKey(activeMemberId));
            } catch (e) {}
            input2.replaceWith(headerNameEl);
            loadNickname(activeMemberId, headerNameEl.dataset.realName);
            renderList();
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
        document.getElementById('jctEmojiPanel').appendChild(emojiEl);
    }

    var picker = document.getElementById('jctPicker');
    var gifsLoaded = false;

    function openPicker(tab) {
        var alreadyOnTab = picker.classList.contains('open') && picker.dataset.tab === tab;
        document.getElementById('jctEmojiBtn').classList.remove('active');
        document.getElementById('jctGifBtn').classList.remove('active');
        if (alreadyOnTab) { picker.classList.remove('open'); return; }
        picker.classList.add('open');
        picker.dataset.tab = tab;
        document.getElementById('jctEmojiPanel').style.display = tab === 'emoji' ? 'block' : 'none';
        document.getElementById('jctGifPanel').style.display = tab === 'gif' ? 'flex' : 'none';
        if (tab === 'emoji') buildEmojiPicker();
        document.getElementById('jctTabEmoji').classList.toggle('active', tab === 'emoji');
        document.getElementById('jctTabGif').classList.toggle('active', tab === 'gif');
        document.getElementById(tab === 'emoji' ? 'jctEmojiBtn' : 'jctGifBtn').classList.add('active');
        if (tab === 'gif' && !gifsLoaded) loadGifs();
    }
    function closePicker() { picker.classList.remove('open'); }

    document.getElementById('jctEmojiBtn').addEventListener('click', function() { openPicker('emoji'); });
    document.getElementById('jctGifBtn').addEventListener('click', function() { openPicker('gif'); });
    document.getElementById('jctTabEmoji').addEventListener('click', function() { openPicker('emoji'); });
    document.getElementById('jctTabGif').addEventListener('click', function() { openPicker('gif'); });

    var gifSearchDebounce = null;

    function loadGifs() {
        gifsLoaded = true;
        if (GIPHY_ENABLED) {
            document.getElementById('jctGifSearchWrap').style.display = 'block';
            document.getElementById('jctGifGrid').innerHTML = '<div class="jct-gif-empty">Type to search GIFs…</div>';
            document.getElementById('jctGifSearchInput').addEventListener('input', function(e) {
                clearTimeout(gifSearchDebounce);
                var q = e.target.value.trim();
                if (!q) { document.getElementById('jctGifGrid').innerHTML = '<div class="jct-gif-empty">Type to search GIFs…</div>'; return; }
                gifSearchDebounce = setTimeout(function() { searchGiphyGifs(q); }, 400);
            });
            return;
        }
        loadSharedGifs();
    }

    // Fallback (no GIPHY_API_KEY configured): reuse GIFs already shared in
    // chat before, same as the picker behaved before GIPHY search existed.
    function loadSharedGifs() {
        var grid = document.getElementById('jctGifGrid');
        grid.innerHTML = '<div class="jct-gif-loading">Loading…</div>';
        fetch('messages.php?action=list_gifs')
            .then(function(r){ return r.json(); })
            .then(function(data) {
                var gifs = (data.success && data.gifs) ? data.gifs : [];
                var tiles = '<button type="button" class="jct-gif-upload-tile" id="jctGifUploadTile"><i class="fas fa-plus"></i><span>Add GIF</span></button>' +
                    gifs.map(function(url) {
                        return '<button type="button" class="jct-gif-tile" data-url="' + esc(url) + '"><img src="' + esc(url) + '" loading="lazy" alt=""></button>';
                    }).join('');
                grid.innerHTML = tiles;
                if (!gifs.length) grid.insertAdjacentHTML('beforeend', '<div class="jct-gif-empty">No GIFs shared yet — be the first!</div>');
                document.getElementById('jctGifUploadTile').addEventListener('click', function() { gifInput.click(); });
                grid.querySelectorAll('.jct-gif-tile').forEach(function(tile) {
                    tile.addEventListener('click', function() { sendExistingGif(tile.dataset.url); });
                });
            })
            .catch(function() { grid.innerHTML = '<div class="jct-gif-empty">Could not load GIFs.</div>'; });
    }

    function searchGiphyGifs(query) {
        var grid = document.getElementById('jctGifGrid');
        grid.innerHTML = '<div class="jct-gif-loading">Loading…</div>';
        fetch('messages.php?action=gif_search&q=' + encodeURIComponent(query))
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (!data.success) { loadSharedGifs(); return; }
                var gifs = data.gifs || [];
                var tiles = '<button type="button" class="jct-gif-upload-tile" id="jctGifUploadTile"><i class="fas fa-plus"></i><span>Add GIF</span></button>' +
                    gifs.map(function(g) {
                        return '<button type="button" class="jct-gif-tile" data-url="' + esc(g.url) + '"><img src="' + esc(g.preview) + '" loading="lazy" alt=""></button>';
                    }).join('');
                grid.innerHTML = tiles;
                if (!gifs.length) grid.insertAdjacentHTML('beforeend', '<div class="jct-gif-empty">No GIFs found.</div>');
                document.getElementById('jctGifUploadTile').addEventListener('click', function() { gifInput.click(); });
                grid.querySelectorAll('.jct-gif-tile').forEach(function(tile) {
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
        if (!activeMemberId) return;
        closePicker();
        var fd = new FormData();
        fd.append('action', 'send');
        fd.append('member_id', activeMemberId);
        Object.keys(extraFields).forEach(function(k) { fd.append(k, extraFields[k]); });
        fetch('messages.php', { method: 'POST', body: fd })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (data.success) {
                    allMessages.push(data.message);
                    renderBubbles();
                    lastMessageId = data.message.message_id;
                    var conv = conversations.find(function(c){ return String(c.member_id) === String(activeMemberId); });
                    if (conv) { conv.last_body = data.message.body; conv.last_attachment = data.message.attachment_url; conv.last_kind = data.message.attachment_kind; conv.last_attachment_name = data.message.attachment_name; conv.last_at = data.message.created_at; conv.last_sender = MY_UID; }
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
            document.getElementById('jctStagedImg').src = ev.target.result;
            document.getElementById('jctStaged').style.display = 'flex';
        };
        reader.readAsDataURL(f);
    }
    var fileInput = document.getElementById('jctFileInput');
    var gifInput  = document.getElementById('jctGifInput');
    document.getElementById('jctPhotoBtn').addEventListener('click', function() { fileInput.click(); });
    // jctGifBtn opens the GIF tab of the picker (handled above); the
    // "+ Add GIF" tile inside that tab is what triggers gifInput.click().
    fileInput.addEventListener('change', function() { stageFile(fileInput.files[0]); });
    gifInput.addEventListener('change', function() { closePicker(); stageFile(gifInput.files[0]); });
    document.getElementById('jctStagedRemove').addEventListener('click', function() {
        stagedFile = null;
        fileInput.value = '';
        gifInput.value = '';
        document.getElementById('jctStaged').style.display = 'none';
    });

    // ── Bubble open/close ────────────────────────────────────────
    window.jctToggle = function() {
        isOpen = !isOpen;
        wrap.classList.toggle('open', isOpen);
        document.getElementById('jctBubbleIconOpen').style.display  = isOpen ? 'none' : '';
        document.getElementById('jctBubbleIconClose').style.display = isOpen ? '' : 'none';
        clearInterval(badgePollTimer);
        if (isOpen) {
            if (!opened) { opened = true; loadList(); }
            listPollTimer = setInterval(refreshList, 10000);
        } else {
            clearInterval(listPollTimer);
            clearInterval(threadPollTimer);
            badgePollTimer = setInterval(pollUnreadOnly, 20000);
        }
    };
    document.addEventListener('click', function(e) {
        if (isOpen && !wrap.contains(e.target)) window.jctToggle();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && isOpen) window.jctToggle();
    });

    document.getElementById('jctExpandBtnList').addEventListener('click', function() { goFullPage(''); });
    document.getElementById('jctExpandBtnThread').addEventListener('click', function() {
        goFullPage(activeMemberId ? '?member_id=' + activeMemberId : '');
    });
    function goFullPage(qs) {
        isOpen = false;
        wrap.classList.remove('open');
        var url = 'messages.php' + (qs || '');
        if (typeof loadContent === 'function') loadContent(url, 'Messages');
        else window.location.href = url;
    }

    // ── List view ────────────────────────────────────────────────
    document.getElementById('jctSearchInput').addEventListener('input', function() {
        searchTerm = this.value;
        renderList();
    });

    function renderList() {
        var listEl = document.getElementById('jctList');
        // Archived chats (trainer/messages.php) stay out of the bubble list
        // unless searched for; a new member message un-archives them.
        var filtered = conversations.filter(function(c) {
            if (!searchTerm) return !+c.is_archived;
            return c.member_name.toLowerCase().indexOf(searchTerm.toLowerCase()) !== -1;
        });
        if (!filtered.length) {
            listEl.innerHTML = '<div class="jct-center-msg">' + (conversations.length ? 'No members found.' : 'No members assigned yet.') + '</div>';
            return;
        }
        listEl.innerHTML = filtered.map(function(c) {
            var unread = parseInt(c.unread_count, 10) || 0;
            var body = c.last_body || (!c.last_attachment ? ''
                     : c.last_kind === 'file' ? '📎 ' + (c.last_attachment_name || 'File')
                     : c.last_kind === 'gif' ? 'GIF' : '📷 Photo');
            var preview = body ? ((parseInt(c.last_sender,10) === MY_UID ? 'You: ' : '') + body) : 'No messages yet — say hi!';
            var displayName = getNickname(c.member_id) || c.member_name;
            return '<div class="jct-item' + (unread > 0 ? ' has-unread' : '') + '" data-member-id="' + c.member_id + '" data-member-name="' + esc(c.member_name) + '">' +
                     '<div class="jct-item-avatar">' + avatarHtml(c.member_name, c.photo_url) + '</div>' +
                     '<div class="jct-item-body">' +
                       '<div class="jct-item-top"><span class="jct-item-name">' + esc(displayName) + '</span><span class="jct-item-time">' + (c.last_at ? timeAgoShort(c.last_at) : '') + '</span></div>' +
                       '<div class="jct-item-preview">' + esc(preview.length > 40 ? preview.slice(0,40) + '…' : preview) + '</div>' +
                     '</div>' +
                     (unread > 0 ? '<div class="jct-item-dot">' + (unread > 9 ? '9+' : unread) + '</div>' : '') +
                   '</div>';
        }).join('');
    }
    document.getElementById('jctList').addEventListener('click', function(e) {
        var item = e.target.closest('.jct-item');
        if (!item) return;
        var memberId = parseInt(item.dataset.memberId, 10);
        var conv = conversations.find(function(c){ return String(c.member_id) === String(memberId); });
        openThread(memberId, item.dataset.memberName, conv ? conv.photo_url : null);
    });

    function loadList() {
        document.getElementById('jctList').innerHTML = '<div class="jct-center-msg">Loading…</div>';
        fetch('messages.php?action=list_conversations')
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (!data.success) return;
                conversations = data.conversations;
                renderList();
                updateBadgeFromList();
            }).catch(function() {
                document.getElementById('jctList').innerHTML = '<div class="jct-center-msg">Could not load messages. Retrying…</div>';
            });
    }
    function refreshList() {
        fetch('messages.php?action=list_conversations')
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (!data.success) return;
                conversations = data.conversations;
                if (!popup.classList.contains('thread-mode')) renderList();
                updateBadgeFromList();
            }).catch(function(){});
    }
    function updateBadgeFromList() {
        var total = conversations.reduce(function(sum, c) { return sum + (parseInt(c.unread_count, 10) || 0); }, 0);
        updateBadge(total);
    }

    // ── Thread view ──────────────────────────────────────────────
    document.getElementById('jctBackBtn').addEventListener('click', function() {
        popup.classList.remove('thread-mode');
        clearInterval(threadPollTimer);
        activeMemberId = null;
        resetColor();
        refreshList();
    });

    function openThread(memberId, memberName, photoUrl) {
        activeMemberId = memberId;
        lastMessageId = 0;
        allMessages = [];
        popup.classList.add('thread-mode');
        loadNickname(memberId, memberName);
        document.getElementById('jctThreadAvatar').innerHTML = avatarHtml(memberName, photoUrl);
        bubbles.innerHTML = '<div class="jct-center-msg">Loading…</div>';
        resetColor();
        closePicker();
        clearInterval(threadPollTimer);

        fetch('messages.php?action=get_messages&member_id=' + memberId)
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (!data.success) {
                    bubbles.innerHTML = '<div class="jct-center-msg">' + esc(data.message || 'Could not load this conversation.') + '</div>';
                    threadPollTimer = setInterval(pollThread, 3500);
                    return;
                }
                document.getElementById('jctThreadAvatar').innerHTML = avatarHtml(memberName, data.member_photo_url);
                applyColor(data.color);
                allMessages = data.messages;
                renderBubbles();
                if (data.messages.length) lastMessageId = data.messages[data.messages.length - 1].message_id;
                var conv = conversations.find(function(c){ return String(c.member_id) === String(memberId); });
                if (conv) conv.unread_count = 0;
                updateBadgeFromList();
                threadPollTimer = setInterval(pollThread, 3500);
            })
            .catch(function() {
                bubbles.innerHTML = '<div class="jct-center-msg">Could not load this conversation. Retrying…</div>';
                threadPollTimer = setInterval(pollThread, 3500);
            });
    }
    window.jctOpenThread = openThread;

    function pollThread() {
        if (!activeMemberId) return;
        fetch('messages.php?action=get_messages&member_id=' + activeMemberId + '&after_id=' + lastMessageId)
            .then(function(r){ return r.json(); })
            .then(function(data) {
                if (data.success) {
                    if (data.messages.length) {
                        allMessages = allMessages.concat(data.messages);
                        lastMessageId = data.messages[data.messages.length - 1].message_id;
                    }
                    if (allMessages.length) renderBubbles();
                }
            }).catch(function(){});
    }

    var QUICK_REACTIONS = ['👍','❤️','😂','😮','😢','🙏'];

    function renderBubbles() {
        var lastMineIndex = -1;
        allMessages.forEach(function(m, i) { if (parseInt(m.sender_user_id, 10) === MY_UID) lastMineIndex = i; });

        var html = allMessages.map(function(m, idx) {
            var mine = parseInt(m.sender_user_id, 10) === MY_UID;
            // Documents and reply quotes come from the full Messages page
            // (see includes/chat_helpers.php for attachment_kind/reply_to).
            var isFile = m.attachment_kind === 'file';
            var imgOnly = m.attachment_url && !isFile && !m.body;
            var inner = '';
            if (m.reply_to) inner += '<div class="jct-quote"><i class="fas fa-reply"></i> ' + esc(m.reply_to.text || 'Message') + '</div>';
            if (isFile) {
                inner += '<a class="jct-file" href="' + esc(m.attachment_url) + '" download="' + esc(m.attachment_name || '') + '">' +
                           '<i class="fas fa-file-lines"></i><span>' + esc(m.attachment_name || 'File') + '</span><i class="fas fa-arrow-down"></i></a>';
            } else if (m.attachment_url) {
                inner += '<img class="jct-img" src="' + esc(m.attachment_url) + '" loading="lazy" onclick="window.open(this.src,\'_blank\')">';
            }
            if (m.body) inner += '<div class="jct-bubble-text' + (m.attachment_url ? ' has-img' : '') + '">' + esc(m.body) + '</div>';
            var t = new Date(m.created_at.replace(' ','T'));
            var timeStr = t.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});

            var reactBar = '<div class="jct-react-bar">' + QUICK_REACTIONS.map(function(e) {
                return '<button type="button" data-emoji="' + e + '">' + e + '</button>';
            }).join('') + '</div>';

            var reactionsHtml = '';
            if (m.reactions && m.reactions.length) {
                reactionsHtml = '<div class="jct-reactions">' + m.reactions.map(function(r) {
                    return '<span class="jct-reaction-pill' + (r.reacted ? ' mine' : '') + '" data-emoji="' + r.emoji + '">' + r.emoji + ' ' + r.count + '</span>';
                }).join('') + '</div>';
            }

            var seenHtml = '';
            if (mine && idx === lastMineIndex && parseInt(m.is_read, 10) === 1) {
                var rt = m.read_at ? new Date(m.read_at.replace(' ','T')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '';
                seenHtml = '<div class="jct-seen">Seen' + (rt ? ' ' + rt : '') + '</div>';
            }

            return '<div class="jct-row ' + (mine ? 'mine' : 'theirs') + '" data-message-id="' + m.message_id + '">' +
                     '<div class="jct-bubble-wrap">' +
                       reactBar +
                       '<div class="jct-bubble-el' + (imgOnly ? ' img-only' : '') + '">' + inner + '</div>' +
                       '<div class="jct-time">' + timeStr + '</div>' +
                       reactionsHtml +
                       seenHtml +
                     '</div>' +
                   '</div>';
        }).join('');
        bubbles.innerHTML = html || '<div class="jct-center-msg">No messages yet — say hi!</div>';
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
        fetch('messages.php', { method: 'POST', body: fd }).catch(function(){});
    }
    function sendUnreact(messageId) {
        localSetReaction(messageId, null, false);
        var fd = new FormData();
        fd.append('action', 'unreact');
        fd.append('message_id', messageId);
        fetch('messages.php', { method: 'POST', body: fd }).catch(function(){});
    }

    bubbles.addEventListener('click', function(e) {
        var reactBtn = e.target.closest('.jct-react-bar button');
        if (reactBtn) {
            e.stopPropagation();
            var row = reactBtn.closest('.jct-row');
            sendReact(row.dataset.messageId, reactBtn.dataset.emoji);
            row.querySelector('.jct-bubble-wrap').classList.remove('show-react');
            return;
        }
        var pill = e.target.closest('.jct-reaction-pill');
        if (pill) {
            e.stopPropagation();
            var row2 = pill.closest('.jct-row');
            if (pill.classList.contains('mine')) sendUnreact(row2.dataset.messageId);
            else sendReact(row2.dataset.messageId, pill.dataset.emoji);
            return;
        }
        var bubbleEl = e.target.closest('.jct-bubble-el');
        if (bubbleEl && !e.target.closest('img, a')) {
            var wrap2 = bubbleEl.closest('.jct-bubble-wrap');
            document.querySelectorAll('.jct-bubble-wrap.show-react').forEach(function(w) { if (w !== wrap2) w.classList.remove('show-react'); });
            wrap2.classList.toggle('show-react');
        }
    });

    // ── Badge ────────────────────────────────────────────────────
    function updateBadge(count) {
        if (count > 0) { badge.textContent = count > 9 ? '9+' : count; badge.style.display = 'flex'; }
        else { badge.style.display = 'none'; }
        var sb = document.querySelector('#sbMsgBadge');
        if (sb) {
            if (count > 0) { sb.textContent = count > 9 ? '9+' : count; sb.style.display = ''; }
            else { sb.style.display = 'none'; }
        }
    }
    // messages.php (the full inbox) pushes fresh totals here, so the badge
    // doesn't lag up to a poll interval behind a thread the trainer just read.
    window.jctUpdateBadge = updateBadge;
    function pollUnreadOnly() {
        fetch('messages.php?action=poll_unread')
            .then(function(r){ return r.json(); })
            .then(function(data) { if (data && typeof data.unread_count !== 'undefined') updateBadge(parseInt(data.unread_count, 10) || 0); })
            .catch(function(){});
    }

    // ── Send ─────────────────────────────────────────────────────
    var sendBtn = document.getElementById('jctSendBtn');
    sendBtn.addEventListener('click', send);
    function send() {
        var text = input.value.trim();
        if ((!text && !stagedFile) || !activeMemberId) return;

        var fd = new FormData();
        fd.append('action', 'send');
        fd.append('member_id', activeMemberId);
        if (text) fd.append('body', text);
        if (stagedFile) fd.append('photo', stagedFile);

        sendBtn.disabled = true;
        input.value = ''; autoGrow(input);
        stagedFile = null; fileInput.value = ''; gifInput.value = '';
        document.getElementById('jctStaged').style.display = 'none';
        closePicker();

        fetch('messages.php', { method: 'POST', body: fd })
            .then(function(r){ return r.json(); })
            .then(function(data) {
                sendBtn.disabled = false;
                if (data.success) {
                    allMessages.push(data.message);
                    renderBubbles();
                    lastMessageId = data.message.message_id;
                    var conv = conversations.find(function(c){ return String(c.member_id) === String(activeMemberId); });
                    if (conv) { conv.last_body = data.message.body; conv.last_attachment = data.message.attachment_url; conv.last_kind = data.message.attachment_kind; conv.last_attachment_name = data.message.attachment_name; conv.last_at = data.message.created_at; conv.last_sender = MY_UID; }
                } else if (typeof showToast === 'function') {
                    showToast(data.message || 'Failed to send', 'error');
                }
            })
            .catch(function() { sendBtn.disabled = false; });
    }

    // Kick off badge polling immediately (popup closed state).
    pollUnreadOnly();
    badgePollTimer = setInterval(pollUnreadOnly, 20000);
})();
</script>
