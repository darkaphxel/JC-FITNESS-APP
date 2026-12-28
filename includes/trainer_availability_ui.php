<?php
// ============================================================
// Weekly-hours editor — markup + browser module, shared by the BA Trainer
// Availability page (edit modal) and the PM's Add Trainer (step 3, includes/trainer_add.php).
//
//   jcAvailWeekEditorHtml('av', $week)  rows posting days[Monday][on|start|end]
//   jcAvailEditorScript()               <script> defining window.jcAvailEditor:
//       .init(root)  .set(root, week)  .read(root)  .validate(root) → [errors]
//       .label('08:00') → '8:00 AM'    .range(a, b)  .hours(a, b)
// The server re-checks everything with includes/trainer_availability.php.
// Styles: .jc-av-edit / .jc-av-erow in assets/css/jc-ui.css.
// ============================================================

require_once __DIR__ . '/trainer_availability.php';
if (!function_exists('jcE')) {
    function jcE($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
}

/** $week: [Day => ['start','end']] (days off omitted). $defaults: hours shown on days that are off. */
function jcAvailWeekEditorHtml(string $prefix, array $week = [], array $defaults = ['start' => '08:00', 'end' => '17:00']): string {
    $times = jcAvailTimeOptions();
    $lastStart = jcAvailMinutes(JC_AVAIL_LATEST) - JC_AVAIL_MIN_SHIFT_MIN;
    $firstEnd  = jcAvailMinutes(JC_AVAIL_EARLIEST) + JC_AVAIL_MIN_SHIFT_MIN;
    $opts = function (string $sel, bool $isStart) use ($times, $lastStart, $firstEnd) {
        $h = '';
        foreach ($times as $v => $label) {
            $m = jcAvailMinutes($v);
            if ($isStart && $m > $lastStart) continue;
            if (!$isStart && $m < $firstEnd) continue;
            $h .= '<option value="' . $v . '"' . ($v === $sel ? ' selected' : '') . '>' . jcE($label) . '</option>';
        }
        return $h;
    };
    $h = '<div class="jc-av-edit" data-av-editor>';
    foreach (JC_AVAIL_DAYS as $day) {
        $on = isset($week[$day]);
        $s = $on ? $week[$day]['start'] : $defaults['start'];
        $e = $on ? $week[$day]['end'] : $defaults['end'];
        $id = jcE($prefix . '_' . $day);
        $dur = $on ? jcAvailHours($s, $e) : 0;
        $h .= '<div class="jc-av-erow' . ($on ? '' : ' is-off') . '" data-day="' . $day . '">'
            . '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="' . $id . '_on" name="days[' . $day . '][on]" value="1"' . ($on ? ' checked' : '') . ' aria-label="Works on ' . $day . '"></div>'
            . '<label class="jc-av-eday" for="' . $id . '_on">' . $day . '</label>'
            . '<div class="jc-av-etimes">'
            .   '<select class="jc-input" name="days[' . $day . '][start]" aria-label="' . $day . ' start"' . ($on ? '' : ' disabled') . '>' . $opts($s, true) . '</select>'
            .   '<span aria-hidden="true">–</span>'
            .   '<select class="jc-input" name="days[' . $day . '][end]" aria-label="' . $day . ' end"' . ($on ? '' : ' disabled') . '>' . $opts($e, false) . '</select>'
            . '</div>'
            . '<span class="jc-av-eoff">Day off</span>'
            . '<span class="jc-av-edur">' . ($dur ? rtrim(rtrim(number_format($dur, 1), '0'), '.') . ' h' : '') . '</span>'
            . '<button type="button" class="jc-btn jc-btn--icon" data-av-copy data-jc-tip="Copy to the other working days" aria-label="Copy ' . $day . ' hours to the other working days"><i class="fa-solid fa-clone" aria-hidden="true"></i></button>'
            . '<p class="jc-field-error jc-av-eerr" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span></span></p>'
            . '</div>';
    }
    return $h . '</div><div class="jc-av-esum" data-av-sum aria-live="polite"></div>';
}

function jcAvailEditorScript(): string {
    $rules = json_encode(jcAvailRulesForJs(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return <<<HTML
<script>
window.jcAvailEditor = (function () {
    var R = {$rules};
    function mins(t) { var m = /^(\d{1,2}):(\d{2})/.exec(String(t || '')); return m ? (+m[1]) * 60 + (+m[2]) : null; }
    function label(t) {
        var m = mins(t); if (m === null) return '—';
        var h = Math.floor(m / 60) % 24, i = m % 60;
        return ((h % 12) || 12) + ':' + (i < 10 ? '0' : '') + i + ' ' + (h < 12 ? 'AM' : 'PM');
    }
    /** compact for calendar cells: "8 AM–5:30 PM", "8–11 AM" */
    function short(t) { return label(t).replace(':00 ', ' '); }
    function range(a, b, compact) {
        if (!compact) return label(a) + ' – ' + label(b);
        var x = short(a), y = short(b), mx = x.slice(-2);
        return (mx === y.slice(-2) ? x.slice(0, -3) : x) + '–' + y;
    }
    function hours(a, b) { var x = mins(a), y = mins(b); return (x === null || y === null || y <= x) ? 0 : (y - x) / 60; }
    function fmtH(h) { return (Math.round(h * 10) / 10).toString(); }
    function check(start, end, what) {
        var p = what ? what + ': ' : '', a = mins(start), b = mins(end);
        if (a === null || b === null) return p + 'choose a start and end time.';
        if (b <= a) return p + 'end time must be after the start time.';
        if (b - a < R.minShift) return p + 'a shift must be at least 1 hour (one session).';
        if (b - a > R.maxShift) return p + 'a shift can be at most 12 hours.';
        return null;
    }
    function rows(root) { return Array.prototype.slice.call(root.querySelectorAll('.jc-av-erow')); }
    function sel(row, k) { return row.querySelector('select[name$="[' + k + ']"]'); }
    function sw(row) { return row.querySelector('input[type=checkbox]'); }
    function setErr(row, msg) {
        var e = row.querySelector('.jc-av-eerr');
        row.classList.toggle('is-invalid', !!msg);
        if (e) { e.hidden = !msg; e.querySelector('span').textContent = msg || ''; }
    }
    function syncRow(row, showErr) {
        var on = sw(row).checked;
        row.classList.toggle('is-off', !on);
        sel(row, 'start').disabled = sel(row, 'end').disabled = !on;
        var d = row.querySelector('.jc-av-edur');
        if (!on) { if (d) d.textContent = ''; setErr(row, null); return null; }
        var err = check(sel(row, 'start').value, sel(row, 'end').value, '');
        if (d) d.textContent = err ? '' : fmtH(hours(sel(row, 'start').value, sel(row, 'end').value)) + ' h';
        if (showErr || row.classList.contains('is-invalid')) setErr(row, err ? err.charAt(0).toUpperCase() + err.slice(1) : null);
        return err;
    }
    function summary(root) {
        var box = root.parentNode.querySelector('[data-av-sum]') || root.querySelector('[data-av-sum]');
        if (!box) return;
        var n = 0, h = 0;
        rows(root).forEach(function (r) {
            if (!sw(r).checked) return;
            var x = hours(sel(r, 'start').value, sel(r, 'end').value);
            if (x * 60 >= R.minShift) { n++; h += x; }
        });
        var html = n ? '<span><b>' + n + '</b> working day' + (n === 1 ? '' : 's') + ' · <b>' + fmtH(h) + ' h</b> a week</span>'
                     : '<span class="is-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>No working days — this trainer can’t be booked or auto-assigned</span>';
        if (n === 7) html += '<span class="is-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>No rest day this week</span>';
        box.innerHTML = html;
    }
    function init(root) {
        if (!root || root._avInit) { if (root) refresh(root); return; }
        root._avInit = true;
        root.addEventListener('change', function (e) {
            var row = e.target.closest('.jc-av-erow'); if (!row) return;
            if (e.target.type === 'checkbox' && e.target.checked) {
                // switching a day on: keep its times valid
                if (check(sel(row, 'start').value, sel(row, 'end').value)) { sel(row, 'start').value = '08:00'; sel(row, 'end').value = '17:00'; }
            }
            syncRow(row, e.target.tagName === 'SELECT');
            summary(root);
        });
        root.addEventListener('click', function (e) {
            var b = e.target.closest('[data-av-copy]'); if (!b) return;
            var row = b.closest('.jc-av-erow'), s = sel(row, 'start').value, en = sel(row, 'end').value, n = 0;
            if (syncRow(row, true)) return;
            rows(root).forEach(function (r) {
                if (r === row || !sw(r).checked) return;
                sel(r, 'start').value = s; sel(r, 'end').value = en; syncRow(r, false); n++;
            });
            summary(root);
            if (window.jcToast) jcToast(n ? 'Copied ' + range(s, en) + ' to ' + n + ' other working day' + (n === 1 ? '' : 's') + '.' : 'Turn on the other working days first, then copy.', n ? 'success' : 'info');
        });
        refresh(root);
    }
    function refresh(root) { rows(root).forEach(function (r) { syncRow(r, false); }); summary(root); }
    /** week: {Monday: {start, end}, …}; days not listed become days off */
    function set(root, week, defaults) {
        defaults = defaults || { start: '08:00', end: '17:00' };
        rows(root).forEach(function (r) {
            var w = week && week[r.getAttribute('data-day')];
            sw(r).checked = !!w;
            sel(r, 'start').value = w ? w.start : defaults.start;
            sel(r, 'end').value = w ? w.end : defaults.end;
            setErr(r, null);
        });
        refresh(root);
    }
    function read(root) {
        var out = {};
        rows(root).forEach(function (r) { if (sw(r).checked) out[r.getAttribute('data-day')] = { start: sel(r, 'start').value, end: sel(r, 'end').value }; });
        return out;
    }
    /** → list of messages (rows marked); requireOne: at least one working day */
    function validate(root, requireOne) {
        var errs = [];
        rows(root).forEach(function (r) {
            var e = syncRow(r, true);
            if (e) errs.push(r.getAttribute('data-day') + ': ' + e);
        });
        if (requireOne && !Object.keys(read(root)).length) errs.push('Set at least one working day.');
        return errs;
    }
    return { rules: R, init: init, set: set, read: read, validate: validate, label: label, short: short, range: range, hours: hours, fmtH: fmtH, mins: mins, check: check };
})();
</script>
HTML;
}
