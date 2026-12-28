/* ==========================================================================
   JC Fitness — reCAPTCHA client: invisible v3 + Google's picture puzzle
   Server side: includes/recaptcha.php · setup: docs/recaptcha_setup.md
   Loaded by jcCaptchaAssets(), which passes its config in data-config.

   JcCaptcha.send('login', post, onPuzzle) → Promise<server JSON>
     One protected submit. post(fields) sends the form plus the given
     captcha fields and resolves with the server's JSON. First a fresh
     invisible v3 token (recaptcha_token). If the server answers
     {puzzle: true} — v3 thought it might be a bot — onPuzzle() runs (the
     page shows it's verifying), Google's picture puzzle runs (puzzle()) and
     the form goes again with its answer (recaptcha_puzzle). Captcha
     problems reject with err.captcha = true and err.message ready to show;
     whatever post() throws passes through.
   JcCaptcha.token('login') → Promise<string>
     A fresh v3 token for this one submit — never cached, never reused.
     '' when protection is off.
   JcCaptcha.puzzle() → Promise<string>
     Google's invisible v2 check (cfg.puzzle key): Google pops up its image
     puzzle when it suspects a bot, or answers straight away. Resolves with
     the answer; rejects (err.captcha) when the person closes the puzzle or
     Google can't load.
   JcCaptcha.prime() → load Google's script now.
   ========================================================================== */
