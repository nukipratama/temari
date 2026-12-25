<?php

declare(strict_types=1);

use App\Enums\IngestState;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Story\ComparableRun;
use App\Services\Run\Story\PastYouMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 */
function seedRun(User $user, Carbon $when, float $distanceM, int $movingTimeSec, array $overrides = []): ActivityDetail
{
    $activity = Activity::factory()->for($user)->analyzed()->create();

    return ActivityDetail::factory()->for($activity)->create(array_merge([
        'distance' => $distanceM,
        'moving_time' => $movingTimeSec,
        'elapsed_time' => $movingTimeSec,
        'start_date_local' => $when,
        'total_elevation_gain' => 20.0,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function seedUnanalyzedRun(User $user, Carbon $when, float $distanceM, int $movingTimeSec, array $overrides = []): ActivityDetail
{
    $activity = Activity::factory()->for($user)->stub()->create();

    return ActivityDetail::factory()->for($activity)->create(array_merge([
        'distance' => $distanceM,
        'moving_time' => $movingTimeSec,
        'elapsed_time' => $movingTimeSec,
        'start_date_local' => $when,
        'total_elevation_gain' => 20.0,
    ], $overrides));
}

it('returns null when the user has no history', function (): void {
    $user = User::factory()->create();
    $current = seedRun($user, Carbon::today(), 10_000, 4_200);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->toBeNull();
});

it('matches the oldest qualifying easy run within ±20% distance', function (): void {
    $user = User::factory()->create();

    // Pin temps so the factory's random weather doesn't blow the temp tolerance.
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(45), 10_500, 4_410, $temp);
    seedRun($user, Carbon::today()->subDays(90), 9_700, 4_074, $temp);
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, $temp);

    $current = seedRun($user, Carbon::today(), 10_000, 4_140, $temp);
    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect(nonNull($match['past']->start_date_local)->toDateString())->toBe(Carbon::today()->subDays(90)->toDateString())
        ->and($match['days_ago'])->toBe(90)
        ->and($match['pace_diff_sec'])->toBeFloat()->toBeGreaterThan(0);
});

/**
 * @param array<string, mixed> $pastExtra
 * @return array{days_ago: int, pace: array{seconds_per_km: float, relation: string}, time: array{seconds: float, relation: string}, hr: array{bpm: float, relation: string}|null, direction: string, past_km: float, past_activity_id: int, past_name: string|null}|null
 */
function heroContext(int $pastMovingSec, ?float $pastHr, int $currentMovingSec, ?float $currentHr, float $distanceM = 10_000.0, array $pastExtra = []): ?array
{
    $user = User::factory()->create();
    $shared = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(60), $distanceM, $pastMovingSec, array_merge($shared, ['average_heartrate' => $pastHr], $pastExtra));
    $current = seedRun($user, Carbon::today(), $distanceM, $currentMovingSec, array_merge($shared, ['average_heartrate' => $currentHr]));

    return app(PastYouMatcher::class)->findMatchContext($current->activity, $current);
}

it('reports direction=better when the current run is faster at the same heart rate', function (): void {
    $user = User::factory()->create();
    $shared = ['weather_temp_c' => 27, 'average_heartrate' => 150.0];
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, $shared);

    $current = seedRun($user, Carbon::today(), 10_000, 4_050, $shared);
    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['pace_diff_sec'])->toBeGreaterThan(0.0)
        ->and($match['direction'])->toBe('better');
});

it('reports direction=worse when the current run is slower at the same heart rate', function (): void {
    $user = User::factory()->create();
    $shared = ['weather_temp_c' => 27, 'average_heartrate' => 150.0];
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, $shared);

    $current = seedRun($user, Carbon::today(), 10_000, 4_350, $shared);
    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['pace_diff_sec'])->toBeLessThan(0.0)
        ->and($match['direction'])->toBe('worse');
});

