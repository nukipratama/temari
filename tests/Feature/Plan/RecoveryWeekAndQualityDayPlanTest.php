<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PlanPhase;
use App\Enums\PlannedSessionStatus;
use App\Enums\SegmentKey;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\IntensityPrescription;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\SessionSegment;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

const SESSION_FIT_EASY_SEC_PER_KM = 498;

function sessionFitRun(User $user, Carbon $day, float $km): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => (int) round($km * SESSION_FIT_EASY_SEC_PER_KM),
        'elapsed_time' => (int) round($km * SESSION_FIT_EASY_SEC_PER_KM),
        'start_date_local' => $day->copy()->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => 0],
    ]);
}

/** A 10K runner with a known fitness, slow unless given a faster 5K, twelve weeks from the race. */
function sessionFitAthlete(float $weeklyKm, int $sessions, float $longestKm, int $fiveKSec = 1_917): User
{
    $user = User::factory()->create();
    foreach (range(0, 11) as $i) {
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(), 'distance_km' => $weeklyKm, 'runs' => $sessions, 'form_status' => 'optimal']);
    }
    sessionFitRun($user, Carbon::today()->subDays(2), $longestKm);
    seedConfirmedEffort($user, 5_000, $fiveKSec, Carbon::today()->subWeek());
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => $sessions]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000, 'goal_time_sec' => 4_233]);

    return $user;
}

/**
 * The plan from today, each row beside the km it asks for.
 *
 * @return Collection<int, array{row: PlannedSession, km: float}>
 */
function sessionFitDays(User $user): Collection
{
    app()->forgetScopedInstances();
    $rows = PlannedSession::query()->where('user_id', $user->id)->where('date', '>=', Carbon::today()->toDateString())->orderBy('date')->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $kmByDate = PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);

    return $rows->toBase()->map(fn (PlannedSession $row): array => ['row' => $row, 'km' => $kmByDate[$row->date->toDateString()]]);
}

/**
 * @param  Collection<int, array{row: PlannedSession, km: float}>  $days
 * @return Collection<int, array{row: PlannedSession, km: float}>
 */
function sessionFitQuality(Collection $days): Collection
{
    return $days->filter(fn (array $day): bool => in_array($day['row']->session_type, [SessionType::Tempo, SessionType::Interval], true) && ! TimeTrial::of($day['row']) instanceof TimeTrial)->values();
}

/**
 * Plans each week, runs it exactly as written, grades it and moves on.
 *
 * @return list<array{phase: PlanPhase, trial: bool, long: float, total: float, graded: Collection<int, PlannedSession>}>
 */
function sessionFitFollowedWeeks(User $user, int $weeks): array
{
    $out = [];
    foreach (range(1, $weeks) as $ignored) {
        $monday = Carbon::today();
        app()->forgetScopedInstances();
        app(Periodizer::class)->regenerate($user, $monday);
        $days = sessionFitDays($user)->filter(fn (array $day): bool => $day['row']->date->lte($monday->copy()->addDays(6)));
        $totalKm = round(array_sum($days->pluck('km')->all()), 2);
        foreach ($days as $day) {
            if ($day['km'] > 0.0) {
                sessionFitRun($user, $day['row']->date, $day['km']);
            }
        }
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $monday->copy()->addDays(6)->toDateString(), 'distance_km' => $totalKm, 'runs' => 3, 'form_status' => 'optimal']);
        Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
        app()->forgetScopedInstances();
        $rows = PlannedSession::query()->whereKey($days->map(fn (array $day): int => $day['row']->id)->all())->orderBy('date')->get();
        $verdicts = app(ComplianceScorer::class)->verdictsFor($user, $rows, Carbon::today());
        $rows->each(fn (PlannedSession $row) => ComplianceScorer::applyVerdict($row, $verdicts[$row->date->toDateString()]));
        $out[] = [
            'phase' => $rows->firstOrFail()->phase,
            'trial' => $rows->contains(fn (PlannedSession $row): bool => TimeTrial::of($row) instanceof TimeTrial),
            'long' => $days->first(fn (array $day): bool => $day['row']->session_type === SessionType::Long)['km'] ?? 0.0,
            'total' => round($totalKm, 1),
            'graded' => $rows,
        ];
    }

    return $out;
}

it('keeps a low-volume runner\'s quality sessions, on days long enough to hold them under the 110% cap', function (): void {
    $user = sessionFitAthlete(8.2, 3, 5.6);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $quality = sessionFitQuality(sessionFitDays($user));
    $paces = app(TrainingPaceCalculator::class)->fromVdotResult(app(VdotEstimator::class)->estimate($user, Carbon::today()));

    expect($quality->map(fn (array $day): PlanPhase => $day['row']->phase)->unique()->values()->all())->toContain(PlanPhase::Build, PlanPhase::Peak);
    foreach ($quality as ['row' => $row, 'km' => $km]) {
        $segments = SegmentGenerator::forPrescription($row->session_type, $row->phase, $km, $paces, nonNull(IntensityPrescription::fromSession($row)));

        expect($km)->toBeLessThanOrEqual(6.2)
            ->and($row->prescribed_hard_minutes)->toBe(20)
            ->and(array_any($segments, fn (SessionSegment $segment): bool => $segment->key === SegmentKey::Warmup))->toBeTrue()
            ->and(SegmentGenerator::segmentSumKm($segments))->toBe($km);
    }
});

