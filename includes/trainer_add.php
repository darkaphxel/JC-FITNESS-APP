<?php
// ============================================================
// Add trainer: the 4-step wizard (Profile · Expertise · Schedule · Review).
// Only a Project Manager adds trainers (project_manager/trainers.php, which
// the PM's Staff accounts page also points to). A branch's own portal still
// edits its trainers, their hours and status, but doesn't create them.
// Every rule is checked here on the server; the browser checks are only
// there for speed.
//
//   jcTrainerAddHandle($db, $branchId, $actorId)  POST add_trainer → JSON, exits
//   jcTrainerEmailCheck($db)                      GET ajax=check_email → JSON, exits
//   jcTrainerAddModalHtml([...])                  the modal (with a branch picker when given branches)
//   jcTrainerAddScript([...])                     its <script>: window.jcTrainerAddOpen([branchId])
// The specialization list, picker and rules are shared with the branch's
// Edit trainer form (brand_ambassador/trainers.php).
// ============================================================

require_once __DIR__ . '/trainer_availability_ui.php';

const JC_TRAINER_NAME_RE  = "/^\\p{L}[\\p{L}\\p{M} .'\\-]{0,49}$/u";   // letters, spaces, . ' -  (up to 50)
const JC_TRAINER_PHONE_RE = '/^09\d{9}$/';                            // = JC_PHONE_REGEX (registration_rules.php)
const JC_TRAINER_LEVELS   = ['Primary', 'Secondary', 'Certified'];

/** Specializations grouped by category label, for the pickers. */
function jcTrainerSpecGroups(Database $db): array {
    $labels = ['weight_loss' => 'Weight Loss', 'muscle_gain' => 'Muscle Gain', 'strength' => 'Strength', 'endurance' => 'Endurance', 'toning' => 'Toning', 'sports_training' => 'Sports Training'];
    $groups = [];
    foreach ($db->query("SELECT spec_name, category FROM specializations WHERE is_active = 1 ORDER BY category, spec_name")->resultSet() as $s) {
        $groups[$labels[$s['category']] ?? ucfirst(str_replace('_', ' ', $s['category']))][] = $s['spec_name'];
    }
    return $groups ?: ['Weight Loss' => ['Weight Loss', 'HIIT', 'Cardio', 'Fat Burning'], 'Muscle Gain' => ['Bodybuilding', 'Weight Training', 'Hypertrophy', 'Strength'],
                       'Strength' => ['Powerlifting', 'Compound Lifts'], 'Endurance' => ['Endurance', 'Cardio', 'Stamina'], 'Toning' => ['Toning', 'Pilates', 'Yoga'],
                       'Sports Training' => ['Sports Training', 'Agility']];
}

/** Clean specialization list from POST ([name => level]), or an error message. */
function jcTrainerCleanSpecs(Database $db, $names, $levels) {
    $allowed = array_column($db->query("SELECT spec_name FROM specializations WHERE is_active = 1")->resultSet(), 'spec_name');
    $out = [];
    foreach ((array)$names as $n) {
        $n = (string)$n;
        if ($allowed && !in_array($n, $allowed, true)) return 'One of the specializations is not on the list. Reload the page and try again.';
        $lv = (string)(((array)$levels)[$n] ?? 'Secondary');
        $out[$n] = in_array($lv, JC_TRAINER_LEVELS, true) ? $lv : 'Secondary';
    }
    if (!$out) return 'Select at least one specialization.';
    return $out;
}

/** Specialization picker: a checkbox per skill, a proficiency select once ticked (behaviour lives in each form's script). */
function jcTrainerSpecPickerHtml(array $groups, string $prefix, string $itemPrefix, string $profPrefix, string $checkClass): string {
    $h = '';
    foreach ($groups as $group_name => $specs) {
        $h .= '<div class="jc-spec-group"><div class="jc-spec-group-label">' . jcE($group_name) . '</div><div class="jc-spec-items">';
        foreach ($specs as $spec) {
            $id = $prefix . preg_replace('/\W/', '_', $spec);
            $h .= '<div class="jc-spec-item" id="' . $itemPrefix . $id . '"><label class="jc-spec-checkbox-label">'
                . '<input type="checkbox" name="specializations[]" value="' . jcE($spec) . '" id="' . $id . '" class="jc-spec-check ' . $checkClass . '" data-prof="' . $profPrefix . $id . '" data-item="' . $itemPrefix . $id . '">'
                . '<span>' . jcE($spec) . '</span></label>'
                . '<div class="jc-prof-select" id="' . $profPrefix . $id . '" hidden><select name="prof_levels[' . jcE($spec) . ']" class="jc-prof-dropdown" aria-label="Proficiency for ' . jcE($spec) . '">'
                . '<option value="Primary">Primary</option><option value="Secondary" selected>Secondary</option><option value="Certified">Certified</option></select></div></div>';
        }
        $h .= '</div></div>';
    }
    return $h;
}

/** Hours a new trainer starts with: Monday–Friday, 8 AM – 5 PM. */
function jcTrainerDefaultWeek(): array {
    return array_fill_keys(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], ['start' => '08:00', 'end' => '17:00']);
}

