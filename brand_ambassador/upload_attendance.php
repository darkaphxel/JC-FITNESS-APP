<?php
// ============================================
// BRAND AMBASSADOR — UPLOAD ATTENDANCE LOGS
// Page fragment — loaded via loadContent()
// No full HTML wrapper (no doctype/head/body)
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';

$session = Session::getInstance();
$auth = Auth::getInstance();
$auth->requireRole(['brand_ambassador']);
$branch_id = $session->getBranchId();
$db = Database::getInstance();

// ── Only process POST/file-upload requests ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['attendance_file'])) {

    // Always respond with JSON for AJAX callers
    header('Content-Type: application/json');

    $inserted     = 0;
    $skipped      = 0;
    $skip_reasons = [];
    $error        = '';

    $file = $_FILES['attendance_file'];

    // FIX 1: Translate PHP upload-error codes into readable messages
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds the server upload_max_filesize limit.',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds the MAX_FILE_SIZE limit specified in the form.',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server is missing a temporary folder.',
            UPLOAD_ERR_CANT_WRITE => 'Server failed to write the file to disk.',
            UPLOAD_ERR_EXTENSION  => 'A PHP extension blocked the upload.',
        ];
        $error = $uploadErrors[$file['error']] ?? 'Upload failed. Error code: ' . $file['error'];
        echo json_encode(['success' => false, 'inserted' => 0, 'skipped' => 0, 'skip_reasons' => [], 'message' => $error]);
        exit;
    }

    // FIX 2: Validate by MIME type AND extension
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $mimeType  = mime_content_type($file['tmp_name']);

    if ($extension !== 'csv' || !in_array($mimeType, ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'], true)) {
        echo json_encode(['success' => false, 'inserted' => 0, 'skipped' => 0, 'skip_reasons' => [], 'message' => 'Only CSV files are allowed.']);
        exit;
    }

    // FIX 3: Limit file size server-side (5 MB safety cap)
    $maxBytes = 5 * 1024 * 1024;
    if ($file['size'] > $maxBytes) {
        echo json_encode(['success' => false, 'inserted' => 0, 'skipped' => 0, 'skip_reasons' => [], 'message' => 'File is too large. Maximum allowed size is 5 MB.']);
        exit;
    }

    $handle = fopen($file['tmp_name'], 'r');
    if ($handle === false) {
        echo json_encode(['success' => false, 'inserted' => 0, 'skipped' => 0, 'skip_reasons' => [], 'message' => 'Could not open the uploaded file.']);
        exit;
    }

    fgetcsv($handle); // skip header row

    // FIX 4: Wrap all inserts in a transaction
    $db->beginTransaction();

    try {
        $rowNumber = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $rowNumber++;

            // FIX 5: Strip BOM from first cell
            if ($rowNumber === 2) {
                $row[0] = ltrim($row[0], "\xEF\xBB\xBF");
            }

            if (count($row) < 4) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber: not enough columns (need at least 4, got " . count($row) . ')';
                continue;
            }

            $member_code   = trim($row[0]);
            $access_time   = trim($row[1]);
            $access_type   = trim($row[2]);
            $status        = trim($row[3]);
            $gate          = isset($row[4]) ? trim($row[4]) : null;
            $rfid_used     = isset($row[5]) ? trim($row[5]) : null;
            $reason_denied = isset($row[6]) ? trim($row[6]) : null;

            // FIX 6: Normalise empty strings to NULL for nullable DB columns
            $gate          = ($gate          === '') ? null : $gate;
            $rfid_used     = ($rfid_used     === '') ? null : $rfid_used;
            $reason_denied = ($reason_denied === '') ? null : $reason_denied;

            if (empty($member_code) || empty($access_time) || empty($access_type) || empty($status)) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): missing required fields";
                continue;
            }

            // FIX 7: Validate enum values against DB constraints
            if (!in_array($access_type, ['Entry', 'Exit'], true)) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): invalid access_type \"$access_type\" — must be Entry or Exit";
                continue;
            }
            if (!in_array($status, ['Granted', 'Denied'], true)) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): invalid status \"$status\" — must be Granted or Denied";
                continue;
            }

            // FIX 8: Parse the expected Y-m-d H:i:s format strictly first.
            // DateTime::createFromFormat() alone is NOT enough here — it silently
            // rolls invalid values over instead of rejecting them (e.g.
            // "2026-13-45 25:99:99" becomes a valid-looking but wrong date
            // instead of failing), so a typo in the CSV would import garbage
            // instead of getting skipped. checkdate() + range checks close that gap.
            $dt = null;
            $looksLikeExpectedFormat = (bool) preg_match(
                '/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/', $access_time, $m
            );
            if ($looksLikeExpectedFormat) {
                [, $y, $mo, $d, $h, $mi, $s] = $m;
                if (checkdate((int)$mo, (int)$d, (int)$y) && (int)$h < 24 && (int)$mi < 60 && (int)$s < 60) {
                    $dt = new DateTime("$y-$mo-$d $h:$mi:$s");
                }
            }
            if (!$dt) {
                // A string shaped like Y-m-d H:i:s but with an out-of-range value
                // (e.g. "2026-02-30") must be rejected outright here — falling through
                // to strtotime() would silently roll it over to a real-but-wrong date
                // (Feb 30 -> Mar 2), the exact leniency bug this validation exists to catch.
                if ($looksLikeExpectedFormat) {
                    $skipped++;
                    $skip_reasons[] = "Row $rowNumber (\"$member_code\"): invalid date \"$access_time\"";
                    continue;
                }
                $ts = strtotime($access_time);
                if ($ts === false || $ts <= 0) {
                    $skipped++;
                    $skip_reasons[] = "Row $rowNumber (\"$member_code\"): invalid date \"$access_time\"";
                    continue;
                }
                $dt = (new DateTime())->setTimestamp($ts);
            }
            $dateTime = $dt->format('Y-m-d H:i:s');

            if ($dt > new DateTime('+1 day')) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): access_time \"$access_time\" is in the future";
                continue;
            }

            // Look up member — scoped to this branch, same rule members.php uses
            // everywhere else (u.branch_id = :branch_id). Members aren't tied to
            // a branch directly; that lives on their linked user row.
            $member = $db->query(
                "SELECT m.member_id, u.branch_id AS home_branch_id
                 FROM members m
                 JOIN users u ON m.user_id = u.user_id
                 WHERE m.member_code = :code"
            )
            ->bind(':code', $member_code)
            ->single();

            if (!$member) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber: member code \"$member_code\" not found";
                continue;
            }

            if ((int)$member['home_branch_id'] !== (int)$branch_id) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): member belongs to a different branch — skipped";
                continue;
            }

            // FIX 9: Duplicate-guard
            $duplicate = $db->query(
                "SELECT log_id FROM attendance_logs
                 WHERE member_id   = :member_id
                   AND branch_id   = :branch_id
                   AND access_type = :access_type
                   AND access_time = :access_time
                 LIMIT 1"
            )
            ->bind(':member_id',   $member['member_id'])
            ->bind(':branch_id',   $branch_id)
            ->bind(':access_type', $access_type)
            ->bind(':access_time', $dateTime)
            ->single();

            if ($duplicate) {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): duplicate record at $dateTime — skipped";
                continue;
            }

            // Insert
            $insert = $db->query(
                "INSERT INTO attendance_logs
                    (member_id, branch_id, access_type, access_time, rfid_used, gate, status, reason_denied)
                 VALUES
                    (:member_id, :branch_id, :access_type, :access_time, :rfid_used, :gate, :status, :reason_denied)"
            )
            ->bind(':member_id',     $member['member_id'])
            ->bind(':branch_id',     $branch_id)
            ->bind(':access_type',   $access_type)
            ->bind(':access_time',   $dateTime)
            ->bind(':rfid_used',     $rfid_used)
            ->bind(':gate',          $gate)
            ->bind(':status',        $status)
            ->bind(':reason_denied', $reason_denied)
            ->execute();

            if ($insert) {
                $inserted++;
            } else {
                $skipped++;
                $skip_reasons[] = "Row $rowNumber (\"$member_code\"): database insert failed";
            }
        }

        fclose($handle);
        $db->commit();

    } catch (Exception $e) {
        fclose($handle);
        $db->rollBack();
        echo json_encode([
            'success'      => false,
            'inserted'     => 0,
            'skipped'      => $skipped,
            'skip_reasons' => array_slice($skip_reasons, 0, 10),
            'message'      => 'Import aborted due to a database error: ' . $e->getMessage(),
        ]);
        exit;
    }

    echo json_encode([
        'success'      => true,
        'inserted'     => $inserted,
        'skipped'      => $skipped,
        'skip_reasons' => array_slice($skip_reasons, 0, 10),
        'message'      => "$inserted record(s) inserted, $skipped skipped.",
    ]);
    exit;
}
?>
<div class="jc-page">

    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Upload attendance</h2>
            <p class="jc-page-sub">Bulk import RFID logs from a CSV file · <?= jcE(getBranchName($branch_id)) ?></p>
        </div>
        <div class="jc-page-actions">
            <a class="jc-btn jc-btn--secondary" href="attendance.php" data-jc-nav>Back to attendance</a>
        </div>
    </div>

    <div class="jc-grid-2">

        <section class="jc-card">
            <div class="jc-card-header">
                <div class="jc-card-heading"><h3 class="jc-card-title">Select or drop your file</h3><p class="jc-card-sub">CSV only · max 5 MB</p></div>
            </div>
            <div class="jc-card-body jc-stack">
                <div class="jc-drop" id="uaDropzone"
                     tabindex="0" role="button" aria-label="Click or press Enter to browse for a CSV file, or drag and drop one here"
                     ondragover="uaDragOver(event)" ondragleave="uaDragLeave()" ondrop="uaDrop(event)"
                     onclick="document.getElementById('uaFileInput').click()"
                     onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); document.getElementById('uaFileInput').click(); }">
                    <i class="fa-solid fa-upload" aria-hidden="true"></i>
                    <div><strong>Click to browse</strong> or drag &amp; drop</div>
                    <div class="jc-help">.csv files only — up to 5 MB</div>
                </div>

                <div class="jc-file-chip" id="uaFileChip" hidden>
                    <span class="jc-file-chip-icon"><i class="fa-solid fa-file-csv" aria-hidden="true"></i></span>
                    <div class="jc-file-chip-text">
                        <div class="jc-cell-name jc-truncate" id="uaChipName"></div>
                        <div class="jc-cell-sub"><span id="uaChipSize"></span> · <span id="uaChipRows"></span></div>
                    </div>
                    <button type="button" class="jc-btn jc-btn--icon" onclick="uaClearFile()" aria-label="Remove file" data-jc-tip="Remove file"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>

                <div id="uaProgressWrap" hidden>
                    <div class="jc-progress" role="progressbar" aria-label="Upload progress"><span id="uaProgressBar"></span></div>
                    <p class="jc-help" id="uaProgressLabel"></p>
                </div>

                <div id="uaAjaxResult" hidden></div>

                <input type="file" id="uaFileInput" name="attendance_file" accept=".csv" hidden onchange="uaFileSelected(this)">

                <div class="jc-form-actions">
                    <button type="button" class="jc-btn jc-btn--primary" id="uaSubmitBtn" onclick="uaSubmit()" disabled><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload &amp; import</button>
                </div>
            </div>
        </section>

        <div class="jc-stack">
            <section class="jc-card">
                <div class="jc-card-header">
                    <div class="jc-card-heading"><h3 class="jc-card-title">CSV format</h3><p class="jc-card-sub">The first row is a header and is skipped. Columns in this exact order:</p></div>
                    <div class="jc-card-actions"><button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" onclick="uaDownloadSample(event)"><i class="fa-solid fa-download" aria-hidden="true"></i>Sample CSV</button></div>
                </div>
                <div class="jc-table-wrap">
                    <table class="jc-table">
                        <thead><tr><th class="jc-num">#</th><th>Column</th><th>Value</th></tr></thead>
                        <tbody>
                            <tr><td class="jc-num">1</td><td class="jc-nowrap">Member code</td><td>Must match an existing member (e.g. <code>MEM-2025-0001</code>)</td></tr>
                            <tr><td class="jc-num">2</td><td class="jc-nowrap">Access time</td><td><code>YYYY-MM-DD HH:MM:SS</code></td></tr>
                            <tr><td class="jc-num">3</td><td class="jc-nowrap">Access type</td><td>Exactly <code>Entry</code> or <code>Exit</code></td></tr>
                            <tr><td class="jc-num">4</td><td class="jc-nowrap">Status</td><td>Exactly <code>Granted</code> or <code>Denied</code></td></tr>
                            <tr><td class="jc-num">5</td><td class="jc-nowrap">Gate <span class="jc-badge jc-badge--neutral jc-badge--nodot">optional</span></td><td>e.g. <code>Main Gate</code>, <code>Side Gate</code></td></tr>
                            <tr><td class="jc-num">6</td><td class="jc-nowrap">RFID used <span class="jc-badge jc-badge--neutral jc-badge--nodot">optional</span></td><td>RFID tag value used for access</td></tr>
                            <tr><td class="jc-num">7</td><td class="jc-nowrap">Reason denied <span class="jc-badge jc-badge--neutral jc-badge--nodot">optional</span></td><td>Only when Status is <code>Denied</code></td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="jc-alert jc-alert--info">
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                <div><strong>Tips for a smooth import</strong>
                    <ul class="jc-list">
                        <li>Save your spreadsheet as CSV (UTF-8) from Excel or Google Sheets before uploading.</li>
                        <li>Duplicate records (same member + branch + type + timestamp) are skipped — safe to re-upload.</li>
                        <li>Rows with invalid member codes, bad dates or wrong values are skipped; the rest still import.</li>
                        <li>Access time must not be more than 1 day in the future — past dates are all accepted.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    const MAX_FILE_BYTES = 5 * 1024 * 1024;
    let uaFile = null;
    const esc = jcEsc;
    const $ = function (id) { return document.getElementById(id); };

    function resetButton() {
        const btn = $('uaSubmitBtn');
        btn.innerHTML = '<i class="fa-solid fa-upload" aria-hidden="true"></i>Upload &amp; import';
        btn.onclick   = window.uaSubmit;
    }

    // ── Drag & drop ────────────────────────────────────────────────────────────
    window.uaDragOver = function (e) { e.preventDefault(); $('uaDropzone').classList.add('is-over'); };
    window.uaDragLeave = function () { $('uaDropzone').classList.remove('is-over'); };
    window.uaDrop = function (e) {
        e.preventDefault();
        $('uaDropzone').classList.remove('is-over');
        const f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
        if (f) uaAttach(f);
    };
    window.uaFileSelected = function (input) { if (input.files && input.files[0]) uaAttach(input.files[0]); };
    window.uaClearFile = function () {
        uaFile = null;
        $('uaFileInput').value = '';
        $('uaFileChip').hidden = true;
        $('uaSubmitBtn').disabled = true;
        resetButton();
        $('uaAjaxResult').hidden = true;
    };

    // ── Submit ─────────────────────────────────────────────────────────────────
    window.uaSubmit = function () {
        if (!uaFile) return;
        const btn = $('uaSubmitBtn'), prog = $('uaProgressWrap'), bar = $('uaProgressBar'), label = $('uaProgressLabel');
        jcBtnLoading(btn, true);
        prog.hidden = false;
        bar.style.width = '0%';
        label.textContent = 'Uploading… 0%';
        $('uaAjaxResult').hidden = true;

        const fd = new FormData();
        fd.append('attendance_file', uaFile);
        // URL relative to the current folder (the SPA's location is always dashboard.php)
        const uploadUrl = window.location.pathname.replace(/\/[^\/]*$/, '/') + 'upload_attendance.php';

        function finish() { prog.hidden = true; bar.style.width = '0%'; jcBtnLoading(btn, false); }
        function fail(message) {
            finish();
            uaShowResult('danger', 'Network / server error', esc(message));
            resetButton();
            btn.disabled = false;
        }

        // XHR (not fetch) so the bar reports real upload progress
        const xhr = new XMLHttpRequest();
        xhr.open('POST', uploadUrl, true);
        xhr.upload.onprogress = function (e) {
            if (!e.lengthComputable) return;
            const pct = Math.round((e.loaded / e.total) * 100);
            bar.style.width = pct + '%';
            label.textContent = pct < 100 ? ('Uploading… ' + pct + '%') : 'Processing…';
        };
        xhr.onload = function () {
            let data;
            const ct = xhr.getResponseHeader('Content-Type') || '';
            if (!ct.includes('application/json')) {
                // PHP fatal errors return text/html — surface a readable hint
                const match = xhr.responseText.match(/<b>(?:Fatal error|Parse error|Warning)[^<]*<\/b>[^<]*/i);
                fail(match ? match[0].replace(/<[^>]+>/g, '') : ('HTTP ' + xhr.status + ' — server returned non-JSON. Check PHP error logs.'));
                return;
            }
            try { data = JSON.parse(xhr.responseText); } catch (e) { fail('Server returned malformed JSON.'); return; }

            bar.style.width = '100%';
            setTimeout(function () {
                finish();
                if (data.success) {
                    let html = 'Inserted <strong>' + (data.inserted || 0) + '</strong> · Skipped <strong>' + (data.skipped || 0) + '</strong>';
                    if (data.skip_reasons && data.skip_reasons.length) {
                        html += '<br><strong>Skipped rows</strong><ul class="jc-list">' + data.skip_reasons.map(function (r) { return '<li>' + esc(r) + '</li>'; }).join('');
                        if ((data.skipped || 0) > data.skip_reasons.length) html += '<li>…and ' + ((data.skipped || 0) - data.skip_reasons.length) + ' more</li>';
                        html += '</ul>';
                    }
                    uaShowResult('success', 'Import complete', html);
                    btn.innerHTML = '<i class="fa-solid fa-circle-check" aria-hidden="true"></i>Done — view attendance';
                    btn.disabled  = false;
                    btn.onclick   = function () { loadContent('attendance.php', 'Attendance'); };
                    uaFile = null;
                    $('uaFileInput').value = '';
                    $('uaFileChip').hidden = true;
                } else {
                    uaShowResult('danger', 'Upload failed', esc(data.message || 'An unexpected error occurred.'));
                    resetButton();
                    btn.disabled = false;
                }
            }, 300);
        };
        xhr.onerror = function () { fail('Could not reach the server. Check your connection and try again.'); };
        xhr.send(fd);
    };

    // ── Download sample CSV ────────────────────────────────────────────────────
    window.uaDownloadSample = function (e) {
        e.preventDefault();
        const rows = [
            ['Member Code','Access Time','Access Type','Status','Gate','RFID Used','Reason Denied'],
            <?php
            $sample_members = $db->query(
                "SELECT m.member_code, m.rfid_tag
                 FROM members m JOIN users u ON m.user_id = u.user_id
                 WHERE u.branch_id = :branch_id
                 ORDER BY m.member_id ASC LIMIT 3"
            )->bind(':branch_id', $branch_id)->resultSet();
            $today = date('Y-m-d');
            $templates = [
                ['07:05:00', 'Entry',  'Granted', ''],
                ['09:00:00', 'Exit',   'Granted', ''],
                ['08:30:00', 'Entry',  'Denied',  'Membership expired'],
            ];
            foreach ($sample_members as $i => $m) {
                $code = addslashes($m['member_code']);
                $rfid = addslashes($m['rfid_tag'] ?? '');
                [$time, $type, $status, $reason] = $templates[$i];
                echo "['{$code}','{$today} {$time}','{$type}','{$status}','Main Gate','{$rfid}','{$reason}'],\n            ";
            }
            ?>
        ];
        const csv = rows.map(function (r) {
            return r.map(function (cell) { return (cell.includes(',') || cell.includes('"')) ? '"' + cell.replace(/"/g, '""') + '"' : cell; }).join(',');
        }).join('\r\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8;' }));
        a.download = 'attendance_sample.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(a.href);
    };

    // ── Private helpers ────────────────────────────────────────────────────────
    function uaAttach(file) {
        if (!file.name.toLowerCase().endsWith('.csv')) {
            uaShowResult('danger', 'Invalid file type', 'Only <strong>.csv</strong> files are accepted. Please convert your spreadsheet to CSV first.');
            return;
        }
        if (file.size > MAX_FILE_BYTES) {
            uaShowResult('danger', 'File too large', 'Maximum allowed size is <strong>5 MB</strong>. Your file is ' + uaFmtSize(file.size) + '.');
            return;
        }
        uaFile = file;
        $('uaChipName').textContent = file.name;
        $('uaChipSize').textContent = uaFmtSize(file.size);
        $('uaChipRows').textContent = 'Counting rows…';
        $('uaFileChip').hidden = false;
        $('uaAjaxResult').hidden = true;
        $('uaSubmitBtn').disabled = false;
        resetButton();
        uaCountRows(file);
    }

    // Quick client-side row count so the user can sanity-check the file before it reaches the server
    function uaCountRows(file) {
        const reader = new FileReader();
        reader.onload = function () {
            if (file !== uaFile) return; // a newer file was attached while this was reading
            const lines = String(reader.result).split(/\r\n|\r|\n/).filter(function (l) { return l.trim() !== ''; });
            const rows = Math.max(0, lines.length - 1); // minus header row
            $('uaChipRows').textContent = rows === 0 ? 'No data rows found — is this file empty?' : rows.toLocaleString() + ' data row' + (rows === 1 ? '' : 's') + ' detected';
        };
        reader.onerror = function () { if (file === uaFile) $('uaChipRows').textContent = ''; };
        reader.readAsText(file);
    }

    function uaFmtSize(b) {
        if (b < 1024)    return b + ' B';
        if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
        return (b / 1048576).toFixed(2) + ' MB';
    }

    function uaShowResult(type, title, body) {
        const el = $('uaAjaxResult');
        el.className = 'jc-alert jc-alert--' + type;
        el.innerHTML = '<i class="fa-solid ' + (type === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation') + '" aria-hidden="true"></i><div>'
                     + (title ? '<strong>' + esc(title) + '</strong><br>' : '') + body + '</div>';
        el.hidden = false;
        el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
}());
</script>
