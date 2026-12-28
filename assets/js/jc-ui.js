/* ════════════════════════════════════════════════════════════════════════
   JC UI — one theme system for every logged-in shell (loaded by
   includes/ui_head.php as a normal, blocking <head> script so the theme is
   applied before first paint — no light flash).

   - One localStorage key: "jcf-theme" ("light" | "dark").
   - The old per-role keys (jcf-pm-theme, jcf-ba-theme, jcf-trainer-theme,
     jcf-member-theme) are migrated once (first one found, in that order)
     and then removed.
   - Every #themeToggle (and any [data-jc-theme-toggle]) toggles the theme;
     #themeIcon shows fa-moon / fa-sun.
   - Pages that must react (e.g. re-draw charts) listen for the
     "jc:themechange" window event: e.detail.theme.
   API: window.jcGetTheme(), window.jcSetTheme('light'|'dark'), window.jcToggleTheme()
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    var KEY = 'jcf-theme';
    var OLD_KEYS = ['jcf-pm-theme', 'jcf-ba-theme', 'jcf-trainer-theme', 'jcf-member-theme'];
    var root = document.documentElement;

    function valid(t) { return t === 'dark' || t === 'light'; }

    function readSaved() {
        try {
            var t = localStorage.getItem(KEY);
            if (!valid(t)) {
                t = null;
                for (var i = 0; i < OLD_KEYS.length && !t; i++) {
                    var v = localStorage.getItem(OLD_KEYS[i]);
                    if (valid(v)) t = v;
                }
                if (t) localStorage.setItem(KEY, t);
            }
            for (var j = 0; j < OLD_KEYS.length; j++) localStorage.removeItem(OLD_KEYS[j]);
            return t || 'light';
        } catch (e) {
            return 'light';
        }
    }

    function syncIcon(theme) {
        var icon = document.getElementById('themeIcon');
        if (icon) icon.className = theme === 'dark' ? 'fas fa-sun' : 'fas fa-moon';
    }

    function setTheme(theme) {
        if (!valid(theme)) theme = 'light';
        // PM/BA: no transitions while the colours flip (CSS scoped to html.jc-staff)
        root.classList.add('jc-theme-switching');
        requestAnimationFrame(function () { requestAnimationFrame(function () { root.classList.remove('jc-theme-switching'); }); });
        root.setAttribute('data-theme', theme);
        try { localStorage.setItem(KEY, theme); } catch (e) {}
        syncIcon(theme);
        try { window.dispatchEvent(new CustomEvent('jc:themechange', { detail: { theme: theme } })); } catch (e) {}
    }

    window.jcGetTheme    = function () { return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; };
    window.jcSetTheme    = setTheme;
    window.jcToggleTheme = function () { setTheme(window.jcGetTheme() === 'dark' ? 'light' : 'dark'); };

    // Before first paint: apply the saved theme (no event — nothing is rendered yet).
    root.setAttribute('data-theme', readSaved());

    document.addEventListener('DOMContentLoaded', function () {
        syncIcon(window.jcGetTheme());
        document.querySelectorAll('#themeToggle, [data-jc-theme-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function (e) { e.preventDefault(); window.jcToggleTheme(); });
        });
    });
})();

/* ════════════════════════════════════════════════════════════════════════
   COMPONENTS — PM + BA design system (API in docs/ui_progress.md).
   Helpers (jcFormat, jcToast, jcConfirm, jcAlert, jcChart …) are defined
   everywhere; everything that changes existing markup or behaviour (moving
   modals to <body>, auto-init of tables/tooltips, modal focus + unsaved-
   changes guard) only runs when <html> has class "jc-staff" (PM/BA shells),
   so trainer/member pages behave exactly as before.
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';
    var doc = document, root = doc.documentElement;
    function isStaff() { return root.classList.contains('jc-staff'); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function cssVar(name) { return getComputedStyle(root).getPropertyValue(name).trim(); }
    function ssGet(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
    function ssSet(k, v) { try { if (v === null) sessionStorage.removeItem(k); else sessionStorage.setItem(k, v); } catch (e) {} }
    window.jcEsc = esc;

    /* ── Formats: ₱1,200.00 · ₱12.4k (chart axes) · Sep 29, 2026 · Sep 29, 2026 · 7:04 AM ── */
    var MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    function toDate(d) {
        if (d instanceof Date) return d;
        if (d == null || d === '') return null;
        if (typeof d === 'number') return new Date(d);
        var s = String(d);
        if (/^\d{4}-\d{2}-\d{2}$/.test(s)) s += 'T00:00:00';
        var dt = new Date(s.replace(' ', 'T'));
        return isNaN(dt) ? null : dt;
    }
    var jcFormat = {
        money: function (n) {
            n = Number(n) || 0;
            return (n < 0 ? '-₱' : '₱') + Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },
        moneyCompact: function (n) {
            n = Number(n) || 0;
            var a = Math.abs(n), s = n < 0 ? '-₱' : '₱';
            if (a >= 1e6) return s + (a / 1e6).toFixed(1).replace(/\.0$/, '') + 'M';
            if (a >= 1e3) return s + (a / 1e3).toFixed(1).replace(/\.0$/, '') + 'k';
            return s + Math.round(a);
        },
        number: function (n, dec) {
            dec = dec || 0;
            return (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec });
        },
        compact: function (n) {
            n = Number(n) || 0; var a = Math.abs(n);
            if (a >= 1e6) return (n / 1e6).toFixed(1).replace(/\.0$/, '') + 'M';
            if (a >= 1e3) return (n / 1e3).toFixed(1).replace(/\.0$/, '') + 'k';
            return String(Math.round(n * 10) / 10);
        },
        pct: function (n, dec) { return jcFormat.number(n, dec || 0) + '%'; },
        date: function (d) {
            var dt = toDate(d); if (!dt) return '—';
            return MON[dt.getMonth()] + ' ' + dt.getDate() + ', ' + dt.getFullYear();
        },
        time: function (d) {
            var dt = toDate(d); if (!dt) return '—';
            var h = dt.getHours(), m = dt.getMinutes();
            return ((h % 12) || 12) + ':' + (m < 10 ? '0' : '') + m + ' ' + (h < 12 ? 'AM' : 'PM');
        },
        dateTime: function (d) {
            var dt = toDate(d); if (!dt) return '—';
            return jcFormat.date(dt) + ' · ' + jcFormat.time(dt);
        }
    };
    window.jcFormat = jcFormat;

    /* ── Tooltips: any [data-jc-tip] (icon buttons get it from their title) ── */
    var tipEl = null, tipFor = null;
    function tipShow(t) {
        var text = t.getAttribute('data-jc-tip');
        if (!text) return;
        if (!tipEl) { tipEl = doc.createElement('div'); tipEl.className = 'jc-tip'; tipEl.setAttribute('role', 'tooltip'); doc.body.appendChild(tipEl); }
        tipFor = t;
        tipEl.textContent = text;
        tipEl.style.left = '-9999px'; tipEl.style.top = '0px';
        tipEl.classList.add('is-on');
        var r = t.getBoundingClientRect(), w = tipEl.offsetWidth, h = tipEl.offsetHeight;
        var top = r.top - h - 8; if (top < 8) top = r.bottom + 8;
        var left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2));
        tipEl.style.left = left + 'px'; tipEl.style.top = top + 'px';
    }
    function tipHide() { if (tipEl) tipEl.classList.remove('is-on'); tipFor = null; }
    // .jc-table--fixed ends long cell text in an ellipsis — hovering a cut line shows it in full
    function tipCut(target) {
        var cell = target.closest('.jc-table--fixed td');
        if (!cell || cell.classList.contains('jc-col-actions')) return;
        var el = target.closest('.jc-cell-text > *, .jc-truncate, .jc-badge, td > div');
        if (!el || !cell.contains(el) || el.classList.contains('jc-cell-primary')) el = cell;
        if (el.hasAttribute('data-jc-tip') || el.hasAttribute('title')) return;
        if (el.scrollWidth - el.clientWidth > 1) el.setAttribute('data-jc-tip', el.textContent.trim());
    }
    doc.addEventListener('mouseover', function (e) {
        if (e.target.closest) tipCut(e.target);
        var t = e.target.closest && e.target.closest('[data-jc-tip]');
        if (t && t !== tipFor) tipShow(t);
        else if (!t && tipFor) tipHide();
    });
    doc.addEventListener('focusin', function (e) { var t = e.target.closest && e.target.closest('[data-jc-tip]'); if (t) tipShow(t); });
    doc.addEventListener('focusout', tipHide);
    doc.addEventListener('click', function () { tipHide(); }, true);
    window.addEventListener('scroll', tipHide, true);
    function prepTips(scope) {
        scope.querySelectorAll('.jc-btn--icon[title], [data-jc-tip-title][title]').forEach(function (b) {
            var t = b.getAttribute('title');
            b.setAttribute('data-jc-tip', t);
            if (!b.getAttribute('aria-label')) b.setAttribute('aria-label', t);
            b.removeAttribute('title');
        });
    }

    /* ── Row menus: <div class="jc-menu"><button data-jc-menu>…</button><div class="jc-menu-list">…</div></div> ── */
    var openMenu = null;
    function closeMenu() {
        if (!openMenu) return;
        openMenu.list.classList.remove('is-open');
        openMenu.btn.setAttribute('aria-expanded', 'false');
        openMenu = null;
    }
    function positionMenu(m) {
        var r = m.btn.getBoundingClientRect(), l = m.list;
        var w = l.offsetWidth, h = l.offsetHeight;
        var top = r.bottom + 4; if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 4);
        var left = Math.max(8, Math.min(window.innerWidth - w - 8, r.right - w));
        l.style.top = top + 'px'; l.style.left = left + 'px';
    }
    doc.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('[data-jc-menu]');
        if (btn) {
            e.preventDefault(); e.stopPropagation();
            var list = btn.parentElement.querySelector('.jc-menu-list');
            if (!list) return;
            if (openMenu && openMenu.list === list) { closeMenu(); return; }
            closeMenu();
            openMenu = { btn: btn, list: list };
            list.classList.add('is-open');
            btn.setAttribute('aria-expanded', 'true');
            positionMenu(openMenu);
            var first = list.querySelector('.jc-menu-item'); if (first) first.focus({ preventScroll: true });
            return;
        }
        if (openMenu && (!e.target.closest('.jc-menu-list') || e.target.closest('.jc-menu-item'))) closeMenu();
    });
    doc.addEventListener('keydown', function (e) {
        if (!openMenu) return;
        if (e.key === 'Escape') { var b = openMenu.btn; closeMenu(); b.focus(); e.stopPropagation(); return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            var items = Array.prototype.slice.call(openMenu.list.querySelectorAll('.jc-menu-item'));
            var i = items.indexOf(doc.activeElement);
            i = e.key === 'ArrowDown' ? (i + 1) % items.length : (i - 1 + items.length) % items.length;
            if (items[i]) items[i].focus(); e.preventDefault();
        }
    }, true);
    window.addEventListener('resize', closeMenu);
    window.addEventListener('scroll', function (e) { if (openMenu && !openMenu.list.contains(e.target)) closeMenu(); }, true);

    /* ── Button loading: spinner replaces the icon, width stays, disabled ── */
    window.jcBtnLoading = function (btn, on) {
        if (!btn) return;
        if (on) {
            if (btn._jcHtml != null) return;
            btn._jcHtml = btn.innerHTML;
            btn.style.width = btn.getBoundingClientRect().width + 'px';
            var icon = btn.querySelector('i');
            if (icon) icon.outerHTML = '<span class="jc-spinner" aria-hidden="true"></span>';
            else btn.innerHTML = '<span class="jc-spinner" aria-hidden="true"></span>';
            btn.disabled = true; btn.classList.add('is-loading'); btn.setAttribute('aria-busy', 'true');
        } else {
            if (btn._jcHtml == null) return;
            btn.innerHTML = btn._jcHtml; btn._jcHtml = null;
            btn.style.width = ''; btn.disabled = false; btn.classList.remove('is-loading'); btn.removeAttribute('aria-busy');
        }
    };

    /* ── Toasts: bottom-right (top-centre on phones), max 3, 4s (errors stay) ── */
    var TOAST_ICON = { success: 'fa-circle-check', warning: 'fa-triangle-exclamation', error: 'fa-circle-exclamation', info: 'fa-circle-info' };
    window.jcToast = function (message, type) {
        if (message && typeof message === 'object') { type = message.type; message = message.message; }
        type = { danger: 'error', err: 'error', ok: 'success' }[type] || type;
        if (!TOAST_ICON[type]) type = 'info';
        var stack = doc.querySelector('.jc-toast-stack');
        if (!stack) { stack = doc.createElement('div'); stack.className = 'jc-toast-stack'; stack.setAttribute('aria-live', 'polite'); doc.body.appendChild(stack); }
        while (stack.children.length >= 3) stack.removeChild(stack.firstElementChild);
        var t = doc.createElement('div');
        t.className = 'jc-toast jc-toast--' + type;
        t.setAttribute('role', type === 'error' ? 'alert' : 'status');
        t.innerHTML = '<i class="fa-solid ' + TOAST_ICON[type] + '" aria-hidden="true"></i><div class="jc-toast-msg"></div>' +
                      '<button type="button" class="jc-toast-close" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>';
        t.querySelector('.jc-toast-msg').textContent = String(message == null ? '' : message);
        function close() { t.classList.remove('is-in'); setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 160); }
        t.querySelector('.jc-toast-close').addEventListener('click', close);
        stack.appendChild(t);
        requestAnimationFrame(function () { t.classList.add('is-in'); });
        if (type !== 'error') setTimeout(close, 4000);
        return t;
    };

    /* ── jcConfirm(opts) → Promise<bool>, jcAlert(opts) → Promise ──
       opts: title, text | html, confirmText, cancelText, variant ('warning'|'danger'|'info'|'success'), icon */
    var DIALOG_ICON = { warning: 'fa-triangle-exclamation', danger: 'fa-trash-can', info: 'fa-circle-info', success: 'fa-circle-check' };
    function dialog(opts, isAlert) {
        if (typeof opts === 'string') opts = { text: opts };
        opts = opts || {};
        var variant = opts.variant || (opts.danger ? 'danger' : (isAlert ? 'info' : 'warning'));
        var icon = opts.icon || DIALOG_ICON[variant] || DIALOG_ICON.info;
        var title = opts.title || (isAlert ? 'Notice' : 'Are you sure?');
        var okText = opts.confirmText || (isAlert ? 'OK' : 'Confirm');
        return new Promise(function (resolve) {
            if (typeof bootstrap === 'undefined') {
                var plain = title + (opts.text ? '\n\n' + opts.text : '');
                if (isAlert) { window.alert(plain); resolve(true); } else resolve(window.confirm(plain));
                return;
            }
            var id = 'jcDlg' + Date.now();
            var el = doc.createElement('div');
            el.className = 'modal fade jc-dialog';
            el.tabIndex = -1;
            el.setAttribute('role', isAlert ? 'alertdialog' : 'dialog');
            el.setAttribute('aria-modal', 'true');
            el.setAttribute('aria-labelledby', id + 't');
            el.innerHTML =
                '<div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content jc-modal">' +
                  '<div class="jc-modal-body jc-dialog-body">' +
                    '<div class="jc-dialog-icon jc-dialog-icon--' + esc(variant) + '"><i class="fa-solid ' + esc(icon) + '" aria-hidden="true"></i></div>' +
                    '<h2 class="jc-dialog-title" id="' + id + 't">' + esc(title) + '</h2>' +
                    (opts.html ? '<div class="jc-dialog-text">' + opts.html + '</div>' : (opts.text ? '<p class="jc-dialog-text">' + esc(opts.text) + '</p>' : '')) +
                  '</div>' +
                  '<div class="jc-modal-footer">' +
                    (isAlert ? '' : '<button type="button" class="jc-btn jc-btn--secondary" data-jc-act="cancel">' + esc(opts.cancelText || 'Cancel') + '</button>') +
                    '<button type="button" class="jc-btn jc-btn--primary" data-jc-act="ok">' + esc(okText) + '</button>' +
                  '</div>' +
                '</div></div>';
            // a dialog opened from a modal must work inside the jc-staff scope even on non-staff pages
            if (!isStaff()) el.classList.add('jc-staff');
            doc.body.appendChild(el);
            var result = false;
            var m = new bootstrap.Modal(el, { backdrop: true, keyboard: true });
            el.addEventListener('click', function (e) {
                var b = e.target.closest('[data-jc-act]'); if (!b) return;
                result = b.getAttribute('data-jc-act') === 'ok'; m.hide();
            });
            el.addEventListener('shown.bs.modal', function () {
                var f = el.querySelector(variant === 'danger' && !isAlert ? '[data-jc-act="cancel"]' : '[data-jc-act="ok"]');
                if (f) f.focus();
            });
            el.addEventListener('hidden.bs.modal', function () { m.dispose(); el.remove(); resolve(isAlert ? true : result); });
            var stacked = doc.querySelectorAll('.modal.show').length > 0;
            m.show();
            if (stacked) {
                el.style.zIndex = 1075;
                var bds = doc.querySelectorAll('.modal-backdrop'); if (bds.length) bds[bds.length - 1].style.zIndex = 1070;
            }
        });
    }
    window.jcConfirm = function (opts) { return dialog(opts, false); };
    window.jcAlert = function (opts) { return dialog(opts, true); };

    /* ── Modals (PM/BA): moved to <body> so the blurred backdrop covers the
          whole viewport; focus in/out; Escape/backdrop/Cancel respect an
          in-flight submit and ask before discarding typed changes ── */
    function adoptModals(scope) {
        if (!isStaff()) return;
        (scope || doc).querySelectorAll('.modal').forEach(function (m) {
            // !isConnected: a stale copy this same pass already removed (the list is a snapshot).
            // Adopting it again would put the old modal back and drop the fresh one.
            if (!m.isConnected || m.parentElement === doc.body || m.closest('form') || m.hasAttribute('data-jc-keep')) return;
            if (m.id) {
                // a re-loaded fragment brings a fresh copy: drop the stale one
                doc.querySelectorAll('body > .modal[data-jc-adopted]').forEach(function (old) {
                    if (old !== m && old.id === m.id && !old.classList.contains('show')) old.remove();
                });
            }
            m.setAttribute('data-jc-adopted', '1');
            doc.body.appendChild(m);
        });
    }
    window.jcAdoptModals = adoptModals;
    function topModal() { var s = doc.querySelectorAll('.modal.show'); return s.length ? s[s.length - 1] : null; }
    // in flight = a loading button (jcBtnLoading / legacy "fa-spinner" swap) or [data-jc-busy];
    // a submit that is merely disabled (e.g. waiting for a confirmation tick) does not count
    function isSubmitting(m) { return !!m.querySelector('.jc-btn.is-loading, [aria-busy="true"], [data-jc-busy], button[disabled] .fa-spinner, button[disabled] .jc-spinner'); }
    function isDirty(m) { return !!m._jcDirty && !m._jcSubmitted && !m.hasAttribute('data-jc-nodirty'); }
    function guardedClose(m, e) {
        if (isSubmitting(m)) { e.preventDefault(); e.stopPropagation(); return; }
        if (isDirty(m)) {
            e.preventDefault(); e.stopPropagation();
            window.jcConfirm({ title: 'Discard changes?', text: 'You have unsaved changes in this form.', confirmText: 'Discard changes', cancelText: 'Keep editing', variant: 'warning' })
                .then(function (ok) { if (ok) { m._jcDirty = false; var i = bootstrap.Modal.getInstance(m); if (i) i.hide(); } });
        }
    }
    doc.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !isStaff()) return;
        var m = topModal(); if (!m || m.classList.contains('jc-dialog')) return;
        guardedClose(m, e);
    }, true);
    doc.addEventListener('mousedown', function (e) {
        if (!isStaff()) return;
        var m = e.target; if (!m.classList || !m.classList.contains('modal') || !m.classList.contains('show') || m.classList.contains('jc-dialog')) return;
        guardedClose(m, e);
    }, true);
    doc.addEventListener('click', function (e) {
        if (!isStaff()) return;
        var b = e.target.closest && e.target.closest('[data-bs-dismiss="modal"]'); if (!b) return;
        var m = b.closest('.modal'); if (!m || m.classList.contains('jc-dialog')) return;
        guardedClose(m, e);
    }, true);
    doc.addEventListener('input', function (e) { if (!e.isTrusted) return; var m = e.target.closest && e.target.closest('.modal'); if (m) m._jcDirty = true; }, true);
    doc.addEventListener('change', function (e) { if (!e.isTrusted) return; var m = e.target.closest && e.target.closest('.modal'); if (m) m._jcDirty = true; }, true);
    doc.addEventListener('submit', function (e) { var m = e.target.closest && e.target.closest('.modal'); if (m) m._jcSubmitted = true; }, true);
    doc.addEventListener('show.bs.modal', function (e) {
        if (!isStaff()) return;
        var m = e.target; m._jcDirty = false; m._jcSubmitted = false;
        if (!m._jcReturn) m._jcReturn = doc.activeElement;
    });
    doc.addEventListener('shown.bs.modal', function (e) {
        var m = e.target;
        if (!isStaff() || m.classList.contains('jc-dialog') || m.hasAttribute('data-jc-nofocus')) return;
        var f = m.querySelector('.jc-modal-body input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), .jc-modal-body select:not([disabled]), .jc-modal-body textarea:not([disabled]):not([readonly])');
        if (f && f.offsetParent !== null) f.focus({ preventScroll: true });
    });
    doc.addEventListener('hidden.bs.modal', function (e) {
        if (!isStaff()) return;
        var m = e.target, r = m._jcReturn; m._jcReturn = null;
        if (r && r.isConnected && typeof r.focus === 'function' && !topModal()) { try { r.focus({ preventScroll: true }); } catch (x) {} }
    });

    /* ── Pagination markup (same as PHP jcPagination()) ── */
    function pageList(cur, total) {
        var out = [], i;
        if (total <= 5) { for (i = 1; i <= total; i++) out.push(i); return out; }
        if (cur <= 3) return [1, 2, 3, 4, '…', total];
        if (cur >= total - 2) return [1, '…', total - 3, total - 2, total - 1, total];
        return [1, '…', cur - 1, cur, cur + 1, '…', total];
    }
    function pagerHtml(cur, total, hrefFn) {
        function a(p, label, cls, aria) {
            var dis = p < 1 || p > total || p === cur && cls !== 'jc-pg-num';
            if (hrefFn) return dis ? '<span class="jc-pg ' + cls + ' is-disabled" aria-hidden="true">' + label + '</span>'
                                   : '<a class="jc-pg ' + cls + '" href="' + esc(hrefFn(p)) + '" data-jc-nav' + (aria ? ' aria-label="' + aria + '"' : '') + '>' + label + '</a>';
            return '<button type="button" class="jc-pg ' + cls + '" data-page="' + p + '"' + (dis ? ' disabled' : '') + (aria ? ' aria-label="' + aria + '"' : '') + '>' + label + '</button>';
        }
        var h = a(cur - 1, '<i class="fa-solid fa-chevron-left"></i>', 'jc-pg-prev', 'Previous page');
        pageList(cur, total).forEach(function (p) {
            if (p === '…') { h += '<span class="jc-pg-gap">…</span>'; return; }
            if (p === cur) h += '<span class="jc-pg jc-pg-num is-current" aria-current="page">' + p + '</span>';
            else h += a(p, String(p), 'jc-pg-num', 'Page ' + p);
        });
        h += '<span class="jc-pager-compact">Page ' + cur + ' of ' + total + '</span>';
        h += a(cur + 1, '<i class="fa-solid fa-chevron-right"></i>', 'jc-pg-next', 'Next page');
        return h;
    }
    window.jcPagerHtml = pagerHtml;

    /* ── Search boxes filter as you type: rows already on the page re-filter almost at once,
          a server search waits for a short pause in typing (Enter goes right away) ── */
    var SEARCH_DELAY_CLIENT = 180, SEARCH_DELAY_SERVER = 300;

    /* ── Client tables: <table class="jc-table" data-jc-table [data-per-page] [data-noun]> ── */
    function cellVal(row, idx) {
        var c = row.cells[idx]; if (!c) return '';
        if (c.hasAttribute('data-sort')) return c.getAttribute('data-sort');
        return c.textContent.trim();
    }
    function toNum(s) {
        if (s === '' || s == null) return null;
        var t = String(s).replace(/[₱,%\s]/g, '');
        if (/^-?\d+(\.\d+)?$/.test(t)) return parseFloat(t);
        return null;
    }
    function initClientTable(table) {
        if (table._jcT) return;
        var card = table.closest('.jc-table-card') || table.closest('.jc-card') || table.parentElement;
        var tbody = table.tBodies[0]; if (!tbody) return;
        function dataRows() {
            return Array.prototype.slice.call(tbody.rows).filter(function (r) {
                return !r.classList.contains('jc-table-empty') && !r.classList.contains('jc-table-skel') && !r.hasAttribute('data-jc-static');
            });
        }
        var rows = dataRows();
        var serverEmpty = tbody.querySelector('tr.jc-table-empty');
        var cols = table.tHead ? table.tHead.rows[0].cells.length : (rows[0] ? rows[0].cells.length : 1);
        var st = { q: '', page: 1, per: parseInt(table.getAttribute('data-per-page'), 10) || 10, col: -1, dir: 1 };
        var stateKey = table.id ? 'jc-table:' + table.id : null;
        var T = table._jcT = { rows: rows, st: st };
        rows.forEach(function (r) { r._jcText = r.textContent.toLowerCase().replace(/\s+/g, ' '); });
        var search = card.querySelector('[data-jc-search]');
        var clear = search && search.parentElement.querySelector('.jc-search-clear');
        var countEl = card.querySelector('[data-jc-count]');
        var filters = card.querySelectorAll('[data-jc-filter]');
        var wrap = table.closest('.jc-table-wrap') || table;
        var footer = wrap.nextElementSibling && wrap.nextElementSibling.classList.contains('jc-table-footer') ? wrap.nextElementSibling : null;
        if (!footer && !table.hasAttribute('data-no-footer')) {
            footer = doc.createElement('div'); footer.className = 'jc-table-footer';
            wrap.parentNode.insertBefore(footer, wrap.nextSibling);
        }
        var emptyRow = doc.createElement('tr'); emptyRow.className = 'jc-table-empty'; emptyRow.hidden = true; emptyRow.setAttribute('data-jc-own', '');
        emptyRow.innerHTML = '<td colspan="' + cols + '"><div class="jc-empty"><i class="fa-solid ' + esc(table.getAttribute('data-empty-icon') || 'fa-magnifying-glass') + '" aria-hidden="true"></i>' +
            '<p class="jc-empty-title">' + esc(table.getAttribute('data-empty-title') || 'No results found') + '</p>' +
            '<p class="jc-empty-text">' + esc(table.getAttribute('data-empty-text') || 'Try a different search or filter.') + '</p>' +
            '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-jc-clear hidden>Clear filters</button></div></td>';
        tbody.appendChild(emptyRow);
        // sortable headers
        if (table.tHead && !table.hasAttribute('data-no-sort')) {
            Array.prototype.forEach.call(table.tHead.rows[0].cells, function (th, i) {
                if (th.classList.contains('jc-col-actions') || th.hasAttribute('data-nosort') || !th.textContent.trim()) return;
                th.classList.add('is-sortable');
                th.setAttribute('aria-sort', 'none');
                th.innerHTML = '<button type="button" class="jc-sort">' + th.innerHTML + '<i class="fa-solid fa-sort jc-sort-icon" aria-hidden="true"></i></button>';
                th.querySelector('.jc-sort').addEventListener('click', function () {
                    st.dir = st.col === i ? -st.dir : 1; st.col = i; st.page = 1; render();
                });
            });
        }
        function matches(r) {
            if (st.q && r._jcText.indexOf(st.q) === -1) return false;
            for (var k = 0; k < filters.length; k++) {
                var f = filters[k], v = f.value; if (!v) continue;
                var key = f.getAttribute('data-jc-filter');
                var have = r.getAttribute('data-' + key);
                if (have == null && /^\d+$/.test(key)) have = cellVal(r, parseInt(key, 10));
                if (String(have).toLowerCase() !== String(v).toLowerCase()) return false;
            }
            return true;
        }
        function render() {
            var list = rows.filter(matches);
            if (st.col >= 0) {
                var i = st.col;
                list.sort(function (a, b) {
                    var x = cellVal(a, i), y = cellVal(b, i), nx = toNum(x), ny = toNum(y);
                    var c = (nx !== null && ny !== null) ? nx - ny : x.localeCompare(y, undefined, { numeric: true, sensitivity: 'base' });
                    return c * st.dir;
                });
                list.forEach(function (r) { tbody.insertBefore(r, emptyRow); });
            }
            if (table.tHead) Array.prototype.forEach.call(table.tHead.rows[0].cells, function (th, j) {
                var on = j === st.col; th.classList.toggle('is-sorted', on);
                if (th.classList.contains('is-sortable')) th.setAttribute('aria-sort', on ? (st.dir > 0 ? 'ascending' : 'descending') : 'none');
                var ic = th.querySelector('.jc-sort-icon');
                if (ic) ic.className = 'fa-solid ' + (on ? (st.dir > 0 ? 'fa-arrow-up' : 'fa-arrow-down') : 'fa-sort') + ' jc-sort-icon';
            });
            var n = list.length, pages = Math.max(1, Math.ceil(n / st.per));
            if (st.page > pages) st.page = pages;
            var from = (st.page - 1) * st.per, to = Math.min(n, from + st.per);
            var shown = new Set(list.slice(from, to));
            rows.forEach(function (r) { r.hidden = !shown.has(r); });
            var filtered = !!st.q || Array.prototype.some.call(filters, function (f) { return !!f.value; });
            var loading = !!tbody.querySelector('tr.jc-table-skel'); // skeleton rows until the script fills the table
            emptyRow.hidden = loading || n > 0 || (!!serverEmpty && !filtered);
            if (serverEmpty) serverEmpty.hidden = filtered || rows.length > 0;
            var clr = emptyRow.querySelector('[data-jc-clear]'); if (clr) clr.hidden = !filtered;
            if (countEl) {
                var noun = n === 1 ? (countEl.getAttribute('data-noun') || 'result') : (countEl.getAttribute('data-nouns') || (countEl.getAttribute('data-noun') || 'result') + 's');
                countEl.textContent = n.toLocaleString('en-US') + ' ' + noun;
            }
            if (footer) {
                footer.innerHTML =
                    '<div class="jc-table-info">' + (n ? 'Showing ' + (from + 1).toLocaleString('en-US') + '–' + to.toLocaleString('en-US') + ' of ' + n.toLocaleString('en-US') : 'Showing 0 of 0') + '</div>' +
                    '<div class="jc-table-nav"><label class="jc-rows">Rows <select class="jc-select">' +
                        [5, 10, 25, 50].filter(function (v) { return v !== 5 || st.per === 5 || table.getAttribute('data-per-page') === '5'; }).map(function (v) { return '<option' + (v === st.per ? ' selected' : '') + '>' + v + '</option>'; }).join('') +
                    '</select></label><nav class="jc-pager" aria-label="Pagination">' + pagerHtml(st.page, pages) + '</nav></div>';
            }
            if (stateKey) ssSet(stateKey, JSON.stringify({ per: st.per }));
        }
        if (stateKey) { try { var saved = JSON.parse(ssGet(stateKey) || 'null'); if (saved && saved.per) st.per = saved.per; } catch (e) {} }
        if (footer) {
            footer.addEventListener('click', function (e) { var b = e.target.closest('[data-page]'); if (!b || b.disabled) return; st.page = parseInt(b.getAttribute('data-page'), 10); render(); });
            footer.addEventListener('change', function (e) { if (e.target.tagName === 'SELECT') { st.per = parseInt(e.target.value, 10) || 10; st.page = 1; render(); } });
        }
        emptyRow.addEventListener('click', function (e) {
            if (!e.target.closest('[data-jc-clear]')) return;
            st.q = ''; if (search) { search.value = ''; if (clear) clear.hidden = true; }
            filters.forEach(function (f) { f.value = ''; }); st.page = 1; render();
        });
        var timer = null;
        if (search && !search._jcBound) {
            search._jcBound = true;
            search.addEventListener('input', function () {
                if (clear) clear.hidden = !search.value;
                clearTimeout(timer);
                timer = setTimeout(function () { st.q = search.value.trim().toLowerCase(); st.page = 1; render(); }, SEARCH_DELAY_CLIENT);
            });
            function clearSearch() { clearTimeout(timer); search.value = ''; if (clear) clear.hidden = true; st.q = ''; st.page = 1; render(); search.focus(); }
            search.addEventListener('keydown', function (e) { if (e.key === 'Escape' && search.value) { e.preventDefault(); e.stopPropagation(); clearSearch(); } });
            if (clear) clear.addEventListener('click', clearSearch);
        }
        filters.forEach(function (f) { f.addEventListener('change', function () { st.page = 1; render(); }); });
        T.render = render;
        T.refresh = function () {
            // a script may have replaced the whole tbody content (incl. our empty row)
            tbody.querySelectorAll('tr.jc-table-skel').forEach(function (r) { r.remove(); });
            if (emptyRow.parentNode !== tbody) tbody.appendChild(emptyRow);
            serverEmpty = tbody.querySelector('tr.jc-table-empty:not([data-jc-own])');
            rows = T.rows = dataRows();
            rows.forEach(function (r) { r._jcText = r.textContent.toLowerCase().replace(/\s+/g, ' '); });
            render();
        };
        render();
    }
    /** Re-scan a client table after rows were added/removed by script. */
    window.jcTableRefresh = function (table) {
        if (typeof table === 'string') table = doc.getElementById(table);
        if (!table) return;
        if (table._jcT) table._jcT.refresh(); else initClientTable(table);
    };

    /* ── Server tables: <form data-jc-server> toolbar + jcPagination() footer ── */
    function jcNavigate(url, from) {
        var live = from && from.closest && from.closest('[data-jc-live]');
        if (live && window.fetch && window.DOMParser && window.URL && livePageUrl(live, url)) { liveLoad(live, url, from); return; }
        navigateFull(url, from);
    }
    // only a link back to the live page itself swaps in place; another page loads normally
    function livePageUrl(root, url) {
        var cur = root.getAttribute('data-jc-url');
        if (!cur) return true;
        try { return new URL(url, location.href).pathname === new URL(cur, location.href).pathname; } catch (e) { return false; }
    }
    function navigateFull(url, from) {
        var inShell = from && from.closest && from.closest('#content-area') && typeof window.loadContent === 'function';
        if (inShell) window.loadContent(url); else window.location.assign(url);
    }
    window.jcNavigate = jcNavigate;

    /* ── Live pages: inside a [data-jc-live="name"] root, every filter / pill / sort / page
       navigation fetches the new view and swaps only its [data-jc-part] elements (matched
       by name) — no reload, no fade, no scroll jump. Controls outside a part (a table
       toolbar's search + selects) stay where they are and are re-synced from the new URL.
       The root fires 'jc:live' after each swap (redraw charts there). Anything unexpected
       falls back to a normal load. ── */
    function liveLoad(root, url, from) {
        var seq = root._jcLiveSeq = (root._jcLiveSeq || 0) + 1;
        if (root._jcLiveAbort) root._jcLiveAbort.abort();
        var ctrl = window.AbortController ? new AbortController() : null;
        root._jcLiveAbort = ctrl;
        // a clicked pill shows as selected right away
        var pill = from && from.closest && from.closest('.jc-pill');
        if (pill && pill.parentElement) {
            pill.parentElement.querySelectorAll('.jc-pill').forEach(function (p) { p.setAttribute('aria-pressed', p === pill ? 'true' : 'false'); });
            var cf = pill.closest('.jc-period') && pill.closest('.jc-period').querySelector('form[data-jc-period-custom]');
            if (cf) cf.hidden = true;
        }
        // synced now, not on arrival: a search typed while this loads keeps the new filters
        liveSyncForms(root, url, from);
        root.classList.add('is-live-busy'); root.setAttribute('aria-busy', 'true');
        function settle() { if (seq === root._jcLiveSeq) { root.classList.remove('is-live-busy'); root.removeAttribute('aria-busy'); } }
        fetch(url + (url.indexOf('?') > -1 ? '&' : '?') + '_t=' + Date.now(), { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
            .then(function (r) {
                // session died (requireRole → login.php): same notice as a full load
                if (r.redirected) {
                    if (typeof window.jcSessionExpired === 'function') window.jcSessionExpired(r.url); else window.location.assign(r.url);
                    throw new Error('redirected');
                }
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function (html) {
                if (seq !== root._jcLiveSeq) return;
                var fresh = new DOMParser().parseFromString(html, 'text/html')
                    .querySelector('[data-jc-live="' + root.getAttribute('data-jc-live') + '"]');
                if (!fresh) throw new Error('live root missing');
                liveApply(root, fresh, url);
                settle();
            })
            .catch(function (err) {
                if ((err && err.name === 'AbortError') || seq !== root._jcLiveSeq) return;
                settle();
                if (err && err.message === 'redirected') return;
                if (root.isConnected) navigateFull(url, root);
            });
    }
    // A client table (data-jc-table + id) inside a swapped part keeps what the viewer set —
    // search text, filter selects, sort, page and rows — so a refresh after a save (or a
    // timed refresh) doesn't throw them back to page 1. Make the whole .jc-table-card the
    // part: its search box and filters must be swapped together with the table.
    function tableCard(t) { return t.closest('.jc-table-card') || t.closest('.jc-card') || t.parentElement; }
    function liveTablesSave(root) {
        var keep = {};
        root.querySelectorAll('[data-jc-part] table[data-jc-table][id]').forEach(function (t) {
            if (!t._jcT) return;
            var card = tableCard(t), s = card.querySelector('[data-jc-search]'), f = {};
            card.querySelectorAll('[data-jc-filter]').forEach(function (el) { f[el.getAttribute('data-jc-filter')] = el.value; });
            var st = t._jcT.st;
            keep[t.id] = { q: s ? s.value : '', f: f, page: st.page, per: st.per, col: st.col, dir: st.dir };
        });
        return keep;
    }
    function liveTablesRestore(root, keep) {
        Object.keys(keep).forEach(function (id) {
            var t = doc.getElementById(id), k = keep[id];
            if (!t || !t._jcT || !root.contains(t)) return;
            var card = tableCard(t), s = card.querySelector('[data-jc-search]');
            if (s && k.q) { s.value = k.q; var c = s.parentElement.querySelector('.jc-search-clear'); if (c) c.hidden = false; }
            card.querySelectorAll('[data-jc-filter]').forEach(function (el) {
                var v = k.f[el.getAttribute('data-jc-filter')];
                if (v != null && [].some.call(el.options || [], function (o) { return o.value === v; })) el.value = v;
            });
            var st = t._jcT.st;
            st.q = k.q.trim().toLowerCase(); st.page = k.page; st.per = k.per; st.col = k.col; st.dir = k.dir;
            t._jcT.render();
        });
    }
    function liveApply(root, fresh, url) {
        var outside = function (el) { return !el.closest('[data-jc-part]'); };
        var active = doc.activeElement;
        var tables = liveTablesSave(root);
        root.querySelectorAll('[data-jc-part]').forEach(function (old) {
            if (!root.contains(old)) return; // inside a part that was already replaced
            var nu = fresh.querySelector('[data-jc-part="' + old.getAttribute('data-jc-part') + '"]');
            if (!nu) return;
            var clone = doc.importNode(nu, true);
            var hadFocus = active && old.contains(active);
            old.parentNode.replaceChild(clone, old);
            // keep keyboard focus on the same control (by id, name, or same tag + text)
            if (hadFocus) {
                var twin = (active.id && clone.querySelector('#' + CSS.escape(active.id)))
                        || (active.name && clone.querySelector('[name="' + CSS.escape(active.name) + '"]'))
                        || [].filter.call(clone.querySelectorAll(active.tagName), function (el) { return el.textContent.trim() === active.textContent.trim(); })[0];
                if (twin && twin.focus) twin.focus({ preventScroll: true });
            }
        });
        // a toolbar built for another view (another tab: other filters) is replaced; the same
        // view keeps its own, so a search box being typed in is never swapped out
        var newForms = [].filter.call(fresh.querySelectorAll('form[data-jc-server]'), outside);
        [].filter.call(root.querySelectorAll('form[data-jc-server]'), outside).forEach(function (f, i) {
            var nf = newForms[i]; if (!nf) return;
            if ((nf.getAttribute('data-jc-view') || '') !== (f.getAttribute('data-jc-view') || '')) { f.parentNode.replaceChild(doc.importNode(nf, true), f); return; }
            // same toolbar: a select whose choices depend on the view (the trainers rated in the
            // period) takes the new choices, so every filter offered matches the rows shown
            f.querySelectorAll('select[name]').forEach(function (s) {
                if (s === doc.activeElement) return;
                var ns = nf.querySelector('select[name="' + CSS.escape(s.name) + '"]');
                if (ns && ns.innerHTML !== s.innerHTML) { s.innerHTML = ns.innerHTML; s.value = ns.value; }
            });
        });
        // counts that sit outside a part (a table toolbar's "12 payments")
        var newCounts = [].filter.call(fresh.querySelectorAll('[data-jc-count]'), outside);
        [].filter.call(root.querySelectorAll('[data-jc-count]'), outside).forEach(function (c, i) { if (newCounts[i]) c.textContent = newCounts[i].textContent; });
        root.setAttribute('data-jc-url', url);
        // the sidebar follows a filter that has its own item (PM Members → Active / Expired)
        if (SB.el && root.closest('#content-area')) window.jcNavActivate(url);
        jcInit(root);
        liveTablesRestore(root, tables);
        root.dispatchEvent(new CustomEvent('jc:live', { detail: { url: url } }));
    }
    // Forms outside a part stay on the page: their visible controls follow the URL and their
    // hidden inputs are rebuilt so the next submit carries every other filter. The control being
    // typed in is left alone when the change came from its own form (or a refresh).
    function liveSyncForms(root, url, from) {
        var params = new URL(url, location.href).searchParams;
        root.querySelectorAll('form[data-jc-server]').forEach(function (form) {
            if (form.closest('[data-jc-part]')) return;
            var typing = !from || form.contains(from);
            var own = {};
            Array.from(form.elements).forEach(function (el) {
                if (!el.name) return;
                if (el.type === 'hidden') { el.remove(); return; }
                own[el.name] = true;
                if (typing && el === doc.activeElement) return;
                var v = params.get(el.name) || '';
                if (el.tagName === 'SELECT' && !Array.from(el.options).some(function (o) { return o.value === v; })) v = '';
                if (el.value !== v) el.value = v;
                if (el.hasAttribute('data-jc-search')) { var c = el.parentElement.querySelector('.jc-search-clear'); if (c) c.hidden = !el.value; }
            });
            params.forEach(function (v, k) {
                if (own[k] || v === '' || k === 'page' || k === '_t') return;
                var h = doc.createElement('input'); h.type = 'hidden'; h.name = k; h.value = v;
                form.insertBefore(h, form.firstChild);
            });
        });
    }
    /** Reload a live page's current view in place (e.g. after a modal saved). false = no live root. */
    window.jcLiveRefresh = function (root) {
        if (typeof root === 'string') root = doc.querySelector('[data-jc-live="' + root + '"]');
        if (!root || !root.getAttribute('data-jc-url')) return false;
        liveLoad(root, root.getAttribute('data-jc-url'), null);
        return true;
    };
    function formUrl(form, extra) {
        var action = form.getAttribute('action') || (location.pathname.split('/').pop());
        var p = new URLSearchParams(new FormData(form));
        Object.keys(extra || {}).forEach(function (k) { p.set(k, extra[k]); });
        Array.from(p.keys()).forEach(function (k) { if (p.get(k) === '' && k !== 'q') p.delete(k); });
        if (!p.get('q')) p.delete('q');
        p.delete('_t');
        var qs = p.toString();
        return action.split('?')[0] + (qs ? '?' + qs : '');
    }
    function initServerForm(form) {
        if (form._jcS) return; form._jcS = true;
        var search = form.querySelector('[data-jc-search]');
        var clear = search && search.parentElement.querySelector('.jc-search-clear');
        var timer = null;
        form.addEventListener('submit', function (e) { e.preventDefault(); go(); });
        function go() {
            // a full reload re-creates the search box — remember the caret (a live page keeps the box)
            if (search && doc.activeElement === search && !form.closest('[data-jc-live]')) ssSet('jc-refocus', JSON.stringify({ name: search.name, pos: search.selectionStart, t: Date.now() }));
            jcNavigate(formUrl(form, { page: 1 }), form);
        }
        if (search) {
            // every keystroke filters (debounced); Enter skips the wait, Esc clears
            search.addEventListener('input', function () {
                if (clear) clear.hidden = !search.value;
                clearTimeout(timer); timer = setTimeout(go, SEARCH_DELAY_SERVER);
            });
            search.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); clearTimeout(timer); go(); }
                else if (e.key === 'Escape' && search.value) { e.preventDefault(); e.stopPropagation(); clearTimeout(timer); search.value = ''; if (clear) clear.hidden = true; go(); }
            });
            if (clear) clear.addEventListener('click', function () { clearTimeout(timer); search.value = ''; clear.hidden = true; search.focus(); go(); });
        }
        form.querySelectorAll('select, input[type="date"]').forEach(function (s) { s.addEventListener('change', go); });
    }
    doc.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a[data-jc-nav]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault(); jcNavigate(a.getAttribute('href'), a);
    });
    // period pills: "Custom" reveals From/To; the form navigates like every other pill
    doc.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-jc-custom-toggle]'); if (!b) return;
        var f = b.closest('.jc-period').querySelector('form[data-jc-period-custom]'); if (!f) return;
        f.hidden = !f.hidden; b.setAttribute('aria-pressed', f.hidden ? 'false' : 'true');
        if (!f.hidden) { var i = f.querySelector('input[type=date]'); if (i) i.focus(); }
    });
    doc.addEventListener('submit', function (e) {
        var f = e.target.closest && e.target.closest('form[data-jc-period-custom]'); if (!f) return;
        e.preventDefault();
        var p = new URLSearchParams(new FormData(f)); p.delete('_t');
        jcNavigate((f.getAttribute('action') || '').split('?')[0] + '?' + p.toString(), f);
    });
    // a select whose option values are URLs (e.g. a branch filter) navigates on change
    doc.addEventListener('change', function (e) {
        var s = e.target.closest && e.target.closest('select[data-jc-nav-select]'); if (!s) return;
        jcNavigate(s.value, s);
    });
    doc.addEventListener('change', function (e) {
        var s = e.target.closest && e.target.closest('select[data-jc-per-page]'); if (!s) return;
        var url = s.getAttribute('data-jc-per-page').replace('__PER__', encodeURIComponent(s.value));
        jcNavigate(url, s);
    });
    function restoreFocus(scope) {
        var raw = ssGet('jc-refocus'); if (!raw) return;
        try {
            var r = JSON.parse(raw);
            if (Date.now() - r.t > 8000) { ssSet('jc-refocus', null); return; }
            var inp = scope.querySelector('input[data-jc-search][name="' + r.name + '"]');
            if (!inp) return;
            ssSet('jc-refocus', null);
            inp.focus({ preventScroll: true });
            var pos = Math.min(r.pos == null ? inp.value.length : r.pos, inp.value.length);
            try { inp.setSelectionRange(pos, pos); } catch (x) {}
        } catch (e) { ssSet('jc-refocus', null); }
    }

    /* ── Charts: jcChart(canvas|id, config) ──
       config = a Chart.js config ({type,data,options}) or the short form
       {type:'line'|'bar'|'hbar'|'doughnut'|'radar', labels, series:[{label,data,color,compare}]}.
       radar = one radial axis (scales.r); pass min/max there, e.g. 0–5 for category averages.
       Extra keys: format ('money'|'number'|'percent'|'rating'|fn), labelFormat (the
       on-chart labels, default = format, shortened), values (false = numbers start
       off), id (memory key of the Values switch), emptyText, centerLabel, compact
       (200px). A dataset may carry jcColor ('brand'|'info'|'success'|'warning'|
       'accent'|'muted'|'faint') or jcColors (array, per bar/segment), jcCompare:true
       (muted dashed, never labelled) and jcFormat (its own label format, e.g. a
       member count on a revenue chart's second axis).
       palette: 'red' (or <body data-jc-chart-palette="red">, the trainer shell) draws
       every series / slice in a shade of the brand red ('red-2'…'red-4' tokens). */
    var PALETTE = ['brand', 'info', 'success', 'warning', 'accent', 'muted'];
    var PALETTES = { red: ['brand', 'red-2', 'red-3', 'red-4'] };
    var TOKENS = { brand: '--jc-brand', info: '--jc-info', success: '--jc-success', warning: '--jc-warning', accent: '--jc-chart-accent',
                   'chart-accent': '--jc-chart-accent', muted: '--jc-muted', faint: '--jc-faint', text: '--jc-text', border: '--jc-border', surface: '--jc-surface',
                   'red-2': '--jc-chart-red-2', 'red-3': '--jc-chart-red-3', 'red-4': '--jc-chart-red-4' };
    function paletteOf(cfg) {
        var name = cfg.palette || (doc.body && doc.body.getAttribute('data-jc-chart-palette'));
        return PALETTES[name] || PALETTE;
    }
    function tok(k) { return cssVar(TOKENS[k] || TOKENS.muted) || '#888'; }
    function alpha(color, a) {
        var c = String(color).trim(), m;
        if (c[0] === '#') {
            if (c.length === 4) c = '#' + c[1] + c[1] + c[2] + c[2] + c[3] + c[3];
            var n = parseInt(c.slice(1, 7), 16);
            return 'rgba(' + (n >> 16 & 255) + ',' + (n >> 8 & 255) + ',' + (n & 255) + ',' + a + ')';
        }
        if ((m = c.match(/^rgba?\(([^)]+)\)/))) { var p = m[1].split(','); return 'rgba(' + p[0] + ',' + p[1] + ',' + p[2] + ',' + a + ')'; }
        return c;
    }
    function fmtFn(f) {
        if (typeof f === 'function') return f;
        if (f === 'money') return jcFormat.money;
        if (f === 'percent') return function (v) { return jcFormat.number(v, Math.abs(v) < 10 && v % 1 ? 1 : 0) + '%'; };
        if (f === 'rating') return function (v) { return (Number(v) || 0).toFixed(1); };
        return function (v) { return (Number(v) || 0).toLocaleString('en-US', { maximumFractionDigits: 2 }); };
    }
    function tickFn(f) {
        if (f === 'money') return jcFormat.moneyCompact;
        if (f === 'percent') return function (v) { return v + '%'; };
        if (typeof f === 'function') return f;
        return function (v) { return Math.abs(v) >= 1000 ? jcFormat.compact(v) : v; };
    }
    function merge(a, b) {
        if (!b) return a;
        Object.keys(b).forEach(function (k) {
            var v = b[k];
            if (v && typeof v === 'object' && !Array.isArray(v) && typeof v !== 'function' && !(v instanceof Date) && a[k] && typeof a[k] === 'object' && !Array.isArray(a[k])) a[k] = merge(a[k], v);
            else a[k] = v;
        });
        return a;
    }
    // ── Values on charts ──
    // On by default: slice shares on doughnuts (+ amount and share in their legend), the value
    // on every bar / point that has room, one total per stacked bar, the score at each radar
    // point. Each chart has a "Values" switch in its card header; switching it off is remembered
    // for that chart in this browser (localStorage jc-values:<id>). cfg.values = false starts a
    // chart with them off. Labels never overlap: the biggest values (and a line's latest point)
    // are placed first and anything that would collide is left to the tooltip.
    function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    function lsSet(k, v) { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) {} }
    function valuesOn(id, dflt) { var v = lsGet('jc-values:' + id); return v === null ? dflt !== false : v === '1'; }
    /** Short value for a label on the chart (the tooltip keeps the full figure). */
    function labelFn(f) {
        if (typeof f === 'function') return f;
        if (f === 'money') return jcFormat.moneyCompact;
        if (f === 'percent') return function (v) { return jcFormat.number(v, Math.abs(v) < 10 && v % 1 ? 1 : 0) + '%'; };
        if (f === 'rating') return function (v) { return (Number(v) || 0).toFixed(1); };
        return function (v) { v = Number(v) || 0; return Math.abs(v) >= 10000 ? jcFormat.compact(v) : v.toLocaleString('en-US', { maximumFractionDigits: 1 }); };
    }
    function pctText(v, total) {
        if (!total) return '';
        var p = 100 * v / total;
        return (p > 0 && p < 10 ? p.toFixed(1) : (p >= 99.95 ? '100' : p.toFixed(1).replace(/\.0$/, ''))) + '%';
    }
    function rgbOf(c) {
        c = String(c || '').trim(); var m;
        if (c[0] === '#') { if (c.length === 4) c = '#' + c[1] + c[1] + c[2] + c[2] + c[3] + c[3]; var n = parseInt(c.slice(1, 7), 16); return [n >> 16 & 255, n >> 8 & 255, n & 255]; }
        if ((m = c.match(/^rgba?\(([^)]+)\)/))) { var p = m[1].split(/[\s,\/]+/).map(Number); return [p[0], p[1], p[2]]; }
        return null;
    }
    /** White on dark slices, near-black on light ones (amber, light green in dark mode…). */
    function inkOn(bg) {
        var c = rgbOf(bg); if (!c) return '#ffffff';
        var l = c.map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
        return 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2] > 0.3 ? '#1d1d1f' : '#ffffff';
    }
    function valAt(raw, horiz) { return raw !== null && typeof raw === 'object' ? (horiz ? raw.x : raw.y) : raw; }
    function drawArcLabels(chart, ctx, font) {
        var ds = chart.data.datasets[0], meta = chart.getDatasetMeta(0), total = 0;
        if (!ds || !meta) return;
        ds.data.forEach(function (v, i) { if (chart.getDataVisibility(i)) total += Math.max(0, Number(v) || 0); });
        if (!total) return;
        ctx.font = '700 12px ' + font; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        meta.data.forEach(function (arc, i) {
            if (!chart.getDataVisibility(i)) return;
            var v = Math.max(0, Number(ds.data[i]) || 0), pct = 100 * v / total;
            if (pct < 3) return;
            var text = (pct >= 99.5 ? 100 : Math.round(pct)) + '%';
            var p = arc.getProps(['startAngle', 'endAngle', 'innerRadius', 'outerRadius']);
            var mid = (p.innerRadius + p.outerRadius) / 2, w = ctx.measureText(text).width;
            // a slice too thin for its label keeps it in the legend and the tooltip
            if ((p.endAngle - p.startAngle) * mid < w + 8 || p.outerRadius - p.innerRadius < 18) return;
            var pos = arc.tooltipPosition();
            var bg = Array.isArray(ds.backgroundColor) ? ds.backgroundColor[i] : ds.backgroundColor;
            var ink = inkOn(bg), light = ink === '#ffffff';
            ctx.fillStyle = ink;
            ctx.shadowColor = light ? 'rgba(0,0,0,.35)' : 'transparent';
            ctx.shadowBlur = light ? 2 : 0;
            ctx.fillText(text, pos.x, pos.y);
        });
        ctx.shadowBlur = 0; ctx.shadowColor = 'transparent';
    }
    function drawRadarLabels(chart, ctx, font) {
        var r = chart.scales.r; if (!r) return;
        var surface = tok('surface'), text = tok('text');
        ctx.font = '600 11px ' + font; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        chart.data.datasets.forEach(function (ds, di) {
            if (!chart.isDatasetVisible(di) || ds.jcCompare) return;
            var fmt = ds.jcFormat ? labelFn(ds.jcFormat) : chart.$jc.labelFmt;
            chart.getDatasetMeta(di).data.forEach(function (el, i) {
                var v = ds.data[i]; if (v === null || v === undefined || v === '') return;
                // just inside a point near the rim (the category names sit outside it), just outside one near the centre
                var dx = el.x - r.xCenter, dy = el.y - r.yCenter, d = Math.sqrt(dx * dx + dy * dy), s = d > r.drawingArea * 0.55 ? -16 : 16;
                var x = d ? el.x + dx / d * s : el.x, y = d ? el.y + dy / d * s : el.y - 14;
                var t = fmt(v), w = ctx.measureText(t).width + 8;
                ctx.fillStyle = surface; ctx.globalAlpha = .9;
                if (ctx.roundRect) { ctx.beginPath(); ctx.roundRect(x - w / 2, y - 8, w, 16, 4); ctx.fill(); } else ctx.fillRect(x - w / 2, y - 8, w, 16);
                ctx.globalAlpha = 1; ctx.fillStyle = text; ctx.fillText(t, x, y);
            });
        });
    }
    function drawCartesianLabels(chart, ctx, font) {
        var o = chart.options, horiz = o.indexAxis === 'y', sc = o.scales || {}, area = chart.chartArea;
        var vAx = sc[horiz ? 'x' : 'y'], stacked = !!(vAx && vAx.stacked);
        var text = tok('text'), surface = tok('surface'), H = 11, cands = [];
        ctx.font = '600 11px ' + font;
        // mode: where the label sits relative to (x, y) — above a bar or point, past a bar's end…
        function add(x, y, t, prio, mode, dot) {
            var w = ctx.measureText(t).width, c = { t: t, prio: prio, mode: mode, dot: dot, px: x, py: y };
            if (mode === 'right' || mode === 'left') {
                c.x1 = mode === 'right' ? x + 6 : x - 6 - w; c.y1 = y - H / 2;
            } else {
                var off = mode === 'point' ? 8 : 5;
                c.x1 = x - w / 2; c.y1 = mode === 'below' ? y + off : y - off - H;
                if (mode === 'point' && c.y1 < area.top - 14) c.y1 = y + off;   // no room above the top: below the point
                c.x1 = Math.max(area.left - 4, Math.min(c.x1, area.right + 4 - w));   // the first / last point: kept over the plot, off the axis
            }
            c.x1 = Math.max(2, Math.min(c.x1, chart.width - w - 2));
            c.x2 = c.x1 + w; c.y2 = c.y1 + H;
            cands.push(c);
        }
        if (stacked) {
            var n = (chart.data.labels || []).length;
            for (var i = 0; i < n; i++) {
                var tot = 0, edge = null, at = null, fmtS = null;
                chart.data.datasets.forEach(function (ds, di) {
                    if (!chart.isDatasetVisible(di) || ds.jcCompare) return;
                    var v = Number(valAt(ds.data[i], horiz)) || 0, el = chart.getDatasetMeta(di).data[i];
                    if (!v || !el) return;
                    tot += v; fmtS = fmtS || (ds.jcFormat ? labelFn(ds.jcFormat) : null);
                    var tip = horiz ? el.x : el.y;
                    edge = edge === null ? tip : (horiz ? Math.max(edge, tip) : Math.min(edge, tip));
                    at = horiz ? el.y : el.x;
                });
                if (tot && edge !== null) add(horiz ? edge : at, horiz ? at : edge, (fmtS || chart.$jc.labelFmt)(tot), Math.abs(tot), horiz ? 'right' : 'top');
            }
        } else {
            // with several series, a line's numbers take its colour so they read apart from the bars' numbers
            var shown = chart.data.datasets.filter(function (ds, di) { return chart.isDatasetVisible(di) && !ds.jcCompare; }).length;
            chart.data.datasets.forEach(function (ds, di) {
                var meta = chart.getDatasetMeta(di);
                if (!meta || !chart.isDatasetVisible(di) || ds.jcCompare) return;
                var isBar = meta.type === 'bar', n = meta.data.length, fmt = ds.jcFormat ? labelFn(ds.jcFormat) : chart.$jc.labelFmt;
                var dot = isBar ? null : (typeof ds.borderColor === 'string' ? ds.borderColor : text);
                var ink = !isBar && shown > 1 ? dot : null;
                meta.data.forEach(function (el, i) {
                    var raw = valAt(ds.data[i], horiz);
                    if (raw === null || raw === undefined || raw === '') return;
                    var v = Number(raw); if (!isFinite(v) || v === 0) return;
                    var prio = Math.abs(v) + (!isBar && i === n - 1 ? 1e15 : 0);   // a line's latest point is labelled first
                    if (isBar) add(el.x, el.y, fmt(v), prio, horiz ? (v < 0 ? 'left' : 'right') : (v < 0 ? 'below' : 'top'));
                    else { add(el.x, el.y, fmt(v), prio, 'point', dot); cands[cands.length - 1].ink = ink; }
                });
            });
        }
        cands.sort(function (a, b) { return b.prio - a.prio; });
        var placed = [];
        cands.forEach(function (c) {
            for (var k = 0; k < placed.length; k++) {
                var p = placed[k];
                if (c.x1 < p.x2 + 4 && c.x2 > p.x1 - 4 && c.y1 < p.y2 + 2 && c.y2 > p.y1 - 2) return;
            }
            placed.push(c);
        });
        ctx.textAlign = 'left'; ctx.textBaseline = 'top'; ctx.lineJoin = 'round';
        placed.forEach(function (c) {
            if (c.dot) {   // the labelled points get their dot (a line otherwise only marks its latest point)
                ctx.beginPath(); ctx.arc(c.px, c.py, 3, 0, Math.PI * 2);
                ctx.fillStyle = c.dot; ctx.strokeStyle = surface; ctx.lineWidth = 2; ctx.fill(); ctx.stroke();
            }
            ctx.lineWidth = 3; ctx.strokeStyle = surface; ctx.strokeText(c.t, c.x1, c.y1);   // halo: readable over grid lines and fills
            ctx.fillStyle = c.ink || text; ctx.fillText(c.t, c.x1, c.y1);
        });
    }
    var registry = [];
    var seq = 0;
    function register() {
        if (typeof Chart === 'undefined' || Chart.__jcUi) return;
        Chart.__jcUi = true;
        Chart.register({
            id: 'jcValues',
            afterDatasetsDraw: function (chart) {
                if (!chart.$jc || !chart.$jcShowValues || !chart.chartArea) return;
                var ctx = chart.ctx, type = chart.config.type, font = cssVar('--jc-font') || 'Inter, sans-serif';
                ctx.save();
                try {
                    if (type === 'doughnut' || type === 'pie') drawArcLabels(chart, ctx, font);
                    else if (type === 'radar') drawRadarLabels(chart, ctx, font);
                    else drawCartesianLabels(chart, ctx, font);
                } catch (e) { (window.__jcChartErrors = window.__jcChartErrors || []).push((chart.$jc.id || '') + ': ' + e.message); }
                ctx.restore();
            }
        });
        Chart.register({
            id: 'jcCenter',
            afterDraw: function (chart) {
                if (!chart.$jc || (chart.config.type !== 'doughnut' && chart.config.type !== 'pie')) return;
                var ds = chart.data.datasets[0], area = chart.chartArea; if (!ds || !area) return;
                var total = 0; ds.data.forEach(function (v, i) { if (chart.getDataVisibility(i)) total += Number(v) || 0; });
                var cx = (area.left + area.right) / 2, cy = (area.top + area.bottom) / 2, ctx = chart.ctx, font = cssVar('--jc-font') || 'Inter, sans-serif';
                ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                ctx.fillStyle = tok('text'); ctx.font = '600 20px ' + font;
                ctx.fillText(chart.$jc.centerFmt(total), cx, cy - 8);
                ctx.fillStyle = tok('muted'); ctx.font = '400 12px ' + font;
                ctx.fillText(chart.$jc.centerLabel, cx, cy + 14);
                ctx.restore();
            }
        });
    }
    function applyTheme(cfg, spec) {
        var type = cfg.type, data = cfg.data, o = cfg.options, horiz = o.indexAxis === 'y';
        var text = tok('text'), muted = tok('muted'), border = tok('border'), surface = tok('surface');
        var single = data.datasets.filter(function (d) { return !d.jcCompare; }).length === 1;
        var pal = (spec && spec.palette) || PALETTE;
        data.datasets.forEach(function (ds, i) {
            var key = ds.jcColor || pal[i % pal.length];
            var color = ds.jcCompare ? muted : tok(key);
            if (type === 'doughnut' || type === 'pie') {
                var keys = ds.jcColors || data.labels.map(function (_, j) { return pal[j % pal.length]; });
                ds.backgroundColor = keys.map(tok);
                ds.hoverBackgroundColor = ds.backgroundColor;
                ds.borderColor = surface; ds.hoverBorderColor = surface; ds.borderWidth = 2;
            } else if (type === 'bar' || ds.type === 'bar') {
                ds.backgroundColor = ds.jcColors ? ds.jcColors.map(tok) : color;
                ds.hoverBackgroundColor = ds.backgroundColor;
                ds.borderColor = 'transparent'; ds.borderWidth = 0;
            } else if (type === 'radar') {
                ds.fill = true;
                ds.borderColor = color; ds.backgroundColor = alpha(color, ds.jcCompare ? 0 : .15);
                ds.pointBackgroundColor = color; ds.pointHoverBackgroundColor = color;
                ds.pointBorderColor = surface; ds.pointHoverBorderColor = surface;
            } else {
                ds.borderColor = color;
                ds.pointBackgroundColor = color; ds.pointHoverBackgroundColor = color;
                ds.pointBorderColor = surface; ds.pointHoverBorderColor = surface;
                if (single && !ds.jcCompare && ds.jcArea !== false) {
                    ds.fill = 'origin';
                    ds.backgroundColor = function (c) {
                        var a = c.chart.chartArea, col = tok(key);
                        if (!a) return alpha(col, .1);
                        var g = c.chart.ctx.createLinearGradient(0, a.top, 0, a.bottom);
                        g.addColorStop(0, alpha(col, .1)); g.addColorStop(1, alpha(col, 0));
                        return g;
                    };
                } else { ds.fill = false; ds.backgroundColor = color; }
            }
        });
        var tt = o.plugins.tooltip;
        tt.backgroundColor = surface; tt.borderColor = border; tt.titleColor = muted; tt.bodyColor = text;
        Object.keys(o.scales || {}).forEach(function (ax) {
            var s = o.scales[ax]; if (!s) return;
            s.ticks = s.ticks || {}; s.ticks.color = muted;
            s.grid = s.grid || {}; s.grid.color = border;
            if (s.title) s.title.color = muted;
            if (s.angleLines) s.angleLines.color = border;   // radar spokes
            if (s.pointLabels) s.pointLabels.color = muted;  // radar category names
        });
    }
    function buildConfig(cfg) {
        var type = cfg.type || 'line', horiz = false;
        if (type === 'pie') type = 'doughnut';
        if (type === 'hbar') { type = 'bar'; horiz = true; }
        var data, userOpts = cfg.options || {};
        if (cfg.data) {
            data = cfg.data;
        } else {
            data = { labels: cfg.labels || [], datasets: (cfg.series || []).map(function (s) {
                return { label: s.label || '', data: s.data || [], jcColor: s.color, jcColors: s.colors, jcCompare: !!s.compare, jcArea: s.area, jcFormat: s.format };
            }) };
        }
        if (userOpts.indexAxis === 'y') horiz = true;
        var fmt = fmtFn(cfg.format), font = cssVar('--jc-font') || 'Inter, sans-serif';
        var isRound = type === 'doughnut', isRadar = type === 'radar';
        var base = {
            responsive: true, maintainAspectRatio: false,
            animation: { duration: 400 },
            // radar: 'index' measures along x, which is meaningless on a circle — take the nearest vertex instead
            interaction: isRound ? { mode: 'nearest', intersect: true } : isRadar ? { mode: 'nearest', intersect: false, axis: 'xy' } : { mode: 'index', intersect: false },
            layout: { padding: { top: 16, right: horiz ? 40 : 4 } },
            plugins: {
                legend: { display: false },
                jcPiePercent: false,
                tooltip: {
                    borderWidth: 1, cornerRadius: 8, padding: { x: 12, y: 8 }, caretSize: 5,
                    titleFont: { family: font, size: 12, weight: '500' }, bodyFont: { family: font, size: 13, weight: '600' },
                    titleMarginBottom: 4, boxWidth: 8, boxHeight: 8, boxPadding: 6, usePointStyle: true,
                    callbacks: { label: function (c) {
                        var v = isRound ? c.parsed : isRadar ? c.parsed.r : (horiz ? c.parsed.x : c.parsed.y);
                        var name = isRound ? c.label : (c.dataset.label || '');
                        return (name ? name + ': ' : '') + fmt(v);
                    } }
                }
            }
        };
        if (isRound) {
            base.cutout = '55%';   // ring = 45% of the radius (was 30%, made thicker 2026-10-08); the centre total still fits
            base.layout.padding = 8;
        } else if (isRadar) {
            base.layout.padding = 8;
            base.scales = { r: { beginAtZero: true, angleLines: { lineWidth: 1 }, grid: { lineWidth: 1 },
                                 pointLabels: { font: { family: font, size: 12 }, padding: 8 },
                                 ticks: { font: { family: font, size: 11 }, maxTicksLimit: 6, showLabelBackdrop: false, callback: tickFn(cfg.format) } } };
        } else {
            var valueAx = { beginAtZero: true, border: { display: false }, grid: { lineWidth: 1, drawTicks: false },
                            ticks: { font: { family: font, size: 12 }, maxTicksLimit: 5, padding: 8, callback: tickFn(cfg.format) } };
            // horizontal bars always label every category (long names are the reason they're horizontal)
            var catAx = { border: { display: false }, grid: { display: false, drawTicks: false },
                          ticks: { font: { family: font, size: 12 }, maxRotation: 0, autoSkip: !horiz, autoSkipPadding: 12, padding: 8 } };
            base.scales = horiz ? { x: valueAx, y: catAx } : { x: catAx, y: valueAx };
            if (horiz) base.indexAxis = 'y';
        }
        var options = merge(base, userOpts);
        options.plugins = options.plugins || {};
        options.plugins.legend = merge(options.plugins.legend || {}, { display: false });
        options.plugins.jcPiePercent = false;
        data.datasets.forEach(function (ds) {
            if (type === 'line' && ds.type !== 'bar') {
                ds.borderWidth = 2; ds.tension = ds.tension != null ? ds.tension : 0.35;
                if (ds.jcCompare) ds.borderDash = [4, 4];
                ds.pointHoverRadius = 4; ds.pointBorderWidth = 2;
                // the latest point only; with values on, the jcValues plugin dots every point it labels
                ds.pointRadius = function (c) { return c.dataset.jcCompare ? 0 : (c.dataIndex === c.dataset.data.length - 1 ? 3 : 0); };
            } else if (type === 'bar' || ds.type === 'bar') {
                ds.maxBarThickness = 28; ds.categoryPercentage = 0.6; ds.barPercentage = 0.9;
                if (ds.borderRadius == null) ds.borderRadius = horiz ? { topRight: 6, bottomRight: 6 } : { topLeft: 6, topRight: 6 };
                ds.borderSkipped = false;
            } else if (type === 'radar') {
                ds.borderWidth = 2; ds.pointRadius = 4; ds.pointHoverRadius = 6; ds.pointBorderWidth = 2;
                if (ds.jcCompare) ds.borderDash = [4, 4];
            }
        });
        return { type: type, data: data, options: options, plugins: cfg.plugins || [] };
    }
    function isEmptyData(c) {
        var ds = c.data.datasets || [];
        if (!ds.length) return true;
        return ds.every(function (d) { return !d.data || !d.data.length || d.data.every(function (v) { var n = (v && typeof v === 'object') ? (v.y != null ? v.y : v.x) : v; return v == null || Number(n) === 0; }); });
    }
    function chartCard(canvas) { return canvas.closest('[data-jc-chart-card]') || canvas.closest('.jc-card'); }
    // PM/BA cards use .jc-card-header; the trainer shell's cards use .card-header
    function cardHeader(card) { return card.querySelector('.jc-card-header') || card.querySelector('.card-header'); }
    // Room for the labels: above the tallest bar / highest point, or past the longest horizontal bar
    function valuePadding(cfg, spec, on) {
        var t = cfg.type; if (t === 'doughnut' || t === 'pie') return;
        if (t === 'radar') {
            // the ring numbers run up the first spoke, right under that point's value: with values on they hide
            var r = cfg.options.scales && cfg.options.scales.r; if (!r) return;
            r.ticks = r.ticks || {};
            if (spec.rTicks === undefined) spec.rTicks = r.ticks.display !== false;
            r.ticks.display = spec.rTicks && !on;
            return;
        }
        var o = cfg.options; o.layout = o.layout || {};
        var p = o.layout.padding;
        if (p === null || typeof p !== 'object') p = o.layout.padding = { top: +p || 0, right: +p || 0, bottom: +p || 0, left: +p || 0 };
        if (!spec.pad) spec.pad = { top: p.top || 0, right: p.right || 0 };
        if (o.indexAxis === 'y') p.right = on ? Math.max(spec.pad.right, 60) : spec.pad.right;
        else p.top = on ? Math.max(spec.pad.top, 24) : spec.pad.top;
    }
    /** The card header's "Values" switch (shows / hides the numbers on that chart; remembered per chart). */
    function valuesTag(card, id, pressed, onToggle) {
        if (!card) return null;
        var header = cardHeader(card);
        var tag = card.querySelector('.jc-values-toggle[data-jc-for="' + id + '"]');
        if (!tag) {
            tag = doc.createElement('button');
            tag.type = 'button';
            tag.className = 'jc-values-toggle';
            tag.setAttribute('data-jc-for', id);
            tag.innerHTML = '<span class="jc-vt-track" aria-hidden="true"><span class="jc-vt-knob"></span></span><span class="jc-vt-label">Values</span>';
            var title = header && header.querySelector('.jc-card-title, .card-header-title');
            if (title && title.textContent.trim()) tag.setAttribute('aria-label', 'Values on ' + title.textContent.trim());
            if (header) {
                var actions = header.querySelector('.jc-card-actions');
                if (!actions) { actions = doc.createElement('div'); actions.className = 'jc-card-actions'; header.appendChild(actions); }
                actions.insertBefore(tag, actions.firstChild);
            } else {
                tag.classList.add('jc-values-toggle--float');
                var body = card.querySelector('.jc-chart-body') || card; body.style.position = 'relative'; body.appendChild(tag);
            }
        }
        var clone = tag.cloneNode(true); tag.parentNode.replaceChild(clone, tag); tag = clone; // drop old listeners
        function sync(on) {
            tag.setAttribute('aria-pressed', on ? 'true' : 'false');
            tag.setAttribute('data-jc-tip', on ? 'Hide the numbers on this chart' : 'Show the numbers on this chart');
        }
        sync(pressed);
        tag.addEventListener('click', function () {
            var on = tag.getAttribute('aria-pressed') !== 'true';
            lsSet('jc-values:' + id, on ? '1' : '0'); sync(on); onToggle(on);
            if (tipFor === tag) tipShow(tag);
        });
        return tag;
    }
    // A doughnut's list sits beside the ring when the card has room, under it on narrow cards
    // (data-jc-stack-at="300" on the .jc-chart-body keeps a small ring's list beside it on a narrower card)
    function sideLegend(body) {
        var at = parseInt(body.getAttribute('data-jc-stack-at'), 10) || 440;
        var fit = function () { body.classList.toggle('is-stacked', body.clientWidth < at); };
        fit();
        if (body._jcRo || typeof ResizeObserver === 'undefined') return;
        body._jcRo = new ResizeObserver(fit);
        body._jcRo.observe(body);
    }
    function buildLegend(card, chart) {
        if (!card) return;
        var id = chart.$jc.id, type = chart.config.type;
        var old = card.querySelector('.jc-legend[data-jc-for="' + id + '"]'); if (old) old.remove();
        var ds = chart.data.datasets, round = type === 'doughnut' || type === 'pie';
        var body = chart.canvas.closest('.jc-chart-body');
        if (body) body.classList.remove('jc-chart-body--round', 'is-stacked');
        chart.$jcLegendPaint = null;
        if (!round && ds.length < 2) return;
        var box = doc.createElement('div'); box.className = 'jc-legend' + (round ? ' jc-legend--round' : ''); box.setAttribute('data-jc-for', id);
        // doughnut rows: name · amount · share of what's shown (with values on); series rows: name only
        function paint() {
            var total = 0, show = round && chart.$jcShowValues;
            if (round) ds[0].data.forEach(function (v, i) { if (chart.getDataVisibility(i)) total += Math.max(0, Number(v) || 0); });
            var items = round ? chart.data.labels.map(function (l, i) {
                var bg = ds[0].backgroundColor; return { label: l, color: Array.isArray(bg) ? bg[i] : bg, i: i, on: chart.getDataVisibility(i) };
            }) : ds.map(function (d, i) { return { label: d.label, color: d.borderDash ? tok('muted') : (typeof d.borderColor === 'string' && d.type !== 'bar' && chart.config.type !== 'bar' ? d.borderColor : (Array.isArray(d.backgroundColor) ? d.backgroundColor[0] : d.backgroundColor)), i: i, on: chart.isDatasetVisible(i) }; });
            box.innerHTML = items.map(function (it) {
                var val = '';
                if (show) {
                    var v = Math.max(0, Number(ds[0].data[it.i]) || 0);
                    val = '<span class="jc-legend-val"><b>' + esc(chart.$jc.fmt(v)) + '</b><span>' + (it.on ? esc(pctText(v, total)) : '—') + '</span></span>';
                }
                return '<button type="button" class="jc-legend-item' + (it.on ? '' : ' is-off') + '" data-i="' + it.i + '" aria-pressed="' + (it.on ? 'true' : 'false') + '"' + (round ? ' title="' + esc(it.label) + '"' : '') + '>'
                     + '<i style="background:' + esc(it.color) + '"></i>'
                     + (round ? '<span class="jc-legend-text"><span class="jc-legend-name">' + esc(it.label) + '</span>' + val + '</span>' : '<span class="jc-legend-name">' + esc(it.label) + '</span>')
                     + '</button>';
            }).join('');
        }
        paint();
        chart.$jcLegendPaint = paint;
        box.addEventListener('click', function (e) {
            var b = e.target.closest('.jc-legend-item'); if (!b) return;
            var i = parseInt(b.getAttribute('data-i'), 10);
            if (round) chart.toggleDataVisibility(i); else chart.setDatasetVisibility(i, !chart.isDatasetVisible(i));
            chart.update();
            paint();   // the other slices' shares change with it
            var again = box.querySelector('.jc-legend-item[data-i="' + i + '"]'); if (again) again.focus();
        });
        var header = cardHeader(card);
        if (round && body) {
            body.appendChild(box);
            // (Reports' chart + table cards hide this list: their table's dots are the legend)
            if (getComputedStyle(box).display !== 'none') { body.classList.add('jc-chart-body--round'); sideLegend(body); }
        } else if (body) body.parentNode.insertBefore(box, body);
        else if (header) header.parentNode.insertBefore(box, header.nextSibling);
        else card.insertBefore(box, card.firstChild);
    }
    function jcChart(target, cfg) {
        var canvas = typeof target === 'string' ? doc.getElementById(target) : target;
        if (!canvas || typeof Chart === 'undefined') return null;
        register();
        cfg = cfg || {};
        var prev = canvas._jcChart || (Chart.getChart && Chart.getChart(canvas));
        if (prev) { prev.destroy(); registry = registry.filter(function (c) { return c !== prev; }); }
        canvas._jcChart = null; // an empty redraw leaves no chart behind
        var box = canvas.closest('.jc-chart-box') || canvas.parentElement;
        if (cfg.compact && box.classList.contains('jc-chart-box')) box.classList.add('jc-chart-box--compact');
        var id = cfg.id || canvas.id || ('jc-chart-' + (++seq));
        var card = chartCard(canvas);
        var config = buildConfig(cfg);
        var oldEmpty = box.querySelector(':scope > .jc-empty'); if (oldEmpty) oldEmpty.remove();
        var sk = box.querySelector(':scope > .jc-skeleton'); if (sk) sk.remove();
        if (isEmptyData(config)) {
            canvas.style.display = 'none';
            var em = doc.createElement('div'); em.className = 'jc-empty';
            em.innerHTML = '<i class="fa-solid fa-chart-line" aria-hidden="true"></i><p class="jc-empty-text">' + esc(cfg.emptyText || 'No data for this period') + '</p>';
            box.appendChild(em);
            var t0 = card && card.querySelector('.jc-values-toggle[data-jc-for="' + id + '"]'); if (t0) t0.disabled = true;
            var lg = card && card.querySelector('.jc-legend[data-jc-for="' + id + '"]'); if (lg) lg.remove();
            var rb = canvas.closest('.jc-chart-body'); if (rb) rb.classList.remove('jc-chart-body--round', 'is-stacked');
            return null;
        }
        canvas.style.display = '';
        var fmt = fmtFn(cfg.format);
        var spec = { id: id, fmt: fmt, palette: paletteOf(cfg), labelFmt: labelFn(cfg.labelFormat || cfg.format), centerLabel: cfg.centerLabel || 'Total', centerFmt: cfg.centerFormat ? fmtFn(cfg.centerFormat) : (cfg.format === 'money' ? jcFormat.moneyCompact : function (v) { return (Number(v) || 0).toLocaleString('en-US'); }) };
        applyTheme(config, spec);
        var show = valuesOn(id, cfg.values);
        valuePadding(config, spec, show);
        var chart = new Chart(canvas, config);
        chart.$jc = spec;
        chart.$jcShowValues = show;
        canvas._jcChart = chart;
        registry.push(chart);
        var tag = valuesTag(card, id, show, function (on) {
            chart.$jcShowValues = on;
            valuePadding(chart.config, spec, on);
            chart.update();
            if (chart.$jcLegendPaint) chart.$jcLegendPaint();
        });
        if (tag) tag.disabled = false;
        buildLegend(card, chart);
        if (show) chart.draw();   // the constructor's first frame ran before $jc was set
        return chart;
    }
    window.jcChart = jcChart;
    /** Show / clear the chart-height skeleton while a chart's data loads. */
    window.jcChartLoading = function (target, on) {
        var canvas = typeof target === 'string' ? doc.getElementById(target) : target; if (!canvas) return;
        var box = canvas.closest('.jc-chart-box') || canvas.parentElement;
        var sk = box.querySelector(':scope > .jc-skeleton');
        if (on && !sk) { sk = doc.createElement('div'); sk.className = 'jc-skeleton'; box.appendChild(sk); }
        if (!on && sk) sk.remove();
    };
    window.addEventListener('jc:themechange', function () {
        registry = registry.filter(function (c) { return c.canvas && c.canvas.isConnected; });
        registry.forEach(function (c) {
            try {
                // mutate the raw config (writing into chart.options' resolver proxy recurses)
                applyTheme({ type: c.config.type, data: c.config.data, options: c.config.options }, c.$jc);
                // single-colour bars keep Chart.js's shared (cached) resolved options through update('none'),
                // so they'd stay in the old theme's colour: drop that cache first
                c.data.datasets.forEach(function (d, i) { var m = c.getDatasetMeta(i); if (m && m.controller) { m.controller._sharedOptions = undefined; m.controller._cachedDataOpts = {}; } });
                c.update('none');
                buildLegend(chartCard(c.canvas), c);
            } catch (e) { (window.__jcThemeErrors = window.__jcThemeErrors || []).push((c.$jc && c.$jc.id) + ': ' + e.message); }
        });
    });

    /* ── Status badge (same mapping as PHP jcStatusBadge()) ── */
    var BADGE = {
        active: 'active', completed: 'completed', verified: 'verified', positive: 'positive',
        paid: 'success', approved: 'success', granted: 'success', present: 'success', confirmed: 'success', assigned: 'success', success: 'success', resolved: 'success', published: 'success', sent: 'success', replied: 'success',
        pending: 'pending', awaiting: 'pending', processing: 'pending', warning: 'warning', tba: 'pending', 'under-review': 'pending', unread: 'pending', open: 'pending',
        expired: 'expired', failed: 'failed', negative: 'negative', rejected: 'danger', overdue: 'danger', cancelled: 'danger', canceled: 'danger', denied: 'danger', 'no-show': 'danger', suspicious: 'danger', flagged: 'danger', danger: 'danger', blocked: 'danger',
        inactive: 'inactive', terminated: 'terminated', neutral: 'neutral', refunded: 'neutral', unassigned: 'neutral', draft: 'neutral', archived: 'neutral', hidden: 'neutral', read: 'neutral', exit: 'neutral',
        scheduled: 'info', rescheduled: 'info', renewal: 'renewal', info: 'info', entry: 'info', 'in-progress': 'info', upcoming: 'info'
    };
    window.jcBadgeVariant = function (s) { return BADGE[String(s == null ? '' : s).trim().toLowerCase().replace(/[\s_]+/g, '-')] || 'neutral'; };
    window.jcStatusBadge = function (status, label) {
        var l = label == null ? status : label;
        return '<span class="jc-badge jc-badge--' + window.jcBadgeVariant(status) + '">' + esc(l == null || l === '' ? '—' : l) + '</span>';
    };
    window.jcStarsHtml = function (rating) {
        if (rating == null || rating === '') return '<span class="jc-stars"><span class="jc-stars-num jc-text-muted">—</span></span>';
        var r = Number(rating) || 0, on = Math.round(r), h = '';
        for (var i = 1; i <= 5; i++) h += '<i class="fa-solid fa-star' + (i <= on ? ' is-on' : '') + '"></i>';
        return '<span class="jc-stars" title="' + r.toFixed(1) + ' out of 5"><span class="jc-stars-icons" aria-hidden="true">' + h + '</span><span class="jc-stars-num">' + r.toFixed(1) + '</span></span>';
    };

    /* ── Detail views (master template): jcDetail.head/section/grid/metrics/list ──
       grid fields: {label, value (escaped text) | html (raw), full, wrap, empty ('Not set')} */
    // DB text saved through the legacy sanitize() is HTML-encoded; decode, then escape for display
    var decEl = null;
    function dec(s) {
        if (s == null) return '';
        s = String(s); if (s.indexOf('&') === -1) return s;
        decEl = decEl || doc.createElement('textarea'); decEl.innerHTML = s; return decEl.value;
    }
    function escD(s) { return esc(dec(s)); }
    window.jcDecode = dec;
    window.jcAvatarFallback = function (img) {
        var s = doc.createElement('span'); s.textContent = img.getAttribute('data-initials') || '?';
        img.parentNode.replaceChild(s, img);
    };
    window.jcDetail = {
        esc: escD,
        head: function (o) {
            o = o || {};
            var initials = esc(o.initials || '?');
            var pic = o.photo ? '<img src="' + esc(o.photo) + '" alt="" data-initials="' + initials + '" onerror="jcAvatarFallback(this)">' : '<span>' + initials + '</span>';
            return '<div class="jc-detail-head"><div class="jc-detail-avatar">' + pic + '</div>' +
                   '<div class="jc-detail-name">' + escD(o.name || '—') + '</div>' +
                   (o.code ? '<div class="jc-detail-code">' + escD(o.code) + '</div>' : '') +
                   (o.badges ? '<div class="jc-detail-badges">' + o.badges + '</div>' : '') + '</div>';
        },
        section: function (title, icon, body) {
            return '<section class="jc-detail-section"><h3 class="jc-detail-title">' + (icon ? '<i class="fa-solid ' + esc(icon) + '" aria-hidden="true"></i>' : '') + esc(title) + '</h3>' + body + '</section>';
        },
        grid: function (fields) {
            return '<dl class="jc-detail-grid">' + fields.filter(Boolean).map(function (f) {
                var raw = f.html != null ? f.html : null;
                var has = raw != null ? raw !== '' : (f.value != null && String(f.value).trim() !== '');
                var val = has ? (raw != null ? raw : (f.wrap ? escD(f.value) : '<span class="jc-truncate" title="' + escD(f.value) + '">' + escD(f.value) + '</span>')) : esc(f.empty || 'Not set');
                return '<div class="jc-detail-field' + (f.full ? ' jc-detail-field--full' : '') + '"><dt class="jc-detail-label">' + esc(f.label) + '</dt>' +
                       '<dd class="jc-detail-value' + (f.wrap ? ' jc-detail-value--wrap' : '') + (has ? '' : ' is-empty') + '">' + val + '</dd></div>';
            }).join('') + '</dl>';
        },
        metrics: function (items) {
            return '<div class="jc-detail-metrics">' + items.map(function (m) {
                return '<div class="jc-detail-metric"><div class="jc-detail-metric-value">' + escD(m.value) + '</div><div class="jc-detail-metric-label">' + esc(m.label) + '</div></div>';
            }).join('') + '</div>';
        },
        list: function (rowsHtml) { return '<div class="jc-detail-list">' + rowsHtml.join('') + '</div>'; },
        loading: function (text) { return '<div class="jc-loading jc-loading--block"><span class="jc-spinner" aria-hidden="true"></span>' + esc(text || 'Loading…') + '</div>'; },
        error: function (text) { return '<div class="jc-alert jc-alert--error"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>' + esc(text || 'Could not load the details.') + '</div></div>'; }
    };

    /* ── Sparklines (PHP jcSparkline()) get the same Values switch ── */
    function initSparks(scope) {
        scope.querySelectorAll('[data-jc-spark]').forEach(function (w) {
            if (w._jcSp) return; w._jcSp = true;
            var id = w.getAttribute('data-jc-spark');
            var on = valuesOn(id);
            w.classList.toggle('is-values', on);
            valuesTag(chartCard(w) || w.closest('.jc-card'), id, on, function (v) { w.classList.toggle('is-values', v); });
        });
    }

    /* ── Sidebar (includes/ui_sidebar.php): one active-state rule, groups, drawer ── */
    var SB = { el: null, key: '', navigate: null };
    function sbParse(u) {
        var s = String(u || '').split('#')[0], i = s.indexOf('?');
        var q = new URLSearchParams(i > -1 ? s.slice(i + 1) : '');
        q.delete('_t');
        return { file: (i > -1 ? s.slice(0, i) : s).split('/').pop(), q: q };
    }
    function sbSaveGroups() {
        if (!SB.el) return;
        var open = Array.prototype.map.call(SB.el.querySelectorAll('.jc-sb-group.is-open'), function (g) { return g.getAttribute('data-group'); });
        ssSet(SB.key, JSON.stringify(open));
    }
    function sbSetGroup(g, open, save) {
        g.classList.toggle('is-open', open);
        var b = g.querySelector('.jc-sb-parent'); if (b) b.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (save !== false) sbSaveGroups();
    }
    /**
     * Highlights the ONE sidebar item that best matches url: same file, and every
     * query param in the item's data-url present with the same value in url (the
     * item with the most matching params wins — "members.php?status=Active"
     * beats "members.php" on members.php?status=Active&page=2). The group of the
     * winner is opened and marked (brand text, no background).
     */
    window.jcNavActivate = function (url) {
        if (!SB.el) return null;
        var cur = sbParse(url), best = null, bestScore = 0;
        SB.el.querySelectorAll('.jc-sb-item[data-url]').forEach(function (a) {
            var t = sbParse(a.getAttribute('data-url'));
            var same = t.file === cur.file || (a.getAttribute('data-page') && a.getAttribute('data-page') + '.php' === cur.file);
            // data-also: sub-pages that belong to this item (e.g. a trainer's schedule → Trainer list)
            if (!same && (a.getAttribute('data-also') || '').split(/\s+/).indexOf(cur.file) > -1) { if (!best) best = a; return; }
            if (!same) return;
            var ok = true, score = 1;
            t.q.forEach(function (v, k) { if (cur.q.get(k) === v) score++; else ok = false; });
            if (ok && score > bestScore) { best = a; bestScore = score; }
        });
        SB.el.querySelectorAll('.jc-sb-item.is-active').forEach(function (a) { a.classList.remove('is-active'); a.removeAttribute('aria-current'); });
        SB.el.querySelectorAll('.jc-sb-group.has-active').forEach(function (g) { g.classList.remove('has-active'); });
        if (best) {
            best.classList.add('is-active'); best.setAttribute('aria-current', 'page');
            var g = best.closest('.jc-sb-group');
            if (g) { g.classList.add('has-active'); sbSetGroup(g, true); }
        }
        return best;
    };
    window.jcSidebarOpen = function () {
        if (!SB.el) return;
        SB.el.classList.add('is-open');
        doc.body.style.overflow = 'hidden';
        doc.querySelectorAll('[data-jc-sb-open]').forEach(function (b) { b.setAttribute('aria-expanded', 'true'); });
        var f = SB.el.querySelector('.jc-sb-item.is-active') || SB.el.querySelector('.jc-sb-item');
        if (f) setTimeout(function () { f.focus({ preventScroll: true }); }, 50);
    };
    window.jcSidebarClose = function () {
        if (!SB.el || !SB.el.classList.contains('is-open')) return;
        SB.el.classList.remove('is-open');
        doc.body.style.overflow = '';
        doc.querySelectorAll('[data-jc-sb-open]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    };
    /** opts.navigate(url, title, el) — the shell's page loader (loadContent / showDashboard). */
    window.jcSidebarInit = function (opts) {
        SB.el = doc.getElementById('jcSidebar'); if (!SB.el) return;
        SB.navigate = opts && opts.navigate;
        SB.key = 'jc-sb-groups:' + (SB.el.getAttribute('data-role') || 'staff');
        var saved = []; try { saved = JSON.parse(ssGet(SB.key) || '[]') || []; } catch (e) {}
        SB.el.querySelectorAll('.jc-sb-group').forEach(function (g) { sbSetGroup(g, saved.indexOf(g.getAttribute('data-group')) > -1, false); });
        SB.el.addEventListener('click', function (e) {
            var p = e.target.closest('.jc-sb-parent');
            if (p) { var g = p.closest('.jc-sb-group'); sbSetGroup(g, !g.classList.contains('is-open')); return; }
            var a = e.target.closest('.jc-sb-item[data-url]');
            if (!a) return;
            e.preventDefault();
            if (SB.navigate) SB.navigate(a.getAttribute('data-url'), a.getAttribute('data-title') || a.textContent.trim(), a);
            window.jcSidebarClose();
        });
        if (opts && opts.initial) window.jcNavActivate(opts.initial);
    };
    doc.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('[data-jc-sb-open]')) { e.preventDefault(); window.jcSidebarOpen(); return; }
        if (e.target.closest && e.target.closest('[data-jc-sb-close]')) { e.preventDefault(); window.jcSidebarClose(); }
    });
    doc.addEventListener('keydown', function (e) { if (e.key === 'Escape' && SB.el && SB.el.classList.contains('is-open') && !topModal()) window.jcSidebarClose(); });
    window.addEventListener('resize', function () { if (window.innerWidth >= 992) window.jcSidebarClose(); });

    /* ── Header dropdowns: [data-jc-dd="panelId"] toggles .open on the panel ── */
    function ddClose(except) {
        doc.querySelectorAll('.jc-dd.open').forEach(function (p) {
            if (p === except) return;
            p.classList.remove('open');
            var b = doc.querySelector('[data-jc-dd="' + p.id + '"]'); if (b) b.setAttribute('aria-expanded', 'false');
        });
    }
    doc.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-jc-dd]');
        if (b) {
            e.preventDefault(); e.stopPropagation();
            var p = doc.getElementById(b.getAttribute('data-jc-dd')); if (!p) return;
            ddClose(p);
            var open = !p.classList.contains('open');
            p.classList.toggle('open', open); b.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!(e.target.closest && e.target.closest('.jc-dd'))) ddClose(null);
    });
    doc.addEventListener('keydown', function (e) { if (e.key === 'Escape') ddClose(null); });
    window.jcDropdownClose = function () { ddClose(null); };
    window.closeNotifDropdown = window.jcDropdownClose; // BA's bell script replaces this with its own

    /* ── Logout (sidebar) ── */
    window.jcLogout = function () {
        window.jcConfirm({ title: 'Log out?', text: 'You will need to sign in again to continue.', confirmText: 'Log out', cancelText: 'Cancel', variant: 'info', icon: 'fa-right-from-bracket' })
            .then(function (ok) { if (ok) window.location.href = '../logout.php'; });
    };
    doc.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-jc-logout]');
        if (b) { e.preventDefault(); ddClose(null); window.jcLogout(); }
    });

    /* ── Header clock: [data-jc-clock] (includes/ui_header.php jcHeaderClockHtml), every shell ──
          Shows the gym's time zone (data-jc-clock-tz; the device's own if the browser doesn't know
          it) and fills each [data-jc-clock-part]: time "9:43 PM" · weekday "Wednesday" · mon "Oct" ·
          day "7" · full "Wednesday, October 7, 2026". Turns over on each new minute, and at once
          when a background tab comes back. */
    var CLOCK_WD = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    var CLOCK_MON = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    var clockFmt = {}, clockTimer = null;
    function clockNow(tz) {
        var d = new Date(), p = {};
        if (clockFmt[tz] === undefined) {
            try {
                clockFmt[tz] = new Intl.DateTimeFormat('en-US', { timeZone: tz || undefined, year: 'numeric', month: 'numeric', day: 'numeric', weekday: 'long', hour: 'numeric', minute: '2-digit', hourCycle: 'h23' });
                if (!clockFmt[tz].formatToParts) clockFmt[tz] = null;
            } catch (e) { clockFmt[tz] = null; }
        }
        if (clockFmt[tz]) clockFmt[tz].formatToParts(d).forEach(function (x) { p[x.type.toLowerCase()] = x.value; });
        var t = {
            y: +p.year || d.getFullYear(), mo: (+p.month || d.getMonth() + 1) - 1, d: +p.day || d.getDate(),
            wd: p.weekday ? CLOCK_WD.indexOf(p.weekday) : d.getDay(),
            h: p.hour != null ? (+p.hour) % 24 : d.getHours(), mi: p.minute != null ? +p.minute : d.getMinutes()
        };
        // a browser without hourCycle support answers in 12-hour time with an AM/PM part
        if (p.dayperiod) t.h = (t.h % 12) + (/p/i.test(p.dayperiod) ? 12 : 0);
        if (t.wd < 0) t.wd = d.getDay();
        return t;
    }
    function clockRender(el) {
        var t = clockNow(el.getAttribute('data-jc-clock-tz') || ''), pad = function (n) { return (n < 10 ? '0' : '') + n; };
        var h12 = t.h % 12 || 12, mon = CLOCK_MON[t.mo], wd = CLOCK_WD[t.wd];
        var text = {
            time: h12 + ':' + pad(t.mi) + ' ' + (t.h < 12 ? 'AM' : 'PM'),
            weekday: wd, mon: mon.slice(0, 3), day: String(t.d),
            full: wd + ', ' + mon + ' ' + t.d + ', ' + t.y
        };
        el.querySelectorAll('[data-jc-clock-part]').forEach(function (n) {
            var part = n.getAttribute('data-jc-clock-part');
            if (text[part] != null && n.textContent !== text[part]) n.textContent = text[part];
            if (part === 'time') n.setAttribute('datetime', t.y + '-' + pad(t.mo + 1) + '-' + pad(t.d) + 'T' + pad(t.h) + ':' + pad(t.mi));
        });
    }
    function clockTick() {
        clearTimeout(clockTimer);
        var els = doc.querySelectorAll('[data-jc-clock]');
        if (!els.length) return;
        els.forEach(clockRender);
        clockTimer = setTimeout(clockTick, 60000 - (Date.now() % 60000) + 50);   // just after the next minute starts
    }
    window.jcClockRefresh = clockTick;
    doc.addEventListener('DOMContentLoaded', clockTick);
    doc.addEventListener('visibilitychange', function () { if (doc.visibilityState === 'visible') clockTick(); });

    /* ── Time picker: <input type="time" data-jc-time> → hour · minutes · AM|PM ──
          The input stays (as a hidden field) and holds the time as "HH:MM", 24 h, so
          forms and scripts read and set .value as before. After setting .value from a
          script, dispatch "change" (or call jcTimeSync(input)) to update the picker;
          input.focus() focuses the hour. A form reset clears it. Options:
            data-jc-time-min / data-jc-time-max  "05:00" / "24:00": hours outside are disabled
            data-jc-time-step                    minutes between choices (default 15)
            data-jc-time-end                     12:00 AM = midnight at the END of the day ("24:00") */
    function tmMin(v) { var m = /^(\d{1,2}):(\d{2})/.exec(v || ''); return m ? (+m[1]) * 60 + (+m[2]) : null; }
    function tmStr(n) { return (n < 600 ? '0' : '') + Math.floor(n / 60) + ':' + (n % 60 < 10 ? '0' : '') + (n % 60); }
    function initTimes(scope) {
        scope.querySelectorAll('input[type="time"][data-jc-time]').forEach(timePicker);
    }
    function timePicker(input) {
        var step = Math.max(1, parseInt(input.getAttribute('data-jc-time-step') || '15', 10));
        var lo = tmMin(input.getAttribute('data-jc-time-min')), hi = tmMin(input.getAttribute('data-jc-time-max'));
        if (lo === null) lo = 0;
        if (hi === null) hi = 1440;
        var isEnd = input.hasAttribute('data-jc-time-end');
        var value = input.value, initial = input.defaultValue;
        input.type = 'hidden';            // also stops this init from matching it again; can hold "24:00"
        input.value = value;              // (a hidden field's value IS its default, so reset is handled below)
        var id = input.id || ('jcTime' + Math.random().toString(36).slice(2, 8));
        var label = input.id ? doc.querySelector('label[for="' + input.id + '"]') : null;
        var hours = '<option value="">--</option>', mins = '', h, m;
        for (h = 1; h <= 12; h++) hours += '<option value="' + h + '">' + h + '</option>';
        for (m = 0; m < 60; m += step) mins += '<option value="' + m + '">' + (m < 10 ? '0' : '') + m + '</option>';
        var wrap = doc.createElement('div');
        wrap.className = 'jc-time';
        wrap.setAttribute('role', 'group');
        wrap.innerHTML = '<select class="jc-input" id="' + id + '_h" aria-label="Hour">' + hours + '</select>'
                       + '<span class="jc-time-sep" aria-hidden="true">:</span>'
                       + '<select class="jc-input" aria-label="Minutes">' + mins + '</select>'
                       + '<span class="jc-pills jc-time-ap" role="group" aria-label="AM or PM">'
                       + '<button type="button" class="jc-pill" data-ap="am" aria-pressed="true">AM</button>'
                       + '<button type="button" class="jc-pill" data-ap="pm" aria-pressed="false">PM</button></span>';
        input.insertAdjacentElement('afterend', wrap);
        if (label) {
            if (!label.id) label.id = id + '_lbl';
            wrap.setAttribute('aria-labelledby', label.id);
            label.htmlFor = id + '_h';    // clicking the label focuses the hour
        }
        var hSel = wrap.querySelectorAll('select')[0], mSel = wrap.querySelectorAll('select')[1];
        var apBtns = wrap.querySelectorAll('[data-ap]'), pm = false, writing = false;
        // minutes since midnight; with data-jc-time-end, 12:00 AM is the end of the day
        function at(hr, mn, isPm) { var t = (hr % 12 + (isPm ? 12 : 0)) * 60 + mn; return (isEnd && !isPm && hr === 12 && mn === 0) ? 1440 : t; }
        function ok(t) { return t >= lo && t <= hi; }
        function paint() {
            apBtns.forEach(function (b) { b.setAttribute('aria-pressed', (b.getAttribute('data-ap') === 'pm') === pm ? 'true' : 'false'); });
            [].forEach.call(hSel.options, function (o) {
                if (!o.value) return;
                var any = false;
                for (var mn = 0; mn < 60 && !any; mn += step) any = ok(at(+o.value, mn, pm));
                o.disabled = !any;
            });
            [].forEach.call(mSel.options, function (o) { o.disabled = !!hSel.value && !ok(at(+hSel.value, +o.value, pm)); });
        }
        function firstOk(sel) { return [].filter.call(sel.options, function (o) { return o.value !== '' && !o.disabled; })[0]; }
        function write() {   // picker → input (+ input/change events for the page's own listeners)
            var v = '';
            if (hSel.value) {
                var t = at(+hSel.value, +mSel.value, pm);
                v = t === 1440 ? '24:00' : tmStr(t);
            }
            if (input.value === v) return;
            input.value = v;
            writing = true;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            writing = false;
        }
        // a stored time between the steps (e.g. 4:10 PM) gets its own minutes option, so the
        // picker shows exactly what will be saved instead of rounding it silently
        function minuteOption(mn) {
            [].forEach.call(mSel.querySelectorAll('option[data-extra]'), function (o) { if (+o.value !== mn) o.remove(); });
            if ([].some.call(mSel.options, function (o) { return +o.value === mn; })) return;
            var o = doc.createElement('option');
            o.value = String(mn); o.textContent = (mn < 10 ? '0' : '') + mn; o.setAttribute('data-extra', '1');
            var before = [].filter.call(mSel.options, function (x) { return +x.value > mn; })[0];
            mSel.insertBefore(o, before || null);
        }
        function read() {    // input → picker
            var t = tmMin(input.value);
            if (t === null) { pm = false; hSel.value = ''; mSel.value = '0'; }
            else if (t >= 1440) { pm = false; hSel.value = '12'; mSel.value = '0'; }
            else { pm = t >= 720; hSel.value = String(Math.floor(t / 60) % 12 || 12); minuteOption(t % 60); mSel.value = String(t % 60); }
            paint();
        }
        hSel.addEventListener('change', function () {
            paint();
            var mo = mSel.options[mSel.selectedIndex];
            if (mo && mo.disabled) { var f = firstOk(mSel); if (f) mSel.value = f.value; }
            write();
        });
        mSel.addEventListener('change', write);
        apBtns.forEach(function (b) {
            b.addEventListener('click', function () {
                pm = b.getAttribute('data-ap') === 'pm';
                paint();
                // the hour / minutes chosen may not exist in this half of the day: take the nearest that does
                var ho = hSel.options[hSel.selectedIndex];
                if (hSel.value && ho.disabled) { var f = firstOk(hSel); hSel.value = f ? f.value : ''; paint(); }
                var mo = mSel.options[mSel.selectedIndex];
                if (hSel.value && mo && mo.disabled) { var g = firstOk(mSel); if (g) mSel.value = g.value; }
                write();
            });
        });
        input.addEventListener('change', function () { if (!writing) read(); });
        input.addEventListener('input', function () { if (!writing) read(); });
        // "reset" fires before the form resets its fields: put the original value back now
        if (input.form) input.form.addEventListener('reset', function () { input.value = initial; read(); });
        input.focus = function () { hSel.focus(); };
        input._jcTimeRead = read;
        read();
    }
    window.jcTimeSync = function (input) { if (input && input._jcTimeRead) input._jcTimeRead(); };

    /* ── Init: runs on load and on every DOM insertion (PM/BA: everything below; trainer /
          member shells: when a page brings jc tables, a server toolbar or a live root) ── */
    function jcInit(scope) {
        scope = scope || doc;
        if (!scope.querySelectorAll) return;
        prepTips(scope);
        scope.querySelectorAll('table[data-jc-table]').forEach(initClientTable);
        scope.querySelectorAll('form[data-jc-server]').forEach(initServerForm);
        initTimes(scope);
        initSparks(scope);
        adoptModals(scope);
        restoreFocus(scope);
        centerActive(scope);
    }
    window.jcInit = jcInit;
    // Pills / tab bars scroll sideways on phones: bring the selected one into view (horizontal only)
    function centerActive(scope) {
        var run = function () {
            scope.querySelectorAll('.jc-pills, .jc-tabbar').forEach(function (strip) {
                if (strip.scrollWidth <= strip.clientWidth + 1) return;
                var a = strip.querySelector('[aria-pressed="true"], [aria-selected="true"], [aria-current="page"], .is-active');
                if (!a) return;
                var s = strip.getBoundingClientRect(), r = a.getBoundingClientRect();
                strip.scrollLeft += (r.left - s.left) - (s.width - r.width) / 2;
            });
        };
        run();
        if (doc.fonts && doc.fonts.ready) doc.fonts.ready.then(run);
    }
    var RELEVANT = '[data-jc-table], [data-jc-server], [data-jc-spark], .modal, .jc-btn--icon[title], [data-jc-tip-title], .jc-pills, .jc-tabbar, [data-jc-time]';
    // Trainer / member shells: only the opt-in pieces (data-jc-table, a data-jc-server
    // toolbar, a data-jc-live page, a data-jc-time picker) — nothing else on those pages changes behaviour.
    var RELEVANT_OTHER = '[data-jc-table], [data-jc-server], [data-jc-live], .jc-btn--icon[title], [data-jc-time]';
    doc.addEventListener('DOMContentLoaded', function () {
        var staff = isStaff(), sel = staff ? RELEVANT : RELEVANT_OTHER;
        if (staff || doc.querySelector(RELEVANT_OTHER)) jcInit(doc);
        var busy = false;
        var mo = new MutationObserver(function (records) {
            if (busy) return;
            var hit = false;
            for (var i = 0; i < records.length && !hit; i++) {
                var added = records[i].addedNodes;
                for (var j = 0; j < added.length; j++) {
                    var n = added[j];
                    if (n.nodeType === 1 && (n.matches(sel) || n.querySelector(sel))) { hit = true; break; }
                }
            }
            if (!hit) return;
            busy = true;
            try { jcInit(doc); } finally { mo.takeRecords(); busy = false; }
        });
        mo.observe(doc.body, { childList: true, subtree: true });
    });
})();

