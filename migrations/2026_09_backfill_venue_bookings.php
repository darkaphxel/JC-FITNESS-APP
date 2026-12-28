<?php
// ============================================================
// One-time backfill: move existing "Venue:" tagged sessions rows into the
// new venue_bookings table (see 2026_09_venue_bookings.sql).
//
// Run once, from the command line, AFTER the venue_bookings table has been
// created and BEFORE brand_ambassador/sessions_ajax.php goes live:
//   php migrations/2026_09_backfill_venue_bookings.php
//   php migrations/2026_09_backfill_venue_bookings.php --dry-run   (preview only)
//
// Old rows were created by brand_ambassador/sessions.php's create_venue_booking
// handler as:
//   session_type = 'Venue:' . $type . '|' . $title
//   notes        = "[VENUE_BOOKING][BRANCH:{$branch_id}][ORGANIZER:{$organizer}][CAP:{$capacity}] {$notes}"
// attached to an arbitrary real member's member_id (the only way to satisfy
// sessions.member_id's NOT NULL FK). This script reverses that: parses the
// tag back out, writes a clean venue_bookings row, and deletes the original
// sessions row so that member's own session history stops showing it.
// ============================================================

require_once __DIR__ . '/../includes/database.php';

$dry_run = in_array('--dry-run', $argv, true);
$db = Database::getInstance();

$rows = $db->query("SELECT * FROM sessions WHERE session_type LIKE 'Venue:%'")->resultSet();

if (empty($rows)) {
    echo "No legacy venue-booking rows found in sessions. Nothing to do.\n";
    exit(0);
}

echo count($rows) . " legacy venue-booking row(s) found.\n";
$migrated = 0;
$skipped  = 0;

foreach ($rows as $row) {
    // session_type = 'Venue:' . type . '|' . title
    $rest  = substr($row['session_type'], strlen('Venue:'));
    $parts = explode('|', $rest, 2);
    $booking_type = $parts[0] !== '' ? $parts[0] : 'Other Rental';
    $title        = $parts[1] ?? 'Venue Booking';

    // notes = "[VENUE_BOOKING][BRANCH:x][ORGANIZER:y][CAP:z] free text"
    $notes = (string)($row['notes'] ?? '');
    $branch_id = null;
    $organizer = null;
    $capacity  = null;
    $free_text = $notes;

    if (preg_match('/^\[VENUE_BOOKING\]\[BRANCH:(\d+)\]\[ORGANIZER:(.*?)\]\[CAP:(\d*)\]\s?(.*)$/s', $notes, $m)) {
        $branch_id = (int)$m[1];
        $organizer = $m[2] !== '' ? $m[2] : null;
        $capacity  = $m[3] !== '' ? (int)$m[3] : null;
        $free_text = $m[4];
    }

    if (!$branch_id) {
        // Fall back to the branch of the member the row got attached to,
        // rather than dropping data we can't otherwise place.
        $member_branch = $db->query(
            "SELECT u.branch_id FROM members m JOIN users u ON m.user_id = u.user_id WHERE m.member_id = :mid"
        )->bind(':mid', $row['member_id'])->single();
        $branch_id = $member_branch['branch_id'] ?? null;
    }

    if (!$branch_id) {
        echo "  SKIP session_id={$row['session_id']}: could not determine a branch_id.\n";
        $skipped++;
        continue;
    }

    echo "  session_id={$row['session_id']} -> venue_bookings: [{$booking_type}] \"{$title}\" on {$row['session_date']} {$row['start_time']}-{$row['end_time']} (branch {$branch_id})\n";

    if ($dry_run) { $migrated++; continue; }

    try {
        $db->beginTransaction();

        $status = $row['status'] === 'Cancelled' ? 'Cancelled' : ($row['status'] === 'Completed' ? 'Completed' : 'Scheduled');

        $db->query("
            INSERT INTO venue_bookings
                (branch_id, title, booking_type, booking_date, start_time, end_time,
                 organizer, capacity, notes, status, created_by, created_at)
            VALUES
                (:branch_id, :title, :type, :date, :start, :end,
                 :organizer, :capacity, :notes, :status, :created_by, :created_at)
        ")->bind(':branch_id', $branch_id)
          ->bind(':title', $title)
          ->bind(':type', $booking_type)
          ->bind(':date', $row['session_date'])
          ->bind(':start', $row['start_time'])
          ->bind(':end', $row['end_time'])
          ->bind(':organizer', $organizer)
          ->bind(':capacity', $capacity)
          ->bind(':notes', trim($free_text) !== '' ? trim($free_text) : null)
          ->bind(':status', $status)
          ->bind(':created_by', $row['created_by'])
          ->bind(':created_at', $row['created_at'])
          ->execute();

        $db->query("DELETE FROM sessions WHERE session_id = :sid")
           ->bind(':sid', $row['session_id'])->execute();

        $db->commit();
        $migrated++;
    } catch (Exception $e) {
        $db->rollback();
        echo "  FAILED session_id={$row['session_id']}: " . $e->getMessage() . "\n";
        $skipped++;
    }
}

echo "\n" . ($dry_run ? "[dry run] " : "") . "Migrated: {$migrated}, Skipped: {$skipped}\n";
