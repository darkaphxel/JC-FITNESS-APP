/* ════════════════════════════════════════════════════════════════════════
   JC address picker — Region → Province → City / municipality → Barangay,
   plus a "house no., street, subdivision" line, composed into ONE address field.
   Markup: jcAddressField() in includes/address_field.php (login.php writes the
   same parts by hand, in the sign-up's own style). Styles:
   assets/css/jc-address.css. Both are loaded by includes/ui_head.php.
   Data (PSGC, via psgc.gitlab.io):
     assets/data/ph_locations.json         regions + cities / municipalities — the
                                           list PM › Branches uses, so a member's city
                                           is named exactly like a branch city
     assets/data/barangays/<province>.json { "<City>": ["Barangay", …] } — one file per
                                           province ("Metro Manila" → metro-manila.json;
                                           Manila's are grouped by district:
                                           [["Binondo", […]], …]). Fetched as soon as a
                                           province is chosen, so a city's list is
                                           usually there by the time it's picked.

   [data-part="value"] (a hidden text input) is the only named field, and holds
   "<street>, <Barangay>, <City>, <Province>" — what members.address holds, so
   the contract PDF, BA / PM views and Data Import read it unchanged. It stays ''
   until every part is filled in. (A page without the barangay part composes
   "<street>, <City>, <Province>", as before.)
   An address already on file that the parts can't fully show (typed before the
   pickers, or without a listed barangay) is kept exactly as it is until the
   person changes something in the picker.
   Every change fires bubbling "input" + "change" events from the value field
   (sign-up draft, unsaved-changes bars). If the city list can't load, the street
   line becomes a plain full-address box; if a barangay list can't load, the
   barangay becomes a text box.

   API: jcAddress.mount(root)    wire every [data-jc-addr] under root (safe to repeat;
                                 SPA fragments call it after they're injected)
        jcAddress.refresh(root)  redraw from the value field (after setting it in code)
        jcAddress.problem(root)  → '' or what's still missing (first picker under root);
                                 marks that part .is-invalid
        jcAddress.v              2 = has the barangay step
   ════════════════════════════════════════════════════════════════════════ */
