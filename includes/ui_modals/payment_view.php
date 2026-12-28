<?php
// ============================================================
// Shared "View Payment" detail modal — master template.
// Opened with openViewPayment(rowObject) (PM payments list); the
// same IDs are available to BA (payments.php).
// ============================================================
?>
<div class="modal fade" id="viewPaymentModal" tabindex="-1" aria-hidden="true" aria-labelledby="viewPaymentTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="viewPaymentTitle">Payment</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="viewPaymentBody"></div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
    var D = window.jcDetail;
    /** p: payment row (receipt_number, payment_status, member_name, member_email, branch_name, plan_name,
     *     amount, payment_date, payment_method, reference_number, verified_by_name, notes, proof_url?)
     *     A venue rental (payment_category 'Rental', includes/rental_payments.php) also brings
     *     rental_title, rental_type, rental_date, rental_start, rental_end; member_name is the payer. */
    function clock(t) {
        if (!t) return '';
        var q = String(t).split(':'), h = +q[0], m = +q[1] || 0;
        if (h === 24) return '12:00 AM';
        return (h % 12 || 12) + ':' + (m < 10 ? '0' : '') + m + ' ' + (h >= 12 ? 'PM' : 'AM');
    }
    window.jcRenderPaymentView = function (p) {
        var body = document.getElementById('viewPaymentBody');
        if (!body || !p) return;
        var rental = p.payment_category === 'Rental';
        var name = p.member_name || '';
        var parts = String(name).trim().split(/\s+/);
        var fields = [
            { label: 'Amount', value: jcFormat.money(p.amount) },
            { label: 'Payment date', value: p.payment_date ? jcFormat.date(p.payment_date) : '' },
            { label: 'Method', value: p.payment_method },
            { label: 'Reference number', value: p.reference_number }
        ];
        if (rental) {
            fields.push({ label: 'Venue booking', value: [p.rental_title, p.rental_type].filter(Boolean).join(' · '), empty: 'Booking removed' });
            fields.push({ label: 'Booked for', value: p.rental_date ? jcFormat.date(p.rental_date) + (p.rental_start ? ' · ' + clock(p.rental_start) + ' – ' + clock(p.rental_end) : '') : '', empty: '—' });
            fields.push({ label: 'Branch', value: p.branch_name, empty: 'N/A' });
            fields.push({ label: 'Recorded by', value: p.verified_by_name, empty: '—' });
        } else if (p.payment_category === 'PT Package') {
            // a PT package (includes/pt_packages.php): its sessions and the member's trainer
            fields.push({ label: 'PT package', value: p.plan_name, empty: 'N/A' });
            fields.push({ label: 'Trainer', value: p.pt_trainer, empty: '—' });
            if (p.pt_sessions) fields.push({ label: 'Sessions', value: p.pt_used + ' of ' + p.pt_sessions + ' used' + (p.pt_status ? ' · ' + p.pt_status : '') });
            fields.push({ label: 'Branch', value: p.branch_name, empty: 'N/A' });
            fields.push({ label: 'Member email', value: p.member_email });
            fields.push({ label: 'Verified by', value: p.verified_by_name, empty: 'Not yet verified' });
        } else if (p.payment_category === 'Other') {
            // an other sale (walk-in, fee…) brought in by the Sales records import — includes/data_import.php
            fields.push({ label: 'For', value: p.plan_name, empty: 'Other sale' });
            fields.push({ label: 'Branch', value: p.branch_name, empty: 'N/A' });
            fields.push({ label: 'Member email', value: p.member_email, empty: '—' });
            fields.push({ label: 'Recorded by', value: p.verified_by_name, empty: '—' });
        } else {
            fields.push({ label: 'Plan', value: p.plan_name, empty: 'N/A' });
            fields.push({ label: 'Branch', value: p.branch_name, empty: 'N/A' });
            fields.push({ label: 'Member email', value: p.member_email });
            fields.push({ label: 'Verified by', value: p.verified_by_name, empty: 'Not yet verified' });
        }
        if (p.verified_at && p.verified_by_name) fields.push({ label: rental ? 'Recorded at' : 'Verified at', value: jcFormat.dateTime(p.verified_at) });
        if (p.proof_url) fields.push({ label: 'Proof of payment', html: '<a href="' + D.esc(p.proof_url) + '" target="_blank" rel="noopener">Open proof</a>' });
        if (p.notes) fields.push({ label: 'Notes', value: p.notes, full: true, wrap: true });
        body.innerHTML =
            D.head({
                initials: ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase() || '?',
                name: name || 'Payment', code: p.receipt_number,
                badges: jcStatusBadge(p.payment_status) + (rental ? '<span class="jc-badge jc-badge--accent">Venue rental</span>' : '')
                      + (p.payment_category === 'PT Package' ? '<span class="jc-badge jc-badge--info">PT package</span>' : '')
                      + (p.payment_category === 'Other' ? '<span class="jc-badge jc-badge--neutral">Other sale</span>' : '')
            }) +
            D.section(rental ? 'Rental payment' : 'Payment details', rental ? 'fa-building' : 'fa-credit-card', D.grid(fields));
        body.scrollTop = 0;
        var el = document.getElementById('viewPaymentModal');
        if (el && typeof bootstrap !== 'undefined') bootstrap.Modal.getOrCreateInstance(el).show();
    };
})();
</script>
