<?php
// ============================================================
// Daily membership status upkeep — a safety net for the expiry cron.
//
// cron/membership_expiry_notices.php marks memberships whose last paid day has
// passed as 'Expired' (auto_expire_memberships()), sends the reminder emails
// and flags trainer reassignment. Where that cron isn't scheduled (the live
// host, so far), ended memberships stay 'Active' in the database, and the
// dashboards (which count by end date) disagree with Members › Active (which
// counts by status).
//
// jcMembershipStatusUpkeep() runs the cron's FIRST step once a day, from the
// first PM / BA page load — the same UPDATE and nothing else:
//   - no emails: the cron still owns the reminder schedule;
//   - assignment_status is left alone on purpose: moving it off 'Assigned'
//     fires trigger after_trainer_assignment, which cancels the member's
//     upcoming sessions — that stays the cron's decision;
//   - access is unchanged: member/membership_gate.php works from the dates,
//     so the grace period still applies to an 'Expired' status.
// Idempotent: a settings row keeps the day it last ran, and running it twice
// (two staff at once, or the cron as well) changes nothing more.
// ============================================================

require_once __DIR__ . '/database.php';

const JC_UPKEEP_SETTING = 'membership_status_upkeep';

/** Marks ended 'Active' memberships 'Expired', at most once a day. Returns how many it changed. Never throws. */
function jcMembershipStatusUpkeep(): int {
    static $ran = false;
    if ($ran) return 0;
    $ran = true;
    try {
        $db    = Database::getInstance();
        $today = date('Y-m-d');
        $last  = $db->query("SELECT setting_value FROM settings WHERE setting_key = :k")
                    ->bind(':k', JC_UPKEEP_SETTING)->single();
        if ($last && (string)$last['setting_value'] === $today) return 0;

        // membership_end_date is the LAST paid day: the membership ended once it is before today
        $db->query("UPDATE members
                    SET membership_status = 'Expired', payment_status = 'Overdue'
                    WHERE membership_status = 'Active'
                      AND membership_end_date IS NOT NULL
                      AND membership_end_date < CURDATE()")->execute();
        $changed = (int)$db->rowCount();

        $db->query("INSERT INTO settings (setting_key, setting_value, setting_type, description)
                    VALUES (:k, :v, 'text', 'Last day ended memberships were marked Expired (includes/membership_upkeep.php)')
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
           ->bind(':k', JC_UPKEEP_SETTING)->bind(':v', $today)->execute();

        if ($changed > 0) error_log("jcMembershipStatusUpkeep: {$changed} ended membership(s) marked Expired");
        return $changed;
    } catch (Throwable $e) {
        error_log('jcMembershipStatusUpkeep: ' . $e->getMessage());
        return 0;
    }
}
