<?php
// ============================================
// MEMBER — the gym's replies to my weekly check-in (a sheet over the dashboard)
// Included by member/dashboard.php next to gym_sentiment_widget.php. Renders
// nothing visible until window.jcFeedbackThread(id) opens it — from the
// "View reply" button in Notifications, the bell, or an email link
// (dashboard.php?feedback=ID). Data + actions: gym_feedback_thread.php.
//
// Staff never see who wrote the check-in (includes/gym_feedback.php); the
// sheet says so, so members keep giving honest feedback. A member can answer
// once the team has replied, or mark the conversation solved.
// ============================================
?>
<!-- Gym feedback replies -->
<div id="fbSheet" class="fb-overlay" hidden data-csrf="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <div class="fb-box" role="dialog" aria-modal="true" aria-labelledby="fbTitle" tabindex="-1">
        <div class="fb-head">
            <div class="fb-head-text">
                <div class="fb-eyebrow">Your weekly check-in</div>
                <h3 class="fb-title" id="fbTitle">Your feedback</h3>
            </div>
            <button type="button" class="fb-close" data-fb-act="close" aria-label="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="fb-scroll" id="fbScroll"></div>
        <div class="fb-compose" id="fbCompose" hidden>
            <textarea class="fb-text" id="fbText" rows="2" maxlength="1000" placeholder="Write a reply…" aria-label="Your reply"></textarea>
            <div class="fb-compose-row">
                <button type="button" class="fb-link" data-fb-act="resolve" id="fbResolve"><i class="fas fa-circle-check" aria-hidden="true"></i>This solved it</button>
                <span class="fb-count" id="fbCount" aria-live="polite"></span>
                <button type="button" class="fb-send" data-fb-act="send" id="fbSend"><i class="fas fa-paper-plane" aria-hidden="true"></i><span>Send</span></button>
            </div>
        </div>
        <div class="fb-msg" id="fbMsg" role="status" aria-live="polite"></div>
        <p class="fb-privacy"><i class="fas fa-user-secret" aria-hidden="true"></i>Staff see your feedback and your replies without your name.</p>
    </div>
</div>

