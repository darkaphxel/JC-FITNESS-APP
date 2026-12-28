<?php
// ============================================================
// JC Fitness — Feedback Intelligence Engine
// Place in: E:\xampp\htdocs\JC\includes\feedback_intelligence.php
//
// Turns the raw AI outputs that already exist on session_ratings /
// gym_sentiment (sentiment_label, sentiment_score, emotion_label,
// emotion_score) plus the new category sub-ratings into higher-level,
// explainable insight: per-item "why" breakdowns, recurring
// strength/weakness themes, AI-generated period summaries, and
// actionable recommendations.
//
// Deliberately NOT another ML call: theme detection is a small,
// explicit, documented keyword lexicon (bilingual EN/Tagalog, since
// members write in both). This keeps it instant, free, and fully
// explainable — every theme match can be traced back to a specific
// keyword or category rating, unlike a black-box model.
//
// Requires: Database (includes/database.php) loaded by the caller.
// Shared by: trainer/feedback_api.php, project_manager/rating_admin_api.php,
// cron/generate_ai_summaries.php, index.php (Gym Pulse widget).
// ============================================================

require_once __DIR__ . '/ai_narrative_client.php';

// ── Category theme sets (map 1:1 to the DB columns added by
//    migrations/2026_08_feedback_intelligence.sql) ──────────────────
const FI_TRAINER_THEMES = ['communication', 'professionalism', 'knowledge', 'motivation', 'effectiveness', 'punctuality', 'safety'];
const FI_GYM_THEMES     = ['cleanliness', 'equipment', 'staff', 'facility', 'lockers', 'crowding'];

// ── Bilingual keyword lexicon for free-text theme detection ─────────
// Living document — expand as real feedback text is observed. Matching
// is a case-insensitive substring search (see fiExtractThemeHits()).
const FI_LEXICON = [
    'punctuality'     => ['en' => ['late', 'lateness', 'delay', 'waiting around', 'on time', 'punctual'], 'tl' => ['huli', 'antay', 'inaantay']],
    'communication'   => ['en' => ['communicat', 'explain', 'listen', 'instructions', 'unclear'],         'tl' => ['paliwanag', 'komunikasyon', 'malinaw']],
    'motivation'      => ['en' => ['motivat', 'encourag', 'push', 'inspir', 'energetic'],                 'tl' => ['sigla', 'tulak', 'inspire']],
    'knowledge'       => ['en' => ['knowledgeable', 'expert', 'technique', 'proper form', 'form check'],  'tl' => ['marunong', 'husay', 'tamang porma']],
    'professionalism' => ['en' => ['professional', 'rude', 'respectful', 'courteous', 'unprofessional'],  'tl' => ['bastos', 'magalang', 'propesyonal']],
    'effectiveness'   => ['en' => ['results', 'progress', 'effective', 'improvement', 'plateau'],         'tl' => ['epektibo', 'resulta', 'pagbabago']],
    'safety'          => ['en' => ['safe', 'unsafe', 'injury', 'hurt', 'spotting'],                       'tl' => ['ligtas', 'nasaktan', 'aksidente']],
    'cleanliness'     => ['en' => ['dirty', 'clean', 'smell', 'hygiene', 'sanitary'],                     'tl' => ['dumi', 'malinis', 'amoy']],
    'equipment'       => ['en' => ['equipment', 'machine', 'broken', 'maintain', 'out of order'],         'tl' => ['gamit', 'sira', 'kagamitan']],
    'staff'           => ['en' => ['staff', 'friendly', 'helpful', 'front desk', 'unfriendly'],           'tl' => ['mabait', 'tulong', 'kawani']],
    'facility'        => ['en' => ['facility', 'aircon', 'ventilation', 'hot inside', 'space'],           'tl' => ['pasilidad', 'lamig', 'init']],
    'lockers'         => ['en' => ['locker', 'changing room', 'shower'],                                  'tl' => ['lockeran', 'palitan']],
    'crowding'        => ['en' => ['crowded', 'packed', 'busy', 'queue', 'long line'],                    'tl' => ['siksik', 'punuan', 'pila']],
];

// ── Friendly display phrasing for each theme, used in generated
//    sentences and recommendations (never raw theme keys) ──────────
const FI_THEME_DISPLAY = [
    'communication'   => 'communication',
    'professionalism' => 'professionalism',
    'knowledge'       => 'coaching knowledge',
    'motivation'      => 'motivation and encouragement',
    'effectiveness'   => 'workout effectiveness',
    'punctuality'     => 'punctuality',
    'safety'          => 'safety awareness',
    'cleanliness'     => 'cleanliness',
    'equipment'       => 'equipment condition',
    'staff'           => 'staff friendliness',
    'facility'        => 'facility condition',
    'lockers'         => 'locker room condition',
    'crowding'        => 'crowd levels',
];

// ── Per-item strength/weakness phrasing (the "why" behind a factor) ─
const FI_THEME_ITEM_LABELS = [
    'communication'   => ['strength' => 'Clear, friendly communication',      'weakness' => 'Unclear or limited communication'],
    'professionalism' => ['strength' => 'Professional, respectful conduct',   'weakness' => 'Professionalism concerns raised'],
    'knowledge'       => ['strength' => 'Strong exercise/technique knowledge','weakness' => 'Explanations felt incomplete'],
    'motivation'      => ['strength' => 'Motivating, encouraging coaching',   'weakness' => 'Limited motivation or encouragement'],
    'effectiveness'   => ['strength' => 'Noticeable workout results',        'weakness' => 'Limited visible progress'],
    'punctuality'     => ['strength' => 'Consistently on time and prepared', 'weakness' => 'Started session late'],
    'safety'          => ['strength' => 'Strong focus on safe form',         'weakness' => 'Safety or form concerns raised'],
    'cleanliness'     => ['strength' => 'Clean, well-kept facility',         'weakness' => 'Cleanliness concerns'],
    'equipment'       => ['strength' => 'Well-maintained equipment',         'weakness' => 'Equipment issues reported'],
    'staff'           => ['strength' => 'Friendly, helpful staff',           'weakness' => 'Staff friendliness concerns'],
    'facility'        => ['strength' => 'Comfortable facility condition',    'weakness' => 'Facility condition concerns'],
    'lockers'         => ['strength' => 'Clean, functional locker rooms',    'weakness' => 'Locker room issues reported'],
    'crowding'        => ['strength' => 'Comfortable crowd levels',          'weakness' => 'Felt overcrowded'],
];

// ── Canned, theme-specific actionable recommendations ────────────────
const FI_RECOMMENDATION_TEMPLATES = [
    'communication'   => 'Slow down and check for understanding when explaining exercises, especially with newer members.',
    'professionalism' => 'Maintain a consistently professional and respectful tone in every session.',
    'knowledge'       => 'Spend more time explaining the reasoning behind advanced exercises and proper form cues.',
    'motivation'      => 'Continue building on encouragement and motivational coaching — members respond well to it.',
    'effectiveness'   => 'Review member goals periodically and adjust programming so progress stays visible.',
    'punctuality'     => 'Improve punctuality by preparing equipment and arriving a few minutes before each scheduled session.',
    'safety'          => 'Reinforce proper form checks and spotting, especially for higher-risk lifts.',
    'cleanliness'     => 'Increase cleaning frequency in high-traffic areas, especially during peak hours.',
    'equipment'       => 'Inspect equipment more frequently and flag broken machines for faster repair.',
    'staff'           => 'Coach front-desk and floor staff on friendlier, more proactive member interactions.',
    'facility'        => 'Review ventilation/temperature control and general facility upkeep.',
    'lockers'         => 'Increase locker room cleaning frequency and inspect for maintenance issues.',
    'crowding'        => 'Consider adjusting class schedules or capacity limits during peak crowding hours.',
];

