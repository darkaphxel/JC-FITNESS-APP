<?php
// ============================================================================
// "Discount or extra charge" — the one control every staff payment dialog
// uses (BA › Payments verify, PM verify + Process payment, BA PT package sale,
// BA Add Member / Reactivate). Staff pick None / Discount / Extra charge:
//   Discount      a dropdown of the PM's discounts ("Senior citizen — 20% off",
//                 Settings › Payment plans › Discounts) that is also the reason —
//                 the % and the ₱ it takes off show at once — or "Other discount"
//                 (a % or ₱ amount + a typed reason; a Brand Ambassador can give up
//                 to the PM's limit, max_ba_discount_pct, of the price)
//   Extra charge  a ₱ amount + the reason (late renewal…)
// A % comes off the plan / package price only — never the one-time fees (lines
// with fee: true). A receipt-style breakdown underneath updates as staff choose:
//     Plan or package price … One-time fees … Discount (name, %) … Total due
//   + Amount paid and whether it matches — with a one-click fix when the gap is a
//     listed discount, a discount, or a late charge.
// The form posts discount_id (a listed discount), discount_percent (an "Other"
// discount in %), adjustment_amount (signed: discount < 0) and adjustment_reason;
// the server works the amount out again (includes/payment_proofs.php jcReadAdjustment()).
//
//   PHP  echo jcAdjustAssets();                          once per page (style + script)
//        echo jcAdjustFields('vmAdj', $label, 'pt');     the control (ids prefixed vmAdj…);
//                                                        'membership' | 'pt' | null = which
//                                                        listed discounts it offers (null = all,
//                                                        the dialog narrows it with opts.for)
//   JS   var adj = jcAdjust.bind(el, {
//            lines:  [{label, sub?, amount|null, fee?}],   what the price is made of
//            paid:   number|null,                        what was paid (null = the total is what gets charged)
//            capPct: number|null,                        a Brand Ambassador's largest own discount, in %
//            for:    'membership'|'pt'|null,             which listed discounts apply
//            value: signed ₱, reason: '…', discountId,   on file already
//            onChange: function (state) {}               {adj, reason, base, dBase, expected, paid, matches, error, needsReason, discountId, percent, label}
//        });
//        adj.get() · adj.set({lines, paid, …}) · adj.reset() · adj.fields() · adj.append(formData) · adj.focus()
// ============================================================================

require_once __DIR__ . '/discounts.php';

