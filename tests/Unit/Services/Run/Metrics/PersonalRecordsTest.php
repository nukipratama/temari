<?php

declare(strict_types=1);

use App\Enums\Mood;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\RunCard;
use App\Models\StoryLine;
use App\Models\AI\Analysis;
use App\Models\FitnessAnchor;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordStep;
use App\Models\User;
use App\Services\Run\Metrics\PaceFormatter;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Metrics\RunDistanceTimes;
use Illuminate\Support\Carbon;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Sleep;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Events\QueryExecuted;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Bus::fake();
});

function personalRecords(): PersonalRecords
{
    return app(PersonalRecords::class);
}

/**
 * `stream_summary.per_km` rows as KmSplitBuilder writes them.
 *
 * @return list<array{km: int, pace: string, elapsed_sec: int, distance_m: int}>
 */
function evenPerKm(int $count, int $elapsedSec): array
{
    $rows = [];
    for ($km = 1; $km <= $count; $km++) {
        $rows[] = [
            'km' => $km,
            'pace' => PaceFormatter::format((float) $elapsedSec),
            'elapsed_sec' => $elapsedSec,
            'distance_m' => 1000,
        ];
    }

    return $rows;
}
it('inserts a fresh distance PR when none exists', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => ['per_km' => evenPerKm(5, 380)],
    ]);

    $broken = personalRecords()->detectAndStore($activity, $detail);

    expect($broken)->toContain('5km')
        ->and(PersonalRecord::query()->where([
            'user_id' => $user->id,
            'category' => '5km',
        ])->first())->not->toBeNull()
        ->and(FitnessAnchor::query()->where('user_id', $user->id)->value('source_activity_id'))->toBe($activity->id);
});

it('lifts the guide by at most one VDOT when a faster run overwrites the only PR after the anchor', function (): void {
    $user = User::factory()->create();
    Carbon::setTestNow('2026-06-01 09:00:00');
    $oldActivity = Activity::factory()->for($user)->create();
    $oldDetail = ActivityDetail::factory()->for($oldActivity)->create([
        'distance' => 5000,
        'start_date_local' => '2026-06-01 07:00:00',
        'stream_summary' => ['per_km' => evenPerKm(5, 360)],
    ]);
    personalRecords()->detectAndStore($oldActivity, $oldDetail);
    $estimator = app(VdotEstimator::class);
    $before = nonNull($estimator->estimate($user));

    Carbon::setTestNow('2026-09-01 09:00:00');
    $newActivity = Activity::factory()->for($user)->create();
    $newDetail = ActivityDetail::factory()->for($newActivity)->create([
        'distance' => 5000,
        'start_date_local' => '2026-09-01 07:00:00',
        'stream_summary' => ['per_km' => evenPerKm(5, 300)],
    ]);
    personalRecords()->detectAndStore($newActivity, $newDetail);
    $after = nonNull($estimator->estimate($user));
    Carbon::setTestNow();

    expect(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->value('activity_id'))
        ->toBe($newActivity->id)
        ->and($after['vdot'])->toBe(round($before['vdot'] + VdotEstimator::RISE_CAP_VDOT_PER_WEEK, 1));
});

it('drops the estimate at once when its source activity is deleted', function (): void {
    $user = User::factory()->create();
    $fastActivity = Activity::factory()->for($user)->create();
    $fastDetail = ActivityDetail::factory()->for($fastActivity)->create([
        'distance' => 5000,
        'start_date_local' => now()->subWeeks(4),
        'stream_summary' => ['per_km' => evenPerKm(5, 300)],
    ]);
    personalRecords()->detectAndStore($fastActivity, $fastDetail);
    $fastVdot = nonNull(app(VdotEstimator::class)->estimate($user))['vdot'];

    $survivingActivity = Activity::factory()->for($user)->create();
    $survivingDetail = ActivityDetail::factory()->for($survivingActivity)->create([
        'distance' => 5000,
        'start_date_local' => now()->subWeeks(5),
        'stream_summary' => ['per_km' => evenPerKm(5, 420)],
    ]);
    personalRecords()->detectAndStore($survivingActivity, $survivingDetail);

    $fastActivity->delete();
    personalRecords()->rebuildForUser($user);

    $estimate = nonNull(app(VdotEstimator::class)->estimate($user));
    expect(data_get($estimate, 'source_activity_id'))->toBe($survivingActivity->id)
        ->and($estimate['vdot'])->toBeLessThan($fastVdot);
});

