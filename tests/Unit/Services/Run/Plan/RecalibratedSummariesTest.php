<?php

declare(strict_types=1);

use App\Enums\IngestState;
use App\Models\Activity;
use App\Models\PlannedSession;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Ingest\ActivityPipeline;
use App\Services\Run\Metrics\HeartRateZones;
use App\Services\Run\Plan\PlanRecalibrationService;
use App\Services\Run\Plan\RecalibratedSummaries;
use App\Services\Run\Ingest\StreamAnalysis;
use App\Services\Run\Ingest\SummaryIngest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-22 08:00:00');
    Queue::fake();
});
afterEach(fn () => Carbon::setTestNow());

/** @return array<int, array<string, mixed>> every stored column of the athlete's runs, save the time they were written */
function storedDetails(User $user): array
{
    return DB::table('activity_details')->whereIn('activity_id', Activity::query()->where('user_id', $user->id)->select('id'))
        ->orderBy('activity_id')->get()
        ->mapWithKeys(static fn (stdClass $row): array => [$row->activity_id => Arr::except((array) $row, ['updated_at'])])
        ->all();
}

function recalibrationStep(User $user): bool
{
    return app(PlanRecalibrationService::class)->advance($user->refresh(), 150);
}

function finishRecalibration(User $user): int
{
    $steps = 1;
    while (recalibrationStep($user)) {
        $steps++;
        expect($steps)->toBeLessThan(10);
    }

    return $steps;
}

/** @return array<int, array<string, mixed>> what recomputing each run on its own, then rolling back, leaves */
function recomputedOneByOne(User $user): array
{
    DB::beginTransaction();
    foreach (Activity::query()->where('user_id', $user->id)->get() as $activity) {
        app(ActivityPipeline::class)->recomputeSummary($activity, rebuildAggregates: false);
    }
    $details = storedDetails($user);
    DB::rollBack();

    return $details;
}

it('ends with every stored column as recomputing each run on its own leaves it', function (): void {
    $user = athleteWithStoredRuns(30);
    $expected = recomputedOneByOne($user);
    expect($expected)->not->toBe(storedDetails($user))
        ->and(array_column($expected, 'record_times'))->each->toBeString()->toContain('"best_5min"')->toMatch('/"1km":\d+\.\d{5,}/');

    $steps = finishRecalibration($user);

    expect($steps)->toBe(3)
        ->and(storedDetails($user))->toBe($expected)
        ->and(WeeklySnapshot::query()->where('user_id', $user->id)->exists())->toBeTrue()
        ->and(PlannedSession::query()->where('user_id', $user->id)->exists())->toBeTrue()
        ->and($user->refresh()->plan_recalibration_completed_at)->not->toBeNull()
        ->and(DB::table('recalibrated_summaries')->exists())->toBeFalse();
});

