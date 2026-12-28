<?php
// ============================================================
// JC Fitness — Instant sentiment estimate (no ML service needed)
// Place in: E:\xampp\htdocs\JC\includes\sentiment_estimate.php
//
// The stand-in label a review gets the moment it is saved, so the feedback
// pages never show "Pending" while the ML model (ml/sentiment_service.py)
// is out of reach — the laptop is off, the tunnel is down, the Space is
// asleep. The row keeps sentiment_run_at NULL, which means "the model hasn't
// confirmed it yet": the next model run (submit, sync, batch) overwrites
// the estimate with the model's own label.
//
// A small, explainable polarity lexicon in the same spirit as FI_LEXICON
// (includes/feedback_intelligence.php): English + Tagalog + Taglish words,
// with negation ("not clean", "hindi malinaw", "walang improvement"),
// intensifiers ("sobrang init", "napakalinis"), softeners ("medyo mainit",
// "okay lang") and "but"/"pero" clauses weighed more than what came before.
// The star rating only nudges a borderline text — on its own it can't make
// a review Positive or Negative, the same as the model, which reads only
// the words.
// Living document — add words as real feedback shows gaps.
// ============================================================

const SENTIMENT_EST_WORDS = [
    // ── positive · English ──
    'excellent' => 1.5, 'amazing' => 1.5, 'awesome' => 1.5, 'outstanding' => 1.5, 'superb' => 1.5,
    'fantastic' => 1.5, 'wonderful' => 1.5, 'perfect' => 1.5, 'best' => 1.5, 'love' => 1.5, 'loved' => 1.5,
    'loving' => 1.5, 'lovely' => 1.5, 'incredible' => 1.5, 'exceptional' => 1.5, 'brilliant' => 1.5,
    'impressive' => 1.5, 'impressed' => 1.5,
    'good' => 1, 'great' => 1, 'nice' => 1, 'enjoy' => 1, 'enjoyed' => 1, 'enjoying' => 1, 'enjoyable' => 1,
    'liked' => 1, 'clean' => 1, 'cleaner' => 1, 'spotless' => 1.5, 'tidy' => 1, 'neat' => 1,
    'fresh' => 1, 'friendly' => 1, 'helpful' => 1, 'accommodating' => 1, 'approachable' => 1, 'welcoming' => 1,
    'kind' => 0.5, 'polite' => 1, 'courteous' => 1, 'respectful' => 1, 'professional' => 1, 'knowledgeable' => 1,
    'patient' => 1, 'attentive' => 1, 'motivating' => 1, 'motivated' => 1, 'motivational' => 1, 'encouraging' => 1,
    'supportive' => 1, 'inspiring' => 1, 'inspired' => 1, 'recommend' => 1, 'recommended' => 1, 'happy' => 1,
    'glad' => 1, 'satisfied' => 1, 'satisfying' => 1, 'pleased' => 1, 'worth' => 1, 'worthwhile' => 1,
    'affordable' => 1, 'comfortable' => 1, 'comfy' => 1, 'spacious' => 1, 'roomy' => 1, 'breezy' => 1,
    'cool' => 1, 'organized' => 1, 'convenient' => 1, 'smooth' => 1, 'safe' => 0.5, 'improved' => 1,
    'improving' => 1, 'improvement' => 1, 'improvements' => 1, 'progress' => 1, 'progression' => 1,
    'effective' => 1, 'efficient' => 1, 'fun' => 1, 'solid' => 1, 'legit' => 1, 'thanks' => 1, 'thank' => 1,
    'thankyou' => 1, 'appreciate' => 1, 'appreciated' => 1, 'energetic' => 1, 'energy' => 0.5, 'punctual' => 1,
    'quiet' => 0.5, 'peaceful' => 1, 'relaxing' => 1, 'reasonable' => 0.5, 'upgrade' => 1, 'upgraded' => 1,
    'stronger' => 1, 'helped' => 1, 'helps' => 0.5, 'easy' => 0.5, 'clear' => 0.5, 'clearly' => 0.5,
    'better' => 0.5, 'learned' => 0.5, 'fine' => 0.5, 'decent' => 0.5, 'alright' => 0.5, 'manageable' => 0.5,
    'okay' => 0.5, 'ok' => 0.5, 'oks' => 0.5, 'well' => 0.5, 'fast' => 0.5, 'quick' => 0.5, 'gains' => 0.5,
    'favorite' => 1, 'favourite' => 1, 'proud' => 1, 'excited' => 1, 'pumped' => 1, 'strong' => 0.5,
    'careful' => 1, 'hygienic' => 1, 'sanitized' => 1, 'perfectly' => 1.5, 'fixed' => 0.5, 'bright' => 0.5,
    'acceptable' => 0.5, 'motivation' => 1, 'special' => 0.5, 'renew' => 0.5, 'accountable' => 0.5, 'know' => 0.3, 'prepared' => 1,
    // ── positive · Tagalog / Taglish ──
    'maganda' => 1, 'ganda' => 1, 'magaling' => 1, 'galing' => 1, 'mabait' => 1, 'bait' => 1, 'malinis' => 1,
    'linis' => 1, 'maayos' => 1, 'ayos' => 0.5, 'sulit' => 1, 'masaya' => 1, 'saya' => 1, 'goods' => 0.5,
    'astig' => 1, 'panalo' => 1, 'swabe' => 1, 'lupet' => 1, 'malupet' => 1, 'petmalu' => 1, 'malamig' => 1,
    'lamig' => 0.5, 'presko' => 1, 'mabango' => 1, 'bango' => 1, 'komportable' => 1, 'maluwag' => 0.75,
    'maluwang' => 0.75, 'luwag' => 0.5, 'mabilis' => 0.5, 'bilis' => 0.5, 'matulungin' => 1, 'magalang' => 1,
    'maasikaso' => 1, 'salamat' => 1, 'nagustuhan' => 1, 'gusto' => 0.5, 'sarap' => 1, 'masarap' => 1,
    'malinaw' => 1, 'kumpleto' => 0.5, 'kompleto' => 0.5, 'ligtas' => 0.5, 'maaasahan' => 1, 'masipag' => 1,
    'sipag' => 1, 'mahusay' => 1, 'husay' => 1, 'marunong' => 1, 'ganado' => 1, 'ginanahan' => 1,
    'inspirado' => 1, 'tahimik' => 0.5, 'mura' => 0.5, 'tulong' => 0.5, 'tumulong' => 0.5, 'babalik' => 0.5,
    // ── negative · English ──
    'terrible' => -1.5, 'horrible' => -1.5, 'awful' => -1.5, 'worst' => -1.5, 'disgusting' => -1.5,
    'unbearable' => -1.5, 'hate' => -1.5, 'hated' => -1.5, 'pathetic' => -1.5, 'useless' => -1.5,
    'unacceptable' => -1.5, 'nasty' => -1.5, 'gross' => -1.5, 'filthy' => -1.5, 'disappointing' => -1.5,
    'disappointed' => -1.5, 'disappointment' => -1.5, 'frustrating' => -1.5, 'frustrated' => -1.5,
    'frustration' => -1.5, 'rude' => -1.5, 'unsafe' => -1.5, 'dangerous' => -1.5,
    'bad' => -1, 'poor' => -1, 'dirty' => -1, 'smelly' => -1, 'stinks' => -1, 'stinky' => -1, 'broken' => -1,
    'ridiculous' => -1.5, 'nightmare' => -1.5, 'overflowing' => -1, 'basic' => -0.5, 'busy' => -0.4,
    'damaged' => -1, 'unfriendly' => -1, 'unprofessional' => -1.5, 'disrespectful' => -1.5, 'late' => -1,
    'crowded' => -1, 'overcrowded' => -1.5, 'packed' => -1, 'noisy' => -1, 'loud' => -1, 'hot' => -0.75,
    'humid' => -1, 'stuffy' => -1, 'expensive' => -1, 'overpriced' => -1.5, 'pricey' => -1, 'annoying' => -1,
    'annoyed' => -1, 'angry' => -1.5, 'unhappy' => -1, 'uncomfortable' => -1, 'injury' => -0.75, 'injured' => -0.75,
    'hurt' => -1, 'hurts' => -1, 'lacking' => -1, 'lacks' => -1, 'problem' => -1, 'problems' => -1,
    'issue' => -0.75, 'issues' => -0.75, 'complaint' => -1, 'complaints' => -1, 'complain' => -1, 'waste' => -1.5, 'wasted' => -1.5,
    'boring' => -1, 'bored' => -1, 'ignored' => -1, 'careless' => -1, 'lazy' => -1, 'sloppy' => -1,
    'messy' => -1, 'mess' => -1, 'cramped' => -1, 'leaking' => -1, 'leaks' => -1, 'worse' => -1, 'sucks' => -1.5,
    'dislike' => -1, 'unclean' => -1, 'unhygienic' => -1, 'rusty' => -1, 'outdated' => -0.75, 'limited' => -0.5,
    'insufficient' => -1, 'inconsistent' => -1, 'disorganized' => -1, 'chaotic' => -1, 'unclear' => -1,
    'confusing' => -1, 'confused' => -1, 'unavailable' => -0.75, 'hassle' => -1, 'hog' => -1, 'hogging' => -1,
    'sticky' => -1, 'dusty' => -1, 'slippery' => -1, 'weak' => -1, 'wrong' => -1, 'failed' => -1, 'slow' => -1,
    'delay' => -1, 'delayed' => -1, 'waited' => -0.5, 'waiting' => -0.5, 'queue' => -0.5, 'cancelled' => -0.5,
    'canceled' => -0.5, 'pain' => -0.5, 'smell' => -0.3, 'smells' => -0.3, 'small' => -0.5, 'unsatisfied' => -1.5,
    'pressure' => -0.5, 'stuck' => -0.75, 'plateau' => -0.75, 'unfortunately' => -0.5, 'sadly' => -0.5,
    'fix' => -0.5, 'repair' => -0.3, 'sad' => -1, 'worried' => -0.75, 'scary' => -1, 'awkward' => -0.75,
    // ── negative · Tagalog / Taglish ──
    'pangit' => -1, 'panget' => -1, 'madumi' => -1, 'dumi' => -1, 'marumi' => -1, 'mabaho' => -1, 'baho' => -1,
    'sira' => -1, 'nasira' => -1, 'bastos' => -1.5, 'masungit' => -1, 'sungit' => -1, 'mainit' => -1,
    'init' => -0.75, 'siksikan' => -1, 'siksik' => -1, 'masikip' => -1, 'sikip' => -1, 'matagal' => -0.75,
    'tagal' => -0.75, 'mabagal' => -1, 'bagal' => -1, 'mahal' => -0.5, 'kulang' => -1, 'kakulangan' => -1,
    'sayang' => -1, 'inis' => -1, 'dismaya' => -1.5, 'dismayado' => -1.5, 'galit' => -1.5, 'malas' => -1,
    'delikado' => -1, 'nasaktan' => -1, 'masakit' => -0.75, 'sakit' => -0.5, 'maingay' => -1, 'ingay' => -1,
    'magulo' => -1, 'gulo' => -0.75, 'tamad' => -1, 'pabaya' => -1, 'palpak' => -1.5, 'bulok' => -1.5,
    'luma' => -0.5, 'kalawang' => -1, 'kinakalawang' => -1, 'madulas' => -1, 'tumutulo' => -1, 'punuan' => -1,
    'pila' => -0.5, 'antay' => -0.5, 'hintay' => -0.5, 'naghintay' => -0.5, 'huli' => -0.5, 'bitin' => -0.5,
    'bwisit' => -1.5, 'kadiri' => -1.5, 'sawa' => -1, 'napipilitan' => -1, 'sablay' => -1, 'mali' => -1,
    'problema' => -1, 'reklamo' => -1, 'takot' => -0.5, 'hirap' => -0.5, 'mahirap' => -0.5, 'mahina' => -1,
    'hina' => -0.75, 'amoy' => -0.3, 'alikabok' => -1,
];

