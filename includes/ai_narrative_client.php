<?php
// ============================================================
// JC Fitness — AI Narrative Client (Claude API)
// Place in: E:\xampp\htdocs\JC\includes\ai_narrative_client.php
//
// Turns an already-computed feedback aggregate (see fiBuildAggregate() in
// feedback_intelligence.php) into a natural-language summary paragraph via
// the Claude API. This is deliberately NOT an analyst — the model is only
// ever handed numbers/labels that were already computed deterministically
// (ratings, sentiment %, theme mention counts, the verdict) and asked to
// write prose describing them. It never sees raw feedback text or member
// identity, and it is never the source of a number that appears in the
// summary — only the source of the sentences describing those numbers.
//
// Reliability contract mirrors includes/sentiment_functions.php's ML calls:
// a summary must NEVER fail to generate because this external call failed.
// fiGenerateNarrativeViaLLM() returns NULL on ANY failure (no API key,
// network error, rate limit, refusal, malformed response) — the caller
// (fiGenerateAndSaveSummary() in feedback_intelligence.php) falls back to
// the deterministic fiGenerateSummaryText() template in that case.
//
// Requires: vendor/autoload.php (Composer — anthropic-ai/sdk), the
// `settings` row 'ai_narrative_engine' (see migrations/2026_08_feedback_
// summary_ai_narrative.sql), and ANTHROPIC_API_KEY in .env.
// ============================================================

if (!function_exists('getAiNarrativeConfig')) {
    /**
     * Read + decode the ai_narrative_engine settings row, with safe defaults.
     */
    function getAiNarrativeConfig(): array {
        $defaults = [
            'enabled'     => true,
            'model'       => 'claude-opus-5',
            'effort'      => 'low',
            'max_tokens'  => 1024,
            'timeout_sec' => 30,
        ];
        try {
            $raw = function_exists('getSetting') ? getSetting('ai_narrative_engine') : null;
            $cfg = $raw ? json_decode($raw, true) : null;
            return is_array($cfg) ? array_merge($defaults, $cfg) : $defaults;
        } catch (Exception $e) {
            error_log('getAiNarrativeConfig: ' . $e->getMessage());
            return $defaults;
        }
    }
}

if (!function_exists('aiNarrativeEngineAvailable')) {
    /**
     * Whether an LLM narrative call should even be attempted — the config
     * says so AND an API key is actually configured. Checked before doing
     * any work in fiBuildNarrativeFacts()/fiGenerateNarrativeViaLLM().
     */
    function aiNarrativeEngineAvailable(): bool {
        $cfg = getAiNarrativeConfig();
        return !empty($cfg['enabled']) && defined('ANTHROPIC_API_KEY') && ANTHROPIC_API_KEY !== '';
    }
}

if (!function_exists('fiBuildNarrativeFacts')) {
    /**
     * Compresses one fiBuildAggregate() result (+ optional prior period and
     * verdict) into the compact fact sheet handed to the model. Deliberately
     * excludes raw feedback text and member identity — only aggregate
     * numbers and theme labels, matching the existing anonymity contract
     * (see trainer/feedback_dashboard.php's "anonymous by design" note) and
     * keeping the model's job to prose-ify given facts, not analyze text.
     */
    function fiBuildNarrativeFacts(array $aggregate, string $scopeLabel, ?array $priorAgg, array $verdict): array {
        $topStrengths = [];
        foreach (array_slice($aggregate['strengths'], 0, 3, true) as $theme => $avg) {
            $topStrengths[] = ['category' => fiThemeLabel($theme), 'avg_rating_out_of_5' => $avg];
        }
        $topWeaknesses = [];
        foreach (array_slice($aggregate['weaknesses'], 0, 3, true) as $theme => $avg) {
            $topWeaknesses[] = ['category' => fiThemeLabel($theme), 'avg_rating_out_of_5' => $avg];
        }

        $facts = [
            'scope_label'             => $scopeLabel,
            'period_start'            => $aggregate['period_start'],
            'period_end'              => $aggregate['period_end'],
            'feedback_volume'         => $aggregate['volume'],
            'avg_star_rating_out_of_5' => $aggregate['avg_rating'],
            'sentiment_positive_pct'  => $aggregate['sentiment_pct']['Positive'] ?? null,
            'sentiment_neutral_pct'   => $aggregate['sentiment_pct']['Neutral'] ?? null,
            'sentiment_negative_pct'  => $aggregate['sentiment_pct']['Negative'] ?? null,
            'would_recommend_pct'     => $aggregate['would_recommend_pct'] ?? null,
            'top_strength_categories'  => $topStrengths,
            'top_improvement_areas'    => $topWeaknesses,
            'top_compliments' => array_map(
                fn($c) => ['theme' => $c['label'], 'mention_count' => $c['count']],
                array_slice($aggregate['recurring_compliments'], 0, 3)
            ),
            'top_complaints' => array_map(
                fn($c) => ['theme' => $c['label'], 'mention_count' => $c['count']],
                array_slice($aggregate['recurring_complaints'], 0, 3)
            ),
            'verdict'      => $verdict['verdict'] ?? 'ok',
            'verdict_note' => $verdict['note'] ?? null,
        ];

        if ($priorAgg !== null && $priorAgg['volume'] > 0) {
            $facts['prior_period'] = [
                'period_start'           => $priorAgg['period_start'],
                'feedback_volume'        => $priorAgg['volume'],
                'avg_star_rating_out_of_5' => $priorAgg['avg_rating'],
                'sentiment_positive_pct' => $priorAgg['sentiment_pct']['Positive'] ?? null,
            ];
        }

        return $facts;
    }
}

