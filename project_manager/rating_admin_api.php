<?php
// ============================================================
// PROJECT MANAGER — Rating & Sentiment Admin API (RS-5)
// Place in: E:\xampp\htdocs\JC\project_manager\rating_admin_api.php
//
// AJAX backend for Feedback & Ratings (gym_sentiment.php, trainer_sentiment.php,
// includes/pm_sentiment_tools.php). All actions require the
// project_manager role and are audited via logActivity().
// The testimonial actions below no longer have a PM screen (removed from
// Feedback & Ratings); already-published testimonials still render on the site.
//
// Moderation rules (per spec):
//   - Hiding a rating sets is_hidden/hidden_by/hidden_at ONLY.
//     Original rating data is never altered; hidden rows still count
//     in all analytics (display-only exclusion).
//   - Testimonials are SNAPSHOT copies in homepage_testimonials.
//     Approving/rejecting/featuring never touches session_ratings.
// ============================================================
ob_start();
require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
ob_end_clean();

header('Content-Type: application/json');

if (!$session->isLoggedIn() || $session->getUserRole() !== 'project_manager') {
    echo json_encode(['success' => false, 'message' => 'Not authorized']);
    exit();
}

$db      = Database::getInstance();
$sess    = Session::getInstance();
$user_id = $sess->getUserId();

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── overview: every active trainer + cached performance row ────────
if ($action === 'list_overview') {
    try {
        require_once '../includes/trainer_performance_functions.php';
        echo json_encode(['success' => true, 'trainers' => getActiveTrainerMetrics()]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── ratings list for one trainer (moderation view) ─────────────────
if ($action === 'list_ratings') {
    $trainer_id = (int)($_GET['trainer_id'] ?? 0);
    if (!$trainer_id) { echo json_encode(['success' => false, 'message' => 'Missing trainer_id']); exit(); }
    try {
        $rows = $db->query("
            SELECT sr.rating_id, sr.session_id, sr.rating, sr.feedback,
                   sr.sentiment_label, sr.sentiment_score,
                   sr.is_hidden, sr.was_premium,
                   DATE_FORMAT(sr.rated_at, '%b %d, %Y') AS rated_at,
                   CONCAT(u.first_name, ' ', u.last_name) AS member_name,
                   DATE_FORMAT(s.session_date, '%b %d, %Y') AS session_date,
                   ht.testimonial_id, ht.status AS testimonial_status, ht.is_featured
            FROM session_ratings sr
            JOIN members m ON sr.member_id = m.member_id
            JOIN users u   ON m.user_id    = u.user_id
            JOIN sessions s ON sr.session_id = s.session_id
            LEFT JOIN homepage_testimonials ht ON ht.rating_id = sr.rating_id
            WHERE sr.trainer_id = :tid
            ORDER BY sr.rated_at DESC
            LIMIT 200
        ")->bind(':tid', $trainer_id)->resultSet();
        echo json_encode(['success' => true, 'ratings' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── hide / unhide a rating (display-only; data untouched) ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'hide_rating' || $action === 'unhide_rating')) {
    $rating_id = (int)($_POST['rating_id'] ?? 0);
    if (!$rating_id) { echo json_encode(['success' => false, 'message' => 'Missing rating_id']); exit(); }
    try {
        if ($action === 'hide_rating') {
            $db->query("
                UPDATE session_ratings
                SET is_hidden = 1, hidden_by = :uid, hidden_at = NOW()
                WHERE rating_id = :rid
            ")->bind(':uid', $user_id)->bind(':rid', $rating_id)->execute();
        } else {
            $db->query("
                UPDATE session_ratings
                SET is_hidden = 0, hidden_by = NULL, hidden_at = NULL
                WHERE rating_id = :rid
            ")->bind(':rid', $rating_id)->execute();
        }
        logActivity(strtoupper($action), 'session_ratings', $rating_id);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── promote a rating's feedback to a (pending) testimonial ─────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'promote_testimonial') {
    $rating_id = (int)($_POST['rating_id'] ?? 0);
    if (!$rating_id) { echo json_encode(['success' => false, 'message' => 'Missing rating_id']); exit(); }
    try {
        $r = $db->query("
            SELECT rating_id, trainer_id, feedback, is_hidden
            FROM session_ratings WHERE rating_id = :rid
        ")->bind(':rid', $rating_id)->single();

        if (!$r)                        { echo json_encode(['success' => false, 'message' => 'Rating not found']); exit(); }
        if ((int)$r['is_hidden'] === 1) { echo json_encode(['success' => false, 'message' => 'Hidden ratings cannot become testimonials']); exit(); }
        if (trim((string)$r['feedback']) === '') { echo json_encode(['success' => false, 'message' => 'This rating has no written feedback']); exit(); }

        $dup = $db->query("SELECT testimonial_id FROM homepage_testimonials WHERE rating_id = :rid")
                  ->bind(':rid', $rating_id)->single();
        if ($dup) { echo json_encode(['success' => false, 'message' => 'Already promoted']); exit(); }

        $db->query("
            INSERT INTO homepage_testimonials (rating_id, trainer_id, display_text, status)
            VALUES (:rid, :tid, :text, 'pending')
        ")->bind(':rid',  $rating_id)
          ->bind(':tid',  (int)$r['trainer_id'])
          ->bind(':text', trim($r['feedback']))
          ->execute();
        $new_id = (int)$db->lastInsertId();

        logActivity('PROMOTE_TESTIMONIAL', 'homepage_testimonials', $new_id);
        echo json_encode(['success' => true, 'testimonial_id' => $new_id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── RS-7: promote GYM feedback to a (pending) testimonial ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'promote_gym_testimonial') {
    $gs_id = (int)($_POST['gym_sentiment_id'] ?? 0);
    if (!$gs_id) { echo json_encode(['success' => false, 'message' => 'Missing gym_sentiment_id']); exit(); }
    try {
        $g = $db->query("SELECT gym_sentiment_id, feedback FROM gym_sentiment WHERE gym_sentiment_id = :id")
                ->bind(':id', $gs_id)->single();
        if (!$g) { echo json_encode(['success' => false, 'message' => 'Feedback not found']); exit(); }
        if (trim((string)$g['feedback']) === '') { echo json_encode(['success' => false, 'message' => 'No written feedback to publish']); exit(); }

        $dup = $db->query("SELECT testimonial_id FROM homepage_testimonials WHERE gym_sentiment_id = :id")
                  ->bind(':id', $gs_id)->single();
        if ($dup) { echo json_encode(['success' => false, 'message' => 'Already promoted']); exit(); }

        $db->query("
            INSERT INTO homepage_testimonials (gym_sentiment_id, source, display_text, status)
            VALUES (:id, 'gym', :text, 'pending')
        ")->bind(':id', $gs_id)->bind(':text', trim($g['feedback']))->execute();
        $new_id = (int)$db->lastInsertId();

        logActivity('PROMOTE_GYM_TESTIMONIAL', 'homepage_testimonials', $new_id);
        echo json_encode(['success' => true, 'testimonial_id' => $new_id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'RS-7 migration not run yet? ' . $e->getMessage()]);
    }
    exit();
}

// ── testimonials list by status ─────────────────────────────────────
if ($action === 'list_testimonials') {
    $status = $_GET['status'] ?? 'pending';
    if (!in_array($status, ['pending', 'approved', 'rejected'], true)) $status = 'pending';
    try {
        // LEFT joins: trainer testimonials have rating_id/trainer_id,
        // gym testimonials (RS-7) have gym_sentiment_id instead.
        $rows = $db->query("
            SELECT ht.testimonial_id, ht.rating_id, ht.display_text, ht.status,
                   ht.is_featured,
                   COALESCE(ht.source, 'trainer') AS source,
                   DATE_FORMAT(ht.created_at, '%b %d, %Y') AS created_at,
                   DATE_FORMAT(ht.reviewed_at, '%b %d, %Y') AS reviewed_at,
                   CONCAT(u.first_name, ' ', u.last_name) AS trainer_name,
                   COALESCE(sr.rating, gs.rating) AS rating
            FROM homepage_testimonials ht
            LEFT JOIN trainers t ON ht.trainer_id = t.trainer_id
            LEFT JOIN users u    ON t.user_id     = u.user_id
            LEFT JOIN session_ratings sr ON ht.rating_id = sr.rating_id
            LEFT JOIN gym_sentiment gs   ON ht.gym_sentiment_id = gs.gym_sentiment_id
            WHERE ht.status = :st
            ORDER BY ht.created_at DESC
        ")->bind(':st', $status)->resultSet();
        echo json_encode(['success' => true, 'testimonials' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── approve / reject a testimonial ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'review_testimonial') {
    $testimonial_id = (int)($_POST['testimonial_id'] ?? 0);
    $decision       = $_POST['decision'] ?? '';
    if (!$testimonial_id || !in_array($decision, ['approved', 'rejected'], true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid review data']); exit();
    }
    try {
        // Rejecting also un-features (a rejected quote must never render)
        $db->query("
            UPDATE homepage_testimonials
            SET status = :st,
                reviewed_by = :uid,
                reviewed_at = NOW(),
                is_featured = IF(:st2 = 'rejected', 0, is_featured)
            WHERE testimonial_id = :id
        ")->bind(':st',  $decision)
          ->bind(':uid', $user_id)
          ->bind(':st2', $decision)
          ->bind(':id',  $testimonial_id)
          ->execute();

        logActivity('TESTIMONIAL_' . strtoupper($decision), 'homepage_testimonials', $testimonial_id);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── feature / unfeature an APPROVED testimonial on the homepage ────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'feature_testimonial') {
    $testimonial_id = (int)($_POST['testimonial_id'] ?? 0);
    $featured       = (int)($_POST['featured'] ?? 0) ? 1 : 0;
    if (!$testimonial_id) { echo json_encode(['success' => false, 'message' => 'Missing testimonial_id']); exit(); }
    try {
        if ($featured) {
            $chk = $db->query("SELECT status FROM homepage_testimonials WHERE testimonial_id = :id")
                      ->bind(':id', $testimonial_id)->single();
            if (!$chk || $chk['status'] !== 'approved') {
                echo json_encode(['success' => false, 'message' => 'Only approved testimonials can be featured']); exit();
            }
        }
        $db->query("UPDATE homepage_testimonials SET is_featured = :f WHERE testimonial_id = :id")
           ->bind(':f', $featured)->bind(':id', $testimonial_id)->execute();

        logActivity($featured ? 'FEATURE_TESTIMONIAL' : 'UNFEATURE_TESTIMONIAL', 'homepage_testimonials', $testimonial_id);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── GAP FIX: weekly gym sentiment analytics (separate from trainers) ─
if ($action === 'gym_overview') {
    try {
        // Optional branch scope — gym_sentiment has no branch column itself,
        // only reachable via member_id -> members.user_id -> users.branch_id
        // (same join fiAggregateGymFeedback()/fiWeeklyGymModerationBreakdown()
        // use). 0/absent = gym-wide, unchanged prior behavior.
        $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
        $branchJoin  = $branch_id !== null ? "JOIN members m2 ON gs.member_id = m2.member_id JOIN users u2 ON m2.user_id = u2.user_id" : "";
        $branchWhere = $branch_id !== null ? "AND u2.branch_id = :branch_id" : "";

        // Last 8 ISO weeks: volume, avg rating, sentiment split
        require_once '../includes/feedback_intelligence.php';
        $weeks = fiWeeklyGymModerationBreakdown(8, $branch_id);
        // Last 12 calendar months — same shape, powers the Monthly trend view
        $months = fiMonthlyGymModerationBreakdown(12, $branch_id);

        // Response rate: this week's submissions vs active members (both
        // scoped to the same branch so the % stays meaningful per-branch)
        $this_week = date('Y-m-d', strtotime(date('o') . '-W' . date('W') . '-1'));
        $twQ = $db->query("
            SELECT COUNT(*) AS c FROM gym_sentiment gs {$branchJoin}
            WHERE gs.week_start = :ws {$branchWhere}
        ")->bind(':ws', $this_week);
        if ($branch_id !== null) $twQ->bind(':branch_id', $branch_id);
        $tw = $twQ->single();

        $amQ = $db->query("
            SELECT COUNT(*) AS c FROM members m
            JOIN users u ON m.user_id = u.user_id
            WHERE m.membership_status = 'Active'" . ($branch_id !== null ? " AND u.branch_id = :branch_id" : "")
        );
        if ($branch_id !== null) $amQ->bind(':branch_id', $branch_id);
        $am = $amQ->single();

        // Recent written feedback with sentiment + testimonial state (RS-7).
        // branch_name always included (not just when filtered) so the "All
        // branches" view can still show which branch each entry came from.
        $recentQ = $db->query("
            SELECT gs.gym_sentiment_id, gs.rating, gs.feedback, gs.sentiment_label, gs.sentiment_score,
                   DATE_FORMAT(gs.created_at, '%b %d, %Y') AS created_at,
                   gs.week_start, b.branch_name,
                   gs.is_suspicious, gs.suspicious_reasons,
                   ht.testimonial_id, ht.status AS testimonial_status, ht.is_featured
            FROM gym_sentiment gs
            JOIN members m3 ON gs.member_id = m3.member_id
            JOIN users u3 ON m3.user_id = u3.user_id
            LEFT JOIN branches b ON u3.branch_id = b.branch_id
            LEFT JOIN homepage_testimonials ht ON ht.gym_sentiment_id = gs.gym_sentiment_id
            WHERE gs.feedback IS NOT NULL AND gs.feedback != ''"
            . ($branch_id !== null ? " AND u3.branch_id = :branch_id" : "") . "
            ORDER BY gs.created_at DESC
            LIMIT 100
        ");
        if ($branch_id !== null) $recentQ->bind(':branch_id', $branch_id);
        $recent = $recentQ->resultSet();

        echo json_encode([
            'success'         => true,
            'weeks'           => $weeks,
            'months'          => $months,
            'this_week'       => $this_week,
            'this_week_count' => (int)($tw['c'] ?? 0),
            'active_members'  => (int)($am['c'] ?? 0),
            'recent'          => $recent,
            'branches'        => getBranches(true),
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Gym sentiment tables not ready: ' . $e->getMessage()]);
    }
    exit();
}

// ── RS-8: Transformations management (before/after gallery) ────────
if ($action === 'list_transformations') {
    try {
        $rows = $db->query("
            SELECT transformation_id, display_name, before_path, after_path,
                   result_label, duration_label, quote, is_published, display_order,
                   DATE_FORMAT(created_at, '%b %d, %Y') AS created_at
            FROM member_transformations
            ORDER BY display_order ASC, created_at DESC
        ")->resultSet();
        echo json_encode(['success' => true, 'items' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'RS-8 migration not run yet? ' . $e->getMessage()]);
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add_transformation') {
    $name     = trim($_POST['display_name']   ?? '');
    $before   = trim($_POST['before_path']    ?? '');
    $after    = trim($_POST['after_path']     ?? '');
    $result   = trim($_POST['result_label']   ?? '');
    $duration = trim($_POST['duration_label'] ?? '');
    $quote    = trim($_POST['quote']          ?? '');

    if ($name === '' || $before === '' || $after === '') {
        echo json_encode(['success' => false, 'message' => 'Name, before photo, and after photo are required']); exit();
    }
    try {
        $db->query("
            INSERT INTO member_transformations
                (display_name, before_path, after_path, result_label, duration_label, quote, is_published, created_by)
            VALUES (:n, :b, :a, :r, :d, :q, 0, :uid)
        ")->bind(':n', $name)->bind(':b', $before)->bind(':a', $after)
          ->bind(':r', $result !== '' ? $result : null)
          ->bind(':d', $duration !== '' ? $duration : null)
          ->bind(':q', $quote !== '' ? $quote : null)
          ->bind(':uid', $user_id)->execute();
        $new_id = (int)$db->lastInsertId();
        logActivity('ADD_TRANSFORMATION', 'member_transformations', $new_id);
        echo json_encode(['success' => true, 'transformation_id' => $new_id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'RS-8 migration not run yet? ' . $e->getMessage()]);
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'toggle_transformation') {
    $id = (int)($_POST['transformation_id'] ?? 0);
    if (!$id) { echo json_encode(['success' => false, 'message' => 'Missing id']); exit(); }
    try {
        $db->query("UPDATE member_transformations SET is_published = NOT is_published WHERE transformation_id = :id")
           ->bind(':id', $id)->execute();
        logActivity('TOGGLE_TRANSFORMATION', 'member_transformations', $id);
        echo json_encode(['success' => true]);
    } catch (Exception $e) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_transformation') {
    $id = (int)($_POST['transformation_id'] ?? 0);
    if (!$id) { echo json_encode(['success' => false, 'message' => 'Missing id']); exit(); }
    try {
        $db->query("DELETE FROM member_transformations WHERE transformation_id = :id")
           ->bind(':id', $id)->execute();
        logActivity('DELETE_TRANSFORMATION', 'member_transformations', $id);
        echo json_encode(['success' => true]);
    } catch (Exception $e) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); }
    exit();
}

// ============================================================
// Feedback Intelligence enhancement — admin analytics + suspicious queue.
// Shares includes/feedback_intelligence.php with trainer/feedback_api.php
// so the analysis logic lives in one place, not duplicated per portal.
// Admin retains full member identity per the unchanged visibility rule
// (only the trainer-facing API anonymizes).
// ============================================================

// ── trainer rankings: composite score + 30-day delta -> top improving/declining ──
if ($action === 'trainer_rankings') {
    try {
        require_once '../includes/trainer_performance_functions.php';
        $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;

        // Base roster + cached trainer_ratings via the shared helper —
        // composite_30d_ago isn't part of that helper's shape (it's specific
        // to this ranking view), so it stays a separate targeted query,
        // merged onto the roster below by trainer_id.
        $rows = getActiveTrainerMetrics($branch_id);

        $snapQ = $db->query("
            SELECT t.trainer_id,
                   (SELECT tps.composite_score FROM trainer_performance_snapshots tps
                    WHERE tps.trainer_id = t.trainer_id AND tps.snapshot_date <= CURDATE() - INTERVAL 30 DAY
                    ORDER BY tps.snapshot_date DESC LIMIT 1) AS composite_30d_ago
            FROM trainers t
            WHERE t.is_active = 1"
            . ($branch_id !== null ? " AND t.branch_id = :branch_id" : "") . "
        ");
        if ($branch_id !== null) $snapQ->bind(':branch_id', $branch_id);
        $composite30dByTrainer = array_column($snapQ->resultSet(), 'composite_30d_ago', 'trainer_id');

        foreach ($rows as &$r) {
            $r['composite_30d_ago'] = $composite30dByTrainer[$r['trainer_id']] ?? null;
            $r['delta_30d'] = ($r['composite_score'] !== null && $r['composite_30d_ago'] !== null)
                ? round((float)$r['composite_score'] - (float)$r['composite_30d_ago'], 2)
                : null;
        }
        unset($r);

        usort($rows, function ($a, $b) { return ($b['composite_score'] ?? -1) <=> ($a['composite_score'] ?? -1); });

        $improving = array_values(array_filter($rows, function ($r) { return $r['delta_30d'] !== null && $r['delta_30d'] > 0; }));
        usort($improving, function ($a, $b) { return $b['delta_30d'] <=> $a['delta_30d']; });

        $declining = array_values(array_filter($rows, function ($r) { return $r['delta_30d'] !== null && $r['delta_30d'] < 0; }));
        usort($declining, function ($a, $b) { return $a['delta_30d'] <=> $b['delta_30d']; });

        echo json_encode([
            'success'        => true,
            'rankings'       => $rows,
            'top_improving'  => array_slice($improving, 0, 5),
            'top_declining'  => array_slice($declining, 0, 5),
            'has_trend_data' => (bool)array_filter($rows, function ($r) { return $r['composite_30d_ago'] !== null; }),
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── per-trainer composite-score history, for the roster's trend sparklines ──
if ($action === 'trainer_snapshot_history') {
    $days = max(7, min(180, (int)($_GET['days'] ?? 90)));
    $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
    try {
        $q = $db->query("
            SELECT tps.trainer_id, tps.snapshot_date, tps.composite_score
            FROM trainer_performance_snapshots tps
            JOIN trainers t ON tps.trainer_id = t.trainer_id
            WHERE t.is_active = 1 AND tps.snapshot_date >= CURDATE() - INTERVAL :days DAY"
            . ($branch_id !== null ? " AND t.branch_id = :branch_id" : "") . "
            ORDER BY tps.trainer_id ASC, tps.snapshot_date ASC
        ")->bind(':days', $days);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        $rows = $q->resultSet();

        $byTrainer = [];
        foreach ($rows as $r) {
            $byTrainer[(int)$r['trainer_id']][] = [
                'date'            => $r['snapshot_date'],
                'composite_score' => $r['composite_score'] !== null ? (float)$r['composite_score'] : null,
            ];
        }
        echo json_encode(['success' => true, 'history' => $byTrainer]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── gym-wide sentiment trend (week/month/quarter/year) ─────────────
if ($action === 'gym_trend') {
    $granularity = $_GET['granularity'] ?? 'month';
    if (!in_array($granularity, ['week', 'month', 'quarter', 'year'], true)) $granularity = 'month';
    $periods = max(4, min(24, (int)($_GET['periods'] ?? 12)));
    $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
    require_once '../includes/feedback_intelligence.php';
    try {
        $series    = fiTrendSeries('gym_sentiment', $granularity, $periods, null, $branch_id);
        $direction = fiTrendDirection($series, 'avg_rating');
        echo json_encode(['success' => true, 'series' => $series, 'direction' => $direction]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── which calendar months actually have gym_sentiment submissions —
// powers the Gym Sentiment Trend chart's "jump to a specific month"
// picker (fiGymMonthPicker). Branch-scoped exactly like gym_trend above,
// so the option list never offers a month that has zero data for the
// currently-selected branch. ─────────────────────────────────────────
if ($action === 'gym_trend_months') {
    $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
    try {
        $branchJoin  = $branch_id !== null ? "JOIN members m ON gs.member_id = m.member_id JOIN users u ON m.user_id = u.user_id" : "";
        $branchWhere = $branch_id !== null ? "AND u.branch_id = :branch_id" : "";
        $q = $db->query("
            SELECT DATE_FORMAT(gs.created_at, '%Y-%m-01') AS month_start, COUNT(*) AS volume
            FROM gym_sentiment gs
            {$branchJoin}
            WHERE 1=1 {$branchWhere}
            GROUP BY month_start
            ORDER BY month_start DESC
        ");
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        $rows = $q->resultSet();
        $months = array_map(function ($r) {
            return [
                'value'  => date('Y-m', strtotime($r['month_start'])),
                'label'  => date('F Y', strtotime($r['month_start'])),
                'volume' => (int)$r['volume'],
            ];
        }, $rows);
        echo json_encode(['success' => true, 'months' => $months]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── gym sentiment trend, one specific calendar month, sub-divided by day
// or week — the "jump to a specific month" counterpart to gym_trend
// above (which is always a trailing-N-periods-from-today window and
// can't express "just August"). Uses fiTrendSeriesForPeriod(), a
// separate function from fiTrendSeries() so the trailing-window
// behavior other callers (trainer dashboard) rely on is untouched. ──
if ($action === 'gym_trend_month') {
    $month = preg_replace('/[^0-9\-]/', '', $_GET['month'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        echo json_encode(['success' => false, 'message' => 'Invalid or missing month']);
        exit();
    }
    $granularity = in_array($_GET['granularity'] ?? '', ['day', 'week'], true) ? $_GET['granularity'] : 'week';
    $branch_id   = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
    $period_start = $month . '-01';
    $period_end   = date('Y-m-t', strtotime($period_start));
    require_once '../includes/feedback_intelligence.php';
    try {
        $series = fiTrendSeriesForPeriod('gym_sentiment', $granularity, $period_start, $period_end, null, $branch_id);
        echo json_encode(['success' => true, 'month' => $month, 'granularity' => $granularity, 'series' => $series]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── most-mentioned complaints/compliments, trainer-wide or gym-wide ─
if ($action === 'top_themes') {
    $scope = $_GET['scope'] ?? 'trainer';
    if (!in_array($scope, ['trainer', 'gym'], true)) $scope = 'trainer';
    $days  = max(7, min(365, (int)($_GET['days'] ?? 90)));
    $start = date('Y-m-d', strtotime("-{$days} days"));
    $end   = date('Y-m-d');
    $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
    require_once '../includes/feedback_intelligence.php';
    try {
        if ($scope === 'gym') {
            $agg = fiAggregateGymFeedback($start, $end, $branch_id);
        } else {
            $branchJoin  = $branch_id !== null ? "JOIN trainers t ON sr.trainer_id = t.trainer_id" : "";
            $branchWhere = $branch_id !== null ? "AND t.branch_id = :branch_id" : "";
            $q = $db->query("
                SELECT sr.rating, sr.member_id, sr.rated_at AS entry_date,
                       sr.rating_communication   AS communication,
                       sr.rating_professionalism AS professionalism,
                       sr.rating_knowledge       AS knowledge,
                       sr.rating_motivation      AS motivation,
                       sr.rating_effectiveness   AS effectiveness,
                       sr.rating_punctuality     AS punctuality,
                       sr.rating_safety          AS safety,
                       sr.would_recommend, sr.feedback, sr.sentiment_label, sr.emotion_label
                FROM session_ratings sr
                {$branchJoin}
                WHERE sr.rated_at >= :start AND sr.rated_at < DATE_ADD(:end, INTERVAL 1 DAY) AND sr.is_hidden = 0
                {$branchWhere}
            ")->bind(':start', $start)->bind(':end', $end);
            if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
            $rows = $q->resultSet();
            $agg = fiBuildAggregate($rows, FI_TRAINER_THEMES, $start, $end);
        }
        echo json_encode([
            'success'                => true,
            'scope'                  => $scope,
            'period_start'           => $start,
            'period_end'             => $end,
            'volume'                 => $agg['volume'],
            'strengths'              => $agg['strengths'],
            'weaknesses'             => $agg['weaknesses'],
            'recurring_complaints'   => $agg['recurring_complaints'],
            'recurring_compliments'  => $agg['recurring_compliments'],
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── which periods actually have a stored AI summary (gym or one
// trainer) — powers the Monthly Summary card's month picker
// (fiSummaryMonthPicker). Only returns periods that were actually
// generated; never invents or backfills a period that has no row. ──
if ($action === 'monthly_summary_periods') {
    $scope      = $_GET['scope'] ?? 'gym';
    $trainer_id = isset($_GET['trainer_id']) ? (int)$_GET['trainer_id'] : 0;
    try {
        if ($scope === 'trainer' && $trainer_id > 0) {
            $rows = $db->query("
                SELECT period_start, source_review_count
                FROM ai_feedback_summaries
                WHERE scope = 'trainer' AND trainer_id = :tid AND period_type = 'month'
                ORDER BY period_start DESC
            ")->bind(':tid', $trainer_id)->resultSet();
        } else {
            $rows = $db->query("
                SELECT period_start, source_review_count
                FROM ai_feedback_summaries
                WHERE scope = 'gym' AND period_type = 'month'
                ORDER BY period_start DESC
            ")->resultSet();
        }
        $periods = array_map(function ($r) {
            return [
                'value'        => date('Y-m', strtotime($r['period_start'])),
                'label'        => date('F Y', strtotime($r['period_start'])),
                'has_feedback' => (int)$r['source_review_count'] > 0,
            ];
        }, $rows);
        echo json_encode(['success' => true, 'periods' => $periods]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── latest AI-generated monthly summary (gym or one trainer) ───────
if ($action === 'monthly_summary') {
    $scope      = $_GET['scope'] ?? 'gym';
    $trainer_id = isset($_GET['trainer_id']) ? (int)$_GET['trainer_id'] : 0;
    // Optional: the Monthly Summary card's month picker asks for one
    // specific past period instead of "most recent with feedback" — only
    // accepted in exact YYYY-MM-01 shape, matching how period_start is
    // always stored.
    $period_start = (isset($_GET['period_start']) && preg_match('/^\d{4}-\d{2}-01$/', $_GET['period_start'])) ? $_GET['period_start'] : null;
    try {
        // Prefer the most recent period that actually HAS feedback over the
        // most recent period that merely EXISTS: fiGenerateSummariesForActivePeriods()
        // always (re)generates a row for the current calendar month even when
        // it has 0 submissions so far, and a plain "newest row" pick would then
        // surface that empty shell over a real, recent period with content —
        // reading as "no feedback" for a trainer/gym that plainly has some.
        // This ordering is skipped when a specific $period_start was requested:
        // the user picked that exact month, so there's no "most recent" to prefer.
        $periodWhere = $period_start !== null ? "AND period_start = :pstart" : "";
        $periodOrder = $period_start !== null ? "period_start DESC" : "(source_review_count > 0) DESC, period_start DESC";
        if ($scope === 'trainer' && $trainer_id > 0) {
            $q = $db->query("
                SELECT summary_text, strengths, weaknesses, top_complaints, top_compliments,
                       recommendations, category_averages, sentiment_pct, would_recommend_pct,
                       verdict, verdict_note, summary_source, source_review_count, period_start, period_end, generated_at
                FROM ai_feedback_summaries
                WHERE scope = 'trainer' AND trainer_id = :tid AND period_type = 'month' {$periodWhere}
                ORDER BY {$periodOrder} LIMIT 1
            ")->bind(':tid', $trainer_id);
            if ($period_start !== null) $q->bind(':pstart', $period_start);
            $summary = $q->single();
        } else {
            $q = $db->query("
                SELECT summary_text, strengths, weaknesses, top_complaints, top_compliments,
                       recommendations, category_averages, sentiment_pct, would_recommend_pct,
                       verdict, verdict_note, summary_source, source_review_count, period_start, period_end, generated_at
                FROM ai_feedback_summaries
                WHERE scope = 'gym' AND period_type = 'month' {$periodWhere}
                ORDER BY {$periodOrder} LIMIT 1
            ");
            if ($period_start !== null) $q->bind(':pstart', $period_start);
            $summary = $q->single();
        }
        if ($summary) {
            foreach (['strengths', 'weaknesses', 'top_complaints', 'top_compliments', 'recommendations'] as $k) {
                $summary[$k] = json_decode($summary[$k] ?? '[]', true) ?: [];
            }
            // Objects (not lists) — decode to assoc arrays, default to empty
            // object shape so the chart JS can treat "no snapshot yet" (rows
            // generated before this migration) the same as "no data this period".
            $summary['category_averages'] = json_decode($summary['category_averages'] ?? '{}', true) ?: [];
            $summary['sentiment_pct']     = json_decode($summary['sentiment_pct'] ?? '{}', true) ?: [];
            // So the UI can always say WHICH period it's showing — critical now that
            // it may silently be a past period rather than the current calendar month.
            $summary['is_current_period'] = ($summary['period_start'] === date('Y-m-01'));
        }
        echo json_encode(['success' => true, 'summary' => $summary ?: null]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── live-computed chart numbers for a summary's period — reuses the exact
// same aggregate functions fiGenerateAndSaveSummary() calls, just without
// writing a new row or calling the LLM. Powers the Monthly Summary card's
// "View Live Data" toggle so a PM can see current numbers even when the
// last generated snapshot is stale, without regenerating (and overwriting)
// the AI-written prose. ──
if ($action === 'monthly_summary_live') {
    require_once '../includes/feedback_intelligence.php';
    $scope       = $_GET['scope'] ?? 'gym';
    $trainer_id  = isset($_GET['trainer_id']) ? (int)$_GET['trainer_id'] : 0;
    $period_start = $_GET['period_start'] ?? date('Y-m-01');
    $period_end   = $_GET['period_end'] ?? date('Y-m-t');
    try {
        $aggregate = ($scope === 'trainer' && $trainer_id > 0)
            ? fiAggregateTrainerFeedback($trainer_id, $period_start, $period_end)
            : fiAggregateGymFeedback($period_start, $period_end);

        echo json_encode([
            'success'             => true,
            'category_averages'   => $aggregate['category_averages'],
            'sentiment_pct'       => $aggregate['sentiment_pct'],
            'would_recommend_pct' => $aggregate['would_recommend_pct'],
            'volume'              => $aggregate['volume'],
            'computed_at'         => date('c'),
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── suspicious feedback review queue (admin-only; full identity retained) ─
if ($action === 'suspicious_queue') {
    try {
        // branch_name always included (trainer-source keyed by the trainer's
        // branch, gym-source by the member's branch) so a PM can spot
        // clustering — e.g. "3 of 4 pending items are all Annex" — without
        // this queue ever being filtered/hidden by the page's branch filter
        // (a review queue must never let something silently drop from view).
        $tr = $db->query("
            SELECT 'trainer' AS source, sr.rating_id AS id, sr.rating, sr.feedback, sr.suspicious_reasons,
                   sr.suspicious_reviewed_by, sr.suspicious_reviewed_at,
                   DATE_FORMAT(sr.rated_at, '%b %d, %Y %h:%i %p') AS submitted_at,
                   CONCAT(u.first_name, ' ', u.last_name) AS member_name,
                   CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
                   b.branch_name
            FROM session_ratings sr
            JOIN members m   ON sr.member_id  = m.member_id
            JOIN users u     ON m.user_id     = u.user_id
            JOIN trainers t  ON sr.trainer_id = t.trainer_id
            JOIN users tu    ON t.user_id     = tu.user_id
            LEFT JOIN branches b ON t.branch_id = b.branch_id
            WHERE sr.is_suspicious = 1
            ORDER BY sr.suspicious_reviewed_at IS NULL DESC, sr.rated_at DESC
            LIMIT 100
        ")->resultSet();

        // Gym check-ins are anonymous to staff (includes/gym_feedback.php): no name, and a date
        // without the time (a time could be matched against the gate log).
        $gym = $db->query("
            SELECT 'gym' AS source, gs.gym_sentiment_id AS id, gs.rating, gs.feedback, gs.suspicious_reasons,
                   gs.suspicious_reviewed_by, gs.suspicious_reviewed_at,
                   DATE_FORMAT(gs.created_at, '%b %d, %Y') AS submitted_at,
                   'Anonymous member' AS member_name,
                   NULL AS trainer_name,
                   b.branch_name
            FROM gym_sentiment gs
            JOIN members m ON gs.member_id = m.member_id
            JOIN users u   ON m.user_id    = u.user_id
            LEFT JOIN branches b ON u.branch_id = b.branch_id
            WHERE gs.is_suspicious = 1
            ORDER BY gs.suspicious_reviewed_at IS NULL DESC, gs.created_at DESC
            LIMIT 100
        ")->resultSet();

        echo json_encode(['success' => true, 'items' => array_merge($tr, $gym)]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── mark a suspicious item reviewed (never clears the flag/history — mirrors hide_rating's non-destructive philosophy) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'dismiss_suspicious') {
    $source = $_POST['source'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);
    if (!$id || !in_array($source, ['trainer', 'gym'], true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid request']); exit();
    }
    $table = $source === 'gym' ? 'gym_sentiment' : 'session_ratings';
    $pk    = $source === 'gym' ? 'gym_sentiment_id' : 'rating_id';
    try {
        $db->query("
            UPDATE {$table} SET suspicious_reviewed_by = :uid, suspicious_reviewed_at = NOW()
            WHERE {$pk} = :id
        ")->bind(':uid', $user_id)->bind(':id', $id)->execute();
        logActivity('DISMISS_SUSPICIOUS', $table, $id);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── feedback participation: submission rate vs active membership ───
if ($action === 'feedback_participation') {
    try {
        // Branch scope: "of OUR branch's active members, how many gave
        // feedback this month" — keyed off the giving member's own branch,
        // same as fiAggregateGymFeedback()'s convention.
        $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
        $monthStart = date('Y-m-01');

        $amQ = $db->query("SELECT COUNT(*) AS c FROM members m JOIN users u ON m.user_id = u.user_id WHERE m.membership_status = 'Active'" . ($branch_id !== null ? " AND u.branch_id = :branch_id" : ""));
        if ($branch_id !== null) $amQ->bind(':branch_id', $branch_id);
        $activeMembers = (int)($amQ->single()['c'] ?? 0);

        $trainerPQ = $db->query("
            SELECT COUNT(DISTINCT sr.member_id) AS c FROM session_ratings sr
            JOIN members m ON sr.member_id = m.member_id JOIN users u ON m.user_id = u.user_id
            WHERE sr.rated_at >= :s" . ($branch_id !== null ? " AND u.branch_id = :branch_id" : "")
        )->bind(':s', $monthStart);
        if ($branch_id !== null) $trainerPQ->bind(':branch_id', $branch_id);
        $trainerP = (int)($trainerPQ->single()['c'] ?? 0);

        $gymPQ = $db->query("
            SELECT COUNT(DISTINCT gs.member_id) AS c FROM gym_sentiment gs
            JOIN members m ON gs.member_id = m.member_id JOIN users u ON m.user_id = u.user_id
            WHERE gs.created_at >= :s" . ($branch_id !== null ? " AND u.branch_id = :branch_id" : "")
        )->bind(':s', $monthStart);
        if ($branch_id !== null) $gymPQ->bind(':branch_id', $branch_id);
        $gymP = (int)($gymPQ->single()['c'] ?? 0);

        echo json_encode([
            'success'                        => true,
            'active_members'                 => $activeMembers,
            'trainer_feedback_participants'  => $trainerP,
            'trainer_participation_pct'      => $activeMembers > 0 ? round(100 * $trainerP / $activeMembers, 1) : null,
            'gym_feedback_participants'      => $gymP,
            'gym_participation_pct'          => $activeMembers > 0 ? round(100 * $gymP / $activeMembers, 1) : null,
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── negative feedback alerts + positive feedback highlights (recent, admin-only) ──
if ($action === 'feedback_alerts') {
    try {
        // Branch scope: trainer-source alerts filter by the TRAINER's branch
        // (matches getActiveTrainerMetrics()/top_themes — "this trainer
        // belongs to this branch"); gym-source alerts filter by the
        // MEMBER's branch (gym feedback has no trainer to key off of).
        $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
        $trainerBranchWhere = $branch_id !== null ? "AND t.branch_id = :branch_id" : "";
        $gymBranchWhere     = $branch_id !== null ? "AND u.branch_id = :branch_id" : "";

        $negQ = $db->query("
            SELECT 'trainer' AS source, sr.rating_id AS id, m.member_id AS member_id, sr.rating, sr.feedback, sr.sentiment_label, sr.sentiment_score,
                   DATE_FORMAT(sr.rated_at, '%b %d, %Y') AS date,
                   CONCAT(u.first_name, ' ', u.last_name) AS member_name,
                   CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
                   b.branch_name AS branch_name
            FROM session_ratings sr
            JOIN members m  ON sr.member_id  = m.member_id
            JOIN users u    ON m.user_id     = u.user_id
            JOIN trainers t ON sr.trainer_id = t.trainer_id
            JOIN users tu   ON t.user_id     = tu.user_id
            LEFT JOIN branches b ON t.branch_id = b.branch_id
            WHERE sr.is_hidden = 0 AND (sr.rating <= 2 OR sr.sentiment_label = 'Negative')
            {$trainerBranchWhere}
            UNION ALL
            SELECT 'gym' AS source, gs.gym_sentiment_id AS id, NULL AS member_id, gs.rating, gs.feedback, gs.sentiment_label, gs.sentiment_score,
                   DATE_FORMAT(gs.created_at, '%b %d, %Y') AS date,
                   'Anonymous member' AS member_name,   -- gym check-ins are anonymous to staff (includes/gym_feedback.php)
                   NULL AS trainer_name,
                   b.branch_name AS branch_name
            FROM gym_sentiment gs
            JOIN members m ON gs.member_id = m.member_id
            JOIN users u   ON m.user_id    = u.user_id
            LEFT JOIN branches b ON u.branch_id = b.branch_id
            WHERE (gs.rating <= 2 OR gs.sentiment_label = 'Negative')
            {$gymBranchWhere}
            ORDER BY date DESC
            LIMIT 10
        ");
        if ($branch_id !== null) { $negQ->bind(':branch_id', $branch_id); }
        $negative = $negQ->resultSet();

        $posQ = $db->query("
            SELECT 'trainer' AS source, sr.rating_id AS id, m.member_id AS member_id, sr.rating, sr.feedback, sr.sentiment_label, sr.sentiment_score,
                   DATE_FORMAT(sr.rated_at, '%b %d, %Y') AS date,
                   CONCAT(u.first_name, ' ', u.last_name) AS member_name,
                   CONCAT(tu.first_name, ' ', tu.last_name) AS trainer_name,
                   b.branch_name AS branch_name
            FROM session_ratings sr
            JOIN members m  ON sr.member_id  = m.member_id
            JOIN users u    ON m.user_id     = u.user_id
            JOIN trainers t ON sr.trainer_id = t.trainer_id
            JOIN users tu   ON t.user_id     = tu.user_id
            LEFT JOIN branches b ON t.branch_id = b.branch_id
            WHERE sr.is_hidden = 0 AND sr.rating = 5 AND sr.sentiment_label = 'Positive'
            {$trainerBranchWhere}
            UNION ALL
            SELECT 'gym' AS source, gs.gym_sentiment_id AS id, NULL AS member_id, gs.rating, gs.feedback, gs.sentiment_label, gs.sentiment_score,
                   DATE_FORMAT(gs.created_at, '%b %d, %Y') AS date,
                   'Anonymous member' AS member_name,   -- gym check-ins are anonymous to staff (includes/gym_feedback.php)
                   NULL AS trainer_name,
                   b.branch_name AS branch_name
            FROM gym_sentiment gs
            JOIN members m ON gs.member_id = m.member_id
            JOIN users u   ON m.user_id    = u.user_id
            LEFT JOIN branches b ON u.branch_id = b.branch_id
            WHERE gs.rating = 5 AND gs.sentiment_label = 'Positive'
            {$gymBranchWhere}
            ORDER BY date DESC
            LIMIT 10
        ");
        if ($branch_id !== null) { $posQ->bind(':branch_id', $branch_id); }
        $positive = $posQ->resultSet();

        echo json_encode(['success' => true, 'negative' => $negative, 'positive' => $positive]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── weekly positive/negative feedback VOLUME, trainer+gym combined — powers the Themes & Alerts trend chart ─
if ($action === 'alert_trend') {
    $weeks = max(4, min(26, (int)($_GET['weeks'] ?? 12)));
    $branch_id = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? (int)$_GET['branch_id'] : null;
    require_once '../includes/feedback_intelligence.php';
    try {
        echo json_encode(['success' => true, 'series' => fiAlertVolumeTrend($weeks, $branch_id)]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// ── on-demand: run the feedback intelligence batch now (sentiment+emotion backfill + suspicious reconcile) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'run_intelligence_batch') {
    require_once '../includes/sentiment_functions.php';
    require_once '../includes/feedback_suspicion.php';
    $intel = processPendingIntelligence();
    $susp  = fsReconcileRecent(30);
    try { logActivity('RUN_INTELLIGENCE_BATCH', 'session_ratings', 0); } catch (Exception $e) { /* audit must never break the action */ }
    echo json_encode(['success' => true] + $intel + ['suspicious_flagged' => $susp['flagged']]);
    exit();
}

// ── on-demand: regenerate AI monthly summaries now ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'run_generate_summaries') {
    require_once '../includes/feedback_intelligence.php';
    $result = fiGenerateSummariesForActivePeriods();
    try { logActivity('RUN_GENERATE_SUMMARIES', 'ai_feedback_summaries', 0); } catch (Exception $e) { /* audit must never break the action */ }
    echo json_encode(['success' => true] + $result);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Unknown action']);