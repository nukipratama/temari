<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveWeekAdaptationAction;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Metrics\Readiness;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Metrics\TrainingLoad;
use App\Services\Run\Story\BriefingContext;
use Illuminate\Support\Carbon;

/**
 * Resolves the clamp facts for a day. It reads the ceiling fresh: the ceiling moves as the
 * day's runs land, and a clamp that has since lifted has no explanation to give.
 *
 * @phpstan-import-type Assessment from Readiness
 */
final readonly class ClampNarrationContext
{
    public function __construct(
        private TrainingLoad $trainingLoad,
        private ResolveWeekAdaptationAction $weekAdaptation,
    ) {
    }

    /**
     * @param  Assessment|null  $liveAssessment  the day's live readiness assessment when the caller already built it
     * @return array{ceiling: ReadinessCeiling, original: SessionType, clamped_to: SessionType, has_run_today: bool, readiness_reasons: list<string>, readiness_inputs: array<string, mixed>, decision_source: string}|null
     *                                                                                                                   null when the day has no session, is already credited, is a race the athlete has run on, or already fits under the ceiling
     */
    public function forUserOn(int $userId, Carbon $date, ?array $liveAssessment = null): ?array
    {
        $user = User::query()->find($userId);
        if ($user === null) {
            return null;
        }

        $session = PlannedSession::query()
            ->where('user_id', $userId)
            ->where('date', $date->toDateString())
            ->first();

        if ($session === null || $session->status->isCredited()) {
            return null;
        }

        $hasRunToday = Activity::query()
            ->where('user_id', $userId)
            ->whereHas('detail', fn ($q) => $q->startedOn($date))
            ->exists();
        if ($hasRunToday && $session->session_type === SessionType::Race) {
            return null;
        }

        $recordedAssessment = $session->readiness_assessment;
        $hasRecordedAdjustment = $session->clamped_km !== null;
        if ($hasRecordedAdjustment && is_array($recordedAssessment) && is_string($recordedAssessment['ceiling'] ?? null)) {
            /** @var Assessment $assessment */
            $assessment = $recordedAssessment;
            $decisionSource = 'recorded';
        } else {
            $assessment = $liveAssessment ?? BriefingContext::forUser($user, $date, $this->trainingLoad->summary($user, $date))->readinessAssessment;
            $decisionSource = 'live';
        }
        $ceiling = ReadinessCeiling::from($assessment['ceiling']);
        if (QualityOverride::holdsEase(($this->weekAdaptation)($userId, $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString()), $date, $ceiling)) {
            return null;
        }
        if ($ceiling === ReadinessCeiling::ModerateOk
            && ($session->session_type === SessionType::Race || IntensityPrescription::fromSession($session)?->isEasy() === false)) {
            return null;
        }

        $clampedTo = ReadinessClamp::downgradeFor(IntensityPrescription::runsAs($session), $ceiling);
        if (!$clampedTo instanceof SessionType) {
            return null;
        }

        return [
            'ceiling' => $ceiling,
            'original' => $session->session_type,
            'clamped_to' => $clampedTo,
            'has_run_today' => $hasRunToday,
            'readiness_reasons' => $assessment['reasons'],
            'readiness_inputs' => $assessment['inputs'],
            'decision_source' => $decisionSource,
        ];
    }
}
