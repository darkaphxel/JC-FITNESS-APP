<?php
// ============================================================
// JC Fitness — public sign-up: allowed values + server-side validation
//
// jcValidateRegistration() is the authoritative check for everything the
// sign-up form (login.php?mode=register) submits beyond the account basics:
// profile fields and enums, date of birth + age rules, guardian consent
// (14–17), PARQ answers, every Terms & Conditions box, the Risk & Release
// tick and the typed signature. Auth::register() calls it before saving, so
// nothing reaches the database unvalidated whoever the caller is.
//
// It returns ['ok' => bool, 'step' => wizard step to reopen, 'message' => …,
// 'clean' => normalised values to save].
// Wizard steps: 1 Account · 2 Personal · 3 Goals · 4 Health (PARQ)
//               5 Membership · 6 Terms · 7 Payment
// BA Add Member (brand_ambassador/members.php) runs the same check with the
// same step numbers; $opts['payment_methods'] lets it accept card payments.
// ============================================================

require_once __DIR__ . '/registration_content.php';
require_once __DIR__ . '/acquisition_sources.php';

const JC_MIN_AGE      = 14;   // under 14: not accepted (page 1, Parental Consent)
const JC_ADULT_AGE    = 18;   // 14–17: parent/guardian consent required
const JC_PHONE_REGEX  = '/^09\d{9}$/';
// members.gender — optional everywhere (sign-up, BA Add Member, member profile; = Data Import's list)
const JC_GENDER_OPTIONS = ['Male', 'Female', 'Other', 'Prefer not to say'];
// Primary fitness goal "Others" (sign-up + BA Add Member): the member types their own goal.
// It is saved as general_fitness (a members.fitness_goal value every trainer / workout
// screen already handles) with their words in members.fitness_goals.
const JC_GOAL_OTHER     = 'other';
const JC_GOAL_OTHER_AS  = 'general_fitness';
const JC_GOAL_OTHER_MAX = 150;

function jcRegistrationOptions(): array {
    return [
        'gender'           => JC_GENDER_OPTIONS,
        'relationship'     => ['Parent', 'Spouse', 'Sibling', 'Child', 'Friend', 'Other'],   // same as BA Add Member
        'experience_level' => ['Beginner', 'Intermediate', 'Advanced'],
        'fitness_level'    => ['beginner', 'intermediate', 'advanced'],
        'fitness_goal'     => ['weight_loss', 'muscle_gain', 'strength', 'endurance', 'toning', 'general_fitness',
                               'rehabilitation', 'flexibility', 'sports_training'],          // members.fitness_goal enum
        'preferred_time'   => ['', 'Morning (6AM-9AM)', 'Mid-Morning (9AM-12PM)', 'Afternoon (12PM-3PM)',
                               'Late Afternoon (3PM-6PM)', 'Evening (6PM-9PM)', 'Late Evening (9PM-12AM)'],
        'workout_days'     => [1, 2, 3, 4, 5, 6, 7],
        'workout_time'     => [30, 45, 60, 75, 90, 120],
        'referral_source'  => JC_ACQUISITION_SOURCES,   // "How did you find us?" — required (includes/acquisition_sources.php)
        'payment_method'   => ['GCash', 'Bank Transfer'],   // online sign-up is cashless (= JC_ONLINE_PAYMENT_METHODS)
    ];
}

/** Lower-case, entity-decoded, single-spaced — for comparing a typed signature with a name. */
function jcNormName(?string $s): string {
    $s = html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8');
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
}

/** Whole years between a Y-m-d birthdate and $today (Y-m-d). */
function jcAgeOn(string $birthdate, string $today): int {
    return (new DateTime($birthdate))->diff(new DateTime($today))->y;
}