if (!function_exists('fiGenerateNarrativeViaLLM')) {
    /**
     * Calls the Claude API to write the summary_text paragraph from an
     * already-computed aggregate. Returns NULL on ANY failure — caller
     * must fall back to fiGenerateSummaryText(). Never throws.
     */
    function fiGenerateNarrativeViaLLM(array $aggregate, string $scopeLabel, ?array $priorAgg, array $verdict): ?string {
        if (!aiNarrativeEngineAvailable()) return null;

        if ((int)$aggregate['volume'] === 0) {
            // No real facts to narrate — the template's one-liner is exactly
            // right here and burning an API call would add nothing.
            return null;
        }

        try {
            require_once __DIR__ . '/../vendor/autoload.php';
        } catch (\Throwable $e) {
            error_log('fiGenerateNarrativeViaLLM: autoload missing — ' . $e->getMessage());
            return null;
        }

        if (!class_exists('\Anthropic\Client')) {
            error_log('fiGenerateNarrativeViaLLM: anthropic-ai/sdk not installed');
            return null;
        }

        $cfg   = getAiNarrativeConfig();
        $facts = fiBuildNarrativeFacts($aggregate, $scopeLabel, $priorAgg, $verdict);

        $systemPrompt = <<<PROMPT
You write short performance-review narratives for JC Fitness, a gym. You are
given a JSON object of statistics for one reporting period — every number in
it has already been computed and verified; treat it as ground truth.

Write a natural, professional paragraph (3-5 sentences) for the audience
named in scope_label that:
- States the feedback volume and overall star rating / sentiment tone.
- Names the top praised category or compliment theme, if any.
- Names the top concern, if any, and reflects the verdict/verdict_note
  honestly (e.g. call it a recurring pattern if verdict is "action" or
  "monitor", or a one-off if verdict is "ok").
- Mentions the trend versus prior_period only if prior_period is present.

Rules:
- Never state a number, percentage, or theme name that is not present in
  the JSON. Do not estimate, round differently, or invent anything.
- Plain prose only — no markdown, no headers, no bullet points, no JSON.
- Do not address the reader directly or add a greeting/sign-off.
- Write only the paragraph itself, nothing else.
PROMPT;

        try {
            $client = new \Anthropic\Client(apiKey: ANTHROPIC_API_KEY);

            $response = $client->messages->create(
                model: (string)$cfg['model'],
                maxTokens: (int)$cfg['max_tokens'],
                system: $systemPrompt,
                outputConfig: ['effort' => (string)$cfg['effort']],
                messages: [
                    ['role' => 'user', 'content' => json_encode($facts, JSON_UNESCAPED_SLASHES)],
                ],
            );

            if ($response->stopReason === 'refusal') {
                error_log('fiGenerateNarrativeViaLLM: refused for ' . $scopeLabel);
                return null;
            }

            $text = '';
            foreach ($response->content as $block) {
                if ($block->type === 'text') { $text = trim($block->text); break; }
            }

            return $text !== '' ? $text : null;
        } catch (\Throwable $e) {
            // Any SDK exception (rate limit, connection, bad request, etc.) —
            // same "try again later, never block the batch" contract as
            // analyzeSentiment() in sentiment_functions.php.
            error_log('fiGenerateNarrativeViaLLM (' . $scopeLabel . '): ' . $e->getMessage());
            return null;
        }
    }
}
