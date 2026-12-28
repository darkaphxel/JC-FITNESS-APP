<?php
// ============================================
// BRAND AMBASSADOR — SETTINGS (page fragment, loaded by loadContent)
// Two tabs, Brand Ambassadors only (jcImportRequireBa: everyone else 403):
//   Data Import     bring the gym's existing records in from Excel / CSV:
//                   choose the type → upload → match columns → review → import
//   Import History  every import of this branch, its details and Undo
// The wizard talks to data_import_api.php; the engine is
// includes/data_import.php + data_import_run.php. Deep links:
// settings.php?tab=history[&batch=N] opens a batch's details.
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/ui.php';
require_once '../includes/data_import_run.php';

[$uid, $branchId] = jcImportRequireBa(false);
$schemaOk  = jcImportSchemaReady(true);
$activeTab = ($_GET['tab'] ?? '') === 'history' ? 'history' : 'import';
$openBatch = (int)($_GET['batch'] ?? 0);
$types     = jcImportTypes();
$batches   = $schemaOk ? jcImportBatches($branchId) : [];
$branchName = html_entity_decode(getBranchName($branchId), ENT_QUOTES, 'UTF-8');

// "Last import" line on each type card
$lastByType = [];
foreach ($batches as $b) {
    if ($b['status'] === 'completed' && !isset($lastByType[$b['import_type']])) $lastByType[$b['import_type']] = $b;
}
$stateBadge = [
    'completed'   => ['success', 'Completed'],
    'running'     => ['info', 'Running'],
    'interrupted' => ['warning', 'Interrupted'],
    'failed'      => ['danger', 'Failed'],
    'undone'      => ['neutral', 'Undone'],
];
$resultText = function (array $b) {
    if ($b['status'] === 'failed') return 'Nothing kept';
    if ($b['status'] === 'running') return number_format((int)$b['total_rows']) . ' rows';
    $parts = [];
    if ((int)$b['inserted_count'] || $b['import_type'] !== 'assignments') $parts[] = number_format((int)$b['inserted_count']) . ' added';
    if ((int)$b['updated_count']) $parts[] = number_format((int)$b['updated_count']) . ($b['import_type'] === 'assignments' ? ' assigned' : ' updated');
    if ((int)$b['unchanged_count']) $parts[] = number_format((int)$b['unchanged_count']) . ' unchanged';
    if ((int)$b['skipped_count']) $parts[] = number_format((int)$b['skipped_count']) . ' skipped';
    return implode(' · ', $parts);
};
$matchRule = 'Payments, attendance and trainer assignments find each member by <strong>member code</strong> (the app’s MEM-YYYY-NNNN code, or the old code imported with the member), '
           . 'then by <strong>email</strong>, then by <strong>mobile number</strong>. A mobile number shared by two members needs the code. '
           . 'In a members file, someone is “already in the system” when their member code, email, or mobile number + last name matches. '
           . 'Sales records find each person by <strong>first + last name</strong> among your branch’s members; a name that isn’t found becomes a new member.';
