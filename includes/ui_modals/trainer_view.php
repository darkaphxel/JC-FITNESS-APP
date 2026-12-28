<?php
// ============================================================
// Shared "View Trainer" detail modal + "Schedule" modal — master template.
// Included once by the PM and BA shells; same IDs for both roles.
//   PM: openViewTrainer(rowObject)          → renders the row.
//   BA: openViewTrainerModal(id|object)     → id: fetches trainers.php?ajax=get_trainer.
//   Both: jcOpenTrainerSchedule(id, name)   → get_trainer_schedule.php (unchanged fallback).
// ============================================================
?>
<div class="modal fade" id="viewTrainerModal" tabindex="-1" aria-hidden="true" aria-labelledby="viewTrainerTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="viewTrainerTitle">Trainer</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="viewTrainerBody"></div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="scheduleModal" tabindex="-1" aria-hidden="true" aria-labelledby="scheduleModalTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content jc-modal">
      <div class="jc-modal-header">
        <h2 class="jc-modal-title" id="scheduleModalTitle">Schedule</h2>
        <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>
      <div class="jc-modal-body" id="scheduleModalBody"></div>
      <div class="jc-modal-footer">
        <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
    var D = window.jcDetail, esc = D.esc;
    function show(id) { var el = document.getElementById(id); if (el && typeof bootstrap !== 'undefined') bootstrap.Modal.getOrCreateInstance(el).show(); }
    function isActive(t) { return t.is_active == 1 || t.is_active === true; }

    /** t: trainer row; specs (optional): [{specialization_name, proficiency_level}] */
    window.jcRenderTrainerView = function (t, specs) {
        var body = document.getElementById('viewTrainerBody');
        if (!body || !t) return;
        var name = ((t.first_name || '') + ' ' + (t.last_name || '')).trim();
        var specHtml = (specs && specs.length)
            ? '<span class="jc-chips">' + specs.map(function (s) {
                  return '<span class="jc-badge jc-badge--neutral jc-badge--nodot">' + esc(s.specialization_name) + (s.proficiency_level ? ' · ' + esc(s.proficiency_level) : '') + '</span>';
              }).join('') + '</span>'
            : null;
        var fields = [
            { label: 'Email', value: t.email },
            { label: 'Contact', value: t.contact_number },
            { label: 'Branch', value: t.branch_name, empty: 'Unassigned' },
            specHtml ? { label: 'Specializations', html: specHtml, full: true } : { label: 'Specialization', value: t.specialization, empty: 'General fitness' },
            { label: 'Experience', value: (t.years_experience || 0) + ' years' }
        ];
        if (t.hire_date !== undefined) fields.push({ label: 'Hire date', value: t.hire_date ? jcFormat.date(t.hire_date) : '' });
        if (t.max_sessions_per_day !== undefined) fields.push({ label: 'Max sessions per day', value: String(t.max_sessions_per_day || 8) });
        if (t.hourly_rate !== undefined) fields.push({ label: 'Hourly rate', value: t.hourly_rate ? jcFormat.money(t.hourly_rate) : '' });
        if (t.certifications) fields.push({ label: 'Certifications', value: t.certifications, full: true, wrap: true });
        if (t.bio) fields.push({ label: 'Bio', value: t.bio, full: true, wrap: true });
        var metrics = [
            { label: 'Members', value: t.member_count || 0 },
            { label: 'Upcoming sessions', value: t.upcoming_sessions || 0 }
        ];
        if (t.completed_sessions !== undefined) metrics.push({ label: 'Completed sessions', value: t.completed_sessions || 0 });
        body.innerHTML =
            D.head({
                photo: t.photo_url || (t.profile_photo ? <?= json_encode(BASE_PATH . '/') ?> + String(t.profile_photo).replace(/^\/+/, '') : ''),
                initials: ((t.first_name || '').charAt(0) + (t.last_name || '').charAt(0)).toUpperCase() || '?',
                name: name || 'Trainer', code: t.trainer_code,
                badges: jcStatusBadge(isActive(t) ? 'Active' : 'Inactive')
            }) +
            D.section('Trainer profile', 'fa-dumbbell', D.grid(fields)) +
            D.section('Workload', 'fa-calendar-check', D.metrics(metrics));
        body.scrollTop = 0;
    };

    /** Opens the modal for a row object, or fetches trainers.php?ajax=get_trainer&id= (BA). */
    window.jcOpenTrainerView = function (tOrId) {
        var body = document.getElementById('viewTrainerBody');
        if (tOrId && typeof tOrId === 'object') { window.jcRenderTrainerView(tOrId, tOrId.specializations_list); show('viewTrainerModal'); return; }
        if (!tOrId) return;
        body.innerHTML = D.loading('Loading trainer details…');
        show('viewTrainerModal');
        fetch('trainers.php?ajax=get_trainer&id=' + encodeURIComponent(tOrId))
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { body.innerHTML = D.error(d.message || 'Trainer not found.'); return; }
                window.jcRenderTrainerView(d.trainer, d.specializations || []);
            })
            .catch(function () { body.innerHTML = D.error('Error loading trainer details.'); });
    };

    window.jcOpenTrainerSchedule = function (trainerId, name) {
        var body = document.getElementById('scheduleModalBody');
        document.getElementById('scheduleModalTitle').textContent = 'Schedule' + (name ? ' — ' + (window.jcDecode ? jcDecode(name) : name) : '');
        body.innerHTML = D.loading('Loading schedule…');
        show('scheduleModal');
        fetch('get_trainer_schedule.php?trainer_id=' + encodeURIComponent(trainerId))
            .then(function (r) { return r.ok ? r.text() : Promise.reject(); })
            .then(function (html) { body.innerHTML = html; })
            .catch(function () {
                body.innerHTML = '<div class="jc-empty"><i class="fa-solid fa-calendar-days" aria-hidden="true"></i><p class="jc-empty-title">No upcoming sessions</p><p class="jc-empty-text">This trainer has no sessions scheduled.</p></div>';
            });
    };
})();
</script>