it('lowers the estimate when a corrected source activity is rebuilt', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'start_date_local' => now()->subWeeks(2),
        'stream_summary' => ['per_km' => evenPerKm(5, 300)],
    ]);
    personalRecords()->detectAndStore($activity, $detail);
    $fastVdot = nonNull(app(VdotEstimator::class)->estimate($user))['vdot'];

    $detail->update(['stream_summary' => ['per_km' => evenPerKm(5, 420)]]);
    personalRecords()->rebuildForUser($user);

    $estimate = nonNull(app(VdotEstimator::class)->estimate($user));
    expect(data_get($estimate, 'source_value_sec'))->toBe(2100.0)
        ->and($estimate['vdot'])->toBeLessThan($fastVdot);
});

it('drops a quality source after its activity is deleted', function (): void {
    $user = User::factory()->create();
    $half = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($half)->create([
        'distance' => 21_200,
        'start_date_local' => now()->subWeeks(14),
        'stream_summary' => ['per_km' => evenPerKm(21, 420), 'partial_split' => ['distance_m' => 200, 'pace' => '7:00']],
    ]);
    $fiveK = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($fiveK)->create([
        'distance' => 12_000,
        'elapsed_time' => 5_875,
        'start_date_local' => now()->subWeeks(3),
        'stream_summary' => ['per_km' => [...evenPerKm(5, 335), ...evenPerKm(7, 600)]],
    ]);
    personalRecords()->rebuildForUser($user);
    $estimator = app(VdotEstimator::class);
    $before = nonNull($estimator->estimate($user));

    $fiveK->delete();
    personalRecords()->rebuildForUser($user);
    $after = nonNull($estimator->estimate($user));

    expect($before['quality_vdot'])->toBeGreaterThan($before['vdot'])
        ->and($after['quality_vdot'])->toBe($after['vdot'])
        ->and($after['quality_source'])->toBeNull();
});

it('reaches a target that lands inside the trailing sub-km leftover', function (): void {
    // 21 full kms only cover 21 000 m, so the half-marathon's last 97.5 m sits
    // in the partial row. Without it the PR would silently never be detected.
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 21_200,
        'stream_summary' => [
            'per_km' => evenPerKm(21, 360),
            'partial_split' => ['distance_m' => 200, 'pace' => '6:00'],
        ],
    ]);

    $broken = personalRecords()->detectAndStore($activity, $detail);

    expect($broken)->toContain('half_marathon')
        ->and(PersonalRecord::query()->where('user_id', $user->id)->where('category', 'half_marathon')->value('value_sec'))
        ->toEqualWithDelta(7_595.1, 0.1);
});

it('does not break a PR when the new time is slower', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create([
        'category' => '5km',
        'value_sec' => 1500.0,
    ]);

    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => ['per_km' => evenPerKm(5, 360)],
    ]);

    $broken = personalRecords()->detectAndStore($activity, $detail);

    expect($broken)->not->toContain('5km');
});

it('breaks an effort PR when stream_summary has a faster best-N pace', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create([
        'category' => 'best_5min',
        'value_sec' => 320.0,
    ]);

    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => [
            'best_5min_pace' => '5:00',
        ],
    ]);

    $broken = personalRecords()->detectAndStore($activity, $detail);

    expect($broken)->toContain('best_5min')
        ->and(PersonalRecord::query()->where([
            'user_id' => $user->id,
            'category' => 'best_5min',
        ])->value('value_sec'))->toBe(300.0);
});

it('ignores effort pace strings that do not match M:SS format', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => [
            'best_5min_pace' => 'not-a-pace',
            'best_10min_pace' => '5:00',
        ],
    ]);

    $broken = personalRecords()->detectAndStore($activity, $detail);

    expect($broken)->toContain('best_10min')
        ->and($broken)->not->toContain('best_5min');
});