?>
<div class="jc-page di-page" id="diPage" data-csrf="<?= jcE(csrf_token()) ?>" data-api="data_import_api.php"
     data-max-bytes="<?= JC_IMPORT_MAX_BYTES ?>" data-max-rows="<?= JC_IMPORT_MAX_ROWS ?>" data-open-batch="<?= $openBatch ?>">
    <div class="jc-page-head">
        <div>
            <h2 class="jc-page-title">Settings</h2>
            <p class="jc-page-sub">Data import and import history · <?= jcE($branchName) ?></p>
        </div>
    </div>

    <nav class="jc-tabbar" role="tablist" aria-label="Settings sections">
        <button type="button" class="jc-tabbar-item<?= $activeTab === 'import' ? ' is-active' : '' ?>" role="tab" data-tab="import" id="di-tab-import"
                aria-selected="<?= $activeTab === 'import' ? 'true' : 'false' ?>" aria-controls="import-tab">Data Import</button>
        <button type="button" class="jc-tabbar-item<?= $activeTab === 'history' ? ' is-active' : '' ?>" role="tab" data-tab="history" id="di-tab-history"
                aria-selected="<?= $activeTab === 'history' ? 'true' : 'false' ?>" aria-controls="history-tab">Import History <span class="jc-tabbar-count"><?= count($batches) ?></span></button>
    </nav>

    <?php if (!$schemaOk): ?>
    <div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
        <div><strong>Data import isn’t set up on this database.</strong> Run <code>migrations/2026_10_data_import.sql</code>, then reload this page.</div></div>
    <?php endif; ?>

    <!-- ══ Data Import ══ -->
    <section class="jc-stack" id="import-tab" role="tabpanel" aria-labelledby="di-tab-import" <?= $activeTab === 'import' ? '' : 'hidden' ?>>
        <div class="jc-card di-card">
            <ol class="di-steps" aria-label="Import steps">
                <?php foreach (['type' => 'Choose data', 'upload' => 'Upload', 'map' => 'Match columns', 'review' => 'Review', 'run' => 'Import'] as $k => $label): $n = array_search($k, ['type', 'upload', 'map', 'review', 'run'], true) + 1; ?>
                <li class="di-step<?= $k === 'type' ? ' is-active' : '' ?>" data-di-step="<?= $k ?>"<?= $k === 'type' ? ' aria-current="step"' : '' ?>>
                    <span class="di-step-no"><?= $n ?></span><span class="di-step-label"><?= jcE($label) ?></span>
                </li>
                <?php endforeach; ?>
            </ol>

            <div class="jc-card-body">
                <!-- 1 · Choose data -->
                <div class="di-panel" data-di-panel="type">
                    <div class="di-panel-head">
                        <h3 class="di-panel-title">What are you importing?</h3>
                        <p class="di-panel-sub">Import 1–4 in this order — each one needs the one before it. Sales records can be imported on their own. Nothing is saved until you confirm on the Review step, and nothing is emailed to members.</p>
                    </div>
                    <div class="di-types" role="radiogroup" aria-label="Import type">
                        <?php foreach ($types as $k => $t): $last = $lastByType[$k] ?? null; ?>
                        <label class="jc-choice di-type">
                            <input type="radio" name="di_type" value="<?= $k ?>" <?= $schemaOk ? '' : 'disabled' ?>>
                            <span class="di-type-no" aria-hidden="true"><?= (int)$t['no'] ?></span>
                            <span class="jc-choice-text">
                                <span class="jc-choice-title"><i class="fa-solid <?= jcE($t['icon']) ?>" aria-hidden="true"></i> <?= jcE($t['label']) ?></span>
                                <span class="jc-choice-sub"><?= jcE($t['desc']) ?></span>
                                <span class="di-type-meta"><?= $last
                                    ? '<i class="fa-solid fa-circle-check" aria-hidden="true"></i>Last import ' . jcE(date('M j, Y', strtotime($last['started_at']))) . ' · ' . number_format((int)$last['inserted_count']) . ' added'
                                    : 'Not imported yet' ?></span>
                            </span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="di-template" data-di-template hidden>
                        <i class="fa-solid fa-file-excel" aria-hidden="true"></i>
                        <div class="di-template-text"><strong>Start from the template</strong><span>The right columns, an example row and a sheet that explains every column.</span></div>
                        <div class="di-template-links">
                            <a class="jc-btn jc-btn--secondary jc-btn--sm" data-di-tpl="xlsx" href="#" download><i class="fa-solid fa-download" aria-hidden="true"></i>Excel (.xlsx)</a>
                            <a class="jc-btn jc-btn--secondary jc-btn--sm" data-di-tpl="csv" href="#" download><i class="fa-solid fa-download" aria-hidden="true"></i>CSV</a>
                        </div>
                    </div>
                    <div class="jc-alert jc-alert--info di-rule"><i class="fa-solid fa-link" aria-hidden="true"></i>
                        <div><strong>How rows are matched to members.</strong> <?= $matchRule ?></div></div>
                </div>

                <!-- 2 · Upload -->
                <div class="di-panel" data-di-panel="upload" hidden>
                    <div class="di-panel-head">
                        <h3 class="di-panel-title">Upload your <span data-di-type-label>members</span> file</h3>
                        <p class="di-panel-sub">Excel (.xlsx) or CSV, up to <?= JC_IMPORT_MAX_BYTES / 1048576 ?> MB and <?= number_format(JC_IMPORT_MAX_ROWS) ?> rows. In a workbook, the first sheet is read; the first row must be the column names.</p>
                    </div>
                    <label class="jc-drop di-drop" data-di-drop for="diFile">
                        <i class="fa-solid fa-file-arrow-up" aria-hidden="true"></i>
                        <span><strong>Choose a file</strong> or drag it here</span>
                        <span class="di-drop-hint">.xlsx or .csv</span>
                    </label>
                    <input type="file" id="diFile" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" hidden>
                    <div class="jc-file-chip di-chip" data-di-chip hidden>
                        <span class="jc-file-chip-icon"><i class="fa-solid fa-file-lines" aria-hidden="true"></i></span>
                        <span class="jc-file-chip-text"><span class="jc-truncate" data-di-chip-name></span><span class="jc-cell-sub" data-di-chip-sub></span>
                            <span class="jc-progress"><span data-di-chip-bar></span></span></span>
                    </div>
                    <p class="jc-help di-upload-help">Using your own spreadsheet? That’s fine — you match its columns on the next step. Remove totals or notes rows first.</p>
                </div>

                <!-- 3 · Match columns -->
                <div class="di-panel" data-di-panel="map" hidden>
                    <div class="di-panel-head">
                        <h3 class="di-panel-title">Match your columns</h3>
                        <p class="di-panel-sub" data-di-map-sub></p>
                    </div>
                    <div class="di-required" data-di-required aria-live="polite"></div>
                    <div class="jc-table-wrap">
                        <table class="jc-table di-map-table">
                            <thead><tr><th>Column in your file</th><th>Sample values</th><th style="width:300px">Import as</th></tr></thead>
                            <tbody data-di-map-rows></tbody>
                        </table>
                    </div>
                    <?php /* Sales records: each different Transaction value → a plan, a PT package, an other sale or Don't import
                             (filled by the API's "values" action whenever the Transaction or Amount column changes) */ ?>
                    <div class="di-txmap" data-di-txmap hidden>
                        <div class="di-txmap-head">
                            <h4 class="di-txmap-title">Match transaction types</h4>
                            <p class="jc-help" data-di-txmap-sub>Choose what each transaction in your file is. We guessed from the names and amounts — check each one.</p>
                        </div>
                        <div class="jc-table-wrap">
                            <table class="jc-table di-txmap-table">
                                <thead><tr><th>Transaction in your file</th><th style="width:212px">Import as</th><th style="width:42%">Which one</th></tr></thead>
                                <tbody data-di-txmap-rows></tbody>
                            </table>
                        </div>
                        <div class="di-ptdays" data-di-ptdays-box hidden>
                            <label class="jc-label" for="diPtDays">PT packages in this file</label>
                            <select class="jc-select" id="diPtDays" data-di-ptdays></select>
                            <p class="jc-help">A running package keeps all its sessions to use, and its trainer becomes the member’s trainer. Older packages are saved as used up — history only.
                                A package row whose amount is 2, 3… times the package price counts as that many months.</p>
                        </div>
                    </div>
                    <div class="di-existing" data-di-existing hidden>
                        <span class="jc-label" id="diExistingLabel">When a member is already in the system</span>
                        <div class="jc-pills am-seg" role="radiogroup" aria-labelledby="diExistingLabel">
                            <label class="jc-pill"><input type="radio" name="di_existing" value="skip" checked>Skip them</label>
                            <label class="jc-pill"><input type="radio" name="di_existing" value="update">Update their details</label>
                        </div>
                        <p class="jc-help">Update only fills in what your file has — it never blanks a field, and never changes plans, status or payments.</p>
                    </div>
                </div>

                <!-- 4 · Review -->
                <div class="di-panel" data-di-panel="review" hidden>
                    <div class="di-panel-head">
                        <h3 class="di-panel-title">Review — nothing is saved yet</h3>
                        <p class="di-panel-sub" data-di-review-sub></p>
                    </div>
                    <div class="jc-stat-grid di-stats" data-di-stats></div>
                    <div class="di-existing" data-di-existing-review hidden>
                        <span class="jc-label" id="diExistingLabel2">Members already in the system</span>
                        <div class="jc-pills am-seg" role="radiogroup" aria-labelledby="diExistingLabel2">
                            <label class="jc-pill"><input type="radio" name="di_existing2" value="skip">Skip them</label>
                            <label class="jc-pill"><input type="radio" name="di_existing2" value="update">Update their details</label>
                        </div>
                    </div>
                    <?php /* Built by renderReview(): a fresh toolbar + client table per check, so jc-ui.js
                             initialises a complete table (and its search box) every time */ ?>
                    <div class="jc-card jc-table-card di-preview" data-di-preview></div>
                </div>

                <!-- 5 · Import -->
                <div class="di-panel" data-di-panel="run" hidden>
                    <div class="di-run" data-di-running>
                        <span class="jc-spinner di-run-spin" aria-hidden="true"></span>
                        <h3 class="di-panel-title" data-di-run-title>Importing…</h3>
                        <p class="di-panel-sub" data-di-run-sub>Keep this page open until it finishes.</p>
                        <div class="jc-progress di-run-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span data-di-run-bar></span></div>
                        <button type="button" class="jc-btn jc-btn--secondary" data-di-resume hidden><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Resume</button>
                    </div>
                    <div class="di-result" data-di-result hidden></div>
                </div>
            </div>

            <div class="jc-card-footer di-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-di-back hidden><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back</button>
                <span class="di-footer-note" data-di-note></span>
                <button type="button" class="jc-btn jc-btn--ghost" data-di-restart hidden>Start over</button>
                <button type="button" class="jc-btn jc-btn--primary" data-di-next disabled>Next<i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
            </div>
        </div>
    </section>

    <!-- ══ Import History ══ -->
    <section class="jc-stack" id="history-tab" role="tabpanel" aria-labelledby="di-tab-history" <?= $activeTab === 'history' ? '' : 'hidden' ?>>
        <div class="jc-card jc-table-card">
            <?php
            $hFilters = '<select class="jc-select" data-jc-filter="type" aria-label="Type"><option value="">All types</option>';
            foreach ($types as $k => $t) $hFilters .= '<option value="' . $k . '">' . jcE($t['label']) . '</option>';
            $hFilters .= '</select><select class="jc-select" data-jc-filter="state" aria-label="Status"><option value="">All statuses</option>';
            foreach ($stateBadge as $k => [, $label]) $hFilters .= '<option value="' . $k . '">' . $label . '</option>';
            $hFilters .= '</select>';
            echo jcTableToolbar(['title' => 'Import history', 'count' => count($batches), 'noun' => 'import', 'placeholder' => 'Search file or name…', 'filters' => $hFilters]);
            ?>
            <div class="jc-table-wrap">
                <table class="jc-table jc-table--fixed" data-jc-table id="diHistoryTable" data-per-page="10" style="--jc-table-min: 860px"
                       data-empty-title="No imports yet" data-empty-text="Imports you run on the Data Import tab are listed here." data-empty-icon="fa-file-import">
                    <thead><tr>
                        <th class="jc-num" style="width:56px">#</th><th style="width:15%">Type</th><th style="width:30%">File</th><th style="width:28%">Result</th>
                        <th data-priority="mid" style="width:16%">Ran by</th><th style="width:18%">When</th><th style="width:110px">Status</th>
                        <th class="jc-col-actions jc-col-actions--2"><span class="jc-sr-only">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($batches as $b): $st = jcImportBatchState($b); [$v, $lbl] = $stateBadge[$st]; ?>
                        <tr data-type="<?= jcE($b['import_type']) ?>" data-state="<?= $st ?>" data-batch="<?= (int)$b['batch_id'] ?>">
                            <td class="jc-num" data-sort="<?= (int)$b['batch_id'] ?>"><?= (int)$b['batch_id'] ?></td>
                            <td><div class="jc-cell-name"><?= jcE($types[$b['import_type']]['label']) ?></div></td>
                            <td><div class="jc-cell-text"><div class="jc-truncate" title="<?= jcE($b['file_name']) ?>"><?= jcE($b['file_name']) ?></div>
                                <div class="jc-cell-sub"><?= number_format((int)$b['total_rows']) ?> rows · <?= jcE(number_format(max(1, ceil((int)$b['file_size'] / 1024)))) ?> KB</div></div></td>
                            <td><span class="jc-truncate" title="<?= jcE($resultText($b)) ?>"><?= jcE($resultText($b)) ?></span></td>
                            <td data-priority="mid"><span class="jc-truncate"><?= jcE(trim(html_entity_decode((string)$b['ran_by'], ENT_QUOTES, 'UTF-8')) ?: '—') ?></span></td>
                            <td class="jc-nowrap" data-sort="<?= jcE($b['started_at']) ?>"><?= jcE(jcDateTime($b['started_at'])) ?></td>
                            <td><?= jcStatusBadge($v, $lbl) ?></td>
                            <td class="jc-col-actions"><div class="jc-row-actions">
                                <?= jcIconBtn('fa-eye', 'View details', 'data-di-view="' . (int)$b['batch_id'] . '"') ?>
                                <?php if (in_array($st, ['completed', 'interrupted'], true)): ?>
                                <?= jcIconBtn('fa-rotate-left', 'Undo batch', 'data-di-undo="' . (int)$b['batch_id'] . '"') ?>
                                <?php endif; ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <p class="jc-page-sub">Undo removes everything a batch added and puts back what it updated. A members batch can only be undone after the payments, attendance or trainer imports that use those members, and before the members start using their accounts.</p>
    </section>