// Several words that read as one opinion. Matched before the single words (and then
// blanked, so their words don't count twice); a negator right before one flips it
// ("not on time", "hindi worth it").
const SENTIMENT_EST_PHRASES = [
    'keep it up' => 1, 'more power' => 1, 'highly recommend' => 1.5, 'worth it' => 1, 'well maintained' => 1,
    'well-maintained' => 1, 'well organized' => 1, 'well-organized' => 1, 'well lit' => 1, 'well-lit' => 1,
    'see you next week' => 0.5, 'laking tulong' => 1, 'malaking tulong' => 1, 'big help' => 1, 'on time' => 1,
    'the best' => 0.5, 'means a lot' => 1.5, 'remember my name' => 1, 'makes me want to' => 1, 'right away' => 0.5,
    'will renew' => 1, 'no complaints' => 1, 'babalik ako' => 1, 'look forward' => 1, 'real difference' => 1, 'knows his stuff' => 1,
    'knows her stuff' => 1, 'knows their stuff' => 1,
    'walang plano' => -1, 'sa phone' => -1, 'walang kwenta' => -1.5, 'walang kuwenta' => -1.5, 'waste of' => -1, 'out of order' => -1,
    'could be better' => -0.75, 'needs improvement' => -1, 'considering other gyms' => -1.5,
    'different trainer' => -1, 'ask for a refund' => -1.5, 'be more professional' => -1.5, 'on the phone' => -1,
    'never replies' => -1, 'too many people' => -1, 'gave up' => -1, 'daming tao' => -0.75,
];