<style>
/* ── Gym feedback replies (namespaced fb-) — same look as the weekly check-in (gs-) ── */
.fb-overlay {
    position: fixed; inset: 0; z-index: 10060;
    display: grid; place-items: center; padding: 16px;
    background: rgba(12,12,16,.5);
    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
    opacity: 0; transition: opacity .2s ease;
}
.fb-overlay[hidden] { display: none; }
.fb-overlay.open { opacity: 1; }
.fb-box {
    display: flex; flex-direction: column;
    width: min(520px, 100%); max-height: calc(100dvh - 32px);
    background: var(--surface, #fff); color: var(--text, #212529);
    border-radius: 22px; box-shadow: 0 30px 80px rgba(0,0,0,.35); overflow: hidden;
    transform: translateY(12px) scale(.98); transition: transform .26s cubic-bezier(.2,.9,.3,1.15);
}
.fb-overlay.open .fb-box { transform: none; }
.fb-box:focus { outline: none; }
.fb-head { flex: none; display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 20px 22px 14px; border-bottom: 1px solid var(--border, #e9ecef); }
.fb-eyebrow {
    display: inline-flex; align-items: center; gap: 6px;
    font-size: 10.5px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase;
    color: var(--jc-brand-text, var(--red, #dc3545));
}
.fb-eyebrow::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--red, #dc3545); }
.fb-title { font-size: 19px; font-weight: 800; letter-spacing: -.01em; line-height: 1.25; margin: 5px 0 0; color: var(--text, #212529); }
.fb-close {
    width: 34px; height: 34px; border-radius: 10px; border: none; flex-shrink: 0; cursor: pointer;
    display: grid; place-items: center;
    background: var(--surface-2, #f3f4f6); color: var(--text-muted, #6c757d);
}
.fb-close:hover { background: var(--surface-3, #efeff2); color: var(--text, #212529); }
.fb-close:focus-visible, .fb-send:focus-visible, .fb-link:focus-visible { outline: 2px solid var(--red, #dc3545); outline-offset: 2px; }

.fb-scroll { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; padding: 16px 22px; display: flex; flex-direction: column; gap: 14px; }
.fb-loading, .fb-error { padding: 28px 8px; text-align: center; font-size: 13.5px; color: var(--text-muted, #6c757d); }
.fb-error { color: var(--red, #dc3545); }

.fb-card { padding: 14px 16px; border-radius: 16px; background: var(--surface-2, #f6f7f9); border: 1px solid var(--border, #e9ecef); }
.fb-card-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.fb-stars { color: #f59e0b; letter-spacing: 2px; font-size: 16px; }
.fb-stars s { color: var(--border-strong, #d0d0d8); text-decoration: none; }
.fb-when { font-size: 12px; color: var(--text-muted, #6c757d); }
.fb-comment { margin: 10px 0 0; font-size: 14px; line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; color: var(--text, #212529); }
.fb-comment.is-empty { color: var(--text-muted, #6c757d); font-style: italic; }
.fb-sugg { margin: 8px 0 0; font-size: 13px; line-height: 1.5; color: var(--text-muted, #6c757d); white-space: pre-wrap; overflow-wrap: anywhere; }
.fb-sugg b { color: var(--text, #212529); font-weight: 600; }
.fb-cats { margin-top: 10px; font-size: 12.5px; }
.fb-cats summary { cursor: pointer; font-weight: 600; color: var(--text-muted, #6c757d); }
.fb-cats-list { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px 16px; margin-top: 8px; }
.fb-cat { display: flex; justify-content: space-between; gap: 8px; color: var(--text, #212529); }
.fb-cat b { color: #f59e0b; font-weight: 700; font-variant-numeric: tabular-nums; }

.fb-thread { display: flex; flex-direction: column; gap: 12px; }
.fb-day { display: flex; align-items: center; gap: 12px; font-size: 11.5px; color: var(--text-muted, #6c757d); }
.fb-day::before, .fb-day::after { content: ''; flex: 1; height: 1px; background: var(--border, #e9ecef); }
.fb-row { display: flex; align-items: flex-end; gap: 8px; max-width: 88%; }
.fb-row--in { align-self: flex-start; }
.fb-row--out { align-self: flex-end; flex-direction: row-reverse; }
.fb-av {
    flex: none; width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center;
    background: var(--red, #dc3545); color: #fff; font-size: 10.5px; font-weight: 800; letter-spacing: .02em;
}
.fb-bubble { padding: 10px 14px; border-radius: 16px; font-size: 14px; line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; }
.fb-row--in .fb-bubble { background: var(--surface-2, #f3f4f6); color: var(--text, #212529); border-bottom-left-radius: 5px; }
.fb-row--out .fb-bubble { background: var(--red-soft, #fff1f2); color: var(--text, #212529); border-bottom-right-radius: 5px; }
.fb-meta { margin-top: 4px; font-size: 11.5px; color: var(--text-muted, #6c757d); }
.fb-row--out .fb-meta { text-align: right; }
.fb-note { align-self: center; display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px;
           background: var(--success-soft, #e8f7ee); color: var(--success, #16a34a); font-size: 12px; font-weight: 600; }

.fb-compose { flex: none; padding: 12px 22px 4px; border-top: 1px solid var(--border, #e9ecef); }
.fb-compose[hidden] { display: none; }
.fb-text {
    display: block; width: 100%; max-height: 160px; resize: none;
    padding: 10px 12px; font: inherit; font-size: 14px; line-height: 1.5;
    border: 1px solid var(--border, #e9ecef); border-radius: 14px;
    background: var(--surface, #fff); color: var(--text, #212529);
}
.fb-text:focus { outline: none; border-color: var(--red, #dc3545); box-shadow: 0 0 0 3px var(--red-soft, #fff1f2); }
.fb-compose-row { display: flex; align-items: center; gap: 10px; margin-top: 10px; }
.fb-link {
    display: inline-flex; align-items: center; gap: 6px; padding: 0; border: 0; background: none; cursor: pointer;
    font: inherit; font-size: 12.5px; font-weight: 600; color: var(--success, #16a34a);
}
.fb-link[hidden] { display: none; }
.fb-link:hover { text-decoration: underline; text-underline-offset: 3px; }
.fb-count { margin-left: auto; font-size: 11.5px; color: var(--text-muted, #6c757d); font-variant-numeric: tabular-nums; }
.fb-count.is-over { color: var(--red, #dc3545); font-weight: 700; }
.fb-send {
    display: inline-flex; align-items: center; gap: 8px; height: 40px; padding: 0 18px; border: none; border-radius: 12px; cursor: pointer;
    font: inherit; font-size: 14px; font-weight: 700; color: #fff; background: var(--red, #dc3545);
    box-shadow: 0 10px 22px -12px var(--red, #dc3545); transition: filter .15s, opacity .15s;
}
.fb-send:hover:not(:disabled) { filter: brightness(.93); }
.fb-send:disabled { opacity: .5; cursor: not-allowed; box-shadow: none; }
.fb-msg { flex: none; padding: 0 22px; font-size: 12.5px; min-height: 0; color: var(--success, #16a34a); }
.fb-msg:not(:empty) { padding-top: 8px; }
.fb-msg--err { color: var(--red, #dc3545); }
.fb-privacy { flex: none; margin: 0; padding: 10px 22px 16px; font-size: 12px; line-height: 1.45; color: var(--text-muted, #6c757d); text-align: center; }
.fb-privacy i { margin-right: 6px; }

@media (max-width: 576px) {
    .fb-overlay { padding: 0; place-items: stretch; }
    .fb-box { width: 100%; max-height: none; height: 100%; border-radius: 0; }
    .fb-row { max-width: 94%; }
    .fb-cats-list { grid-template-columns: minmax(0, 1fr); }
}
@media (prefers-reduced-motion: reduce) {
    .fb-overlay, .fb-box { transition: none; }
}
</style>

<script>
(function () {
    var sheet = document.getElementById('fbSheet');
    if (!sheet || sheet._fbInit) return;
    sheet._fbInit = true;
    var API = 'gym_feedback_thread.php', AJAX = { 'X-Requested-With': 'XMLHttpRequest' };
    var box = sheet.querySelector('.fb-box'), scroll = document.getElementById('fbScroll'), compose = document.getElementById('fbCompose');
    var text = document.getElementById('fbText'), sendBtn = document.getElementById('fbSend'), resolveBtn = document.getElementById('fbResolve');
    var msg = document.getElementById('fbMsg'), count = document.getElementById('fbCount'), title = document.getElementById('fbTitle');
    var S = { item: null, busy: false, seq: 0, lastFocus: null };

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }
    function stars(n) { var h = ''; for (var i = 1; i <= 5; i++) h += i <= n ? '★' : '<s>★</s>'; return h; }
    function parse(r) { return r.json().catch(function () { return { success: false, message: 'Something went wrong. Please try again.' }; }); }
    function say(t, err) { msg.textContent = t || ''; msg.className = 'fb-msg' + (err ? ' fb-msg--err' : ''); }
    // what's being written, kept per conversation until it is sent
    function draft(id, v) {
        var k = 'fb_draft_' + id;
        try {
            if (v === undefined) return localStorage.getItem(k) || '';
            if (v) localStorage.setItem(k, v); else localStorage.removeItem(k);
        } catch (e) {}
        return '';
    }
    function autosize() { text.style.height = 'auto'; text.style.height = Math.min(text.scrollHeight + 2, 160) + 'px'; }
    function updateCount() {
        var it = S.item, max = it ? it.max : 1000, n = text.value.trim().length;
        count.textContent = n > max - 200 ? n + ' / ' + max : '';
        count.classList.toggle('is-over', n > max);
        sendBtn.disabled = S.busy || n === 0 || n > max;
    }

    function render(it) {
        S.item = it;
        title.textContent = it.week;
        var cats = it.categories.map(function (c) { return '<div class="fb-cat"><span>' + esc(c.label) + '</span><b>' + c.value + '/5</b></div>'; }).join('');
        var html = '<section class="fb-card" aria-label="Your feedback">' +
            '<div class="fb-card-top"><span class="fb-stars" aria-label="' + it.rating + ' out of 5">' + stars(it.rating) + '</span><span class="fb-when">Sent ' + esc(it.submitted) + '</span></div>' +
            (it.comment ? '<p class="fb-comment">' + esc(it.comment) + '</p>' : '<p class="fb-comment is-empty">No written comment</p>') +
            (it.suggestions ? '<p class="fb-sugg"><b>Suggestion:</b> ' + esc(it.suggestions) + '</p>' : '') +
            (cats ? '<details class="fb-cats"><summary>Your area ratings</summary><div class="fb-cats-list">' + cats + '</div></details>' : '') +
            '</section>';
        var thread = '', last = '';
        it.messages.forEach(function (m) {
            if (m.date !== last) { thread += '<div class="fb-day">' + esc(m.date) + '</div>'; last = m.date; }
            var mine = m.author === 'member';
            thread += '<div class="fb-row fb-row--' + (mine ? 'out' : 'in') + '">' + (mine ? '' : '<span class="fb-av" aria-hidden="true">JC</span>') +
                '<div><div class="fb-bubble">' + esc(m.body) + '</div><div class="fb-meta">' + esc(m.who + ' · ' + m.time) + '</div></div></div>';
        });
        if (it.status === 'resolved') thread += '<div class="fb-note"><i class="fas fa-circle-check" aria-hidden="true"></i>' + (it.resolved_by === 'you' ? 'You marked this as solved' : 'The team closed this conversation') + '</div>';
        scroll.innerHTML = html + '<div class="fb-thread">' + thread + '</div>';
        compose.hidden = !it.can_reply;
        resolveBtn.hidden = it.status === 'resolved';
        text.maxLength = it.max;
        if (!text.value) text.value = draft(it.id);
        autosize(); updateCount();
    }
    function toEnd() { scroll.scrollTop = scroll.scrollHeight; }

    function open(id) {
        id = parseInt(id, 10); if (!id) return;
        var seq = ++S.seq;
        S.item = null; S.busy = false;
        title.textContent = 'Your feedback';
        scroll.innerHTML = '<div class="fb-loading">Loading…</div>';
        compose.hidden = true; text.value = ''; say('');
        if (sheet.hidden) {
            S.lastFocus = document.activeElement;
            sheet.hidden = false;
            requestAnimationFrame(function () { sheet.classList.add('open'); });
        }
        box.focus({ preventScroll: true });
        fetch(API + '?action=thread&id=' + encodeURIComponent(id), { headers: AJAX, credentials: 'same-origin' }).then(parse).then(function (res) {
            if (seq !== S.seq) return;
            if (!res.success) { scroll.innerHTML = '<div class="fb-error">' + esc(res.message || 'This conversation isn’t available.') + '</div>'; return; }
            render(res.item); toEnd();
            // the bell / sidebar badge: the notices about this reply are read now
            if (res.bell && typeof window.syncNotifState === 'function') window.syncNotifState(res.bell.unread, res.bell.read, []);
        }).catch(function () { if (seq === S.seq) scroll.innerHTML = '<div class="fb-error">Network error. Please try again.</div>'; });
    }
    function close() {
        if (sheet.hidden) return;
        S.seq++;   // a reply still loading must not reopen it
        sheet.classList.remove('open');
        setTimeout(function () { sheet.hidden = true; }, 200);
        if (S.lastFocus && S.lastFocus.focus && document.contains(S.lastFocus)) S.lastFocus.focus({ preventScroll: true });
    }
    function post(fields) {
        var fd = new FormData();
        fd.append('csrf_token', sheet.getAttribute('data-csrf') || '');
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch(API, { method: 'POST', body: fd, headers: AJAX, credentials: 'same-origin' }).then(parse);
    }
    function send() {
        var it = S.item, body = text.value.trim();
        if (!it || S.busy || !body) return;
        S.busy = true; updateCount(); text.readOnly = true; say('Sending…');
        post({ action: 'reply', id: it.id, message: body }).then(function (res) {
            S.busy = false; text.readOnly = false;
            if (!res.success) { say(res.message || 'Your reply could not be sent.', true); updateCount(); return; }
            draft(it.id, ''); text.value = '';
            render(res.item); toEnd();
            say(res.message || 'Sent.');
        }).catch(function () { S.busy = false; text.readOnly = false; updateCount(); say('Network error — your reply may not have been sent. Please check before sending again.', true); });
    }
    function resolve() {
        var it = S.item; if (!it || S.busy) return;
        S.busy = true; updateCount();
        post({ action: 'resolve', id: it.id }).then(function (res) {
            S.busy = false;
            if (!res.success) { say(res.message || 'Could not update this conversation.', true); updateCount(); return; }
            render(res.item); toEnd();
            say(res.message || 'Thanks!');
        }).catch(function () { S.busy = false; updateCount(); say('Network error. Please try again.', true); });
    }

    sheet.addEventListener('click', function (e) {
        if (e.target === sheet) { close(); return; }
        var b = e.target.closest('[data-fb-act]'); if (!b) return;
        var act = b.getAttribute('data-fb-act');
        if (act === 'close') close();
        else if (act === 'send') send();
        else if (act === 'resolve') resolve();
    });
    text.addEventListener('input', function () {
        if (S.item) draft(S.item.id, text.value);
        autosize(); updateCount();
        if (msg.textContent && !S.busy) say('');
    });
    text.addEventListener('keydown', function (e) {   // Ctrl / Cmd + Enter sends
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); if (!sendBtn.disabled) send(); }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !sheet.hidden) close(); });

    window.jcFeedbackThread = open;

    // An email's "Open the conversation" link: dashboard.php?feedback=ID — open it once, then tidy the address bar
    try {
        var p = new URLSearchParams(location.search), fid = parseInt(p.get('feedback'), 10);
        if (fid) {
            p.delete('feedback');
            history.replaceState(history.state, '', location.pathname + (p.toString() ? '?' + p.toString() : '') + location.hash);
            setTimeout(function () { open(fid); }, 700);
        }
    } catch (e) {}
})();
</script>