/** GET ?ajax=check_email: is this email free? (step 1, checked when leaving the field) */
function jcTrainerEmailCheck(Database $db): void {
    header('Content-Type: application/json');
    $email = strtolower(trim((string)($_GET['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { echo json_encode(['valid' => false, 'available' => false]); exit; }
    $dup = $db->query("SELECT 1 FROM users WHERE email = :e")->bind(':e', $email)->single();
    echo json_encode(['valid' => true, 'available' => !$dup]);
    exit;
}

/**
 * POST add_trainer: creates the account (no usable password; the setup link is emailed),
 * the trainer row, specializations and weekly hours in one transaction. Answers JSON:
 * failures carry the wizard step (and field) to go back to.
 */
function jcTrainerAddHandle(Database $db, int $branchId, int $actorId): void {
    requirePostWithCsrf();
    header('Content-Type: application/json');
    $fail = function ($msg, $step, $field = null) { echo json_encode(['success' => false, 'message' => $msg, 'step' => $step, 'field' => $field]); exit; };
    $br = $branchId > 0 ? $db->query("SELECT branch_id, branch_code, branch_name FROM branches WHERE branch_id = :b")->bind(':b', $branchId)->single() : null;
    if (!$br) $fail('Choose the branch this trainer works at.', 'profile', 'branch_id');
    $branchName = html_entity_decode((string)$br['branch_name'], ENT_QUOTES, 'UTF-8');

    // Step 1 — profile
    $first = trim(preg_replace('/\s+/u', ' ', (string)($_POST['first_name'] ?? '')));
    $last  = trim(preg_replace('/\s+/u', ' ', (string)($_POST['last_name'] ?? '')));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $phone = preg_replace('/\D/', '', (string)($_POST['contact_number'] ?? ''));
    $hire  = (string)($_POST['hire_date'] ?? '');
    $years = $_POST['years_experience'] ?? '';
    if (!preg_match(JC_TRAINER_NAME_RE, $first)) $fail('Enter the first name using letters, spaces, hyphens or apostrophes.', 'profile', 'first_name');
    if (!preg_match(JC_TRAINER_NAME_RE, $last))  $fail('Enter the last name using letters, spaces, hyphens or apostrophes.', 'profile', 'last_name');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) $fail('Enter a valid email address.', 'profile', 'email');
    if ($db->query("SELECT 1 FROM users WHERE email = :e")->bind(':e', $email)->single()) $fail('This email is already registered to another account.', 'profile', 'email');
    if (!preg_match(JC_TRAINER_PHONE_RE, $phone)) $fail('Enter an 11-digit mobile number starting with 09.', 'profile', 'contact_number');
    $hd = DateTime::createFromFormat('!Y-m-d', $hire);
    if (!$hd || $hd->format('Y-m-d') !== $hire) $fail('Enter a valid hire date.', 'profile', 'hire_date');
    if ($hire < '2000-01-01' || $hire > date('Y-m-d', strtotime('+90 days'))) $fail('The hire date must be between Jan 1, 2000 and 90 days from today.', 'profile', 'hire_date');
    if (filter_var($years, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]) === false) $fail('Years of experience must be a whole number from 0 to 50.', 'profile', 'years_experience');
    $years = (int)$years;

    // Step 2 — expertise
    $specs = jcTrainerCleanSpecs($db, $_POST['specializations'] ?? [], $_POST['prof_levels'] ?? []);
    if (is_string($specs)) $fail($specs, 'expertise');
    $certs = trim((string)($_POST['certifications'] ?? ''));
    $bio   = trim((string)($_POST['bio'] ?? ''));
    if (mb_strlen($certs) > 255) $fail('Certifications: 255 characters at most.', 'expertise', 'certifications');
    if (mb_strlen($bio) > 600)   $fail('Bio: 600 characters at most.', 'expertise', 'bio');

    // Step 3 — schedule
    $week = jcAvailParseWeek($_POST['days'] ?? [], true);
    if (!$week['ok']) $fail($week['message'], 'schedule');
    $longest = 0;
    foreach ($week['days'] as $w) $longest = max($longest, (int)floor(jcAvailHours($w['start'], $w['end'])));
    $max = $_POST['max_sessions_per_day'] ?? '';
    if (filter_var($max, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) === false) $fail('Max sessions per day must be from 1 to 12.', 'schedule', 'max_sessions_per_day');
    $max = (int)$max;
    if ($max > $longest) $fail("Max sessions per day can't be more than $longest — the longest working day is $longest hours and each session is 1 hour.", 'schedule', 'max_sessions_per_day');
    $rateIn = trim((string)($_POST['hourly_rate'] ?? ''));
    $rate = null;
    if ($rateIn !== '') {
        if (!is_numeric($rateIn) || (float)$rateIn < 0 || (float)$rateIn > 10000) $fail('Hourly rate must be between ₱0 and ₱10,000.', 'schedule', 'hourly_rate');
        $rate = round((float)$rateIn, 2);
    }

    // Trainer code: TRN-<branch>-<next number in the branch>  (e.g. TRN-MAIN-010)
    $suf = preg_replace('/[^A-Z0-9]/', '', strtoupper(preg_replace('/^JCF-/i', '', (string)$br['branch_code'])));
    if ($suf === '') $suf = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $branchName ?: 'BR'), 0, 4)) ?: 'BR';
    $nextCode = function () use ($db, $suf) {
        $n = 0;
        foreach ($db->query("SELECT trainer_code FROM trainers WHERE trainer_code LIKE :p")->bind(':p', "TRN-$suf-%")->resultSet() as $r) {
            if (preg_match('/-(\d+)$/', $r['trainer_code'], $m)) $n = max($n, (int)$m[1]);
        }
        return sprintf('TRN-%s-%03d', $suf, $n + 1);
    };
    // Login is by email; the username just has to be unique
    $ascii = function ($s) { $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s); return strtolower(preg_replace('/[^A-Za-z]/', '', $t !== false ? $t : $s)); };
    $base = ($ascii($first) ?: 'trainer') . '.' . ($ascii($last) ?: 'jc');
    do { $username = $base . random_int(100, 9999); }
    while ($db->query("SELECT 1 FROM users WHERE username = :u")->bind(':u', $username)->single());

    $first_s = sanitize($first); $last_s = sanitize($last);   // stored like every other name in users (legacy sanitize)
    try {
        $db->beginTransaction();

        // No usable password: the trainer sets one through the emailed setup link
        $db->query("INSERT INTO users (username, email, password_hash, first_name, last_name, contact_number, role_id, branch_id, is_active, email_verified, created_by)
                    VALUES (:username, :email, :password, :first_name, :last_name, :contact, 3, :branch_id, 1, 1, :created_by)")
           ->bind(':username', $username)->bind(':email', $email)->bind(':password', password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT))
           ->bind(':first_name', $first_s)->bind(':last_name', $last_s)->bind(':contact', $phone)
           ->bind(':branch_id', (int)$br['branch_id'])->bind(':created_by', $actorId)->execute();
        $new_user_id = (int)$db->lastInsertId();

        $trainer_code = $nextCode();
        $db->query("INSERT INTO trainers (user_id, trainer_code, branch_id, certifications, bio, years_experience, hire_date, max_sessions_per_day, hourly_rate, is_active)
                    VALUES (:user_id, :trainer_code, :branch_id, :certifications, :bio, :years_experience, :hire_date, :max_sessions, :hourly_rate, 1)")
           ->bind(':user_id', $new_user_id)->bind(':trainer_code', $trainer_code)->bind(':branch_id', (int)$br['branch_id'])
           ->bind(':certifications', $certs !== '' ? sanitize($certs) : null)->bind(':bio', $bio !== '' ? sanitize($bio) : null)
           ->bind(':years_experience', $years)->bind(':hire_date', $hire)
           ->bind(':max_sessions', $max)->bind(':hourly_rate', $rate)->execute();
        $trainer_id = (int)$db->lastInsertId();

        foreach ($specs as $spec_name => $level) {
            $db->query("INSERT IGNORE INTO trainer_specializations (trainer_id, specialization_name, proficiency_level) VALUES (:tid, :sn, :lv)")
               ->bind(':tid', $trainer_id)->bind(':sn', $spec_name)->bind(':lv', $level)->execute();
        }
        jcAvailSaveWeek($db, $trainer_id, $week['days'], $actorId);

        $db->commit();
    } catch (Exception $e) {
        $db->rollback();
        error_log('add_trainer error: ' . $e->getMessage());
        $fail('Could not add the trainer. Please try again.', 'review');
    }

    // Password setup link (72 h): emailed; shown to the PM only when email can't go out
    $setupUrl = APP_URL . '/reset_password.php?token=' . issueAccountSetupToken($db, $new_user_id);
    $hoursText = jcAvailWeekText($week['days']);
    $extra = '<p style="margin:0 0 12px;color:#555555;font-size:14px;line-height:1.6;">Branch: <strong>' . htmlspecialchars($branchName, ENT_QUOTES, 'UTF-8')
           . '</strong> · Trainer code: <strong>' . htmlspecialchars($trainer_code, ENT_QUOTES, 'UTF-8') . '</strong><br>Working hours: '
           . htmlspecialchars(implode('; ', $hoursText), ENT_QUOTES, 'UTF-8') . '</p>';
    $emailed = (bool)queueEmail($email, 'Welcome to JC Fitness!', renderAccountSetupEmail($first, 'Trainer', $email, $setupUrl, $extra));

    try {
        logActivity('ADD_TRAINER', 'trainers', $trainer_id, null, [
            'trainer_code'     => $trainer_code,
            'name'             => "$first $last",
            'email'            => $email,
            'specializations'  => $specs,
            'years_experience' => $years,
            'max_sessions'     => $max,
            'weekly_hours'     => $week['days'],
            'branch_id'        => (int)$br['branch_id'],
            'setup_email'      => $emailed ? 'queued' : 'not sent',
        ]);
    } catch (Exception $e) { /* the audit log must never break a save */ }

    echo json_encode(['success' => true, 'trainer_id' => $trainer_id, 'code' => $trainer_code, 'name' => "$first $last", 'branch' => $branchName,
                      'email' => $email, 'emailed' => $emailed, 'setup_url' => $emailed ? null : $setupUrl]);
    exit;
}

