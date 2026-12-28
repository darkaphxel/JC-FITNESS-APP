<?php
// ============================================
// MEMBER - Weekly Gym Check-in Widget (RS-3)
// Place in: /JC/member/gym_sentiment_widget.php
//
// Self-contained prompt + submit modal. Renders NOTHING visible until its own
// JS confirms (via gym_sentiment.php?action=status) that the check-in is open
// and this member hasn't answered this week, so including it is always safe.
//
// INTEGRATION (one line in member/dashboard.php, near the end of the body,
// inside the logged-in member layout):
//     include __DIR__ . '/gym_sentiment_widget.php';   (inside a php block)
//
// Ask once, then get out of the way:
//   - Open from the weekday in Settings (gym_sentiment_reminder.remind_after_day,
//     Wednesday by default) through Sunday; never before.
//   - A small card slides in on the dashboard home, at most once a day and
//     twice a week, and never on top of the membership modal or the
//     rate-your-session popup. It tucks itself away after a while.
//   - A chip in the top bar stays on every page as the quiet way back in,
//     until the member answers.
//   - "Not this week" silences both until next Monday (localStorage).
// ============================================
?>
<!-- RS-3: Weekly Gym Check-in -->
<button type="button" class="gs-chip" id="gsChip" hidden onclick="gsOpenModal()" aria-label="Weekly check-in: rate your week at the gym">
    <i class="fas fa-star" aria-hidden="true"></i><span>Rate your week</span>
</button>

<aside class="gs-card" id="gsCard" hidden aria-labelledby="gsCardTitle">
    <button type="button" class="gs-card-x" onclick="gsCloseCard()" aria-label="Close"><i class="fas fa-xmark"></i></button>
    <div class="gs-eyebrow">Weekly check-in</div>
    <div class="gs-card-title" id="gsCardTitle">How was the gym this week?</div>
    <div class="gs-card-sub" id="gsCardSub">Tap a star to tell us. It takes about 30 seconds.</div>
    <div class="gs-stars" id="gsCardStars" role="group" aria-label="Overall rating">
        <button type="button" class="gs-star" data-v="1" aria-label="1 star, poor">★</button>
        <button type="button" class="gs-star" data-v="2" aria-label="2 stars, fair">★</button>
        <button type="button" class="gs-star" data-v="3" aria-label="3 stars, good">★</button>
        <button type="button" class="gs-star" data-v="4" aria-label="4 stars, very good">★</button>
        <button type="button" class="gs-star" data-v="5" aria-label="5 stars, excellent">★</button>
    </div>
    <button type="button" class="gs-link" onclick="gsSkipWeek()">Not this week</button>
</aside>

<div id="gsModal" class="gs-overlay" hidden>
    <div class="gs-box" role="dialog" aria-modal="true" aria-labelledby="gsTitle" tabindex="-1">
        <div class="gs-head">
            <div>
                <div class="gs-eyebrow">Weekly check-in</div>
                <h3 class="gs-title" id="gsTitle">How was the gym this week?</h3>
            </div>
            <button type="button" class="gs-close" onclick="gsCloseModal()" aria-label="Close"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="gs-steps" id="gsSteps" aria-hidden="true"><i></i><i></i></div>

        <div class="gs-body" data-gs-step="1">
            <p class="gs-meta">Your overall experience: equipment, cleanliness, atmosphere.<br>This is about the gym, not your trainer.</p>
            <div class="gs-stars gs-stars--lg" id="gsStars" role="group" aria-label="Overall rating">
                <button type="button" class="gs-star" data-v="1" aria-label="1 star, poor">★</button>
                <button type="button" class="gs-star" data-v="2" aria-label="2 stars, fair">★</button>
                <button type="button" class="gs-star" data-v="3" aria-label="3 stars, good">★</button>
                <button type="button" class="gs-star" data-v="4" aria-label="4 stars, very good">★</button>
                <button type="button" class="gs-star" data-v="5" aria-label="5 stars, excellent">★</button>
            </div>
            <div class="gs-star-label" id="gsStarLabel">Tap a star to rate</div>
            <button type="button" class="gs-submit" id="gsNextBtn" onclick="gsStep(2)" disabled>Next: the details</button>
        </div>

        <div class="gs-body" data-gs-step="2" hidden>
            <div class="gs-overall">
                <span class="gs-overall-stars" id="gsOverallStars" aria-hidden="true"></span>
                <b id="gsOverallLabel"></b>
                <button type="button" class="gs-link" onclick="gsStep(1)">Change</button>
            </div>
            <div class="gs-cat-head"><span>Now rate each area</span><span id="gsCatCount">0 of 6</span></div>
            <div class="gs-cat-list" id="gsCatList"></div>
            <textarea class="gs-feedback" id="gsFeedback" maxlength="1000" rows="2" placeholder="Anything we should know? (optional)"></textarea>
            <textarea class="gs-feedback" id="gsSuggestions" maxlength="500" rows="2" placeholder="Suggestions to improve the gym? (optional)"></textarea>
            <p class="gs-privacy"><i class="fas fa-user-secret" aria-hidden="true"></i>Staff see your feedback without your name. If they reply, you'll find it in Notifications.</p>
            <button type="button" class="gs-submit" id="gsSubmitBtn" onclick="gsSubmit()" disabled>Send feedback</button>
            <div class="gs-msg" id="gsMsg" role="status"></div>
        </div>

        <div class="gs-body gs-done" data-gs-step="3" hidden>
            <div class="gs-done-ic" aria-hidden="true"><i class="fas fa-check"></i></div>
            <h4>Thanks for the feedback!</h4>
            <p id="gsDoneMsg">It goes straight to the team. See you next week.</p>
            <p class="gs-done-note"><i class="fas fa-user-secret" aria-hidden="true"></i>Sent without your name. If the team replies, you'll get a notification.</p>
        </div>

        <p class="gs-note" id="gsNote">Optional. Skipping it never affects your account or membership.</p>
    </div>
