<?php

declare(strict_types=1);

use App\Actions\AI\SettleEarlyNarrationAction;
use App\Actions\Run\DeleteIngestedRunAction;
use App\Actions\Run\Metrics\ResolveHardEffortsAction;
use App\Enums\PrCategory;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\StravaConnection;
use App\Models\User;
use App\Services\Run\Ingest\ActivityPipeline;
use App\Services\Run\Metrics\PaceFormatter;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Metrics\RunDistanceTimes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Bus::fake();
});

function hardEffortRun(User $user, string $date, float $meters, int $secPerKm, ?int $workoutType = 0, bool $splits = true): Activity
{
    $rows = [];
    for ($km = 1; $km <= (int) floor($meters / 1000); $km++) {
        $rows[] = ['km' => $km, 'pace' => PaceFormatter::format((float) $secPerKm), 'elapsed_sec' => $secPerKm, 'distance_m' => 1000];
    }
    $seconds = (int) round($meters / 1000 * $secPerKm);
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $date.' 06:00:00', 'distance' => $meters, 'elapsed_time' => $seconds, 'moving_time' => $seconds,
        'workout_type' => $workoutType, 'stream_summary' => $splits ? ['per_km' => $rows] : null,
    ]);

    return $activity;
}

/**
 * @param  array{efforts: list<array{activity_id: int, date: Carbon, distance_m: float, time_sec: float, basis: string}>, runs: list<array{activity_id: int, date: Carbon, distance_m: float, time_sec: float}>}  $resolved
 * @return array{efforts: list<array{activity_id: int, date: string, distance_m: float, time_sec: float, basis: string}>, runs: list<array{activity_id: int, date: string, distance_m: float, time_sec: float}>}
 */
function hardEffortsWithIsoDates(array $resolved): array
{
    return array_map(
        static fn (array $rows): array => array_map(static fn (array $row): array => [...$row, 'date' => $row['date']->toIso8601String()], $rows),
        $resolved,
    );
}

/** @return array{efforts: list<array{activity_id: int, date: Carbon, distance_m: float, time_sec: float, basis: string}>, runs: list<array{activity_id: int, date: Carbon, distance_m: float, time_sec: float}>} */
function freshHardEfforts(User $user): array
{
    app(PersonalRecords::class)->storeWholeRunRecords($user);

    return new ResolveHardEffortsAction()($user->id);
}

/**
 * The scan this action replaced: every analyzed run's split summary, read in date order on each call.
 *
 * @return array{efforts: list<array{activity_id: int, date: Carbon, distance_m: float, time_sec: float, basis: string}>, runs: list<array{activity_id: int, date: Carbon, distance_m: float, time_sec: float}>}
 */
function scannedHardEfforts(User $user): array
{
    $details = Activity::analyzedJoinConstraint(
        ActivityDetail::query()->join('activities', 'activities.id', '=', 'activity_details.activity_id'),
    )
        ->where('activities.user_id', $user->id)
        ->whereNotNull('activity_details.start_date_local')
        ->orderBy('activity_details.start_date_local')
        ->orderBy('activity_details.activity_id')
        ->select('activity_details.*')
        ->get();

    $best = [];
    $efforts = [];
    $runs = [];
    foreach ($details as $detail) {
        $distance = (float) ($detail->distance ?? 0);
        $time = (float) ($detail->elapsed_time ?? $detail->moving_time ?? 0);
        $date = nonNull($detail->start_date_local);

        $recordEffort = null;
        foreach (RunDistanceTimes::forDetail($detail) as $category => $value) {
            if (isset($best[$category]) && $value >= $best[$category]) {
                continue;
            }
            $best[$category] = $value;
            $categoryMeters = (float) PrCategory::from($category)->distanceMeters();
            if ($categoryMeters >= ResolveHardEffortsAction::MIN_METERS
                && abs($distance - $categoryMeters) / $categoryMeters <= ResolveHardEffortsAction::WHOLE_RUN_TOLERANCE) {
                $recordEffort = ['distance_m' => $categoryMeters, 'time_sec' => $value, 'basis' => $category];
            }
        }

        if ($distance < ResolveHardEffortsAction::MIN_METERS || $time <= 0) {
            continue;
        }

        if ($recordEffort === null) {
            $runs[] = ['activity_id' => $detail->activity_id, 'date' => $date, 'distance_m' => $distance, 'time_sec' => $time];
        } else {
            $efforts[] = ['activity_id' => $detail->activity_id, 'date' => $date, ...$recordEffort, 'run_distance_m' => $distance];
        }
    }

    return ['efforts' => $efforts, 'runs' => $runs];
}