it('respects per-user scoping (PR break for user A does not affect user B)', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    PersonalRecord::factory()->for($userB)->create([
        'category' => '5km',
        'value_sec' => 1500.0,
    ]);

    $activity = Activity::factory()->for($userA)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => ['per_km' => evenPerKm(5, 380)],
    ]);

    $broken = personalRecords()->detectAndStore($activity, $detail);

    expect($broken)->toContain('5km')
        ->and(PersonalRecord::query()->where('user_id', $userB->id)->where('category', '5km')->value('value_sec'))
        ->toBe(1500.0);
});

it('stages no analysis row of its own, leaving the fan-out to DispatchPostRunAnalysis', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create([
        'category' => '5km',
        'value_sec' => 1500.0,
    ]);
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => ['per_km' => evenPerKm(5, 280)],
    ]);

    expect(personalRecords()->detectAndStore($activity, $detail))->toContain('5km')
        ->and(Analysis::query()->count())->toBe(0);
});

it('rebuildForUser drops orphaned records and re-detects from surviving runs', function (): void {
    $user = User::factory()->create();

    // A stale, orphaned record (activity_id nulled after a delete) claiming an
    // unbeatable 1km time that no surviving run can match.
    PersonalRecord::factory()->for($user)->create([
        'category' => '1km',
        'value_sec' => 200.0,
        'activity_id' => null,
    ]);

    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'stream_summary' => ['per_km' => evenPerKm(5, 300)],
        'start_date_local' => now(),
    ]);

    personalRecords()->rebuildForUser($user);

    $km = nonNull(PersonalRecord::query()->where('user_id', $user->id)->where('category', '1km')->first());
    expect($km->value_sec)->toEqualWithDelta(300.0, 0.01)
        ->and($km->activity_id)->toBe($activity->id);
});

it('names the runs that set a record on their own day, judged against every earlier run', function (): void {
    $user = User::factory()->create();
    $run = function (string $date, int $secPerKm) use ($user): Activity {
        $activity = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($activity)->create([
            'distance' => 5000,
            'stream_summary' => ['per_km' => evenPerKm(5, $secPerKm)],
            'start_date_local' => $date,
        ]);

        return $activity;
    };
    $first = $run('2026-01-01 07:00:00', 330);
    $faster = $run('2026-02-01 07:00:00', 300);
    $easy = $run('2026-09-01 07:00:00', 430);

    $setters = personalRecords()->recordSettingActivityIds($user);

    expect($setters)->toBe([$first->id, $faster->id])
        ->and($setters)->not->toContain($easy->id)
        ->and(PersonalRecord::query()->count())->toBe(0);
});

/** @return array{Activity, ActivityDetail} */
function wholeRunFixture(User $user, string $date, int $meters, int $secPerKm): array
{
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => $meters,
        'stream_summary' => ['per_km' => evenPerKm(intdiv($meters, 1000), $secPerKm)],
        'start_date_local' => $date,
    ]);

    return [$activity, $detail];
}

/** @return array<int, float|null> */
function wholeRunRecordTimes(): array
{
    return ActivityDetail::query()->whereNotNull('whole_run_record_sec')->orderBy('activity_id')->get()
        ->mapWithKeys(static fn (ActivityDetail $detail): array => [$detail->activity_id => $detail->whole_run_record_sec])
        ->all();
}

it('stores the time of each record that covers the whole run on its own date, and clears one a run no longer earns', function (): void {
    $user = User::factory()->create();
    [$first] = wholeRunFixture($user, '2026-01-01 07:00:00', 5_000, 330);
    [$long] = wholeRunFixture($user, '2026-02-01 07:00:00', 12_000, 300);
    [$slower] = wholeRunFixture($user, '2026-03-01 07:00:00', 5_000, 310);
    [$faster, $fasterDetail] = wholeRunFixture($user, '2026-04-01 07:00:00', 5_000, 290);
    [, $staleDetail] = wholeRunFixture($user, '2026-05-01 07:00:00', 5_000, 400);
    $staleDetail->forceFill(['whole_run_record_sec' => 2_000.0])->save();

    personalRecords()->storeWholeRunRecords($user);

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0, $faster->id => 1_450.0])
        ->and(array_keys(wholeRunRecordTimes()))->not->toContain($long->id, $slower->id)
        ->and(PersonalRecord::query()->count())->toBe(0);

    $fasterDetail->update(['stream_summary' => ['per_km' => evenPerKm(5, 320)]]);
    personalRecords()->storeWholeRunRecords($user);

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0]);
});