// How many words after it a negator reaches: Tagalog puts more words in between
// ("hindi ako makapag-workout ng maayos").
const SENTIMENT_EST_NEGATORS = [
    'not' => 3, 'no' => 3, 'never' => 3, 'dont' => 3, 'didnt' => 3, 'doesnt' => 3, 'isnt' => 3, 'wasnt' => 3,
    'arent' => 3, 'werent' => 3, 'cant' => 3, 'cannot' => 3, 'couldnt' => 3, 'wont' => 3, 'wouldnt' => 3,
    'shouldnt' => 3, 'nothing' => 3, 'without' => 3, 'hardly' => 3, 'barely' => 3, 'neither' => 3, 'nor' => 3,
    'none' => 3, 'nobody' => 3, 'zero' => 2,
    'hindi' => 5, 'di' => 5, 'hnd' => 5, 'hndi' => 5, 'wala' => 4, 'wla' => 4, 'ayaw' => 4, 'huwag' => 4, 'wag' => 4,
];
// Reach two words; the exclamatory "ang" ("ang init!", "ang ayos ng area") only the next one.
const SENTIMENT_EST_INTENSIFIERS = [
    'very' => 1.5, 'so' => 1.3, 'soo' => 1.5, 'really' => 1.5, 'super' => 1.5, 'extremely' => 1.8, 'too' => 1.5,
    'highly' => 1.5, 'totally' => 1.5, 'absolutely' => 1.5, 'truly' => 1.3, 'always' => 1.2, 'sobra' => 1.5,
    'sobrang' => 1.5, 'talaga' => 1.3, 'grabe' => 1.5, 'napaka' => 1.5, 'way' => 1.3,
];
const SENTIMENT_EST_NEXT_WORD_INTENSIFIERS = ['ang' => 1.5];
// Softeners, and the Tagalog ones that come AFTER the word ("okay lang", "maayos lang").
const SENTIMENT_EST_DIMINISHERS = ['medyo' => 0.5, 'bit' => 0.5, 'slightly' => 0.5, 'somewhat' => 0.5,
                                   'kinda' => 0.5, 'little' => 0.6, 'few' => 0.5, 'konti' => 0.5, 'kaunti' => 0.5,
                                   'onti' => 0.5];