/** @return array{record5k: Activity, long: Activity, record10k: Activity, later10k: Activity, later5k: Activity} */
function hardEffortHistory(User $user): array
{
    $history = [
        'record5k' => hardEffortRun($user, '2026-03-01', 5_100, 330),
        'long' => hardEffortRun($user, '2026-03-10', 12_000, 300),
        'record10k' => hardEffortRun($user, '2026-04-01', 10_050, 295),
        'later10k' => hardEffortRun($user, '2026-07-01', 10_000, 298),
        'later5k' => hardEffortRun($user, '2026-05-10', 5_000, 290),
    ];
    hardEffortRun($user, '2026-03-20', 5_000, 310);
    hardEffortRun($user, '2026-04-15', 8_000, 330, 1, false);
    hardEffortRun($user, '2026-05-01', 2_000, 280);
    hardEffortRun($user, '2026-06-01', 21_100, 320);

    return $history;
}

/** @return list<int> */
function hardEffortIds(User $user): array
{
    return array_column(new ResolveHardEffortsAction()($user->id)['efforts'], 'activity_id');
}

function ingestOlderRun(User $user, string $date, int $secPerKm): Activity
{
    $activity = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 4242]);
    StravaConnection::factory()->for($user)->create(['access_token' => 'tok', 'token_expires_at' => Carbon::now()->addHours(2)]);
    Http::fake([
        'strava.com/api/v3/activities/4242' => Http::response([
            'name' => 'Backdated 5K', 'start_date_local' => $date.' 06:00:00',
            'distance' => 5_000, 'moving_time' => 5 * $secPerKm, 'elapsed_time' => 5 * $secPerKm,
            'splits_metric' => array_map(static fn (int $km): array => [
                'split' => $km, 'distance' => 1000, 'moving_time' => $secPerKm, 'elapsed_time' => $secPerKm,
            ], range(1, 5)),
        ]),
        'strava.com/api/v3/activities/4242/streams*' => Http::response(['time' => ['data' => [0, 60, 120]]]),
    ]);

    app(ActivityPipeline::class)->ingest($activity);

    return $activity;
}

it('keeps a whole-run record at its record distance and a Race-tagged run without one as a run', function (): void {
    $user = User::factory()->create();
    $race = hardEffortRun($user, '2026-09-01', 8_000, 330, 1, false);
    $record = hardEffortRun($user, '2026-09-10', 5_200, 300);

    $resolved = freshHardEfforts($user);
    $efforts = $resolved['efforts'];

    expect($efforts)->toHaveCount(1)
        ->and(array_column($resolved['runs'], 'activity_id'))->toBe([$race->id])
        ->and($efforts[0])->toMatchArray(['activity_id' => $record->id, 'distance_m' => 5_000.0, 'time_sec' => 1_500.0, 'basis' => '5km', 'run_distance_m' => 5_200.0]);
});

it('judges a record against every earlier run, embedded segments included', function (): void {
    $user = User::factory()->create();
    $long = hardEffortRun($user, '2026-09-01', 12_000, 290);
    $five = hardEffortRun($user, '2026-09-10', 5_000, 300);

    $resolved = freshHardEfforts($user);

    expect($resolved['efforts'])->toBe([])
        ->and(array_column($resolved['runs'], 'activity_id'))->toBe([$long->id, $five->id]);
});

it('keeps runs under 3 km out of both lists', function (): void {
    $user = User::factory()->create();
    hardEffortRun($user, '2026-09-01', 2_000, 280, 1);

    expect(freshHardEfforts($user))->toBe(['efforts' => [], 'runs' => []]);
});