/* ════════════════════════════════════════════════════════════════════════
   CALENDAR JUMP — the title of a month / week / day calendar ("October 2026")
   becomes a button that opens a year · month · day picker, so a far-away date
   takes one pick instead of many Next clicks (BA Sessions, Trainer availability).
     jcCalJump(titleEl, { get: function () { return { date: 'Y-m-d', view: 'month'|'week'|'day' }; },
                          pick: function (ymd, unit) {} })      unit: 'month' | 'day'
   Month view: a month tile jumps there. Week / Day view: a month tile shows that
   month's days, and a day jumps to it. Today, Esc, outside click and the arrow
   keys work as expected. Calling it again on the same title only swaps the callbacks.
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';
    if (window.jcCalJump) return;
    var MON = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var DOW = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];
    var LONG_DOW = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    function parse(s) { var p = String(s || '').split('-'); var d = new Date(+p[0], (+p[1] || 1) - 1, +p[2] || 1); return isNaN(d) ? new Date() : d; }
    function today() { return ymd(new Date()); }
    function mondayOf(s) { var d = parse(s); d.setDate(d.getDate() - (d.getDay() + 6) % 7); return ymd(d); }
    function addDays(s, n) { var d = parse(s); d.setDate(d.getDate() + n); return ymd(d); }

    window.jcCalJump = function (title, o) {
        if (!title) return null;
        title._jcCj = o || {};
        if (title._jcCjPop && title._jcCjPop.isConnected) return title._jcCjPop;
        var host = title.parentNode, pop = document.createElement('div'), view = { y: 0, m: 0 }, open = false;
        host.classList.add('jc-caljump-host');
        title.classList.add('jc-caljump-trigger');
        title.setAttribute('role', 'button');
        title.setAttribute('tabindex', '0');
        title.setAttribute('aria-haspopup', 'dialog');
        title.setAttribute('aria-expanded', 'false');
        title.setAttribute('aria-description', 'Choose a year, month and day');
        pop.className = 'jc-caljump';
        pop.hidden = true;
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', 'Go to a date');
        host.appendChild(pop);
        title._jcCjPop = pop;

        function cur() {
            var s = (title._jcCj.get && title._jcCj.get()) || {};
            return { date: s.date || today(), view: s.view === 'week' || s.view === 'day' ? s.view : 'month' };
        }
        function render() {
            var c = cur(), sel = parse(c.date), t = parse(today()), y = view.y, m = view.m;
            var h = '<div class="jc-caljump-head"><div class="jc-caljump-year">'
                  + '<button type="button" data-cj="prev" aria-label="Previous year"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>'
                  + '<span aria-live="polite">' + y + '</span>'
                  + '<button type="button" data-cj="next" aria-label="Next year"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button></div>'
                  + '<button type="button" class="jc-caljump-today" data-cj="today">Today</button></div>';
            h += '<div class="jc-caljump-months" role="group" aria-label="Months of ' + y + '">' + MON.map(function (n, i) {
                var on = c.view === 'month' ? (y === sel.getFullYear() && i === sel.getMonth()) : i === m;
                return '<button type="button" data-cj="month" data-m="' + i + '" aria-pressed="' + on + '"' + (y === t.getFullYear() && i === t.getMonth() ? ' class="is-today"' : '')
                     + ' aria-label="' + n + ' ' + y + '">' + n.slice(0, 3) + '</button>';
            }).join('') + '</div>';
            if (c.view !== 'month') {
                var first = new Date(y, m, 1), start = new Date(y, m, 1 - (first.getDay() + 6) % 7), now = today();
                var wk0 = c.view === 'week' ? mondayOf(c.date) : null, wk1 = wk0 ? addDays(wk0, 6) : null, days = '';
                for (var i = 0; i < 42; i++) {
                    var d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i), s = ymd(d);
                    if (i === 35 && d.getMonth() !== m) break;   // no sixth row made only of next month's days
                    var cls = (d.getMonth() !== m ? ' is-out' : '') + (s === now ? ' is-today' : '') + (wk0 && s >= wk0 && s <= wk1 ? ' is-week' : '');
                    days += '<button type="button" data-cj="day" data-d="' + s + '"' + (cls ? ' class="' + cls.trim() + '"' : '') + ' aria-pressed="' + (s === c.date) + '"'
                          + ' aria-label="' + LONG_DOW[(d.getDay() + 6) % 7] + ', ' + MON[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() + '">' + d.getDate() + '</button>';
                }
                h += '<div class="jc-caljump-days"><p class="jc-caljump-label">' + MON[m] + ' ' + y + (c.view === 'week' ? ' · pick a day to open its week' : '') + '</p>'
                   + '<div class="jc-caljump-dow" aria-hidden="true">' + DOW.map(function (x) { return '<span>' + x + '</span>'; }).join('') + '</div>'
                   + '<div class="jc-caljump-grid" role="group" aria-label="Days of ' + MON[m] + ' ' + y + '">' + days + '</div></div>';
            }
            pop.innerHTML = h;
        }
        function focusSel() {
            var b = pop.querySelector('.jc-caljump-grid [aria-pressed="true"]') || pop.querySelector('.jc-caljump-months [aria-pressed="true"]') || pop.querySelector('[data-cj="month"]');
            if (b) b.focus();
        }
        function place() {
            if (window.matchMedia && window.matchMedia('(max-width: 575.98px)').matches) { pop.style.left = ''; return; }
            pop.style.left = Math.max(0, title.offsetLeft + title.offsetWidth / 2 - 156) + 'px';
        }
        function show() {
            var c = cur(), d = parse(c.date);
            view.y = d.getFullYear(); view.m = d.getMonth();
            open = true; pop.hidden = false; title.setAttribute('aria-expanded', 'true');
            render(); place(); focusSel();
        }
        function hide(back) {
            if (!open) return;
            open = false; pop.hidden = true; title.setAttribute('aria-expanded', 'false');
            if (back) title.focus();
        }
        function pick(s, unit) { hide(true); if (typeof title._jcCj.pick === 'function') title._jcCj.pick(s, unit); }
        function outside(e) {
            if (!pop.isConnected) { document.removeEventListener('mousedown', outside, true); return; }
            if (open && !pop.contains(e.target) && !title.contains(e.target)) hide(false);
        }
        function onEsc(e) {   // Esc with the focus outside the picker (inside it, its own handler runs first)
            if (!pop.isConnected) { document.removeEventListener('keydown', onEsc); return; }
            if (open && e.key === 'Escape') { e.preventDefault(); hide(true); }
        }

        title.addEventListener('click', function () { if (open) hide(false); else show(); });
        title.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') { e.preventDefault(); show(); }
        });
        pop.addEventListener('click', function (e) {
            var b = e.target.closest('button'); if (!b) return;
            var a = b.getAttribute('data-cj');
            if (a === 'prev' || a === 'next') { view.y += a === 'next' ? 1 : -1; render(); pop.querySelector('[data-cj="' + a + '"]').focus(); return; }
            if (a === 'today') { pick(today(), 'day'); return; }
            if (a === 'month') {
                var mm = +b.getAttribute('data-m');
                if (cur().view === 'month') { pick(ymd(new Date(view.y, mm, 1)), 'month'); return; }
                view.m = mm; render();
                var f = pop.querySelector('[data-cj="month"][data-m="' + mm + '"]'); if (f) f.focus();
                return;
            }
            if (a === 'day') pick(b.getAttribute('data-d'), 'day');
        });
        pop.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); hide(true); return; }
            var grp = e.target.parentNode, cols = grp && grp.classList ? (grp.classList.contains('jc-caljump-months') ? 4 : grp.classList.contains('jc-caljump-grid') ? 7 : 0) : 0;
            var step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -cols, ArrowDown: cols }[e.key];
            if (!cols || !step) return;
            var btns = Array.prototype.slice.call(grp.children), j = btns.indexOf(e.target) + step;
            if (btns[j]) { e.preventDefault(); btns[j].focus(); }
        });
        document.addEventListener('mousedown', outside, true);
        document.addEventListener('keydown', onEsc);
        return pop;
    };
})();