const SENTIMENT_EST_AFTER_DIMINISHERS = ['lang' => 0.5, 'lng' => 0.5, 'lamang' => 0.5];
// What follows these outweighs what came before ("clean, but crowded"). "kaya lang" too (see below).
const SENTIMENT_EST_CONTRAST = ['but', 'however', 'although', 'though', 'yet', 'pero', 'kaso'];

const SENTIMENT_EST_EMOJI = [
    '😊' => 1, '😀' => 1, '😃' => 1, '😄' => 1, '😁' => 1, '😆' => 1, '🙂' => 0.5, '😍' => 1, '🥰' => 1,
    '😘' => 1, '🤩' => 1, '👍' => 1, '👌' => 1, '💯' => 1, '🔥' => 1, '💪' => 1, '❤' => 1, '♥' => 1, '💙' => 1,
    '💚' => 1, '💛' => 1, '🙌' => 1, '👏' => 1, '✨' => 0.5, '⭐' => 0.5, '🌟' => 0.5, '🎉' => 1, '😎' => 1,
    ':)' => 1, ':-)' => 1, ':d' => 1, '<3' => 1,
    '😡' => -1, '😠' => -1, '🤬' => -1.5, '😞' => -1, '😔' => -1, '😢' => -1, '😭' => -1, '👎' => -1, '💔' => -1,
    '😤' => -1, '😒' => -1, '🙄' => -1, '😩' => -1, '😫' => -1, '🤮' => -1.5, '🤢' => -1.5, '😕' => -0.5,
    '🙁' => -0.5, '☹' => -1, ':(' => -1, ':-(' => -1, ':/' => -0.5,
];