it('stores whole-run record times while rebuilding and while detecting a new run', function (): void {
    $user = User::factory()->create();
    [$first] = wholeRunFixture($user, '2026-01-01 07:00:00', 5_000, 330);
    personalRecords()->rebuildForUser($user);

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0]);

    [$next, $nextDetail] = wholeRunFixture($user, '2026-02-01 07:00:00', 10_000, 320);
    personalRecords()->detectAndStore($next, $nextDetail);

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0, $next->id => 3_200.0]);
});

it('stores a record time to the last bit of its float, so the read matches the splits it came from', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5_000,
        'start_date_local' => '2026-01-01 07:00:00',
        'stream_summary' => ['per_km' => array_map(static fn (int $km): array => [
            'km' => $km, 'pace' => '5:30', 'elapsed_sec' => 330.123456789012, 'distance_m' => 1000,
        ], range(1, 5))],
    ]);

    personalRecords()->storeWholeRunRecords($user);

    expect(nonNull($detail->fresh())->whole_run_record_sec)->toBe(RunDistanceTimes::forDetail($detail)['5km']);
});

it('stores whole-run record times again once the enclosing transaction commits, holding the athlete\'s lock', function (): void {
    $user = User::factory()->create();
    [$first] = wholeRunFixture($user, '2026-01-01 07:00:00', 5_000, 330);
    [$later, $laterDetail] = wholeRunFixture($user, '2026-02-01 07:00:00', 5_000, 340);
    $lockHeldOnWrite = [];
    DB::listen(static function (QueryExecuted $query) use (&$lockHeldOnWrite, $user): void {
        if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'whole_run_record_sec')) {
            $lockHeldOnWrite[] = ! Cache::lock(PersonalRecords::recordWalkLockKey($user->id), 1)->get(static fn (): bool => true);
        }
    });

    DB::transaction(function () use ($user, $laterDetail): void {
        personalRecords()->storeWholeRunRecords($user);
        $laterDetail->update(['stream_summary' => ['per_km' => evenPerKm(5, 320)]]);
    });

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0, $later->id => 1_600.0])
        ->and($lockHeldOnWrite)->toBe([false, true]);
});

it('reports a lock wait that runs out and leaves the committed writes standing', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Exceptions::fake();
    $user = User::factory()->create();
    $first = cardedFiveKm($user, '2026-01-01 07:00:00', 330, false);
    $held = Cache::lock(PersonalRecords::recordWalkLockKey($user->id), 60);
    $held->get();

    DB::transaction(fn () => personalRecords()->storeWholeRunRecords($user));

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0])
        ->and(cardClaims($user))->toBe([$first->id => false]);
    Exceptions::assertReported(LockTimeoutException::class);
    $held->release();
});

it('reports a post-commit walk that throws, leaves the committed writes standing and frees the athlete\'s lock', function (): void {
    Exceptions::fake();
    $user = User::factory()->create();
    $first = cardedFiveKm($user, '2026-01-01 07:00:00', 330, false);
    $walkLock = PersonalRecords::recordWalkLockKey($user->id);
    DB::listen(static function (QueryExecuted $query) use ($walkLock): void {
        if (! Cache::lock($walkLock, 1)->get(static fn (): bool => true)) {
            throw new RuntimeException('Deadlock found when trying to get lock');
        }
    });

    DB::transaction(fn () => personalRecords()->storeWholeRunRecords($user));

    expect(wholeRunRecordTimes())->toBe([$first->id => 1_650.0])
        ->and(cardClaims($user))->toBe([$first->id => false])
        ->and(Cache::lock($walkLock, 1)->get())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Deadlock found when trying to get lock');
});

function cardedFiveKm(User $user, string $date, int $secPerKm, bool $prSet): Activity
{
    [$activity] = wholeRunFixture($user, $date, 5_000, $secPerKm);
    RunCard::factory()->create(['activity_id' => $activity->id, 'pr_set' => $prSet]);
    StoryLine::factory()->create([
        'user_id' => $user->id,
        'activity_id' => $activity->id,
        'kind' => StoryLine::KIND_POST_RUN,
        'mood' => $prSet ? Mood::Blazing : Mood::Chill,
    ]);

    return $activity;
}