(function () {
    // Loaded twice (shell + fragment) — keep the first. An older copy (no barangay
    // step: a tab opened before it existed) is replaced by this one; address_field.php
    // loads it. Pickers the old copy already wired keep working until a reload.
    if (window.jcAddress && window.jcAddress.v >= 2) return;
    const SRC = document.currentScript && document.currentScript.src;
    const DATA_URL = SRC ? new URL('../data/ph_locations.json', SRC).href : 'assets/data/ph_locations.json';
    const BRGY_URL = SRC ? new URL('../data/barangays/', SRC).href : 'assets/data/barangays/';
    const FINE = !!(window.matchMedia && window.matchMedia('(pointer: fine)').matches);

    // Comparable text: lower case, no accents (Dasmariñas = dasmarinas), single spaces
    const key = s => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '')
        .toLowerCase().replace(/\s+/g, ' ').trim();
    // "City of San Fernando" / "Dasmariñas City" both match the listed name
    const cityKey = s => key(s).replace(/^city of /, '').replace(/ city$/, '');
    // "Brgy. San Isidro" / "Barangay 5" / "Adams (Pob.)" match the listed "San Isidro" / "Barangay 5" / "Adams"
    const brgyKey = s => key(s).replace(/^(?:barangay|brgy|bgy)\b\.?\s*/, '').replace(/\s*\(pob\.?\)$/, '');
    // A province's barangay file: "Metro Manila" → metro-manila (the builder's rule)
    const fileOf = p => key(p).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    const clean = s => String(s || '').trim().replace(/\s+/g, ' ');

    let dataP = null;
    function data() {
        if (!dataP) {
            dataP = fetch(DATA_URL, { credentials: 'same-origin' })
                .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(d => {
                    const places = d.places.map((x, i) => ({ i, n: x[0], p: x[1], r: x[2], c: x[3] === 1, nk: cityKey(x[0]), pk: key(x[1]) }));
                    const provs = {};   // region index → province names (a province can sit in two regions: Basilan)
                    places.forEach(pl => { (provs[pl.r] = provs[pl.r] || new Set()).add(pl.p); });
                    Object.keys(provs).forEach(r => { provs[r] = Array.from(provs[r]).sort((a, b) => key(a) < key(b) ? -1 : 1); });
                    return { regions: d.regions, places, provs };
                })
                .catch(e => { dataP = null; throw e; });   // a later page may try again
        }
        return dataP;
    }

    const brgyFiles = {};   // file name → promise of that province's { "<City>": list }
    function barangays(province) {
        const f = fileOf(province);
        if (!brgyFiles[f]) {
            brgyFiles[f] = fetch(BRGY_URL + f + '.json', { credentials: 'same-origin' })
                .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .catch(e => { delete brgyFiles[f]; throw e; });   // the next pick tries again
        }
        return brgyFiles[f];
    }
    // One city's entry → { groups: [{ label, items }], names } (null when it isn't there)
    function cityList(file, pl) {
        const raw = file && file[pl.n];
        if (!Array.isArray(raw) || !raw.length) return null;
        const groups = Array.isArray(raw[0]) ? raw.map(g => ({ label: g[0], items: g[1] })) : [{ label: '', items: raw }];
        return { groups, names: [].concat(...groups.map(g => g.items)) };
    }
    // "123 Rizal St., Brgy. Buenavista I" → { name: 'Buenavista I', street: '123 Rizal St.' }:
    // the longest ending that is a listed barangay (a few names have a comma in them —
    // "Bgy. No. 42, Apaya"). Exact names first, then the looser "Brgy. …" match.
    function splitBarangay(rest, names) {
        const parts = rest.split(',').map(s => s.trim()).filter(Boolean);
        for (const k of [key, brgyKey]) {
            const byKey = new Map();
            names.forEach(n => { const nk = k(n); if (!byKey.has(nk)) byKey.set(nk, n); });
            for (let j = 0; j < parts.length; j++) {
                const hit = byKey.get(k(parts.slice(j).join(', ')));
                if (hit) return { name: hit, street: parts.slice(0, j).join(', ') };
            }
        }
        return null;
    }

    function fill(sel, first, groups) {   // groups: [{ label, items: [{ v, t }] }] (label '' = no optgroup)
        sel.textContent = '';
        sel.add(new Option(first, ''));
        groups.forEach(g => {
            if (!g.items.length) return;
            const host = g.label ? document.createElement('optgroup') : sel;
            if (g.label) { host.label = g.label; sel.appendChild(host); }
            g.items.forEach(it => host.appendChild(new Option(it.t, it.v)));
        });
    }

    function wire(el) {
        if (el.jcAddr) return;
        const q = p => el.querySelector(`[data-part="${p}"]`);
        const val = q('value'), reg = q('region'), prov = q('province'), city = q('city'), brgy = q('barangay'),
              street = q('street'), hint = q('hint'), selects = q('selects');
        if (!val || !reg || !prov || !city || !street) return;
        let D = null, failed = false, viaPointer = false;
        let B = null;          // the chosen city's barangays: { groups, names } · 'loading' · 'typed' (no list) · null
        let typed = null;      // the barangay text box — made only when a list can't load
        let kept = '', keptSig = '';   // an address on file the parts can't fully show, and how it was drawn
        let gen = 0;           // bumped by every change: a late list must not undo a newer pick
        let cityTok = 0;       // which city's barangay list is wanted

        const place = () => (D && city.value !== '' ? D.places[+city.value] || null : null);
        const barangay = () => (!brgy ? '' : B === 'typed' ? clean(typed && typed.value) : brgy.value);
        const sig = () => [reg.value, prov.value, city.value, barangay(), clean(street.value)].join('\u0001');
        const asOnFile = () => kept !== '' && sig() === keptSig;   // drawn exactly as the address on file
        const changed = () => { gen++; };

        function setValue(v) {
            if (val.value === v) return;
            val.value = v;
            val.dispatchEvent(new Event('input', { bubbles: true }));
            val.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function compose() {
            const st = clean(street.value);
            const pl = place();
            let v = '';
            if (asOnFile()) v = kept;                                         // put back as it was: keep it
            else if (failed) v = st;
            else if (pl && !brgy) v = st ? `${st}, ${pl.n}, ${pl.p}` : '';     // a page without the barangay part
            else if (pl) { const bg = barangay(); v = st && bg ? `${st}, ${bg}, ${pl.n}, ${pl.p}` : ''; }
            setValue(v);
            showHint();
        }

        function showHint() {
            if (!hint) return;
            const v = val.value, same = asOnFile();
            hint.textContent = '';
            if (failed) { hint.textContent = 'The city list couldn’t load — type the full address (house no., street, barangay, city, province).'; return; }
            if (same && !place()) { hint.textContent = 'Choose the region, province and city to update this address.'; return; }
            if (same && brgy && B && B !== 'loading' && !barangay()) {
                hint.textContent = B === 'typed' ? 'Type your barangay to update this address.' : 'Choose your barangay to update this address.';
                return;
            }
            if (B === 'typed' && !barangay()) { hint.textContent = 'The barangay list couldn’t load — type your barangay.'; return; }
            if (v) { hint.append('Saved as: '); const b = document.createElement('b'); b.textContent = v; hint.append(b); }
        }

        function setRegion(r) {
            reg.value = r === '' ? '' : String(r);
            const list = r === '' ? [] : (D.provs[r] || []);
            fill(prov, 'Province', [{ label: '', items: list.map(p => ({ v: p, t: p })) }]);
            prov.disabled = r === '';
            if (list.length === 1) prov.value = list[0];   // NCR → Metro Manila: nothing to choose
            setProvince(prov.value);
        }

        function setProvince(p) {
            prov.value = p;
            const r = reg.value === '' ? -1 : +reg.value;
            const mine = p ? D.places.filter(pl => pl.r === r && pl.p === p) : [];
            const byName = (a, b) => (a.nk < b.nk ? -1 : 1);
            fill(city, 'City / municipality', [
                { label: 'Cities', items: mine.filter(pl => pl.c).sort(byName).map(pl => ({ v: String(pl.i), t: pl.n })) },
                { label: 'Municipalities', items: mine.filter(pl => !pl.c).sort(byName).map(pl => ({ v: String(pl.i), t: pl.n })) },
            ]);
            city.disabled = !p;
            if (p && brgy) barangays(p).catch(() => {});   // start on the barangays while a city is chosen
            setCity();
        }

        // The chosen city's barangays → the Barangay select (or the text box if the list
        // can't load). after() runs once they're in.
        function setCity(after) {
            if (!brgy) return;
            const pl = place(), tok = ++cityTok;
            B = null;
            showTyped(false);
            fill(brgy, 'Barangay', []);
            brgy.disabled = true;
            if (!pl) return;
            B = 'loading';
            brgy.options[0].textContent = 'Loading barangays…';
            barangays(pl.p).then(file => {
                const list = cityList(file, pl);
                if (!list) throw new Error('No barangays listed for ' + pl.n);
                return list;
            }).then(list => {
                if (tok !== cityTok) return;   // another city was picked meanwhile
                B = list;
                fill(brgy, 'Barangay', list.groups.map(g => ({ label: g.label, items: g.items.map(n => ({ v: n, t: n })) })));
                brgy.disabled = false;
                if (after) after();
                showHint();
            }, () => {
                if (tok !== cityTok) return;
                B = 'typed';
                showTyped(true);
                if (after) after();
                showHint();
            });
        }

        function showTyped(on) {
            if (on && !typed) {
                typed = document.createElement('input');
                typed.type = 'text';
                typed.className = brgy.className;
                typed.classList.remove('is-invalid');
                typed.maxLength = 100;
                typed.placeholder = 'Barangay';
                typed.autocomplete = 'address-level3';
                typed.setAttribute('aria-label', 'Barangay');
                typed.setAttribute('data-part', 'barangay-typed');
                if (brgy.id) typed.id = brgy.id + 'Typed';
                brgy.after(typed);
                typed.addEventListener('input', () => { changed(); compose(); });
                typed.addEventListener('change', () => { typed.value = clean(typed.value); compose(); });
            }
            if (typed) { typed.hidden = !on; if (!on) typed.value = ''; }
            brgy.hidden = !!on;
        }

        // Value field → the visible parts (first load, refresh, form reset)
        function fromText() {
            const text = String(val.value || '').trim(), g = ++gen;
            kept = ''; keptSig = '';
            if (failed) { street.value = text; showHint(); return; }
            if (!D) return;   // drawn once the list arrives
            setRegion('');
            const parts = text.split(',').map(s => s.trim()).filter(Boolean);
            const hit = parts.length >= 2
                && D.places.find(pl => pl.pk === key(parts[parts.length - 1]) && pl.nk === cityKey(parts[parts.length - 2]));
            const keep = () => { kept = text; keptSig = sig(); showHint(); };
            if (!hit) { street.value = text; keep(); return; }
            setRegion(hit.r);
            setProvince(hit.p);
            city.value = String(hit.i);
            const rest = parts.slice(0, -2).join(', ');
            street.value = rest;
            if (!brgy) { showHint(); return; }
            setCity(() => {
                if (g !== gen) return;   // the person changed something meanwhile
                const m = B && B.names ? splitBarangay(rest, B.names) : null;
                if (m) { brgy.value = m.name; street.value = m.street; }
                if (m && m.street) { kept = ''; showHint(); } else keep();   // every part found — or keep it as it is
            });
            keep();   // until the barangay on file is found
        }

        // After a pick made with the mouse / finger, the next part opens by itself.
        // Keyboard: no jumping (arrow keys on a closed select fire "change" on every press).
        function advance(next) {
            if (!viaPointer || !next || next.disabled) return;
            next.focus({ preventScroll: true });
            next.scrollIntoView({ block: 'nearest' });
            if (FINE && next.tagName === 'SELECT' && next.showPicker) { try { next.showPicker(); } catch (e) { /* needs a user gesture */ } }
        }
        [reg, prov, city, brgy].forEach(s => {
            if (!s) return;
            s.addEventListener('pointerdown', () => { viaPointer = true; });
            s.addEventListener('keydown', () => { viaPointer = false; });
        });

        reg.addEventListener('change', () => {
            changed();
            setRegion(reg.value === '' ? '' : +reg.value);   // an old address stays in the street line to edit; "Saved as" shows the result
            compose();
            advance(prov.value ? city : prov);
        });
        prov.addEventListener('change', () => { changed(); setProvince(prov.value); compose(); advance(city); });
        city.addEventListener('change', () => {
            changed();
            // the list may arrive a moment later: open it then, unless they've moved on
            setCity(() => { if (document.activeElement === city) advance(B === 'typed' ? typed : brgy); });
            compose();
            if (!brgy) advance(street);
        });
        if (brgy) brgy.addEventListener('change', () => { changed(); compose(); advance(street); });
        street.addEventListener('input', () => { changed(); compose(); });
        street.addEventListener('change', () => { street.value = clean(street.value); compose(); });
        // A part the person just filled in is no longer outlined as missing
        ['input', 'change'].forEach(t => el.addEventListener(t, e => { if (e.target !== val && e.target.classList) e.target.classList.remove('is-invalid'); }));

        // form.reset() restores the value field; redraw once it has
        el.closest('form')?.addEventListener('reset', () => setTimeout(fromText, 0));

        el.jcAddr = {
            refresh: fromText,
            problem() {
                [reg, prov, city, brgy, typed, street].forEach(c => c && c.classList.remove('is-invalid'));
                let msg = '', bad = null;
                if (asOnFile()) { /* the address on file, untouched: fine as it is */ }
                else if (failed) { if (!street.value.trim()) { msg = 'Enter the full address.'; bad = street; } }
                else if (!D) { if (!val.value) msg = 'The city list is still loading — try again in a moment.'; }
                else if (reg.value === '') { msg = 'Choose the region, province and city or municipality.'; bad = reg; }
                else if (!prov.value) { msg = 'Choose the province, then the city or municipality.'; bad = prov; }
                else if (!place()) { msg = 'Choose the city or municipality.'; bad = city; }
                else if (brgy && B === 'loading') { msg = 'The barangay list is still loading — try again in a moment.'; }
                else if (brgy && !barangay()) { msg = B === 'typed' ? 'Type the barangay.' : 'Choose the barangay.'; bad = B === 'typed' ? typed : brgy; }
                else if (!street.value.trim()) { msg = brgy ? 'Enter the house number and street.' : 'Enter the house number, street and barangay.'; bad = street; }
                if (bad) bad.classList.add('is-invalid');
                return msg;
            },
        };

        reg.disabled = prov.disabled = city.disabled = true;
        if (brgy) brgy.disabled = true;
        data().then(d => {
            D = d;
            fill(reg, 'Region', [{ label: '', items: D.regions.map((rg, i) => ({ v: String(i), t: rg.name.indexOf(rg.code) > -1 ? rg.name : `${rg.name} (${rg.code})` })) }]);
            reg.disabled = false;
            fromText();
        }, () => {
            failed = true;
            if (selects) selects.hidden = true;
            street.maxLength = 255;
            street.placeholder = 'Street, barangay, city, province';
            fromText();
        });
    }

    const within = root => {
        root = root || document;
        const list = Array.from(root.querySelectorAll('[data-jc-addr]'));
        if (root.matches && root.matches('[data-jc-addr]')) list.unshift(root);
        return list;
    };

    window.jcAddress = {
        v: 2,
        mount(root)   { within(root).forEach(wire); },
        refresh(root) { within(root).forEach(el => el.jcAddr && el.jcAddr.refresh()); },
        problem(root) { const el = within(root).find(x => x.jcAddr); return el ? el.jcAddr.problem() : ''; },
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => window.jcAddress.mount());
    else window.jcAddress.mount();
})();
