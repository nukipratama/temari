<?php

declare(strict_types=1);

use App\Enums\PaceBand;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\StreamSummary;
use App\Services\Run\Plan\PacingReview;
use App\Services\Run\Plan\PacingStrategy;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const REVIEW_DAY = '2026-11-15';

/**
 * @param  list<int>  $secs
 * @return list<array<string, int|string>>
 */
function reviewKmRows(array $secs): array
{
    return array_map(
        fn (int $sec, int $index): array => ['km' => $index + 1, 'pace' => '5:00', 'elapsed_sec' => $sec, 'distance_m' => 1000],
        $secs,
        array_keys($secs),
    );
}

/** @param  array<string, mixed>|null  $streamSummary */
function reviewRun(User $user, float $distanceM, ?array $streamSummary, string $day = REVIEW_DAY): ActivityDetail
{
    $activity = Activity::factory()->for($user)->analyzed()->create();

    return ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => "{$day} 08:00:00",
        'distance' => $distanceM,
        'stream_summary' => $streamSummary,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function reviewRaceOn(User $user, array $attributes = []): RaceGoal
{
    return RaceGoal::factory()->for($user)->create([
        'race_date' => REVIEW_DAY,
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'pacing_position' => 0,
        ...$attributes,
    ]);
}

function reviewTrialOn(User $user, int $distanceM, ?int $aimSec, ?int $position): PlannedSession
{
    return PlannedSession::factory()->for($user)->create([
        'date' => REVIEW_DAY,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => new TimeTrial($distanceM, $aimSec)->context(),
        'pacing_position' => $position,
    ]);
}

const REVIEW_TEN_K_RAN = [296, 298, 299, 301, 302, 300, 299, 297, 295, 288];

it('lays each km of a race-day run against the plan, measured from the run start', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $detail = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    $review = PacingReview::for($user, $detail);

    expect($review['position'] ?? null)->toBe(0)
        ->and($review['splits'][0] ?? null)->toBe(['km' => 1, 'distance_m' => 1000, 'planned_sec' => 300, 'actual_sec' => 296])
        ->and($review['splits'][4] ?? null)->toBe(['km' => 5, 'distance_m' => 1000, 'planned_sec' => 300, 'actual_sec' => 302])
        ->and(array_column($review['splits'] ?? [], 'actual_sec'))->toBe(REVIEW_TEN_K_RAN)
        ->and(array_sum(array_column($review['splits'] ?? [], 'planned_sec')))->toBe(3_000);
});

it('plans from the default position when the race has none stored', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['pacing_position' => null]);
    $detail = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    $review = PacingReview::for($user, $detail);

    expect($review['position'] ?? null)->toBe(-1)
        ->and(array_column($review['splits'] ?? [], 'planned_sec'))->toBe(array_map(
            fn ($split): int => $split->timeSec,
            PacingStrategy::splits(10_000, 3_000, -1),
        ));
});

it('reviews a run on a race day whatever state the race is in', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['completed_at' => now()]);
    $detail = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(PacingReview::for($user, $detail))->not->toBeNull();
});

it('reviews a run on a time-trial day against the trial aim and its own position', function (): void {
    $user = User::factory()->create();
    reviewTrialOn($user, 5_000, 1_500, 2);
    $detail = reviewRun($user, 5_100, ['per_km' => reviewKmRows([290, 296, 301, 304, 309])]);

    $review = PacingReview::for($user, $detail);

    expect($review['position'] ?? null)->toBe(2)
        ->and(array_sum(array_column($review['splits'] ?? [], 'planned_sec')))->toBe(1_500)
        ->and(array_column($review['splits'] ?? [], 'actual_sec'))->toBe([290, 296, 301, 304, 309])
        ->and(count($review['splits'] ?? []))->toBe(5);
});

it('takes the race when the day holds a race and a run at its distance', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['distance_m' => 5_000, 'goal_time_sec' => 1_500]);
    reviewTrialOn($user, 10_000, 3_000, 0);
    $detail = reviewRun($user, 5_000, ['per_km' => reviewKmRows([300, 300, 300, 300, 300])]);

    expect(count(PacingReview::for($user, $detail)['splits'] ?? []))->toBe(5);
});

it('falls through to the trial when the run is not at the race distance', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['distance_m' => 21_100, 'goal_time_sec' => 6_300]);
    reviewTrialOn($user, 10_000, 3_000, 0);
    $detail = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(count(PacingReview::for($user, $detail)['splits'] ?? []))->toBe(10);
});