/** @return array<int, bool> */
function cardClaims(User $user): array
{
    return RunCard::query()
        ->join('activities', 'activities.id', '=', 'run_cards.activity_id')
        ->where('activities.user_id', $user->id)
        ->orderBy('run_cards.activity_id')
        ->get(['run_cards.activity_id', 'run_cards.pr_set'])
        ->mapWithKeys(static fn (RunCard $card): array => [$card->activity_id => $card->pr_set])
        ->all();
}

it('re-judges card PR claims once the enclosing transaction commits, holding the athlete\'s lock', function (): void {
    $user = User::factory()->create();
    $first = cardedFiveKm($user, '2026-01-01 07:00:00', 330, true);
    $later = cardedFiveKm($user, '2026-03-01 07:00:00', 320, true);
    $unseen = null;
    $lockHeldOnCardWrite = [];
    DB::listen(static function (QueryExecuted $query) use (&$lockHeldOnCardWrite, $user): void {
        if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'run_cards')) {
            $lockHeldOnCardWrite[] = ! Cache::lock(PersonalRecords::recordWalkLockKey($user->id), 1)->get(static fn (): bool => true);
        }
    });

    DB::transaction(function () use ($user, &$unseen): void {
        personalRecords()->storeWholeRunRecords($user);
        $unseen = cardedFiveKm($user, '2026-02-01 07:00:00', 310, false);
    });

    expect(cardClaims($user))->toBe([$first->id => true, $later->id => false, nonNull($unseen)->id => true])
        ->and($later->postRunStoryLine()->value('mood'))->not->toBe(Mood::Blazing)
        ->and(nonNull($unseen)->postRunStoryLine()->value('mood'))->toBe(Mood::Blazing)
        ->and($lockHeldOnCardWrite)->toBe([true, true]);
});

it('leaves a card PR claim alone while an earlier run still awaits hydration', function (): void {
    $user = User::factory()->create();
    $first = cardedFiveKm($user, '2026-01-01 07:00:00', 330, false);
    $pending = Activity::factory()->for($user)->stub()->create();
    ActivityDetail::factory()->for($pending)->create(['start_date_local' => '2026-02-01 07:00:00']);
    $later = cardedFiveKm($user, '2026-03-01 07:00:00', 400, true);

    personalRecords()->storeWholeRunRecords($user);

    expect(cardClaims($user))->toBe([$first->id => true, $later->id => true]);
});

it('re-judges card PR claims when a corrected run\'s records are rebuilt', function (): void {
    $user = User::factory()->create();
    $first = cardedFiveKm($user, '2026-01-01 07:00:00', 330, true);
    $corrected = cardedFiveKm($user, '2026-02-01 07:00:00', 300, true);
    $later = cardedFiveKm($user, '2026-03-01 07:00:00', 320, false);
    nonNull($corrected->detail)->update(['stream_summary' => ['per_km' => evenPerKm(5, 340)]]);

    personalRecords()->rebuildForUser($user);

    expect(cardClaims($user))->toBe([$first->id => true, $corrected->id => false, $later->id => true]);
});

/**
 * @return list<array{float, int|null, string}>
 */
function fiveKmSteps(User $user): array
{
    return array_values(PersonalRecordStep::query()
        ->where('user_id', $user->id)
        ->where('category', '5km')
        ->orderBy('set_at')
        ->get()
        ->map(fn (PersonalRecordStep $step): array => [$step->value_sec, $step->activity_id, $step->set_at->toDateString()])
        ->all());
}

function fiveKmRun(User $user, string $date, int $kmSec): Activity
{
    $activity = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'distance' => 5000,
        'start_date_local' => $date.' 07:00:00',
        'stream_summary' => ['per_km' => evenPerKm(5, $kmSec)],
    ]);
    personalRecords()->detectAndStore($activity, $detail);

    return $activity;
}

it('keeps a step for every run that lowered a record, and none for one that did not', function (): void {
    $user = User::factory()->create();
    $first = fiveKmRun($user, '2026-03-01', 360);
    $faster = fiveKmRun($user, '2026-04-01', 340);
    fiveKmRun($user, '2026-05-01', 350);

    expect(fiveKmSteps($user))->toBe([
        [1800.0, $first->id, '2026-03-01'],
        [1700.0, $faster->id, '2026-04-01'],
    ]);
});

