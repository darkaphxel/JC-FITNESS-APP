/* ============================================
   JACK — JC FITNESS FAQ ASSISTANT
   Vanilla JS, no reload, no external AI API.
   Talks to api/chatbot.php only.
   ============================================ */
(function () {
    'use strict';

    var API_URL = (window.BASE_URL || '') + '/api/chatbot.php';

    var launcher = document.getElementById('jack-launcher');
    var panel = document.getElementById('jack-panel');
    var body = document.getElementById('jack-body');
    var form = document.getElementById('jack-form');
    var input = document.getElementById('jack-input');
    var sendBtn = document.getElementById('jack-send');
    var closeBtn = document.getElementById('jack-close');

    if (!launcher || !panel) return;

    var reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    var opened = false;
    var welcomed = false;
    var busy = false;

    function scrollToBottom() {
        body.scrollTop = body.scrollHeight;
    }

    // Fades/slides a freshly-appended node in instead of having it pop in.
    function playEnterAnimation(el) {
        if (reducedMotion) return;
        el.classList.add('jack-enter');
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                el.classList.add('jack-enter-active');
            });
        });
    }

    // Reveals `text` into `el` character-by-character. Long answers are
    // paced to still finish in ~2s; tapping the bubble mid-reveal jumps
    // straight to the full text. Skipped entirely under prefers-reduced-motion.
    function typeWriter(el, text, onDone) {
        if (reducedMotion || !text) {
            el.textContent = text;
            if (onDone) onDone();
            return;
        }

        var len = text.length;
        var targetDuration = Math.min(2000, Math.max(300, len * 18));
        var perCharDelay = Math.max(4, targetDuration / len);
        var i = 0;
        var done = false;
        var timer = null;

        el.classList.add('jack-typewriting');
        el.setAttribute('title', 'Tap to skip');

        function finish() {
            if (done) return;
            done = true;
            if (timer) clearInterval(timer);
            el.textContent = text;
            el.classList.remove('jack-typewriting');
            el.removeAttribute('title');
            el.removeEventListener('click', finish);
            scrollToBottom();
            if (onDone) onDone();
        }

        el.addEventListener('click', finish);

        timer = setInterval(function () {
            i++;
            el.textContent = text.slice(0, i);
            if (i % 4 === 0 || i >= len) scrollToBottom();
            if (i >= len) finish();
        }, perCharDelay);
    }

    // who: 'bot' | 'user'. opts.instant skips the typewriter (used for the
    // user's own echoed message). opts.onDone fires once the text is fully
    // visible — that's when follow-up buttons should appear, per spec.
    function addMessage(text, who, opts) {
        opts = opts || {};
        var row = document.createElement('div');
        row.className = 'jack-msg jack-' + who;
        body.appendChild(row);
        playEnterAnimation(row);
        scrollToBottom();

        if (who === 'bot' && !opts.instant) {
            typeWriter(row, text, opts.onDone);
        } else {
            row.textContent = text;
            scrollToBottom();
            if (opts.onDone) opts.onDone();
        }
        return row;
    }

    function addSuggestions(items, hintText) {
        if (!items || !items.length) return;
        var wrap = document.createElement('div');
        wrap.className = 'jack-suggestions';

        if (hintText) {
            var hint = document.createElement('div');
            hint.className = 'jack-hint';
            hint.textContent = hintText;
            wrap.appendChild(hint);
        }

        items.forEach(function (item) {
            var chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'jack-chip';
            chip.textContent = item.question;
            chip.addEventListener('click', function () {
                if (busy) return;
                askById(item.id, item.question);
            });
            wrap.appendChild(chip);
        });

        body.appendChild(wrap);
        playEnterAnimation(wrap);
        scrollToBottom();
    }

    // "Not found" CTA — reuses the existing homepage inquiry form/handler,
    // never a new one. Pre-fills the question the user actually typed.
    function addInquiryCta(prefillText) {
        var wrap = document.createElement('div');
        wrap.className = 'jack-suggestions';

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'jack-inquiry-btn';
        btn.innerHTML = '<i class="fas fa-paper-plane" aria-hidden="true"></i> Send an Inquiry';
        btn.addEventListener('click', function () {
            handOffToInquiry(prefillText);
        });

        wrap.appendChild(btn);
        body.appendChild(wrap);
        playEnterAnimation(wrap);
        scrollToBottom();
    }

    function handOffToInquiry(prefillText) {
        var inquiryForm = document.getElementById('inquiryForm');

        if (!inquiryForm) {
            // Jack isn't on the page that owns the inquiry form (not the
            // case today — Jack only lives on index.php — but keeps this
            // working if Jack is ever placed elsewhere later).
            try { sessionStorage.setItem('jackPendingInquiry', prefillText || ''); } catch (err) { /* ignore */ }
            window.location.href = (window.BASE_URL || '') + '/index.php#inquiry';
            return;
        }

        var msgEl = document.getElementById('iMessage');
        if (msgEl && prefillText) msgEl.value = prefillText;

        if (window.JACK_USER) {
            var nameEl = document.getElementById('iName');
            var emailEl = document.getElementById('iEmail');
            if (nameEl && !nameEl.value && window.JACK_USER.name) nameEl.value = window.JACK_USER.name;
            if (emailEl && !emailEl.value && window.JACK_USER.email) emailEl.value = window.JACK_USER.email;
        }

        var section = document.getElementById('inquiry');
        if (section) {
            // index.php lays sections out only as they come into view; switch that
            // off first so the scroll lands on the form, not on a stand-in height
            document.documentElement.classList.add('cv-off');
            section.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'start' });
        }

        var focusOrder = ['iName', 'iEmail', 'iPhone', 'iBranch'];
        var toFocus = null;
        for (var i = 0; i < focusOrder.length; i++) {
            var el = document.getElementById(focusOrder[i]);
            if (el && !el.value) { toFocus = el; break; }
        }
        if (!toFocus) toFocus = msgEl || inquiryForm;
        setTimeout(function () { toFocus.focus({ preventScroll: true }); }, reducedMotion ? 0 : 350);

        addMessage("I've filled in the inquiry form below — just add your details and hit Send!", 'bot', { instant: true });
        closePanel();
    }

    function showTyping() {
        var t = document.createElement('div');
        t.className = 'jack-typing';
        t.id = 'jack-typing-indicator';
        t.innerHTML = '<span></span><span></span><span></span>';
        body.appendChild(t);
        playEnterAnimation(t);
        scrollToBottom();
    }

    function hideTyping() {
        var t = document.getElementById('jack-typing-indicator');
        if (t) t.remove();
    }

    function setBusy(state) {
        busy = state;
        sendBtn.disabled = state;
        input.disabled = state;
    }

    function handleResponse(data) {
        if (!data || data.success === false) {
            addMessage(data && data.answer ? data.answer : "Sorry, I'm having trouble connecting right now. Please try again in a moment.", 'bot');
            return;
        }

        if (data.matched) {
            addMessage(data.answer, 'bot', {
                onDone: function () {
                    if (data.suggestions && data.suggestions.length) {
                        addSuggestions(data.suggestions, 'You may also want to know:');
                    }
                }
            });
            return;
        }

        if (data.ambiguous && data.options && data.options.length) {
            addMessage(data.answer, 'bot', {
                onDone: function () {
                    addSuggestions(data.options, null);
                }
            });
            return;
        }

        // Not found.
        addMessage(data.answer || "I'm sorry, I couldn't find an answer to that in the JC Fitness FAQs.", 'bot', {
            onDone: function () {
                if (data.inquiry && data.inquiry.show) {
                    addInquiryCta(data.inquiry.prefill || '');
                }
                if (data.suggestions && data.suggestions.length) {
                    addSuggestions(data.suggestions, 'You can try one of these:');
                }
            }
        });
    }

    function postToJack(params) {
        return fetch(API_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString(),
        }).then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        });
    }

    // Shows the typing indicator for a natural 400-800ms pause (skipped
    // under prefers-reduced-motion) before revealing the real answer.
    function presentAfterPause(promise) {
        showTyping();
        var pauseMs = reducedMotion ? 0 : (400 + Math.random() * 400);
        var pause = new Promise(function (resolve) { setTimeout(resolve, pauseMs); });

        Promise.all([promise, pause])
            .then(function (results) {
                hideTyping();
                handleResponse(results[0]);
            })
            .catch(function () {
                hideTyping();
                addMessage("Sorry, I'm having trouble connecting right now. Please try again in a moment.", 'bot');
            })
            .finally(function () { setBusy(false); input.focus(); });
    }

    function askById(faqId, questionLabel) {
        addMessage(questionLabel, 'user', { instant: true });
        setBusy(true);

        var params = new URLSearchParams();
        params.set('action', 'get');
        params.set('faq_id', faqId);

        presentAfterPause(postToJack(params));
    }

    function askFreeText(question) {
        addMessage(question, 'user', { instant: true });
        setBusy(true);

        var params = new URLSearchParams();
        params.set('action', 'ask');
        params.set('question', question);

        presentAfterPause(postToJack(params));
    }

    function loadWelcome() {
        if (welcomed) return;
        welcomed = true;

        addMessage("Hi! I'm Jack, the JC Fitness FAQ Assistant. How can I help you today? You can choose a question below or type your own question.", 'bot', {
            onDone: function () {
                var params = new URLSearchParams();
                params.set('action', 'starters');

                postToJack(params)
                    .then(function (data) {
                        if (data && data.success && data.suggestions) {
                            addSuggestions(data.suggestions, null);
                        }
                    })
                    .catch(function () { /* welcome still shows even if starters fail to load */ });
            }
        });
    }

    function openPanel() {
        panel.classList.add('jack-open');
        panel.setAttribute('aria-hidden', 'false');
        opened = true;
        loadWelcome();
        setTimeout(function () { input.focus(); }, 50);
    }

    function closePanel() {
        panel.classList.remove('jack-open');
        panel.setAttribute('aria-hidden', 'true');
        opened = false;
    }

    launcher.addEventListener('click', function () {
        if (opened) { closePanel(); } else { openPanel(); }
    });

    closeBtn.addEventListener('click', closePanel);

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy) return;
        var value = input.value.trim();
        if (!value) return; // guard against empty sends
        input.value = '';
        askFreeText(value);
    });

    // Fired by index.php's existing submitInquiry() on a successful save
    // (see the #inquiry form handler) — confirms the handoff in chat even
    // if Jack's panel was closed for the user to fill out the form.
    window.addEventListener('jc:inquirySubmitted', function () {
        openPanel();
        addMessage("Thanks — your message has been sent to our staff! They'll get back to you within 24 hours.", 'bot');
    });
})();
