<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Models\User;
use App\Services\AI\RuleBased\RuleBasedNarrationFiller;
use App\Services\Run\Metrics\Readiness;
use Illuminate\Support\Carbon;

/**
 * @phpstan-import-type Assessment from Readiness
 */
final readonly class ClampVoiceReader
{
    public function __construct(private ClampNarrationContext $clampContext)
    {
    }

    /**
     * The rule-based explanation for today's step-down, or null when the day has
     * no clamp. Callers fall back to the clamp's own templated note on null.
     *
     * @param  Assessment|null  $liveAssessment  today's live readiness assessment when the caller already built it
     */
    public function clampVoiceFor(User $user, Carbon $today, ?array $liveAssessment = null): ?string
    {
        $context = $this->clampContext->forUserOn($user->id, $today, $liveAssessment);
        if ($context === null) {
            return null;
        }

        return RuleBasedNarrationFiller::planClampVoice($context['original'], $context['clamped_to'], $context['readiness_reasons']);
    }
}