(function () {
    'use strict';
    if (window.JcCaptcha) return;

    var script = document.currentScript;
    var cfg = {};
    try { cfg = JSON.parse((script && script.getAttribute('data-config')) || '{}'); } catch (e) { cfg = {}; }
    var enabled = !!cfg.v3;

    var FAIL = 'Security verification failed. Please try again.';
    var BLOCKED = 'Security verification failed. Check your internet connection, or pause ad and tracker blockers for this site, then try again.';
    var CLOSED = 'Please finish the picture check to continue.';

    function captchaError(message) {
        var e = new Error(message);
        e.captcha = true;
        return e;
    }

    /* ── Google's script ──────────────────────────────────────────────────
       google.com first; recaptcha.net serves the same API where google.com
       is blocked. A failed load resets, so the next submit starts over. */
    var API_HOSTS = ['https://www.google.com', 'https://www.recaptcha.net'];
    var apiPromise = null;

    function loadApi() {
        if (apiPromise) return apiPromise;
        apiPromise = new Promise(function (resolve, reject) {
            var host = 0, settled = false, timer;
            window.__jccApiReady = function () {
                if (settled) return;
                settled = true; clearTimeout(timer);
                resolve(window.grecaptcha);
            };
            function fail() {
                if (settled) return;
                settled = true; clearTimeout(timer);
                apiPromise = null;
                reject(new Error('reCAPTCHA did not load'));
            }
            function attempt() {
                var s = document.createElement('script');
                s.src = API_HOSTS[host] + '/recaptcha/api.js?onload=__jccApiReady&hl=en&render=' + encodeURIComponent(cfg.v3);
                s.async = true;
                s.onerror = function () {
                    s.remove();
                    if (++host < API_HOSTS.length) attempt(); else fail();
                };
                document.head.appendChild(s);
            }
            timer = setTimeout(fail, 15000);
            attempt();
        });
        return apiPromise;
    }

    function token(action) {
        if (!enabled) return Promise.resolve('');
        return loadApi().then(function (g) {
            return new Promise(function (resolve, reject) {
                var timer = setTimeout(function () { reject(new Error('timeout')); }, 10000);
                g.ready(function () {
                    try {
                        g.execute(cfg.v3, { action: action }).then(function (t) {
                            clearTimeout(timer);
                            if (t) resolve(t); else reject(new Error('empty token'));
                        }, function (e) { clearTimeout(timer); reject(e); });
                    } catch (e) { clearTimeout(timer); reject(e); }
                });
            });
        }).catch(function () { throw captchaError(BLOCKED); });
    }

    /* ── The picture puzzle (Google's v2 "Invisible reCAPTCHA badge" key) ──
       One hidden widget per page, its anchor in the middle of the screen so
       Google's puzzle pops up there (.jcc-puzzle in jc-captcha.css). Google
       has no "closed" callback: its puzzle frame showing, then hiding again
       with no answer, means the person closed it. */
    var puzzleWidget = null, puzzleRun = null;
    var puzzleOn = { answer: function () {}, error: function () {} };

    function puzzle() {
        if (!enabled || !cfg.puzzle) return Promise.reject(captchaError(FAIL));
        if (puzzleRun) return puzzleRun;   // already showing
        puzzleRun = loadApi().then(function (g) {
            return new Promise(function (resolve, reject) {
                var settled = false, shown = false, watch = 0, started = Date.now();
                function done(fn, value) {
                    if (settled) return;
                    settled = true;
                    clearInterval(watch);
                    fn(value);
                }
                puzzleOn = {
                    answer: function (t) { if (t) done(resolve, t); else done(reject, captchaError(FAIL)); },
                    error: function () { done(reject, captchaError(BLOCKED)); }
                };
                g.ready(function () {
                    try {
                        if (puzzleWidget === null) {
                            var holder = document.createElement('div');
                            holder.className = 'jcc-puzzle';
                            holder.setAttribute('aria-hidden', 'true');
                            document.body.appendChild(holder);
                            puzzleWidget = g.render(holder, {
                                sitekey: cfg.puzzle, size: 'invisible', badge: 'inline',
                                callback: function (t) { puzzleOn.answer(t); },
                                'error-callback': function () { puzzleOn.error(); }
                            });
                        } else {
                            g.reset(puzzleWidget);
                        }
                        g.execute(puzzleWidget);
                    } catch (e) {
                        done(reject, captchaError(BLOCKED));
                        return;
                    }
                    watch = setInterval(function () {
                        var frame = document.querySelector('iframe[src*="/recaptcha/api2/bframe"]');
                        var box = frame && frame.parentNode && frame.parentNode.parentNode;
                        var visible = !!box && getComputedStyle(box).visibility === 'visible';
                        if (visible) shown = true;
                        else if (shown) done(reject, captchaError(CLOSED));
                        else if (Date.now() - started > 30000) done(reject, captchaError(BLOCKED));
                    }, 250);
                });
            });
        }, function () { throw captchaError(BLOCKED); });
        var clear = function () { puzzleRun = null; };
        puzzleRun.then(clear, clear);
        return puzzleRun;
    }

    /* ── One protected submit: v3 token, then the puzzle if asked ───────── */
    function send(action, post, onPuzzle) {
        var rounds = 0;
        function answer(data) {
            if (!data || !data.puzzle) return data;
            // At most twice (an answer that expired gets one more go)
            if (!cfg.puzzle || ++rounds > 2) return { success: false, message: FAIL };
            if (typeof onPuzzle === 'function') onPuzzle();
            return puzzle().then(function (t) {
                return post({ recaptcha_puzzle: t });
            }).then(answer);
        }
        return token(action).then(function (t) {
            return post({ recaptcha_token: t });
        }).then(answer);
    }

    // Load Google's script ahead of time so the first submit is quick.
    // v3 also scores better when it has watched the visit for a moment.
    function prime() {
        if (enabled) loadApi().catch(function () { /* the submit explains it */ });
    }

    // 'lazy' (homepage): wait until a [data-jcc-prime] form is near the
    // viewport or focused, so visitors who never scroll there don't pay for it.
    function primeLazily() {
        var targets = document.querySelectorAll('[data-jcc-prime]');
        var primed = false;
        var go = function () { if (!primed) { primed = true; prime(); } };
        if (!targets.length) { go(); return; }
        Array.prototype.forEach.call(targets, function (el) {
            el.addEventListener('focusin', go, { once: true });
            if ('IntersectionObserver' in window) {
                var io = new IntersectionObserver(function (entries) {
                    if (entries.some(function (en) { return en.isIntersecting; })) { go(); io.disconnect(); }
                }, { rootMargin: '400px 0px' });
                io.observe(el);
            } else {
                go();
            }
        });
    }

    if (enabled) {
        // Google's own badge on this page (jcCaptchaAssets 'badge'; jc-captcha.css)
        if (cfg.badge) document.documentElement.classList.add('jcc-badge-on');
        if (cfg.prime !== 'lazy') prime();
        else if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', primeLazily);
        else primeLazily();
    }

    window.JcCaptcha = { enabled: enabled, send: send, token: token, puzzle: puzzle, prime: prime };
})();