if (!function_exists('sentimentEstimateLookup')) {
    /**
     * A word's weight, trying the common Tagalog shapes when the word itself isn't listed:
     * napaka-/pinaka- (very, ×1.5), nakaka-/naka-/ka-/ma- and the linker -ng ("magandang",
     * "sirang", "walang"). NULL = not an opinion word.
     */
    function sentimentEstimateLookup(string $tok, float &$mult): ?float {
        $mult = 1.0;
        if (isset(SENTIMENT_EST_WORDS[$tok])) return (float)SENTIMENT_EST_WORDS[$tok];
        foreach (['napaka' => 1.5, 'pinaka' => 1.5, 'nakaka' => 1.0, 'naka' => 1.0, 'ka' => 1.0, 'ma' => 1.0] as $pre => $m) {
            $n = strlen($pre);
            if (strlen($tok) > $n + 2 && strncmp($tok, $pre, $n) === 0) {
                $stem = substr($tok, $n);
                if (isset(SENTIMENT_EST_WORDS[$stem])) { $mult = $m; return (float)SENTIMENT_EST_WORDS[$stem]; }
                if (substr($stem, -2) === 'ng' && isset(SENTIMENT_EST_WORDS[substr($stem, 0, -2)])) {
                    $mult = $m; return (float)SENTIMENT_EST_WORDS[substr($stem, 0, -2)];
                }
            }
        }
        if (strlen($tok) > 4 && substr($tok, -2) === 'ng' && isset(SENTIMENT_EST_WORDS[substr($tok, 0, -2)])) {
            return (float)SENTIMENT_EST_WORDS[substr($tok, 0, -2)];
        }
        return null;
    }
}

