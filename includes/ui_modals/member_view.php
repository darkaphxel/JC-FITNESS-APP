<?php
// ============================================================
// Shared "View Member" detail modal — master template (docs/ui_progress.md).
// Included once by the PM and BA shells; same IDs for both roles.
//   PM: openViewMemberModal(rowObject)  → renders the row it was given.
//   BA: openViewMemberModal(id|object)  → fetches members.php?ajax=get_member
//       and renders the full record (stats, PARQ, documents, sessions) plus
//       the Edit / Assign trainer footer actions.
// Rendering lives in window.jcRenderMemberView(m, extras) so both use one layout.
// ============================================================
?>
<div class="modal fade" id="viewMemberModal" tabindex="-1" aria-hidden="true" aria-labelledby="viewMemberTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="viewMemberTitle">Member</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="viewMemberBody"></div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="jc-btn jc-btn--secondary" id="vm_editBtn" hidden>Edit</button>
        <button type="button" class="jc-btn jc-btn--primary" id="vm_assign_btn" hidden>Assign trainer</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
    var D = window.jcDetail, esc = D.esc;
    function titleCase(s) { return String(s || '').replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); }); }
    function photoUrl(m) {
        if (m.photo_url) return m.photo_url;
        return m.profile_photo ? <?= json_encode(BASE_PATH . '/') ?> + String(m.profile_photo).replace(/^\/+/, '') : '';
    }

    /**
     * m      member row (first_name, last_name, member_code, membership_status, email, contact_number,
     *        branch_name, plan_name, price, trainer_name, assignment_status, last_assignment_note, … )
     * x      optional extras: { stats, upcoming, parq, premium, onEdit, onAssign }
     */
    window.jcRenderMemberView = function (m, x) {
        x = x || {};
        var body = document.getElementById('viewMemberBody');
        if (!body || !m) return;
        var name = ((m.first_name || '') + ' ' + (m.last_name || '')).trim();
        window._currentViewMemberId = m.member_id;
        window._currentViewMemberName = window.jcDecode ? jcDecode(name) : name;

        var badges = jcStatusBadge(m.membership_status || '—');
        if (x.premium) badges += '<span class="jc-badge jc-badge--info">' + (m.pt_left > 0 ? 'PT · ' + m.pt_left + ' left' : 'Personal trainer') + '</span>';
        if (x.parq && x.parq.any_yes === 1) badges += '<span class="jc-badge jc-badge--danger" title="Answered Yes to at least one PARQ health question">PARQ: Yes</span>';
        // Brought in by a data import and hasn't finished first sign-in yet (includes/migrated_member.php)
        var migrating = String(m.is_migrated) === '1' && !m.migration_completed_at;
        if (migrating) badges += '<span class="jc-badge jc-badge--warning" title="Imported from the gym’s previous records. Shows until the member signs in and completes the health declaration and membership agreement.">Migrated</span>';

        var html = D.head({
            photo: photoUrl(m),
            initials: ((m.first_name || '').charAt(0) + (m.last_name || '').charAt(0)).toUpperCase() || '?',
            name: name || 'Member', code: m.member_code, badges: badges
        });

        // Personal information
        var personal = [
            { label: 'Email', value: m.email },
            { label: 'Contact', value: m.contact_number }
        ];
        // Contract fields: only BA's full record (x.contract) lists them — PM shows the fields it always showed
        if (x.contract) {
            personal.push({ label: 'Date of birth', value: m.birthdate ? jcFormat.date(m.birthdate) : '' });
            personal.push({ label: 'Gender', value: m.gender || '' });
            personal.push({ label: 'Emergency contact', value: [m.emergency_contact_name, m.emergency_contact_number, m.emergency_contact_relationship].filter(Boolean).join(' · ') });
            personal.push({ label: 'Address', value: m.address, full: true, wrap: true });
        }
        if (m.guardian) personal.push({ label: 'Parent / guardian (14–17)', value: m.guardian.guardian_name + (m.guardian.guardian_phone ? ' · ' + m.guardian.guardian_phone : ''), full: true });
        html += D.section('Personal information', 'fa-user', D.grid(personal));

        // Membership
        var hasTrainer = m.trainer_name && String(m.trainer_name).trim().length > 1;
        var membership = [
            { label: 'Branch', value: m.branch_name },
            { label: 'Plan', value: m.plan_name, empty: 'No plan' }
        ];
        if (m.price !== undefined && x.showPrice) membership.push({ label: 'Plan price', value: m.price ? jcFormat.money(m.price) + (m.plan_per ? ' ' + m.plan_per : '') : '' });
        if (m.contract_text) membership.push({ label: 'Contract', value: m.contract_text, full: true, wrap: true });
        membership.push({ label: 'Trainer', value: hasTrainer ? m.trainer_name : '', empty: 'Not assigned' });
        if (m.pt_text !== undefined) membership.push({ label: 'Personal training', value: m.pt_text, empty: 'No PT package', full: true, wrap: true });
        if (m.assignment_status !== undefined) membership.push({ label: 'Assignment status', html: jcStatusBadge(m.assignment_status || 'Unassigned') });
        if (x.contract) membership.push({ label: 'Membership end', value: m.membership_end_date ? jcFormat.date(m.membership_end_date) : '' });
        if (x.contract) membership.push({ label: 'RFID tag', value: m.rfid_tag, empty: 'Not issued' });
        if (x.contract && m.fitness_goal) membership.push({ label: 'Fitness goal', value: titleCase(m.fitness_goal) });
        // "How did you find us?" (includes/acquisition_sources.php) — "Other" may carry the member's own words
        if (m.referral_source !== undefined) {
            var src = m.referral_source || '';
            membership.push({ label: 'How they found us', value: src === 'Other' && m.referral_source_other ? 'Other — ' + m.referral_source_other : src, empty: 'Not recorded' });
        }
        if (m.last_assignment_note) membership.push({ label: 'Assignment note', value: m.last_assignment_note, full: true, wrap: true });
        html += D.section('Membership', 'fa-id-card', D.grid(membership));

        if (x.stats) {
            html += D.section('Activity', 'fa-chart-line', D.metrics([
                { label: 'Workouts done', value: x.stats.total_workouts || 0 },
                { label: 'Upcoming sessions', value: x.stats.upcoming_sessions || 0 },
                { label: 'Visits (30 days)', value: x.stats.monthly_visits || 0 }
            ]));
        }

        // Health: notes + PARQ declaration
        var health = '';
        if (x.contract && m.health_conditions) {
            health += '<div class="jc-alert jc-alert--danger"><i class="fa-solid fa-heart-pulse" aria-hidden="true"></i><div><strong>Health notes</strong><div>' + esc(m.health_conditions) + '</div></div></div>';
        }
        if (x.parq) {
            var yes = x.parq.any_yes === 1;
            health += '<div class="jc-alert ' + (yes ? 'jc-alert--danger' : 'jc-alert--success') + '"><i class="fa-solid ' + (yes ? 'fa-circle-exclamation' : 'fa-circle-check') + '" aria-hidden="true"></i><div>' +
                '<strong>' + (yes ? 'Answered Yes to at least one question — the member was advised to consult a doctor.' : 'All answers No.') + '</strong>' +
                '<ol>' + (x.parq.questions || []).map(function (q, i) {
                    var y = x.parq.answers[i] === 1;
                    return '<li>' + esc(q) + ' — <strong>' + (y ? 'Yes' : 'No') + '</strong></li>';
                }).join('') + '</ol></div></div>';
        }
        if (health) html += D.section('Health', 'fa-heart-pulse', '<div class="jc-detail-block">' + health + '</div>');

        // Signed agreement PDFs (served through ../member_document.php — role + branch checked)
        if (Array.isArray(m.documents)) {
            var docs = m.documents.length
                ? D.list(m.documents.map(function (d) {
                      return '<div class="jc-detail-list-item"><span>' + esc(d.label) + ' · ' + esc(jcFormat.dateTime(d.date)) + '</span>' +
                             '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="../member_document.php?member_id=' + encodeURIComponent(m.member_id) + '&doc=' + encodeURIComponent(d.doc) + '"><i class="fa-solid fa-download" aria-hidden="true"></i>Download</a></div>';
                  }))
                : '<p class="jc-detail-note">' + (migrating ? 'Not signed yet — an imported member signs the membership agreement when they first sign in.' : 'No signed agreement PDF on file.') + '</p>';
            html += D.section('Documents', 'fa-file-pdf', docs);
        }

        if (x.upcoming && x.upcoming.length) {
            html += D.section('Upcoming sessions', 'fa-calendar-check', D.list(x.upcoming.map(function (s) {
                return '<div class="jc-detail-list-item"><div><strong>' + esc(s.session_type) + '</strong> with ' + esc(s.trainer_name || 'TBA') +
                       '<div class="jc-text-muted">' + esc(jcFormat.date(s.session_date)) + ' · ' + esc(s.start_time ? jcFormat.time('2000-01-01 ' + s.start_time) : '') + '</div></div>' +
                       jcStatusBadge(s.status) + '</div>';
            })));
        }

        body.innerHTML = html;
        body.scrollTop = 0;

        var editBtn = document.getElementById('vm_editBtn'), assignBtn = document.getElementById('vm_assign_btn');
        editBtn.hidden = typeof x.onEdit !== 'function';
        editBtn.onclick = x.onEdit || null;
        assignBtn.hidden = typeof x.onAssign !== 'function';
        assignBtn.onclick = x.onAssign || null;
    };

    window.jcShowMemberView = function () {
        var el = document.getElementById('viewMemberModal');
        if (el && typeof bootstrap !== 'undefined') bootstrap.Modal.getOrCreateInstance(el).show();
    };
    window.jcMemberViewLoading = function () {
        var body = document.getElementById('viewMemberBody');
        if (body) body.innerHTML = D.loading('Loading member details…');
        ['vm_editBtn', 'vm_assign_btn'].forEach(function (id) { var b = document.getElementById(id); if (b) b.hidden = true; });
    };
    window.jcMemberViewError = function (msg) {
        var body = document.getElementById('viewMemberBody');
        if (body) body.innerHTML = D.error(msg || 'Error loading member details.');
    };
})();
</script>