// ── Raw 7-class emotion model output -> friendly display label ──────
const FI_EMOTION_BASE_LABEL = [
    'joy'      => 'Satisfaction',
    'anger'    => 'Frustration',
    'sadness'  => 'Disappointment',
    'fear'     => 'Concern',
    'surprise' => 'Surprise',
    'disgust'  => 'Dissatisfaction',
    'neutral'  => 'Neutral',
];

if (!function_exists('fiThemeLabel')) {
    function fiThemeLabel(string $theme): string {
        return FI_THEME_DISPLAY[$theme] ?? ucfirst($theme);
    }
}

if (!function_exists('fiJoinList')) {
    /** "a" | "a and b" | "a, b, and c" */
    function fiJoinList(array $items): string {
        $items = array_values(array_filter($items, fn($v) => $v !== null && $v !== ''));
        $n = count($items);
        if ($n === 0) return '';
        if ($n === 1) return $items[0];
        if ($n === 2) return $items[0] . ' and ' . $items[1];
        $last = array_pop($items);
        return implode(', ', $items) . ', and ' . $last;
    }
}

if (!function_exists('fiExtractThemeHits')) {
    /**
     * Case-insensitive substring match against FI_LEXICON.
     * @return array<string,true> theme => true, for every theme mentioned
     */
    function fiExtractThemeHits(string $text): array {
        $text = mb_strtolower(trim($text));
        if ($text === '') return [];
        $hits = [];
        foreach (FI_LEXICON as $theme => $langs) {
            foreach ($langs as $words) {
                foreach ($words as $kw) {
                    if (mb_strpos($text, mb_strtolower($kw)) !== false) {
                        $hits[$theme] = true;
                        continue 3;
                    }
                }
            }
        }
        return $hits;
    }
}

if (!function_exists('fiRecencyWeight')) {
    /**
     * Exponential recency decay for theme-mention scoring: a mention from
     * today carries weight 1.0, halving every $halfLifeDays. This lets a
     * theme still being actively raised outrank one with more total
     * mentions that have all gone quiet — without it, "Most Mentioned
     * Themes" only ever accumulates and a resolved complaint never loses
     * ground to a fresh one.
     */
    function fiRecencyWeight(?string $entryDate, int $halfLifeDays = 30): float {
        if ($entryDate === null || $entryDate === '') return 1.0;
        $days = (strtotime(date('Y-m-d')) - strtotime($entryDate)) / 86400;
        if ($days < 0) $days = 0;
        return 0.5 ** ($days / $halfLifeDays);
    }
}

if (!function_exists('fiFriendlyEmotionLabel')) {
    /**
     * Maps the raw 7-class emotion model output + surrounding theme
     * context into the domain-friendly label shown in the UI (e.g. the
     * spec's "Detected Emotion: Motivated"). The raw label stays in the
     * DB column for data integrity — this is a presentation-layer
     * interpretation shown ALONGSIDE it, never a silent relabel.
     */
    function fiFriendlyEmotionLabel(?string $emotionLabel, array $themeHits = [], ?string $sentimentLabel = null): ?string {
        if ($emotionLabel === null) return null;
        if ($emotionLabel === 'joy' && isset($themeHits['motivation'])) return 'Motivated';
        if ($emotionLabel === 'anger' && isset($themeHits['punctuality'])) return 'Frustrated (punctuality)';
        return FI_EMOTION_BASE_LABEL[$emotionLabel] ?? ucfirst($emotionLabel);
    }
}

if (!function_exists('fiKeyFactors')) {
    /**
     * The per-item Explainable AI breakdown: WHY a piece of feedback was
     * classified the way it was, as an ordered list of strengths/
     * weaknesses with plain-language labels and the evidence behind them.
     *
     * @param array $categoryRatings theme => 1-5|null (only the categories that apply to this feedback type)
     */
    function fiKeyFactors(array $categoryRatings, ?string $sentimentLabel, ?string $emotionLabel, string $text): array {
        $hits = fiExtractThemeHits($text);
        $strengths = [];
        $weaknesses = [];

        foreach ($categoryRatings as $theme => $val) {
            if ($val === null) continue;
            $val = (int)$val;
            $labels = FI_THEME_ITEM_LABELS[$theme] ?? null;
            if ($val >= 4) {
                $strengths[] = [
                    'theme'    => $theme,
                    'label'    => $labels['strength'] ?? (fiThemeLabel($theme) . ' was a strength'),
                    'evidence' => isset($hits[$theme]) ? 'mentioned in feedback text' : "category rating {$val}/5",
                ];
            } elseif ($val <= 2) {
                $weaknesses[] = [
                    'theme'    => $theme,
                    'label'    => $labels['weakness'] ?? (fiThemeLabel($theme) . ' needs improvement'),
                    'evidence' => isset($hits[$theme]) ? 'mentioned in feedback text' : "category rating {$val}/5",
                ];
            }
        }

        // Free-text-only signals: themes with no ACTUAL category rating
        // (value still null — e.g. legacy pre-migration rows, or a theme
        // the categories don't cover at all). Deliberately checks the
        // VALUE, not just key presence — $categoryRatings may pre-populate
        // every theme key with a null placeholder (see fiExplainFeedback()),
        // so array_key_exists() alone would wrongly skip every theme here.
        foreach ($hits as $theme => $_) {
            if (isset($categoryRatings[$theme]) && $categoryRatings[$theme] !== null) continue; // already handled above via real category signal
            $labels = FI_THEME_ITEM_LABELS[$theme] ?? null;
            if ($sentimentLabel === 'Positive') {
                $strengths[] = ['theme' => $theme, 'label' => $labels['strength'] ?? fiThemeLabel($theme), 'evidence' => 'mentioned in feedback text'];
            } elseif ($sentimentLabel === 'Negative') {
                $weaknesses[] = ['theme' => $theme, 'label' => $labels['weakness'] ?? fiThemeLabel($theme), 'evidence' => 'mentioned in feedback text'];
            }
        }

        return ['strengths' => $strengths, 'weaknesses' => $weaknesses];
    }
}

if (!function_exists('fiExplainFeedback')) {
    /**
     * Convenience wrapper: full explainable-AI card data for one
     * feedback row (as returned by a SELECT aliasing its category
     * columns to theme names — see fiAggregateTrainerFeedback()/
     * fiAggregateGymFeedback() for the alias pattern).
     */
    function fiExplainFeedback(array $row, array $themes): array {
        $categoryRatings = [];
        foreach ($themes as $t) {
            $categoryRatings[$t] = isset($row[$t]) && $row[$t] !== null ? (int)$row[$t] : null;
        }

        $text   = (string)($row['feedback'] ?? '');
        $hits   = fiExtractThemeHits($text);
        $factors = fiKeyFactors($categoryRatings, $row['sentiment_label'] ?? null, $row['emotion_label'] ?? null, $text);

        return [
            'sentiment_label'  => $row['sentiment_label'] ?? null,
            'sentiment_score'  => $row['sentiment_score'] ?? null,
            'emotion_label'    => $row['emotion_label'] ?? null,
            'emotion_score'    => $row['emotion_score'] ?? null,
            'emotion_friendly' => fiFriendlyEmotionLabel($row['emotion_label'] ?? null, $hits, $row['sentiment_label'] ?? null),
            'strengths'        => $factors['strengths'],
            'weaknesses'       => $factors['weaknesses'],
        ];
    }
}