</div>

<style>
/* ── RS-3 weekly gym check-in (namespaced gs-) ── */
.gs-eyebrow {
    display: inline-flex; align-items: center; gap: 6px;
    font-size: 10.5px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase;
    color: var(--jc-brand-text, var(--red, #dc3545));
}
.gs-eyebrow::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--red, #dc3545); }
.gs-link {
    padding: 0; background: none; border: 0; cursor: pointer;
    font: inherit; font-size: 12px; font-weight: 600; color: var(--text-muted, #6c757d);
    text-decoration: underline; text-underline-offset: 3px;
}
.gs-link:hover { color: var(--text, #212529); }

.gs-stars { display: flex; gap: 6px; }
.gs-star {
    font-size: 30px; line-height: 1; padding: 0; background: none; border: none; cursor: pointer;
    color: var(--border-strong, #d0d0d8);
    transition: color .1s ease, transform .1s ease;
}
.gs-star:hover { transform: scale(1.15); }
.gs-star:focus-visible { outline: 2px solid var(--red, #dc3545); outline-offset: 3px; border-radius: 6px; }
.gs-star.on { color: #f59e0b; }

/* Top-bar chip: moved into .topbar-right by the script below */
.gs-chip {
    display: inline-flex; align-items: center; gap: 6px;
    height: 34px; padding: 0 12px; border-radius: 999px;
    border: 1px solid var(--red-mid, #ffc9cf);
    background: var(--red-soft, #fff1f2); color: var(--jc-brand-text, var(--red, #dc3545));
    font: inherit; font-size: 12.5px; font-weight: 700; white-space: nowrap; cursor: pointer;
    transition: filter .16s ease;
}
.gs-chip[hidden] { display: none; }
.gs-chip i { font-size: 11px; color: #f59e0b; }
.gs-chip:hover { filter: brightness(.96); }
.gs-chip:focus-visible { outline: 2px solid var(--red, #dc3545); outline-offset: 2px; }
.gs-chip.pulse { animation: gsPulse 1.1s ease 2; }
@keyframes gsPulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(220,53,69,0); }
    40%      { box-shadow: 0 0 0 6px rgba(220,53,69,.18); }
}
@media (max-width: 576px) {
    .gs-chip { width: 34px; padding: 0; justify-content: center; }
    .gs-chip span { display: none; }
    .gs-chip i { font-size: 13px; }
}

/* Slide-in card: bottom-right, above the chat bubble (2000) and below every
   modal. The script lifts it clear of the bubble when there is one. */
.gs-card {
    position: fixed; right: 22px; bottom: 22px; z-index: 2100;
    width: 300px; max-width: calc(100vw - 28px);
    padding: 16px 18px 14px; border-radius: 18px;
    background: var(--surface, #fff); color: var(--text, #212529);
    border: 1px solid var(--border, #e9ecef);
    box-shadow: 0 18px 44px rgba(0,0,0,.18);
    opacity: 0; transform: translateY(16px);
    transition: opacity .22s ease, transform .32s cubic-bezier(.2,.9,.3,1.1);
}
.gs-card[hidden] { display: none; }
.gs-card.open { opacity: 1; transform: none; }
/* home only: the card follows the member nowhere else */
body:not(.dash-home) .gs-card { display: none; }
.gs-card-x {
    position: absolute; top: 10px; right: 10px;
    width: 28px; height: 28px; border-radius: 8px; border: none; cursor: pointer;
    display: grid; place-items: center; font-size: 12px;
    background: transparent; color: var(--text-muted, #6c757d);
}
.gs-card-x:hover { background: var(--surface-2, #f3f4f6); color: var(--text, #212529); }
.gs-card-title { margin-top: 5px; padding-right: 24px; font-size: 15.5px; font-weight: 800; letter-spacing: -.01em; line-height: 1.3; }
.gs-card-sub { margin-top: 3px; font-size: 12.5px; line-height: 1.45; color: var(--text-muted, #6c757d); }
.gs-card .gs-stars { margin: 12px 0 10px; }
@media (max-width: 576px) { .gs-card { right: 14px; bottom: 14px; } }

/* The form */
.gs-overlay {
    position: fixed; inset: 0; z-index: 10050;
    display: grid; place-items: center; padding: 16px;
    background: rgba(12,12,16,.5);
    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
    opacity: 0; transition: opacity .2s ease;
}
.gs-overlay[hidden] { display: none; }
.gs-overlay.open { opacity: 1; }
.gs-box {
    width: min(440px, 100%); max-height: calc(100dvh - 32px); overflow-y: auto;
    background: var(--surface, #fff); color: var(--text, #212529);
    border-radius: 22px; box-shadow: 0 30px 80px rgba(0,0,0,.35);
    transform: translateY(12px) scale(.98); transition: transform .26s cubic-bezier(.2,.9,.3,1.15);
}
.gs-overlay.open .gs-box { transform: none; }
.gs-box:focus { outline: none; }
.gs-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 20px 22px 0; }
.gs-title { font-size: 19px; font-weight: 800; letter-spacing: -.01em; line-height: 1.25; margin: 5px 0 0; color: var(--text, #212529); }
.gs-close {
    width: 34px; height: 34px; border-radius: 10px; border: none; flex-shrink: 0; cursor: pointer;
    display: grid; place-items: center;
    background: var(--surface-2, #f3f4f6); color: var(--text-muted, #6c757d);
}
.gs-close:hover { background: var(--surface-3, #efeff2); color: var(--text, #212529); }
.gs-steps { display: flex; gap: 6px; padding: 14px 22px 0; }
.gs-steps i { flex: 1; height: 4px; border-radius: 4px; background: var(--surface-3, #efeff2); transition: background .2s ease; }
.gs-steps i.on { background: var(--red, #dc3545); }
.gs-body { padding: 16px 22px 4px; }
.gs-body[hidden] { display: none; }
.gs-meta { font-size: 13px; line-height: 1.55; color: var(--text-muted, #6c757d); text-align: center; margin: 4px 0 0; }
.gs-stars--lg { justify-content: center; gap: 10px; margin: 16px 0 6px; }
.gs-stars--lg .gs-star { font-size: 40px; }
.gs-star-label { text-align: center; font-size: 13px; font-weight: 600; color: var(--text-muted, #6c757d); min-height: 20px; margin-bottom: 14px; }
.gs-star-label.set { color: var(--text, #212529); }

.gs-overall {
    display: flex; align-items: center; gap: 8px;
    padding: 10px 12px; border-radius: 12px; background: var(--surface-2, #f3f4f6); font-size: 13px;
}
.gs-overall-stars { color: #f59e0b; letter-spacing: 2px; font-size: 15px; }
.gs-overall-stars s { color: var(--border-strong, #d0d0d8); text-decoration: none; }
.gs-overall .gs-link { margin-left: auto; }
.gs-cat-head {
    display: flex; justify-content: space-between; margin: 14px 0 4px;
    font-size: 11px; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--text-muted, #6c757d);
}
.gs-cat-list { margin-bottom: 12px; }
.gs-cat-row {
    display: flex; align-items: center; justify-content: space-between; gap: 10px;
    padding: 7px 0; border-bottom: 1px solid var(--border, #e9ecef);
}
.gs-cat-row:last-child { border-bottom: 0; }
.gs-cat-label { font-size: 13.5px; color: var(--text, #212529); flex: 1; }
.gs-cat-stars { display: flex; gap: 4px; flex-shrink: 0; }
.gs-cat-stars .gs-star { font-size: 22px; }
.gs-feedback {
    display: block; width: 100%; resize: vertical; margin-top: 8px;
    padding: 10px 12px; font: inherit; font-size: 13px;
    border: 1px solid var(--border, #e9ecef); border-radius: 12px;
    background: var(--surface, #fff); color: var(--text, #212529);
}
.gs-feedback:focus { outline: none; border-color: var(--red, #dc3545); box-shadow: 0 0 0 3px var(--red-soft, #fff1f2); }
.gs-submit {
    width: 100%; height: 46px; margin-top: 12px; border: none; border-radius: 14px; cursor: pointer;
    font: inherit; font-size: 14.5px; font-weight: 700; color: #fff;
    background: var(--red, #dc3545); box-shadow: 0 10px 22px -10px var(--red, #dc3545);
    transition: filter .15s, opacity .15s;
}
.gs-submit:hover:not(:disabled) { filter: brightness(.93); }
.gs-submit:disabled { opacity: .5; cursor: not-allowed; box-shadow: none; }
.gs-msg { margin-top: 10px; font-size: 13px; text-align: center; min-height: 0; }
.gs-msg--err { color: var(--red, #dc3545); }
.gs-done { text-align: center; padding: 26px 22px 12px; }
.gs-done-ic {
    width: 64px; height: 64px; margin: 0 auto 14px; border-radius: 50%;
    display: grid; place-items: center; font-size: 26px;
    background: var(--success-soft, #e8f7ee); color: var(--success, #16a34a);
}
.gs-done h4 { font-size: 18px; font-weight: 800; margin: 0 0 4px; color: var(--text, #212529); }
.gs-done p { font-size: 13.5px; line-height: 1.55; color: var(--text-muted, #6c757d); margin: 0; }
.gs-note { margin: 0; padding: 12px 22px 18px; font-size: 12px; line-height: 1.5; color: var(--text-muted, #6c757d); text-align: center; }
/* anonymity: staff see check-ins without the member's name; replies come back through Notifications */
.gs-privacy { display: flex; align-items: flex-start; gap: 7px; margin: 10px 2px 0; font-size: 12px; line-height: 1.45; color: var(--text-muted, #6c757d); }
.gs-privacy i { margin-top: 2px; }
.gs-done .gs-done-note { margin-top: 10px; font-size: 12.5px; }
.gs-done .gs-done-note i { margin-right: 6px; }
.gs-note[hidden] { display: none; }
@media (max-width: 480px) {
    .gs-stars--lg { gap: 6px; }
    .gs-stars--lg .gs-star { font-size: 36px; }
}
@media (prefers-reduced-motion: reduce) {
    .gs-card, .gs-overlay, .gs-box, .gs-star { transition: none; }
    .gs-chip.pulse { animation: none; }
}
</style>

<script>
(function(){
    var LABELS = ['', 'Poor', 'Fair', 'Good', 'Very good', 'Excellent'];
    // Feedback Intelligence: 6 required category sub-ratings
    var CATEGORIES = [
        ['rating_cleanliness', 'Cleanliness'],
        ['rating_equipment',   'Equipment'],
        ['rating_staff',       'Staff friendliness'],
        ['rating_facility',    'Facility condition'],
        ['rating_lockers',     'Locker rooms'],
        ['rating_crowdedness', 'Crowdedness'],
    ];
    var AJAX       = { 'X-Requested-With': 'XMLHttpRequest' };
    var CARD_DELAY = 3500;   // let the dashboard settle first
    var CARD_STAYS = 20000;  // then tuck the card away by itself
    var CARD_MAX   = 2;      // slide-ins per week, one a day at most

    var chip  = document.getElementById('gsChip');
    var card  = document.getElementById('gsCard');
    var modal = document.getElementById('gsModal');
    var box   = modal.querySelector('.gs-box');
    var stars = 0, cats = {}, week = '', tuckTimer = null, lastFocus = null;

    // The chip belongs in the top bar, before the theme toggle.
    var bar = document.querySelector('.topbar-right');
    if (bar) bar.insertBefore(chip, bar.firstChild); else chip = null;

    function store(key, val) {
        try {
            if (val === undefined) return localStorage.getItem(key);
            localStorage.setItem(key, val);
        } catch (e) {}
        return null;
    }
    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate();
    }
    function paint(wrap, n) {
        wrap.querySelectorAll('.gs-star').forEach(function(s) {
            s.classList.toggle('on', parseInt(s.getAttribute('data-v'), 10) <= n);
        });
    }
    // Hover previews a rating, click picks it. Works for both star rows.
    function wireStars(wrap, current, pick, preview) {
        wrap.addEventListener('mouseover', function(e) {
            var s = e.target.closest('.gs-star');
            if (s) { var n = parseInt(s.getAttribute('data-v'), 10); paint(wrap, n); if (preview) preview(n); }
        });
        wrap.addEventListener('mouseleave', function() { paint(wrap, current()); if (preview) preview(0); });
        wrap.addEventListener('click', function(e) {
            var s = e.target.closest('.gs-star');
            if (s) pick(parseInt(s.getAttribute('data-v'), 10));
        });
    }

    // ── Is the check-in open for this member? The server decides. ──
    fetch('gym_sentiment.php?action=status', { headers: AJAX })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (!res.success || res.submitted || !res.reminder_enabled || !res.open) return;
            week = res.week_start;
            if (store('gs_skip_' + week)) return; // "Not this week"
            if (chip) chip.hidden = false;
            if (res.visits > 0) {
                document.getElementById('gsCardSub').textContent = "You've been in " + res.visits +
                    (res.visits === 1 ? ' day' : ' days') + ' this week. Tap a star to tell us how it went.';
            }
            setTimeout(offerCard, CARD_DELAY);
        })
        .catch(function() { /* status unavailable: stay silent */ });

    // ── Slide-in card ──
    function offerCard() {
        var seen = {};
        try { seen = JSON.parse(store('gs_card_' + week) || '{}') || {}; } catch (e) {}
        if ((seen.n || 0) >= CARD_MAX || seen.day === today()) return;
        // One attention-grabber at a time. Skipped loads don't count, so the
        // card gets its turn on a later visit.
        var rating = document.getElementById('rpModal');
        if (!document.body.classList.contains('dash-home') || document.body.classList.contains('acc-open')
            || (rating && rating.style.display === 'flex') || !modal.hidden) return;

        // Sit above the chat bubble when there is one
        var bubble = document.querySelector('.jcw-wrap');
        var rect   = bubble ? bubble.getBoundingClientRect() : null;
        if (rect && rect.height) card.style.bottom = Math.round(window.innerHeight - rect.top + 12) + 'px';

        store('gs_card_' + week, JSON.stringify({ n: (seen.n || 0) + 1, day: today() }));
        card.hidden = false;
        requestAnimationFrame(function() { card.classList.add('open'); });
        armTuck();
    }
    function armTuck() {
        clearTimeout(tuckTimer);
        tuckTimer = setTimeout(function() { window.gsCloseCard(true); }, CARD_STAYS);
    }
    card.addEventListener('mouseenter', function() { clearTimeout(tuckTimer); });
    card.addEventListener('focusin',    function() { clearTimeout(tuckTimer); });
    card.addEventListener('mouseleave', function() { if (!card.hidden) armTuck(); });

    // pulse: point at the chip, so the member sees where the check-in went
    window.gsCloseCard = function(pulse) {
        clearTimeout(tuckTimer);
        if (card.hidden) return;
        card.classList.remove('open');
        setTimeout(function() { card.hidden = true; }, 320);
        if (pulse !== false && chip && !chip.hidden) {
            chip.classList.add('pulse');
            setTimeout(function() { chip.classList.remove('pulse'); }, 2400);
        }
    };
    window.gsSkipWeek = function() {
        store('gs_skip_' + week, '1');
        if (chip) chip.hidden = true;
        window.gsCloseCard(false);
    };
    wireStars(document.getElementById('gsCardStars'), function() { return 0; }, function(n) { window.gsOpenModal(n); });

    // ── The form ──
    var mainStars = document.getElementById('gsStars');
    var starLabel = document.getElementById('gsStarLabel');
    var catList   = document.getElementById('gsCatList');
    var nextBtn   = document.getElementById('gsNextBtn');
    var submitBtn = document.getElementById('gsSubmitBtn');
    var msg       = document.getElementById('gsMsg');

    function showLabel(n) {
        starLabel.textContent = n ? LABELS[n] : 'Tap a star to rate';
        starLabel.classList.toggle('set', !!n);
    }
    function ready() {
        var rated = CATEGORIES.filter(function(c) { return !!cats[c[0]]; }).length;
        document.getElementById('gsCatCount').textContent = rated + ' of ' + CATEGORIES.length;
        nextBtn.disabled   = !stars;
        submitBtn.disabled = !(stars && rated === CATEGORIES.length);
    }
    wireStars(mainStars, function() { return stars; },
        function(n) { stars = n; paint(mainStars, n); showLabel(n); ready(); },
        function(n) { showLabel(n || stars); });

    catList.addEventListener('click', function(e) {
        var s = e.target.closest('.gs-star');
        if (!s) return;
        var wrap = s.parentNode, n = parseInt(s.getAttribute('data-v'), 10);
        cats[wrap.getAttribute('data-gs-cat')] = n;
        paint(wrap, n);
        ready();
    });

    // 1 = overall rating, 2 = the six areas + comments, 3 = thank-you
    window.gsStep = function(n) {
        modal.querySelectorAll('[data-gs-step]').forEach(function(el) {
            el.hidden = parseInt(el.getAttribute('data-gs-step'), 10) !== n;
        });
        document.querySelectorAll('#gsSteps i').forEach(function(dot, i) { dot.classList.toggle('on', i < n); });
        document.getElementById('gsSteps').style.display = n === 3 ? 'none' : '';
        document.getElementById('gsNote').hidden = n === 3;
        if (n === 2) {
            var filled = '';
            for (var k = 1; k <= 5; k++) filled += k <= stars ? '★' : '<s>★</s>';
            document.getElementById('gsOverallStars').innerHTML = filled;
            document.getElementById('gsOverallLabel').textContent = LABELS[stars];
        }
        box.scrollTop = 0;
    };

    // preset: the star tapped on the slide-in card, which skips step 1
    window.gsOpenModal = function(preset) {
        window.gsCloseCard(false);
        stars = typeof preset === 'number' && preset > 0 ? preset : 0;
        cats  = {};
        paint(mainStars, stars);
        showLabel(stars);
        catList.innerHTML = CATEGORIES.map(function(c) {
            var row = '';
            for (var k = 1; k <= 5; k++) {
                row += '<button type="button" class="gs-star" data-v="' + k + '" aria-label="' + c[1] + ': ' + k + ' of 5">★</button>';
            }
            return '<div class="gs-cat-row"><span class="gs-cat-label">' + c[1] + '</span>' +
                   '<span class="gs-cat-stars" data-gs-cat="' + c[0] + '">' + row + '</span></div>';
        }).join('');
        document.getElementById('gsFeedback').value = '';
        document.getElementById('gsSuggestions').value = '';
        msg.textContent = ''; msg.className = 'gs-msg';
        submitBtn.textContent = 'Send feedback';
        ready();
        window.gsStep(stars ? 2 : 1);

        lastFocus = document.activeElement;
        modal.hidden = false;
        requestAnimationFrame(function() { modal.classList.add('open'); });
        box.focus({ preventScroll: true });
    };
    window.gsCloseModal = function() {
        if (modal.hidden) return;
        modal.classList.remove('open');
        setTimeout(function() { modal.hidden = true; }, 200);
        if (lastFocus && lastFocus.focus && document.contains(lastFocus)) lastFocus.focus({ preventScroll: true });
    };
    modal.addEventListener('click', function(e) { if (e.target === modal) window.gsCloseModal(); });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && !modal.hidden) window.gsCloseModal();
    });

    window.gsSubmit = function() {
        if (submitBtn.disabled) return;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Sending...';

        var fd = new FormData();
        fd.append('action', 'submit_sentiment');
        fd.append('rating', stars);
        CATEGORIES.forEach(function(c) { fd.append(c[0], cats[c[0]]); });
        fd.append('feedback', document.getElementById('gsFeedback').value || '');
        fd.append('suggestions', document.getElementById('gsSuggestions').value || '');

        function failed(text) {
            msg.className = 'gs-msg gs-msg--err';
            msg.textContent = text;
            submitBtn.disabled = false;
            submitBtn.textContent = 'Send feedback';
        }
        fetch('gym_sentiment.php', { method: 'POST', body: fd, headers: AJAX })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (!res.success) { failed(res.message || 'Could not send your feedback.'); return; }
                if (chip) chip.hidden = true;
                if (res.message) document.getElementById('gsDoneMsg').textContent = res.message;
                window.gsStep(3);
                setTimeout(window.gsCloseModal, 2400);
            })
            .catch(function() { failed('Network error. Please try again.'); });
    };
})();
</script>