it('changes no run, week or plan until every run is worked out', function (): void {
    $user = athleteWithStoredRuns(30);
    $before = storedDetails($user);

    recalibrationStep($user);
    recalibrationStep($user);

    expect(DB::table('recalibrated_summaries')->count())->toBe(30)
        ->and(storedDetails($user))->toBe($before)
        ->and(WeeklySnapshot::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(PlannedSession::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($user->refresh()->plan_recalibration_completed_at)->toBeNull();
});

it('leaves the history alone when a step fails, and a retry finishes with the same result', function (): void {
    $user = athleteWithStoredRuns(30);
    $before = storedDetails($user);
    $expected = recomputedOneByOne($user);
    recalibrationStep($user);

    $analysis = Mockery::mock(StreamAnalysis::class);
    $analysis->shouldReceive('compute')->andThrow(new LogicException('unreadable stream'));
    app()->instance(StreamAnalysis::class, $analysis);
    expect(fn (): bool => recalibrationStep($user))->toThrow(LogicException::class)
        ->and(storedDetails($user))->toBe($before)
        ->and(DB::table('recalibrated_summaries')->count())->toBe(25);

    app()->forgetInstance(StreamAnalysis::class);
    finishRecalibration($user);

    expect(storedDetails($user))->toBe($expected);
});

it('ends the same when the finished recalibration runs again', function (): void {
    $user = athleteWithStoredRuns(3);
    finishRecalibration($user);
    $first = storedDetails($user);

    finishRecalibration($user);

    expect(storedDetails($user))->toBe($first);
});

it('never mixes two sets of zones when they change halfway', function (): void {
    $user = athleteWithStoredRuns(30);
    recalibrationStep($user);

    nonNull($user->runnerProfile)->update(['hr_zones' => HeartRateZones::derive(175, 45)]);
    $expected = recomputedOneByOne($user->refresh());
    finishRecalibration($user);

    expect(storedDetails($user))->toBe($expected);
});

it('keeps a run synced again halfway on its new streams', function (): void {
    $user = athleteWithStoredRuns(3);
    recalibrationStep($user);
    $activity = Activity::query()->where('user_id', $user->id)->firstOrFail();
    nonNull($activity->stream)->update(steadyStream(1_800, 150));
    RecalibratedSummaries::forget($activity->id);
    $expected = recomputedOneByOne($user);

    finishRecalibration($user);

    expect(storedDetails($user))->toBe($expected);
});

it('works a run out again when a summary sync corrects its distance halfway', function (): void {
    $user = athleteWithStoredRuns(1);
    $activity = Activity::query()->where('user_id', $user->id)->firstOrFail();
    $activity->update(['ingest_state' => IngestState::Summary]);
    recalibrationStep($user);

    app(SummaryIngest::class)->store($user->id, [['id' => $activity->strava_external_id, 'distance' => 900, 'start_date_local' => '2026-09-21T06:00:00Z']]);
    $expected = recomputedOneByOne($user);
    finishRecalibration($user);

    expect(storedDetails($user))->toBe($expected)
        ->and(json_encode($expected[$activity->id]))->not->toContain('1km');
});

it('ignores what an abandoned recalibration left behind', function (): void {
    $user = athleteWithStoredRuns(3);
    $expected = recomputedOneByOne($user);
    recalibrationStep($user);
    DB::table('recalibrated_summaries')->update(['stream_summary' => json_encode(['stale' => true])]);

    Carbon::setTestNow('2026-09-22 09:00:00');
    $user->refresh()->forceFill(['plan_recalibration_started_at' => Carbon::now()])->saveQuietly();
    finishRecalibration($user);

    expect(storedDetails($user))->toBe($expected);
});

it('lists the runs of a foreground recalibration once, so one deleted meanwhile cannot hold it open', function (): void {
    $user = athleteWithStoredRuns(3);
    $deleted = Activity::query()->where('user_id', $user->id)->firstOrFail();
    $listings = 0;
    DB::listen(static function (QueryExecuted $query) use ($deleted, &$listings): void {
        if (str_contains($query->sql, 'left join `recalibrated_summaries`') && ++$listings === 1) {
            $deleted->delete();
        }
    });

    $result = app(PlanRecalibrationService::class)->recalibrate($user);

    expect($result['activities'])->toBe(2)
        ->and($listings)->toBe(1)
        ->and(DB::table('recalibrated_summaries')->exists())->toBeFalse();
});

it('locks the runs it checks before settling, so none is stored again in between', function (): void {
    $user = athleteWithStoredRuns(1);
    recalibrationStep($user);
    $checks = [];
    DB::listen(static function (QueryExecuted $query) use (&$checks): void {
        if (str_starts_with($query->sql, 'select exists') && str_contains($query->sql, 'recalibrated_summaries')) {
            $checks[] = str_contains($query->sql, 'for update');
        }
    });

    expect(recalibrationStep($user))->toBeFalse()
        ->and($checks)->toBe([true]);
});

it('leaves a run with an empty stream as it is, and still finishes', function (): void {
    $user = athleteWithStoredRuns(1);
    $activity = Activity::query()->where('user_id', $user->id)->firstOrFail();
    nonNull($activity->stream)->update(['data' => []]);
    DB::table('activity_details')->where('activity_id', $activity->id)->update(['record_times' => '{"1km":344.8275862068966}']);
    $before = storedDetails($user);

    finishRecalibration($user);

    expect(storedDetails($user))->toBe($before);
});

it('keeps the record times of a run without streams, whenever they were stored', function (): void {
    $user = athleteWithStoredRuns(2);
    [$streamless, $empty] = Activity::query()->where('user_id', $user->id)->orderBy('id')->get()->all();
    nonNull($streamless->stream)->delete();
    nonNull($empty->stream)->update(['data' => []]);
    $times = '{"1km":344.8275862068966}';
    DB::table('activity_details')->where('activity_id', $streamless->id)->update(['record_times' => $times]);
    DB::table('activity_details')->where('activity_id', $empty->id)->update(['record_times' => null]);

    recalibrationStep($user);
    DB::table('activity_details')->where('activity_id', $empty->id)->update(['record_times' => $times]);
    finishRecalibration($user);

    expect(array_column(storedDetails($user), 'record_times'))->toBe([$times, $times]);
});
