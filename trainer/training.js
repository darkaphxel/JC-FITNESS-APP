/* ════════════════════════════════════════════════════════════════════════
   TRAINER — training flow kit (window.TR)
   Loaded once by trainer/dashboard.php; every page of the flow (Sessions,
   Workout Planner, Record Session, the home, My Members, Member Progress)
   calls these from its handlers:
     TR.go(url, title)            SPA navigation (respects an unsaved-work guard)
     TR.get(url) / TR.post(url, data)   JSON helpers (CSRF + X-Requested-With)
     TR.session(id)               session drawer (details + the next step)
     TR.noShow(id, name) · TR.cancel(id, name, date) · TR.move(id) · TR.book({member_id})
     TR.modal({...}) · TR.sheet({...})     overlays (Esc / backdrop close)
     TR.library(host, {...})      exercise library (search, muscle chips, add)
     TR.changed(kind, id)         after a change: the page refreshes itself
   Pages hook in with window.trAfterChange(kind, id) (reset on every navigation).
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';
    var doc = document;
    var TR = window.TR = window.TR || {};

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    TR.esc = esc;
    TR.csrf = function () { return window.TR_CSRF || ''; };
    TR.MODE = { load: 'kg × reps', reps: 'reps', time: 'timed' };

    TR.go = function (url, title) {
        if (typeof window.loadContent === 'function') window.loadContent(url, title || '');
        else window.location.href = url;
    };
    TR.toast = function (msg, type) { if (window.jcToast) window.jcToast(msg, type || 'success'); };
    TR.confirm = function (o) {
        if (window.jcConfirm) return window.jcConfirm(o);
        return Promise.resolve(window.confirm((o.title || '') + (o.text ? '\n\n' + o.text : '')));
    };

    function reply(r) {
        if (r.redirected && /login|logout/i.test(r.url)) {
            if (typeof window.jcSessionExpired === 'function') window.jcSessionExpired(r.url);
            throw new Error('Your session has ended. Please sign in again.');
        }
        return r.text().then(function (t) {
            try { return JSON.parse(t); } catch (e) { throw new Error(r.ok ? 'The server sent an unexpected reply. Please try again.' : 'The server could not finish that (' + r.status + ').'); }
        });
    }
    TR.get = function (url) {
        return fetch(url + (url.indexOf('?') > -1 ? '&' : '?') + '_t=' + Date.now(), {
            credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(reply);
    };
    /** Form-encoded POST; object / array values travel as JSON strings (read with json_decode). */
    TR.post = function (url, data) {
        var p = new URLSearchParams();
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (v === undefined || v === null) return;
            p.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
        });
        if (!p.has('csrf_token')) p.append('csrf_token', TR.csrf());
        return fetch(url, {
            method: 'POST', credentials: 'same-origin', body: p,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }
        }).then(reply);
    };

    /** After a change (no-show, cancel, booking, move): the page decides how to refresh. */
    TR.changed = function (kind, id) {
        if (typeof window.trAfterChange === 'function' && window.trAfterChange(kind, id) !== false) return;
        var live = doc.querySelector('#dynamic-content [data-jc-live]');
        if (live && window.jcLiveRefresh && window.jcLiveRefresh(live)) return;
        if (typeof window.trReload === 'function') window.trReload();
    };

    // ── Overlays ─────────────────────────────────────────────────────────
    var uid = 0;
    function overlay(o, sheet) {
        o = o || {};
        var id = 'trDlg' + (++uid);
        var wrap = doc.createElement('div');
        wrap.className = 'tr-overlay jc-staff' + (sheet ? ' tr-overlay--sheet' : '');
        wrap.setAttribute('data-spa-temp', '');
        var head = o.noHead ? '' :
            '<div class="tr-dialog-head"><div style="min-width:0"><h3 class="tr-dialog-title" id="' + id + 't">' + esc(o.title || '') + '</h3>' +
            (o.sub ? '<p class="tr-dialog-sub">' + o.sub + '</p>' : '') + '</div>' +
            '<button type="button" class="jc-btn jc-btn--icon" data-tr-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>';
        var inner = head + '<div class="tr-dialog-body"' + (o.flush ? ' style="padding:0"' : '') + '>' + (o.body || '') + '</div>' +
                    (o.foot ? '<div class="tr-dialog-foot">' + o.foot + '</div>' : '');
        wrap.innerHTML = sheet
            ? '<div class="tr-sheet" role="dialog" aria-modal="true" aria-labelledby="' + id + 't">' + inner + '</div>'
            : '<div class="tr-dialog tr-dialog--' + (o.size || 'md') + '" role="dialog" aria-modal="true" aria-labelledby="' + id + 't">' + inner + '</div>';
        doc.body.appendChild(wrap);
        var prev = doc.activeElement, closed = false;
        function isTop() { var all = doc.querySelectorAll('.tr-overlay'); return all[all.length - 1] === wrap; }
        function onKey(e) {
            if (e.key !== 'Escape' || !isTop() || doc.querySelector('.modal.show')) return;
            if (doc.querySelector('.jc-menu-list.is-open')) return; // the row menu closes first
            e.stopPropagation(); api.close();
        }
        var api = {
            el: wrap,
            body: wrap.querySelector('.tr-dialog-body'),
            foot: wrap.querySelector('.tr-dialog-foot'),
            setTitle: function (t) { var h = wrap.querySelector('.tr-dialog-title'); if (h) h.textContent = t; },
            close: function () {
                if (closed) return;
                if (o.beforeClose && o.beforeClose() === false) return;
                closed = true;
                doc.removeEventListener('keydown', onKey, true);
                wrap.classList.remove('is-in');
                setTimeout(function () { if (wrap.parentNode) wrap.parentNode.removeChild(wrap); }, 160);
                if (o.onClose) o.onClose();
                if (prev && prev.focus && prev.isConnected) { try { prev.focus({ preventScroll: true }); } catch (e) {} }
            }
        };
        wrap.addEventListener('mousedown', function (e) { if (e.target === wrap) api.close(); });
        wrap.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-tr-close]')) api.close(); });
        doc.addEventListener('keydown', onKey, true);
        requestAnimationFrame(function () {
            wrap.classList.add('is-in');
            var f = wrap.querySelector('[autofocus]') || wrap.querySelector('.tr-dialog-body input:not([type=hidden]), .tr-dialog-body textarea');
            if (f && !o.noFocus) { try { f.focus({ preventScroll: true }); } catch (e) {} }
        });
        return api;
    }
    TR.modal = function (o) { return overlay(o, false); };
    TR.sheet = function (o) { return overlay(o, true); };
    TR.loadingHtml = function (t) { return '<div class="tr-loading"><span class="jc-spinner" aria-hidden="true"></span>' + esc(t || 'Loading…') + '</div>'; };
    TR.errorHtml = function (t) { return '<div class="tr-empty"><i class="fa-solid fa-circle-exclamation"></i><b>Something went wrong</b><p>' + esc(t || 'Please try again.') + '</p></div>'; };

    TR.avatar = function (d, size) {
        size = size || 40;
        var ini = esc(d.initials || '?');
        return '<span class="tr-av" style="--tr-av:' + size + 'px" aria-hidden="true">' +
               (d.photo ? '<img src="' + esc(d.photo) + '" alt="" data-initials="' + ini + '" onerror="jcAvatarFallback(this)">' : '<span>' + ini + '</span>') + '</span>';
    };
    TR.btn = function (a, extra) {
        if (!a) return '';
        var tone = { primary: 'jc-btn--primary', secondary: 'jc-btn--secondary', warning: 'jc-btn--warning', ghost: 'jc-btn--ghost' }[a.tone] || 'jc-btn--secondary';
        return '<button type="button" class="jc-btn ' + tone + (extra ? ' ' + extra : '') + '" data-tr-url="' + esc(a.url || '') + '" data-tr-title="' + esc(a.title || '') + '">' +
               '<i class="fa-solid ' + esc(a.icon || 'fa-arrow-right') + '" aria-hidden="true"></i>' + esc(a.label) + '</button>';
    };

    // ── Session drawer ──────────────────────────────────────────────────
    TR.session = function (sid) {
        var m = TR.modal({ title: 'Session', body: TR.loadingHtml('Loading the session…'), size: 'md' });
        TR.get('ajax_get_session_details.php?session_id=' + encodeURIComponent(sid)).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Could not load this session.');
            m.setTitle(d.day_label + ' · ' + d.time_label);
            m.body.innerHTML = drawerHtml(d);
            var acts = [];
            if (d.next && d.next.url) acts.push(TR.btn(d.next));
            if (d.can_move) acts.push('<button type="button" class="jc-btn jc-btn--secondary" data-act="move"><i class="fa-solid fa-calendar-day" aria-hidden="true"></i>Move</button>');
            if (d.can_noshow) acts.push('<button type="button" class="jc-btn jc-btn--secondary" data-act="noshow"><i class="fa-solid fa-user-slash" aria-hidden="true"></i>No-show</button>');
            if (d.can_cancel) acts.push('<button type="button" class="jc-btn jc-btn--danger" data-act="cancel"><i class="fa-solid fa-xmark" aria-hidden="true"></i>Cancel session</button>');
            var foot = doc.createElement('div');
            foot.className = 'tr-dialog-foot';
            foot.innerHTML = '<div class="tr-drawer-actions" style="width:100%">' + acts.join('') + '</div>';
            m.el.querySelector('.tr-dialog, .tr-sheet').appendChild(foot);
            m.el.addEventListener('click', function (e) {
                var u = e.target.closest('[data-tr-url]');
                if (u && u.getAttribute('data-tr-url')) { m.close(); TR.go(u.getAttribute('data-tr-url'), u.getAttribute('data-tr-title')); return; }
                var a = e.target.closest('[data-act]'); if (!a) return;
                var act = a.getAttribute('data-act');
                m.close();
                if (act === 'move') TR.move(d.session_id, d);
                else if (act === 'noshow') TR.noShow(d.session_id, d.member_name);
                else if (act === 'cancel') TR.cancel(d.session_id, d.member_name, d.session_date);
                else if (act === 'message') TR.go('messages.php?member_id=' + d.member_id, 'Messages');
                else if (act === 'progress') TR.go('member_progress.php?id=' + d.member_id, 'Member Progress');
                else if (act === 'book') TR.book({ member_id: d.member_id });
            });
        }).catch(function (e) { m.body.innerHTML = TR.errorHtml(e.message); });
    };
    function drawerHtml(d) {
        var badge = '<span class="jc-badge jc-badge--' + esc(d.badge[1]) + '">' + esc(d.badge[0]) + '</span>';
        var h = '<div class="tr-drawer-head">' + TR.avatar(d, 52) + '<div style="min-width:0"><h4 class="tr-drawer-name">' + esc(d.member_name) + '</h4>' +
                '<div class="tr-drawer-meta"><span class="jc-badge jc-badge--neutral jc-badge--nodot">' + esc(d.member_code) + '</span>' + badge +
                (d.health ? '<span class="jc-badge jc-badge--warning jc-badge--nodot" title="' + esc(d.health) + '"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i>Health note</span>' : '') +
                '</div></div></div>';
        h += '<dl class="tr-facts">' +
             '<div class="tr-fact"><dt>When</dt><dd>' + esc(d.day_label) + ' · ' + esc(d.time_label) + '</dd></div>' +
             '<div class="tr-fact"><dt>Goal · level</dt><dd>' + esc(d.goal || '—') + '</dd></div>' +
             (d.alert ? '<div class="tr-fact tr-fact--full tr-fact--warn"><dt>Needs a new time</dt><dd>' + esc(d.alert) + '</dd></div>' : '') +
             (d.health ? '<div class="tr-fact tr-fact--full tr-fact--warn"><dt>Health note</dt><dd>' + esc(d.health) + '</dd></div>' : '') +
             '</dl>';
        if (d.log && d.log.items && d.log.items.length) {
            h += '<p class="tr-section-label">What was done</p><ul class="tr-exlist">' + d.log.items.map(function (x, i) {
                return '<li><span class="tr-exlist-n">' + (i + 1) + '</span><span class="tr-dot" style="background:' + esc(x.color) + '"></span><span class="tr-exlist-name">' + esc(x.name) + '</span><span class="tr-exlist-val">' + esc(x.label) + '</span></li>';
            }).join('') + '</ul>';
        } else if (d.plan && d.plan.items && d.plan.items.length) {
            h += '<p class="tr-section-label">Planned workout · ' + esc(d.plan.name) + '</p><ul class="tr-exlist">' + d.plan.items.map(function (x, i) {
                return '<li><span class="tr-exlist-n">' + (i + 1) + '</span><span class="tr-dot" style="background:' + esc(x.color) + '"></span><span class="tr-exlist-name">' + esc(x.name) + '</span><span class="tr-exlist-val">' + esc(x.text) + '</span></li>';
            }).join('') + '</ul>';
        } else if (d.state !== 'cancelled' && d.state !== 'no_show') {
            h += '<div class="tr-empty" style="padding:18px 12px"><i class="fa-solid fa-dumbbell"></i><b>No workout planned yet</b><p>Plan it now, or start the session and add exercises as you go.</p></div>';
        }
        if (d.notes) h += '<p class="tr-section-label" style="margin-top:16px">Notes</p><p style="margin:0;font-size:13px;white-space:pre-wrap;overflow-wrap:anywhere">' + esc(d.notes) + '</p>';
        h += '<div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:16px">' +
             '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-act="message"><i class="fa-solid fa-comment" aria-hidden="true"></i>Message</button>' +
             '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-act="progress"><i class="fa-solid fa-chart-line" aria-hidden="true"></i>Progress</button>' +
             '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-act="book"><i class="fa-solid fa-calendar-plus" aria-hidden="true"></i>Book another</button></div>';
        return h;
    }

    // ── Quick actions ───────────────────────────────────────────────────
    TR.noShow = function (sid, name) {
        TR.confirm({ title: 'Mark as no-show?', text: (name || 'The member') + " didn't come to this session. It won't count as a workout.",
                     confirmText: 'Mark no-show', cancelText: 'Keep it', variant: 'warning', icon: 'fa-user-slash' })
            .then(function (ok) {
                if (!ok) return;
                return TR.post('ajax_trainer_actions.php', { action: 'noshow', session_id: sid }).then(function (d) {
                    if (!d.success) throw new Error(d.message || 'Could not update the session.');
                    TR.toast(d.message || 'Marked as no-show.');
                    TR.changed('noshow', sid);
                });
            })
            .catch(function (e) { TR.toast(e.message, 'error'); });
    };

    TR.cancel = function (sid, name, date) {
        var when = date ? new Date(date + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) : '';
        var m = TR.modal({
            title: 'Cancel session', size: 'sm',
            sub: 'With <b>' + esc(name || 'the member') + '</b>' + (when ? ' on ' + esc(when) : ''),
            body: '<label class="tr-label" for="trCancelWhy">Reason <span class="jc-required">*</span></label>' +
                  '<textarea id="trCancelWhy" class="jc-input" rows="3" maxlength="500" placeholder="e.g. Member asked to move it to next week"></textarea>' +
                  '<p class="tr-help"><i class="fa-solid fa-bell" aria-hidden="true"></i>The member is told, with this reason.</p>',
            foot: '<button type="button" class="jc-btn jc-btn--secondary" data-tr-close>Keep session</button>' +
                  '<button type="button" class="jc-btn jc-btn--primary" data-ok><i class="fa-solid fa-xmark" aria-hidden="true"></i>Cancel session</button>'
        });
        var ta = m.el.querySelector('#trCancelWhy'), ok = m.el.querySelector('[data-ok]');
        ok.addEventListener('click', function () {
            var why = ta.value.trim();
            if (!why) { ta.classList.add('is-invalid'); ta.focus(); return; }
            window.jcBtnLoading && window.jcBtnLoading(ok, true);
            TR.post('ajax_trainer_actions.php', { action: 'cancel', session_id: sid, reason: why }).then(function (d) {
                if (!d.success) throw new Error(d.message || 'Could not cancel the session.');
                m.close();
                TR.toast(d.message || 'Session cancelled.');
                TR.changed('cancel', sid);
            }).catch(function (e) {
                window.jcBtnLoading && window.jcBtnLoading(ok, false);
                TR.toast(e.message, 'error');
            });
        });
    };

    /** Move and Book use the shared picker loaded by the shell (book_session.js). */
    TR.move = function (sid, info) {
        if (typeof window.trMoveOpen === 'function') { window.trMoveOpen(sid, info); return; }
        TR.go('schedule_calendar.php?view=agenda&move=' + encodeURIComponent(sid), 'Sessions');
    };
    TR.book = function (o) {
        o = o || {};
        if (typeof window.trBookOpen === 'function') { window.trBookOpen(o); return; }
        TR.go('schedule_calendar.php?view=agenda&book=1' + (o.member_id ? '&member_id=' + o.member_id : ''), 'Sessions');
    };

    // ── Exercise library ────────────────────────────────────────────────
    TR._lib = TR._lib || {};
    TR.loadLibrary = function (memberId, fresh) {
        var key = 'm' + (memberId || 0);
        if (!fresh && TR._lib[key]) return Promise.resolve(TR._lib[key]);
        return TR.get('training_api.php?action=library&member_id=' + (memberId || 0)).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Could not load the exercise library.');
            TR._lib[key] = d;
            return d;
        });
    };
    TR.libraryReset = function () { TR._lib = {}; };

    var GROUPS = ['Chest', 'Back', 'Legs', 'Shoulders', 'Biceps', 'Triceps', 'Core', 'Full Body', 'Cardio', 'Mobility', 'Other'];
    var GROUP_COLOR = { Chest: '#ef4444', Back: '#3b82f6', Shoulders: '#f59e0b', Biceps: '#8b5cf6', Triceps: '#a855f7', Legs: '#10b981',
                        Core: '#06b6d4', 'Full Body': '#f97316', Cardio: '#ec4899', Mobility: '#14b8a6', Other: '#94a3b8' };
    TR.groupColor = function (g) { return GROUP_COLOR[g] || '#94a3b8'; };

    /**
     * Renders the library into host. o: memberId, memberFirst, title, closable,
     * isAdded(eid) → bool, onAdd(item) → Promise|bool, onClose()
     */
    TR.library = function (host, o) {
        o = o || {};
        var st = { data: null, q: '', group: '', equip: '', limit: 40, creating: false };
        host.classList.add('trl');
        host.innerHTML =
            '<div class="trl-head">' +
              '<div class="trl-top"><h3 class="trl-title"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>' + esc(o.title || 'Exercise library') + '</h3>' +
              (o.closable ? '<button type="button" class="jc-btn jc-btn--icon" data-trl-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>' : '') + '</div>' +
              '<div class="trl-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" placeholder="Search exercises…" aria-label="Search exercises" autocomplete="off" data-trl-q></div>' +
              '<div class="trl-filters" role="group" aria-label="Muscle group" data-trl-groups></div>' +
              '<div class="trl-row2"><select class="jc-select" aria-label="Equipment" data-trl-equip><option value="">Any equipment</option></select></div>' +
            '</div>' +
            '<div class="trl-body" data-trl-body>' + TR.loadingHtml('Loading exercises…') + '</div>';
        var qEl = host.querySelector('[data-trl-q]'), body = host.querySelector('[data-trl-body]');
        var gEl = host.querySelector('[data-trl-groups]'), eEl = host.querySelector('[data-trl-equip]');
        var timer = null;

        qEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { st.q = qEl.value.trim().toLowerCase(); st.limit = 40; render(); }, 120); });
        qEl.addEventListener('keydown', function (e) { if (e.key === 'Escape' && qEl.value) { e.stopPropagation(); qEl.value = ''; st.q = ''; render(); } });
        eEl.addEventListener('change', function () { st.equip = eEl.value; st.limit = 40; render(); });
        gEl.addEventListener('click', function (e) {
            var c = e.target.closest('[data-g]'); if (!c) return;
            st.group = c.getAttribute('data-g') === st.group ? '' : c.getAttribute('data-g'); st.limit = 40;
            gEl.querySelectorAll('[data-g]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-g') === st.group ? 'true' : 'false'); });
            render();
        });
        host.addEventListener('click', function (e) {
            if (e.target.closest('[data-trl-close]')) { if (o.onClose) o.onClose(); return; }
            var add = e.target.closest('[data-trl-add]');
            if (add && !add.classList.contains('is-added')) { addItem(+add.getAttribute('data-trl-add'), add); return; }
            if (e.target.closest('[data-trl-more]')) { st.limit += 60; render(); return; }
            if (e.target.closest('[data-trl-create]')) { st.creating = true; render(); var n = host.querySelector('[data-c="name"]'); if (n) n.focus(); return; }
            if (e.target.closest('[data-trl-create-cancel]')) { st.creating = false; render(); return; }
            if (e.target.closest('[data-trl-create-save]')) createExercise(e.target.closest('[data-trl-create-save]'));
        });

        function find(eid) { return (st.data.items || []).filter(function (x) { return x.eid === eid; })[0]; }
        function addItem(eid, btn) {
            var it = find(eid); if (!it || !o.onAdd) return;
            btn.innerHTML = '<span class="jc-spinner" aria-hidden="true"></span>';
            Promise.resolve(o.onAdd(it)).then(function (ok) {
                if (ok === false) { btn.innerHTML = '<i class="fa-solid fa-plus" aria-hidden="true"></i>'; return; }
                btn.classList.add('is-added'); btn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>';
                btn.setAttribute('aria-label', it.name + ' added');
            }).catch(function (e) { btn.innerHTML = '<i class="fa-solid fa-plus" aria-hidden="true"></i>'; TR.toast(e.message, 'error'); });
        }
        function createExercise(btn) {
            var v = function (k) { var el = host.querySelector('[data-c="' + k + '"]'); return el ? el.value.trim() : ''; };
            if (!v('name')) { host.querySelector('[data-c="name"]').focus(); return; }
            window.jcBtnLoading && window.jcBtnLoading(btn, true);
            TR.post('training_api.php?action=add_exercise', { name: v('name'), category_id: v('cat'), equipment_id: v('equip'), difficulty: v('diff'), movement_type: v('move'), member_id: o.memberId || 0 })
                .then(function (d) {
                    if (!d.success) throw new Error(d.message || 'Could not save the exercise.');
                    st.data.items.unshift(d.item);
                    st.creating = false; st.q = d.item.name.toLowerCase(); qEl.value = d.item.name;
                    render();
                    TR.toast('Exercise "' + d.item.name + '" saved to the library.');
                    var b = host.querySelector('[data-trl-add="' + d.item.eid + '"]'); if (b) addItem(d.item.eid, b);
                })
                .catch(function (e) { window.jcBtnLoading && window.jcBtnLoading(btn, false); TR.toast(e.message, 'error'); });
        }

        function itemHtml(x) {
            var added = o.isAdded && o.isAdded(x.eid);
            var meta = [esc(x.group)];
            if (x.equip) meta.push(esc(x.equip));
            meta.push(esc(TR.MODE[x.mode] || x.mode));
            if (x.used) meta.push('<b>done ' + x.used + '×</b>');
            return '<div class="trl-item"><span class="trl-thumb" style="--g:' + esc(x.color || TR.groupColor(x.group)) + '">' +
                   (x.thumb ? '<img src="' + esc(x.thumb) + '" alt="" loading="lazy" onerror="this.remove()">' : '<i class="fa-solid fa-dumbbell" aria-hidden="true"></i>') + '</span>' +
                   '<div style="min-width:0"><div class="trl-name" title="' + esc(x.name) + '">' + esc(x.name) + '</div><div class="trl-meta">' + meta.join(' · ') + '</div></div>' +
                   '<button type="button" class="trl-add' + (added ? ' is-added' : '') + '" data-trl-add="' + x.eid + '" aria-label="' + (added ? esc(x.name) + ' added' : 'Add ' + esc(x.name)) + '">' +
                   '<i class="fa-solid ' + (added ? 'fa-check' : 'fa-plus') + '" aria-hidden="true"></i></button></div>';
        }
        function createHtml() {
            var d = st.data, opt = function (rows, first) { return '<option value="">' + first + '</option>' + rows.map(function (r) { return '<option value="' + r.id + '">' + esc(r.name) + '</option>'; }).join(''); };
            return '<div class="trl-create"><b style="font-size:13px">New exercise</b>' +
                   '<div class="trl-create-grid">' +
                     '<div class="full"><input class="jc-input" data-c="name" maxlength="100" placeholder="Exercise name *" value="' + esc(qEl.value) + '"></div>' +
                     '<div><select class="jc-select" data-c="cat" aria-label="Muscle group">' + opt(d.categories || [], 'Muscle group') + '</select></div>' +
                     '<div><select class="jc-select" data-c="equip" aria-label="Equipment">' + opt(d.equipment || [], 'Equipment') + '</select></div>' +
                     '<div><select class="jc-select" data-c="diff" aria-label="Level"><option value="beginner">Beginner</option><option value="intermediate">Intermediate</option><option value="advanced">Advanced</option></select></div>' +
                     '<div><select class="jc-select" data-c="move" aria-label="Type"><option value="compound">Compound</option><option value="isolation">Isolation</option><option value="cardio">Cardio</option><option value="stretch">Stretch / hold</option></select></div>' +
                   '</div>' +
                   '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px">' +
                     '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-trl-create-cancel>Cancel</button>' +
                     '<button type="button" class="jc-btn jc-btn--primary jc-btn--sm" data-trl-create-save><i class="fa-solid fa-check" aria-hidden="true"></i>Save &amp; add</button>' +
                   '</div></div>';
        }
        function render() {
            if (!st.data) return;
            if (st.creating) { body.innerHTML = createHtml(); return; }
            var items = st.data.items || [];
            var q = st.q, g = st.group, eq = st.equip;
            var list = items.filter(function (x) {
                if (g && x.group !== g) return false;
                if (eq && x.equip !== eq) return false;
                if (q) {
                    var hay = (x.name + ' ' + x.group + ' ' + x.equip).toLowerCase();
                    return q.split(/\s+/).every(function (w) { return hay.indexOf(w) > -1; });
                }
                return true;
            });
            if (q) list.sort(function (a, b) { return (b.name.toLowerCase().indexOf(q) === 0) - (a.name.toLowerCase().indexOf(q) === 0) || b.used - a.used; });
            var h = '';
            if (!q && !g && !eq) {
                var used = items.filter(function (x) { return x.used > 0; }).sort(function (a, b) { return b.used - a.used; }).slice(0, 8);
                if (used.length) h += '<div class="trl-group-label">Done before' + (o.memberFirst ? ' by ' + esc(o.memberFirst) : '') + '</div>' + used.map(itemHtml).join('') +
                                      '<div class="trl-group-label">All exercises</div>';
            }
            if (!list.length) {
                h += '<div class="trl-empty">No exercise matches' + (q ? ' “' + esc(qEl.value.trim()) + '”' : '') + '.<br>' +
                     '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-trl-create><i class="fa-solid fa-plus" aria-hidden="true"></i>Create ' + (q ? '“' + esc(qEl.value.trim()) + '”' : 'a new exercise') + '</button></div>';
            } else {
                h += list.slice(0, st.limit).map(itemHtml).join('');
                if (list.length > st.limit) h += '<div class="trl-more"><button type="button" class="jc-btn jc-btn--ghost jc-btn--sm" data-trl-more>Show more (' + (list.length - st.limit) + ')</button></div>';
                h += '<div class="trl-more"><button type="button" class="tr-link" data-trl-create>Can’t find it? Create a new exercise</button></div>';
            }
            body.innerHTML = h;
        }

        TR.loadLibrary(o.memberId).then(function (d) {
            st.data = d;
            var present = {};
            (d.items || []).forEach(function (x) { present[x.group] = (present[x.group] || 0) + 1; });
            gEl.innerHTML = GROUPS.filter(function (g) { return present[g]; }).map(function (g) {
                return '<button type="button" class="jc-chip" data-g="' + esc(g) + '" aria-pressed="false"><span class="tr-dot" style="background:' + TR.groupColor(g) + '"></span>' + esc(g) + '</button>';
            }).join('');
            var eqs = {};
            (d.items || []).forEach(function (x) { if (x.equip) eqs[x.equip] = 1; });
            eEl.innerHTML = '<option value="">Any equipment</option>' + Object.keys(eqs).sort().map(function (e) { return '<option value="' + esc(e) + '">' + esc(e) + '</option>'; }).join('');
            render();
        }).catch(function (e) { body.innerHTML = TR.errorHtml(e.message); });

        return {
            refresh: render,
            focus: function () { try { qEl.focus({ preventScroll: true }); } catch (e) {} },
            setGroup: function (g) { st.group = g || ''; render(); }
        };
    };

    /** The library in a sheet (logbook "+ Add exercise", the planner on phones). */
    TR.librarySheet = function (o) {
        var sh = TR.sheet({ noHead: true, flush: true, body: '<div data-trl-host style="height:100%"></div>', noFocus: true });
        sh.body.style.overflow = 'hidden';
        var lib = TR.library(sh.body.querySelector('[data-trl-host]'), Object.assign({}, o, { closable: true, onClose: function () { sh.close(); } }));
        setTimeout(function () { lib.focus(); }, 60);
        return { close: sh.close, lib: lib };
    };

    // ── Small form helpers ──────────────────────────────────────────────
    /** "8-12" → 8 · "30-45" → 30 · "" → 0 */
    TR.low = function (t) { var m = String(t || '').match(/\d+(\.\d+)?/); return m ? +m[0] : 0; };
    TR.fmtKg = function (w) { w = +w || 0; return (Math.round(w * 100) / 100).toString(); };
})();
