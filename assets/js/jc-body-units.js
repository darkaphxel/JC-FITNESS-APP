/* ════════════════════════════════════════════════════════════════════════
   JC body units — height (ft·in ⇄ cm) and weight (kg ⇄ lb) fields.
   Markup: jcBodyUnitField() in includes/body_units.php. Styles:
   assets/css/jc-body-units.css. Both are loaded by includes/ui_head.php.

   The hidden text input [data-part="value"] is the only named field and
   always holds cm / kg. It changes only when the person edits a value —
   switching units just re-displays it, so nothing drifts from rounding.
   Every change fires a bubbling "input" event from it, so form listeners
   (unsaved-changes bars, live BMI) see the new value.
   The unit choice is remembered per viewer (localStorage "jcf-body-units").

   API: jcBodyUnits.mount(root)   wire every [data-jc-bu] under root (safe to repeat;
                                  SPA fragments call it after they're injected)
        jcBodyUnits.refresh(root) redraw from the stored values (after setting them in code)
        jcBodyUnits.errors(root)  → out-of-range messages, also shown under the fields
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    const CM_PER_IN = 2.54, LB_PER_KG = 2.20462;
    const LIMITS = { height: [50, 250], weight: [20, 300] };   // = includes/registration_rules.php
    const KEY = 'jcf-body-units';

    function prefs() {
        try { return JSON.parse(localStorage.getItem(KEY)) || {}; } catch (e) { return {}; }
    }
    function savePref(kind, unit) {
        try { const p = prefs(); p[kind] = unit; localStorage.setItem(KEY, JSON.stringify(p)); } catch (e) { /* private mode */ }
    }
    const fmt = (n, dp) => String(Number(n.toFixed(dp)));
    const num = v => { v = String(v == null ? '' : v).trim(); return v !== '' && isFinite(v) ? parseFloat(v) : null; };
    const clean = s => s.replace(',', '.').replace(/[^\d.]/g, '').replace(/(\..*)\./g, '$1');
    const ftIn = cm => { const t = Math.round(cm / CM_PER_IN); return { ft: Math.floor(t / 12), inch: t % 12 }; };

    function rangeError(kind, v, unit) {
        const [lo, hi] = LIMITS[kind];
        if (v === null || (v >= lo && v <= hi)) return '';
        if (kind === 'height') return `Height must be between ${lo} and ${hi} cm.`;
        return unit === 'lb'
            ? `Weight must be between ${Math.ceil(lo * LB_PER_KG)} and ${Math.floor(hi * LB_PER_KG)} lb.`
            : `Weight must be between ${lo} and ${hi} kg.`;
    }

    function wire(el) {
        if (el.jcBu) return;
        const kind = el.dataset.jcBu;
        const q = p => el.querySelector(`[data-part="${p}"]`);
        const stored = q('value'), hint = q('hint');
        const seg = Array.from(el.querySelectorAll('.jc-bu-seg [data-unit]'));
        let unit = prefs()[kind];
        if (!seg.some(b => b.dataset.unit === unit)) unit = seg[0].dataset.unit;
        let err = '';

        const value = () => num(stored.value);

        function setValue(v) {
            stored.value = (v === null || !isFinite(v)) ? '' : fmt(v, 2);
            err = '';
            stored.dispatchEvent(new Event('input', { bubbles: true }));
            renderHint();
        }

        function renderHint() {
            const v = value();
            let text;
            if (err) text = err;
            else if (kind === 'height') {
                if (v === null)          text = unit === 'ftin' ? "Don't know it in cm? Just pick feet and inches." : 'Know it in feet? Switch to ft · in.';
                else if (unit === 'ftin') text = `That's ${fmt(v, 1)} cm`;
                else { const f = ftIn(v); text = `That's about ${f.ft}′ ${f.inch}″`; }
            } else {
                if (v === null)         text = unit === 'kg' ? 'Know it in pounds? Switch to lb.' : 'Know it in kg? Switch to kg.';
                else if (unit === 'kg') text = `That's about ${Math.round(v * LB_PER_KG)} lb`;
                else                    text = `That's about ${fmt(v, 1)} kg`;
            }
            hint.classList.toggle('is-error', !!err);
            hint.classList.toggle('has-val', !err && v !== null);
            hint.querySelector('span').textContent = text;
            el.querySelectorAll('select, input:not([data-part="value"])')
              .forEach(c => c.classList.toggle('is-invalid', !!err && !c.closest('[hidden]')));
        }

        // Stored value → visible controls
        function render() {
            const v = value();
            if (kind === 'height' && unit === 'ftin' && v !== null) {
                const f = ftIn(v);
                if (f.ft < 3 || f.ft > 7) unit = 'cm';   // not in the feet list — show it in cm
            }
            seg.forEach(b => b.setAttribute('aria-pressed', String(b.dataset.unit === unit)));
            if (kind === 'height') {
                const ftin = unit === 'ftin', f = v === null ? null : ftIn(v);
                el.querySelector('[data-pane="ftin"]').hidden = !ftin;
                el.querySelector('[data-pane="cm"]').hidden = ftin;
                el.querySelector('.jc-bu-head label').htmlFor = (ftin ? q('ft') : q('cm')).id;
                q('ft').value = f ? String(f.ft) : '';
                q('in').value = f ? String(f.inch) : '';
                q('cm').value = v === null ? '' : fmt(v, 1);
            } else {
                const lb = unit === 'lb';
                q('num').value = v === null ? '' : fmt(lb ? v * LB_PER_KG : v, 1);
                q('num').placeholder = lb ? 'e.g. 145' : 'e.g. 65';
                q('tag').textContent = lb ? 'lb' : 'kg';
            }
            err = '';
            renderHint();
        }

        function check() {
            err = (kind === 'height' && unit === 'ftin' && q('ft').value === '' && q('in').value !== '')
                ? 'Please pick feet as well.'
                : rangeError(kind, value(), unit);
            renderHint();
            return err;
        }

        seg.forEach(b => b.addEventListener('click', () => {
            if (b.dataset.unit === unit) return;
            unit = b.dataset.unit;
            savePref(kind, unit);
            render();
        }));

        // Visible controls → stored value (range errors show on leaving the box, not mid-typing)
        if (kind === 'height') {
            const fromFtIn = () => {
                if (q('ft').value === '') { setValue(null); return; }
                if (q('in').value === '') q('in').value = '0';
                setValue((parseInt(q('ft').value, 10) * 12 + parseInt(q('in').value, 10)) * CM_PER_IN);
            };
            q('ft').addEventListener('change', fromFtIn);
            q('in').addEventListener('change', fromFtIn);
            q('cm').addEventListener('input', function () { this.value = clean(this.value); setValue(num(this.value)); });
            q('cm').addEventListener('change', check);
        } else {
            q('num').addEventListener('input', function () {
                this.value = clean(this.value);
                const v = num(this.value);
                setValue(v === null ? null : (unit === 'lb' ? v / LB_PER_KG : v));
            });
            q('num').addEventListener('change', check);
        }

        // form.reset() restores the stored field; redraw once it has
        el.closest('form')?.addEventListener('reset', () => setTimeout(render, 0));

        el.jcBu = { render, check };
        render();
    }

    const within = root => {
        root = root || document;
        const list = Array.from(root.querySelectorAll('[data-jc-bu]'));
        if (root.matches && root.matches('[data-jc-bu]')) list.unshift(root);
        return list;
    };

    window.jcBodyUnits = {
        mount(root)   { within(root).forEach(wire); },
        refresh(root) { within(root).forEach(el => el.jcBu && el.jcBu.render()); },
        errors(root)  { return within(root).map(el => el.jcBu ? el.jcBu.check() : '').filter(Boolean); },
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => window.jcBodyUnits.mount());
    else window.jcBodyUnits.mount();
})();
