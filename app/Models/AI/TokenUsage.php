<?php

declare(strict_types=1);

namespace App\Models\AI;

use Illuminate\Database\Eloquent\Attributes\Connection;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use App\Services\AI\AnalysisOrigin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int|null $analysis_id  The ai_analyses row this call paid for; a bare integer, since that table lives on the default connection.
 * @property int|null $run_question_id  The run_questions row this call answered; a bare integer, since that table lives on the default connection.
 * @property string $kind
 * @property AnalysisOrigin $origin  What started the call, as opposed to which narrator answered it.
 * @property int $prompt_tokens
 * @property int $completion_tokens
 * @property int $total_tokens
 * @property int $cached_tokens  Subset of prompt_tokens served from the prompt cache.
 * @property int $reasoning_tokens  Subset of completion_tokens spent thinking, billed as output.
 * @property float $cost_usd  What the gateway reported the run cost, summed over its steps.
 * @property int $steps  Model turns in the run; above 1 whenever the agent loop called tools.
 * @property list<array{tool: string, arguments_summary: string, duration_ms: int}>|null $tool_calls  The run's tool trace, in order; null when it called none.
 * @property string|null $model
 * @property string|null $user_name  Captured when the user is deleted; null while they exist.
 * @property int|null $strava_athlete_id  Captured when the user is deleted; null while they exist.
 * @property int|null $latency_ms
 * @property bool $truncated
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'analysis_id', 'run_question_id', 'user_name', 'strava_athlete_id', 'kind', 'origin', 'prompt_tokens', 'completion_tokens', 'total_tokens', 'cached_tokens', 'reasoning_tokens', 'cost_usd', 'steps', 'tool_calls', 'model', 'latency_ms', 'truncated', 'created_at'])]
// The analytics schema keeps cost history safe from a `migrate:fresh` of the app DB.
#[Connection('analytics')]
#[Table(name: 'ai_token_usages')]
#[WithoutTimestamps]
class TokenUsage extends Model
{
    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'analysis_id' => 'integer',
            'run_question_id' => 'integer',
            'origin' => AnalysisOrigin::class,
            'strava_athlete_id' => 'integer',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'total_tokens' => 'integer',
            'cached_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'cost_usd' => 'float',
            'steps' => 'integer',
            'tool_calls' => 'array',
            'latency_ms' => 'integer',
            'created_at' => 'datetime',
            'truncated' => 'boolean',
        ];
    }
}
