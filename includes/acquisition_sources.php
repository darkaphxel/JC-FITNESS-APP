<?php
// ============================================================
// JC Fitness — "How did you find us?" (acquisition source)
//
// The one list every form and report uses:
//   online sign-up   login.php → registration_rules.php → Auth::register()  (required)
//   BA Add Member    brand_ambassador/members.php add_member                 (required)
//   BA Edit Member   brand_ambassador/dashboard.php → members.php edit_member (optional —
//                    lets staff record it for members who joined before it was asked)
//   Reports          Acquisition tab (report_functions.php rptAcquisition)
//
// Stored in members.referral_source as the label below. "Other" may carry the
// member's own words in members.referral_source_other (optional, 100 chars).
// NULL = no answer on file (reported as "Not recorded", never guessed from
// registered_from). migrations/2026_09_acquisition_source.sql mapped the
// older option lists (Social Media, Friend/Family, Google Search, …) onto this one.
// ============================================================

const JC_ACQUISITION_SOURCES   = ['Facebook', 'TikTok', 'Instagram', 'Google/Search', 'Friend/Referral', 'Walk-in', 'Other'];
const JC_ACQUISITION_SOCIAL    = ['Facebook', 'TikTok', 'Instagram'];
const JC_ACQUISITION_OTHER     = 'Other';
const JC_ACQUISITION_NONE      = 'Not recorded';
const JC_ACQUISITION_OTHER_MAX = 100;

/**
 * Checks a submitted answer (+ the optional "Other" text).
 * $required = false lets a blank answer through as null (BA Edit Member).
 * The "Other" text is kept only when the answer is Other; it is stored as
 * typed (whitespace collapsed) and escaped on output.
 * Returns ['ok' => bool, 'message' => string, 'source' => ?string, 'other' => ?string].
 */
function jcCleanAcquisition($source, $other, bool $required = true): array {
    $source = trim((string)$source);
    $other  = trim(preg_replace('/\s+/u', ' ', (string)$other));
    $out = function (bool $ok, string $msg, ?string $s = null, ?string $o = null) {
        return ['ok' => $ok, 'message' => $msg, 'source' => $s, 'other' => $o];
    };
    if ($source === '') {
        return $required ? $out(false, 'Please answer "How did you find us?".') : $out(true, '');
    }
    if (!in_array($source, JC_ACQUISITION_SOURCES, true)) {
        return $out(false, 'Please choose one of the listed "How did you find us?" answers.');
    }
    if ($source !== JC_ACQUISITION_OTHER || $other === '') return $out(true, '', $source);
    if (mb_strlen($other) > JC_ACQUISITION_OTHER_MAX) {
        return $out(false, 'The "Other" answer can be up to ' . JC_ACQUISITION_OTHER_MAX . ' characters.');
    }
    return $out(true, '', $source, $other);
}

/** The report bucket for a stored value: a listed answer, "Not recorded" (blank), or Other (anything unlisted). */
function jcAcquisitionBucket(?string $source): string {
    static $canon = null;
    if ($canon === null) $canon = array_combine(array_map('strtolower', JC_ACQUISITION_SOURCES), JC_ACQUISITION_SOURCES);
    $s = trim((string)$source);
    if ($s === '') return JC_ACQUISITION_NONE;
    return $canon[strtolower($s)] ?? JC_ACQUISITION_OTHER;
}

/** Display text: "Facebook", "Other — Flyer at the mall", or "Not recorded" (an unlisted old value shows as "Other — <value>"). */
function jcAcquisitionLabel(?string $source, ?string $other = null): string {
    $bucket = jcAcquisitionBucket($source);
    if ($bucket !== JC_ACQUISITION_OTHER) return $bucket;
    $words = trim((string)$other);
    if ($words === '' && strcasecmp(trim((string)$source), JC_ACQUISITION_OTHER) !== 0) $words = trim((string)$source);
    return $words !== '' ? 'Other — ' . $words : JC_ACQUISITION_OTHER;
}