it('reads once per request until forgotten', function (): void {
    $user = User::factory()->create();
    $action = new ResolveHardEffortsAction();
    $action($user->id);
    hardEffortRun($user, '2026-09-01', 5_000, 330);
    app(PersonalRecords::class)->storeWholeRunRecords($user);

    expect($action($user->id)['efforts'])->toBe([]);

    $action->forget($user->id);

    expect($action($user->id)['efforts'])->toHaveCount(1);
});

it('reads one query and no split summary', function (): void {
    $user = User::factory()->create();
    hardEffortRun($user, '2026-09-01', 8_000, 330);
    $record = hardEffortRun($user, '2026-09-10', 5_200, 300);
    app(PersonalRecords::class)->storeWholeRunRecords($user);

    DB::enableQueryLog();
    $resolved = new ResolveHardEffortsAction()($user->id);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(DB::getQueryLog()[0]['query'])->not->toContain('stream_summary')
        ->and(array_column($resolved['efforts'], 'activity_id'))->toBe([$record->id])
        ->and($resolved['runs'])->toHaveCount(1);
});

it('never mixes one athlete\'s runs into another\'s', function (): void {
    $runner = User::factory()->create();
    $other = User::factory()->create();
    $record = hardEffortRun($runner, '2026-09-10', 5_000, 300);
    $race = hardEffortRun($other, '2026-09-01', 8_000, 330, 1, false);

    freshHardEfforts($runner);
    $resolved = freshHardEfforts($other);

    expect($resolved['efforts'])->toBe([])
        ->and(array_column($resolved['runs'], 'activity_id'))->toBe([$race->id])
        ->and(array_column(freshHardEfforts($runner)['efforts'], 'activity_id'))->toBe([$record->id]);
});

it('names at most one whole-run distance for any run length, so a stored record time needs no category', function (): void {
    foreach (range(2_000, 50_000, 25) as $meters) {
        $covering = array_filter(
            PrCategory::distances(),
            static fn (PrCategory $category): bool => $category->distanceMeters() >= ResolveHardEffortsAction::MIN_METERS
                && abs($meters - $category->distanceMeters()) / $category->distanceMeters() <= ResolveHardEffortsAction::WHOLE_RUN_TOLERANCE,
        );

        expect(ResolveHardEffortsAction::wholeRunCategory((float) $meters))->toBe(array_first($covering));
    }
});

it('matches the old scan once the record times are stored', function (): void {
    $user = User::factory()->create();
    $history = hardEffortHistory($user);

    app(PersonalRecords::class)->storeWholeRunRecords($user);

    expect(hardEffortIds($user))->toContain($history['record5k']->id, $history['record10k']->id, $history['later5k']->id)
        ->and(hardEffortIds($user))->not->toContain($history['long']->id, $history['later10k']->id)
        ->and(hardEffortsWithIsoDates(new ResolveHardEffortsAction()($user->id)))->toBe(hardEffortsWithIsoDates(scannedHardEfforts($user)));
});

it('matches the old scan after a deleted record hands its title to a later run', function (): void {
    $user = User::factory()->create();
    $history = hardEffortHistory($user);
    app(PersonalRecords::class)->rebuildForUser($user);

    app(DeleteIngestedRunAction::class)($history['record10k']);

    expect(hardEffortIds($user))->toContain($history['later10k']->id)
        ->and(hardEffortsWithIsoDates(new ResolveHardEffortsAction()($user->id)))->toBe(hardEffortsWithIsoDates(scannedHardEfforts($user)));
});

it('matches the old scan after a late-ingested older run takes the records of later ones', function (): void {
    $this->mock(SettleEarlyNarrationAction::class)->shouldReceive('__invoke');
    $user = User::factory()->create();
    $history = hardEffortHistory($user);
    app(PersonalRecords::class)->rebuildForUser($user);

    $older = ingestOlderRun($user, '2026-02-01', 280);

    expect(hardEffortIds($user))->toContain($older->id)
        ->and(hardEffortIds($user))->not->toContain($history['record5k']->id, $history['later5k']->id)
        ->and(hardEffortsWithIsoDates(new ResolveHardEffortsAction()($user->id)))->toBe(hardEffortsWithIsoDates(scannedHardEfforts($user)));
});
