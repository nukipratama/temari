<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * This week's training days as weekday + type + distance — what Profile's pace
 * ladder needs to say which paces the week actually asks for.
 *
 * Reads the same rows over the same trailing window {@see CurrentWeekPlanBuilder}
 * does, and sizes each day through {@see PlanRenderer::sessionDistanceKm()},
 * the same helper {@see PlanRenderer::dayPayload()} sizes Home's days with, so
 * a distance here cannot disagree with the one Home shows for that day.
 */
final readonly class WeekSessionTypesBuilder
{
    public function __construct(
        private TrainingBaseline $baseline,
        private ResolvePlannedSessionsAction $plannedSessions,
    ) {
    }

    /**
     * @param  array{easy: int, marathon: int, threshold: int, interval: int}|null  $paces
     * @return list<array{weekday: string, session_type: string, distance_km: float, is_today: bool}>
     */
    public function forUser(User $user, Carbon $today, ?array $paces, ?float $activeRaceDistanceM): array
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $weekKey = $weekStart->toDateString();

        $sessions = ($this->plannedSessions)(
            $user->id,
            $weekStart->copy()->subWeeks(PlanRenderer::HISTORY_WEEKS)->toDateString(),
            $weekStart->copy()->addDays(6)->toDateString(),
        );

        $sessionsByWeek = $sessions->groupBy(
            fn (PlannedSession $s): string => $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
        );

        $week = $sessionsByWeek->get($weekKey);
        if ($week === null || $week->isEmpty()) {
            return [];
        }

        $baselineData = $this->baseline->forUser($user, $today);
        [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers($sessionsByWeek, $baselineData['self_scaled']);
        $multiplier = $multiplierByWeek[$weekKey] ?? 1.0;
        $longRunKm = $baselineData['long_run_km'];
        $longRunCapKm = $baselineData['long_run_cap_km'];
        $longRunProgressionCapKm = $baselineData['long_run_progression_cap_km'];
        $easyDays = PlanRenderer::easyDayCount($week);
        $easyFloorKm = $baselineData['easy_floor_km'];

        return array_values($week
            ->reject(fn (PlannedSession $s): bool => $s->session_type === SessionType::Rest)
            ->sortBy(fn (PlannedSession $s): string => $s->date->toDateString())
            ->map(fn (PlannedSession $s): array => [
                'weekday' => strtolower($s->date->format('D')),
                'session_type' => $s->session_type->value,
                'distance_km' => $this->distanceKm($s, $easyDays, $easyFloorKm, $longRunKm, $longRunCapKm, $longRunProgressionCapKm, $multiplier, $paces, $activeRaceDistanceM),
                'is_today' => $s->date->isSameDay($today),
            ])
            ->all());
    }

    /**
     * @param  array{easy: int, marathon: int, threshold: int, interval: int}|null  $paces
     */
    private function distanceKm(
        PlannedSession $session,
        int $easyDays,
        ?float $easyFloorKm,
        float $longRunKm,
        float|LongRunCap $longRunCapKm,
        float $longRunProgressionCapKm,
        float $multiplier,
        ?array $paces,
        ?float $activeRaceDistanceM,
    ): float {
        $raceDistanceM = $session->race_distance_m === null ? $activeRaceDistanceM : (float) $session->race_distance_m;

        $segments = PlanRenderer::segmentsFor(
            $session,
            $session->session_type,
            $session->phase,
            $raceDistanceM,
            $easyDays,
            $longRunKm,
            $multiplier,
            $longRunCapKm,
            $paces,
            1.0,
            null,
            $longRunProgressionCapKm,
            $easyFloorKm,
        );

        return PlanRenderer::sessionDistanceKm(
            $segments,
            $session->session_type,
            $easyDays,
            $longRunKm,
            $multiplier,
            $longRunCapKm,
            $raceDistanceM,
            longRunProgressionCapKm: $longRunProgressionCapKm,
            fallOffTilt: $session->fall_off_tilt,
            easyFloorKm: $easyFloorKm,
            prescription: IntensityPrescription::fromSession($session),
            phase: $session->phase,
        );
    }
}