</div>

<!-- Batch details (Import History) -->
<div class="modal fade" id="diBatchModal" tabindex="-1" aria-hidden="true" aria-labelledby="diBatchTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="diBatchTitle">Import</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="jc-modal-body" id="diBatchBody"></div>
            <div class="jc-modal-footer">
                <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Close</button>
                <a class="jc-btn jc-btn--secondary" id="diBatchSkipped" href="#" hidden><i class="fa-solid fa-download" aria-hidden="true"></i>Skipped rows</a>
                <button type="button" class="jc-btn jc-btn--danger" id="diBatchUndo" hidden><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Undo batch</button>
            </div>
        </div>
    </div>
</div>

<script>
// One IIFE: the SPA re-runs this script on every visit (no top-level let/const or window globals).
(function () {
    var page = document.getElementById('diPage');
    if (!page) return;
    var API = page.getAttribute('data-api'), CSRF = page.getAttribute('data-csrf');
    var MAX_BYTES = parseInt(page.getAttribute('data-max-bytes'), 10) || 5242880;
    var TYPES = <?= json_encode(array_map(fn($t) => ['label' => $t['label'], 'noun' => $t['noun'], 'no' => $t['no']], $types)) ?>;
    var ORDER = ['members', 'payments', 'attendance', 'assignments'];
    var STEPS = ['type', 'upload', 'map', 'review', 'run'];
    var esc = window.jcEsc;
    var $ = function (sel, root) { return (root || page).querySelector(sel); };
    var $$ = function (sel, root) { return Array.prototype.slice.call((root || page).querySelectorAll(sel)); };
    var S = { step: 'type', type: null, token: null, upload: null, map: [], existing: 'skip', review: null, batchId: null, running: false,
              tx: null, txmap: {}, txTouched: {}, txSeq: 0, txLoading: false, ptDays: 60 };   // tx*: sales records' transaction matching

    function plural(n, one, many) { return Number(n).toLocaleString('en-US') + ' ' + (n === 1 ? one : many); }
    function nouns(type) { var n = TYPES[type].noun; return n === 'check-in' ? 'check-ins' : n + 's'; }
    function post(data) {
        var fd = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData)) Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        fd.append('csrf_token', CSRF);
        return fetch(API, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { success: false, message: 'Unexpected server response (' + r.status + ').' }; })
                .then(function (j) { j._status = r.status; return j; }); });
    }

    /* ── Tabs ── */
    function showTab(tab) {
        $$('.jc-tabbar-item[data-tab]').forEach(function (b) {
            var on = b.getAttribute('data-tab') === tab;
            b.classList.toggle('is-active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            var panel = document.getElementById(b.getAttribute('data-tab') + '-tab');
            if (panel) panel.hidden = !on;
        });
    }
    $$('.jc-tabbar-item[data-tab]').forEach(function (b) { b.addEventListener('click', function () { showTab(this.getAttribute('data-tab')); }); });

    /* ── Wizard frame ── */
    var btnBack = $('[data-di-back]'), btnNext = $('[data-di-next]'), btnRestart = $('[data-di-restart]'), note = $('[data-di-note]');
    function setNext(label, icon, enabled) {
        btnNext.innerHTML = esc(label) + (icon ? '<i class="fa-solid ' + icon + '" aria-hidden="true"></i>' : '');
        btnNext.disabled = !enabled;
    }
    function go(step) {
        S.step = step;
        var at = STEPS.indexOf(step);
        $$('[data-di-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-di-panel') !== step; });
        $$('[data-di-step]').forEach(function (li, i) {
            li.classList.toggle('is-active', i === at);
            li.classList.toggle('is-done', i < at);
            if (i === at) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
        });
        btnBack.hidden = step === 'type' || step === 'run';
        btnRestart.hidden = step === 'type' || step === 'run';
        note.textContent = '';
        if (step === 'type')   setNext('Next', 'fa-arrow-right', !!S.type);
        if (step === 'upload') setNext('Next', 'fa-arrow-right', false);
        if (step === 'map')    { setNext('Check rows', 'fa-list-check', true); updateRequired(); }
        if (step === 'review') updateReviewButton();
        btnNext.hidden = step === 'run';
        $('.di-footer').hidden = step === 'run';
        var card = $('.di-card');
        if (card && card.getBoundingClientRect().top < 0) card.scrollIntoView({ behavior: 'instant', block: 'start' });
    }
    function cancelUpload() {
        if (S.token) post({ action: 'cancel', token: S.token }).catch(function () {});
        S.token = null; S.upload = null; S.review = null; S.tx = null; S.txSeq++;   // the transaction choices (txmap) stay for a fixed re-upload
    }
    function restart() {
        cancelUpload();
        var f = document.getElementById('diFile'); if (f) f.value = '';
        $('[data-di-chip]').hidden = true;
        go(S.type ? 'upload' : 'type');
    }
    btnRestart.addEventListener('click', function () {
        jcConfirm({ title: 'Start over?', text: 'The uploaded file and your column choices are cleared. Nothing was imported.', confirmText: 'Start over' })
            .then(function (ok) { if (ok) { restart(); go('type'); } });
    });
    btnBack.addEventListener('click', function () {
        if (S.step === 'upload') go('type');
        else if (S.step === 'map') { cancelUpload(); $('[data-di-chip]').hidden = true; go('upload'); }
        else if (S.step === 'review') go('map');
    });
    btnNext.addEventListener('click', function () {
        if (S.step === 'type' && S.type) go('upload');
        else if (S.step === 'map') validate();
        else if (S.step === 'review') confirmImport();
    });

    /* ── 1 · Type ── */
    $$('input[name="di_type"]').forEach(function (r) {
        r.addEventListener('change', function () {
            S.type = this.value;
            cancelUpload();
            S.txmap = {}; S.txTouched = {};
            var tpl = $('[data-di-template]'); tpl.hidden = false;
            $$('[data-di-tpl]').forEach(function (a) { a.href = API + '?action=template&type=' + encodeURIComponent(S.type) + '&format=' + a.getAttribute('data-di-tpl'); });
            $$('[data-di-type-label]').forEach(function (s) { s.textContent = TYPES[S.type].label.toLowerCase(); });
            setNext('Next', 'fa-arrow-right', true);
        });
    });

    /* ── 2 · Upload ── */
    var fileInput = document.getElementById('diFile'), drop = $('[data-di-drop]');
    function fmtSize(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
    function upload(file) {
        if (!file || S.running) return;
        var ext = (file.name.split('.').pop() || '').toLowerCase();
        if (ext === 'xls') { jcAlert({ title: 'Save it as .xlsx first', text: 'Old .xls workbooks aren’t supported. In Excel use File › Save As › Excel Workbook (.xlsx) or CSV.', variant: 'warning' }); return; }
        if (ext !== 'xlsx' && ext !== 'csv') { jcAlert({ title: 'Unsupported file', text: 'Upload an Excel .xlsx or a .csv file.', variant: 'warning' }); return; }
        if (file.size > MAX_BYTES) { jcAlert({ title: 'File too large', text: 'The limit is ' + fmtSize(MAX_BYTES) + '. Split it into smaller files.', variant: 'warning' }); return; }
        cancelUpload();
        var seq = S.uploadSeq = (S.uploadSeq || 0) + 1;   // a newer upload supersedes this one
        var chip = $('[data-di-chip]'), bar = $('[data-di-chip-bar]');
        chip.hidden = false;
        $('[data-di-chip-name]').textContent = file.name;
        $('[data-di-chip-sub]').textContent = fmtSize(file.size) + ' · uploading…';
        bar.style.width = '0%'; bar.className = '';
        var fd = new FormData();
        fd.append('action', 'upload'); fd.append('type', S.type); fd.append('csrf_token', CSRF); fd.append('file', file);
        var xhr = new XMLHttpRequest();
        xhr.open('POST', API);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = function (e) { if (e.lengthComputable) bar.style.width = Math.round(e.loaded / e.total * 90) + '%'; };
        xhr.onload = function () {
            var res = null; try { res = JSON.parse(xhr.responseText); } catch (e) {}
            if (xhr.status === 401) { if (window.jcSessionExpired) jcSessionExpired('../login.php'); return; }
            if (seq !== S.uploadSeq) {   // another file was chosen meanwhile: drop this upload on the server too
                if (res && res.token) post({ action: 'cancel', token: res.token }).catch(function () {});
                return;
            }
            if (!res || !res.success) {
                bar.className = 'is-warning'; bar.style.width = '100%';
                $('[data-di-chip-sub]').textContent = fmtSize(file.size) + ' · not uploaded';
                jcAlert({ title: 'We couldn’t use this file', text: (res && res.message) || 'The upload failed. Try again.', variant: 'warning' });
                fileInput.value = '';
                return;
            }
            bar.className = 'is-success'; bar.style.width = '100%';
            $('[data-di-chip-sub]').textContent = fmtSize(file.size) + ' · ' + plural(res.total, 'row', 'rows') + (res.sheet ? ' · sheet “' + res.sheet + '”' : '');
            S.token = res.token; S.upload = res; S.map = res.map.slice();
            renderMap();
            go('map');
        };
        xhr.onerror = function () { bar.className = 'is-warning'; $('[data-di-chip-sub]').textContent = 'Connection error'; jcToast('Connection error. Try again.', 'error'); };
        xhr.send(fd);
    }
    fileInput.addEventListener('change', function () { upload(this.files[0]); });
    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files[0]) upload(e.dataTransfer.files[0]); });
    drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileInput.click(); } });
    drop.tabIndex = 0;

    /* ── 3 · Match columns ── */
    function reqGroups() {
        var f = {}; (S.upload ? S.upload.fields : []).forEach(function (x) { f[x.key] = x; });
        var has = function (k) { return S.map.indexOf(k) !== -1; };
        var groups = [];
        if (S.type === 'members' || S.type === 'sales') {
            groups.push({ label: 'Name (first + last, or full name)', ok: has('full_name') || (has('first_name') && has('last_name')) });
        } else {
            groups.push({ label: 'Member (code, email or mobile)', ok: has('member_code') || has('member_email') || has('member_phone') });
        }
        Object.keys(f).forEach(function (k) { if (f[k].req === true) groups.push({ label: f[k].label, ok: has(k) }); });
        if (S.type === 'sales' && has('transaction')) {
            var vals = S.tx && S.tx.values ? S.tx.values : [];
            var open = vals.filter(function (v) { return !txOk(S.txmap[v.key]); }).length;
            groups.push({ label: S.txLoading ? 'Transaction types (reading…)' : 'Transaction types' + (open ? ' (' + open + ' to choose)' : ''),
                          ok: !S.txLoading && !!(S.tx && S.tx.values && S.tx.values.length) && !open });
        }
        return groups;
    }
    function updateRequired() {
        if (!S.upload) return;
        var g = reqGroups(), allOk = g.every(function (x) { return x.ok; });
        $('[data-di-required]').innerHTML = '<span class="di-required-label">Required</span>' + g.map(function (x) {
            return '<span class="di-req' + (x.ok ? ' is-ok' : '') + '"><i class="fa-' + (x.ok ? 'solid fa-circle-check' : 'regular fa-circle') + '" aria-hidden="true"></i>' + esc(x.label) + '</span>';
        }).join('');
        if (S.step === 'map') { btnNext.disabled = !allOk; note.textContent = allOk ? '' : 'Match the required fields to continue.'; }
    }
    function renderMap() {
        var u = S.upload, fields = u.fields;
        var mapped = S.map.filter(Boolean).length;
        $('[data-di-map-sub]').textContent = 'We matched ' + mapped + ' of ' + u.headers.length + ' columns automatically. Check each one — choose “Don’t import” for columns you don’t need.';
        var opts = function (sel) {
            var req = [], opt = [], parq = [];
            fields.forEach(function (f) {
                var o = '<option value="' + esc(f.key) + '"' + (f.key === sel ? ' selected' : '') + '>' + esc(f.label) + (f.req === true ? ' *' : '') + '</option>';
                if (/^parq_/.test(f.key)) parq.push(o); else if (f.req) req.push(o); else opt.push(o);
            });
            return '<option value="">Don’t import</option><optgroup label="Required">' + req.join('') + '</optgroup><optgroup label="Optional">' + opt.join('') + '</optgroup>'
                 + (parq.length ? '<optgroup label="Health declaration (PARQ)">' + parq.join('') + '</optgroup>' : '');
        };
        $('[data-di-map-rows]').innerHTML = u.headers.map(function (h, i) {
            var samples = (u.samples[i] || []);
            return '<tr><td><div class="jc-cell-name">' + esc(h) + '</div><div class="jc-cell-sub">Column ' + colLetter(i) + '</div></td>'
                 + '<td><div class="di-samples">' + (samples.length ? samples.map(function (s) { return '<span>' + esc(s) + '</span>'; }).join('') : '<span class="jc-text-muted">Empty</span>') + '</div></td>'
                 + '<td><select class="jc-select di-map-select" data-col="' + i + '" aria-label="Import ' + esc(h) + ' as">' + opts(S.map[i]) + '</select>'
                 + '<p class="jc-help di-map-help" data-help="' + i + '"></p></td></tr>';
        }).join('');
        $$('.di-map-select').forEach(function (s) { s.addEventListener('change', onMapChange); showHelp(s); });
        var ex = $('[data-di-existing]'); ex.hidden = S.type !== 'members';
        $('[data-di-txmap]').hidden = S.type !== 'sales';
        if (S.type === 'sales') loadTx();
        updateRequired();
    }
    function colLetter(i) { var s = ''; i++; while (i > 0) { var m = (i - 1) % 26; s = String.fromCharCode(65 + m) + s; i = Math.floor((i - 1) / 26); } return s; }
    function showHelp(sel) {
        var f = null; (S.upload.fields || []).forEach(function (x) { if (x.key === sel.value) f = x; });
        var p = $('[data-help="' + sel.getAttribute('data-col') + '"]');
        var header = S.upload.headers[parseInt(sel.getAttribute('data-col'), 10)] || '';
        if (p) p.textContent = f ? (f.format || '')
            : (S.type === 'members' && /status/i.test(header) ? 'Not imported — each member’s status comes from their payments.' : '');
        sel.classList.toggle('is-unmapped', !sel.value);
    }
    function onMapChange() {
        var col = parseInt(this.getAttribute('data-col'), 10), v = this.value, before = S.map[col];
        if (v) S.map.forEach(function (k, i) {
            if (k === v && i !== col) {
                S.map[i] = '';
                var other = $('.di-map-select[data-col="' + i + '"]');
                if (other) { other.value = ''; showHelp(other); jcToast('“' + S.upload.headers[i] + '” is no longer imported — each field can come from one column.', 'info'); }
            }
        });
        S.map[col] = v;
        showHelp(this);
        // sales records: the transaction values (and their amounts) come from these two columns
        if (S.type === 'sales' && ['transaction', 'amount'].some(function (k) { return k === v || k === before; })) loadTx();
        updateRequired();
    }
    $$('input[name="di_existing"]').forEach(function (r) { r.addEventListener('change', function () { S.existing = this.value; }); });

    /* ── 3b · Sales records: match transaction types ── */
    function txOk(m) {
        if (!m) return false;
        if (m.kind === 'plan') return !!m.plan_id;
        if (m.kind === 'pt') return !!m.package_id || (m.sessions >= 1 && m.sessions <= 999);
        return m.kind === 'other' || m.kind === 'skip';
    }
    function peso(n) { return '₱' + Number(n || 0).toLocaleString('en-US', { maximumFractionDigits: 2 }); }
    function loadTx() {
        var col = S.map.indexOf('transaction');
        var seq = ++S.txSeq;
        if (col < 0 || !S.token) { S.tx = null; S.txLoading = false; renderTx(); updateRequired(); return; }
        S.txLoading = true;
        $('[data-di-txmap-rows]').innerHTML = '<tr><td colspan="3"><span class="jc-text-muted"><span class="jc-spinner" aria-hidden="true"></span> Reading the transactions…</span></td></tr>';
        updateRequired();
        var done = function (tx) {
            if (seq !== S.txSeq) return;   // a newer request (or upload) took over
            S.txLoading = false; S.tx = tx;
            (tx.values || []).forEach(function (v) {   // first guesses, but never over the BA's own choice
                if (!S.txmap[v.key] || !S.txTouched[v.key]) S.txmap[v.key] = { kind: v.guess.kind, plan_id: v.guess.plan_id, package_id: v.guess.package_id, sessions: v.guess.sessions, label: v.guess.label };
            });
            renderTx(); updateRequired();
        };
        post({ action: 'values', token: S.token, col: col, amount_col: S.map.indexOf('amount') })
            .then(function (res) { done(res.success ? res : { error: res.message || 'The transactions couldn’t be read.' }); })
            .catch(function () { done({ error: 'Connection error — choose the Transaction column again to retry.' }); });
    }
    function txRow(msg) { return '<tr><td colspan="3">' + msg + '</td></tr>'; }
    function renderTx() {
        var body = $('[data-di-txmap-rows]'), t = S.tx, sub = $('[data-di-txmap-sub]');
        sub.textContent = 'Choose what each transaction in your file is. We guessed from the names and amounts — check each one.';
        if (!t) body.innerHTML = txRow('<span class="jc-text-muted">Choose the Transaction column above first.</span>');
        else if (t.error) body.innerHTML = txRow('<span class="di-msg is-error"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>' + esc(t.error) + '</span>');
        else if (!t.values.length) body.innerHTML = txRow('<span class="jc-text-muted">The Transaction column is empty.</span>');
        else {
            sub.textContent = plural(t.values.length, 'different transaction', 'different transactions') + ' in your file. Choose what each one is — we guessed from the names and amounts, so check each one.';
            body.innerHTML = t.values.map(function (v, i) {
                var m = S.txmap[v.key] || {};
                return '<tr data-tx="' + i + '"><td><div class="jc-cell-name">' + esc(v.value) + '</div><div class="jc-cell-sub">' + plural(v.rows, 'row', 'rows') + (v.total ? ' · ' + peso(v.total) : '') + '</div></td>'
                     + '<td><select class="jc-select" data-tx-kind aria-label="Import “' + esc(v.value) + '” as">'
                     + t.kinds.map(function (k) { return '<option value="' + esc(k.value) + '"' + (k.value === m.kind ? ' selected' : '') + '>' + esc(k.label) + '</option>'; }).join('') + '</select></td>'
                     + '<td data-tx-which>' + txWhich(v, m) + '</td></tr>';
            }).join('');
        }
        txPtDays();
    }
    function txWhich(v, m) {
        var t = S.tx, name = esc(v.value);
        if (m.kind === 'plan') {
            var o = function (p) { return '<option value="' + p.id + '"' + (+m.plan_id === p.id ? ' selected' : '') + '>' + esc(p.name) + ' · ' + peso(p.price) + '</option>'; };
            var old = t.plans.filter(function (p) { return !p.active; });
            return '<select class="jc-select" data-tx-plan aria-label="Plan for “' + name + '”"><option value="">Choose a plan…</option>'
                 + t.plans.filter(function (p) { return p.active; }).map(o).join('')
                 + (old.length ? '<optgroup label="No longer sold">' + old.map(o).join('') + '</optgroup>' : '') + '</select>';
        }
        if (m.kind === 'pt') {
            var custom = !m.package_id;
            return '<div class="di-tx-pt"><select class="jc-select" data-tx-pkg aria-label="PT package for “' + name + '”">'
                 + t.packages.map(function (p) { return '<option value="' + p.id + '"' + (+m.package_id === p.id ? ' selected' : '') + '>' + esc(p.name) + ' · ' + peso(p.price) + (p.active ? '' : ' (no longer sold)') + '</option>'; }).join('')
                 + '<option value="custom"' + (custom ? ' selected' : '') + '>Another number of sessions…</option></select>'
                 + (custom ? '<label class="di-tx-sessions"><input type="number" class="jc-input" data-tx-sessions min="1" max="999" step="1" inputmode="numeric" value="' + (m.sessions || '') + '" aria-label="Sessions for “' + name + '”"><span>sessions</span></label>' : '')
                 + '</div>';
        }
        if (m.kind === 'other') {
            return '<input type="text" class="jc-input" data-tx-label maxlength="120" value="' + esc(m.label == null ? v.value : m.label) + '" placeholder="' + name + '" aria-label="Name for “' + name + '”">';
        }
        return '<span class="jc-text-muted">These rows aren’t imported.</span>';
    }
    function txPtDays() {
        var box = $('[data-di-ptdays-box]'), sel = $('[data-di-ptdays]');
        box.hidden = !(S.tx && S.tx.values && S.tx.values.some(function (v) { return (S.txmap[v.key] || {}).kind === 'pt'; }));
        if (S.tx && S.tx.pt_days && !sel.options.length) {
            sel.innerHTML = S.tx.pt_days.map(function (o) { return '<option value="' + o.value + '"' + (+o.value === S.ptDays ? ' selected' : '') + '>' + esc(o.label) + '</option>'; }).join('');
        }
    }
    function txFind(el) {
        var tr = el.closest('tr[data-tx]');
        if (!tr || !S.tx || !S.tx.values) return null;
        var v = S.tx.values[+tr.getAttribute('data-tx')];
        return v ? { tr: tr, v: v, m: S.txmap[v.key] || (S.txmap[v.key] = {}) } : null;
    }
    $('[data-di-txmap-rows]').addEventListener('change', function (e) {
        var x = txFind(e.target); if (!x) return;
        var m = x.m, v = x.v, el = e.target;
        S.txTouched[v.key] = true;
        if (el.matches('[data-tx-kind]')) {
            m.kind = el.value;
            if (m.kind === 'plan' && !m.plan_id) m.plan_id = v.guess.plan_id || null;
            if (m.kind === 'pt' && !m.package_id && !m.sessions) { m.package_id = v.guess.package_id || (S.tx.packages[0] ? S.tx.packages[0].id : null); m.sessions = v.guess.sessions || null; }
            if (m.kind === 'other' && m.label == null) m.label = v.guess.label || v.value;
            x.tr.querySelector('[data-tx-which]').innerHTML = txWhich(v, m);
            txPtDays();
        } else if (el.matches('[data-tx-plan]')) {
            m.plan_id = parseInt(el.value, 10) || null;
        } else if (el.matches('[data-tx-pkg]')) {
            m.package_id = el.value === 'custom' ? null : parseInt(el.value, 10);
            x.tr.querySelector('[data-tx-which]').innerHTML = txWhich(v, m);
            var n = x.tr.querySelector('[data-tx-sessions]'); if (n) n.focus();
        }
        updateRequired();
    });
    $('[data-di-txmap-rows]').addEventListener('input', function (e) {
        var x = txFind(e.target); if (!x) return;
        S.txTouched[x.v.key] = true;
        if (e.target.matches('[data-tx-sessions]')) x.m.sessions = parseInt(e.target.value, 10) || null;
        if (e.target.matches('[data-tx-label]')) x.m.label = e.target.value;
        updateRequired();
    });
    $('[data-di-ptdays]').addEventListener('change', function () { S.ptDays = parseInt(this.value, 10); });
    function txPayload() {
        var out = {};
        (S.tx && S.tx.values ? S.tx.values : []).forEach(function (v) {
            var m = S.txmap[v.key]; if (!m) return;
            out[v.key] = { kind: m.kind, plan_id: m.plan_id || null, package_id: m.package_id || null, sessions: m.sessions || null,
                           label: m.kind === 'other' ? (String(m.label || '').trim() || v.value) : null };
        });
        return out;
    }

    function validate() {
        jcBtnLoading(btnNext, true);
        note.textContent = 'Checking every row…';
        var data = { action: 'validate', token: S.token, map: JSON.stringify(S.map), existing: S.existing };
        if (S.type === 'sales') { data.txmap = JSON.stringify(txPayload()); data.pt_days = S.ptDays; }
        post(data)
            .then(function (res) {
                jcBtnLoading(btnNext, false);
                note.textContent = '';
                if (!res.success) {
                    if (res._status === 410) { jcAlert({ title: 'Upload expired', text: res.message, variant: 'warning' }); restart(); return; }
                    jcAlert({ title: 'Check the column matches', text: res.message, variant: 'warning' });
                    return;
                }
                S.review = res;
                renderReview();
                go('review');
            })
            .catch(function () { jcBtnLoading(btnNext, false); note.textContent = ''; jcToast('Connection error. Try again.', 'error'); });
    }

    /* ── 4 · Review ── */
    function stat(icon, label, value, variant, filter, sub) {
        return '<a href="#" class="jc-stat' + (variant ? ' jc-stat--' + variant : '') + '" data-di-filter="' + filter + '">'
             + '<div class="jc-stat-top"><span class="jc-stat-icon"><i class="fa-solid ' + icon + '" aria-hidden="true"></i></span><span class="jc-stat-label">' + esc(label) + '</span></div>'
             + '<div class="jc-stat-value">' + Number(value).toLocaleString('en-US') + '</div>'
             + (sub ? '<div class="jc-stat-foot"><span>' + esc(sub) + '</span></div>' : '') + '</a>';
    }
    function willText(s) {
        var t = S.type, parts = [];
        if (s.insert) parts.push(plural(s.insert, 'new ' + TYPES[t].noun, 'new ' + nouns(t)) + ' will be added');
        if (s.update) parts.push(plural(s.update, t === 'assignments' ? 'member gets' : 'member is', t === 'assignments' ? 'members get' : 'members are') + (t === 'assignments' ? ' a trainer' : ' updated'));
        if (s.unchanged) parts.push(plural(s.unchanged, 'row has', 'rows have') + ' nothing new');
        if (s.skip) parts.push(t === 'sales' ? plural(s.skip, 'row is', 'rows are') + ' left out (set to Don’t import)'
                                             : plural(s.skip, 'member is', 'members are') + ' skipped (already in the system)');
        if (s.error) parts.push(plural(s.error, 'row with errors is', 'rows with errors are') + ' skipped');
        return parts.length ? parts.join(', ') + '.' : 'Nothing to import.';
    }
    function renderReview() {
        var r = S.review, s = r.summary;
        $('[data-di-review-sub]').textContent = willText(s);
        $('[data-di-stats]').innerHTML =
            stat('fa-table-list', 'Rows in file', s.total, 'neutral', '', S.upload.file) +
            stat('fa-circle-check', 'Valid', s.valid, 'success', 'valid', 'Ready to import') +
            stat('fa-triangle-exclamation', 'Warnings', s.warning, s.warning ? 'warning' : 'neutral', 'warning', 'Imported — check the notes') +
            stat('fa-circle-xmark', 'Errors', s.error, s.error ? 'brand' : 'neutral', 'error', s.error ? 'Skipped — fix and re-upload' : 'None');
        var ex2 = $('[data-di-existing-review]');
        ex2.hidden = !(S.type === 'members' && (s.skip || s.update || s.unchanged));
        $$('input[name="di_existing2"]').forEach(function (x) { x.checked = x.value === S.existing; });
        var cols = r.columns, keys = Object.keys(cols);
        var errUrl = function (f) { return esc(API + '?action=errors&token=' + encodeURIComponent(S.token) + '&format=' + f); };
        // short values get a fixed width; names, plans and periods share the rest and wrap to two lines
        var SHORT = { date: 104, amount: 116, method: S.type === 'sales' ? 96 : 112, 'in': 88, out: 88, join: 104, since: 104, phone: 116, parq: 88, receipt: 108 };
        var head = '<tr><th class="jc-num" style="width:56px">Row</th><th style="width:104px">Status</th>'
            + keys.map(function (k) { return '<th' + (SHORT[k] ? ' style="width:' + SHORT[k] + 'px"' : '') + '>' + esc(cols[k]) + '</th>'; }).join('') + '<th style="width:28%">Notes</th></tr>';
        var badge = { valid: ['success', 'Valid'], warning: ['warning', 'Warning'], error: ['danger', 'Error'] };
        var act = { insert: 'New', update: S.type === 'assignments' ? 'Assign' : 'Update', skip: 'Skip', unchanged: 'No change' };
        var rowsHtml = r.rows.map(function (x) {
            var msgs = x.errors.map(function (m) { return '<li class="di-msg is-error"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>' + esc(m) + '</li>'; })
                .concat(x.warnings.map(function (m) { return '<li class="di-msg is-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>' + esc(m) + '</li>'; }))
                .concat((x.notes || []).map(function (m) { return '<li class="di-msg is-info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>' + esc(m) + '</li>'; }));
            var b = badge[x.status];
            return '<tr data-status="' + x.status + '"><td class="jc-num" data-sort="' + x.row + '">' + x.row + '</td>'
                 + '<td><div class="jc-cell-text"><div><span class="jc-badge jc-badge--' + b[0] + '">' + b[1] + '</span></div>'
                 + (x.action ? '<div class="jc-cell-sub">' + esc(act[x.action] || '') + '</div>' : '') + '</div></td>'
                 + keys.map(function (k) {
                       var v = x.show[k] == null ? '' : String(x.show[k]);
                       // a split full name: show what it was read from, when that reads differently
                       var extra = (k === 'name' && x.show.split && x.show.split.replace(/\s+/g, ' ').trim() !== v) ? '<div class="jc-cell-sub" title="Split from the full name">from “' + esc(x.show.split) + '”</div>' : '';
                       return '<td class="di-k-' + esc(k) + '"><div class="di-cell" title="' + esc(v) + '">' + (v ? esc(v) : '<span class="jc-text-muted">—</span>') + '</div>' + extra + '</td>';
                   }).join('')
                 + '<td>' + (msgs.length ? '<ul class="di-msgs">' + msgs.join('') + '</ul>' : '<span class="jc-text-muted">—</span>') + '</td></tr>';
        }).join('');
        // same markup as PHP jcTableToolbar() (client mode)
        var opt = function (v, label) { return '<option value="' + v + '"' + ((s.error ? 'error' : '') === v ? ' selected' : '') + '>' + label + '</option>'; };
        $('[data-di-preview]').innerHTML =
            '<div class="jc-table-toolbar"><div class="jc-table-heading"><h3 class="jc-table-title">Rows</h3><span class="jc-table-count" data-jc-count data-noun="row" data-nouns="rows">'
          + plural(r.rows.length, 'row', 'rows') + '</span></div><div class="jc-table-tools">'
          + '<label class="jc-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-jc-search placeholder="Search rows…" aria-label="Search rows" autocomplete="off">'
          + '<button type="button" class="jc-search-clear" aria-label="Clear search" hidden><i class="fa-solid fa-xmark"></i></button></label>'
          + '<div class="jc-table-filters"><select class="jc-select" data-jc-filter="status" aria-label="Show">' + opt('', 'All rows') + opt('valid', 'Valid') + opt('warning', 'Warnings') + opt('error', 'Errors') + '</select>'
          + (s.error ? '<a class="jc-btn jc-btn--secondary" href="' + errUrl('xlsx') + '"><i class="fa-solid fa-download" aria-hidden="true"></i>Error rows (.xlsx)</a>'
                     + '<a class="jc-btn jc-btn--secondary" href="' + errUrl('csv') + '">.csv</a>' : '')
          + '</div></div></div>'
          + '<div class="jc-table-wrap"><table class="jc-table di-preview-table" id="diPreviewTable" data-jc-table data-per-page="10" data-empty-title="No rows" data-empty-text="Nothing matches this filter." data-empty-icon="fa-table-list">'
          + '<thead>' + head + '</thead><tbody>' + rowsHtml + '</tbody></table></div>';
        jcTableRefresh('diPreviewTable');
    }
    page.addEventListener('click', function (e) {
        var t = e.target.closest('[data-di-filter]');
        if (!t) return;
        e.preventDefault();
        var f = page.querySelector('.di-preview [data-jc-filter="status"]');
        if (f) { f.value = t.getAttribute('data-di-filter'); f.dispatchEvent(new Event('change')); }
    });
    $$('input[name="di_existing2"]').forEach(function (r) {
        r.addEventListener('change', function () {
            S.existing = this.value;
            $$('input[name="di_existing"]').forEach(function (x) { x.checked = x.value === S.existing; });
            validate();
        });
    });
    function importable() { var s = S.review ? S.review.summary : {}; return (s.insert || 0) + (s.update || 0); }
    function updateReviewButton() {
        var n = importable(), s = S.review.summary;
        setNext(n ? 'Import ' + plural(n, 'row', 'rows') : 'Nothing to import', 'fa-file-import', n > 0);
        note.textContent = n ? '' : (s.error ? 'Fix the errors in your file and upload it again.' : '');
    }

    /* ── 5 · Import ── */
    function confirmImport() {
        var s = S.review.summary, t = S.type;
        var html = '<p>' + esc(willText(s)) + '</p><ul class="jc-list">'
            + '<li>Nothing is emailed or sent to anyone.</li>'
            + (t === 'members' ? '<li>Each new member gets a temporary password (print the login slips next) and finishes their registration on first sign-in.</li>' : '')
            + (t === 'payments' ? '<li>Each migrated member’s dates and status are worked out from these payments.</li>' : '')
            + (t === 'sales' ? '<li>People who aren’t members yet are added once each, with a temporary password (print the login slips next).</li>'
                             + '<li>Membership sales set the dates of members who came in through an import; members who registered in the app keep theirs.</li>' : '')
            + '<li>You can undo the whole batch later from Import History.</li></ul>';
        jcConfirm({ title: 'Import ' + plural(importable(), 'row', 'rows') + '?', html: html, confirmText: 'Import', icon: 'fa-file-import', variant: 'info' })
            .then(function (ok) { if (ok) run(); });
    }
    function onLeave(e) { if (S.running) { e.preventDefault(); e.returnValue = ''; } }
    function setProgress(done, total) {
        var pct = total ? Math.round(done / total * 100) : 0;
        var bar = $('[data-di-run-bar]'); if (bar) bar.style.width = pct + '%';
        var pb = $('.di-run-bar'); if (pb) pb.setAttribute('aria-valuenow', pct);
        var sub = $('[data-di-run-sub]'); if (sub) sub.textContent = Number(done).toLocaleString('en-US') + ' of ' + plural(total, 'row', 'rows') + ' · keep this page open until it finishes.';
    }
    function run() {
        go('run');
        S.running = true;
        window.addEventListener('beforeunload', onLeave);
        $('[data-di-running]').hidden = false; $('[data-di-result]').hidden = true; $('[data-di-resume]').hidden = true;
        $('[data-di-run-title]').textContent = 'Importing ' + nouns(S.type) + '…';
        setProgress(0, importable());
        post({ action: 'start', token: S.token }).then(function (res) {
            if (!res.success) return stop(res.message || 'The import could not start.', false);
            S.batchId = res.batch_id; S.total = res.total;
            setProgress(0, res.total);
            next(0);
        }).catch(function () { stop('Connection error — the import didn’t start.', false); });
    }
    function next(retries) {
        post({ action: 'chunk', token: S.token, batch_id: S.batchId }).then(function (res) {
            if (!res.success) {
                if (res._status === 409 && retries < 20) { setTimeout(function () { next(retries + 1); }, 1500); return; }
                return stop(res.message, !!res.failed);
            }
            setProgress(res.processed, res.total);
            if (res.done) finish(); else next(0);
        }).catch(function () {
            if (retries < 3) { setTimeout(function () { next(retries + 1); }, 2000); return; }
            S.running = false;
            window.removeEventListener('beforeunload', onLeave);
            $('[data-di-run-title]').textContent = 'Connection lost';
            $('[data-di-run-sub]').textContent = 'The import paused. Resume to continue where it stopped — rows already imported aren’t imported twice.';
            $('[data-di-resume]').hidden = false;
        });
    }
    $('[data-di-resume]').addEventListener('click', function () {
        this.hidden = true; S.running = true; window.addEventListener('beforeunload', onLeave);
        $('[data-di-run-title]').textContent = 'Importing ' + nouns(S.type) + '…';
        next(0);
    });
    function finish() {
        post({ action: 'finish', token: S.token, batch_id: S.batchId }).then(function (res) {
            S.running = false;
            window.removeEventListener('beforeunload', onLeave);
            if (!res.success) return stop(res.message, false);
            S.token = null;
            showResult(res);
        }).catch(function () { stop('Connection error while finishing. Check Import History.', false); });
    }
    function stop(msg, rolledBack) {
        S.running = false;
        window.removeEventListener('beforeunload', onLeave);
        $('[data-di-running]').hidden = true;
        var box = $('[data-di-result]'); box.hidden = false;
        box.innerHTML = '<div class="di-result-icon is-error"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i></div>'
            + '<h3 class="di-panel-title">' + (rolledBack ? 'Import stopped — nothing was kept' : 'The import didn’t finish') + '</h3>'
            + '<p class="di-panel-sub">' + esc(msg || 'Something went wrong.') + '</p>'
            + '<div class="di-result-actions"><button type="button" class="jc-btn jc-btn--primary" data-di-again><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Start again</button>'
            + '<button type="button" class="jc-btn jc-btn--secondary" data-di-history>Open Import History</button></div>';
        S.token = null;
    }
    function showResult(res) {
        var b = res.batch, t = S.type;
        $('[data-di-running]').hidden = true;
        var box = $('[data-di-result]'); box.hidden = false;
        var at = ORDER.indexOf(t), nextType = at > -1 ? ORDER[at + 1] : null;   // sales records stand alone: no "next"
        var facts = [['Added', b.inserted], [t === 'assignments' ? 'Assigned' : 'Updated', b.updated], ['No change', b.unchanged], ['Skipped', b.skipped]];
        facts = facts.filter(function (f) { return f[1] > 0; });
        if (!facts.length) facts = [['Added', 0]];
        facts = facts
            .map(function (f) { return '<div><dt>' + esc(f[0]) + '</dt><dd>' + Number(f[1]).toLocaleString('en-US') + '</dd></div>'; }).join('');
        var slips = ((t === 'members' || t === 'sales') && res.has_slips)
            ? '<div class="jc-alert jc-alert--warning di-slips"><i class="fa-solid fa-key" aria-hidden="true"></i><div><strong>Print the login slips now.</strong> Each new member signs in with a temporary password. The slips are only kept until you sign out.'
              + '<div class="di-result-actions"><a class="jc-btn jc-btn--primary jc-btn--sm" target="_blank" rel="noopener" href="' + API + '?action=slips&format=print&batch=' + b.id + '"><i class="fa-solid fa-print" aria-hidden="true"></i>Print login slips</a>'
              + '<a class="jc-btn jc-btn--secondary jc-btn--sm" href="' + API + '?action=slips&format=csv&batch=' + b.id + '"><i class="fa-solid fa-download" aria-hidden="true"></i>Download (.csv)</a></div></div></div>' : '';
        box.innerHTML = '<div class="di-result-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>'
            + '<h3 class="di-panel-title">Import #' + b.id + ' complete</h3>'
            + '<p class="di-panel-sub">' + esc(TYPES[t].label) + ' from ' + esc(S.upload ? S.upload.file : 'your file') + '. The uploaded file was deleted from the server.</p>'
            + '<dl class="di-facts">' + facts + '</dl>' + slips
            + '<div class="di-result-actions">'
            + (nextType ? '<button type="button" class="jc-btn jc-btn--primary" data-di-next-type="' + nextType + '">Next: import ' + esc(TYPES[nextType].label.toLowerCase()) + '<i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>' : '')
            + '<button type="button" class="jc-btn jc-btn--secondary" data-di-history="' + b.id + '">View in Import History</button>'
            + '<button type="button" class="jc-btn jc-btn--ghost" data-di-again>Import another file</button></div>';
        jcToast('Import #' + b.id + ' complete.', 'success');
    }
    page.addEventListener('click', function (e) {
        var a = e.target.closest('[data-di-again],[data-di-next-type],[data-di-history]');
        if (!a) return;
        if (a.hasAttribute('data-di-history')) {
            var id = a.getAttribute('data-di-history');
            loadContent('settings.php?tab=history' + (id ? '&batch=' + encodeURIComponent(id) : ''), 'Settings');
            return;
        }
        S.token = null; S.upload = null; S.review = null; S.batchId = null;
        $('[data-di-chip]').hidden = true; fileInput.value = '';
        if (a.hasAttribute('data-di-next-type')) {
            var r = page.querySelector('input[name="di_type"][value="' + a.getAttribute('data-di-next-type') + '"]');
            if (r) { r.checked = true; r.dispatchEvent(new Event('change')); }
            go('upload');
        } else go('type');
    });

    /* ── Import History: details + undo ── */
    var modalEl = document.getElementById('diBatchModal');
    var D = window.jcDetail;
    function stateBadge(st) {
        var m = { completed: ['success', 'Completed'], running: ['info', 'Running'], interrupted: ['warning', 'Interrupted'], failed: ['danger', 'Failed'], undone: ['neutral', 'Undone'] }[st] || ['neutral', st];
        return '<span class="jc-badge jc-badge--' + m[0] + '">' + esc(m[1]) + '</span>';
    }
    function openBatch(id) {
        var body = document.getElementById('diBatchBody');
        document.getElementById('diBatchTitle').textContent = 'Import #' + id;
        body.innerHTML = D.loading('Loading import…');
        document.getElementById('diBatchUndo').hidden = true;
        document.getElementById('diBatchSkipped').hidden = true;
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        fetch(API + '?action=batch&id=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.success) { body.innerHTML = D.error(res.message); return; }
                renderBatch(res);
            })
            .catch(function () { body.innerHTML = D.error('Could not load this import.'); });
    }
    function renderBatch(res) {
        var b = res.batch, body = document.getElementById('diBatchBody');
        document.getElementById('diBatchTitle').textContent = 'Import #' + b.id + ' · ' + b.type_label;
        var html = D.section('Import', 'fa-file-import', D.grid([
            { label: 'Type', value: b.type_label }, { label: 'Status', html: stateBadge(b.state) },
            { label: 'File', value: b.file, full: true },
            { label: 'Ran by', value: b.ran_by }, { label: 'Started', value: jcFormat.dateTime(b.started) },
            b.finished ? { label: 'Finished', value: jcFormat.dateTime(b.finished) } : null,
            b.undone_at ? { label: 'Undone', value: jcFormat.dateTime(b.undone_at) + (b.undone_by ? ' by ' + b.undone_by : '') } : null,
            { label: 'Rows in file', value: b.total_rows + ' (' + b.valid_rows + ' valid · ' + b.warning_rows + ' warnings · ' + b.error_rows + ' errors)', full: true }
        ]));
        html += D.section('Result', 'fa-chart-simple', D.metrics([
            { label: 'Added', value: b.inserted }, { label: b.type === 'assignments' ? 'Assigned' : 'Updated', value: b.updated },
            { label: 'No change', value: b.unchanged }, { label: 'Skipped', value: b.skipped }]));
        if (b.error_message) html += '<div class="jc-alert jc-alert--danger"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div>' + esc(b.error_message) + '</div></div>';
        if (res.blockers.length && (b.state === 'completed' || b.state === 'interrupted')) {
            html += '<div class="jc-alert jc-alert--warning"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><strong>Undo isn’t available yet</strong><ul class="jc-list">'
                 + res.blockers.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div></div>';
        }
        if (res.has_slips) {
            html += '<div class="jc-alert jc-alert--info"><i class="fa-solid fa-key" aria-hidden="true"></i><div>Login slips for this import are available until you sign out. '
                 + '<a target="_blank" rel="noopener" href="' + API + '?action=slips&format=print&batch=' + b.id + '">Print</a> · <a href="' + API + '?action=slips&format=csv&batch=' + b.id + '">Download .csv</a></div></div>';
        }
        if (res.pending_logins.length) {
            html += D.section('Waiting for first sign-in', 'fa-user-clock', '<p class="jc-detail-note">These members haven’t finished their first sign-in yet (their profile shows a “Migrated” badge). Lost a slip? Give them a new temporary password.</p>'
                 + '<div class="di-scroll">' + D.list(res.pending_logins.map(function (p) {
                       return '<div class="jc-detail-list-item"><div><strong>' + esc(p.name) + '</strong> <span class="jc-text-muted">' + esc(p.member_code) + '</span><div class="jc-text-muted">' + esc(p.email) + '</div></div>'
                            + '<button type="button" class="jc-btn jc-btn--secondary jc-btn--sm" data-di-reset="' + p.member_id + '"><i class="fa-solid fa-key" aria-hidden="true"></i>New temporary password</button></div>';
                   })) + '</div>');
        }
        var oc = { inserted: ['success', 'Added'], updated: ['info', b.type === 'assignments' ? 'Assigned' : 'Updated'], unchanged: ['neutral', 'No change'], skipped: ['danger', 'Skipped'] };
        html += D.section('Rows' + (res.rows_total > res.rows.length ? ' (first ' + res.rows.length + ' of ' + res.rows_total + ')' : ''), 'fa-table-list',
            res.rows.length ? '<div class="di-scroll"><table class="jc-table di-batch-rows"><thead><tr><th class="jc-num">Row</th><th>Result</th><th>Record</th><th>Notes</th></tr></thead><tbody>'
                + res.rows.map(function (r) {
                      var o = oc[r.outcome] || ['neutral', r.outcome];
                      return '<tr><td class="jc-num">' + r.row_no + '</td><td><span class="jc-badge jc-badge--' + o[0] + '">' + o[1] + '</span></td><td>' + esc(r.label || '—') + '</td><td class="di-batch-note">' + esc(r.message || '') + '</td></tr>';
                  }).join('') + '</tbody></table></div>' : '<p class="jc-detail-note">No rows recorded.</p>');
        body.innerHTML = html;
        var skippedBtn = document.getElementById('diBatchSkipped');
        skippedBtn.hidden = !b.skipped;
        skippedBtn.href = API + '?action=batch_rows&format=xlsx&id=' + b.id;
        var undo = document.getElementById('diBatchUndo');
        undo.hidden = !(b.state === 'completed' || b.state === 'interrupted');
        undo.disabled = !res.can_undo;
        undo.title = res.can_undo ? '' : 'Not available yet — see the reasons above';
        undo.onclick = function () { confirmUndo(b); };
    }
    function confirmUndo(b) {
        var what = {
            members: 'This deletes the ' + plural(b.inserted, 'member', 'members') + ' this import created (their accounts, health declarations and anything attached to them)'
                     + (b.updated ? ' and puts back the old details of ' + plural(b.updated, 'updated member', 'updated members') : '') + '.',
            payments: 'This deletes the ' + plural(b.inserted, 'payment', 'payments') + ' this import added. Each migrated member’s dates and status are worked out again from their remaining payments.',
            attendance: 'This deletes the ' + plural(b.inserted, 'check-in', 'check-ins') + ' this import added.',
            assignments: 'This gives ' + plural(b.updated, 'member', 'members') + ' back the trainer they had before this import.',
            sales: 'This deletes the ' + plural(b.inserted, 'sale', 'sales') + ' this import added, the PT packages they bought and the new members it added (their accounts). '
                 + 'Members get back the trainer they had before, and membership dates are worked out again.'
        }[b.type];
        jcConfirm({ title: 'Undo import #' + b.id + '?', html: '<p>' + esc(what) + '</p><p>This can’t be reversed — you would import the file again.</p>',
                    confirmText: 'Undo batch', variant: 'danger', icon: 'fa-rotate-left' })
            .then(function (ok) {
                if (!ok) return;
                var btn = document.getElementById('diBatchUndo');
                jcBtnLoading(btn, true);
                post({ action: 'undo', batch_id: b.id }).then(function (res) {
                    jcBtnLoading(btn, false);
                    if (!res.success) {
                        jcAlert({ title: 'Can’t undo yet', html: '<p>' + esc(res.message) + '</p>' + ((res.blockers || []).length ? '<ul class="jc-list">' + res.blockers.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>' : ''), variant: 'warning' });
                        return;
                    }
                    var inst = bootstrap.Modal.getInstance(modalEl); if (inst) inst.hide();
                    jcToast(res.message, 'success');
                    setTimeout(function () { loadContent('settings.php?tab=history', 'Settings'); }, 250);
                }).catch(function () { jcBtnLoading(btn, false); jcToast('Connection error. Try again.', 'error'); });
            });
    }
    modalEl.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-di-reset]');
        if (!btn) return;
        jcConfirm({ title: 'New temporary password?', text: 'Their old temporary password stops working. Give them the new one in person.', confirmText: 'Create password' })
            .then(function (ok) {
                if (!ok) return;
                jcBtnLoading(btn, true);
                post({ action: 'reset_login', member_id: btn.getAttribute('data-di-reset') }).then(function (res) {
                    jcBtnLoading(btn, false);
                    if (!res.success) { jcAlert({ title: 'Not changed', text: res.message, variant: 'warning' }); return; }
                    var s = res.slip;
                    jcAlert({ title: s.name, icon: 'fa-key', variant: 'info',
                        html: '<dl class="di-facts di-facts--slip"><div><dt>Sign-in email</dt><dd>' + esc(s.email) + '</dd></div><div><dt>Temporary password</dt><dd><code>' + esc(s.password) + '</code></dd></div></dl>'
                            + '<p class="jc-help">Shown once. They set their own password when they sign in.</p>' });
                }).catch(function () { jcBtnLoading(btn, false); jcToast('Connection error. Try again.', 'error'); });
            });
    });
    page.addEventListener('click', function (e) {
        var v = e.target.closest('[data-di-view]'), u = e.target.closest('[data-di-undo]');
        if (v) openBatch(v.getAttribute('data-di-view'));
        if (u) {
            fetch(API + '?action=batch&id=' + encodeURIComponent(u.getAttribute('data-di-undo')), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res.success) { jcToast(res.message, 'error'); return; }
                    if (!res.can_undo) {
                        jcAlert({ title: 'Can’t undo import #' + res.batch.id + ' yet', variant: 'warning',
                                  html: '<ul class="jc-list">' + res.blockers.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>' });
                        return;
                    }
                    confirmUndo(res.batch);
                });
        }
    });

    var open = parseInt(page.getAttribute('data-open-batch'), 10);
    if (open) setTimeout(function () { openBatch(open); }, 150);
    go('type');
})();
</script>
