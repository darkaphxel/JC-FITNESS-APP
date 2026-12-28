<?php
// ============================================================
// Shared "Record rental payment" dialog — BA Sessions (venue booking
// details, right after Book venue) and BA Payments ("Record rental payment").
//
//   jcRentalPayOpen({ bookingId?, onDone?(res) })
//     bookingId given: that booking. Without it: a picker of the branch's
//     active bookings with a balance due (rental_payments_ajax.php?ajax=open).
//     onDone gets the endpoint's answer (message, receipt, booking).
//
// Rules are checked again on the server (includes/rental_payments.php): the
// cashless methods, a reference (card: approval code), a proof for GCash /
// Bank Transfer, an unused reference, amount ≤ balance due, the
// "I checked this payment" tick. No fee yet: the fee can be set right here.
// Fragment scripts re-run on every page visit, so the handlers live on
// window._jcRp and the document listeners are bound once.
// ============================================================
?>
<div class="modal fade" id="rpModal" tabindex="-1" aria-hidden="true" aria-labelledby="rpTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="rpTitle">Record rental payment</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body">
                <div class="jc-alert jc-alert--danger" id="rpError" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div id="rpErrorText"></div></div>

                <div class="jc-form-group" id="rpPickWrap" hidden>
                    <label class="jc-label" for="rpBooking">Venue booking <span class="jc-required">*</span></label>
                    <select class="jc-input" id="rpBooking"><option value="">Loading bookings…</option></select>
                    <p class="jc-help">Active bookings in your branch with a rental fee still due.</p>
                </div>

                <section class="jc-detail-section rp-summary" id="rpSummary" hidden>
                    <h3 class="jc-detail-title"><i class="fa-solid fa-building" aria-hidden="true"></i><span id="rpBkTitle">Booking</span></h3>
                    <p class="jc-detail-note" id="rpBkWhen"></p>
                    <div id="rpMetrics"></div>
                    <div class="rp-fee-set" id="rpFeeWrap" hidden>
                        <label class="jc-label" for="rpFee">Rental fee (₱) <span class="jc-required">*</span></label>
                        <div class="rp-inline">
                            <input type="number" class="jc-input" id="rpFee" min="0" step="0.01" placeholder="e.g. 2500">
                            <button type="button" class="jc-btn jc-btn--secondary" id="rpFeeSave">Set fee</button>
                        </div>
                        <p class="jc-help">No fee is set for this booking yet. Set the agreed fee to record payments against it.</p>
                    </div>
                </section>

                <form id="rpForm" class="jc-form-grid rp-form" onsubmit="return false;" hidden>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rpAmount">Amount received (₱) <span class="jc-required">*</span></label>
                        <input type="number" class="jc-input" id="rpAmount" min="0.01" step="0.01" required>
                        <p class="jc-help" id="rpAmountHelp"><button type="button" class="rp-link" data-rp-fill>Use the full balance</button></p>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rpDate">Payment date <span class="jc-required">*</span></label>
                        <input type="date" class="jc-input" id="rpDate" max="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rpMethod">Payment method <span class="jc-required">*</span></label>
                        <select class="jc-input" id="rpMethod" required>
                            <option value="">Select a method</option>
                            <?php foreach (JC_RENTAL_METHODS as $m): ?><option value="<?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rpRef"><span id="rpRefLabel">Reference number</span> <span class="jc-required">*</span></label>
                        <input type="text" class="jc-input" id="rpRef" maxlength="100" autocomplete="off" placeholder="e.g. 1009 223 4471" required>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rpProof">Proof of payment <span class="jc-required" id="rpProofReq">*</span></label>
                        <input type="file" class="jc-input" id="rpProof" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf">
                        <p class="jc-help" id="rpProofHelp">Screenshot or PDF, up to 5 MB.</p>
                    </div>
                    <div class="jc-form-group">
                        <label class="jc-label" for="rpPayer">Paid by <span class="jc-required">*</span></label>
                        <input type="text" class="jc-input" id="rpPayer" maxlength="150" placeholder="Organizer / client">
                    </div>
                    <div class="jc-form-group jc-full-width">
                        <label class="jc-label" for="rpNotes">Notes</label>
                        <input type="text" class="jc-input" id="rpNotes" maxlength="500" placeholder="e.g. 50% deposit, balance on the day">
                    </div>
                    <label class="jc-check jc-full-width"><input type="checkbox" id="rpConfirmed" class="form-check-input">
                        <span><strong id="rpConfirmText">I checked this payment in the GCash / bank account.</strong><br><span class="jc-help">Recorded payments count as completed revenue right away.</span></span></label>
                </form>
            </div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="jc-btn jc-btn--primary" id="rpSubmit"><i class="fa-solid fa-receipt" aria-hidden="true"></i>Record payment</button>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var st = window._jcRp = window._jcRp || {};
    var CARD = ['Credit Card', 'Debit Card'];
    st.csrf = <?= json_encode(csrf_token()) ?>;
    st.url = 'rental_payments_ajax.php';
    function $(id) { return document.getElementById(id); }
    function money(n) { return jcFormat.money(Number(n) || 0); }
    function err(msg) { var e = $('rpError'); if (!e) return; $('rpErrorText').textContent = msg || ''; e.hidden = !msg; if (msg) e.scrollIntoView({ block: 'nearest' }); }
    function getJson(u) {
        return fetch(u, { credentials: 'same-origin' }).then(function (r) {
            if (r.status === 401 || r.redirected) { if (window.jcSessionExpired) jcSessionExpired('../login.php'); throw new Error('expired'); }
            return r.json();
        });
    }
    function send(fd) {
        fd.append('csrf_token', st.csrf);
        return fetch(st.url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
            if (r.status === 401 || r.redirected) { if (window.jcSessionExpired) jcSessionExpired('../login.php'); throw new Error('expired'); }
            return r.json();
        });
    }

    // Method → reference wording + whether a proof is required (cards: approval code, proof optional)
    st.syncMethod = function () {
        var m = $('rpMethod').value, card = CARD.indexOf(m) > -1;
        $('rpRefLabel').textContent = card ? 'Approval code' : 'Reference number';
        $('rpRef').placeholder = card ? 'Code on the terminal slip' : 'e.g. 1009 223 4471';
        $('rpProofReq').hidden = card;
        $('rpProofHelp').textContent = card ? 'Optional for cards — a photo of the slip.' : 'Required for ' + (m || 'GCash / Bank Transfer') + '. Screenshot or PDF, up to 5 MB.';
        $('rpConfirmText').textContent = card ? 'I checked this payment on the card terminal.' : 'I checked this payment in the GCash / bank account.';
    };

    // Show a booking: summary metrics, fee setter when there's no fee, the form when there's a balance
    st.show = function (b) {
        st.booking = b;
        var r = b.rental, cancelled = b.status === 'Cancelled';
        $('rpSummary').hidden = false;
        $('rpBkTitle').textContent = b.title || 'Venue booking';
        $('rpBkWhen').textContent = [jcFormat.date(b.date), (st.time(b.start) + ' – ' + st.time(b.end)), b.organizer || '', b.type || ''].filter(Boolean).join(' · ');
        $('rpMetrics').innerHTML = window.jcDetail.metrics([
            { label: 'Rental fee', value: r.fee == null ? 'Not set' : money(r.fee) },
            { label: 'Paid', value: money(r.paid) },
            { label: 'Balance due', value: money(r.balance) }
        ]);
        var noFee = r.fee == null && !cancelled;
        $('rpFeeWrap').hidden = !noFee;
        var open = !cancelled && r.fee != null && r.balance > 0;
        $('rpForm').hidden = !open;
        $('rpSubmit').disabled = !open;
        if (cancelled) err('This booking is cancelled. Rebook it before recording a payment.');
        else if (r.fee != null && r.balance <= 0) err('This booking is fully paid.');
        else err('');
        if (open) {
            $('rpAmount').max = r.balance;
            if (!$('rpAmount').value || +$('rpAmount').value > r.balance) $('rpAmount').value = r.balance.toFixed(2);
            $('rpAmountHelp').innerHTML = 'Balance due ' + jcEsc(money(r.balance)) + ' · <button type="button" class="rp-link" data-rp-fill>Use the full balance</button>';
            if (!$('rpPayer').value) $('rpPayer').value = b.organizer || '';
        }
    };
    st.time = function (t) {
        if (!t) return '';
        var p = String(t).split(':'), h = +p[0], m = +p[1] || 0;
        if (h === 24) return '12:00 AM';
        return (h % 12 || 12) + ':' + (m < 10 ? '0' : '') + m + ' ' + (h >= 12 ? 'PM' : 'AM');
    };
    st.load = function (id) {
        $('rpSummary').hidden = true; $('rpForm').hidden = true; $('rpSubmit').disabled = true; err('');
        if (!id) return;
        $('rpMetrics').innerHTML = '';
        getJson(st.url + '?ajax=booking&id=' + encodeURIComponent(id)).then(function (res) {
            if (!res.success) { err(res.message || 'Could not load this booking.'); return; }
            st.show(res.booking);
        }).catch(function (e) { if (e.message !== 'expired') err('Could not load this booking. Check your connection.'); });
    };
    st.loadPicker = function (selectId) {
        var sel = $('rpBooking');
        sel.innerHTML = '<option value="">Loading bookings…</option>';
        getJson(st.url + '?ajax=open').then(function (res) {
            var list = (res && res.bookings) || [];
            if (!list.length) { sel.innerHTML = '<option value="">No bookings with a balance due</option>'; err(res && !res.success ? res.message : ''); return; }
            sel.innerHTML = '<option value="">Choose a booking</option>' + list.map(function (b) {
                return '<option value="' + b.booking_id + '">' + jcEsc(jcFormat.date(b.date) + ' · ' + b.title + (b.organizer ? ' · ' + b.organizer : '') + ' — ' + money(b.balance) + ' due') + '</option>';
            }).join('');
            if (selectId) { sel.value = String(selectId); st.load(selectId); }
        }).catch(function (e) { if (e.message !== 'expired') sel.innerHTML = '<option value="">Could not load bookings</option>'; });
    };
    st.saveFee = function (btn) {
        var b = st.booking; if (!b) return;
        var v = $('rpFee').value.trim();
        if (!v || +v <= 0) { err('Enter the rental fee.'); $('rpFee').focus(); return; }
        var fd = new FormData(); fd.append('action', 'set_fee'); fd.append('booking_id', b.booking_id); fd.append('rental_fee', v);
        jcBtnLoading(btn, true);
        send(fd).then(function (res) {
            jcBtnLoading(btn, false);
            if (!res.success) { err(res.message); return; }
            jcToast(res.message, 'success');
            st.feeChanged = true;
            st.show(res.booking);
        }).catch(function (e) { jcBtnLoading(btn, false); if (e.message !== 'expired') err('Network error. Please try again.'); });
    };
    st.submit = function (btn) {
        var b = st.booking; if (!b) { err('Choose the booking this payment is for.'); return; }
        var amt = $('rpAmount').value, m = $('rpMethod').value, ref = $('rpRef').value.trim(), file = $('rpProof').files[0];
        if (!amt || +amt <= 0) { err('Enter the amount received.'); $('rpAmount').focus(); return; }
        if (+amt > b.rental.balance + 0.001) { err('The amount is more than the balance due (' + money(b.rental.balance) + ').'); $('rpAmount').focus(); return; }
        if (!m) { err('Choose the payment method.'); $('rpMethod').focus(); return; }
        if (!ref) { err(CARD.indexOf(m) > -1 ? 'Enter the card terminal approval code.' : 'Enter the payment reference number.'); $('rpRef').focus(); return; }
        if (CARD.indexOf(m) < 0 && !file) { err('Attach the proof of payment for ' + m + '.'); $('rpProof').focus(); return; }
        if (!$('rpPayer').value.trim()) { err('Enter who paid.'); $('rpPayer').focus(); return; }
        if (!$('rpConfirmed').checked) { err('Tick "' + $('rpConfirmText').textContent + '" first.'); return; }
        err('');
        var fd = new FormData();
        fd.append('action', 'record'); fd.append('booking_id', b.booking_id); fd.append('amount', amt);
        fd.append('payment_method', m); fd.append('reference_number', ref); fd.append('payment_date', $('rpDate').value);
        fd.append('payer', $('rpPayer').value.trim()); fd.append('notes', $('rpNotes').value.trim()); fd.append('payment_confirmed', '1');
        if (file) fd.append('proof', file);
        jcBtnLoading(btn, true);
        send(fd).then(function (res) {
            jcBtnLoading(btn, false);
            if (!res.success) { err(res.message || 'Could not record the payment.'); return; }
            var el = $('rpModal'); el._jcSubmitted = true;
            var done = st.onDone; st.onDone = null; st.feeChanged = false;
            bootstrap.Modal.getOrCreateInstance(el).hide();
            jcToast(res.message || 'Payment recorded.', 'success');
            if (done) done(res);
        }).catch(function (e) { jcBtnLoading(btn, false); if (e.message !== 'expired') err('Network error. Please try again.'); });
    };

    window.jcRentalPayOpen = function (opts) {
        opts = opts || {};
        var el = $('rpModal'); if (!el) return;
        st.onDone = opts.onDone || null; st.onClose = opts.onClose || null; st.booking = null; st.feeChanged = false;
        $('rpForm').reset(); $('rpDate').value = <?= json_encode(date('Y-m-d')) ?>; $('rpFee').value = '';
        $('rpAmount').value = ''; $('rpPayer').value = '';
        st.syncMethod(); err('');
        $('rpSummary').hidden = true; $('rpForm').hidden = true; $('rpSubmit').disabled = true;
        $('rpPickWrap').hidden = !!opts.bookingId;
        if (opts.bookingId) st.load(opts.bookingId); else st.loadPicker(null);
        bootstrap.Modal.getOrCreateInstance(el).show();
    };

    if (!window._jcRpBound) {
        window._jcRpBound = true;
        document.addEventListener('change', function (e) {
            var s = window._jcRp; if (!s || !e.target.closest('#rpModal')) return;
            if (e.target.id === 'rpBooking') { s.booking = null; s.load(e.target.value); }
            if (e.target.id === 'rpMethod') s.syncMethod();
        });
        document.addEventListener('click', function (e) {
            var s = window._jcRp; if (!s || !e.target.closest('#rpModal')) return;
            if (e.target.closest('[data-rp-fill]') && s.booking) { document.getElementById('rpAmount').value = s.booking.rental.balance.toFixed(2); return; }
            var b = e.target.closest('#rpFeeSave'); if (b) { s.saveFee(b); return; }
            b = e.target.closest('#rpSubmit'); if (b) s.submit(b);
        });
        // a fee set here but no payment recorded: the page behind still refreshes
        document.addEventListener('hidden.bs.modal', function (e) {
            var s = window._jcRp; if (!s || !e.target || e.target.id !== 'rpModal') return;
            var c = s.onClose; s.onClose = null;
            if (c) c({ feeChanged: !!s.feeChanged });
        });
    }
})();
</script>
