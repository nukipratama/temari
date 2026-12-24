<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('forUser scopes to details whose activity belongs to the user', function (): void {
    $user = User::factory()->create();
    Activity::factory()->count(3)->for($user)->create();
    $mine = ActivityDetail::factory()->for(Activity::factory()->for($user))->create();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->stub())->create();
    ActivityDetail::factory()->create(); // another user
    $details = ActivityDetail::query()->forUser($user->id)->get();

    expect($details->pluck('id')->all())->toBe([$mine->id])
        ->and($details->first()?->activity_id)->toBe($mine->activity_id);
});

it('forUser keeps the columns a caller asks for', function (): void {
    $user = User::factory()->create();
    $detail = ActivityDetail::factory()->for(Activity::factory()->for($user))->create(['distance' => 5000]);

    $row = ActivityDetail::query()->forUser($user->id)->get(['distance'])->sole();
    $dates = ActivityDetail::query()->forUser($user->id)->toBase()->pluck('start_date_local');

    expect(array_keys($row->getAttributes()))->toBe(['distance'])
        ->and($dates->all())->toBe([nonNull($detail->start_date_local)->format('Y-m-d H:i:s')])
        ->and(ActivityDetail::query()->forUser($user->id)->count())->toBe(1)
        ->and(ActivityDetail::query()->forUser($user->id)->toSql())->toStartWith('select `activity_details`.*');
});

it('forUser uses an analyzed activities join', function (): void {
    $sql = ActivityDetail::query()->forUser(1)->toSql();

    expect($sql)->toContain('inner join `activities`')
        ->and($sql)->toContain('`activities`.`user_id` = ?')
        ->and($sql)->toContain('`activities`.`analyzed_at` is not null')
        ->and($sql)->not->toContain('exists');
});

it('casts numeric, boolean, datetime, and json columns', function (): void {
    $detail = ActivityDetail::factory()->make([
        'activity_id' => 1,
        'start_date_local' => '2026-04-26 16:20:08',
        'distance' => '10001.23',
        'moving_time' => '3600',
        'elapsed_time' => '3600',
        'has_heartrate' => 1,
        'weather_rain_detected' => 0,
        'weather_temp_c' => '30',
        'splits_metric' => ['a', 'b'],
        'stream_summary' => ['avg_pace' => '6:00'],
    ]);

    expect($detail->start_date_local)->toBeInstanceOf(Carbon::class)
        ->and($detail->start_date_local?->toDateTimeString())->toBe('2026-04-26 16:20:08')
        ->and($detail->distance)->toBeFloat()->toEqualWithDelta(10001.23, 0.01)
        ->and($detail->moving_time)->toBe(3600)
        ->and($detail->has_heartrate)->toBeTrue()
        ->and($detail->weather_rain_detected)->toBeFalse()
        ->and($detail->weather_temp_c)->toBe(30)
        ->and($detail->splits_metric)->toBe(['a', 'b'])
        ->and($detail->stream_summary)->toBe(['avg_pace' => '6:00']);
});

it('serializes start_date_local as the verbatim wall-clock, not a UTC-shifted instant', function (): void {
    // start_date_local is Strava's location wall-clock; the frontend's naive
    // parsers expect it back unshifted. The default datetime cast would convert
    // the app-tz (Asia/Jakarta) value to its UTC instant (06:20 -> 23:20 prev day).
    $detail = new ActivityDetail(['start_date_local' => '2026-01-01 06:20:30']);

    expect(data_get($detail->toArray(), 'start_date_local'))->toBe('2026-01-01T06:20:30');
});

it('belongs to one activity', function (): void {
    $activity = Activity::factory()->create();
    $detail = ActivityDetail::factory()->for($activity)->create();

    expect($detail->activity)->toBeInstanceOf(Activity::class)
        ->and($detail->activity->is($activity))->toBeTrue();
});

it('enforces one detail per activity', function (): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->for($activity)->create();

    expect(fn () => ActivityDetail::factory()->for($activity)->create())
        ->toThrow(UniqueConstraintViolationException::class);
});

