<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Models\RaceGoal;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

function easyFloorRun(User $user, float $km, int $secPerKm, string $startedAt): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => (int) round($km * $secPerKm),
        'elapsed_time' => (int) round($km * $secPerKm),
        'start_date_local' => Carbon::parse($startedAt),
    ]);
}

/** @param list<float> $weeksKm newest first, the week ending the Sunday before today first */
function easyFloorWeeks(User $user, array $weeksKm, int $runs): void
{
    foreach ($weeksKm as $i => $km) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(),
            'distance_km' => $km,
            'runs' => $km > 0 ? $runs : 0,
            'form_status' => 'optimal',
        ]);
    }
}

/**
 * The measured two-run athlete coming out of a lull: a 6.95 km six-week
 * trimmed anchor, an easy pace near 7:50/km, no VDOT, and a 10 km run inside
 * the progression window.
 */
function twoRunLullAthlete(): User
{
    Carbon::setTestNow('2026-12-14 08:00:00');
    $user = User::factory()->create();
    easyFloorWeeks($user, [7.0, 6.9, 0.0, 13.0, 7.1, 6.8], 2);
    foreach (['2026-12-12 07:00', '2026-12-09 07:00', '2026-12-05 07:00', '2026-12-02 07:00', '2026-11-29 07:00'] as $startedAt) {
        easyFloorRun($user, 3.5, 470, $startedAt);
    }
    easyFloorRun($user, 10.0, 475, '2026-11-22 07:00');
    TrainingPreference::query()->create([
        'user_id' => $user->id,
        'experience_level' => ExperienceLevel::Returning,
        'sessions_per_week' => 2,
    ]);

    return $user;
}

/**
 * The measured consistent four-run athlete: a 24.4 km six-week trimmed
 * anchor, a median 5.5 km run near 6:00/km, and a 10K twelve weeks out.
 */
function fourRunRaceAthlete(): User
{
    Carbon::setTestNow('2026-09-21 08:00:00');
    $user = User::factory()->create();
    easyFloorWeeks($user, [17.4, 25.5, 23.6, 20.4, 44.7, 28.1, 27.0, 28.5, 25.9, 14.0, 25.0, 30.8], 4);
    foreach (range(1, 20) as $day) {
        if ($day % 5 !== 0) {
            easyFloorRun($user, 5.5, 360, Carbon::parse('2026-09-21')->subDays($day)->setTime(7, 0)->toDateTimeString());
        }
    }
    easyFloorRun($user, 10.0, 350, '2026-09-19 07:00');
    TrainingPreference::query()->create([
        'user_id' => $user->id,
        'experience_level' => ExperienceLevel::Experienced,
        'sessions_per_week' => 4,
        'run_days' => [1, 3, 5, 6],
        'long_run_day' => 6,
    ]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000, 'goal_time_sec' => 3_480]);

    return $user;
}

/** @return list<array{week: string, phase: PlanPhase, days: list<array{type: SessionType, km: float}>}> */
function easyFloorPlannedWeeks(User $user): array
{
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $sessions = PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, Carbon::today());
    $kmByDate = PlanRenderer::plannedKmByDate($sessions, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);

    $weeks = [];
    foreach ($sessions->groupBy(fn (PlannedSession $s): string => $s->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString()) as $week => $weekSessions) {
        $weeks[] = [
            'week' => (string) $week,
            'phase' => $weekSessions->firstOrFail()->phase,
            'days' => array_values($weekSessions
                ->filter(fn (PlannedSession $s): bool => $s->session_type !== SessionType::Rest)
                ->map(fn (PlannedSession $s): array => ['type' => $s->session_type, 'km' => $kmByDate[$s->date->toDateString()]])
                ->all()),
        ];
    }

    return $weeks;
}

it('gives the two-run athlete coming out of a lull thirty-minute easy days and a long run a quarter longer, deload weeks included', function (): void {
    $user = twoRunLullAthlete();
    $floorKm = nonNull(app(TrainingBaseline::class)->forUser($user, Carbon::today())['easy_floor_km']);
    $weeks = easyFloorPlannedWeeks($user);

    $easyKm = collect($weeks)->flatMap(fn (array $week): array => $week['days'])->filter(fn (array $day): bool => $day['type'] === SessionType::Easy)->pluck('km');
    $longKm = collect($weeks)->flatMap(fn (array $week): array => $week['days'])->filter(fn (array $day): bool => $day['type'] === SessionType::Long)->pluck('km');

    expect($floorKm * 470)->toBeGreaterThanOrEqual(30 * 60)
        ->and(collect($weeks)->pluck('phase')->unique()->values()->all())->toContain(PlanPhase::Deload)
        ->and($easyKm->min())->toBeGreaterThanOrEqual($floorKm)
        ->and($longKm->min())->toBeGreaterThanOrEqual(round($floorKm * 1.25, 1));
});

it('gives the four-run race athlete equal easy days in peak and thirty-minute easy days in taper', function (): void {
    $user = fourRunRaceAthlete();
    $floorKm = nonNull(app(TrainingBaseline::class)->forUser($user, Carbon::today())['easy_floor_km']);
    $weeks = collect(easyFloorPlannedWeeks($user));
    $easyKmIn = fn (PlanPhase $phase) => $weeks->where('phase', $phase)
        ->map(fn (array $week) => collect($week['days'])->filter(fn (array $day): bool => $day['type'] === SessionType::Easy)->pluck('km')->all());

    expect($floorKm * 360)->toBeGreaterThanOrEqual(30 * 60)
        ->and($easyKmIn(PlanPhase::Peak))->not->toBeEmpty()
        ->and($easyKmIn(PlanPhase::Peak)->every(fn (array $days): bool => count($days) >= 2 && count(array_unique($days)) === 1))->toBeTrue()
        ->and($easyKmIn(PlanPhase::Taper)->flatten()->min())->toBeGreaterThanOrEqual($floorKm);
});

it('arms the two-run athlete\'s return from the Sep-Nov lull at the summer level, the long break starting at a third', function (): void {
    Carbon::setTestNow('2026-12-14 08:00:00');
    $user = twoRunLullAthlete();
    WeeklySnapshot::query()->where('user_id', $user->id)->delete();
    easyFloorWeeks($user, [7.0, 6.9, 0.0, 13.0, 7.1, 6.8, 7.0, 6.5, 7.2, 6.9, 7.0, 6.6, 7.1, 7.0, 19.0, 20.0, 19.5, 19.0, 20.5, 19.5, 18.0, 12.0], 2);
    app(ResolveTrailingWeeksAction::class)->forget($user->id);

    app(Periodizer::class)->regenerate($user, Carbon::today());
    app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    $season = Season::query()->where('user_id', $user->id)->firstOrFail();

    expect($season->return_level_km)->toBe(19.5)
        ->and($season->return_break_weeks)->toBe(14)
        ->and($season->return_step)->toBe(0)
        ->and($season->anchor_weekly_volume_km)->toBe(6.95);
});
