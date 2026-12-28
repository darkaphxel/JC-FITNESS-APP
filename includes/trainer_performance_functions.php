<?php
// ============================================================
// JC Fitness — Trainer Performance / Composite Score (RS-5)
// Place in: E:\xampp\htdocs\JC\includes\trainer_performance_functions.php
//
// Recomputes the trainer_ratings cache table read by
// project_manager/rating_admin_api.php (list_overview) and displayed
// on trainer_feedback.php. Triggered by the nightly recalc scheduled
// task and (since the Feedback Intelligence enhancement) incrementally
// after every new session_ratings row.
//
// Composite score (0-100), weighted:
//   rating 30% · sentiment 20% · completion 20% · punctuality 15% · retention 15%
// A component is dropped (and its weight redistributed) when a trainer
// has no underlying data for it (e.g. no members ever assigned yet).
// Rating and sentiment are Bayesian-shrunk toward the gym-wide average
// so a trainer with 1-2 reviews isn't thrown to 0 or 100.
//
// Category sub-ratings (communication, professionalism, knowledge,
// motivation, effectiveness, punctuality, safety) are recorded and
// averaged into trainer_ratings.avg_* below, but are DELIBERATELY NOT
// part of the composite formula above. Reasoning: they correlate
// heavily with the overall `rating` that already feeds 30% of the
// composite, so folding them in would double-count the same signal
// under a different name. They're far more valuable as *diagnostic*
// surface — which specific area needs work — than as one more scoring
// input, which is exactly what the Feedback Intelligence dashboards use
// them for (see includes/feedback_intelligence.php).
//
// Requires: Database (includes/database.php) loaded by the caller.
// ============================================================