it('exposes findMatchContext with relation=faster and no signed field on a faster run', function (): void {
    $context = nonNull(heroContext(4_200, 150.0, 4_050, 150.0));

    expect($context)->not->toHaveKeys(['pace_diff_sec', 'time_diff_sec', 'hr_diff_bpm', 'pace_change_pct'])
        ->and(data_get($context, 'pace.seconds_per_km'))->toBe(15.0)
        ->and(data_get($context, 'pace.relation'))->toBe('faster')
        ->and(data_get($context, 'time.relation'))->toBe('faster')
        ->and(data_get($context, 'hr.relation'))->toBe('same')
        ->and($context['direction'])->toBe('better');
});

it('exposes past_activity_id and past_name so a caller can link to the matched run', function (): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    $past = seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, array_merge($temp, ['name' => 'Evening tempo']));

    $current = seedRun($user, Carbon::today(), 10_000, 4_140, $temp);
    $context = nonNull(app(PastYouMatcher::class)->findMatchContext($current->activity, $current));

    expect($context)->not->toHaveKey('past_date')
        ->and($context['past_activity_id'])->toBe($past->activity_id)
        ->and($context['past_name'])->toBe('Evening tempo');
});

it('exposes findMatchContext with relation=slower on a slower run', function (): void {
    $context = nonNull(heroContext(4_200, 150.0, 4_350, 150.0));

    expect(data_get($context, 'pace.seconds_per_km'))->toBe(15.0)
        ->and(data_get($context, 'pace.relation'))->toBe('slower')
        ->and(data_get($context, 'time.relation'))->toBe('slower')
        ->and($context['direction'])->toBe('worse');
});

it('calls a pace gap inside 2% the same pace and a heart-rate gap under half a beat the same heart rate', function (): void {
    $context = nonNull(heroContext(4_220, 150.3, 4_200, 150.0));

    expect(data_get($context, 'pace.relation'))->toBe('same')
        ->and(data_get($context, 'hr.relation'))->toBe('same')
        ->and($context['direction'])->toBe('flat');
});

it('names a one-beat heart-rate gap as the card shows it rather than hiding it inside a band', function (): void {
    $context = nonNull(heroContext(4_200, 151.0, 4_200, 150.0));

    expect($context['hr'])->toBe(['bpm' => 1.0, 'relation' => 'lower'])
        ->and($context['direction'])->toBe('flat');
});

it('calls a run faster at a proportionally higher heart rate flat, while still naming both facts', function (): void {
    $context = nonNull(heroContext(4_200, 150.0, 4_000, 157.5));

    expect(data_get($context, 'pace.relation'))->toBe('faster')
        ->and(data_get($context, 'hr.relation'))->toBe('higher')
        ->and($context['direction'])->toBe('flat');
});

it('calls a slower run at a much lower heart rate better on efficiency, with pace and heart rate each told straight', function (): void {
    $context = nonNull(heroContext(4_070, 166.0, 4_200, 150.0));

    expect(data_get($context, 'pace.relation'))->toBe('slower')
        ->and(data_get($context, 'hr.relation'))->toBe('lower')
        ->and($context['direction'])->toBe('better');
});

it('decides a pair on pace at the 2% line when one side has no heart rate', function (int $currentMovingSec, string $direction, string $relation): void {
    $context = nonNull(heroContext(4_200, null, $currentMovingSec, 150.0));

    expect($context['hr'])->toBeNull()
        ->and($context['direction'])->toBe($direction)
        ->and(data_get($context, 'pace.relation'))->toBe($relation);
})->with([
    '1.9% faster' => [4_120, 'flat', 'same'],
    '2.0% faster' => [4_116, 'better', 'faster'],
    '2.0% slower' => [4_284, 'worse', 'slower'],
]);

it('decides a pair under 20 minutes on pace even when both sides have heart rate', function (): void {
    $context = nonNull(heroContext(1_050, 160.0, 1_050, 150.0, 2_500.0));

    expect(data_get($context, 'hr.relation'))->toBe('lower')
        ->and($context['direction'])->toBe('flat');
});