/** $opts: payment_methods (default: the online list) — the methods step 7 accepts. */
function jcValidateRegistration(array $d, array $opts = []): array {
    $opt  = jcRegistrationOptions();
    if (!empty($opts['payment_methods'])) $opt['payment_method'] = $opts['payment_methods'];
    $fail = function (int $step, string $msg) { return ['ok' => false, 'step' => $step, 'message' => $msg, 'clean' => []]; };
    $in   = function ($v, array $allowed) { return in_array($v, $allowed, true); };
    $c    = [];

    // ── Step 1: contact number (was only checked in the browser) ──
    if (!preg_match(JC_PHONE_REGEX, (string)($d['contact_number'] ?? ''))) {
        return $fail(1, 'Please enter a valid 11-digit mobile number starting with 09.');
    }

    // ── Step 2: personal / contract fields ──
    $address = trim((string)($d['address'] ?? ''));
    if ($address === '')              return $fail(2, 'Please enter your address.');
    if (mb_strlen($address) > 255)    return $fail(2, 'Address is too long (255 characters max).');
    $c['address'] = $address;

    $dob = (string)($d['birthdate'] ?? '');
    $dt  = DateTime::createFromFormat('!Y-m-d', $dob);
    if (!$dt || $dt->format('Y-m-d') !== $dob) return $fail(2, 'Please enter a valid date of birth.');
    $today = date('Y-m-d');
    if ($dob > $today)                return $fail(2, 'Date of birth cannot be in the future.');
    $age = jcAgeOn($dob, $today);
    if ($age > 120)                   return $fail(2, 'Please enter a valid date of birth.');
    if ($age < JC_MIN_AGE)            return $fail(2, 'Sorry — JC Fitness does not accept members under 14 years old.');
    $c['birthdate'] = $dob;
    $c['age']       = $age;
    $c['is_minor']  = $age < JC_ADULT_AGE;

    // Gender is optional: a listed answer, or not given (saved as NULL)
    $gender = trim((string)($d['gender'] ?? ''));
    if ($gender !== '' && !$in($gender, $opt['gender'])) return $fail(2, 'Please choose a gender from the list, or leave it blank.');
    $c['gender'] = $gender !== '' ? $gender : null;

    $rel = (string)($d['emergency_contact_relationship'] ?? '');
    if (!$in($rel, $opt['relationship'])) return $fail(2, 'Please choose your emergency contact\'s relationship to you.');
    $c['emergency_contact_relationship'] = $rel;

    // Emergency contact number is required (✔ on page 1); the name stays optional.
    $ePhone = trim((string)($d['emergency_phone'] ?? ''));
    if (!preg_match(JC_PHONE_REGEX, $ePhone)) return $fail(2, 'Please enter your emergency contact\'s 11-digit number starting with 09.');

    foreach (['height' => [50, 250, 'Height (cm)'], 'weight' => [20, 300, 'Weight (kg)']] as $k => [$lo, $hi, $label]) {
        if ($d[$k] !== null && $d[$k] !== '' && ((float)$d[$k] < $lo || (float)$d[$k] > $hi)) {
            return $fail(2, "{$label} must be between {$lo} and {$hi}.");
        }
    }
    if (!$in((string)($d['experience_level'] ?? ''), $opt['experience_level'])) return $fail(2, 'Please choose a valid experience level.');
    if (!$in((string)($d['preferred_time'] ?? ''), $opt['preferred_time']))     return $fail(2, 'Please choose a valid preferred workout time.');

    // Guardian consent — required for 14–17, ignored (not saved) for adults
    if ($c['is_minor']) {
        $gName  = trim((string)($d['guardian_name'] ?? ''));
        $gPhone = trim((string)($d['guardian_phone'] ?? ''));
        $gSign  = trim((string)($d['guardian_signature'] ?? ''));
        if ($gName === '' || mb_strlen($gName) > 150)       return $fail(2, 'Members aged 14–17 need a parent or guardian: please enter the guardian\'s full name.');
        if (!preg_match(JC_PHONE_REGEX, $gPhone))           return $fail(2, 'Please enter the guardian\'s 11-digit mobile number starting with 09.');
        if ($gSign === '')                                  return $fail(2, 'The parent or guardian must type their full name as their signature.');
        if (jcNormName($gSign) !== jcNormName($gName))      return $fail(2, 'The guardian\'s typed signature must match the guardian\'s full name.');
        $c['guardian'] = ['name' => $gName, 'phone' => $gPhone, 'signed_name' => $gSign];
    }

    // ── Step 3: goals ──
    if (!$in((string)($d['fitness_level'] ?? ''), $opt['fitness_level']))       return $fail(3, 'Please choose a valid fitness level.');
    // A listed goal, or "Others" + the member's own words (stored as typed, escaped on output)
    $goal = (string)($d['fitness_goal'] ?? '');
    if ($goal === JC_GOAL_OTHER) {
        $words = trim(preg_replace('/\s+/u', ' ', (string)($d['fitness_goal_other'] ?? '')));
        if ($words === '')                            return $fail(3, 'Please type your fitness goal, or choose one of the listed goals.');
        if (mb_strlen($words) > JC_GOAL_OTHER_MAX)    return $fail(3, 'Your fitness goal can be up to ' . JC_GOAL_OTHER_MAX . ' characters.');
        $c['fitness_goal']  = JC_GOAL_OTHER_AS;
        $c['fitness_goals'] = $words;
    } elseif ($in($goal, $opt['fitness_goal'])) {
        $c['fitness_goal']  = $goal;
        $c['fitness_goals'] = null;
    } else {
        return $fail(3, 'Please choose a valid fitness goal.');
    }
    if (!$in((int)($d['workout_days'] ?? 0), $opt['workout_days']))             return $fail(3, 'Please choose how many days a week you\'ll work out.');
    if (!$in((int)($d['workout_time'] ?? 0), $opt['workout_time']))             return $fail(3, 'Please choose a valid session duration.');
    $src = jcCleanAcquisition($d['referral_source'] ?? '', $d['referral_source_other'] ?? '');
    if (!$src['ok']) return $fail(3, $src['message']);
    $c['referral_source']       = $src['source'];
    $c['referral_source_other'] = $src['other'];

    // ── Step 4: PARQ — all 7 answered yes/no ──
    $parq = [];
    for ($i = 1; $i <= 7; $i++) {
        $a = (string)($d['parq'][$i] ?? '');
        if ($a !== 'yes' && $a !== 'no') return $fail(4, "Please answer Yes or No to health question {$i}.");
        $parq[$i] = $a === 'yes' ? 1 : 0;
    }
    $c['parq']    = $parq;
    $c['any_yes'] = (int)(array_sum($parq) > 0);

    // ── Step 5: branch + plan (must be active / offered) ──
    $db = Database::getInstance();
    $branchOk = $db->query("SELECT 1 FROM branches WHERE branch_id = :b AND is_active = 1")->bind(':b', (int)($d['branch_id'] ?? 0))->single();
    if (!$branchOk) return $fail(5, 'Please choose one of the listed branches.');
    // A special offer that ended (or was switched off) while the form was open
    require_once __DIR__ . '/plan_pricing.php';
    if (($offerErr = jcOfferClaimError((int)($d['plan_id'] ?? 0), date('Y-m-d'))) !== null) return $fail(5, $offerErr);
    $planOk = $db->query("SELECT 1 FROM membership_plans mp
                          JOIN payment_configurations pc ON pc.linked_plan_id = mp.plan_id AND pc.is_active = 1
                               AND (pc.is_promo = 0 OR pc.promo_end_date IS NULL OR pc.promo_end_date >= CURDATE())
                          WHERE mp.plan_id = :p AND mp.is_active = 1 LIMIT 1")->bind(':p', (int)($d['plan_id'] ?? 0))->single();
    if (!$planOk) return $fail(5, 'Please choose one of the listed membership plans.');

    // ── Step 6: every T&C item, Risk & Release, privacy, typed signature ──
    $tv = jcActiveTermsVersion();
    if (!$tv || empty($tv['items'])) return $fail(6, 'The Terms & Conditions are unavailable right now. Please try again later.');
    if ((int)($d['terms_version_id'] ?? 0) !== (int)$tv['version_id']) {
        return $fail(6, 'The Terms & Conditions were updated while you were signing up. Please review and tick them again.');
    }
    foreach (array_keys($tv['items']) as $no) {
        if (empty($d['tc'][$no])) return $fail(6, "Please tick Terms & Conditions item {$no} to confirm you have read it.");
    }
    if (empty($d['risk_release_accepted'])) return $fail(6, 'Please tick the box to confirm you have read and agree to the Risk and Release.');
    if (empty($d['terms_accepted']))        return $fail(6, 'Please tick the box to confirm you have read the Privacy Policy and consent to the processing of your health declaration.');
    $sig = trim((string)($d['member_signature'] ?? ''));
    if ($sig === '') return $fail(6, 'Please type your full name as your signature.');
    if (jcNormName($sig) !== jcNormName(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''))) {
        return $fail(6, 'Your typed signature must match your full name (first and last name) exactly.');
    }
    $c['member_signature'] = $sig;
    $c['terms_version']    = $tv;

    // ── Step 7: payment method ──
    if (!$in((string)($d['payment_method'] ?? ''), $opt['payment_method'])) return $fail(7, 'Please choose a payment method.');

    return ['ok' => true, 'step' => 0, 'message' => '', 'clean' => $c];
}
