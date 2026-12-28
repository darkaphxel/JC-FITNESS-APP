<?php
// ============================================
// JACK — JC FITNESS FAQ CHATBOT API
// Public endpoint (no login required — lives on the homepage).
// Matches a free-text question against the `faqs` table and returns
// the best answer as JSON. No external AI calls; matching is done
// with keyword/token scoring against `faqs.question` + `faqs.keywords`.
//
// v2 additions: stemming + rarity(IDF)-weighted scoring tiered as
// exact match > keyword-phrase hits > word rarity > raw overlap;
// live-data answers for branches/hours/rates/etc. via
// `faqs.dynamic_source`; an inquiry-handoff hint on "not found".
// ============================================

header('Content-Type: application/json');

require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';

// Filler/stop words — appear in nearly every FAQ phrasing and don't
// help discriminate between topics (e.g. "how do I check/see/view my X").
const JACK_STOPWORDS = [
    'a', 'an', 'the', 'is', 'are', 'was', 'were', 'am', 'be', 'been',
    'do', 'does', 'did', 'doing',
    'i', 'im', 'my', 'me', 'you', 'your', 'we', 'us', 'our',
    'how', 'can', 'could', 'would', 'should', 'will',
    'where', 'what', 'which', 'who', 'when', 'why',
    'to', 'for', 'in', 'on', 'of', 'at', 'about', 'with', 'and', 'or', 'if',
    'please', 'tell', 'know', 'get', 'see', 'check', 'view', 'find', 'have', 'has',
    'this', 'that', 'there', 'need', 'want', 'like', 'just', 'ko', 'po', 'ba', 'ng',
];

// Never match on a single weak keyword: an FAQ needs an exact hit, a
// real keyword-phrase hit, or at least this many overlapping content
// words before it's accepted as a match.
const JACK_MIN_OVERLAP_WITHOUT_KEYWORD = 2;
const JACK_MIN_CONFIDENCE              = 0.5;
const JACK_AMBIGUOUS_RATIO             = 0.85; // "within ~15%" of the top score
const JACK_FALLBACK_MSG                = "I couldn't find that in our FAQs. You can pick one of the questions below, or send it straight to our staff.";