it('shortens a session the 110% cap leaves no room for, to no less than ten hard minutes', function (): void {
    $user = sessionFitAthlete(8.2, 3, 3.7);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $quality = sessionFitQuality(sessionFitDays($user));

    expect($quality)->not->toBeEmpty();
    foreach ($quality as ['row' => $row, 'km' => $km]) {
        expect($km)->toBeLessThanOrEqual(4.1)
            ->and($row->prescribed_hard_minutes)->toBeGreaterThanOrEqual(10)->toBeLessThan(20)
            ->and($row->prescription_reason)->toBe('bounded by the distance this day holds');
    }
});

it('runs the day easy, and says why, when not even ten hard minutes fit under the 110% cap', function (): void {
    $user = sessionFitAthlete(8.2, 3, 3.0, 1_270);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $build = sessionFitDays($user)->filter(fn (array $day): bool => $day['row']->phase === PlanPhase::Build);

    expect(sessionFitQuality($build))->toBeEmpty()
        ->and($build->map(fn (array $day): ?string => $day['row']->prescription_reason)->all())->toContain('easy because the outing cannot safely fit the minimum quality structure');
});

it('holds the weekly hard-minute budget and two hard days with lengthened quality days, and leaves the trial at its distance', function (int $sessions): void {
    $user = sessionFitAthlete(12.0, $sessions, 6.0);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $days = sessionFitDays($user);
    $paces = app(TrainingPaceCalculator::class)->fromVdotResult(app(VdotEstimator::class)->estimate($user, Carbon::today()));
    $minutes = fn (array $day): float => array_sum(array_map(fn (SessionSegment $segment): float => $segment->minutes ?? 0.0, SegmentGenerator::forPrescription($day['row']->session_type, $day['row']->phase, $day['km'], $paces, nonNull(IntensityPrescription::fromSession($day['row'])))));

    expect($days->filter(fn (array $day): bool => TimeTrial::of($day['row']) instanceof TimeTrial)->map(fn (array $day): float => $day['km'])->unique()->values()->all())->toBe([5.0]);
    foreach ($days->groupBy(fn (array $day): string => $day['row']->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString()) as $week) {
        $hard = $week->filter(fn (array $day): bool => $day['row']->prescribed_hard_minutes > 0);

        expect($hard->count())->toBeLessThanOrEqual(2);
        if (! $week->contains(fn (array $day): bool => $day['row']->session_type === SessionType::Race || TimeTrial::of($day['row']) instanceof TimeTrial)) {
            expect($hard->sum(fn (array $day): int => (int) $day['row']->prescribed_hard_minutes))->toBeLessThanOrEqual(0.3 * $week->sum($minutes));
        }
    }
})->with([3, 4, 5]);

it('makes a recovery week lighter than the build week before it once the long run is above its floor', function (): void {
    $weeks = sessionFitFollowedWeeks(sessionFitAthlete(8.2, 3, 5.6), 10);

    $recoveryWeeks = array_keys(array_filter($weeks, fn (array $week): bool => $week['phase'] === PlanPhase::Deload));

    expect($recoveryWeeks)->toBe([3, 6]);
    foreach ($recoveryWeeks as $i) {
        expect($weeks[$i]['long'])->toBeLessThan($weeks[$i - 1]['long'])
            ->and($weeks[$i]['total'])->toBeLessThan($weeks[$i - 1]['total'])
            ->and($weeks[$i]['graded']->sum('prescribed_hard_minutes'))->toBe(0);
    }
});

it('leaves a recovery week at its floors while every run still sits on one', function (): void {
    $user = sessionFitAthlete(8.2, 3, 4.0);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    $easyFloorKm = SegmentGenerator::easyFloorKm(app(TrainingBaseline::class)->forUser($user, Carbon::today())['easy_floor_km']);
    $recovery = sessionFitDays($user)->filter(fn (array $day): bool => $day['row']->phase === PlanPhase::Deload && $day['km'] > 0.0);

    expect($recovery)->not->toBeEmpty();
    foreach ($recovery as ['row' => $row, 'km' => $km]) {
        expect($km)->toBe($row->session_type === SessionType::Long ? min(4.4, round($easyFloorKm * 1.25, 1)) : $easyFloorKm);
    }
});

it('counts a lengthened quality day as the level, so running it as written never reads as outgrowing the anchor', function (): void {
    $weeks = sessionFitFollowedWeeks(sessionFitAthlete(8.2, 3, 5.6), 3);

    $quality = $weeks[2]['graded']->filter(fn (PlannedSession $row): bool => $row->session_type === SessionType::Tempo || $row->session_type === SessionType::Interval)->sole();

    expect($quality->status)->toBe(PlannedSessionStatus::Done)
        ->and($quality->prescribed_km)->toBeGreaterThan(4.0)
        ->and($quality->unfloored_km)->toBe($quality->prescribed_km);
});