it('drops the later steps an older run beats when it arrives out of order', function (): void {
    $user = User::factory()->create();
    fiveKmRun($user, '2026-04-01', 350);
    $older = fiveKmRun($user, '2026-03-01', 340);

    expect(fiveKmSteps($user))->toBe([[1700.0, $older->id, '2026-03-01']]);
});

it('replays a rebuild\'s records once it commits, holding the athlete\'s lock, when a run committed meanwhile changes them', function (): void {
    $user = User::factory()->create();
    $first = fiveKmRun($user, '2026-03-01', 360);
    $unseen = null;
    $lockHeldOnRecordWrite = [];
    DB::listen(static function (QueryExecuted $query) use (&$lockHeldOnRecordWrite, $user): void {
        if (str_starts_with($query->sql, 'insert into `personal_records`')) {
            $lockHeldOnRecordWrite[] = ! Cache::lock(PersonalRecords::recordWalkLockKey($user->id), 1)->get(static fn (): bool => true);
        }
    });

    DB::transaction(function () use ($user, &$unseen): void {
        personalRecords()->rebuildForUser($user);
        $unseen = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($unseen)->create([
            'distance' => 5000,
            'start_date_local' => '2026-04-01 07:00:00',
            'stream_summary' => ['per_km' => evenPerKm(5, 340)],
        ]);
    });

    expect(fiveKmSteps($user))->toBe([
        [1800.0, $first->id, '2026-03-01'],
        [1700.0, nonNull($unseen)->id, '2026-04-01'],
    ])
        ->and(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->value('activity_id'))->toBe(nonNull($unseen)->id)
        ->and(array_values(array_unique($lockHeldOnRecordWrite)))->toBe([false, true]);
});

it('leaves a rebuild\'s records alone once it commits when no other run changed them', function (): void {
    $user = User::factory()->create();
    fiveKmRun($user, '2026-03-01', 360);
    fiveKmRun($user, '2026-04-01', 340);
    $rebuiltIds = [];

    DB::transaction(function () use ($user, &$rebuiltIds): void {
        personalRecords()->rebuildForUser($user);
        $rebuiltIds = PersonalRecordStep::query()->where('user_id', $user->id)->orderBy('id')->pluck('id')->all();
    });

    expect(PersonalRecordStep::query()->where('user_id', $user->id)->orderBy('id')->pluck('id')->all())->toBe($rebuiltIds);
});

it('rebuildForUser rewrites the steps from the surviving runs', function (): void {
    $user = User::factory()->create();
    $first = fiveKmRun($user, '2026-03-01', 360);
    $deleted = fiveKmRun($user, '2026-04-01', 340);
    $third = fiveKmRun($user, '2026-05-01', 350);

    $deleted->delete();
    personalRecords()->rebuildForUser($user);

    expect(fiveKmSteps($user))->toBe([
        [1800.0, $first->id, '2026-03-01'],
        [1750.0, $third->id, '2026-05-01'],
    ]);
});

/** @return list<array{Activity, ActivityDetail}> */
function variedHistory(User $user): array
{
    $runs = [];
    foreach (range(0, 23) as $i) {
        $kilometres = [5, 10, 3, 21, 16, 7][$i % 6];
        $perKm = array_map(static fn (int $km): array => [
            'km' => $km, 'pace' => '5:00', 'elapsed_sec' => 400 - 3 * $i + ($i * 37 + $km * 13) % 41, 'distance_m' => 1000,
        ], range(1, $kilometres));
        $activity = Activity::factory()->for($user)->create();
        $runs[] = [$activity, ActivityDetail::factory()->for($activity)->create([
            'distance' => $kilometres * 1000 + 200,
            'start_date_local' => Carbon::parse('2026-01-01 07:00:00')->addDays(($i * 5) % 24),
            'stream_summary' => [
                'per_km' => $perKm,
                'partial_split' => ['distance_m' => 200, 'pace' => PaceFormatter::format(390.0 - $i)],
                'best_5min_pace' => PaceFormatter::format(330.0 - ($i * 7) % 29),
                'best_20min_pace' => PaceFormatter::format(350.0 - ($i * 11) % 31),
            ],
        ])];
    }

    return $runs;
}