/**
 * The wizard's modal. $o: groups (jcTrainerSpecGroups), week (jcTrainerDefaultWeek),
 * branches ([['branch_id', 'branch_name'], …]: step 1 then asks for the branch).
 */
function jcTrainerAddModalHtml(array $o): string {
    $branches = $o['branches'] ?? [];
    $branchField = '';
    if ($branches) {
        $opts = '<option value="">Choose a branch</option>';
        foreach ($branches as $b) {
            $opts .= '<option value="' . (int)$b['branch_id'] . '">' . jcE(html_entity_decode((string)$b['branch_name'], ENT_QUOTES, 'UTF-8')) . '</option>';
        }
        $branchField = '<div class="jc-form-group jc-full-width"><label class="jc-label" for="at_branch">Branch <span class="jc-required">*</span></label>'
                     . '<select class="jc-input" name="branch_id" id="at_branch">' . $opts . '</select>'
                     . '<p class="jc-help">Where they work. That branch\'s managers can then edit them and set their hours.</p></div>';
    }
    $maxHire    = date('Y-m-d', strtotime('+90 days'));
    $specPicker = jcTrainerSpecPickerHtml($o['groups'] ?? [], 'spec_', 'item_', 'prof_', 'spec-check');
    $weekEditor = jcAvailWeekEditorHtml('at_av', $o['week'] ?? jcTrainerDefaultWeek());
    return <<<HTML
<!-- ═══ ADD TRAINER (4 steps) ═══ -->
<div class="modal fade" id="addTrainerModal" tabindex="-1" aria-hidden="true" aria-labelledby="addTrainerTitle">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content jc-modal">
            <div class="jc-modal-header">
                <h2 class="jc-modal-title" id="addTrainerTitle">Add trainer</h2>
                <button type="button" class="jc-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </div>
            <form id="addTrainerForm" novalidate onsubmit="return false;">
                <ul class="jc-tabs" role="tablist" aria-label="Steps">
                    <li class="jc-tab active" data-step="profile" role="tab" aria-selected="true">1 · Profile</li>
                    <li class="jc-tab" data-step="expertise" role="tab" aria-selected="false">2 · Expertise</li>
                    <li class="jc-tab" data-step="schedule" role="tab" aria-selected="false">3 · Schedule</li>
                    <li class="jc-tab" data-step="review" role="tab" aria-selected="false">4 · Review</li>
                </ul>
                <div class="jc-modal-body">
                    <div class="jc-alert-banner jc-alert-banner--error" data-at-banner hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div></div></div>

                    <!-- Step 1: profile -->
                    <div class="jc-tab-content active" data-step-panel="profile">
                        <div class="jc-section-title">Personal details</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><label class="jc-label" for="at_fn">First name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="first_name" id="at_fn" maxlength="50" autocomplete="off" placeholder="e.g. Juan"></div>
                            <div class="jc-form-group"><label class="jc-label" for="at_ln">Last name <span class="jc-required">*</span></label><input type="text" class="jc-input" name="last_name" id="at_ln" maxlength="50" autocomplete="off" placeholder="e.g. dela Cruz"></div>
                            <div class="jc-form-group"><label class="jc-label" for="at_email">Email <span class="jc-required">*</span></label><input type="email" class="jc-input" name="email" id="at_email" maxlength="100" autocomplete="off" placeholder="name@example.com">
                                <p class="jc-help">Used to sign in. A link to set their own password is emailed here.</p></div>
                            <div class="jc-form-group"><label class="jc-label" for="at_contact">Mobile number <span class="jc-required">*</span></label><input type="tel" class="jc-input" name="contact_number" id="at_contact" maxlength="11" inputmode="numeric" autocomplete="off" placeholder="09XXXXXXXXX"></div>
                        </div>
                        <hr class="jc-divider">
                        <div class="jc-section-title">Employment</div>
                        <div class="jc-form-grid">
                            {$branchField}
                            <div class="jc-form-group"><label class="jc-label" for="at_hire">Hire date <span class="jc-required">*</span></label><input type="date" class="jc-input" name="hire_date" id="at_hire" min="2000-01-01" max="{$maxHire}"></div>
                            <div class="jc-form-group"><label class="jc-label" for="at_years">Years of experience <span class="jc-required">*</span></label><input type="number" class="jc-input" name="years_experience" id="at_years" min="0" max="50" step="1" value="1" inputmode="numeric"></div>
                        </div>
                    </div>

                    <!-- Step 2: expertise -->
                    <div class="jc-tab-content" data-step-panel="expertise">
                        <div class="jc-section-title">Specializations <span class="jc-required">*</span></div>
                        <div class="jc-spec-container" id="specContainer">{$specPicker}</div>
                        <p id="specError" class="jc-field-error" hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>Select at least one specialization.</p>
                        <hr class="jc-divider">
                        <div class="jc-form-grid jc-form-grid--1">
                            <div class="jc-form-group"><label class="jc-label" for="at_certs">Certifications</label><input type="text" class="jc-input" name="certifications" id="at_certs" maxlength="255" placeholder="e.g. NSCA-CPT, CrossFit L2"><p class="jc-help">Separate with commas</p></div>
                            <div class="jc-form-group"><label class="jc-label" for="at_bio">Bio</label><textarea class="jc-input" name="bio" id="at_bio" rows="3" maxlength="600" placeholder="Short public bio shown on the homepage's Elite Coaches section"></textarea><p class="jc-help" data-at-count="at_bio">0 / 600</p></div>
                        </div>
                    </div>

                    <!-- Step 3: schedule -->
                    <div class="jc-tab-content" data-step-panel="schedule">
                        <div class="jc-section-title">Weekly hours <span class="jc-required">*</span></div>
                        {$weekEditor}
                        <hr class="jc-divider">
                        <div class="jc-section-title">Capacity &amp; rate</div>
                        <div class="jc-form-grid">
                            <div class="jc-form-group"><label class="jc-label" for="at_max">Max sessions per day <span class="jc-required">*</span></label><input type="number" class="jc-input" name="max_sessions_per_day" id="at_max" min="1" max="12" step="1" value="8" inputmode="numeric"><p class="jc-help" data-at-maxhint></p></div>
                            <div class="jc-form-group"><label class="jc-label" for="at_rate">Hourly rate (₱)</label><input type="number" class="jc-input" name="hourly_rate" id="at_rate" min="0" max="10000" step="0.01" placeholder="0.00" inputmode="decimal"></div>
                        </div>
                    </div>

                    <!-- Step 4: review -->
                    <div class="jc-tab-content" data-step-panel="review"><div data-at-review></div></div>
                </div>
                <div class="jc-modal-footer">
                    <button type="button" class="jc-btn jc-btn--secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="jc-btn jc-btn--secondary" data-at-back hidden>Back</button>
                    <button type="button" class="jc-btn jc-btn--primary" data-at-next>Next: expertise</button>
                    <button type="button" class="jc-btn jc-btn--primary" data-at-submit hidden><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Add trainer</button>
                </div>
            </form>
        </div>
    </div>
</div>
HTML;
}