it('cascades deletion from activity', function (): void {
    $detail = ActivityDetail::factory()->create();
    $activityId = $detail->activity_id;

    Activity::query()->whereKey($activityId)->delete();

    expect(ActivityDetail::query()->find($detail->id))->toBeNull();
});

/**
 * Every duration the athlete is shown is elapsed time, so the pace beside it
 * has to be computed on the same clock. Moving-time pace is the industry
 * convention, but a screen that pairs an elapsed duration with a moving pace
 * is quoting two different runs.
 */
it('paceSecPerKm computes pace on elapsed time and returns null for a zero-distance run', function (): void {
    $normal = ActivityDetail::factory()->make(['activity_id' => 1, 'distance' => 5000.0, 'moving_time' => 1200, 'elapsed_time' => 1500]);
    $zeroDistance = ActivityDetail::factory()->make(['activity_id' => 1, 'distance' => 0.0, 'elapsed_time' => 1500]);

    expect($normal->paceSecPerKm())->toBe(300.0)
        ->and($zeroDistance->paceSecPerKm())->toBeNull();
});

it('ranHot is true from the NWS heat index Extreme Caution band, humidity included', function (?int $tempC, ?int $humidity, bool $expected): void {
    $detail = ActivityDetail::factory()->make(['activity_id' => 1, 'weather_temp_c' => $tempC, 'weather_humidity_pct' => $humidity]);

    expect($detail->ranHot())->toBe($expected);
})->with([
    'humid 30 °C feels past 90 °F' => [30, 70, true],
    'dry 31 °C stays under 90 °F' => [31, 30, false],
    'a humid tropical morning' => [26, 90, false],
    'no reading' => [null, null, false],
    'temperature without humidity' => [33, null, false],
]);

it('laps falls back to an empty array when the column is null', function (): void {
    $withLaps = ActivityDetail::factory()->make(['activity_id' => 1, 'laps' => [['lap_index' => 1]]]);
    $withoutLaps = ActivityDetail::factory()->make(['activity_id' => 1, 'laps' => null]);

    expect($withLaps->laps())->toBe([['lap_index' => 1]])
        ->and($withoutLaps->laps())->toBe([]);
});

it('streamSummary falls back to an empty array when stream_summary is null', function (): void {
    $withSummary = ActivityDetail::factory()->make(['activity_id' => 1, 'stream_summary' => ['decoupling_pct' => 5.5]]);
    $withoutSummary = ActivityDetail::factory()->make(['activity_id' => 1, 'stream_summary' => null]);

    expect($withSummary->streamSummary())->toBe(['decoupling_pct' => 5.5])
        ->and($withoutSummary->streamSummary())->toBe([]);
});

it('startedOn matches the whole local day and nothing outside it', function (string|Carbon $day): void {
    $user = User::factory()->create();
    $at = fn (string $start): int => ActivityDetail::factory()->for(Activity::factory()->for($user))->create(['start_date_local' => $start])->id;
    $at('2026-05-23 23:59:59');
    $first = $at('2026-05-24 00:00:00');
    $noon = $at('2026-05-24 12:00:00');
    $last = $at('2026-05-24 23:59:59');
    $at('2026-05-25 00:00:00');

    expect(ActivityDetail::query()->startedOn($day)->orderBy('id')->pluck('id')->all())->toBe([$first, $noon, $last]);
})->with([
    'a date string' => '2026-05-24',
    'a Carbon with a time of day' => fn () => Carbon::parse('2026-05-24 15:30:00'),
]);

it('keeps its category times in step with the distance and splits they come from', function (): void {
    $split = static fn (int $sec): array => ['per_km' => [['km' => 1, 'pace' => '5:00', 'elapsed_sec' => $sec, 'distance_m' => 1000]]];
    $detail = ActivityDetail::factory()->create(['distance' => 1000, 'stream_summary' => $split(300)]);
    expect($detail->refresh()->record_times)->toEqual(['1km' => 300.0]);

    $detail->update(['stream_summary' => $split(280)]);
    expect($detail->refresh()->record_times)->toEqual(['1km' => 280.0]);

    $detail->update(['distance' => 900]);
    expect($detail->refresh()->record_times)->toBe([]);
});
