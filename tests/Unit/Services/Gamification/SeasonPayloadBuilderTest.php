<?php

declare(strict_types=1);

use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use App\Services\Gamification\SeasonPayloadBuilder;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function seasonPayloadBuilder(): SeasonPayloadBuilder
{
    return app(SeasonPayloadBuilder::class);
}

it('returns a null season payload when there is no season', function (): void {
    expect(seasonPayloadBuilder()->seasonPayload(User::factory()->create(), null, Carbon::today()))->toBeNull();
});

it('builds the Plan season frame without the record, given an ensured season', function (): void {
    $user = User::factory()->create();
    $season = app(SeasonService::class)->ensureCurrent($user, Carbon::today());

    $payload = seasonPayloadBuilder()->seasonPayload($user, $season, Carbon::today());

    expect($payload)->not->toBeNull();
    assert($payload !== null);
    expect($payload)
        ->toHaveKeys(['starts_at', 'ends_at', 'week_index', 'total_weeks', 'goals'])
        ->and($payload)->not->toHaveKeys(['record', 'is_race_oriented', 'block_opens_on'])
        ->and($payload['week_index'])->toBe(1);
});

it('counts season weeks as the plan\'s Monday weeks when the season opens mid-week', function (): void {
    Carbon::setTestNow('2026-09-05 08:00:00');
    $user = User::factory()->create();
    $season = app(SeasonService::class)->ensureCurrent($user, Carbon::today());
    expect($season->starts_at->toDateString())->toBe('2026-09-05');

    $payload = seasonPayloadBuilder()->seasonPayload($user, $season, Carbon::parse('2026-09-24'));

    expect($payload)->not->toBeNull();
    assert($payload !== null);
    expect($payload['week_index'])->toBe(4);
});

it('lists the season goals with their live progress, without the race-time goal', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-26', 'distance_m' => 10_000]);
    $season = Season::factory()->for($user)->create(['race_goal_id' => $race->id, 'starts_at' => '2026-07-27', 'ends_at' => '2026-10-26']);
    SeasonGoal::factory()->for($season)->create(['title' => 'Honor your rest days', 'metric' => 'season_rest_honored', 'target' => 4, 'unit' => 'days']);
    SeasonGoal::factory()->for($season)->create(['title' => 'Finish within 5% of your goal time', 'metric' => 'season_race_goal_met', 'target' => 1, 'unit' => 'race']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-03', 'session_type' => SessionType::Rest]);

    $payload = seasonPayloadBuilder()->seasonPayload($user, $season, Carbon::today());

    expect($payload['goals'] ?? null)->toHaveCount(1)
        ->and(data_get($payload, 'goals.0.title'))->toBe('Honor your rest days')
        ->and(data_get($payload, 'goals.0.current'))->toBe(1)
        ->and(data_get($payload, 'goals.0.target'))->toBe(4.0)
        ->and(data_get($payload, 'goals.0.is_completed'))->toBeFalse();
});