it('rejects matches outside the age, pace band and distance windows', function (int $daysAgo, float $pastDistanceM, int $pastMovingSec, float $currentDistanceM, int $currentMovingSec): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays($daysAgo), $pastDistanceM, $pastMovingSec, $temp);

    $current = seedRun($user, Carbon::today(), $currentDistanceM, $currentMovingSec, $temp);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->toBeNull();
})->with([
    'less than 21 days apart' => [10, 10_000, 4_200, 10_000, 4_200],
    'exactly 20 days apart' => [20, 10_000, 4_200, 10_000, 4_200],
    'a different pace band' => [60, 10_000, 3_300, 10_000, 4_200],
    'outside the ±20% distance window' => [60, 5_000, 2_100, 10_000, 4_200],
    '501m off' => [60, 10_501, 4_410, 10_000, 4_200],
]);

it('accepts a match exactly 21 days apart', function (): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(21), 10_000, 4_200, $temp);

    $current = seedRun($user, Carbon::today(), 10_000, 4_200, $temp);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->not->toBeNull();
});

it('accepts a match exactly 500m off', function (): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(60), 10_500, 4_410, $temp);

    $current = seedRun($user, Carbon::today(), 10_000, 4_200, $temp);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->not->toBeNull();
});

it('rejects matches outside the ±3°C temp window when both have weather', function (int $pastTemp, int $currentTemp): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, ['weather_temp_c' => $pastTemp]);

    $current = seedRun($user, Carbon::today(), 10_000, 4_200, ['weather_temp_c' => $currentTemp]);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->toBeNull();
})->with([
    '10°C off' => [22, 32],
    '4°C off' => [23, 27],
]);

it('accepts a match exactly 3°C off', function (): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, ['weather_temp_c' => 24]);

    $current = seedRun($user, Carbon::today(), 10_000, 4_200, ['weather_temp_c' => 27]);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->not->toBeNull();
});

it('accepts matches when one side is missing weather', function (): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, ['weather_temp_c' => null]);

    $current = seedRun($user, Carbon::today(), 10_000, 4_200, ['weather_temp_c' => 30]);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->not->toBeNull();
});

it('reports HR diff when both sides have it', function (): void {
    $user = User::factory()->create();
    // Pin temps so factory weather randomness doesn't fail the temp tolerance.
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, [
        'average_heartrate' => 160.0,
        'weather_temp_c' => 27,
    ]);

    $current = seedRun($user, Carbon::today(), 10_000, 4_200, [
        'average_heartrate' => 152.0,
        'weather_temp_c' => 27,
    ]);

    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));
    expect($match['hr_diff_bpm'])->toBeFloat()->toEqualWithDelta(-8.0, 0.01);
});

it('ignores other users\' history', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    seedRun($userB, Carbon::today()->subDays(60), 10_000, 4_200);

    $current = seedRun($userA, Carbon::today(), 10_000, 4_200);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->toBeNull();
});

it('never matches a not-yet-analyzed candidate', function (): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedUnanalyzedRun($user, Carbon::today()->subDays(90), 10_000, 4_200, $temp);

    $current = seedRun($user, Carbon::today(), 10_000, 4_140, $temp);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->toBeNull();
});

it('returns null when the current activity has no distance', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 0,
        'moving_time' => 1800,
        'elapsed_time' => 1800,
        'start_date_local' => Carbon::today(),
    ]);

    expect(app(PastYouMatcher::class)->findMatch($activity, $detail))->toBeNull();
});

it('returns null when the current activity has no start_date_local', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5_000,
        'moving_time' => 1_800,
        'elapsed_time' => 1_800,
        'start_date_local' => null,
    ]);

    expect(app(PastYouMatcher::class)->findMatch($activity, $detail))->toBeNull();
});

it('reports a null hr_diff when one side is missing average_heartrate', function (): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, [
        'average_heartrate' => 160.0,
        'weather_temp_c' => 27,
    ]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, [
        'average_heartrate' => null,
        'weather_temp_c' => 27,
    ]);

    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['hr_diff_bpm'])->toBeNull();
});

it('classifies pace into recovery, easy, and threshold bands', function (): void {
    $matcher = new PastYouMatcher();

    expect($matcher->paceBand(460))->toBe(PastYouMatcher::BAND_RECOVERY)
        ->and($matcher->paceBand(420))->toBe(PastYouMatcher::BAND_EASY)
        ->and($matcher->paceBand(350))->toBe(PastYouMatcher::BAND_THRESHOLD);
});

