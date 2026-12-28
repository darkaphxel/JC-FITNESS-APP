/* ════════════════════════════════════════════════════════════════════════
   TRAINER — Book / Move a session (one picker for both)
   Loaded once by trainer/dashboard.php, so any page can call:
     trBookOpen({ member_id?, date? })      book a new session
     trMoveOpen(session_id)                  move a booked one
   Steps: member → day (next 3 weeks: your hours, days off, time off) →
   length → a free time (busy and past times are crossed out; the member's
   preferred time is starred) → Book. The server checks the slot again
   (ajax_trainer_actions.php schedule / reschedule → includes/booking_rules.php).
   After a booking: "Plan workout for it".
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';
    var esc = function (s) { return window.TR ? TR.esc(s) : String(s == null ? '' : s); };
    function toMin(t) { var m = /^(\d{1,2}):(\d{2})/.exec(String(t || '')); return m ? (+m[1]) * 60 + (+m[2]) : null; }
    function hhmm(n) { return (n < 600 ? '0' : '') + Math.floor(n / 60) + ':' + (n % 60 < 10 ? '0' : '') + (n % 60); }
    function label(n) { var h = Math.floor(n / 60) % 24, m = n % 60; return ((h % 12) || 12) + ':' + (m < 10 ? '0' : '') + m + ' ' + (h < 12 ? 'AM' : 'PM'); }
    function prefWindow(lbl) {   // "Morning (6AM-9AM)" → [360, 540]
        var m = String(lbl || '').match(/\(\s*(\d{1,2})\s*(am|pm)\s*-\s*(\d{1,2})\s*(am|pm)\s*\)/i);
        if (!m) return null;
        var f = function (h, ap) { h = (+h) % 12; return (/pm/i.test(ap) ? h + 12 : h) * 60; };
        var a = f(m[1], m[2]), b = f(m[3], m[4]); if (b <= a) b += 1440;
        return [a, b];
    }
    function dayName(d) { return new Date(d + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }); }

    function open(o) {
        if (!window.TR) return;
        o = o || {};
        var moving = !!o.session_id;
        var st = { ctx: null, member: null, date: null, len: 60, slot: null, info: null, manual: false, note: '', busy: false, done: false };
        var m = TR.modal({
            title: moving ? 'Move session' : 'Book a session', size: 'md',
            body: TR.loadingHtml('Loading your calendar…'),
            foot: '<span class="tr-foot-note" data-bk-sum></span><button type="button" class="jc-btn jc-btn--secondary" data-tr-close>Cancel</button>' +
                  '<button type="button" class="jc-btn jc-btn--primary" data-bk-go disabled><i class="fa-solid fa-' + (moving ? 'calendar-day' : 'calendar-check') + '" aria-hidden="true"></i>' + (moving ? 'Move session' : 'Book session') + '</button>'
        });
        var body = m.body, goBtn = m.el.querySelector('[data-bk-go]'), sumEl = m.el.querySelector('[data-bk-sum]');

        TR.get('ajax_trainer_actions.php?action=book_context&csrf_token=' + encodeURIComponent(TR.csrf()) + (moving ? '&session_id=' + o.session_id : ''))
            .then(function (d) {
                if (!d.success) throw new Error(d.message || 'Could not load your calendar.');
                st.ctx = d;
                if (moving) {
                    st.member = { id: d.move.member_id, name: d.move.name, first: d.move.first, code: d.move.code, initials: d.move.initials, photo: d.move.photo, pref: d.move.pref };
                    st.len = d.move.length;
                    var still = d.days.filter(function (x) { return x.date === d.move.date && x.start; })[0];
                    st.date = still ? d.move.date : firstWorkingDay();
                } else {
                    if (o.member_id) st.member = d.members.filter(function (x) { return x.id === +o.member_id; })[0] || null;
                    st.date = o.date && d.days.some(function (x) { return x.date === o.date; }) ? o.date : firstWorkingDay();
                }
                render();
                loadDay();
            })
            .catch(function (e) { body.innerHTML = TR.errorHtml(e.message); });

        function firstWorkingDay() {
            var days = st.ctx.days, now = st.ctx.now;
            for (var i = 0; i < days.length; i++) {
                var x = days[i];
                if (!x.start) continue;
                if (i === 0 && toMin(x.end) - 30 <= now) continue;   // today is over
                return x.date;
            }
            return days[0].date;
        }
        function dayOf(date) { return st.ctx.days.filter(function (x) { return x.date === date; })[0]; }

        function memberStep() {
            if (st.member) {
                return '<div class="tb-step"><span class="tr-label">Member</span><div class="tb-picked">' + TR.avatar(st.member, 36) +
                       '<div class="tb-member-name">' + esc(st.member.name) + '<div class="tb-member-sub">' + esc(st.member.code) + (st.member.next && !moving ? ' · next ' + esc(st.member.next) : '') + '</div></div>' +
                       (moving ? '<span class="jc-badge jc-badge--neutral jc-badge--nodot">Was ' + esc(st.ctx.move.when) + '</span>' : '<button type="button" class="tr-link" data-bk-change>Change</button>') + '</div></div>';
            }
            var list = st.ctx.members;
            return '<div class="tb-step"><label class="tr-label" for="bkFind">Member</label>' +
                   '<label class="jc-search" style="width:100%"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" id="bkFind" placeholder="Search your members…" autocomplete="off" data-bk-find></label>' +
                   '<div class="tb-members" data-bk-members>' + membersHtml(list) + '</div></div>';
        }
        function membersHtml(list) {
            if (!list.length) return '<div class="trl-empty">No member matches.</div>';
            return list.map(function (x) {
                return '<button type="button" class="tb-member" data-bk-member="' + x.id + '">' + TR.avatar(x, 32) +
                       '<span style="min-width:0"><span class="tb-member-name">' + esc(x.name) + '</span><br><span class="tb-member-sub">' + esc(x.code) + ' · ' + (x.next ? 'next ' + esc(x.next) : 'nothing booked yet') + '</span></span></button>';
            }).join('');
        }
        function daysHtml() {
            return st.ctx.days.map(function (x) {
                var away = x.state === 'timeoff' || x.state === 'blocked';
                var tag = away ? (x.state === 'timeoff' ? 'Time off' : 'Unavail.') : (x.start ? x.hours : 'Day off');
                var cls = 'tb-day' + (st.date === x.date ? ' is-picked' : '') + (away ? ' is-away' : (!x.start ? ' is-off' : ''));
                return '<button type="button" class="' + cls + '" data-bk-day="' + x.date + '"' + (away ? ' disabled' : '') + ' aria-pressed="' + (st.date === x.date ? 'true' : 'false') + '"' +
                       ' title="' + esc(dayName(x.date) + ' · ' + (away ? (x.reason || tag) : (x.start ? 'Your hours ' + x.hours : 'Day off')) + (x.booked ? ' · ' + x.booked + ' booked' : '')) + '">' +
                       '<small>' + esc(x.dow) + '</small><b>' + x.day + '</b><i>' + esc(tag) + '</i>' +
                       (x.booked ? '<small style="color:var(--jc-brand-text);font-weight:600">' + x.booked + ' booked</small>' : '<small>&nbsp;</small>') + '</button>';
            }).join('');
        }
        function slotsHtml() {
            var x = dayOf(st.date), info = st.info;
            if (!info) return TR.loadingHtml('Checking ' + dayName(st.date) + '…');
            var h = '<p class="tb-hours">' + (x.start ? 'Your hours on ' + esc(dayName(st.date)) + ': <b>' + esc(x.hours) + '</b>' + (x.state === 'custom' ? ' (changed by the branch)' : '') : esc(dayName(st.date)) + ' is your day off') +
                    (info.busy.length ? ' · ' + info.busy.length + ' already booked' : '') + '</p>';
            var max = st.ctx.max_per_day;
            if (max && info.own_booked >= max) h += '<div class="tb-note tb-note--bad"><i class="fa-solid fa-ban" aria-hidden="true"></i>You already have ' + info.own_booked + ' sessions this day — your most in a day. Pick another day.</div>';
            if (x.start && !st.manual) {
                var s = toMin(x.start), e = toMin(x.end), pref = st.member ? prefWindow(st.member.pref) : null, any = false, today = st.date === st.ctx.today;
                var cells = [];
                for (var t = s; t + st.len <= e; t += 30) {
                    var clash = info.busy.filter(function (b) { return toMin(b.start) < t + st.len && toMin(b.end) > t; })[0];
                    var past = today && t <= st.ctx.now;
                    var isPref = pref && t >= pref[0] && t < pref[1];
                    if (!clash && !past) any = true;
                    cells.push('<button type="button" class="tb-slot' + (st.slot === t ? ' is-picked' : '') + (isPref && !clash && !past ? ' is-pref' : '') + '" data-bk-slot="' + t + '"' +
                               (clash || past ? ' disabled title="' + esc(past ? 'Already passed' : 'Booked: ' + clash.label + ' (' + clash.who + ')') + '"' : (isPref ? ' title="' + esc(st.member.first + '’s preferred time') + '"' : '')) + '>' +
                               (isPref && !clash && !past ? '★ ' : '') + label(t) + '</button>');
                }
                h += cells.length ? '<div class="tb-slots" role="group" aria-label="Start time">' + cells.join('') + '</div>' : '';
                if (!any) h += '<div class="tb-note"><i class="fa-solid fa-calendar-xmark" aria-hidden="true"></i>No free ' + st.len + '-minute time left on this day. Pick another day' + (moving ? '' : ' or a shorter session') + '.</div>';
                if (pref && any) h += '<p class="tr-help">★ ' + esc(st.member.first) + ' prefers ' + esc(st.member.pref) + '.</p>';
            }
            h += '<div class="tb-other">' + (st.manual || !x.start
                ? '<div class="tb-other-row"><label class="tr-label" for="bkManual" style="margin:0">Start time</label><input type="time" id="bkManual" class="jc-input" style="width:140px" step="900" value="' + (st.slot !== null ? hhmm(st.slot) : '') + '" data-bk-manual>' +
                  (x.start ? '<button type="button" class="tr-link" data-bk-manual-off>Back to free times</button>' : '') + '</div>' +
                  '<div class="tb-note"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>' + (x.start ? 'Outside your hours is allowed, but it shows up as a warning.' : 'This is your day off — you can still book, with a warning.') + '</div>'
                : '<button type="button" class="tr-link" data-bk-manual-on>Another time (outside your hours)…</button>') + '</div>';
            return h;
        }
        function render() {
            if (st.done) return;
            var lens = [30, 45, 60, 90, 120];
            if (lens.indexOf(st.len) < 0) lens.push(st.len), lens.sort(function (a, b) { return a - b; });
            body.innerHTML = memberStep() +
                (st.member ? '<div class="tb-step"><span class="tr-label">Day</span><div class="tb-days" role="group" aria-label="Day">' + daysHtml() + '</div></div>' +
                '<div class="tb-step"><span class="tr-label">Length</span><div class="tb-dur jc-pills" role="group" aria-label="Length">' + lens.map(function (n) {
                    return '<button type="button" class="jc-pill" data-bk-len="' + n + '" aria-pressed="' + (st.len === n ? 'true' : 'false') + '">' + (n < 60 ? n + ' min' : (n % 60 ? (n / 60).toFixed(1) + ' h' : n / 60 + ' h')) + '</button>';
                }).join('') + '</div></div>' +
                '<div class="tb-step"><span class="tr-label">Start time</span><div data-bk-slots>' + slotsHtml() + '</div></div>' +
                (moving ? '' : '<div class="tb-step"><label class="tr-label" for="bkNote">Note <span class="tr-muted" style="font-weight:400">(optional)</span></label><input id="bkNote" class="jc-input" maxlength="200" placeholder="e.g. Bring running shoes" value="' + esc(st.note) + '" data-bk-note></div>')
                : '');
            var pk = body.querySelector('.tb-day.is-picked'); if (pk && pk.scrollIntoView) pk.scrollIntoView({ block: 'nearest', inline: 'center' });
            summary();
        }
        function renderSlots() { var el = body.querySelector('[data-bk-slots]'); if (el) el.innerHTML = slotsHtml(); summary(); }
        function summary() {
            var ok = st.member && st.date && st.slot !== null && !st.busy;
            goBtn.disabled = !ok;
            sumEl.textContent = ok ? dayName(st.date) + ' · ' + label(st.slot) + '–' + label(st.slot + st.len) : '';
        }
        function loadDay() {
            if (!st.member) return;
            st.info = null; st.slot = null; renderSlots();
            var want = st.date + ':' + st.member.id;
            TR.get('ajax_trainer_actions.php?action=day_slots&csrf_token=' + encodeURIComponent(TR.csrf()) + '&date=' + st.date + '&member_id=' + st.member.id + (moving ? '&exclude=' + o.session_id : ''))
                .then(function (d) {
                    if (want !== st.date + ':' + st.member.id) return;
                    if (!d.success) throw new Error(d.message || 'Could not check that day.');
                    st.info = d;
                    renderSlots();
                })
                .catch(function (e) { var el = body.querySelector('[data-bk-slots]'); if (el) el.innerHTML = TR.errorHtml(e.message); });
        }

        m.el.addEventListener('click', function (e) {
            var b;
            if ((b = e.target.closest('[data-bk-member]'))) {
                st.member = st.ctx.members.filter(function (x) { return x.id === +b.getAttribute('data-bk-member'); })[0];
                render(); loadDay(); return;
            }
            if (e.target.closest('[data-bk-change]')) { st.member = null; st.info = null; st.slot = null; render(); var f = body.querySelector('[data-bk-find]'); if (f) f.focus(); return; }
            if ((b = e.target.closest('[data-bk-day]')) && !b.disabled) {
                st.date = b.getAttribute('data-bk-day'); st.manual = false;
                body.querySelectorAll('[data-bk-day]').forEach(function (x) { var on = x === b; x.classList.toggle('is-picked', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); });
                loadDay(); return;
            }
            if ((b = e.target.closest('[data-bk-len]'))) {
                st.len = +b.getAttribute('data-bk-len'); st.slot = null;
                body.querySelectorAll('[data-bk-len]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
                renderSlots(); return;
            }
            if ((b = e.target.closest('[data-bk-slot]')) && !b.disabled) {
                st.slot = +b.getAttribute('data-bk-slot');
                body.querySelectorAll('[data-bk-slot]').forEach(function (x) { x.classList.toggle('is-picked', x === b); });
                summary(); return;
            }
            if (e.target.closest('[data-bk-manual-on]')) { st.manual = true; st.slot = null; renderSlots(); var mi = body.querySelector('[data-bk-manual]'); if (mi) mi.focus(); return; }
            if (e.target.closest('[data-bk-manual-off]')) { st.manual = false; st.slot = null; renderSlots(); return; }
            if (e.target.closest('[data-bk-go]')) { submit(); return; }
            if ((b = e.target.closest('[data-bk-plan]'))) { m.close(); TR.go('create_routine.php?session_id=' + b.getAttribute('data-bk-plan'), 'Workout Planner'); return; }
            if (e.target.closest('[data-bk-again]')) { m.close(); open({ member_id: st.member.id }); }
        });
        m.el.addEventListener('input', function (e) {
            var t = e.target;
            if (t.matches('[data-bk-find]')) {
                var q = t.value.trim().toLowerCase();
                var list = st.ctx.members.filter(function (x) { return !q || (x.name + ' ' + x.code).toLowerCase().indexOf(q) > -1; });
                body.querySelector('[data-bk-members]').innerHTML = membersHtml(list);
            } else if (t.matches('[data-bk-note]')) st.note = t.value;
            else if (t.matches('[data-bk-manual]')) { var v = toMin(t.value); st.slot = v; summary(); }
        });

        function submit() {
            if (st.slot === null || !st.member) return;
            st.busy = true; summary();
            if (window.jcBtnLoading) window.jcBtnLoading(goBtn, true);
            var data = { session_date: st.date, start_time: hhmm(st.slot), end_time: hhmm(Math.min(st.slot + st.len, 1440)) };
            if (moving) { data.action = 'reschedule'; data.session_id = o.session_id; }
            else { data.action = 'schedule'; data.member_id = st.member.id; data.notes = st.note; }
            TR.post('ajax_trainer_actions.php', data).then(function (d) {
                if (!d.success) throw new Error(d.message || 'That time could not be booked.');
                if (moving) {
                    m.close();
                    TR.toast(d.message || 'Session moved. The member was told.');
                    TR.changed('move', o.session_id);
                    return;
                }
                st.done = true;
                var when = dayName(st.date) + ' · ' + label(st.slot) + '–' + label(st.slot + st.len);
                body.innerHTML = '<div class="tb-done"><div class="tb-done-icon"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i></div>' +
                    '<h4>Booked with ' + esc(st.member.first) + '</h4><p>' + esc(when) + ' · ' + esc(st.member.first) + ' gets a notification.</p>' +
                    ((d.warnings || []).length ? '<ul>' + d.warnings.map(function (w) { return '<li class="tb-note"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>' + esc(w) + '</li>'; }).join('') + '</ul>' : '') + '</div>';
                var foot = m.el.querySelector('.tr-dialog-foot');
                foot.innerHTML = '<button type="button" class="jc-btn jc-btn--ghost" data-bk-again><i class="fa-solid fa-plus" aria-hidden="true"></i>Book another</button>' +
                                 '<button type="button" class="jc-btn jc-btn--secondary" data-tr-close>Done</button>' +
                                 (d.session_id ? '<button type="button" class="jc-btn jc-btn--primary" data-bk-plan="' + d.session_id + '"><i class="fa-solid fa-dumbbell" aria-hidden="true"></i>Plan workout for it</button>' : '');
                TR.changed('book', d.session_id || 0);
            }).catch(function (e) {
                st.busy = false;
                if (window.jcBtnLoading) window.jcBtnLoading(goBtn, false);
                summary();
                TR.toast(e.message, 'error');
            });
        }
        return m;
    }

    window.trBookOpen = function (o) { return open(o || {}); };
    window.trMoveOpen = function (sid) { return open({ session_id: +sid }); };
})();