it('reviews a run exactly at the edge of the distance tolerance and no run past it', function (float $meters, bool $reviewed): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $detail = reviewRun($user, $meters, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(PacingReview::for($user, $detail) !== null)->toBe($reviewed);
})->with([
    'ten percent long' => [11_000.0, true],
    'ten percent short' => [9_000.0, true],
    'just past long' => [11_001.0, false],
    'just past short' => [8_999.0, false],
]);

it('gives a run on a time-trial day with no aim no review', function (): void {
    $user = User::factory()->create();
    reviewTrialOn($user, 5_000, null, null);
    $detail = reviewRun($user, 5_100, ['per_km' => reviewKmRows([290, 296, 301, 304, 309])]);

    expect(PacingReview::for($user, $detail))->toBeNull();
});

it('gives an ordinary day no review', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['race_date' => '2026-11-16']);
    PlannedSession::factory()->for($user)->create(['date' => REVIEW_DAY, 'session_type' => SessionType::Easy]);
    $detail = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(PacingReview::for($user, $detail))->toBeNull();
});

it('gives no review for another athlete\'s race or trial on the day', function (): void {
    $user = User::factory()->create();
    reviewRaceOn(User::factory()->create());
    reviewTrialOn(User::factory()->create(), 10_000, 3_000, 0);
    $detail = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(PacingReview::for($user, $detail))->toBeNull();
});

it('gives a summary-only run no review', function (?array $streamSummary): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $detail = reviewRun($user, 10_000, $streamSummary);

    expect(PacingReview::for($user, $detail))->toBeNull();
})->with([
    'no summary' => [null],
    'no per-km rows' => [['decoupling_pct' => 3.1]],
]);

it('shows only the km a run completed when it stops before the planned distance', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $detail = reviewRun($user, 9_400, [
        'per_km' => reviewKmRows([296, 298, 299, 301, 302, 300, 299, 297, 295]),
        'partial_split' => ['distance_m' => 400, 'pace' => '4:50'],
    ]);

    $review = PacingReview::for($user, $detail);

    expect(count($review['splits'] ?? []))->toBe(9)
        ->and(data_get($review, 'splits.8.km'))->toBe(9);
});

it('ignores what a run covered beyond the planned distance', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $detail = reviewRun($user, 10_800, [
        'per_km' => reviewKmRows([...REVIEW_TEN_K_RAN, 310]),
        'partial_split' => ['distance_m' => 700, 'pace' => '5:00'],
    ]);

    $review = PacingReview::for($user, $detail);

    expect(array_column($review['splits'] ?? [], 'actual_sec'))->toBe(REVIEW_TEN_K_RAN);
});

it('closes a plan on its partial km from the run\'s trailing partial split', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['distance_m' => 10_300, 'goal_time_sec' => 3_090]);
    $detail = reviewRun($user, 10_400, [
        'per_km' => reviewKmRows(REVIEW_TEN_K_RAN),
        'partial_split' => ['distance_m' => 400, 'pace' => '5:00'],
    ]);

    $review = PacingReview::for($user, $detail);

    expect(count($review['splits'] ?? []))->toBe(11)
        ->and(data_get($review, 'splits.10'))->toBe(['km' => 11, 'distance_m' => 300, 'planned_sec' => 90, 'actual_sec' => 90]);
});

it('stops before a partial km the run does not reach the end of', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['distance_m' => 10_300, 'goal_time_sec' => 3_090]);
    $detail = reviewRun($user, 10_200, [
        'per_km' => reviewKmRows(REVIEW_TEN_K_RAN),
        'partial_split' => ['distance_m' => 200, 'pace' => '5:00'],
    ]);

    expect(count(PacingReview::for($user, $detail)['splits'] ?? []))->toBe(10);
});

it('gives no review for a run that never completes a km', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['distance_m' => 1_000, 'goal_time_sec' => 300]);
    $detail = reviewRun($user, 950, [
        'per_km' => [],
        'partial_split' => ['distance_m' => 900, 'pace' => '5:00'],
    ]);

    expect(PacingReview::for($user, $detail))->toBeNull();
});