it('classifies pace bands exactly at the floor boundaries', function (): void {
    $matcher = new PastYouMatcher();

    expect($matcher->paceBand(450.0))->toBe(PastYouMatcher::BAND_RECOVERY)
        ->and($matcher->paceBand(449.9))->toBe(PastYouMatcher::BAND_EASY)
        ->and($matcher->paceBand(390.0))->toBe(PastYouMatcher::BAND_EASY)
        ->and($matcher->paceBand(389.9))->toBe(PastYouMatcher::BAND_THRESHOLD);
});

// The matcher takes the OLDEST qualifying run so the contrast reads as progress.
// With no upper bound that reached the whole account: real narration compared a
// runner to a session 2005 days earlier, which is a different person.
it('ignores a comparison run older than a year', function (): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(400), 10_000, 4_500, ['weather_temp_c' => 27]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, ['weather_temp_c' => 27]);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->toBeNull();
});

it('still matches a run just inside the year boundary', function (): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(360), 10_000, 4_400, ['weather_temp_c' => 27]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, ['weather_temp_c' => 27]);

    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['days_ago'])->toBe(360);
});

it('prefers a run inside the window over an older one', function (): void {
    $user = User::factory()->create();
    seedRun($user, Carbon::today()->subDays(900), 10_000, 4_440, ['weather_temp_c' => 27]);
    seedRun($user, Carbon::today()->subDays(300), 10_000, 4_400, ['weather_temp_c' => 27]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, ['weather_temp_c' => 27]);

    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['days_ago'])->toBe(300);
});

function seedPlanned(User $user, Carbon $date, SessionType $type): void
{
    PlannedSession::factory()->create([
        'user_id' => $user->id,
        'date' => $date->toDateString(),
        'session_type' => $type,
    ]);
}

it('never pairs a hilly run with a flat one on the run page', function (float $currentGain, float $pastGain, bool $pairs): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, [...$temp, 'total_elevation_gain' => $pastGain]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, [...$temp, 'total_elevation_gain' => $currentGain]);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current) !== null)->toBe($pairs);
})->with([
    'hilly against flat' => [300.0, 20.0, false],
    'flat against hilly' => [20.0, 300.0, false],
    '15 m/km apart' => [200.0, 50.0, true],
    '15.1 m/km apart' => [201.0, 50.0, false],
]);

it('does not reject a pair when either run lacks a climb reading', function (?float $currentGain, ?float $pastGain): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, [...$temp, 'total_elevation_gain' => $pastGain]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, [...$temp, 'total_elevation_gain' => $currentGain]);

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->not->toBeNull();
})->with([
    'current unknown' => [null, 300.0],
    'past unknown' => [300.0, null],
]);

it('requires the same planned session type when both runs have one', function (?SessionType $pastType, bool $pairs): void {
    $user = User::factory()->create();
    $shared = ['weather_temp_c' => 27, 'total_elevation_gain' => 20.0];
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, $shared);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, $shared);
    seedPlanned($user, Carbon::today(), SessionType::Easy);
    if ($pastType instanceof SessionType) {
        seedPlanned($user, Carbon::today()->subDays(60), $pastType);
    }

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current) !== null)->toBe($pairs);
})->with([
    'different types' => [SessionType::Long, false],
    'the same type' => [SessionType::Easy, true],
    'no plan for the past run' => [null, true],
]);

it('loads the planned sessions of the runs that could match alone, however long the history', function (int $otherRuns): void {
    $user = User::factory()->create();
    $shared = ['weather_temp_c' => 27, 'total_elevation_gain' => 20.0];
    foreach (range(1, $otherRuns) as $i) {
        seedRun($user, Carbon::today()->subDays(60 + $i), 3_000, 1_260, $shared);
        seedPlanned($user, Carbon::today()->subDays(60 + $i), SessionType::Easy);
    }
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, $shared);
    seedPlanned($user, Carbon::today()->subDays(60), SessionType::Easy);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, $shared);
    seedPlanned($user, Carbon::today(), SessionType::Easy);
    $loaded = 0;
    PlannedSession::retrieved(function () use (&$loaded): void {
        $loaded++;
    });

    expect(app(PastYouMatcher::class)->findMatch($current->activity, $current))->not->toBeNull()->and($loaded)->toBe(2);
})->with([2, 40]);