if (!function_exists('fiBuildAggregate')) {
    /**
     * Shared aggregation core for a set of feedback rows (already
     * date-range-filtered by the caller). $rows must have their category
     * columns aliased to the theme names in $themes (see the two
     * fiAggregate*() wrappers below).
     */
    function fiBuildAggregate(array $rows, array $themes, string $period_start, string $period_end): array {
        $ratingSum = 0; $ratingCount = 0;
        $ratingDist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $sentimentCounts = ['Positive' => 0, 'Neutral' => 0, 'Negative' => 0];
        $emotionCounts = [];
        $categorySums   = array_fill_keys($themes, 0);
        $categoryCounts = array_fill_keys($themes, 0);
        $recommendYes = 0; $recommendTotal = 0;
        $complaintCounts  = []; $complimentCounts  = [];
        $complaintScore   = []; $complimentScore   = [];
        $complaintMembers = []; $complimentMembers = [];

        foreach ($rows as $r) {
            $rating = isset($r['rating']) ? (int)$r['rating'] : null;
            if ($rating !== null && $rating >= 1 && $rating <= 5) {
                $ratingSum += $rating; $ratingCount++;
                $ratingDist[$rating]++;
            }

            $sl = $r['sentiment_label'] ?? null;
            if (isset($sentimentCounts[$sl])) $sentimentCounts[$sl]++;

            $el = $r['emotion_label'] ?? null;
            if ($el !== null) $emotionCounts[$el] = ($emotionCounts[$el] ?? 0) + 1;

            foreach ($themes as $t) {
                if (isset($r[$t]) && $r[$t] !== null) {
                    $categorySums[$t] += (int)$r[$t];
                    $categoryCounts[$t]++;
                }
            }

            if (array_key_exists('would_recommend', $r) && $r['would_recommend'] !== null) {
                $recommendTotal++;
                if ((int)$r['would_recommend'] === 1) $recommendYes++;
            }

            $weight    = fiRecencyWeight($r['entry_date'] ?? null);
            $memberKey = $r['member_id'] ?? null;

            $hits = fiExtractThemeHits((string)($r['feedback'] ?? ''));
            foreach ($hits as $theme => $_) {
                $catVal = $r[$theme] ?? null;
                $polarity = null;
                if ($catVal !== null) {
                    if ((int)$catVal <= 2) $polarity = 'complaint';
                    elseif ((int)$catVal >= 4) $polarity = 'compliment';
                }
                if ($polarity === null) {
                    if ($sl === 'Negative') $polarity = 'complaint';
                    elseif ($sl === 'Positive') $polarity = 'compliment';
                }
                if ($polarity === 'complaint') {
                    $complaintCounts[$theme] = ($complaintCounts[$theme] ?? 0) + 1;
                    $complaintScore[$theme]  = ($complaintScore[$theme] ?? 0) + $weight;
                    if ($memberKey !== null) $complaintMembers[$theme][$memberKey] = true;
                } elseif ($polarity === 'compliment') {
                    $complimentCounts[$theme] = ($complimentCounts[$theme] ?? 0) + 1;
                    $complimentScore[$theme]  = ($complimentScore[$theme] ?? 0) + $weight;
                    if ($memberKey !== null) $complimentMembers[$theme][$memberKey] = true;
                }
            }
        }

        $categoryAverages = [];
        foreach ($themes as $t) {
            $categoryAverages[$t] = $categoryCounts[$t] > 0 ? round($categorySums[$t] / $categoryCounts[$t], 2) : null;
        }

        // Aggregate-level strength/weakness thresholds are intentionally
        // wider than the per-item ones in fiKeyFactors() (>=4/<=2): an
        // AVERAGE of 3.0 across many reviews already signals a real,
        // worth-flagging pattern, not just one bad session.
        $strengths = []; $weaknesses = [];
        foreach ($categoryAverages as $t => $avg) {
            if ($avg === null) continue;
            if ($avg >= 4.0) $strengths[$t] = $avg;
            elseif ($avg <= 3.0) $weaknesses[$t] = $avg;
        }
        arsort($strengths);
        asort($weaknesses);

        $scored = array_sum($sentimentCounts);
        $sentimentPct = [];
        foreach ($sentimentCounts as $k => $c) {
            $sentimentPct[$k] = $scored > 0 ? round(100 * $c / $scored, 1) : null;
        }

        // Ranked by recency-decayed score (fiRecencyWeight()), not raw
        // count, so a theme still being actively raised outranks one with
        // more total mentions that have all gone quiet. `count`/`members`
        // stay exposed alongside for callers that want the plain numbers —
        // only the ORDER and which themes make the top slice changes.
        arsort($complaintScore);
        arsort($complimentScore);
        $topComplaints = [];
        foreach (array_slice($complaintScore, 0, 8, true) as $theme => $score) {
            $topComplaints[] = [
                'theme'   => $theme,
                'label'   => fiThemeLabel($theme),
                'count'   => $complaintCounts[$theme],
                'members' => isset($complaintMembers[$theme]) ? count($complaintMembers[$theme]) : $complaintCounts[$theme],
                'score'   => round($score, 2),
            ];
        }
        $topCompliments = [];
        foreach (array_slice($complimentScore, 0, 8, true) as $theme => $score) {
            $topCompliments[] = [
                'theme'   => $theme,
                'label'   => fiThemeLabel($theme),
                'count'   => $complimentCounts[$theme],
                'members' => isset($complimentMembers[$theme]) ? count($complimentMembers[$theme]) : $complimentCounts[$theme],
                'score'   => round($score, 2),
            ];
        }

        return [
            'period_start'          => $period_start,
            'period_end'            => $period_end,
            'volume'                => count($rows),
            'avg_rating'            => $ratingCount > 0 ? round($ratingSum / $ratingCount, 2) : null,
            'rating_distribution'   => $ratingDist,
            'sentiment_counts'      => $sentimentCounts,
            'sentiment_pct'         => $sentimentPct,
            'emotion_distribution'  => $emotionCounts,
            'category_averages'     => $categoryAverages,
            'strengths'             => $strengths,
            'weaknesses'            => $weaknesses,
            'recurring_complaints'  => $topComplaints,
            'recurring_compliments' => $topCompliments,
            'would_recommend_pct'   => $recommendTotal > 0 ? round(100 * $recommendYes / $recommendTotal, 1) : null,
        ];
    }
}

