<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use App\Services\Gamification\SeasonGamificationContext;
use App\Services\Gamification\SeasonGoalResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function seasonGoalResolver(): SeasonGoalResolver
{
    return app(SeasonGoalResolver::class);
}

/** @param array{sessionsCompleted?: int, qualityCompleted?: int, longestLongRunKm?: float, restHonored?: int, raceGoalMet?: bool, ctlGrowth?: float, consistentWeeks?: int, peakWeeklyKm?: float} $overrides */
function seasonCtx(array $overrides = []): SeasonGamificationContext
{
    return new SeasonGamificationContext(
        sessionsCompleted: $overrides['sessionsCompleted'] ?? 0,
        qualityCompleted: $overrides['qualityCompleted'] ?? 0,
        longestLongRunKm: $overrides['longestLongRunKm'] ?? 0.0,
        restHonored: $overrides['restHonored'] ?? 0,
        raceGoalMet: $overrides['raceGoalMet'] ?? false,
        ctlGrowth: $overrides['ctlGrowth'] ?? 0.0,
        consistentWeeks: $overrides['consistentWeeks'] ?? 0,
        peakWeeklyKm: $overrides['peakWeeklyKm'] ?? 0.0,
    );
}

it('resolves currentValue for every season metric', function (): void {
    $ctx = seasonCtx([
        'sessionsCompleted' => 4,
        'qualityCompleted' => 2,
        'longestLongRunKm' => 15.5,
        'restHonored' => 3,
        'raceGoalMet' => true,
        'ctlGrowth' => 5.2,
        'consistentWeeks' => 7,
        'peakWeeklyKm' => 41.3,
    ]);

    expect(seasonGoalResolver()->currentValue($ctx, 'season_sessions_completed'))->toBe(4)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_quality_completed'))->toBe(2)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_longest_long_run_km'))->toBe(15.5)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_rest_honored'))->toBe(3)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_race_goal_met'))->toBe(1)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_ctl_growth'))->toBe(5.2)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_consistent_weeks'))->toBe(7)
        ->and(seasonGoalResolver()->currentValue($ctx, 'season_peak_weekly_km'))->toBe(41.3);
});

it('resolves season_race_goal_met to 0 when not met', function (): void {
    expect(seasonGoalResolver()->currentValue(seasonCtx(), 'season_race_goal_met'))->toBe(0);
});

it('throws on an unknown metric', function (): void {
    expect(fn () => seasonGoalResolver()->currentValue(seasonCtx(), 'not_a_real_metric'))
        ->toThrow(InvalidArgumentException::class);
});

it('resolves every season goal to a current/target/unit/is_completed shape, capped at target', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create();
    SeasonGoal::factory()->for($season)->create([
        'title' => 'Complete your planned sessions',
        'metric' => 'season_sessions_completed',
        'target' => 5,
        'unit' => 'sessions',
    ]);

    $ctx = seasonCtx(['sessionsCompleted' => 8]); // exceeds target

    $goals = seasonGoalResolver()->forSeason($user, $season, $ctx);

    expect($goals)->toHaveCount(1)
        ->and($goals[0]['title'])->toBe('Complete your planned sessions')
        ->and($goals[0]['current'])->toBe(5.0) // clamped to target, same as GoalResolver
        ->and($goals[0]['target'])->toBe(5.0)
        ->and($goals[0]['unit'])->toBe('sessions')
        ->and($goals[0]['is_completed'])->toBeTrue();
});

it('marks a goal incomplete when current is below target', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create();
    SeasonGoal::factory()->for($season)->create([
        'metric' => 'season_sessions_completed',
        'target' => 10,
    ]);

    $goals = seasonGoalResolver()->forSeason($user, $season, seasonCtx(['sessionsCompleted' => 3]));

    expect($goals[0]['is_completed'])->toBeFalse()
        ->and($goals[0]['current'])->toBe(3);
});

it('leaves the race-time goal out and lists the rest in the order they were created', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create();
    foreach (['season_rest_honored', 'season_race_goal_met', 'season_longest_long_run_km', 'season_sessions_completed'] as $metric) {
        SeasonGoal::factory()->for($season)->create(['title' => $metric, 'metric' => $metric]);
    }

    expect(array_column(seasonGoalResolver()->forSeason($user, $season, seasonCtx()), 'title'))
        ->toBe(['season_rest_honored', 'season_longest_long_run_km', 'season_sessions_completed']);
});

it('reads neither the race result nor the load history when no listed goal needs them', function (?string $raceDate): void {
    $user = User::factory()->create();
    $race = $raceDate === null ? null : RaceGoal::factory()->for($user)->create(['race_date' => $raceDate]);
    $season = Season::factory()->for($user)->create(['race_goal_id' => $race?->id, 'starts_at' => '2026-07-27', 'ends_at' => '2026-10-26']);
    SeasonGoal::factory()->for($season)->create(['metric' => 'season_sessions_completed']);
    SeasonGoal::factory()->for($season)->create(['metric' => 'season_race_goal_met']);
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads[] = $query->sql;
    });

    seasonGoalResolver()->forSeason($user, $season);

    expect(array_filter($reads, static fn (string $sql): bool => str_contains($sql, 'race_goals') || str_contains($sql, 'elapsed_time') || str_contains($sql, 'trimp')))->toBe([])
        ->and($reads)->not->toBe([]);
})->with(['race season' => ['2026-10-26'], 'no race' => [null]]);

it('counts planned days from the season start through yesterday, and again after a write', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create(['race_goal_id' => null, 'starts_at' => '2026-08-05', 'ends_at' => '2026-10-28']);
    SeasonGoal::factory()->for($season)->create(['metric' => 'season_rest_honored', 'target' => 9]);
    foreach (['2026-08-04', '2026-08-05', '2026-08-09', '2026-08-10'] as $date) {
        PlannedSession::factory()->for($user)->create(['date' => $date, 'session_type' => SessionType::Rest]);
    }

    expect(array_column(seasonGoalResolver()->forSeason($user, $season), 'current'))->toBe([2]);

    PlannedSession::factory()->for($user)->create(['date' => '2026-08-06', 'session_type' => SessionType::Rest]);

    expect(array_column(seasonGoalResolver()->forSeason($user, $season), 'current'))->toBe([3]);
});