it('skips an older run that fails the rules for a newer one that passes', function (): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    seedRun($user, Carbon::today()->subDays(300), 10_000, 4_200, [...$temp, 'total_elevation_gain' => 300.0]);
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, [...$temp, 'total_elevation_gain' => 20.0]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, [...$temp, 'total_elevation_gain' => 20.0]);

    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['days_ago'])->toBe(60);
});

it('still finds a match behind more than fifty rejected runs', function (): void {
    $user = User::factory()->create();
    $temp = ['weather_temp_c' => 27];
    foreach (range(100, 150) as $daysAgo) {
        seedRun($user, Carbon::today()->subDays($daysAgo), 10_000, 4_200, [...$temp, 'total_elevation_gain' => 300.0]);
    }
    seedRun($user, Carbon::today()->subDays(60), 10_000, 4_200, [...$temp, 'total_elevation_gain' => 20.0]);
    $current = seedRun($user, Carbon::today(), 10_000, 4_200, [...$temp, 'total_elevation_gain' => 20.0]);

    $match = nonNull(app(PastYouMatcher::class)->findMatch($current->activity, $current));

    expect($match['days_ago'])->toBe(60);
});

function matcherRun(
    string $date,
    float $paceSecPerKm,
    float $distanceM = 10_000.0,
    ?float $hr = 155.0,
    ?float $elevationM = 50.0,
    int $activityId = 1,
    ?SessionType $plannedSessionType = null,
    ?int $weatherTempC = null,
): ComparableRun {
    return new ComparableRun(
        activityId: $activityId,
        startedAt: Carbon::parse($date),
        distanceM: $distanceM,
        elapsedTimeSec: (int) round($paceSecPerKm * $distanceM / 1000),
        paceSecPerKm: $paceSecPerKm,
        averageHeartrate: $hr,
        elevationGainM: $elevationM,
        ingestState: IngestState::Summary,
        plannedSessionType: $plannedSessionType,
        weatherTempC: $weatherTempC,
    );
}

it('scores a perfectly comparable pair at the top of the scale', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);
    $past = matcherRun('2025-06-15 06:00:00', 430.0);

    expect($matcher->similarity($current, $past))->toEqualWithDelta(1.0, 0.0001);
});

it('ranks two candidates that differ only in heart rate equally', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0, hr: 155.0);
    $sameHr = matcherRun('2025-06-15 06:00:00', 430.0, hr: 155.0, activityId: 10);
    $differentHr = matcherRun('2025-06-15 06:00:00', 430.0, hr: 180.0, activityId: 11);

    expect($matcher->similarity($current, $sameHr))
        ->toEqualWithDelta($matcher->similarity($current, $differentHr), 0.0001)
        ->and($matcher->bestMatch($current, [$sameHr, $differentHr])?->past->activityId)->toBe(10)
        ->and($matcher->bestMatch($current, [$differentHr, $sameHr])?->past->activityId)->toBe(11);
});

it('keeps candidates at the quality floor and excludes lower-quality candidates', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);
    $atFloor = matcherRun('2025-06-15 06:00:00', 430.0, 10_500.0, 155.0, 52.5, 10);
    $belowFloor = matcherRun('2025-06-15 18:00:00', 430.0, 10_500.0, 155.0, 52.5, 11);

    expect($matcher->similarity($current, $atFloor))->toEqualWithDelta(0.6, 0.0001)
        ->and($matcher->similarity($current, $belowFloor))->toBeLessThan(0.6)
        ->and($matcher->bestMatch($current, [$belowFloor, $atFloor])?->past->activityId)->toBe(10)
        ->and($matcher->bestMatch($current, [$belowFloor]))->toBeNull();
});

it('rejects pairs with different known planned session types but allows unknown intent', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0, plannedSessionType: SessionType::Tempo);
    $easy = matcherRun('2026-01-15 06:00:00', 430.0, plannedSessionType: SessionType::Easy);
    $unknown = matcherRun('2026-01-15 06:00:00', 430.0);

    expect($matcher->similarity($current, $easy))->toBeNull()
        ->and($matcher->similarity($current, $unknown))->not->toBeNull();
});

