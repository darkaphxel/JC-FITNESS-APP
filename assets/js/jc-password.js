/* ════════════════════════════════════════════════════════════════════════
   JC password requirements — the live checklist under every "set a password"
   form. Markup + rules: jcPasswordRulesBox() in includes/password_rules_ui.php;
   the rules come from includes/password_policy.php, the same ones the server
   enforces. Styles: assets/css/jc-password.css. Loaded by includes/ui_head.php;
   login.php and reset_password.php load it themselves.

   A [data-jc-pwr] box names its password field (data-for) and, optionally, the
   confirmation field (data-confirm). Typing ticks each requirement off and
   moves the strength meter; "Both passwords match" follows the confirmation.

   API: jcPasswordRules.mount(root)   wire every box under root (safe to repeat;
                                      SPA fragments call it after they're injected)
        jcPasswordRules.check(root)   → '' or the first unmet requirement's message,
                                      and marks whatever is still missing in red
        jcPasswordRules.refresh(root) redraw after the fields were set/cleared in code
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    if (window.jcPasswordRules) return;   // loaded twice (shell + fragment) — keep the first
    const LEVELS = ['', 'Weak', 'Fair', 'Good', 'Strong'];

    function wire(box) {
        if (box.jcPwr) return;
        const pw = document.getElementById(box.dataset.for);
        if (!pw) return;
        const cf = box.dataset.confirm ? document.getElementById(box.dataset.confirm) : null;
        let policy = {};
        try { policy = JSON.parse(box.getAttribute('data-policy') || '{}'); } catch (e) { /* defaults below */ }
        const min = policy.min || 8;
        const rules = (policy.rules || []).map(r => ({
            key: r.key, message: r.message,
            test: r.re ? (s => new RegExp(r.re).test(s)) : (s => [...s].length >= min),
        }));
        const levelEl = box.querySelector('.jc-pwr-level');
        const item = key => box.querySelector(`[data-rule="${key}"]`);

        // [key, met?, message when not met] for every line in the box
        function state() {
            const v = pw.value;
            const rows = rules.map(r => [r.key, !!v && r.test(v), r.message]);
            if (cf) rows.push(['match', !!v && v === cf.value, 'The two passwords don’t match.']);
            return rows;
        }

        function paint(rows, markMissing) {
            rows.forEach(([key, ok]) => {
                const li = item(key);
                if (!li) return;
                li.classList.toggle('is-ok', ok);
                if (ok || markMissing === false) li.classList.remove('is-bad');
                if (markMissing && !ok) li.classList.add('is-bad');
                const sr = li.querySelector('.jc-pwr-sr');
                if (sr) sr.textContent = ok ? ' (done)' : '';
            });
            const v = pw.value, met = rows.filter(([key, ok]) => ok && key !== 'match').length;
            const level = !v ? 0 : met < rules.length ? (met >= 3 ? 2 : 1) : ([...v].length >= 12 ? 4 : 3);
            box.dataset.level = String(level);
            if (levelEl) levelEl.textContent = LEVELS[level];
        }

        const render = () => paint(state());
        function check() {
            const rows = state();
            paint(rows, true);
            if (!pw.value) return 'Please enter a password.';
            const miss = rows.find(([, ok]) => !ok);
            return miss ? miss[2] : '';
        }

        pw.addEventListener('input', render);
        if (cf) cf.addEventListener('input', render);
        // form.reset() empties the fields without input events — redraw (and clear the red) after it
        pw.closest('form')?.addEventListener('reset', () => setTimeout(() => paint(state(), false), 0));

        box.jcPwr = { render: () => paint(state(), false), check };
        render();
    }

    const within = root => {
        root = root || document;
        const list = Array.from(root.querySelectorAll('[data-jc-pwr]'));
        if (root.matches && root.matches('[data-jc-pwr]')) list.unshift(root);
        return list;
    };

    window.jcPasswordRules = {
        mount(root)   { within(root).forEach(wire); },
        refresh(root) { within(root).forEach(b => b.jcPwr && b.jcPwr.render()); },
        check(root)   { const b = within(root).find(x => x.jcPwr); return b ? b.jcPwr.check() : ''; },
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => window.jcPasswordRules.mount());
    else window.jcPasswordRules.mount();
})();
