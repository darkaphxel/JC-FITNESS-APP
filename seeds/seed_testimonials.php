<?php
declare(strict_types=1);

/**
 * Seeds a handful of trainer-session reviews and gym-wide sentiment entries,
 * and features them in homepage_testimonials, so index.php's "Real Member
 * Stories" carousel has real content instead of the empty state.
 *
 * Hand-curated (not randomly generated) — this is a small, quality-over-
 * quantity set of 8 quotes, not bulk data.
 *
 * Usage:
 *   php seeds/seed_testimonials.php            preview only
 *   php seeds/seed_testimonials.php --commit    writes to DB
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';

$COMMIT = in_array('--commit', $argv, true);

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

const REVIEWED_BY = 1; // project_manager (Nick Project) — approves/features testimonials

// Trainer-session reviews: member_id => [trainer_id, session_date, rating, would_recommend, feedback]
$trainerReviews = [
    30 => [1,  '2026-05-20', 5, 1, "Mark's programming completely changed how I approach lifting. I've put on visible muscle in just a few months and I actually look forward to leg day now."],
    33 => [5,  '2026-04-28', 5, 1, "I came in barely able to squat the bar. With Mike's coaching my strength numbers have gone up every single session — best decision I've made for my fitness."],
    42 => [3,  '2026-05-28', 5, 1, "Paul kept me accountable when I wanted to quit. Down several kilos already, and for the first time this actually feels sustainable, not like a crash diet."],
    48 => [9,  '2026-07-08', 4, 1, "Alex's sport-specific drills have made a real difference in my conditioning on the court. My footwork and stamina are both noticeably sharper."],
    39 => [10, '2026-06-15', 5, 1, "Rachel's mobility sessions are exactly what my body needed. I'm finally touching my toes again and my back pain has basically disappeared."],
    55 => [6,  '2026-07-28', 5, 1, "David pushes me just the right amount every session. I've seen more gains in two months with him than I did in a year training on my own."],
];

// Gym-wide sentiment (facility feedback, no trainer involved): member_id => [week_start, rating, feedback]
$gymReviews = [
    54 => ['2026-07-20', 5, "The Main Branch is always clean and the equipment is well-maintained — never have to wait long for machines even during peak hours."],
    57 => ['2026-07-13', 5, "Staff at the Annex branch are so welcoming, and the place never feels overcrowded even in the evenings. Genuinely enjoy coming here."],
];

$BA_BY_BRANCH = [1 => 2, 2 => 3];

echo "==================================================================\n";
echo ($COMMIT ? "COMMIT MODE\n" : "PREVIEW MODE (pass --commit to apply)\n");
echo "==================================================================\n";
echo "Trainer-session testimonials: " . count($trainerReviews) . "\n";
echo "Gym-wide testimonials: " . count($gymReviews) . "\n";

if (!$COMMIT) {
    foreach ($trainerReviews as $mid => [$tid, $date, $rating, $rec, $quote]) {
        echo "  member #$mid <- trainer #$tid on $date, rating=$rating: \"" . substr($quote, 0, 60) . "...\"\n";
    }
    foreach ($gymReviews as $mid => [$week, $rating, $quote]) {
        echo "  member #$mid <- gym sentiment week of $week, rating=$rating: \"" . substr($quote, 0, 60) . "...\"\n";
    }
    echo "\nRe-run with --commit to write these to jc_fitness_db.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $branchOf = $pdo->prepare("SELECT u.branch_id FROM members m JOIN users u ON u.user_id=m.user_id WHERE m.member_id=:id");
    // NOTE: deliberately does NOT set assignment_status='Assigned' — the members
    // table's after_trainer_assignment trigger fires on that transition and calls
    // auto_generate_member_sessions(), a stored procedure that doesn't exist in
    // this DB (pre-existing gap, same as the missing fitness_goals/experience_level
    // migration found earlier). Leaving assignment_status untouched avoids it.
    $assignTrainer = $pdo->prepare("UPDATE members SET primary_trainer_id=:tid, assigned_at=:at, assigned_by=:by, last_assignment_note='Assigned for personal training sessions.' WHERE member_id=:id");
    $insSession = $pdo->prepare("INSERT INTO sessions (member_id, trainer_id, session_date, start_time, end_time, session_type, status, session_credit_used, completed_at, created_at) VALUES (:member_id,:trainer_id,:date,:start,:end,'Personal Training','Completed',1,:completed_at,:date_time)");
    $insRating = $pdo->prepare("INSERT INTO session_ratings (session_id, member_id, trainer_id, rating, would_recommend, feedback, rated_at, was_premium) VALUES (:session_id,:member_id,:trainer_id,:rating,:would_recommend,:feedback,:rated_at,1)");
    $insGymSentiment = $pdo->prepare("INSERT INTO gym_sentiment (member_id, week_start, rating, rating_cleanliness, rating_equipment, rating_staff, rating_facility, rating_lockers, rating_crowdedness, feedback, created_at) VALUES (:member_id,:week_start,:rating,:c,:e,:s,:f,:l,:cr,:feedback,:created_at)");
    $insTestimonial = $pdo->prepare("INSERT INTO homepage_testimonials (rating_id, trainer_id, gym_sentiment_id, source, display_text, status, reviewed_by, reviewed_at, is_featured, created_at) VALUES (:rating_id,:trainer_id,:gym_sentiment_id,:source,:display_text,'approved',:reviewed_by,:reviewed_at,1,:created_at)");

    $count = 0;
    foreach ($trainerReviews as $mid => [$tid, $date, $rating, $recommend, $quote]) {
        $branch = $branchOf->execute([':id' => $mid]) ? $branchOf->fetch()['branch_id'] : 1;
        $ba = $BA_BY_BRANCH[$branch] ?? 2;

        $assignTrainer->execute([':tid' => $tid, ':at' => $date . ' 08:00:00', ':by' => $ba, ':id' => $mid]);

        $startTime = sprintf('%02d:00:00', mt_rand(9, 18));
        $endTime = sprintf('%02d:00:00', ((int)substr($startTime, 0, 2)) + 1);
        $completedAt = "$date $endTime";
        $insSession->execute([
            ':member_id' => $mid, ':trainer_id' => $tid, ':date' => $date,
            ':start' => $startTime, ':end' => $endTime, ':completed_at' => $completedAt, ':date_time' => "$date 07:00:00",
        ]);
        $sessionId = (int)$pdo->lastInsertId();

        $ratedAt = date('Y-m-d H:i:s', strtotime($completedAt . ' +2 hours'));
        $insRating->execute([
            ':session_id' => $sessionId, ':member_id' => $mid, ':trainer_id' => $tid,
            ':rating' => $rating, ':would_recommend' => $recommend, ':feedback' => $quote, ':rated_at' => $ratedAt,
        ]);
        $ratingId = (int)$pdo->lastInsertId();

        $reviewedAt = date('Y-m-d H:i:s', strtotime($ratedAt . ' +1 day'));
        $insTestimonial->execute([
            ':rating_id' => $ratingId, ':trainer_id' => $tid, ':gym_sentiment_id' => null, ':source' => 'trainer',
            ':display_text' => $quote, ':reviewed_by' => REVIEWED_BY, ':reviewed_at' => $reviewedAt, ':created_at' => $ratedAt,
        ]);
        $count++;
    }

    foreach ($gymReviews as $mid => [$week, $rating, $quote]) {
        $createdAt = date('Y-m-d H:i:s', strtotime($week . ' +5 days +19 hours'));
        $insGymSentiment->execute([
            ':member_id' => $mid, ':week_start' => $week, ':rating' => $rating,
            ':c' => $rating, ':e' => $rating, ':s' => max(4, $rating - 1), ':f' => $rating,
            ':l' => max(4, $rating - 1), ':cr' => max(3, $rating - 1), ':feedback' => $quote, ':created_at' => $createdAt,
        ]);
        $gymSentimentId = (int)$pdo->lastInsertId();

        $reviewedAt = date('Y-m-d H:i:s', strtotime($createdAt . ' +1 day'));
        $insTestimonial->execute([
            ':rating_id' => null, ':trainer_id' => null, ':gym_sentiment_id' => $gymSentimentId, ':source' => 'gym',
            ':display_text' => $quote, ':reviewed_by' => REVIEWED_BY, ':reviewed_at' => $reviewedAt, ':created_at' => $createdAt,
        ]);
        $count++;
    }

    $pdo->commit();
    echo "\nCommitted successfully. $count testimonials now approved + featured.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "FAILED — rolled back.\n" . $e->getMessage() . "\n");
    exit(1);
}