function jack_normalize(string $text): string
{
    $text = mb_strtolower(trim($text));
    // Strip punctuation, keep letters/numbers/spaces
    $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
    // Collapse repeated whitespace
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

// Light plural stemmer: "branches" -> "branch", "prices" -> "price".
// Not a real linguistic stemmer — just enough to stop "workout" vs
// "workouts" from being scored as unrelated words.
function jack_stem(string $word): string
{
    if (preg_match('/(ches|shes|xes|zes|ses)$/', $word)) {
        return substr($word, 0, -2);
    }
    if (mb_strlen($word) > 3 && substr($word, -1) === 's' && substr($word, -2) !== 'ss') {
        return substr($word, 0, -1);
    }
    return $word;
}

function jack_tokenize(string $normalizedText): array
{
    if ($normalizedText === '') return [];
    $words = explode(' ', $normalizedText);
    $words = array_filter($words, function ($w) {
        return mb_strlen($w) >= 2 && !in_array($w, JACK_STOPWORDS, true);
    });
    $stemmed = array_map('jack_stem', $words);
    return array_values(array_unique($stemmed));
}

// Splits a comma-separated keyword column into normalized phrases
// (kept as whole phrases — not tokenized — for substring matching).
function jack_keyword_phrases(string $keywordColumn): array
{
    $phrases = array_map('jack_normalize', explode(',', $keywordColumn));
    $phrases = array_filter($phrases, fn($p) => $p !== '');
    return array_values(array_unique($phrases));
}

function jack_active_faqs(Database $db): array
{
    return $db->query("SELECT id, question, keywords, answer, category, dynamic_source FROM faqs WHERE status = 1 ORDER BY id ASC")->resultSet();
}

// Document frequency of each stemmed token across all active FAQs'
// combined question+keyword bag — used for rarity (IDF-style) weighting
// so a word that appears in almost every FAQ (weak signal) counts for
// less than a word that appears in only one or two (strong signal).
function jack_build_doc_freq(array $faqs): array
{
    $df = [];
    foreach ($faqs as $faq) {
        $bag = array_unique(array_merge(
            jack_tokenize(jack_normalize($faq['question'])),
            jack_tokenize(jack_normalize(str_replace(',', ' ', (string)$faq['keywords'])))
        ));
        foreach ($bag as $t) {
            $df[$t] = ($df[$t] ?? 0) + 1;
        }
    }
    return $df;
}

function jack_idf(string $token, array $docFreq, int $totalFaqs): float
{
    $df = $docFreq[$token] ?? 1;
    return log(1 + ($totalFaqs / max(1, $df)));
}

// Scores every active FAQ against the user's input. Priority order
// (per spec): exact match > keyword-phrase count > word rarity > raw
// word overlap. The first three combine into one composite integer
// score (exact dwarfs keyword count, which dwarfs rarity) so sorting
// by score alone reproduces the tiered priority; raw overlap is folded
// in last as a final tiebreaker and also kept for the "never match on
// one weak keyword" guard.
function jack_score_faqs(string $userNorm, array $userTokens, array $faqs, array $docFreq, int $totalFaqs): array
{
    $results = [];
    foreach ($faqs as $faq) {
        $questionNorm   = jack_normalize($faq['question']);
        $questionTokens = jack_tokenize($questionNorm);
        $keywordPhrases = jack_keyword_phrases((string)$faq['keywords']);
        $keywordTokens  = jack_tokenize(str_replace(',', ' ', (string)$faq['keywords']));

        $exact = ($userNorm === $questionNorm) || in_array($userNorm, $keywordPhrases, true);

        $keywordPhraseHits = 0;
        if (!$exact) {
            foreach ($keywordPhrases as $kp) {
                if (mb_strlen($kp) < 3) continue;
                if (str_contains($userNorm, $kp) || (mb_strlen($userNorm) >= 3 && str_contains($kp, $userNorm))) {
                    $keywordPhraseHits++;
                }
            }
        }

        $rarityScore  = 0.0;
        $overlapCount = 0;
        foreach ($userTokens as $t) {
            if (in_array($t, $keywordTokens, true)) {
                $rarityScore += 2 * jack_idf($t, $docFreq, $totalFaqs);
                $overlapCount++;
            } elseif (in_array($t, $questionTokens, true)) {
                $rarityScore += 1 * jack_idf($t, $docFreq, $totalFaqs);
                $overlapCount++;
            }
        }

        if (!$exact && $keywordPhraseHits === 0 && $overlapCount === 0) continue;

        // Composite score: each tier is weighted far above the one
        // below it, so ranking by this single number still respects
        // exact > keyword-phrase-count > rarity > overlap.
        $score = ($exact ? 100000 : 0)
            + ($keywordPhraseHits * 1000)
            + (int) round($rarityScore * 100)
            + $overlapCount;

        if ($exact) {
            $confidence = 1.0;
        } else {
            $tokenCount = max(1, count($userTokens));
            $confidence = 0.0;
            if ($keywordPhraseHits > 0) $confidence += 0.55;
            $confidence += min(0.35, ($rarityScore / $tokenCount) * 0.35);
            $confidence += min(0.10, ($overlapCount / $tokenCount) * 0.10);
            $confidence = min(0.97, $confidence);
        }

        $results[] = [
            'faq'               => $faq,
            'score'             => $score,
            'confidence'        => round($confidence, 2),
            'exact'             => $exact,
            'keywordPhraseHits' => $keywordPhraseHits,
            'overlapCount'      => $overlapCount,
        ];
    }

    usort($results, fn($a, $b) => $b['score'] <=> $a['score']);
    return $results;
}

function jack_faq_brief(array $faq): array
{
    return ['id' => (int)$faq['id'], 'question' => $faq['question']];
}

// A few starter/related suggestions, optionally excluding one FAQ id.
function jack_suggestions(array $faqs, int $excludeId = 0, int $limit = 4): array
{
    $out = [];
    foreach ($faqs as $faq) {
        if ((int)$faq['id'] === $excludeId) continue;
        $out[] = jack_faq_brief($faq);
        if (count($out) >= $limit) break;
    }
    return $out;
}

// ── Live-data answer builders ────────────────────────────────────
// Each one queries real tables and throws on anything unusable; the
// caller (jack_resolve_answer) always falls back to the FAQ's stored
// static `answer` on failure, so a schema hiccup never breaks the chat.

function jack_build_branches_answer(Database $db): string
{
    $rows = $db->query("SELECT branch_name, address, city, contact_number FROM branches WHERE is_active = 1 ORDER BY branch_id ASC")->resultSet();
    if (!$rows) throw new RuntimeException('no active branches');

    $lines = [];
    foreach ($rows as $r) {
        $line = trim((string)$r['branch_name']);
        $loc  = trim((string)$r['address']);
        if (!empty($r['city'])) $loc .= ($loc ? ', ' : '') . $r['city'];
        if ($loc) $line .= ' — ' . $loc;
        if (!empty($r['contact_number'])) $line .= ' (' . $r['contact_number'] . ')';
        $lines[] = $line;
    }

    $count = count($lines);
    return "We have {$count} branch" . ($count === 1 ? '' : 'es') . ":\n" . implode("\n", $lines);
}

function jack_build_hours_answer(Database $db): string
{
    $rows = $db->query("SELECT branch_name, operating_hours FROM branches WHERE is_active = 1 ORDER BY branch_id ASC")->resultSet();
    if (!$rows) throw new RuntimeException('no active branches');

    $days  = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    $lines = [];
    $summaries = [];

    foreach ($rows as $r) {
        $hours = json_decode((string)$r['operating_hours'], true);
        if (!is_array($hours)) continue;

        $values  = array_map(fn($d) => $hours[$d] ?? '?', $days);
        $uniques = array_unique($values);

        if (count($uniques) === 1) {
            $summary = (string) reset($uniques);
            $lines[] = $r['branch_name'] . ': ' . $summary;
            $summaries[] = $summary;
        } else {
            $perDay = [];
            foreach ($days as $i => $d) $perDay[] = ucfirst($d) . ' ' . $values[$i];
            $lines[] = $r['branch_name'] . ': ' . implode(', ', $perDay);
            $summaries[] = null; // mixed schedule, can't collapse
        }
    }

    if (!$lines) throw new RuntimeException('no parsable operating_hours');

    // If every branch has the exact same simple summary, say it once.
    $uniqueSummaries = array_unique($summaries);
    if (count($rows) > 1 && count($uniqueSummaries) === 1 && $uniqueSummaries[0] !== null) {
        return "All JC Fitness branches are open " . $uniqueSummaries[0] . ".";
    }

    return "Gym hours:\n" . implode("\n", $lines);
}

// The price list members see (Settings › Payment plans): plans on sale, the one-time
// sign-up fees and the PT packages — includes/plan_pricing.php + pt_packages.php
function jack_build_rates_answer(Database $db): string
{
    require_once __DIR__ . '/../includes/pt_packages.php';
    $plans = array_values(array_filter(jcPlansOnSale('live'), fn($p) => empty($p['offer'])));
    if (!$plans) throw new RuntimeException('no active plans');
    $peso = fn($n) => "\u{20B1}" . number_format((float)$n, 0);

    $lines = array_map(fn($p) => $p['name'] . ': ' . $peso($p['amount']) . ' ' . jcPlanPer($p), $plans);
    $text  = "Current membership rates:\n" . implode("\n", $lines);
    if (jcPricingReady() && jcSignupFeesTotal() > 0) $text .= "\n\nOne-time for new members: " . jcSignupFeesText() . '.';
    if ($pt = jcPtPackagesOnSale()) {
        $text .= "\n\nPersonal training: " . implode(' · ', array_map(fn($k) => jcPtSessionsText($k['sessions']) . ' ' . $peso($k['price']), $pt)) . '.';
    }
    return $text . "\n\nYou'll pick your plan during sign-up.";
}

function jack_build_walkin_answer(Database $db): string
{
    $rows = $db->query("SELECT plan_name, price FROM membership_plans WHERE is_active = 1 AND plan_type = 'Pay-Per-Session' ORDER BY price ASC")->resultSet();
    if ($rows) {
        $lines = array_map(fn($r) => $r['plan_name'] . ': ' . "\u{20B1}" . number_format((float)$r['price'], 0), $rows);
        return "Walk-in / pay-per-session options:\n" . implode("\n", $lines);
    }
    // Honest answer, not a fabricated price — matches the FAQ's static fallback.
    return "We don't have a walk-in or pay-per-session rate published online right now. Send us an inquiry and our staff will confirm current walk-in pricing for you.";
}

function jack_build_equipment_answer(Database $db): string
{
    $rows = $db->query("SELECT equipment_name FROM equipment_types ORDER BY equipment_name ASC")->resultSet();
    if (!$rows) throw new RuntimeException('no equipment rows');

    $names = array_column($rows, 'equipment_name');
    $shown = array_slice($names, 0, 12);
    $more  = count($names) - count($shown);

    $text = "We're equipped with: " . implode(', ', $shown);
    if ($more > 0) $text .= ', and ' . $more . ' more';
    $text .= '.';
    return $text;
}

function jack_build_trainers_answer(Database $db): string
{
    $row   = $db->query("SELECT COUNT(*) AS c FROM trainers WHERE is_active = 1")->single();
    $count = (int)($row['c'] ?? 0);
    if ($count <= 0) throw new RuntimeException('no active trainers');

    require_once __DIR__ . '/../includes/pt_packages.php';
    $pt = jcPtPackagesOnSale();
    $offer = $pt ? ' Personal training comes in packages — from ' . jcPtSessionsText($pt[0]['sessions']) . " at \u{20B1}" . number_format((float)$pt[0]['price'], 0)
                 . ' up to ' . jcPtSessionsText($pt[count($pt) - 1]['sessions']) . " at \u{20B1}" . number_format((float)$pt[count($pt) - 1]['price'], 0)
                 . ' — and your trainer books each session with you.'
               : ' Ask the front desk about personal training sessions.';
    return "Yes! We have {$count} active certified trainers on our team." . $offer;
}

function jack_build_classes_answer(Database $db): string
{
    $rows = $db->query("SELECT plan_name, features FROM membership_plans WHERE is_active = 1")->resultSet();
    if (!$rows) throw new RuntimeException('no active plans');

    $withClasses = [];
    $without     = [];
    foreach ($rows as $r) {
        $features   = json_decode((string)$r['features'], true);
        $classesVal = is_array($features) ? ($features['classes'] ?? null) : null;
        if ($classesVal && mb_strtolower((string)$classesVal) !== 'none') {
            $withClasses[] = $r['plan_name'];
        } else {
            $without[] = $r['plan_name'];
        }
    }

    if (!$withClasses) throw new RuntimeException('no plan includes classes');

    $text = "Group classes are included with: " . implode(', ', $withClasses) . ".";
    if ($without) $text .= " Not included with: " . implode(', ', $without) . ".";
    return $text;
}

// Resolves the final answer text for a FAQ row: live DB data when
// `dynamic_source` is set, falling back to the stored static answer
// on any failure so a bad query never breaks the chat.
function jack_resolve_answer(array $faq, Database $db): string
{
    $source = $faq['dynamic_source'] ?? null;
    if (!$source) return $faq['answer'];

    try {
        switch ($source) {
            case 'branches':  return jack_build_branches_answer($db);
            case 'hours':     return jack_build_hours_answer($db);
            case 'rates':     return jack_build_rates_answer($db);
            case 'walkin':    return jack_build_walkin_answer($db);
            case 'equipment': return jack_build_equipment_answer($db);
            case 'trainers':  return jack_build_trainers_answer($db);
            case 'classes':   return jack_build_classes_answer($db);
            default:          return $faq['answer'];
        }
    } catch (Throwable $e) {
        error_log('Jack dynamic answer fallback (' . $source . '): ' . $e->getMessage());
        return $faq['answer'];
    }
}

// "Not found" fallback payload — always offers the inquiry handoff so
// the frontend can show a [Send an Inquiry] button pre-filled with
// whatever the user actually typed.
function jack_not_found(array $faqs, string $originalQuestion = ''): array
{
    return [
        'success'     => true,
        'matched'     => false,
        'answer'      => JACK_FALLBACK_MSG,
        'suggestions' => jack_suggestions($faqs),
        'inquiry'     => ['show' => true, 'prefill' => $originalQuestion],
    ];
}

try {
    $db = Database::getInstance();

    $action = $_POST['action'] ?? $_GET['action'] ?? 'ask';

    if ($action === 'starters') {
        // Initial FAQ suggestion buttons shown when Jack opens.
        $faqs = jack_active_faqs($db);
        echo json_encode([
            'success'     => true,
            'suggestions' => jack_suggestions($faqs, 0, 4),
        ]);
        exit;
    }

    if ($action === 'get') {
        // Direct lookup — used when the user clicks an FAQ suggestion button.
        $id = (int)($_POST['faq_id'] ?? $_GET['faq_id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid request.']);
            exit;
        }

        $faq = $db->query("SELECT id, question, keywords, answer, category, dynamic_source FROM faqs WHERE id = :id AND status = 1")
            ->bind(':id', $id)
            ->single();

        if (!$faq) {
            echo json_encode(jack_not_found(jack_active_faqs($db)));
            exit;
        }

        $allFaqs = jack_active_faqs($db);
        echo json_encode([
            'success'     => true,
            'matched'     => true,
            'faq_id'      => (int)$faq['id'],
            'question'    => $faq['question'],
            'answer'      => jack_resolve_answer($faq, $db),
            'confidence'  => 1.0,
            'score'       => 100000,
            'suggestions' => jack_suggestions($allFaqs, (int)$faq['id']),
        ]);
        exit;
    }

    if ($action === 'ask') {
        $rawQuestion = $_POST['question'] ?? '';
        $rawQuestion = sanitize($rawQuestion);

        if ($rawQuestion === '') {
            echo json_encode(['success' => false, 'message' => 'Please enter a question.']);
            exit;
        }
        if (mb_strlen($rawQuestion) > 500) {
            $rawQuestion = mb_substr($rawQuestion, 0, 500);
        }

        $faqs     = jack_active_faqs($db);
        $userNorm = jack_normalize($rawQuestion);
        $userTokens = jack_tokenize($userNorm);

        if ($userNorm === '' || empty($faqs)) {
            echo json_encode(jack_not_found($faqs, $rawQuestion));
            exit;
        }

        $docFreq = jack_build_doc_freq($faqs);
        $ranked  = jack_score_faqs($userNorm, $userTokens, $faqs, $docFreq, count($faqs));

        if (empty($ranked)) {
            echo json_encode(jack_not_found($faqs, $rawQuestion));
            exit;
        }

        $top = $ranked[0];

        // Never match on one weak keyword: require an exact hit, a real
        // keyword-phrase hit, or enough raw overlap on their own.
        $hasEnoughSignal = $top['exact'] || $top['keywordPhraseHits'] > 0 || $top['overlapCount'] >= JACK_MIN_OVERLAP_WITHOUT_KEYWORD;

        if (!$hasEnoughSignal || $top['confidence'] < JACK_MIN_CONFIDENCE) {
            echo json_encode(jack_not_found($faqs, $rawQuestion));
            exit;
        }

        // Ambiguity check: if a second candidate scores within ~15% of
        // the top one, ask the user to pick instead of guessing.
        $close = [$top];
        for ($i = 1; $i < count($ranked); $i++) {
            $candidate = $ranked[$i];
            if ($candidate['score'] <= 0) break;
            $ratio = $candidate['score'] / $top['score'];
            if ($ratio >= JACK_AMBIGUOUS_RATIO && $candidate['confidence'] >= JACK_MIN_CONFIDENCE) {
                $close[] = $candidate;
            }
            if (count($close) >= 4) break;
        }

        if (count($close) > 1) {
            echo json_encode([
                'success'   => true,
                'matched'   => false,
                'ambiguous' => true,
                'answer'    => 'I found a few topics that might help. Which one are you looking for?',
                'options'   => array_map(fn($c) => jack_faq_brief($c['faq']), $close),
            ]);
            exit;
        }

        $faq = $top['faq'];
        echo json_encode([
            'success'     => true,
            'matched'     => true,
            'faq_id'      => (int)$faq['id'],
            'question'    => $faq['question'],
            'answer'      => jack_resolve_answer($faq, $db),
            'confidence'  => $top['confidence'],
            'score'       => $top['score'],
            'suggestions' => jack_suggestions($faqs, (int)$faq['id']),
        ]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Invalid action.']);
} catch (Throwable $e) {
    error_log('Jack chatbot error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'answer'  => "Sorry, I'm having trouble connecting right now. Please try again in a moment.",
    ]);
}