function jcAdjustFields(string $id, string $label = 'Discount or extra charge', ?string $for = null): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $list = array_map(fn($d) => ['id' => $d['id'], 'name' => $d['name'], 'pct' => $d['percent'], 'for' => $d['for']], jcDiscountList($for));
    return '<div class="jc-adj" id="' . $e($id) . '" data-jc-adjust data-adj-for="' . $e($for ?? '') . '" data-adj-list="' . $e(json_encode($list)) . '">'
        . '<div class="jc-adj-head"><span class="jc-label" id="' . $e($id) . 'Lbl">' . $e($label) . '</span>'
        . '<div class="jc-pills jc-adj-kinds" role="group" aria-labelledby="' . $e($id) . 'Lbl">'
        .   '<button type="button" class="jc-pill" data-adj-kind="none" aria-pressed="true">None</button>'
        .   '<button type="button" class="jc-pill" data-adj-kind="discount" aria-pressed="false"><i class="fa-solid fa-tag" aria-hidden="true"></i>Discount</button>'
        .   '<button type="button" class="jc-pill" data-adj-kind="extra" aria-pressed="false"><i class="fa-solid fa-circle-plus" aria-hidden="true"></i>Extra charge</button>'
        . '</div></div>'
        // Discount: the list (also the reason) + what it takes off
        . '<div class="jc-adj-disc" data-adj-disc hidden>'
        .   '<label class="jc-label" for="' . $e($id) . 'Pick">Which discount? <span class="jc-required">*</span></label>'
        .   '<select class="jc-input" id="' . $e($id) . 'Pick" data-adj-pick></select>'
        .   '<p class="jc-adj-calc" data-adj-calc aria-live="polite"></p>'
        . '</div>'
        // "Other discount" (% or ₱) and the extra charge: amount + reason
        . '<div class="jc-form-grid jc-adj-fields" data-adj-fields hidden>'
        .   '<div class="jc-form-group"><label class="jc-label" for="' . $e($id) . 'Amt"><span data-adj-amt-label>Discount</span> <span class="jc-required">*</span></label>'
        .     '<div class="jc-adj-amtrow">'
        .       '<div class="jc-pills jc-adj-unit" role="group" aria-label="Discount in" data-adj-unit-box>'
        .         '<button type="button" class="jc-pill" data-adj-unit="pct" aria-pressed="true">%</button>'
        .         '<button type="button" class="jc-pill" data-adj-unit="peso" aria-pressed="false">₱</button>'
        .       '</div>'
        .       '<input type="number" class="jc-input" id="' . $e($id) . 'Amt" data-adj-amt min="0" step="0.01" inputmode="decimal" placeholder="0">'
        .     '</div>'
        .     '<p class="jc-help" data-adj-hint></p></div>'
        .   '<div class="jc-form-group"><label class="jc-label" for="' . $e($id) . 'Why">Reason <span class="jc-required">*</span></label>'
        .     '<input type="text" class="jc-input" id="' . $e($id) . 'Why" data-adj-why maxlength="200" autocomplete="off" placeholder="e.g. Voucher JC200">'
        .     '<p class="jc-help">Saved with the payment and shown in the Audit trail.</p></div>'
        . '</div>'
        . '<div class="jc-adj-bill" data-adj-bill aria-live="polite"></div>'
        . '<input type="hidden" name="adjustment_amount" data-adj-value><input type="hidden" name="adjustment_reason" data-adj-reason>'
        . '<input type="hidden" name="discount_id" data-adj-did><input type="hidden" name="discount_percent" data-adj-dpct>'
        . '</div>';
}

