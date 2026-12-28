<?php
// ============================================
// TRAINER CAPACITY MAINTENANCE
// Used only by cron/update_capacity.php — keeps trainer_capacity fresh as a
// nightly full-recompute safety net, and flags members whose trainer went
// inactive/on leave. Real assignment (auto or manual) happens elsewhere:
// the auto_assign_trainer_to_member stored procedure (registration/approval
// flow) and the brand_ambassador assign/reassign pages. Sessions are booked
// only by trainers (trainer/ajax_trainer_actions.php, action=schedule), and
// booking, moving and cancelling update current_booked_hours inline, so
// this class's job is just to correct any drift once a day.
// ============================================

require_once 'database.php';

class TrainerAssignment {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /**
     * Check for inactive trainers and flag their members for reassignment
     */
    public function checkInactiveTrainers() {
        $inactive_trainers = $this->db->query("SELECT trainer_id FROM trainers
            WHERE is_active = 0 OR trainer_id IN (
                SELECT trainer_id FROM trainer_leaves
                WHERE status = 'Approved' AND CURDATE() BETWEEN start_date AND end_date
            )")
            ->resultSet();

        $affected_members = [];

        foreach ($inactive_trainers as $t) {
            $members = $this->db->query("SELECT member_id FROM members
                WHERE primary_trainer_id = :trainer_id AND assignment_status = 'Assigned'")
                ->bind(':trainer_id', $t['trainer_id'])
                ->resultSet();

            foreach ($members as $m) {
                // Clear primary_trainer_id too, not just the status — the auto-assign
                // procedure only ever considers members whose primary_trainer_id IS NULL,
                // so leaving the old (now-inactive) trainer_id in place permanently
                // excluded these members from ever being auto-reassigned.
                $this->db->query("UPDATE members SET
                    primary_trainer_id = NULL,
                    assignment_status = 'Needs Reassignment',
                    last_assignment_note = 'Trainer became inactive'
                    WHERE member_id = :member_id")
                    ->bind(':member_id', $m['member_id'])
                    ->execute();

                $affected_members[] = $m['member_id'];

                // Log
                $this->db->query("INSERT INTO trainer_assignment_log
                    (member_id, action_type, reason, performed_by)
                    VALUES (:member_id, 'Unassign', 'Trainer became inactive', 1)")
                    ->bind(':member_id', $m['member_id'])
                    ->execute();
            }
        }

        if (!empty($affected_members)) {
            $this->notifyAdminsInactive(count($affected_members));
        }

        return count($affected_members);
    }

    /**
     * Update trainer weekly capacity
     */
    public function updateTrainerCapacity($trainer_id, $week_start = null) {
        if (!$week_start) {
            $week_start = date('Y-m-d', strtotime('monday this week'));
        }

        // Calculate total booked hours for the week
        $total_hours = $this->db->query("SELECT
            COALESCE(SUM(TIMESTAMPDIFF(HOUR, start_time, end_time)), 0) as total_hours
            FROM sessions
            WHERE trainer_id = :trainer_id
            AND session_date BETWEEN :week_start AND DATE_ADD(:week_start, INTERVAL 6 DAY)
            AND status IN ('Scheduled', 'Confirmed', 'Completed')")
            ->bind(':trainer_id', $trainer_id)
            ->bind(':week_start', $week_start)
            ->single()['total_hours'];

        // Upsert capacity record
        $this->db->query("INSERT INTO trainer_capacity
            (trainer_id, week_start_date, current_booked_hours)
            VALUES (:trainer_id, :week_start, :hours)
            ON DUPLICATE KEY UPDATE current_booked_hours = :hours")
            ->bind(':trainer_id', $trainer_id)
            ->bind(':week_start', $week_start)
            ->bind(':hours', $total_hours)
            ->execute();

        return $total_hours;
    }

    private function notifyAdminsInactive($count) {
        $admins = $this->db->query("SELECT user_id FROM users WHERE role_id IN (1, 2)")->resultSet();

        foreach ($admins as $admin) {
            $this->db->query("INSERT INTO notifications
                (user_id, notification_type, subject, message, reference_type)
                VALUES (:user_id, 'In-App', 'Members Need Reassignment',
                :message, 'inactive_trainer')")
                ->bind(':user_id', $admin['user_id'])
                ->bind(':message', "$count members need trainer reassignment due to trainer inactivity")
                ->execute();
        }
    }
}