if (!function_exists('fiAggregateTrainerFeedback')) {
    function fiAggregateTrainerFeedback(int $trainer_id, string $period_start, string $period_end): array {
        $rows = Database::getInstance()->query("
            SELECT rating, member_id, rated_at AS entry_date,
                   rating_communication   AS communication,
                   rating_professionalism AS professionalism,
                   rating_knowledge       AS knowledge,
                   rating_motivation      AS motivation,
                   rating_effectiveness   AS effectiveness,
                   rating_punctuality     AS punctuality,
                   rating_safety          AS safety,
                   would_recommend, feedback, sentiment_label, sentiment_score, emotion_label, emotion_score
            FROM session_ratings
            WHERE trainer_id = :tid
              AND rated_at >= :start AND rated_at < DATE_ADD(:end, INTERVAL 1 DAY)
              AND is_hidden = 0
        ")->bind(':tid', $trainer_id)->bind(':start', $period_start)->bind(':end', $period_end)->resultSet();

        return fiBuildAggregate($rows, FI_TRAINER_THEMES, $period_start, $period_end);
    }
}

if (!function_exists('fiAggregateGymFeedback')) {
    // $branch_id scopes to members registered under that branch (gym_sentiment
    // has no branch column of its own — the only path is member_id -> members
    // .user_id -> users.branch_id). Null = gym-wide, unchanged prior behavior.
    function fiAggregateGymFeedback(string $period_start, string $period_end, ?int $branch_id = null): array {
        $branchJoin  = $branch_id !== null ? "JOIN members m2 ON gs.member_id = m2.member_id JOIN users u2 ON m2.user_id = u2.user_id" : "";
        $branchWhere = $branch_id !== null ? "AND u2.branch_id = :branch_id" : "";

        $q = Database::getInstance()->query("
            SELECT gs.rating, gs.member_id, gs.created_at AS entry_date,
                   gs.rating_cleanliness  AS cleanliness,
                   gs.rating_equipment    AS equipment,
                   gs.rating_staff        AS staff,
                   gs.rating_facility     AS facility,
                   gs.rating_lockers      AS lockers,
                   gs.rating_crowdedness  AS crowding,
                   gs.feedback, gs.sentiment_label, gs.sentiment_score, gs.emotion_label, gs.emotion_score
            FROM gym_sentiment gs
            {$branchJoin}
            WHERE gs.created_at >= :start AND gs.created_at < DATE_ADD(:end, INTERVAL 1 DAY)
            {$branchWhere}
        ")->bind(':start', $period_start)->bind(':end', $period_end);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        $rows = $q->resultSet();

        return fiBuildAggregate($rows, FI_GYM_THEMES, $period_start, $period_end);
    }
}

if (!function_exists('fiGenerateSummaryText')) {
    /**
     * Deterministic, template-based natural-language summary from the
     * aggregate's own numbers — NEVER concatenates raw comment text.
     */
    function fiGenerateSummaryText(array $agg, string $scopeLabel, ?array $priorAgg = null): string {
        if ($agg['volume'] === 0) {
            return "No feedback was submitted for {$scopeLabel} during this period.";
        }

        $volume  = $agg['volume'];
        $smallN  = $volume < 5; // below this, percentages read as false precision — use raw counts/soft language instead
        $sentences = [];

        $posPct = $agg['sentiment_pct']['Positive'] ?? null;
        $tone = $posPct === null ? null : ($posPct >= 75 ? 'strongly positive' : ($posPct >= 50 ? 'generally positive' : ($posPct >= 30 ? 'mixed' : 'largely negative')));

        $sentences[] = sprintf(
            '%s received %d feedback %s this period, averaging %s out of 5 stars%s.',
            $scopeLabel,
            $volume,
            $volume === 1 ? 'entry' : 'entries',
            $agg['avg_rating'] !== null ? number_format((float)$agg['avg_rating'], 1) : 'N/A',
            $tone !== null ? " — overall tone was {$tone}" : ''
        );

        // A theme that shows up as BOTH praised and flagged (common with small
        // samples, or two members disagreeing) reads as a contradiction if
        // narrated as a plain compliment and separately as the top complaint —
        // call it out honestly as mixed instead of picking a side.
        $complimentThemes = array_column($agg['recurring_compliments'], 'theme');
        $complaintThemes  = array_column($agg['recurring_complaints'], 'theme');
        $mixedThemes      = array_intersect($complimentThemes, $complaintThemes);

        $praiseOnly = array_filter($agg['recurring_compliments'], fn($c) => !in_array($c['theme'], $mixedThemes, true));
        $concernOnly = array_filter($agg['recurring_complaints'], fn($c) => !in_array($c['theme'], $mixedThemes, true));

        if (!empty($mixedThemes)) {
            $labels = array_map(fn($t) => fiThemeLabel($t), array_slice(array_values($mixedThemes), 0, 2));
            $sentences[] = 'Feedback on ' . fiJoinList($labels) . ' was mixed this period — praised by some members, flagged by others.';
        }

        if (!empty($praiseOnly)) {
            $names = array_map(fn($c) => $c['label'], array_slice(array_values($praiseOnly), 0, 2));
            $sentences[] = 'Members consistently praised ' . fiJoinList($names) . '.';
        }

        if (!empty($concernOnly)) {
            $top = array_values($concernOnly)[0];
            $sentences[] = $smallN
                ? sprintf('The main area to watch was %s, mentioned by %d of %d members.', $top['label'], $top['count'], $volume)
                : sprintf('The most common improvement area was %s, appearing in %d%% of submitted feedback (%d %s).',
                    $top['label'], (int)round(100 * $top['count'] / $volume), $top['count'], $top['count'] === 1 ? 'entry' : 'entries');
        } elseif (empty($mixedThemes)) {
            $sentences[] = 'No significant recurring complaints were identified this period.';
        }

        if ($posPct !== null) {
            $trendNote = '';
            $priorPos = $priorAgg['sentiment_pct']['Positive'] ?? null;
            if ($priorPos !== null) {
                $delta = round($posPct - $priorPos, 1);
                if (abs($delta) >= 15) {
                    $trendNote = ' — a notable ' . ($delta > 0 ? 'improvement' : 'decline') . " from last period ({$priorPos}% positive then)";
                } elseif (abs($delta) >= 5) {
                    $trendNote = ' — ' . ($delta > 0 ? 'an improvement' : 'a dip') . ' from last period';
                } elseif (abs($delta) >= 1) {
                    $trendNote = ' — roughly steady versus last period';
                }
            }
            $sentences[] = "Overall sentiment remains {$tone} ({$posPct}% positive)" . $trendNote . '.';
        }

        // Emotion is a nice-to-have nuance layer, not a headline — only worth a
        // sentence when it's a clear majority signal. The underlying emotion
        // model is English-only and prone to over-reading mild words ("a bit
        // worn", "hard to get") as sadness/anger even inside an otherwise
        // positive review (see ml/sentiment_service.py's own documented
        // limitation) — so when its top emotion contradicts the sentiment-
        // based tone above, say so as a caveat instead of stating it as flat
        // fact. That reads as trustworthy; a bare "dominant emotion: Sadness"
        // next to "66.7% positive" just reads as a self-contradicting report.
        if (!empty($agg['emotion_distribution'])) {
            $emotions = $agg['emotion_distribution'];
            $emotionTotal = array_sum($emotions);
            arsort($emotions);
            $topEmotionKey   = array_key_first($emotions);
            $topEmotionShare = $emotionTotal > 0 ? $emotions[$topEmotionKey] / $emotionTotal : 0;
            $negativeLeaning = in_array($topEmotionKey, ['anger', 'disgust', 'sadness', 'fear'], true);
            $label = FI_EMOTION_BASE_LABEL[$topEmotionKey] ?? ucfirst($topEmotionKey);

            if ($topEmotionShare >= 0.5) {
                $toneAligned = !$negativeLeaning || $tone === null || $tone === 'largely negative' || $tone === 'mixed';
                $sentences[] = $toneAligned
                    ? "The most common emotional tone in members' feedback was {$label}."
                    : "The tone-detection model picked up some {$label} in members' wording, though the feedback itself read positively overall — likely a mild word choice rather than real dissatisfaction.";
            }
        }

        if (array_key_exists('would_recommend_pct', $agg) && $agg['would_recommend_pct'] !== null) {
            $recPct = (float)$agg['would_recommend_pct'];
            $recDisplay = abs($recPct - round($recPct)) < 0.05 ? (string)round($recPct) : number_format($recPct, 1);
            $sentences[] = sprintf('%s%% of members said they would recommend this trainer to others.', $recDisplay);
        }

        return implode(' ', $sentences);
    }
}

if (!function_exists('fiGenerateRecommendations')) {
    /**
     * Weakness/complaint themes -> canned actionable recommendations,
     * plus one positive-reinforcement recommendation for the top strength.
     */
    function fiGenerateRecommendations(array $agg): array {
        $recs = [];
        $used = [];

        foreach ($agg['weaknesses'] as $theme => $avg) {
            if (count($recs) >= 3) break;
            if (isset(FI_RECOMMENDATION_TEMPLATES[$theme])) {
                $recs[] = FI_RECOMMENDATION_TEMPLATES[$theme];
                $used[$theme] = true;
            }
        }

        foreach ($agg['recurring_complaints'] as $c) {
            if (count($recs) >= 3) break;
            $theme = $c['theme'];
            if (isset($used[$theme]) || !isset(FI_RECOMMENDATION_TEMPLATES[$theme])) continue;
            $recs[] = FI_RECOMMENDATION_TEMPLATES[$theme];
            $used[$theme] = true;
        }

        if (!empty($agg['strengths'])) {
            $topTheme = array_key_first($agg['strengths']);
            $recs[] = 'Maintain your strong ' . fiThemeLabel($topTheme) . ' — it is one of the most consistently praised aspects of your sessions.';
        }

        if (empty($recs)) {
            $recs[] = 'No specific improvement areas were identified this period — keep up the consistent performance.';
        }

        return $recs;
    }
}

if (!function_exists('fiPreviousPeriodStart')) {
    /** The period_start of the period immediately before $period_start, for the same $period_type. */
    function fiPreviousPeriodStart(string $period_type, string $period_start): string {
        switch ($period_type) {
            case 'week':    return date('Y-m-d', strtotime($period_start . ' -1 week'));
            case 'quarter': return date('Y-m-d', strtotime($period_start . ' -3 months'));
            case 'year':    return date('Y-m-d', strtotime($period_start . ' -1 year'));
            case 'month':
            default:        return date('Y-m-d', strtotime($period_start . ' -1 month'));
        }
    }
}

if (!function_exists('fiThemeStreak')) {
    /**
     * How many consecutive PRIOR periods (immediately before $period_start,
     * walking backward) had $theme in their saved top_complaints — i.e. is
     * this a complaint that just started, or one that's been flagged
     * repeatedly? Reuses summaries already saved by past runs rather than
     * re-aggregating old date ranges.
     *
     * Stops (does not count) at the first period that is either missing a
     * saved summary or doesn't mention the theme — a gap in the record
     * can't be read as "still ongoing," so it can't extend the streak.
     */
    function fiThemeStreak(string $scope, ?int $trainer_id, string $period_type, string $period_start, string $theme, int $maxLookback = 11): int {
        $rows = Database::getInstance()->query("
            SELECT period_start, top_complaints
            FROM ai_feedback_summaries
            WHERE scope = :scope AND period_type = :ptype AND trainer_id <=> :tid
              AND period_start < :pstart
            ORDER BY period_start DESC
            LIMIT :lim
        ")->bind(':scope', $scope)->bind(':ptype', $period_type)->bind(':tid', $trainer_id)
          ->bind(':pstart', $period_start)->bind(':lim', $maxLookback)->resultSet();

        $streak   = 0;
        $expected = fiPreviousPeriodStart($period_type, $period_start);
        foreach ($rows as $row) {
            if ($row['period_start'] !== $expected) break; // gap — can't confirm it was ongoing through the missing period(s)
            $themes = array_column(json_decode($row['top_complaints'] ?? '[]', true) ?: [], 'theme');
            if (!in_array($theme, $themes, true)) break;
            $streak++;
            $expected = fiPreviousPeriodStart($period_type, $expected);
        }
        return $streak;
    }
}

if (!function_exists('fiComputeVerdict')) {
    /**
     * The single "does a PM need to act on this?" signal, boiled down from
     * two things prose alone can't convey at a glance: whether the top
     * complaint is a repeating pattern (via fiThemeStreak()) rather than a
     * one-off, and whether sentiment swung notably versus last period. Kept
     * to two clear drivers instead of a weighted score so the verdict_note
     * can always cite the specific evidence behind it (explainable, same
     * philosophy as the rest of this file).
     *
     * @return array{verdict:string,note:?string} verdict is 'action'|'monitor'|'ok'
     */
    function fiComputeVerdict(array $agg, ?array $priorAgg, string $scope, ?int $trainer_id, string $period_type, string $period_start): array {
        if ($agg['volume'] === 0) {
            return ['verdict' => 'ok', 'note' => null];
        }

        $topComplaint = $agg['recurring_complaints'][0] ?? null;
        $streak = 0;
        if ($topComplaint !== null) {
            // +1 to count the CURRENT period itself, not just the prior ones fiThemeStreak() walks.
            $streak = 1 + fiThemeStreak($scope, $trainer_id, $period_type, $period_start, $topComplaint['theme']);
        }

        // Same >=15-point threshold fiGenerateSummaryText() already calls "notable" for a trend sentence,
        // reused here so the verdict and the prose it sits above never disagree about what counts as notable.
        $posPct   = $agg['sentiment_pct']['Positive'] ?? null;
        $priorPos = $priorAgg['sentiment_pct']['Positive'] ?? null;
        $notableDecline = ($posPct !== null && $priorPos !== null && ($posPct - $priorPos) <= -15);

        if ($streak >= 3) {
            return ['verdict' => 'action', 'note' => sprintf(
                '%s has been flagged for %d consecutive months — a recurring issue worth addressing directly.',
                $topComplaint['label'], $streak
            )];
        }
        if ($notableDecline) {
            return ['verdict' => 'action', 'note' => sprintf(
                'Positive sentiment dropped from %s%% to %s%% versus last period.',
                rtrim(rtrim(number_format((float)$priorPos, 1), '0'), '.'),
                rtrim(rtrim(number_format((float)$posPct, 1), '0'), '.')
            )];
        }
        if ($streak === 2) {
            return ['verdict' => 'monitor', 'note' => $topComplaint['label'] . ' was also flagged last period — worth watching.'];
        }

        // A single new mention (streak === 1) isn't yet a pattern — it's already
        // surfaced by the "Top concern" highlight chip, so the verdict stays 'ok'
        // rather than crying wolf on one comment.
        return ['verdict' => 'ok', 'note' => null];
    }
}

if (!function_exists('fiSaveSummary')) {
    /**
     * Upserts one row into ai_feedback_summaries. Returns the summary_id
     * whether this was a fresh insert or an update to an existing period
     * (via the LAST_INSERT_ID(summary_id) trick in the UPDATE clause).
     */
    function fiSaveSummary(
        string $scope, ?int $trainer_id, string $period_type,
        string $period_start, string $period_end,
        array $aggregate, string $summaryText, array $recommendations, array $verdict,
        string $summarySource = 'template'
    ): int {
        $db = Database::getInstance();

        // NOT a plain INSERT ... ON DUPLICATE KEY UPDATE: the uniq_period key
        // includes trainer_id, which is NULL for every gym-scope row — and
        // InnoDB never treats two NULLs as equal for uniqueness, so ON
        // DUPLICATE KEY never fired for scope='gym' and each run silently
        // inserted a fresh duplicate row instead of refreshing the existing
        // one. Delete-then-insert with a NULL-safe match (<=>) works for
        // both scopes uniformly.
        $db->query("
            DELETE FROM ai_feedback_summaries
            WHERE scope = :scope AND period_type = :ptype AND period_start = :pstart
              AND trainer_id <=> :tid
        ")->bind(':scope', $scope)
          ->bind(':ptype', $period_type)
          ->bind(':pstart', $period_start)
          ->bind(':tid', $trainer_id)
          ->execute();

        $db->query("
            INSERT INTO ai_feedback_summaries
                (scope, trainer_id, period_type, period_start, period_end, summary_text,
                 strengths, weaknesses, top_complaints, top_compliments, recommendations,
                 category_averages, sentiment_pct, would_recommend_pct,
                 verdict, verdict_note, summary_source, source_review_count, generated_at)
            VALUES
                (:scope, :tid, :ptype, :pstart, :pend, :text,
                 :str, :weak, :comp, :compl, :recs,
                 :catavg, :sentpct, :recpct,
                 :verdict, :vnote, :source, :n, NOW())
        ")->bind(':scope', $scope)
          ->bind(':tid', $trainer_id)
          ->bind(':ptype', $period_type)
          ->bind(':pstart', $period_start)
          ->bind(':pend', $period_end)
          ->bind(':text', $summaryText)
          ->bind(':str', json_encode(array_keys($aggregate['strengths'])))
          ->bind(':weak', json_encode(array_keys($aggregate['weaknesses'])))
          ->bind(':comp', json_encode($aggregate['recurring_complaints']))
          ->bind(':compl', json_encode($aggregate['recurring_compliments']))
          ->bind(':recs', json_encode($recommendations))
          ->bind(':catavg', json_encode($aggregate['category_averages']))
          ->bind(':sentpct', json_encode($aggregate['sentiment_pct']))
          ->bind(':recpct', $aggregate['would_recommend_pct'])
          ->bind(':verdict', $verdict['verdict'])
          ->bind(':vnote', $verdict['note'])
          ->bind(':source', $summarySource)
          ->bind(':n', $aggregate['volume'])
          ->execute();

        return (int)$db->lastInsertId();
    }
}

if (!function_exists('fiGenerateAndSaveSummary')) {
    /**
     * One-call orchestration: aggregate -> summary text -> recommendations
     * -> save. Used by cron/generate_ai_summaries.php and the PM
     * "Generate Summaries" on-demand trigger.
     *
     * Summary text tries a real Claude API call first (fiGenerateNarrativeViaLLM()
     * in ai_narrative_client.php), handed the SAME computed $aggregate/$verdict
     * as facts — never raw feedback text, never a number the model invented
     * itself. Falls back to the deterministic fiGenerateSummaryText() template
     * on any failure (no API key configured, network error, refusal, etc.) so
     * this call can never break the batch job.
     */
    function fiGenerateAndSaveSummary(
        string $scope, ?int $trainer_id, string $period_type,
        string $period_start, string $period_end, string $scopeLabel,
        ?array $priorAgg = null
    ): array {
        $aggregate = ($scope === 'trainer' && $trainer_id !== null)
            ? fiAggregateTrainerFeedback($trainer_id, $period_start, $period_end)
            : fiAggregateGymFeedback($period_start, $period_end);

        $recommendations = fiGenerateRecommendations($aggregate);
        $verdict         = fiComputeVerdict($aggregate, $priorAgg, $scope, $trainer_id, $period_type, $period_start);

        $summaryText   = fiGenerateNarrativeViaLLM($aggregate, $scopeLabel, $priorAgg, $verdict);
        $summarySource = 'ai';
        if ($summaryText === null) {
            $summaryText   = fiGenerateSummaryText($aggregate, $scopeLabel, $priorAgg);
            $summarySource = 'template';
        }

        $summary_id = fiSaveSummary($scope, $trainer_id, $period_type, $period_start, $period_end, $aggregate, $summaryText, $recommendations, $verdict, $summarySource);

        return [
            'summary_id'      => $summary_id,
            'aggregate'       => $aggregate,
            'summary_text'    => $summaryText,
            'summary_source'  => $summarySource,
            'recommendations' => $recommendations,
            'verdict'         => $verdict['verdict'],
            'verdict_note'    => $verdict['note'],
        ];
    }
}

if (!function_exists('fiGenerateSummariesForActivePeriods')) {
    /**
     * Regenerates the current month's AI summary for every active trainer
     * + the gym-wide scope, plus the just-completed previous month (in
     * case this hasn't run since the month rolled over). Idempotent via
     * ai_feedback_summaries' UNIQUE(scope, trainer_id, period_type,
     * period_start) key — re-running mid-month just refreshes the row.
     * Shared by cron/generate_ai_summaries.php and the PM "Generate
     * Summaries Now" on-demand trigger (rating_admin_api.php).
     *
     * @return array{generated:int, errors:int}
     */
    function fiGenerateSummariesForActivePeriods(): array {
        $db = Database::getInstance();

        $periods = [
            [date('Y-m-01'), date('Y-m-t')],
            [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
        ];

        $trainers = $db->query("
            SELECT t.trainer_id, CONCAT(u.first_name, ' ', u.last_name) AS name
            FROM trainers t JOIN users u ON t.user_id = u.user_id
            WHERE t.is_active = 1
        ")->resultSet();

        $generated = 0;
        $errors    = 0;

        foreach ($periods as [$start, $end]) {
            $priorLen   = strtotime($end) - strtotime($start);
            $priorStart = date('Y-m-d', strtotime($start) - $priorLen - 86400);
            $priorEnd   = date('Y-m-d', strtotime($start) - 86400);

            try {
                $priorAgg = fiAggregateGymFeedback($priorStart, $priorEnd);
                fiGenerateAndSaveSummary('gym', null, 'month', $start, $end, 'JC Fitness', $priorAgg);
                $generated++;
            } catch (Exception $e) {
                error_log('fiGenerateSummariesForActivePeriods (gym ' . $start . '): ' . $e->getMessage());
                $errors++;
            }

            foreach ($trainers as $t) {
                try {
                    $priorAgg = fiAggregateTrainerFeedback((int)$t['trainer_id'], $priorStart, $priorEnd);
                    fiGenerateAndSaveSummary('trainer', (int)$t['trainer_id'], 'month', $start, $end, $t['name'], $priorAgg);
                    $generated++;
                } catch (Exception $e) {
                    error_log('fiGenerateSummariesForActivePeriods (trainer ' . $t['trainer_id'] . ' ' . $start . '): ' . $e->getMessage());
                    $errors++;
                }
            }
        }

        return ['generated' => $generated, 'errors' => $errors];
    }
}

if (!function_exists('fiWeeklyGymModerationBreakdown')) {
    /**
     * Raw weekly gym_sentiment breakdown (submission count, avg rating,
     * raw positive/neutral/negative COUNTS, pending-ML count) for the
     * admin moderation "Gym Sentiment" tab.
     *
     * Deliberately NOT the same thing as fiTrendSeries('gym_sentiment', ...):
     * that function returns a percentage-based, granularity-flexible trend
     * series built for charting (positive_pct/negative_pct, grouped by a
     * computed date-format period label). This function groups on the
     * existing `week_start` column directly and returns raw counts, which
     * is what the moderation table's columns (Responses/Avg★/Positive/
     * Neutral/Negative/Pending ML) actually render. The two were previously
     * two independent hand-written queries in rating_admin_api.php (see
     * migrations/refactor notes); this extraction gives the moderation
     * view's specific shape one canonical home without forcing it through
     * a helper built for a different shape/purpose.
     *
     * @return array ordered most-recent week first
     */
    // $branch_id: see fiAggregateGymFeedback() — same member->user->branch join,
    // null = gym-wide (unchanged prior behavior).
    function fiWeeklyGymModerationBreakdown(int $weeks = 8, ?int $branch_id = null): array {
        $branchJoin  = $branch_id !== null ? "JOIN members m2 ON gs.member_id = m2.member_id JOIN users u2 ON m2.user_id = u2.user_id" : "";
        $branchWhere = $branch_id !== null ? "AND u2.branch_id = :branch_id" : "";

        $q = Database::getInstance()->query("
            SELECT gs.week_start,
                   COUNT(*)                             AS submissions,
                   ROUND(AVG(gs.rating), 2)             AS avg_rating,
                   SUM(gs.sentiment_label = 'Positive') AS pos,
                   SUM(gs.sentiment_label = 'Neutral')  AS neu,
                   SUM(gs.sentiment_label = 'Negative') AS neg,
                   SUM(gs.sentiment_run_at IS NULL)     AS pending_ml
            FROM gym_sentiment gs
            {$branchJoin}
            WHERE gs.week_start >= DATE_SUB(CURDATE(), INTERVAL :weeks WEEK)
            {$branchWhere}
            GROUP BY gs.week_start
            ORDER BY gs.week_start DESC
        ")->bind(':weeks', $weeks);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        return $q->resultSet();
    }
}

if (!function_exists('fiMonthlyGymModerationBreakdown')) {
    /**
     * Same shape as fiWeeklyGymModerationBreakdown(), grouped by calendar
     * month (on created_at, since week_start only buckets by ISO week) —
     * powers the Excel export's "Monthly Trend" sheet so PMs can see
     * sentiment history beyond the dashboard's 8-week window.
     *
     * @return array ordered most-recent month first
     */
    function fiMonthlyGymModerationBreakdown(int $months = 12, ?int $branch_id = null): array {
        $branchJoin  = $branch_id !== null ? "JOIN members m2 ON gs.member_id = m2.member_id JOIN users u2 ON m2.user_id = u2.user_id" : "";
        $branchWhere = $branch_id !== null ? "AND u2.branch_id = :branch_id" : "";

        $q = Database::getInstance()->query("
            SELECT DATE_FORMAT(gs.created_at, '%Y-%m-01') AS month_start,
                   COUNT(*)                             AS submissions,
                   ROUND(AVG(gs.rating), 2)             AS avg_rating,
                   SUM(gs.sentiment_label = 'Positive') AS pos,
                   SUM(gs.sentiment_label = 'Neutral')  AS neu,
                   SUM(gs.sentiment_label = 'Negative') AS neg,
                   SUM(gs.sentiment_run_at IS NULL)     AS pending_ml
            FROM gym_sentiment gs
            {$branchJoin}
            WHERE gs.created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL :months MONTH)
            {$branchWhere}
            GROUP BY month_start
            ORDER BY month_start DESC
        ")->bind(':months', $months - 1);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        return $q->resultSet();
    }
}

if (!function_exists('fiTrendSeries')) {
    /**
     * Grouped trend series (volume, avg rating, positive/negative %) at
     * week/month/quarter/year granularity — powers every trend chart.
     *
     * @param string   $table       'session_ratings' | 'gym_sentiment'
     * @param string   $granularity 'week'|'month'|'quarter'|'year'
     * @param int      $periods     how many recent periods to return
     * @param int|null $trainer_id  scope to one trainer (session_ratings only)
     */
    // $branch_id only applies to table='gym_sentiment' (joins member->user->branch —
    // session_ratings scoping is by trainer_id, a different axis, left untouched).
    function fiTrendSeries(string $table, string $granularity, int $periods, ?int $trainer_id = null, ?int $branch_id = null): array {
        if (!in_array($table, ['session_ratings', 'gym_sentiment'], true)) return [];
        $dateCol = "{$table}." . ($table === 'gym_sentiment' ? 'created_at' : 'rated_at');
        if ($table === 'gym_sentiment') $trainer_id = null; // gym feedback has no trainer_id to scope by
        if ($table === 'session_ratings') $branch_id = null; // not wired for this axis here — see comment above

        switch ($granularity) {
            case 'week':    $periodExpr = "DATE_FORMAT({$dateCol}, '%x-W%v')";      $unit = 'WEEK';    break;
            case 'quarter': $periodExpr = "CONCAT(YEAR({$dateCol}), '-Q', QUARTER({$dateCol}))"; $unit = 'QUARTER'; break;
            case 'year':    $periodExpr = "YEAR({$dateCol})";                       $unit = 'YEAR';    break;
            case 'month':
            default:        $periodExpr = "DATE_FORMAT({$dateCol}, '%Y-%m')";       $unit = 'MONTH';   break;
        }

        // Table-qualified throughout — the branch join below adds members/users
        // to the FROM clause, and gym_sentiment.rating/sentiment_label etc.
        // would otherwise be ambiguous against those (or any future join).
        $branchJoin = $branch_id !== null ? "JOIN members m ON {$table}.member_id = m.member_id JOIN users u ON m.user_id = u.user_id" : "";

        $sql = "
            SELECT {$periodExpr} AS period_label,
                   MIN(DATE({$dateCol})) AS period_date,
                   COUNT(*) AS volume,
                   AVG({$table}.rating) AS avg_rating,
                   SUM({$table}.sentiment_label = 'Positive') AS pos,
                   SUM({$table}.sentiment_label = 'Negative') AS neg,
                   SUM({$table}.sentiment_label IS NOT NULL) AS scored
            FROM {$table}
            {$branchJoin}
            WHERE {$dateCol} >= CURDATE() - INTERVAL :lookback {$unit}"
            . ($trainer_id !== null ? " AND {$table}.trainer_id = :tid" : "")
            . ($branch_id !== null ? " AND u.branch_id = :branch_id" : "") . "
            GROUP BY period_label
            ORDER BY period_date ASC
        ";

        $q = Database::getInstance()->query($sql)->bind(':lookback', $periods + 1);
        if ($trainer_id !== null) $q->bind(':tid', $trainer_id);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        $rows = $q->resultSet();

        $series = [];
        foreach ($rows as $r) {
            $scored = (int)$r['scored'];
            $series[] = [
                'period'       => $r['period_label'],
                'volume'       => (int)$r['volume'],
                'avg_rating'   => $r['avg_rating'] !== null ? round((float)$r['avg_rating'], 2) : null,
                'positive_pct' => $scored > 0 ? round(100 * $r['pos'] / $scored, 1) : null,
                'negative_pct' => $scored > 0 ? round(100 * $r['neg'] / $scored, 1) : null,
            ];
        }

        // INTERVAL lookback can straddle a partial extra period at the boundary — trim to exactly $periods, most recent last.
        if (count($series) > $periods) {
            $series = array_slice($series, -$periods);
        }
        return $series;
    }
}

if (!function_exists('fiTrendSeriesForPeriod')) {
    /**
     * Same shape/columns as fiTrendSeries(), but bounded by an explicit
     * [period_start, period_end] window instead of "trailing N periods
     * from today" (fiTrendSeries()'s WHERE clause always anchors to
     * CURDATE(), which can't express "just August 2026"). Powers the Gym
     * Sentiment Trend chart's specific-month picker (fiGymMonthPicker) —
     * when the user jumps to one past calendar month, this sub-divides
     * just that month instead of the rolling default view.
     *
     * Only 'day' and 'week' granularity are meaningful sub-divisions of a
     * single month (month/quarter/year would each collapse to exactly one
     * bucket), so those are the only two supported here — callers should
     * keep the other granularity options disabled in the UI while a
     * specific month is selected (see fiUpdateGymGranularityOptions() in
     * feedback_analytics.php).
     */
    function fiTrendSeriesForPeriod(string $table, string $granularity, string $period_start, string $period_end, ?int $trainer_id = null, ?int $branch_id = null): array {
        if (!in_array($table, ['session_ratings', 'gym_sentiment'], true)) return [];
        if (!in_array($granularity, ['day', 'week'], true)) $granularity = 'week';
        $dateCol = "{$table}." . ($table === 'gym_sentiment' ? 'created_at' : 'rated_at');
        if ($table === 'gym_sentiment') $trainer_id = null; // gym feedback has no trainer_id to scope by
        if ($table === 'session_ratings') $branch_id = null; // not wired for this axis here — see fiTrendSeries()

        $periodExpr = $granularity === 'day' ? "DATE({$dateCol})" : "DATE_FORMAT({$dateCol}, '%x-W%v')";

        $branchJoin = $branch_id !== null ? "JOIN members m ON {$table}.member_id = m.member_id JOIN users u ON m.user_id = u.user_id" : "";

        $sql = "
            SELECT {$periodExpr} AS period_label,
                   MIN(DATE({$dateCol})) AS period_date,
                   COUNT(*) AS volume,
                   AVG({$table}.rating) AS avg_rating,
                   SUM({$table}.sentiment_label = 'Positive') AS pos,
                   SUM({$table}.sentiment_label = 'Negative') AS neg,
                   SUM({$table}.sentiment_label IS NOT NULL) AS scored
            FROM {$table}
            {$branchJoin}
            WHERE {$dateCol} BETWEEN :pstart AND :pend"
            . ($trainer_id !== null ? " AND {$table}.trainer_id = :tid" : "")
            . ($branch_id !== null ? " AND u.branch_id = :branch_id" : "") . "
            GROUP BY period_label
            ORDER BY period_date ASC
        ";

        $q = Database::getInstance()->query($sql)
            ->bind(':pstart', $period_start . ' 00:00:00')
            ->bind(':pend', $period_end . ' 23:59:59');
        if ($trainer_id !== null) $q->bind(':tid', $trainer_id);
        if ($branch_id !== null) $q->bind(':branch_id', $branch_id);
        $rows = $q->resultSet();

        $series = [];
        foreach ($rows as $r) {
            $scored = (int)$r['scored'];
            $series[] = [
                'period'       => $r['period_label'],
                'volume'       => (int)$r['volume'],
                'avg_rating'   => $r['avg_rating'] !== null ? round((float)$r['avg_rating'], 2) : null,
                'positive_pct' => $scored > 0 ? round(100 * $r['pos'] / $scored, 1) : null,
                'negative_pct' => $scored > 0 ? round(100 * $r['neg'] / $scored, 1) : null,
            ];
        }
        return $series;
    }
}

if (!function_exists('fiAlertVolumeTrend')) {
    /**
     * Weekly positive/negative feedback VOLUME (raw counts, not %) across
     * trainer + gym feedback combined — powers the Themes & Alerts tab's
     * trend chart. Deliberately mirrors feedback_alerts' own negative/
     * positive definitions (rating<=2 OR sentiment=Negative; rating=5 AND
     * sentiment=Positive) rather than fiTrendSeries()'s plain sentiment-
     * label split, so the chart and the alert cards sitting below it can
     * never disagree about what counts as "negative"/"positive".
     */
    // $branch_id: trainer-source rows filter by the trainer's branch, gym-source
    // rows by the member's branch — same convention as feedback_alerts/top_themes.
    function fiAlertVolumeTrend(int $weeks = 12, ?int $branch_id = null): array {
        $trainerJoin  = $branch_id !== null ? "JOIN trainers t ON sr.trainer_id = t.trainer_id" : "";
        $trainerWhere = $branch_id !== null ? "AND t.branch_id = :branch_id1" : "";
        $gymJoin      = $branch_id !== null ? "JOIN members m2 ON gs.member_id = m2.member_id JOIN users u2 ON m2.user_id = u2.user_id" : "";
        $gymWhere     = $branch_id !== null ? "AND u2.branch_id = :branch_id2" : "";

        $q = Database::getInstance()->query("
            SELECT period_label, MIN(period_date) AS period_date, SUM(is_negative) AS neg, SUM(is_positive) AS pos
            FROM (
                SELECT DATE_FORMAT(sr.rated_at, '%x-W%v') AS period_label, DATE(sr.rated_at) AS period_date,
                       (sr.rating <= 2 OR sr.sentiment_label = 'Negative') AS is_negative,
                       (sr.rating = 5 AND sr.sentiment_label = 'Positive') AS is_positive
                FROM session_ratings sr
                {$trainerJoin}
                WHERE sr.is_hidden = 0 AND sr.rated_at >= CURDATE() - INTERVAL :weeks WEEK
                {$trainerWhere}
                UNION ALL
                SELECT DATE_FORMAT(gs.created_at, '%x-W%v') AS period_label, DATE(gs.created_at) AS period_date,
                       (gs.rating <= 2 OR gs.sentiment_label = 'Negative') AS is_negative,
                       (gs.rating = 5 AND gs.sentiment_label = 'Positive') AS is_positive
                FROM gym_sentiment gs
                {$gymJoin}
                WHERE gs.created_at >= CURDATE() - INTERVAL :weeks WEEK
                {$gymWhere}
            ) combined
            GROUP BY period_label
            ORDER BY period_date ASC
        ")->bind(':weeks', $weeks + 1);
        if ($branch_id !== null) { $q->bind(':branch_id1', $branch_id); $q->bind(':branch_id2', $branch_id); }
        $rows = $q->resultSet();

        $byPeriod = [];
        foreach ($rows as $r) {
            $byPeriod[$r['period_label']] = [
                'negative_count' => (int)$r['neg'],
                'positive_count' => (int)$r['pos'],
            ];
        }

        // Zero-fill every week in the range: GROUP BY only returns weeks that
        // had at least one submission, which silently shrinks a "last N weeks"
        // chart down to however many weeks happened to have activity — a
        // quiet week should read as a legitimate zero, not vanish and make the
        // chart's own "last N weeks" label a lie.
        $series = [];
        for ($i = $weeks - 1; $i >= 0; $i--) {
            $ts    = strtotime("-{$i} weeks");
            $label = date('o', $ts) . '-W' . date('W', $ts);
            $series[] = [
                'period'         => $label,
                'negative_count' => $byPeriod[$label]['negative_count'] ?? 0,
                'positive_count' => $byPeriod[$label]['positive_count'] ?? 0,
            ];
        }
        return $series;
    }
}

if (!function_exists('fiTrendDirection')) {
    /**
     * Compares the last two points of a fiTrendSeries() series ->
     * up/down/flat + delta. The "increase/decrease" detection.
     */
    function fiTrendDirection(array $series, string $key = 'avg_rating'): array {
        $n = count($series);
        if ($n < 2) return ['direction' => 'flat', 'delta' => 0.0, 'pct_change' => null];

        $prev = $series[$n - 2][$key] ?? null;
        $curr = $series[$n - 1][$key] ?? null;
        if ($prev === null || $curr === null) return ['direction' => 'flat', 'delta' => 0.0, 'pct_change' => null];

        $delta = round($curr - $prev, 2);
        $direction = $delta > 0.01 ? 'up' : ($delta < -0.01 ? 'down' : 'flat');
        $pct_change = $prev != 0 ? round(100 * $delta / abs($prev), 1) : null;

        return ['direction' => $direction, 'delta' => $delta, 'pct_change' => $pct_change];
    }
}
