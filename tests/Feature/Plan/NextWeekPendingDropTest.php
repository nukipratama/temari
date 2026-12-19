<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanForecast;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

function pendingDropRun(User $user, string $day, float $km, int $seconds, int $overCapSec): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => $seconds,
        'elapsed_time' => $seconds,
        'start_date_local' => Carbon::parse($day)->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => $overCapSec],
    ]);
}

function pendingDropReturnStep(User $user): void
{
    Season::query()->where('user_id', $user->id)->latest('id')->firstOrFail()->update([
        'anchor_weekly_volume_km' => 8.23,
        'volume_floor_km' => 6.94,
        'return_level_km' => 19.8,
        'return_break_weeks' => 15,
        'return_step' => 0,
        'return_step_started_at' => '2026-12-14',
    ]);
    app()->forgetScopedInstances();
}

/**
 * A returning 10K runner, three days a week, back after a fifteen-week break, as of Saturday 12-19
 * once the week of 12-14 has been rebuilt with Wed, Sat and Sun as run days. Friday's long run spent
 * `$overCapSec` over the easy heart-rate cap.
 */
function pendingDropAthlete(int $overCapSec): User
{
    $paceSecPerKm = 487;
    Carbon::setTestNow('2026-12-17 06:00:00');
    $user = User::factory()->create();
    foreach (range(0, 9) as $i) {
        forecastSnapshot($user, Carbon::parse('2026-08-02')->subWeeks($i), 19.8, 3);
    }
    foreach (range(0, 14) as $i) {
        forecastSnapshot($user, Carbon::parse('2026-11-15')->subWeeks($i), 0.0, 0);
    }
    foreach (['2026-11-22' => [7.81, 1], '2026-11-29' => [6.64, 2], '2026-12-06' => [8.46, 2], '2026-12-13' => [16.75, 3]] as $sunday => [$km, $runs]) {
        forecastSnapshot($user, Carbon::parse($sunday), $km, $runs);
    }
    foreach ([['2026-11-22', 7.81], ['2026-11-29', 2.81], ['2026-11-29', 3.83], ['2026-12-04', 4.85], ['2026-12-06', 3.61], ['2026-12-09', 4.73], ['2026-12-11', 5.01], ['2026-12-13', 7.01]] as [$day, $km]) {
        pendingDropRun($user, $day, $km, (int) ($km * $paceSecPerKm), 0);
    }
    seedConfirmedEffort($user, 5_000, 2_040, Carbon::parse('2026-07-26'));
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Returning, 'sessions_per_week' => 3, 'run_days' => [3, 4, 6], 'long_run_day' => 4]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2027-03-06', 'distance_m' => 10_000, 'goal_time_sec' => 4_300]);
    app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    pendingDropReturnStep($user);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    pendingDropReturnStep($user);

    pendingDropRun($user, '2026-12-17', 3.80, (int) (3.80 * $paceSecPerKm), 0);
    Carbon::setTestNow('2026-12-18 20:00:00');
    pendingDropRun($user, '2026-12-18', 6.01, 2_700, $overCapSec);
    app()->forgetScopedInstances();
    app(ComplianceScorer::class)->creditIfEarned($user, Carbon::parse('2026-12-17'), Carbon::parse('2026-12-18'));
    PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-12-18')->update(['status' => 'done', 'distance_score' => 100, 'prescribed_km' => 4.6]);

    Carbon::setTestNow('2026-12-19 15:07:00');
    TrainingPreference::query()->where('user_id', $user->id)->update(['run_days' => json_encode([2, 5, 6]), 'long_run_day' => 5]);
    app()->forgetScopedInstances();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    pendingDropReturnStep($user);
    PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-12-19')->update(['session_type' => 'rest']);

    return $user;
}

/** @return list<array<string, mixed>> */
function pendingDropPageWeek(User $user, string $weekStart): array
{
    app()->forgetScopedInstances();
    $weeks = test()->actingAs($user)->get('/plan')->assertSuccessful()->inertiaProps('weeks');
    $week = collect(arrayOf($weeks))->first(fn (mixed $week): bool => arrayOf($week)['week_start'] === $weekStart);

    return array_values(array_map(arrayOf(...), arrayOf(arrayOf($week)['days'])));
}

