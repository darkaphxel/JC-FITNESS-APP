<?php
declare(strict_types=1);

/**
 * Adds a small, hand-curated batch of August 2026 feedback (trainer session
 * reviews + gym-wide sentiment) so the "Generate Summaries Now" AI summary
 * feature has real August data to summarize, instead of an empty period.
 * Reuses the 6 members already assigned a trainer from seed_testimonials.php.
 *
 * Usage:
 *   php seeds/seed_august_feedback.php            preview only
 *   php seeds/seed_august_feedback.php --commit    writes to DB
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';

$COMMIT = in_array('--commit', $argv, true);

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// member_id => [trainer_id, session_date, start_time, rating, would_recommend, feedback]
$trainerReviews = [
    30 => [1,  '2026-08-12', '10:00:00', 5, 1, "Still loving training with Mark — hit a new bench PR this week and he made sure my form stayed solid the whole set."],
    33 => [5,  '2026-08-14', '11:00:00', 5, 1, "Another solid month with Mike. He adjusted my program when my shoulder felt off instead of just pushing through — really appreciate that."],
    42 => [3,  '2026-08-15', '16:00:00', 4, 1, "Paul switched things up this month to keep me from plateauing and it worked, the scale finally moved again."],
    48 => [9,  '2026-08-19', '09:00:00', 5, 1, "Alex had me doing agility ladder drills this month and I can already feel the difference in my quickness during games."],
    39 => [10, '2026-08-21', '17:00:00', 5, 1, "Rachel introduced some deeper hip-opening stretches this month — my squat depth has genuinely improved."],
    55 => [6,  '2026-08-24', '18:00:00', 4, 1, "David bumped up my volume this month and I'm definitely feeling (and seeing) the difference already."],
];

// member_id => [week_start(Monday), rating, feedback]
$gymReviews = [
    54 => ['2026-08-03', 5, "Equipment's held up well even with the place getting busier lately — still my favorite branch to train at."],
    57 => ['2026-08-10', 5, "Had a great month at the Annex branch, staff remembered my name and always say hi. Small thing but it matters."],
    51 => ['2026-08-17', 4, "Lockers could use a refresh but overall the gym stays clean and I never have trouble finding a mat during my usual hours."],
];

echo "==================================================================\n";
echo ($COMMIT ? "COMMIT MODE\n" : "PREVIEW MODE (pass --commit to apply)\n");
echo "==================================================================\n";
echo "August trainer-session reviews: " . count($trainerReviews) . "\n";
echo "August gym-wide sentiment entries: " . count($gymReviews) . "\n";

if (!$COMMIT) {
    foreach ($trainerReviews as $mid => [$tid, $date, $time, $rating] ) {
        echo "  member #$mid <- trainer #$tid on $date $time, rating=$rating\n";
    }
    foreach ($gymReviews as $mid => [$week, $rating]) {
        echo "  member #$mid <- gym sentiment week of $week, rating=$rating\n";
    }
    echo "\nRe-run with --commit to write these to jc_fitness_db.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $insSession = $pdo->prepare("INSERT INTO sessions (member_id, trainer_id, session_date, start_time, end_time, session_type, status, session_credit_used, completed_at, created_at) VALUES (:member_id,:trainer_id,:date,:start,ADDTIME(:start,'01:00:00'),'Personal Training','Completed',1,:completed_at,:created_at)");
    $insRating = $pdo->prepare("INSERT INTO session_ratings (session_id, member_id, trainer_id, rating, would_recommend, feedback, rated_at, was_premium) VALUES (:session_id,:member_id,:trainer_id,:rating,:would_recommend,:feedback,:rated_at,1)");
    $insGym = $pdo->prepare("INSERT INTO gym_sentiment (member_id, week_start, rating, rating_cleanliness, rating_equipment, rating_staff, rating_facility, rating_lockers, rating_crowdedness, feedback, created_at) VALUES (:member_id,:week_start,:rating,:c,:e,:s,:f,:l,:cr,:feedback,:created_at)");

    foreach ($trainerReviews as $mid => [$tid, $date, $time, $rating, $recommend, $quote]) {
        $completedAt = "$date " . date('H:i:s', strtotime($time) + 3600);
        $insSession->execute([
            ':member_id' => $mid, ':trainer_id' => $tid, ':date' => $date, ':start' => $time,
            ':completed_at' => $completedAt, ':created_at' => "$date 07:00:00",
        ]);
        $sessionId = (int)$pdo->lastInsertId();
        $ratedAt = date('Y-m-d H:i:s', strtotime($completedAt . ' +2 hours'));
        $insRating->execute([
            ':session_id' => $sessionId, ':member_id' => $mid, ':trainer_id' => $tid,
            ':rating' => $rating, ':would_recommend' => $recommend, ':feedback' => $quote, ':rated_at' => $ratedAt,
        ]);
    }

    foreach ($gymReviews as $mid => [$week, $rating, $quote]) {
        $createdAt = date('Y-m-d H:i:s', strtotime($week . ' +5 days +19 hours'));
        $insGym->execute([
            ':member_id' => $mid, ':week_start' => $week, ':rating' => $rating,
            ':c' => $rating, ':e' => $rating, ':s' => max(4, $rating - 1), ':f' => $rating,
            ':l' => max(3, $rating - 1), ':cr' => max(3, $rating - 1), ':feedback' => $quote, ':created_at' => $createdAt,
        ]);
    }

    $pdo->commit();
    echo "\nCommitted successfully.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "FAILED — rolled back.\n" . $e->getMessage() . "\n");
    exit(1);
}