/**
 * The wizard's behaviour. $o: root (id of the page element that holds the modal),
 * url (page that runs jcTrainerAddHandle / jcTrainerEmailCheck), live (data-jc-live key to
 * refresh after an add), page + title (loadContent fallback), week (default hours).
 * Needs jcAvailEditorScript() printed before it. Runs again on every visit: binds to this
 * visit's modal and drops copies an earlier visit left in <body>.
 */
function jcTrainerAddScript(array $o): string {
    $cfg = json_encode([
        'root' => $o['root'], 'url' => $o['url'], 'live' => $o['live'] ?? '', 'page' => $o['page'] ?? '', 'title' => $o['title'] ?? '',
        'week' => $o['week'] ?? jcTrainerDefaultWeek(), 'csrf' => csrf_token(),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return <<<HTML
<script>
(function () {
'use strict';
var C = {$cfg};
var page = document.getElementById(C.root);
var addM = page && page.querySelector('#addTrainerModal');
if (!addM || !window.jcAvailEditor) return;
// This visit's modal; a copy an earlier visit left in <body> is dropped.
Array.prototype.forEach.call(document.querySelectorAll('[id="addTrainerModal"]'), function (x) { if (x !== addM && !x.classList.contains('show')) x.remove(); });

var E = window.jcAvailEditor, esc = jcEsc;
var NAME_RE = /^\\p{L}[\\p{L}\\p{M} .'\\-]{0,49}$/u, PHONE_RE = /^09\\d{9}$/, EMAIL_RE = /^[^\\s@]+@[^\\s@]+\\.[^\\s@]{2,}$/;
function show() { bootstrap.Modal.getOrCreateInstance(addM).show(); }
function hide() { addM._jcSubmitted = true; bootstrap.Modal.getOrCreateInstance(addM).hide(); }
function reload() {
    if (C.live && window.jcLiveRefresh && jcLiveRefresh(C.live)) return;
    if (C.page && typeof window.loadContent === 'function') window.loadContent(C.page, C.title); else location.reload();
}
function banner(html) {
    var b = addM.querySelector('[data-at-banner]'); b.hidden = !html; b.querySelector('div').innerHTML = html || '';
    if (html) addM.querySelector('.jc-modal-body').scrollTop = 0;
}
function errorList(errs) { return errs.length === 1 ? esc(errs[0]) : '<strong>Please fix the following:</strong><ul>' + errs.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>'; }
/** Inline error under a field (null clears). Returns true when valid. */
function fieldErr(el, msg) {
    if (!el) return !msg;
    var g = el.closest('.jc-form-group') || el.parentNode;
    var p = g.querySelector('.jc-field-error[data-for="' + el.id + '"]');
    if (!p && msg) {
        p = document.createElement('p'); p.className = 'jc-field-error'; p.setAttribute('data-for', el.id);
        p.innerHTML = '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span></span>';
        var help = g.querySelector('.jc-help'); g.insertBefore(p, help || null);
    }
    if (p) { p.hidden = !msg; p.querySelector('span').textContent = msg || ''; }
    el.classList.toggle('is-invalid', !!msg);
    if (msg) el.setAttribute('aria-invalid', 'true'); else el.removeAttribute('aria-invalid');
    return !msg;
}

// ── Specializations: the proficiency shows once ticked; the first pick is Primary ──
function syncSpec(cb) {
    var item = document.getElementById(cb.getAttribute('data-item')), prof = document.getElementById(cb.getAttribute('data-prof'));
    if (item) item.classList.toggle('selected', cb.checked);
    if (prof) prof.hidden = !cb.checked;
}
addM.addEventListener('change', function (e) {
    var cb = e.target.closest('.jc-spec-check'); if (!cb) return;
    syncSpec(cb);
    if (cb.checked) {
        var anyPrimary = Array.prototype.some.call(addM.querySelectorAll('.jc-spec-check:checked'), function (x) {
            var p = document.getElementById(x.getAttribute('data-prof')); return x !== cb && p && p.querySelector('select').value === 'Primary';
        });
        document.getElementById(cb.getAttribute('data-prof')).querySelector('select').value = anyPrimary ? 'Secondary' : 'Primary';
    }
    if (addM.querySelector('.jc-spec-check:checked')) addM.querySelector('#specError').hidden = true;
});
function checkedSpecs() {
    return Array.prototype.map.call(addM.querySelectorAll('.jc-spec-check:checked'), function (cb) {
        return { name: cb.value, level: document.getElementById(cb.getAttribute('data-prof')).querySelector('select').value };
    });
}

// ── Steps ──
var form = addM.querySelector('#addTrainerForm');
var STEPS = ['profile', 'expertise', 'schedule', 'review'];
var NEXT_LABEL = { profile: 'Next: expertise', expertise: 'Next: schedule', schedule: 'Review' };
var step = 'profile', emailState = { value: '', taken: false };
var avRoot = addM.querySelector('[data-av-editor]');
E.init(avRoot);
function f(name) { return form.elements[name]; }

function goStep(s) {
    step = s;
    addM.querySelectorAll('.jc-tab[data-step]').forEach(function (t) { var on = t.getAttribute('data-step') === s; t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
    addM.querySelectorAll('[data-step-panel]').forEach(function (p) { p.classList.toggle('active', p.getAttribute('data-step-panel') === s); });
    addM.querySelector('[data-at-back]').hidden = s === 'profile';
    addM.querySelector('[data-at-next]').hidden = s === 'review';
    addM.querySelector('[data-at-next]').textContent = NEXT_LABEL[s] || '';
    addM.querySelector('[data-at-submit]').hidden = s !== 'review';
    if (s === 'schedule') maxHint();
    if (s === 'review') renderReview();
    addM.querySelector('.jc-modal-body').scrollTop = 0;
}
function longestShift() {
    var wk = E.read(avRoot), h = 0;
    Object.keys(wk).forEach(function (d) { h = Math.max(h, Math.floor(E.hours(wk[d].start, wk[d].end))); });
    return h;
}
function maxHint() {
    var h = longestShift(), el = addM.querySelector('[data-at-maxhint]');
    el.textContent = h ? 'Up to ' + Math.min(12, h) + ' — the longest working day is ' + h + ' h.' : '';
}
avRoot.addEventListener('change', maxHint);

/** Validates one step; marks fields, returns the error list. */
function validateStep(s) {
    var errs = [], first = null;
    function chk(el, msg) { if (!fieldErr(el, msg) && msg) { errs.push(msg); first = first || el; } }
    if (s === 'profile') {
        var fn = f('first_name').value.trim(), ln = f('last_name').value.trim(), em = f('email').value.trim().toLowerCase(), ph = f('contact_number').value.trim();
        var hd = f('hire_date').value, yr = f('years_experience').value;
        chk(f('first_name'), !fn ? 'First name is required.' : !NAME_RE.test(fn) ? 'First name: letters, spaces, hyphens or apostrophes only.' : null);
        chk(f('last_name'), !ln ? 'Last name is required.' : !NAME_RE.test(ln) ? 'Last name: letters, spaces, hyphens or apostrophes only.' : null);
        chk(f('email'), !em ? 'Email is required.' : !EMAIL_RE.test(em) ? 'Enter a valid email address.' : (emailState.value === em && emailState.taken) ? 'This email is already registered to another account.' : null);
        chk(f('contact_number'), !ph ? 'Mobile number is required.' : !PHONE_RE.test(ph) ? 'Enter an 11-digit mobile number starting with 09.' : null);
        if (f('branch_id')) chk(f('branch_id'), !f('branch_id').value ? 'Choose the branch this trainer works at.' : null);
        chk(f('hire_date'), !hd ? 'Hire date is required.' : (hd < f('hire_date').min || hd > f('hire_date').max) ? 'Hire date must be between Jan 1, 2000 and 90 days from today.' : null);
        chk(f('years_experience'), !/^\\d{1,2}$/.test(yr) || +yr > 50 ? 'Years of experience: a whole number from 0 to 50.' : null);
    }
    if (s === 'expertise') {
        var none = !addM.querySelector('.jc-spec-check:checked');
        addM.querySelector('#specError').hidden = !none;
        if (none) errs.push('Select at least one specialization.');
    }
    if (s === 'schedule') {
        errs = errs.concat(E.validate(avRoot, true));
        var mx = f('max_sessions_per_day').value, h = longestShift(), rate = f('hourly_rate').value.trim();
        chk(f('max_sessions_per_day'), !/^\\d{1,2}$/.test(mx) || +mx < 1 || +mx > 12 ? 'Max sessions per day: 1 to 12.' : (h && +mx > h) ? 'Max sessions per day can\\'t be more than ' + h + ' (the longest working day is ' + h + ' h).' : null);
        chk(f('hourly_rate'), rate !== '' && (isNaN(+rate) || +rate < 0 || +rate > 10000) ? 'Hourly rate must be between ₱0 and ₱10,000.' : null);
    }
    if (first) first.focus();
    return errs;
}
function next() {
    var errs = validateStep(step);
    if (errs.length) { banner(step === 'profile' ? '' : errorList(errs)); return; }
    banner('');
    goStep(STEPS[STEPS.indexOf(step) + 1]);
}
addM.querySelector('[data-at-next]').addEventListener('click', next);
addM.querySelector('[data-at-back]').addEventListener('click', function () { banner(''); goStep(STEPS[STEPS.indexOf(step) - 1]); });
// Tabs: going forward checks every step before it
addM.querySelectorAll('.jc-tab[data-step]').forEach(function (t) {
    t.addEventListener('click', function () {
        var to = t.getAttribute('data-step'), i = STEPS.indexOf(to);
        for (var k = 0; k < i; k++) {
            var errs = validateStep(STEPS[k]);
            if (errs.length) { goStep(STEPS[k]); banner(STEPS[k] === 'profile' ? '' : errorList(errs)); return; }
        }
        banner('');
        goStep(to);
    });
});
// Live field hygiene
f('contact_number').addEventListener('input', function () { var v = this.value.replace(/\\D/g, '').slice(0, 11); if (v !== this.value) this.value = v; });
['first_name', 'last_name', 'contact_number', 'hire_date', 'years_experience', 'max_sessions_per_day', 'hourly_rate'].forEach(function (n) {
    f(n).addEventListener('input', function () { if (this.classList.contains('is-invalid')) fieldErr(this, null); });
});
if (f('branch_id')) f('branch_id').addEventListener('change', function () { if (this.value) fieldErr(this, null); });
var bio = f('bio'), bioCount = addM.querySelector('[data-at-count="at_bio"]');
bio.addEventListener('input', function () { bioCount.textContent = bio.value.length + ' / 600'; });
// Email: format + already registered? (checked when leaving the field; the server checks again)
f('email').addEventListener('input', function () { if (this.classList.contains('is-invalid')) fieldErr(this, null); });
f('email').addEventListener('change', function () {
    var el = this, em = el.value.trim().toLowerCase();
    if (!EMAIL_RE.test(em)) { fieldErr(el, em ? 'Enter a valid email address.' : null); return; }
    fetch(C.url + '?ajax=check_email&email=' + encodeURIComponent(em)).then(function (r) { return r.json(); }).then(function (d) {
        if (el.value.trim().toLowerCase() !== em) return;
        emailState = { value: em, taken: d.valid && !d.available };
        fieldErr(el, emailState.taken ? 'This email is already registered to another account.' : null);
    }).catch(function () {});
});

function reviewSection(title, stepName, fields) {
    return '<section class="jc-detail-section"><h3 class="jc-detail-title">' + esc(title)
         + '<button type="button" class="jc-btn jc-btn--ghost jc-btn--sm jc-av-review-edit" data-at-goto="' + stepName + '">Edit</button></h3>' + jcDetail.grid(fields) + '</section>';
}
function weekLines(wk) {
    var D = E.rules.days, out = [], run = null;
    D.forEach(function (d, i) {
        var w = wk[d], key = w ? w.start + '-' + w.end : null;
        if (run && key === run.key) { run.to = i; return; }
        if (run && run.key) out.push(run);
        run = { key: key, from: i, to: i, w: w };
    });
    if (run && run.key) out.push(run);
    return out.map(function (r) {
        var a = D[r.from].slice(0, 3), b = D[r.to].slice(0, 3);
        return (r.from === r.to ? a : (r.to - r.from === 1 ? a + ' & ' + b : a + '–' + b)) + '  ' + E.range(r.w.start, r.w.end);
    });
}
function renderReview() {
    var specs = checkedSpecs(), wk = E.read(avRoot), days = Object.keys(wk).length, hours = 0;
    Object.keys(wk).forEach(function (d) { hours += E.hours(wk[d].start, wk[d].end); });
    var lvl = { Primary: 'success', Secondary: 'info', Certified: 'warning' };
    var specHtml = '<span class="jc-chips">' + specs.map(function (s) { return '<span class="jc-badge jc-badge--' + lvl[s.level] + ' jc-badge--nodot">' + esc(s.name) + ' · ' + esc(s.level) + '</span>'; }).join('') + '</span>';
    var rate = f('hourly_rate').value.trim(), yr = +f('years_experience').value, br = f('branch_id');
    var profile = [
        { label: 'Name', value: f('first_name').value.trim() + ' ' + f('last_name').value.trim() },
        { label: 'Email', value: f('email').value.trim().toLowerCase() },
        { label: 'Mobile number', value: f('contact_number').value.trim() }
    ];
    if (br) profile.push({ label: 'Branch', value: br.options[br.selectedIndex] ? br.options[br.selectedIndex].text : '' });
    profile.push({ label: 'Hire date', value: jcFormat.date(f('hire_date').value) }, { label: 'Experience', value: yr + ' year' + (yr === 1 ? '' : 's') });
    addM.querySelector('[data-at-review]').innerHTML =
        reviewSection('Profile', 'profile', profile) +
        reviewSection('Expertise', 'expertise', [
            { label: 'Specializations', html: specHtml, full: true },
            { label: 'Certifications', value: f('certifications').value.trim(), empty: 'None', full: true, wrap: true },
            { label: 'Bio', value: f('bio').value.trim(), empty: 'None', full: true, wrap: true }
        ]) +
        reviewSection('Schedule', 'schedule', [
            { label: 'Weekly hours · ' + days + ' day' + (days === 1 ? '' : 's') + ', ' + E.fmtH(hours) + ' h', html: '<div>' + weekLines(wk).map(esc).join('<br>') + '</div>', full: true },
            { label: 'Max sessions per day', value: f('max_sessions_per_day').value },
            { label: 'Hourly rate', value: rate !== '' ? jcFormat.money(rate) : '', empty: 'Not set' }
        ]) +
        '<div class="jc-alert" style="margin-top:20px"><i class="fa-solid fa-envelope" aria-hidden="true"></i><div>A link to set a password goes to <strong>' + esc(f('email').value.trim().toLowerCase()) + '</strong> (valid 72 hours). The trainer code is assigned when you add the trainer.</div></div>';
}
addM.addEventListener('click', function (e) { var b = e.target.closest('[data-at-goto]'); if (b) goStep(b.getAttribute('data-at-goto')); });

addM.querySelector('[data-at-submit]').addEventListener('click', function () {
    for (var k = 0; k < 3; k++) { var errs = validateStep(STEPS[k]); if (errs.length) { goStep(STEPS[k]); banner(STEPS[k] === 'profile' ? '' : errorList(errs)); return; } }
    var btn = this, fd = new FormData(form);
    fd.set('email', f('email').value.trim().toLowerCase());
    fd.append('add_trainer', '1'); fd.append('csrf_token', C.csrf);
    jcBtnLoading(btn, true);
    fetch(C.url, { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (d) {
        jcBtnLoading(btn, false);
        if (!d.success) {
            goStep(STEPS.indexOf(d.step) > -1 ? d.step : 'review');
            var el = d.field && f(d.field);
            if (el) { fieldErr(el, d.message); el.focus(); if (d.field === 'email') emailState = { value: f('email').value.trim().toLowerCase(), taken: /already/.test(d.message) }; }
            else banner(esc(d.message || 'Could not add the trainer.'));
            return;
        }
        hide();
        var link = d.setup_url ? '<div class="jc-alert jc-alert--warning" style="margin-top:12px;text-align:left"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div>Email is off, so no link was sent. Share this password setup link with the trainer (valid 72 hours):'
                 + '<input type="text" class="jc-input" readonly value="' + esc(d.setup_url) + '" onclick="this.select()" style="margin-top:8px"></div></div>' : '';
        jcAlert({ title: 'Trainer added', variant: 'success',
                  html: '<p class="jc-dialog-text"><strong>' + esc(d.name) + '</strong> · ' + esc(d.code) + (d.branch ? ' · ' + esc(d.branch) : '') + '<br>'
                      + (d.emailed ? 'A password setup link was sent to ' + esc(d.email) + '.' : '') + '</p>' + link })
            .then(reload);
    }).catch(function () { jcBtnLoading(btn, false); banner('Network error. Please try again.'); });
});

/** Opens the wizard at step 1, empty (branchId: pre-selects that branch). */
window.jcTrainerAddOpen = function (branchId) {
    form.reset();
    addM.querySelectorAll('.jc-spec-check').forEach(function (cb) { cb.checked = false; syncSpec(cb); });
    addM.querySelectorAll('.is-invalid').forEach(function (el) { fieldErr(el, null); });
    addM.querySelectorAll('.jc-field-error[data-for]').forEach(function (p) { p.hidden = true; });
    addM.querySelector('#specError').hidden = true;
    banner('');
    emailState = { value: '', taken: false };
    if (f('branch_id') && branchId) f('branch_id').value = String(branchId);
    var d = new Date(); f('hire_date').value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    E.set(avRoot, C.week);
    bioCount.textContent = '0 / 600';
    goStep('profile');
    addM._jcDirty = false; addM._jcSubmitted = false;
    show();
};
})();
</script>
HTML;
}