it('gates on temperature only when both readings are available', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0, weatherTempC: 28);
    $sameConditions = matcherRun('2026-01-15 06:00:00', 430.0, weatherTempC: 25);
    $hotter = matcherRun('2026-01-15 06:00:00', 430.0, weatherTempC: 24);
    $unknown = matcherRun('2026-01-15 06:00:00', 430.0);

    expect($matcher->similarity($current, $sameConditions))->not->toBeNull()
        ->and($matcher->similarity($current, $hotter))->toBeNull()
        ->and($matcher->similarity($current, $unknown))->not->toBeNull();
});

it('rejects a pairing that breaks a hard rule, reading only summary fields', function (ComparableRun $past): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);

    expect($matcher->similarity($current, $past))->toBeNull();
})->with([
    'too recent' => fn (): ComparableRun => matcherRun('2026-06-01 06:00:00', 420.0),
    'older than the ceiling' => fn (): ComparableRun => matcherRun('2025-05-01 06:00:00', 420.0),
    'different pace band' => fn (): ComparableRun => matcherRun('2026-01-15 06:00:00', 460.0),
    'too far off on distance' => fn (): ComparableRun => matcherRun('2026-01-15 06:00:00', 420.0, 10_501.0),
    'a hill run against a flat one' => fn (): ComparableRun => matcherRun('2026-01-15 06:00:00', 420.0, 10_000.0, 155.0, 220.0),
]);

it('scores a summary-state run with no heart rate or elevation', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0, 10_000.0, null, null);
    $past = matcherRun('2026-01-15 06:00:00', 430.0, 10_000.0, null, null);

    expect($matcher->similarity($current, $past))->toBeFloat()->toBeGreaterThan(0.0);
});

it('penalises a pairing run at a very different hour', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);
    $morning = matcherRun('2026-01-15 06:00:00', 420.0);
    $evening = matcherRun('2026-01-15 18:00:00', 420.0);

    expect($matcher->similarity($current, $morning))
        ->toBeGreaterThan(nonNull($matcher->similarity($current, $evening)));
});

it('treats midnight as a wrap-around rather than a twelve-hour gap', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 23:30:00', 420.0);
    $nearby = matcherRun('2026-01-15 00:30:00', 420.0);
    $distant = matcherRun('2026-01-15 11:30:00', 420.0);

    expect($matcher->similarity($current, $nearby))
        ->toBeGreaterThan(nonNull($matcher->similarity($current, $distant)));
});

it('prefers a pairing from the same season', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);
    $sameSeason = matcherRun('2025-07-15 06:00:00', 420.0);
    $offSeason = matcherRun('2025-12-15 06:00:00', 420.0);

    expect($matcher->similarity($current, $sameSeason))
        ->toBeGreaterThan(nonNull($matcher->similarity($current, $offSeason)));
});

it('picks the most comparable candidate, not the nearest in time', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);
    $comparison = nonNull($matcher->bestMatch($current, [
        matcherRun('2026-05-01 18:00:00', 420.0, 10_450.0, 155.0, 50.0, 11),
        matcherRun('2025-07-10 06:00:00', 430.0, 10_000.0, 155.0, 50.0, 12),
    ]));

    expect($comparison->past->activityId)->toBe(12)
        ->and($comparison->paceDeltaSec)->toBe(10.0);
});

it('breaks a tie towards the older run', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);
    $comparison = nonNull($matcher->bestMatch($current, [
        matcherRun('2026-04-15 06:00:00', 420.0, 10_000.0, 155.0, 50.0, 21),
        matcherRun('2025-08-15 06:00:00', 420.0, 10_000.0, 155.0, 50.0, 22),
    ]));

    expect($comparison->past->activityId)->toBe(22);
});

it('finds no best match when nothing qualifies', function (): void {
    $matcher = new PastYouMatcher();
    $current = matcherRun('2026-06-15 06:00:00', 420.0);

    expect($matcher->bestMatch($current, [matcherRun('2026-06-10 06:00:00', 420.0)]))->toBeNull()
        ->and($matcher->bestMatch($current, []))->toBeNull();
});