function jcAdjustAssets(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return <<<'HTML'
<style>
.jc-adj { display: flex; flex-direction: column; gap: var(--jc-space-3); }
.jc-adj-head { display: flex; align-items: center; justify-content: space-between; gap: var(--jc-space-3); flex-wrap: wrap; }
.jc-adj-head .jc-label { margin: 0; }
.jc-adj-kinds .jc-pill { gap: 6px; }
.jc-adj-kinds .jc-pill i { font-size: 11px; }
.jc-adj-disc { display: flex; flex-direction: column; gap: 6px; }
.jc-adj-disc .jc-label { margin: 0; }
.jc-adj-calc { margin: 0; display: flex; align-items: center; flex-wrap: wrap; gap: 6px 10px; font-size: var(--jc-fs-sm); color: var(--jc-muted); font-variant-numeric: tabular-nums; }
.jc-adj-calc:empty { display: none; }
.jc-adj-calc b { color: var(--jc-text); }
.jc-adj-calc .jc-adj-off { display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px; border-radius: var(--jc-radius-pill);
                           background: var(--jc-success-tint); color: var(--jc-success-text); font-weight: 700; }
.jc-adj-calc.is-bad { color: var(--jc-brand-text); }
.jc-adj-fields { grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr); }
@media (max-width: 575.98px) { .jc-adj-fields { grid-template-columns: 1fr; } }
.jc-adj-amtrow { display: flex; align-items: stretch; gap: 8px; }
.jc-adj-amtrow .jc-input { flex: 1; min-width: 0; }
.jc-adj-unit { flex: none; }
.jc-adj-unit .jc-pill { min-width: 38px; justify-content: center; font-weight: 700; }
.jc-adj-bill { border: 1px solid var(--jc-border); border-radius: var(--jc-radius-sm); overflow: hidden; }
.jc-adj-table { width: 100%; border-collapse: collapse; font-size: var(--jc-fs-sm); font-variant-numeric: tabular-nums; }
.jc-adj-table td { padding: 8px 12px; vertical-align: top; }
.jc-adj-table td:last-child { text-align: right; white-space: nowrap; font-weight: 600; }
.jc-adj-table small { display: block; color: var(--jc-muted); font-size: var(--jc-fs-xs); font-weight: 400; margin-top: 1px; }
.jc-adj-table tr.is-minus td:last-child { color: var(--jc-success-text); }
.jc-adj-table tr.is-plus td:last-child { color: var(--jc-warning-text); }
.jc-adj-table tr.is-total td { border-top: 1px dashed var(--jc-border); font-weight: 700; font-size: var(--jc-fs-body); }
.jc-adj-table tr.is-paid td { background: var(--jc-surface-2); }
.jc-adj-status { display: flex; align-items: flex-start; gap: 10px; padding: 10px 12px; font-size: var(--jc-fs-sm); border-top: 1px solid var(--jc-border); }
.jc-adj-status > i { margin-top: 2px; }
.jc-adj-status.is-ok { background: var(--jc-success-tint); color: var(--jc-success-text); }
.jc-adj-status.is-bad { background: var(--jc-brand-tint); color: var(--jc-brand-text); }
.jc-adj-status.is-warn { background: var(--jc-warning-tint); color: var(--jc-warning-text); }
.jc-adj-status b { font-weight: 700; }
.jc-adj-status p { margin: 2px 0 0; color: var(--jc-text); }
.jc-adj-fixes { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
.jc-adj-fix { border: 1px solid currentColor; background: transparent; color: inherit; border-radius: var(--jc-radius-sm);
              padding: 4px 10px; font: 600 var(--jc-fs-xs)/1.4 inherit; cursor: pointer; }
.jc-adj-fix:hover { background: var(--jc-surface); }
</style>
<script>
(function () {
    if (window.jcAdjust && window.jcAdjust.v >= 3) return;
    var esc = function (s) { return window.jcEsc ? jcEsc(s) : String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); };
    var money = function (n) { return window.jcFormat ? jcFormat.money(n) : '₱' + Number(n || 0).toFixed(2); };
    var r2 = function (n) { return Math.round(Number(n) * 100) / 100; };
    var pctTxt = function (p) { p = r2(p); return (p % 1 === 0 ? p.toFixed(0) : String(p)) + '%'; };
    var KIND_LABEL = { discount: 'Discount', extra: 'Extra charge' };

    function bind(el, opts) {
        if (!el) return null;
        var q = function (s) { return el.querySelector(s); };
        var pick = q('[data-adj-pick]'), amt = q('[data-adj-amt]'), why = q('[data-adj-why]');
        var disc = q('[data-adj-disc]'), fields = q('[data-adj-fields]'), unitBox = q('[data-adj-unit-box]');
        var st = el._jcAdj || { kind: 'none', unit: 'pct' };
        el._jcAdj = st;
        st.opts = Object.assign({ lines: [], paid: null, capPct: null, for: el.getAttribute('data-adj-for') || null }, opts || {});
        var LIST = [];
        try { LIST = JSON.parse(el.getAttribute('data-adj-list') || '[]') || []; } catch (e) { LIST = []; }

        // the dropdown: the listed discounts for what is being paid + "Other discount"
        function usable() { var f = st.opts.for; return LIST.filter(function (d) { return !f || d.for === 'all' || d.for === f; }); }
        function listed(id) { return usable().filter(function (d) { return String(d.id) === String(id); })[0] || null; }
        st.fillPick = function () {
            var keep = pick.value, list = usable();
            pick.innerHTML = '<option value="">' + (list.length ? 'Choose a discount' : 'No listed discounts — use Other') + '</option>'
                + list.map(function (d) { return '<option value="' + d.id + '">' + esc(d.name + ' — ' + pctTxt(d.pct) + ' off') + '</option>'; }).join('')
                + '<option value="other">Other discount (type a % or ₱)…</option>';
            pick.value = keep === 'other' || listed(keep) ? keep : '';
        };

        st.setKind = function (k, focus) {
            st.kind = KIND_LABEL[k] ? k : 'none';
            el.querySelectorAll('[data-adj-kind]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-adj-kind') === st.kind ? 'true' : 'false'); });
            if (st.kind === 'discount' && !pick.value && !usable().length) pick.value = 'other';
            render();
            if (focus) st.focus();
        };
        st.setUnit = function (u) {
            st.unit = u === 'peso' ? 'peso' : 'pct';
            el.querySelectorAll('[data-adj-unit]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-adj-unit') === st.unit ? 'true' : 'false'); });
            render();
        };
        function capText(dBase, cap) {
            if (cap <= 0) return 'Club Admins can only give the discounts on the list.';
            return 'A Club Admin can give up to ' + pctTxt(cap) + (dBase ? ' (' + money(r2(dBase * cap / 100)) + ')' : '') + ' without a listed discount.';
        }
        st.compute = function () {
            var o = st.opts, base = 0, dBase = 0, known = true;
            (o.lines || []).forEach(function (l) {
                if (l.amount === null || l.amount === undefined || isNaN(l.amount)) { known = false; return; }
                base += Number(l.amount);
                if (!l.fee) dBase += Number(l.amount);
            });
            base = known ? r2(base) : null; dBase = known ? r2(dBase) : null;
            var priced = known && (o.lines || []).length > 0;   // nothing chosen yet (no lines): no amount to work from
            var cap = o.capPct === null || o.capPct === undefined ? null : Number(o.capPct);
            var a = Math.abs(parseFloat(amt.value)); if (!isFinite(a)) a = 0; a = r2(a);
            var s = { kind: st.kind, unit: st.unit, pick: '', adj: 0, amount: a, reason: '', label: '', base: base, dBase: dBase, priced: priced,
                      discountId: null, percent: null, cap: cap, error: '', needsReason: false };
            var whole = 'A discount can\'t be the whole price (' + money(base) + ').';
            if (st.kind === 'discount') {
                s.pick = pick.value;
                if (!pick.value) s.error = 'Choose a discount.';
                else if (pick.value !== 'other') {
                    var d = listed(pick.value);
                    if (!d) s.error = 'Choose a discount.';
                    else {
                        s.discountId = d.id; s.percent = r2(d.pct); s.label = d.name + ' (' + pctTxt(d.pct) + ')'; s.reason = s.label;
                        if (priced) { s.adj = -r2(dBase * d.pct / 100); if (base + s.adj < 1) s.error = whole; }
                    }
                } else {
                    s.reason = why.value.trim();
                    if (a <= 0) s.error = st.unit === 'pct' ? 'Enter the discount in percent.' : 'Enter the discount amount.';
                    else if (st.unit === 'pct') {
                        s.percent = a;
                        if (a > 100) s.error = 'A discount can\'t be more than 100%.';
                        else if (cap !== null && a > cap + 0.0001) s.error = capText(dBase, cap);
                        if (priced) s.adj = -r2(dBase * a / 100);
                    } else {
                        s.adj = -a;
                        if (priced && dBase) s.percent = r2(a / dBase * 100);
                        if (cap !== null && priced && a > r2(dBase * cap / 100) + 0.004) s.error = capText(dBase, cap);
                    }
                    if (!s.error && priced && base + s.adj < 1) s.error = whole;
                    s.label = 'Discount' + (s.percent !== null ? ' (' + pctTxt(s.percent) + ')' : '');
                    s.needsReason = !s.reason;
                }
            } else if (st.kind === 'extra') {
                s.reason = why.value.trim(); s.label = 'Extra charge'; s.adj = a;
                if (a <= 0) s.error = 'Enter the extra charge amount.';
                else if (priced && a > base) s.error = 'An extra charge can\'t be more than the price itself (' + money(base) + ').';
                s.needsReason = !s.reason;
            }
            if (st.kind !== 'none' && known && !priced && !s.error) s.error = 'Choose what is being paid first.';
            s.adj = r2(s.adj);
            s.expected = base === null ? null : r2(base + s.adj);
            s.paid = o.paid === null || o.paid === undefined ? null : r2(o.paid);
            s.matches = s.paid === null || s.expected === null ? null : Math.abs(s.paid - s.expected) < 0.005;
            return s;
        };
        function render() {
            var s = st.compute(), o = st.opts, other = st.kind === 'discount' && pick.value === 'other';
            disc.hidden = st.kind !== 'discount';
            fields.hidden = !(st.kind === 'extra' || other);
            unitBox.hidden = !other;
            q('[data-adj-amt-label]').textContent = st.kind === 'extra' ? 'Extra charge (₱)' : 'Discount (' + (st.unit === 'pct' ? '%' : '₱') + ')';
            amt.placeholder = other && st.unit === 'pct' ? 'e.g. 15' : '0.00';
            if (other && st.unit === 'pct') amt.setAttribute('max', '100'); else amt.removeAttribute('max');
            why.placeholder = st.kind === 'discount' ? 'e.g. Voucher JC200, birthday promo' : 'e.g. Late renewal';

            // posted values (the server works the amount out again)
            q('[data-adj-value]').value = s.adj ? s.adj.toFixed(2) : '';
            q('[data-adj-reason]').value = s.adj ? s.reason : '';
            q('[data-adj-did]').value = s.adj && s.discountId ? s.discountId : '';
            q('[data-adj-dpct]').value = s.adj && other && st.unit === 'pct' ? String(s.percent) : '';

            // what the listed discount takes off, right under the dropdown
            var calc = q('[data-adj-calc]'), hasFee = (o.lines || []).some(function (l) { return l.fee && l.amount; });
            calc.classList.toggle('is-bad', !!(s.error && s.discountId));
            if (st.kind === 'discount' && s.discountId) {
                calc.innerHTML = !s.priced ? '<span class="jc-adj-off"><i class="fa-solid fa-tag" aria-hidden="true"></i>' + esc(pctTxt(s.percent)) + ' off</span><span>Choose what is being paid to see the amount.</span>'
                    : '<span class="jc-adj-off"><i class="fa-solid fa-tag" aria-hidden="true"></i>' + esc(pctTxt(s.percent)) + ' off = −' + esc(money(Math.abs(s.adj))) + '</span>'
                      + '<span>' + esc(pctTxt(s.percent)) + ' of ' + esc(money(s.dBase)) + (hasFee ? ' (the one-time fees aren\'t discounted)' : '') + ' · total <b>' + esc(money(s.expected)) + '</b></span>'
                      + (s.error ? '<span>' + esc(s.error) + '</span>' : '');
            } else calc.innerHTML = '';

            // the hint under the amount: the other unit, and a Brand Ambassador's limit
            var hint = q('[data-adj-hint]'), ht = '';
            if (other) {
                if (s.amount > 0 && s.dBase) ht = st.unit === 'pct' ? pctTxt(s.amount) + ' = −' + money(Math.abs(s.adj)) : money(s.amount) + ' = ' + pctTxt(s.percent) + ' of ' + money(s.dBase);
                if (s.cap !== null && !s.error) ht += (ht ? ' · ' : '') + 'Up to ' + pctTxt(s.cap) + (s.dBase ? ' (' + money(r2(s.dBase * s.cap / 100)) + ')' : '') + ' for Club Admins';
            } else if (st.kind === 'extra') ht = 'Added on top of the price.';
            hint.textContent = s.error && st.kind !== 'none' && !s.discountId ? s.error : ht;
            hint.style.color = s.error && !s.discountId ? 'var(--jc-brand-text)' : '';
            amt.classList.toggle('is-invalid', !!(s.error && !s.discountId && st.kind !== 'none' && (st.kind === 'extra' || other)));

            var rows = (o.lines || []).map(function (l) {
                return '<tr><td>' + esc(l.label) + (l.sub ? '<small>' + esc(l.sub) + '</small>' : '') + '</td><td>' + (l.amount === null || l.amount === undefined ? '—' : esc(money(l.amount))) + '</td></tr>';
            }).join('');
            if (s.adj) {
                var lbl = s.kind === 'discount' ? (s.discountId ? 'Discount — ' + s.label : s.label) : 'Extra charge';
                var sub = s.discountId ? '' : s.reason;
                rows += '<tr class="' + (s.adj < 0 ? 'is-minus' : 'is-plus') + '"><td>' + esc(lbl) + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</td><td>' + (s.adj < 0 ? '−' : '+') + esc(money(Math.abs(s.adj))) + '</td></tr>';
            }
            rows += '<tr class="is-total"><td>Total due</td><td>' + (s.expected === null ? '—' : esc(money(s.expected))) + '</td></tr>';
            if (s.paid !== null) rows += '<tr class="is-paid"><td>Amount paid</td><td>' + esc(money(s.paid)) + '</td></tr>';

            var status = '';
            if (s.base === null && (o.lines || []).length) {
                status = '<div class="jc-adj-status is-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div><b>The price can\'t be checked</b><p>' + esc(o.noPriceText || 'This plan is no longer sold. Ask the Project Manager to put it back on sale, or reject the payment.') + '</p></div></div>';
            } else if (s.paid !== null && s.base !== null && !s.error) {
                if (s.matches) {
                    status = '<div class="jc-adj-status is-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><b>Matches the amount paid.</b></div></div>';
                } else {
                    var gap = r2(s.paid - s.base), fixes = [], why2 = '';
                    if (Math.abs(gap) < 0.005) {
                        fixes.push('<button type="button" class="jc-adj-fix" data-adj-fix="none">Remove the ' + esc((KIND_LABEL[s.kind] || '').toLowerCase()) + '</button>');
                        why2 = 'What was paid already equals the price — there\'s nothing to discount or add.';
                    } else if (gap < 0) {
                        usable().forEach(function (d) { if (s.dBase && Math.abs(r2(s.dBase * d.pct / 100) + gap) < 0.005) fixes.push('<button type="button" class="jc-adj-fix" data-adj-fix="list" data-adj-fix-id="' + d.id + '">Apply ' + esc(d.name + ' (' + pctTxt(d.pct) + ')') + '</button>'); });
                        var capOk = s.cap === null || (s.dBase && -gap <= r2(s.dBase * s.cap / 100) + 0.004);
                        why2 = esc(money(-gap)) + ' less than the price was paid. If that\'s a discount or voucher, record it' + (fixes.length ? ' — it matches a listed discount.' : (capOk ? '.' : ' — but it\'s over what a Club Admin can give, so ask the Project Manager or reject the payment.'));
                        if (capOk && s.base + gap >= 1) fixes.push('<button type="button" class="jc-adj-fix" data-adj-fix="discount" data-adj-fix-amt="' + (-gap).toFixed(2) + '">Make it a ' + esc(money(-gap)) + ' discount</button>');
                    } else {
                        why2 = esc(money(gap)) + ' more than the price was paid. If that\'s a late-renewal or other charge, record it as an extra charge; otherwise reject the payment.';
                        if (gap <= s.base) fixes.push('<button type="button" class="jc-adj-fix" data-adj-fix="extra" data-adj-fix-amt="' + gap.toFixed(2) + '">Make it a ' + esc(money(gap)) + ' extra charge</button>');
                    }
                    status = '<div class="jc-adj-status is-bad"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i><div><b>' + esc(money(s.paid)) + ' was paid, but the total due is ' + esc(money(s.expected)) + '.</b><p>' + why2 + '</p>'
                           + (fixes.length ? '<div class="jc-adj-fixes">' + fixes.join('') + '</div>' : '') + '</div></div>';
                }
            }
            q('[data-adj-bill]').innerHTML = (o.lines || []).length || s.adj ? '<table class="jc-adj-table"><tbody>' + rows + '</tbody></table>' + status : '';
            q('[data-adj-bill]').hidden = !((o.lines || []).length || s.adj);
            if (typeof o.onChange === 'function') o.onChange(s);
        }
        st.render = render;
        st.get = function () { return st.compute(); };
        st.set = function (o2) {
            var forChanged = o2 && 'for' in o2 && o2.for !== st.opts.for;
            st.opts = Object.assign({}, st.opts, o2 || {});
            if (forChanged) st.fillPick();
            render();
        };
        st.reset = function () { amt.value = ''; why.value = ''; pick.value = ''; st.unit = 'pct'; st.setUnit('pct'); st.setKind('none'); };
        /** What to post: {adjustment_amount, adjustment_reason, discount_id, discount_percent}. */
        st.fields = function () {
            render();
            return { adjustment_amount: q('[data-adj-value]').value, adjustment_reason: q('[data-adj-reason]').value,
                     discount_id: q('[data-adj-did]').value, discount_percent: q('[data-adj-dpct]').value };
        };
        st.append = function (fd) { var f = st.fields(); Object.keys(f).forEach(function (k) { fd.append(k, f[k]); }); return fd; };
        /** Puts the cursor where the choice is missing or wrong. */
        st.focus = function () {
            var s = st.compute();
            if (st.kind === 'discount' && (!pick.value || s.discountId)) { pick.focus(); return; }
            if (st.kind === 'none') return;
            if (s.needsReason && !s.error) why.focus(); else amt.focus();
        };

        if (!el._jcAdjBound) {
            el._jcAdjBound = true;
            el.addEventListener('click', function (e) {
                var k = e.target.closest('[data-adj-kind]');
                if (k) { el._jcAdj.setKind(k.getAttribute('data-adj-kind'), true); return; }
                var u = e.target.closest('[data-adj-unit]');
                if (u) { el._jcAdj.setUnit(u.getAttribute('data-adj-unit')); el.querySelector('[data-adj-amt]').focus(); return; }
                var f = e.target.closest('[data-adj-fix]');
                if (f) {
                    var s2 = el._jcAdj, kind = f.getAttribute('data-adj-fix'), p = el.querySelector('[data-adj-pick]');
                    if (kind === 'list') { p.value = f.getAttribute('data-adj-fix-id'); s2.setKind('discount'); return; }
                    if (kind === 'discount') { p.value = 'other'; s2.unit = 'peso'; el.querySelector('[data-adj-amt]').value = f.getAttribute('data-adj-fix-amt'); s2.setUnit('peso'); s2.setKind('discount'); }
                    else if (kind === 'extra') { el.querySelector('[data-adj-amt]').value = f.getAttribute('data-adj-fix-amt'); s2.setKind('extra'); }
                    else { s2.setKind('none'); return; }
                    if (!el.querySelector('[data-adj-why]').value.trim()) el.querySelector('[data-adj-why]').focus();
                }
            });
            el.addEventListener('change', function (e) {
                if (!e.target.matches('[data-adj-pick]')) return;
                el._jcAdj.render();
                if (e.target.value === 'other') el.querySelector('[data-adj-amt]').focus();
            });
            el.addEventListener('input', function (e) { if (e.target.closest('[data-adj-amt], [data-adj-why]')) el._jcAdj.render(); });
        }
        st.fillPick();
        // what's on file already (a signed amount, maybe from the list)
        var v = Number(st.opts.value || 0);
        amt.value = ''; why.value = ''; pick.value = ''; st.unit = 'pct';
        if (v < 0 && st.opts.discountId && listed(st.opts.discountId)) {
            pick.value = String(st.opts.discountId);
        } else if (v < 0) {
            pick.value = 'other'; st.unit = 'peso'; amt.value = Math.abs(v).toFixed(2); why.value = st.opts.reason || '';
        } else if (v > 0) {
            amt.value = v.toFixed(2); why.value = st.opts.reason || '';
        }
        st.setUnit(st.unit);
        st.setKind(v < 0 ? 'discount' : (v > 0 ? 'extra' : 'none'));
        return st;
    }
    window.jcAdjust = { v: 3, bind: bind, get: function (el) { return el && el._jcAdj ? el._jcAdj.get() : null; } };
})();
</script>
HTML;
}
