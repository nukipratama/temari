<?php

declare(strict_types=1);

// Raw env values only — closures break `php artisan config:cache`.
// Empty AZURE_OPENAI_URI/API_KEY = LLM narration silently disabled (Briefing
// falls back to rule-based; no degraded chip shown).

return [
    // Endpoint host only: the tokengate gateway (http://tokengate:4000 in prod)
    // or an Azure resource (https://my-res.openai.azure.com). AzureOpenAIClient
    // appends /openai/v1; the tier is sent as the request body `model`, not in
    // the URL path.
    'uri' => (string) env('AZURE_OPENAI_URI', ''),
    'api_key' => (string) env('AZURE_OPENAI_API_KEY', ''),
    // A Guzzle timeout drops the connection but Azure still bills the completion
    // it generated, and the token meter can't record a response it never got, so
    // this must clear the slowest narration. It is also how far past its
    // wall-clock deadline (`ai.agent.deadline_seconds`) a run can overshoot, so
    // their sum plus the activity job's safety margin must stay under the
    // Horizon `ai` supervisor's timeout.
    'timeout' => (int) env('AZURE_OPENAI_TIMEOUT', 90),
    'max_completion_tokens' => (int) env('AZURE_OPENAI_MAX_COMPLETION_TOKENS', 700),

    // Gateway tier (`smart` or `fast`) per LLM kind.
    'narrators' => [
        'post_run_speech' => 'smart',
        'weekly_recap' => 'smart',
        'monthly_recap' => 'smart',
        'profile_voice' => 'smart',
        'trend_read' => 'smart',
        'briefing_mascot_voice' => 'fast',
        'card_flavor' => 'fast',
        'run_question' => 'fast',
        'plan_clamp_voice' => 'fast',
        'budget_probe' => 'fast',
    ],

    // USD/day spend ceiling for a SINGLE athlete, on by default. Once their own
    // spend today exceeds it, AnalysisService stops dispatching to the
    // LLM for them and serves their narration from the deterministic rule-based
    // filler until midnight resets the daily cost. Everyone else is unaffected.
    //
    // It binds first for a heavy athlete on an ordinary day, and keeps one
    // athlete from spending everybody else's budget.
    'daily_cost_ceiling_per_user' => env('AZURE_OPENAI_DAILY_COST_CEILING_PER_USER') !== null
        ? (float) env('AZURE_OPENAI_DAILY_COST_CEILING_PER_USER')
        : 1.00,

    // USD/day cap on what re-narration replays (AnalysisOrigin::Replay) may
    // spend across the whole app. A replay is an operator's QA tool, not an
    // athlete's narration, so it counts against this and tokengate's key budget
    // only — never against the athlete's own daily slice, which their real
    // narration needs.
    'replay_daily_cap' => env('AZURE_OPENAI_REPLAY_DAILY_CAP') !== null
        ? (float) env('AZURE_OPENAI_REPLAY_DAILY_CAP')
        : 0.50,
];