/** @return array{records: list<array<string, mixed>>, steps: list<array<string, mixed>>} */
function storedRecords(User $user): array
{
    $columns = ['category', 'value_sec', 'activity_id', 'set_at'];
    $rows = static fn (string $table): array => array_values(DB::table($table)->where('user_id', $user->id)->orderBy('id')->get($columns)
        ->map(static fn (stdClass $row): array => (array) $row)->all());

    return ['records' => $rows('personal_records'), 'steps' => $rows('personal_record_steps')];
}

it('rebuilds the same records and steps as judging each run in turn', function (): void {
    $user = User::factory()->create();
    $runs = variedHistory($user);
    usort($runs, static fn (array $a, array $b): int => $a[1]->start_date_local <=> $b[1]->start_date_local);
    foreach ($runs as [$activity, $detail]) {
        personalRecords()->detectAndStore($activity, $detail);
    }
    $oneByOne = storedRecords($user);

    personalRecords()->rebuildForUser($user);

    expect($oneByOne['steps'])->not->toHaveCount(count($oneByOne['records']))
        ->and(storedRecords($user))->toBe($oneByOne);
});

it('rebuilds a longer history without another query per run', function (): void {
    $queries = static function (User $user): int {
        personalRecords()->rebuildForUser($user);
        DB::enableQueryLog();
        DB::flushQueryLog();
        personalRecords()->rebuildForUser($user);

        return count(DB::getQueryLog());
    };
    [$short, $long] = [User::factory()->create(), User::factory()->create()];
    wholeRunFixture($short, '2026-01-01 07:00:00', 5_000, 330);
    foreach (range(1, 9) as $day) {
        wholeRunFixture($long, "2026-01-0{$day} 07:00:00", 5_000, 330 - $day);
    }

    expect($queries($long))->toBe($queries($short));
});

it('locks the records before any other read of a rebuild, so a run that commits during the wait is seen', function (): void {
    $user = User::factory()->create();
    wholeRunFixture($user, '2026-01-01 07:00:00', 5_000, 330);
    $statements = [];
    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    new ReflectionMethod(PersonalRecords::class, 'replayRecords')->invoke(personalRecords(), $user);

    expect($statements[0])->toContain('`personal_records`')->toContain('for update');
});

it('judges runs saved before their category times were stored, and stores them', function (): void {
    $user = User::factory()->create();
    variedHistory($user);
    personalRecords()->rebuildForUser($user);
    $expected = storedRecords($user);
    $times = ActivityDetail::query()->orderBy('id')->pluck('record_times', 'id')->all();
    ActivityDetail::query()->update(['record_times' => null]);

    personalRecords()->rebuildForUser($user);

    expect(storedRecords($user))->toBe($expected)
        ->and(ActivityDetail::query()->orderBy('id')->pluck('record_times', 'id')->all())->toBe($times);
});

it('ends with the same records, whole-run times and card claims when two runs arrive at once', function (bool $atOnce): void {
    $user = User::factory()->create();
    $first = cardedFiveKm($user, '2026-01-01 07:00:00', 330, false);
    personalRecords()->rebuildForUser($user);
    $ingest = static function (string $date, int $secPerKm) use ($user): Activity {
        $activity = cardedFiveKm($user, $date, $secPerKm, true);
        personalRecords()->detectAndStore($activity, nonNull($activity->detail));

        return $activity;
    };
    $arrivals = static fn (): array => [$ingest('2026-03-01 07:00:00', 320), $ingest('2026-02-01 07:00:00', 310)];

    [$later, $earlier] = $atOnce ? DB::transaction($arrivals) : $arrivals();

    expect(cardClaims($user))->toBe([$first->id => true, $later->id => false, $earlier->id => true])
        ->and(wholeRunRecordTimes())->toBe([$first->id => 1_650.0, $earlier->id => 1_550.0])
        ->and(fiveKmSteps($user))->toBe([[1650.0, $first->id, '2026-01-01'], [1550.0, $earlier->id, '2026-02-01']])
        ->and(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->value('activity_id'))->toBe($earlier->id);
})->with(['one after the other' => false, 'at once' => true]);