it('reads a run with no start date or distance as no review', function (): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $undated = reviewRun($user, 10_000, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);
    $undated->start_date_local = null;
    $empty = reviewRun($user, 0, ['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(PacingReview::for($user, $undated))->toBeNull()
        ->and(PacingReview::for($user, $empty))->toBeNull();
});

it('skips rows that carry no distance or time when reading the run', function (): void {
    $plan = PacingStrategy::splits(2_000, 600, 0);
    $summary = StreamSummary::fromArray(['per_km' => [
        ['km' => 1, 'pace' => '5:00', 'elapsed_sec' => 0, 'distance_m' => 1000],
        ['km' => 1, 'pace' => '5:00', 'elapsed_sec' => 290, 'distance_m' => 1000],
        ['km' => 2, 'pace' => '5:00', 'elapsed_sec' => 310, 'distance_m' => 1000],
    ]]);

    expect(array_column(PacingReview::compare($plan, $summary), 'actual_sec'))->toBe([290, 310]);
});

it('counts a km as reached within 50 m of its end, scaled to its full length at the pace run', function (int $lastRowM, int $cells, int $lastActualSec): void {
    $user = User::factory()->create();
    reviewRaceOn($user);
    $detail = reviewRun($user, 8_000 + $lastRowM + 1_000, [
        'per_km' => [...reviewKmRows([300, 300, 300, 300, 300, 300, 300, 300]), ['km' => 9, 'pace' => '5:00', 'elapsed_sec' => 300, 'distance_m' => 1000]],
        'partial_split' => ['distance_m' => $lastRowM, 'pace' => '5:00'],
    ]);

    $review = PacingReview::for($user, $detail);

    expect(count($review['splits'] ?? []))->toBe($cells)
        ->and(data_get($review, 'splits.'.($cells - 1).'.actual_sec'))->toBe($lastActualSec);
})->with([
    'a km short by 49 m' => [951, 10, 300],
    'a km short by 50 m' => [950, 10, 300],
    'a km short by 51 m' => [949, 9, 300],
]);

it('counts the plan\'s partial km as reached within 50 m of its end', function (int $partialM, int $cells): void {
    $user = User::factory()->create();
    reviewRaceOn($user, ['distance_m' => 10_300, 'goal_time_sec' => 3_090]);
    $detail = reviewRun($user, 10_000 + $partialM, [
        'per_km' => reviewKmRows(REVIEW_TEN_K_RAN),
        'partial_split' => ['distance_m' => $partialM, 'pace' => '5:00'],
    ]);

    expect(count(PacingReview::for($user, $detail)['splits'] ?? []))->toBe($cells);
})->with([
    'short by 49 m' => [251, 11],
    'short by 50 m' => [250, 11],
    'short by 51 m' => [249, 10],
]);

it('drops a planned km the slack reaches with no time left to count', function (): void {
    $plan = PacingStrategy::splits(10_050, 3_015, 0);
    $summary = StreamSummary::fromArray(['per_km' => reviewKmRows(REVIEW_TEN_K_RAN)]);

    expect(array_column(PacingReview::compare($plan, $summary), 'actual_sec'))->toBe(REVIEW_TEN_K_RAN);
});

it('scales the last km of a 10K recorded as 9,980 m to its full length', function (): void {
    $plan = PacingStrategy::splits(10_000, 3_000, 0);
    $summary = StreamSummary::fromArray(['per_km' => [
        ...reviewKmRows(array_slice(REVIEW_TEN_K_RAN, 0, 9)),
        ['km' => 10, 'pace' => '4:54', 'elapsed_sec' => 288, 'distance_m' => 980],
    ]]);

    expect(array_column(PacingReview::compare($plan, $summary), 'actual_sec'))
        ->toBe([...array_slice(REVIEW_TEN_K_RAN, 0, 9), 294]);
});

it('scales the plan\'s partial km reached within 50 m of its end to its full length', function (): void {
    $plan = PacingStrategy::splits(10_300, 3_090, 0);
    $summary = StreamSummary::fromArray([
        'per_km' => reviewKmRows(REVIEW_TEN_K_RAN),
        'partial_split' => ['distance_m' => 260, 'pace' => '4:50'],
    ]);

    expect(data_get(PacingReview::compare($plan, $summary), '10.actual_sec'))->toBe(87);
});

it('leaves a km the run passed the end of unscaled', function (): void {
    $plan = PacingStrategy::splits(10_000, 3_000, 0);
    $summary = StreamSummary::fromArray(['per_km' => [
        ...reviewKmRows(array_slice(REVIEW_TEN_K_RAN, 0, 9)),
        ['km' => 10, 'pace' => '5:00', 'elapsed_sec' => 306, 'distance_m' => 1020],
    ]]);

    expect(data_get(PacingReview::compare($plan, $summary), '9.actual_sec'))->toBe(300);
});
