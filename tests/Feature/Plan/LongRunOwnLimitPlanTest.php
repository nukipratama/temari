<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\SeasonGoal;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function ownLimitRun(User $user, Carbon $day, float $km, int $secPerKm): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => (int) round($km * $secPerKm),
        'elapsed_time' => (int) round($km * $secPerKm),
        'start_date_local' => $day->copy()->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => 0],
    ]);
}

function ownLimitAthlete(float $weeklyKm, int $sessions, float $longestKm, int $secPerKm, ?string $raceDate): User
{
    $user = User::factory()->create();
    foreach (range(0, 11) as $i) {
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => Carbon::today()->subDay()->subWeeks($i)->toDateString(), 'distance_km' => $weeklyKm, 'runs' => $sessions, 'form_status' => 'optimal']);
    }
    ownLimitRun($user, Carbon::today()->subDays(2), $longestKm, $secPerKm);
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => $sessions]);
    if ($raceDate !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 10_000, 'goal_time_sec' => 4_200]);
    }

    return $user;
}

/**
 * Plans each week, runs it exactly as written and moves on.
 *
 * @return list<array{phase: PlanPhase, trial: bool, long: float, easy: list<float>}>
 */
function ownLimitWeeks(User $user, int $weeks, int $secPerKm): array
{
    $out = [];
    foreach (range(1, $weeks) as $ignored) {
        app()->forgetScopedInstances();
        $monday = Carbon::today();
        app(Periodizer::class)->regenerate($user, $monday);
        $rows = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])->orderBy('date')->get();
        $baseline = app(TrainingBaseline::class)->forUser($user, $monday);
        $kmByDate = PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
        $kmOf = fn (SessionType $type): array => array_values($rows->filter(fn (PlannedSession $row): bool => $row->session_type === $type)->map(fn (PlannedSession $row): float => $kmByDate[$row->date->toDateString()])->all());
        foreach ($rows as $row) {
            if ($kmByDate[$row->date->toDateString()] > 0.0) {
                ownLimitRun($user, $row->date, $kmByDate[$row->date->toDateString()], $secPerKm);
            }
        }
        $out[] = [
            'phase' => $rows->firstOrFail()->phase,
            'trial' => $rows->contains(fn (PlannedSession $row): bool => TimeTrial::of($row) instanceof TimeTrial),
            'long' => $kmOf(SessionType::Long)[0] ?? 0.0,
            'easy' => $kmOf(SessionType::Easy),
        ];
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $monday->copy()->addDays(6)->toDateString(), 'distance_km' => round(array_sum($kmByDate), 2), 'runs' => 3, 'form_status' => 'optimal']);
        Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
    }

    return $out;
}

it('grows a low-volume 10K runner\'s long run through the block, at most 10% over the longest run so far', function (): void {
    $user = ownLimitAthlete(8.2, 3, 4.6, 498, '2026-12-13');

    $weeks = ownLimitWeeks($user, 10, 498);

    $longest = 4.6;
    foreach ($weeks as $week) {
        expect($week['long'])->toBeLessThanOrEqual(round($longest * 1.1, 1));
        $longest = max($longest, $week['long'], $week['trial'] ? 5.0 : 0.0);
    }
    expect($longest)->toBeGreaterThan(8.0);
});

it('leaves that runner\'s easy days at their thirty minutes when the long run starts to grow', function (): void {
    $user = ownLimitAthlete(8.2, 3, 8.0, 498, '2026-12-13');

    $first = ownLimitWeeks($user, 1, 498)[0];

    expect($first['long'])->toBe(8.8)
        ->and($first['easy'])->each->toBe(3.7);
});

it('changes nothing for a four-run runner whose long run already fits in half the week', function (): void {
    $user = ownLimitAthlete(26.0, 4, 10.0, 400, '2026-12-13');

    $first = ownLimitWeeks($user, 1, 400)[0];

    expect($first['long'])->toBe(10.5)
        ->and($first['easy'])->each->toBe(5.5);
});

it('asks the season\'s long-run goal for what the runner can build to, not for the full race target', function (float $longestKm, int $daysOut, float $atMost): void {
    $user = ownLimitAthlete(8.2, 3, $longestKm, 498, Carbon::today()->addDays($daysOut)->toDateString());
    ownLimitWeeks($user, 1, 498);

    $target = SeasonGoal::query()->where('metric', 'season_longest_long_run_km')->value('target');

    expect($target)->toBeGreaterThan($longestKm)->and($target)->toBeLessThanOrEqual($atMost);
})->with([
    'too short a block for the target' => [4.6, 55, 8.5],
    'room to reach it' => [9.0, 83, 12.1],
]);

it('lengthens only the long run of a marathon block, never its other days', function (): void {
    $user = ownLimitAthlete(30.0, 4, 15.0, 360, '2026-12-13');
    RaceGoal::query()->where('user_id', $user->id)->sole()->update(['distance_m' => 42_195]);
    $season = app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    $baseline = app(TrainingBaseline::class)->forSeason($user, Carbon::today(), $season);
    $kmOf = fn (SessionType $type, float $multiplier): float => SegmentGenerator::coreKmFor($type, 2, $baseline['long_run_km'], $multiplier, $baseline['long_run_cap_km'], 42_195.0, $baseline['long_run_progression_cap_km']);
    $days = fn (float $multiplier): array => [$kmOf(SessionType::Easy, $multiplier), $kmOf(SessionType::Tempo, $multiplier), $kmOf(SessionType::Interval, $multiplier)];

    expect($days(1.0))->toBe([7.4, 9.1, 5.6])
        ->and($days(1.075))->toBe([7.9, 9.8, 6.0])
        ->and($kmOf(SessionType::Long, 1.0))->toBe(16.5);
});

it('keeps the week of a runner with no race in balance', function (): void {
    $user = ownLimitAthlete(20.0, 2, 14.0, 360, null);

    $week = ownLimitWeeks($user, 1, 360)[0];

    expect($week['long'])->toBeGreaterThan(12.0)->toBeLessThan(14.0)
        ->and($week['easy'][0])->toBeGreaterThan(8.0);
});

it('asks a runner with no race and short recent runs for no more than the long run their volume settles at', function (): void {
    $user = ownLimitAthlete(30.0, 4, 7.0, 360, null);
    ownLimitWeeks($user, 1, 360);

    expect(SeasonGoal::query()->where('metric', 'season_longest_long_run_km')->value('target'))->toBe(12.4);
});