/** @param list<array<string, mixed>> $days */
function pendingDropWeekKm(array $days): float
{
    return round(array_sum(array_column($days, 'distance_km')), 1);
}

/**
 * @param  list<array<string, mixed>>  $days
 * @return array<string, mixed>
 */
function pendingDropDay(array $days, string $date): array
{
    return arrayOf(collect($days)->first(fn (array $day): bool => $day['date'] === $date));
}

function pendingDropForecastKm(User $user, string $weekStart): float
{
    app()->forgetScopedInstances();
    $season = Season::query()->where('user_id', $user->id)->latest('id')->firstOrFail();

    return nonNull(app(PlanForecast::class)->following($user, $season, Carbon::today()))['km_by_week'][$weekStart];
}

it("counts next week's pending drop as what Monday will ask, so the week matches the forecast", function (): void {
    $user = pendingDropAthlete(overCapSec: 18 * 60 + 20);

    expect(PlanAdaptation::query()->where('user_id', $user->id)->where('week_start', '2026-12-14')->value('next_week_drop'))
        ->toBe(['date' => '2026-12-23', 'time_trial' => true, 'session_type' => 'interval']);

    $days = pendingDropPageWeek($user, '2026-12-21');
    $wednesday = pendingDropDay($days, '2026-12-23');

    expect(pendingDropForecastKm($user, '2026-12-21'))->toBe(16.0)
        ->and(pendingDropWeekKm($days))->toBe(16.0)
        ->and($wednesday['session_type'])->toBe('easy')
        ->and($wednesday['distance_km'])->toBe(3.7)
        ->and($wednesday['pending_drop'])->toEqual(['session_type' => 'interval', 'time_trial' => true, 'why' => "friday's long run went 18 min over your heart-rate cap", 'blocker' => null])
        ->and(PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-12-23')->firstOrFail()->session_type->value)->toBe('interval');
});

it('restores the day and the week once the dropped session is brought back', function (): void {
    $user = pendingDropAthlete(overCapSec: 18 * 60 + 20);
    $fullWeekKm = pendingDropWeekKm(pendingDropPageWeek($user, '2026-12-21')) + 5.0 - 3.7;

    forecastCloseWeek($user, Carbon::parse('2026-12-14'));
    app(Periodizer::class)->regenerate($user, Carbon::today());
    pendingDropReturnStep($user);
    $dropped = pendingDropDay(pendingDropPageWeek($user, '2026-12-21'), '2026-12-23');

    expect($dropped['session_type'])->toBe('easy')
        ->and($dropped['pending_drop'])->toBeNull()
        ->and(arrayOf($dropped['override'])['state'])->toBe('offered');

    $this->actingAs($user)->post(route('plan.sessions.override.store', $dropped['id']))->assertRedirect();
    $days = pendingDropPageWeek($user, '2026-12-21');

    expect(pendingDropDay($days, '2026-12-23')['time_trial'])->not->toBeNull()
        ->and(pendingDropDay($days, '2026-12-23')['distance_km'])->toEqual(5.0)
        ->and(pendingDropWeekKm($days))->toBe(round($fullWeekKm, 1));
});

it('leaves a pinned day the drop names as it stands', function (): void {
    $user = pendingDropAthlete(overCapSec: 18 * 60 + 20);
    PlannedSession::query()->where('user_id', $user->id)->where('date', '2026-12-23')->update(['pinned' => true]);
    PlannedSession::forgetCachedReads($user->id);
    $wednesday = pendingDropDay(pendingDropPageWeek($user, '2026-12-21'), '2026-12-23');

    expect($wednesday['session_type'])->toBe('interval')
        ->and($wednesday['pending_drop'])->toBeNull();
});

it('leaves next week as planned while nothing is pending', function (int $overCapSec): void {
    $user = pendingDropAthlete($overCapSec);
    $days = pendingDropPageWeek($user, '2026-12-21');
    $wednesday = pendingDropDay($days, '2026-12-23');

    expect(pendingDropWeekKm($days))->toBe(17.3)
        ->and(pendingDropForecastKm($user, '2026-12-21'))->toBe(17.3)
        ->and($wednesday['session_type'])->toBe('interval')
        ->and($wednesday['distance_km'])->toEqual(5.0)
        ->and($wednesday['pending_drop'])->toBeNull();
})->with([
    'no hot day' => [0],
    'one hot day, one short of the drop' => [10 * 60],
]);