if (!function_exists('recalcTrainerRating')) {
    /**
     * Recalculate and upsert the trainer_ratings row for ONE trainer, plus
     * today's trainer_performance_snapshots row (an append-only daily log —
     * trainer_ratings itself is overwritten in place on every recalc, so
     * without this there'd be no history to compute a trend or "most
     * improved trainer" from).
     *
     * This is the extracted per-trainer body of the loop in
     * recalcAllTrainerRatings() below — the composite-score math is
     * untouched, just no longer duplicated. Called both from the nightly
     * full sweep and incrementally right after a new session_ratings
     * INSERT (member/trainer_session_rating.php already calls this by
     * name — see that file's history for context).
     *
     * @param array{avg_rating:float,sent_score:float}|null $globals
     *        Pass the gym-wide priors when looping over many trainers to
     *        avoid recomputing them per trainer; null computes them fresh
     *        (fine for a single incremental call — one extra query).
     * @return array the row upserted into trainer_ratings (empty array if trainer_id doesn't exist)
     */
    function recalcTrainerRating(int $trainer_id, ?array $globals = null): array {
        $db = Database::getInstance();
        $PRIOR_N = 5;

        if ($globals === null) {
            $g = $db->query("
                SELECT AVG(rating) AS avg_rating,
                       SUM(sentiment_label = 'Positive') AS pos,
                       SUM(sentiment_label = 'Neutral')  AS neu,
                       SUM(sentiment_label IS NOT NULL)  AS scored
                FROM session_ratings
            ")->single();
            $global_avg_rating = $g['avg_rating'] !== null ? (float)$g['avg_rating'] : 3.5;
            $global_scored     = (int)($g['scored'] ?? 0);
            $global_sent_score = $global_scored > 0
                ? (100 * ((float)$g['pos'] + 0.5 * (float)$g['neu']) / $global_scored)
                : 60.0;
        } else {
            $global_avg_rating = $globals['avg_rating'];
            $global_sent_score = $globals['sent_score'];
        }

        $t = $db->query("SELECT trainer_id, max_sessions_per_day FROM trainers WHERE trainer_id = :tid")
                ->bind(':tid', $trainer_id)->single();
        if (!$t) {
            return [];
        }
        $tid = (int)$t['trainer_id'];

        // ── ratings + sentiment mix + category sub-ratings (hidden rows still count, per moderation rules) ──
        $r = $db->query("
            SELECT COUNT(*) AS n, AVG(rating) AS avg_rating,
                   SUM(sentiment_label = 'Positive') AS pos,
                   SUM(sentiment_label = 'Neutral')  AS neu,
                   SUM(sentiment_label = 'Negative') AS neg,
                   SUM(sentiment_label IS NOT NULL)  AS scored,
                   AVG(rating_communication)   AS avg_communication,
                   AVG(rating_professionalism) AS avg_professionalism,
                   AVG(rating_knowledge)       AS avg_knowledge,
                   AVG(rating_motivation)      AS avg_motivation,
                   AVG(rating_effectiveness)   AS avg_effectiveness,
                   AVG(rating_punctuality)     AS avg_punctuality,
                   AVG(rating_safety)          AS avg_safety,
                   SUM(would_recommend = 1)         AS recommend_yes,
                   SUM(would_recommend IS NOT NULL) AS recommend_total
            FROM session_ratings WHERE trainer_id = :tid
        ")->bind(':tid', $tid)->single();

        $n          = (int)($r['n'] ?? 0);
        $avg_rating = $r['avg_rating'] !== null ? round((float)$r['avg_rating'], 2) : null;
        $scored     = (int)($r['scored'] ?? 0);
        $positive_pct = $scored > 0 ? round(100 * $r['pos'] / $scored, 2) : null;
        $neutral_pct  = $scored > 0 ? round(100 * $r['neu'] / $scored, 2) : null;
        $negative_pct = $scored > 0 ? round(100 * $r['neg'] / $scored, 2) : null;

        // Diagnostic-only category averages + would-recommend % (see file
        // header — never fed into the composite score below).
        $avg_communication   = $r['avg_communication']   !== null ? round((float)$r['avg_communication'], 2)   : null;
        $avg_professionalism = $r['avg_professionalism'] !== null ? round((float)$r['avg_professionalism'], 2) : null;
        $avg_knowledge       = $r['avg_knowledge']        !== null ? round((float)$r['avg_knowledge'], 2)       : null;
        $avg_motivation      = $r['avg_motivation']       !== null ? round((float)$r['avg_motivation'], 2)      : null;
        $avg_effectiveness   = $r['avg_effectiveness']    !== null ? round((float)$r['avg_effectiveness'], 2)   : null;
        $avg_punctuality     = $r['avg_punctuality']      !== null ? round((float)$r['avg_punctuality'], 2)     : null;
        $avg_safety          = $r['avg_safety']           !== null ? round((float)$r['avg_safety'], 2)          : null;
        $recommend_total     = (int)($r['recommend_total'] ?? 0);
        $recommend_pct       = $recommend_total > 0 ? round(100 * $r['recommend_yes'] / $recommend_total, 2) : null;

        // ── completion / no-show, over sessions that have actually resolved ──
        $s = $db->query("
            SELECT SUM(status = 'Completed') AS completed,
                   SUM(status = 'No-Show')   AS noshow,
                   SUM(status IN ('Completed','No-Show','Cancelled')) AS resolved
            FROM sessions WHERE trainer_id = :tid
        ")->bind(':tid', $tid)->single();
        $resolved        = (int)($s['resolved'] ?? 0);
        $completion_rate = $resolved > 0 ? round(100 * $s['completed'] / $resolved, 2) : null;
        $no_show_rate    = $resolved > 0 ? round(100 * $s['noshow']    / $resolved, 2) : null;

        // ── approved leave days overlapping the trailing 30-day window ──
        $l = $db->query("
            SELECT COALESCE(SUM(
                DATEDIFF(LEAST(end_date, CURDATE()), GREATEST(start_date, CURDATE() - INTERVAL 30 DAY)) + 1
            ), 0) AS days
            FROM trainer_leaves
            WHERE trainer_id = :tid AND status = 'Approved'
              AND start_date <= CURDATE() AND end_date >= CURDATE() - INTERVAL 30 DAY
        ")->bind(':tid', $tid)->single();
        $leave_days_30d = (int)($l['days'] ?? 0);

        // ── current workload vs capacity (informational, not part of composite) ──
        $load = $db->query("
            SELECT COUNT(*) AS c FROM sessions
            WHERE trainer_id = :tid AND session_date BETWEEN CURDATE() - INTERVAL 6 DAY AND CURDATE()
        ")->bind(':tid', $tid)->single();
        $max_week = max(1, (int)$t['max_sessions_per_day'] * 7);
        $load_pct = round(100 * min((int)($load['c'] ?? 0), $max_week) / $max_week, 2);

        // ── retention: share of ever-assigned members still Active ──
        $ret = $db->query("
            SELECT COUNT(*) AS total, SUM(membership_status = 'Active') AS active
            FROM members WHERE primary_trainer_id = :tid AND membership_status <> 'Pending'
        ")->bind(':tid', $tid)->single();
        $ret_total     = (int)($ret['total'] ?? 0);
        $retention_pct = $ret_total > 0 ? round(100 * $ret['active'] / $ret_total, 2) : null;

        // ── composite: Bayesian-shrunk rating/sentiment blended with the rest ──
        $shrunk_rating = (($avg_rating ?? $global_avg_rating) * $n + $global_avg_rating * $PRIOR_N) / ($n + $PRIOR_N);
        $rating_score  = ($shrunk_rating / 5) * 100;

        $raw_sent_score = $scored > 0 ? ($positive_pct + 0.5 * $neutral_pct) : $global_sent_score;
        $shrunk_sent    = ($raw_sent_score * $scored + $global_sent_score * $PRIOR_N) / ($scored + $PRIOR_N);

        $components = [
            'rating'    => [$rating_score, 0.30],
            'sentiment' => [$shrunk_sent,  0.20],
        ];
        if ($completion_rate !== null) $components['completion']  = [$completion_rate, 0.20];
        if ($no_show_rate !== null)    $components['punctuality'] = [100 - $no_show_rate, 0.15];
        if ($retention_pct !== null)   $components['retention']   = [$retention_pct, 0.15];

        $weight_sum = array_sum(array_column($components, 1));
        $composite  = 0.0;
        foreach ($components as [$val, $w]) { $composite += $val * ($w / $weight_sum); }
        $composite = round($composite, 2);

        $db->query("
            INSERT INTO trainer_ratings
                (trainer_id, avg_star_rating, total_reviews, positive_pct, neutral_pct, negative_pct,
                 completion_rate, no_show_rate, leave_days_30d, load_pct,
                 avg_communication, avg_professionalism, avg_knowledge, avg_motivation,
                 avg_effectiveness, avg_punctuality, avg_safety, recommend_pct,
                 composite_score, last_calculated)
            VALUES
                (:tid, :avg, :n, :pos, :neu, :neg, :comp, :noshow, :leave, :load,
                 :avgcomm, :avgprof, :avgknow, :avgmot, :avgeff, :avgpunc, :avgsafe, :recpct,
                 :score, NOW())
            ON DUPLICATE KEY UPDATE
                avg_star_rating      = VALUES(avg_star_rating),
                total_reviews        = VALUES(total_reviews),
                positive_pct         = VALUES(positive_pct),
                neutral_pct          = VALUES(neutral_pct),
                negative_pct         = VALUES(negative_pct),
                completion_rate      = VALUES(completion_rate),
                no_show_rate         = VALUES(no_show_rate),
                leave_days_30d       = VALUES(leave_days_30d),
                load_pct             = VALUES(load_pct),
                avg_communication    = VALUES(avg_communication),
                avg_professionalism  = VALUES(avg_professionalism),
                avg_knowledge        = VALUES(avg_knowledge),
                avg_motivation       = VALUES(avg_motivation),
                avg_effectiveness    = VALUES(avg_effectiveness),
                avg_punctuality      = VALUES(avg_punctuality),
                avg_safety           = VALUES(avg_safety),
                recommend_pct        = VALUES(recommend_pct),
                composite_score      = VALUES(composite_score),
                last_calculated      = NOW()
        ")->bind(':tid', $tid)
          ->bind(':avg', $avg_rating)
          ->bind(':n', $n)
          ->bind(':pos', $positive_pct)
          ->bind(':neu', $neutral_pct)
          ->bind(':neg', $negative_pct)
          ->bind(':comp', $completion_rate)
          ->bind(':noshow', $no_show_rate)
          ->bind(':leave', $leave_days_30d)
          ->bind(':load', $load_pct)
          ->bind(':avgcomm', $avg_communication)
          ->bind(':avgprof', $avg_professionalism)
          ->bind(':avgknow', $avg_knowledge)
          ->bind(':avgmot', $avg_motivation)
          ->bind(':avgeff', $avg_effectiveness)
          ->bind(':avgpunc', $avg_punctuality)
          ->bind(':avgsafe', $avg_safety)
          ->bind(':recpct', $recommend_pct)
          ->bind(':score', $composite)
          ->execute();

        // ── Append-only daily snapshot (see function docblock) ──
        try {
            $db->query("
                INSERT INTO trainer_performance_snapshots
                    (trainer_id, snapshot_date, composite_score, avg_star_rating, total_reviews, positive_pct, negative_pct)
                VALUES
                    (:tid, CURDATE(), :score, :avg, :n, :pos, :neg)
                ON DUPLICATE KEY UPDATE
                    composite_score = VALUES(composite_score),
                    avg_star_rating = VALUES(avg_star_rating),
                    total_reviews   = VALUES(total_reviews),
                    positive_pct    = VALUES(positive_pct),
                    negative_pct    = VALUES(negative_pct)
            ")->bind(':tid', $tid)
              ->bind(':score', $composite)
              ->bind(':avg', $avg_rating)
              ->bind(':n', $n)
              ->bind(':pos', $positive_pct)
              ->bind(':neg', $negative_pct)
              ->execute();
        } catch (Exception $e) {
            error_log('recalcTrainerRating (snapshot): ' . $e->getMessage());
        }

        return [
            'trainer_id'          => $tid,
            'avg_star_rating'     => $avg_rating,
            'total_reviews'       => $n,
            'positive_pct'        => $positive_pct,
            'neutral_pct'         => $neutral_pct,
            'negative_pct'        => $negative_pct,
            'completion_rate'     => $completion_rate,
            'no_show_rate'        => $no_show_rate,
            'leave_days_30d'      => $leave_days_30d,
            'load_pct'            => $load_pct,
            'avg_communication'   => $avg_communication,
            'avg_professionalism' => $avg_professionalism,
            'avg_knowledge'       => $avg_knowledge,
            'avg_motivation'      => $avg_motivation,
            'avg_effectiveness'   => $avg_effectiveness,
            'avg_punctuality'     => $avg_punctuality,
            'avg_safety'          => $avg_safety,
            'recommend_pct'       => $recommend_pct,
            'composite_score'     => $composite,
        ];
    }
}

if (!function_exists('getActiveTrainerMetrics')) {
    /**
     * Single source of truth for "every active trainer + their cached
     * trainer_ratings row" — the exact join every admin-facing trainer
     * listing needs (currently: the Trainer ranking on the PM's Trainer
     * Sentiment page, project_manager/trainer_sentiment.php, plus
     * rating_admin_api.php's list_overview / trainer_rankings). Originally extracted
     * because rating_admin_api.php had two independently hand-written
     * SELECTs against this same join (list_overview and a since-removed
     * trainer_comparison chart action) that only differed in which columns
     * each happened to need — kept as a named function rather than folded
     * back inline since a second admin-facing trainer listing is likely to
     * want this exact join again.
     *
     * @param int|null $branch_id scope to one branch (e.g. a brand ambassador's
     *        own branch in brand_ambassador/reports.php) — null returns every
     *        active trainer gym-wide, the original PM-facing behavior.
     * @param int|null $trainer_id scope to one trainer (e.g. a trainer's own
     *        feedback dashboard reading just their own cached row) — null
     *        returns the full roster, the original behavior. Combine with
     *        $branch_id if both happen to be known; either alone is enough
     *        to identify one trainer.
     * @return array
     */
    function getActiveTrainerMetrics(?int $branch_id = null, ?int $trainer_id = null): array {
        $branchWhere  = $branch_id !== null ? "AND t.branch_id = :branch_id" : "";
        $trainerWhere = $trainer_id !== null ? "AND t.trainer_id = :trainer_id" : "";
        $q = Database::getInstance()->query("
            SELECT t.trainer_id, t.trainer_code, t.is_active,
                   CONCAT(u.first_name, ' ', u.last_name) AS trainer_name,
                   b.branch_name,
                   tr.avg_star_rating, tr.total_reviews,
                   tr.positive_pct, tr.neutral_pct, tr.negative_pct,
                   tr.completion_rate, tr.no_show_rate, tr.leave_days_30d,
                   tr.avg_communication, tr.avg_professionalism, tr.avg_knowledge, tr.avg_motivation,
                   tr.avg_effectiveness, tr.avg_punctuality, tr.avg_safety, tr.recommend_pct,
                   tr.composite_score,
                   tr.last_calculated
            FROM trainers t
            JOIN users u ON t.user_id = u.user_id
            LEFT JOIN branches b ON t.branch_id = b.branch_id
            LEFT JOIN trainer_ratings tr ON tr.trainer_id = t.trainer_id
            WHERE t.is_active = 1
            {$branchWhere}
            {$trainerWhere}
            ORDER BY tr.composite_score IS NULL, tr.composite_score DESC, trainer_name ASC
        ");
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        if ($trainer_id !== null) $q->bind(':trainer_id', $trainer_id);
        return $q->resultSet();
    }
}

if (!function_exists('recalcAllTrainerRatings')) {
    /**
     * Recalculate and upsert the trainer_ratings row (+ today's
     * performance snapshot) for every active trainer. Thin loop over
     * recalcTrainerRating() — computes the gym-wide priors once up front
     * so they aren't re-queried per trainer.
     *
     * @return array{recalculated:int}
     */
    function recalcAllTrainerRatings(): array {
        $db = Database::getInstance();

        // Low-sample smoothing: shrink a trainer's rating/sentiment toward
        // these gym-wide priors. $PRIOR_N (inside recalcTrainerRating)
        // controls how many reviews it takes before a trainer's own
        // numbers dominate over the prior.
        $global = $db->query("
            SELECT AVG(rating) AS avg_rating,
                   SUM(sentiment_label = 'Positive') AS pos,
                   SUM(sentiment_label = 'Neutral')  AS neu,
                   SUM(sentiment_label IS NOT NULL)  AS scored
            FROM session_ratings
        ")->single();
        $global_avg_rating = $global['avg_rating'] !== null ? (float)$global['avg_rating'] : 3.5;
        $global_scored     = (int)($global['scored'] ?? 0);
        $global_sent_score = $global_scored > 0
            ? (100 * ((float)$global['pos'] + 0.5 * (float)$global['neu']) / $global_scored)
            : 60.0;

        $globals = ['avg_rating' => $global_avg_rating, 'sent_score' => $global_sent_score];

        $trainers = $db->query("SELECT trainer_id FROM trainers WHERE is_active = 1")->resultSet();

        $count = 0;
        foreach ($trainers as $t) {
            recalcTrainerRating((int)$t['trainer_id'], $globals);
            $count++;
        }

        return ['recalculated' => $count];
    }
}

// ============================================================
// Coverage Gap ("Needs Trainer") — canonical definition
//
// An active member on a plan that includes trainer sessions (Premium),
// currently unassigned. This was independently computed with slightly
// different logic on project_manager/reports.php and
// project_manager/analytics.php and drifted out of sync (546 vs 320)
// before being manually reconciled to the assignment_status = 'TBA'
// shape below; brand_ambassador/members.php had its own third variant
// (primary_trainer_id IS NULL OR assignment_status = 'TBA'). These two
// functions are the single source of truth going forward — every call
// site now reads this same definition instead of hand-rolling it.
// ============================================================

if (!function_exists('getCoverageGapCount')) {
    /**
     * Count of active members with trainer access (a PT package with sessions left, or an
     * old Premium plan — includes/pt_packages.php) and no trainer assigned yet.
     *
     * @param int|null $branch_id scope to one branch, or null for gym-wide.
     * @return int
     */
    function getCoverageGapCount(?int $branch_id = null): int {
        require_once __DIR__ . '/pt_packages.php';
        $db = Database::getInstance();
        $sql = "SELECT COUNT(*) AS cnt
                FROM members m
                JOIN users u ON m.user_id = u.user_id
                LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                WHERE m.assignment_status = 'TBA'
                  AND m.membership_status = 'Active'
                  AND " . jcTrainerAccessSql('m', 'mp');   // a PT package with sessions left, or an old Premium plan
        if ($branch_id) {
            $sql .= " AND u.branch_id = :branch_id";
        }
        $query = $db->query($sql);
        if ($branch_id) {
            $query->bind(':branch_id', $branch_id);
        }
        return (int)($query->single()['cnt'] ?? 0);
    }
}

if (!function_exists('getCoverageGapByBranchGoal')) {
    /**
     * Same coverage-gap population as getCoverageGapCount(), broken down
     * by branch + fitness_goal — feeds the "top goals in demand per
     * branch" tables on reports.php/analytics.php. Returns raw grouped
     * rows; callers fold them into a per-branch array and slice top
     * goals themselves (display shaping differs slightly between pages).
     *
     * @param int|null $branch_id scope to one branch, or null for gym-wide.
     * @return array
     */
    function getCoverageGapByBranchGoal(?int $branch_id = null): array {
        require_once __DIR__ . '/pt_packages.php';
        $db = Database::getInstance();
        $sql = "SELECT b.branch_name, m.fitness_goal, COUNT(*) AS cnt
                FROM members m
                JOIN users u ON m.user_id = u.user_id
                JOIN branches b ON u.branch_id = b.branch_id
                LEFT JOIN membership_plans mp ON m.membership_plan_id = mp.plan_id
                WHERE m.assignment_status = 'TBA'
                  AND m.membership_status = 'Active'
                  AND " . jcTrainerAccessSql('m', 'mp');   // a PT package with sessions left, or an old Premium plan
        if ($branch_id) {
            $sql .= " AND u.branch_id = :branch_id";
        }
        $sql .= " GROUP BY b.branch_id, b.branch_name, m.fitness_goal
                  ORDER BY b.branch_name, cnt DESC";
        $query = $db->query($sql);
        if ($branch_id) {
            $query->bind(':branch_id', $branch_id);
        }
        return $query->resultSet();
    }
}