if (!function_exists('estimateSentimentScore')) {
    /** The text's polarity: about +1 per clearly positive word, −1 per negative one. */
    function estimateSentimentScore(string $text): float {
        $t = mb_strtolower(trim($text), 'UTF-8');
        if ($t === '') return 0.0;

        // "don't" → "dont", "sooo goood" → "soo good"
        $t = str_replace(["'", '’', '‘'], '', $t);
        $t = preg_replace('/(\p{L})\1{2,}/u', '$1$1', $t) ?? $t;

        // emoji and emoticons, capped so a row of 🔥 can't outweigh the words
        $emoji = 0.0;
        foreach (SENTIMENT_EST_EMOJI as $e => $w) {
            if (($n = substr_count($t, $e)) > 0) $emoji += $w * $n;
        }
        $fixed = max(-2.0, min(2.0, $emoji));
        foreach (SENTIMENT_EST_PHRASES as $p => $w) {
            $re = '/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/u';
            if (!preg_match_all($re, $t, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as [, $at]) {
                $negated = preg_match('/(?<![\p{L}])(?:not|never|no|hindi|di)\s+$/u', substr($t, max(0, $at - 8), min(8, $at)));
                $fixed += $negated ? ($w > 0 ? -0.9 * $w : -0.5 * $w) : $w;
            }
            $t = preg_replace($re, ' ', $t) ?? $t;
        }
        $t = str_replace(['kaya lang', 'kaya lng'], ' but ', $t);
        $contrast = array_flip(SENTIMENT_EST_CONTRAST);

        $acc = 0.0;       // running total of the words
        $after = 1.0;     // ×1.5 once a "but" has been passed
        // a clause ends at . ! ? ; , or a line break — a negator never reaches past one
        foreach (preg_split('/[.!?;,\r\n]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) as $clause) {
            $negate = 0; $boost = 1.0; $boostLeft = 0; $last = null; $prev = '';
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $clause, -1, PREG_SPLIT_NO_EMPTY) as $tok) {
                [$prev, $was] = [$tok, $prev];
                if ($was === 'could' && $tok === 'be') { $negate = 2; continue; }   // "could be cleaner" = not clean enough
                if (isset($contrast[$tok])) {
                    $acc *= 0.5; $after = 1.5; $negate = 0; $boostLeft = 0; $last = null;
                    continue;
                }
                $bare = (strlen($tok) > 3 && substr($tok, -2) === 'ng') ? substr($tok, 0, -2) : $tok;   // "walang", "sobrang"
                $neg = SENTIMENT_EST_NEGATORS[$tok] ?? SENTIMENT_EST_NEGATORS[$bare] ?? 0;
                if ($neg > 0) { $negate = $neg; continue; }
                if (isset(SENTIMENT_EST_INTENSIFIERS[$tok])) { $boost = SENTIMENT_EST_INTENSIFIERS[$tok]; $boostLeft = 2; continue; }
                if (isset(SENTIMENT_EST_NEXT_WORD_INTENSIFIERS[$tok])) { $boost = SENTIMENT_EST_NEXT_WORD_INTENSIFIERS[$tok]; $boostLeft = 1; continue; }
                if (isset(SENTIMENT_EST_DIMINISHERS[$tok]))  { $boost = SENTIMENT_EST_DIMINISHERS[$tok];  $boostLeft = 3; continue; }   // "a few treadmills are slow"
                if (isset(SENTIMENT_EST_AFTER_DIMINISHERS[$tok])) {
                    if ($last !== null) { $acc -= $last * (1 - SENTIMENT_EST_AFTER_DIMINISHERS[$tok]); $last = null; }
                    continue;
                }
                $mult = 1.0;
                $w = sentimentEstimateLookup($tok, $mult);
                if ($w === null) {
                    if ($negate > 0) $negate--;
                    if ($boostLeft > 0) $boostLeft--;
                    continue;
                }
                $c = $w * $mult;
                if ($boostLeft > 0) $c *= $boost;
                if ($negate > 0) $c *= $c > 0 ? -0.9 : -0.5;   // "not happy" is unhappy; "not bad" is only okay
                $c *= $after;
                $acc += $c;
                $last = $c;
                $negate = 0; $boostLeft = 0;
            }
        }
        return $acc + $fixed;
    }
}

if (!function_exists('estimateSentiment')) {
    /**
     * 'Positive' | 'Neutral' | 'Negative' for one review, straight away and offline.
     * $rating (1–5) nudges a borderline text by at most ±0.7 — never enough by itself.
     */
    function estimateSentiment(string $text, ?int $rating = null): string {
        if (trim($text) === '') return 'Neutral';   // same rule as the model: no words = Neutral
        $s = estimateSentimentScore($text);
        if ($rating !== null && $rating >= 1) $s += 0.35 * (min(5, $rating) - 3);
        return $s >= 0.75 ? 'Positive' : ($s <= -0.75 ? 'Negative' : 'Neutral');
    }
}
