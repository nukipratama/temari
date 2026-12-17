<?php

declare(strict_types=1);

use App\Enums\PlanPhase;
use App\Enums\PrescriptionReason;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Models\User;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\WeekNews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-23 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** @param array<string, mixed> $attributes */
function newsTrial(User $user, TimeTrial $trial = new TimeTrial(5_000, 1_450), string $date = '2026-09-24', array $attributes = []): PlannedSession
{
    return PlannedSession::factory()->for($user)->create([
        'date' => $date,
        'phase' => PlanPhase::Build,
        'session_type' => $trial->sessionType(),
        ...$trial->prescription()->toArray(),
        ...$attributes,
    ]);
}

it('names a trial still ahead this week, what it is for and what it replaces', function (TimeTrial $trial, array $attributes, string $title, string $body): void {
    $user = User::factory()->create();
    newsTrial($user, $trial, attributes: $attributes);

    expect(app(WeekNews::class)->for($user, Carbon::today()))->toBe(['title' => $title, 'body' => $body, 'volume_step' => false]);
})->with([
    '5K with an aim' => [new TimeTrial(5_000, 1_450), [], 'Thursday is a 5K time trial', "aim around 24:10. checks your fitness so your paces stay honest. it takes the place of this week's quality session."],
    '10K on the long run' => [new TimeTrial(10_000, 3_000), ['prescription_reason' => PrescriptionReason::TrialForLongRun], 'Thursday is a 10K time trial', "aim around 50:00. checks your fitness so your paces stay honest. it takes the place of this week's long run."],
    'baseline on an easy run' => [new TimeTrial(5_000, null, baseline: true), ['prescription_reason' => PrescriptionReason::TrialForEasyRun], 'Thursday is a baseline 5K', 'a first all-out 5K, so the plan learns your fitness and sets your paces from it. it takes the place of an easy run.'],
]);

it('has nothing to say about a trial the athlete cannot still run this week', function (string $date, array $attributes): void {
    $user = User::factory()->create();
    newsTrial($user, date: $date, attributes: $attributes);

    expect(app(WeekNews::class)->for($user, Carbon::today()))->toBeNull();
})->with([
    'passed' => ['2026-09-22', []],
    'next week' => ['2026-10-01', []],
    'skipped' => ['2026-09-24', ['skipped' => true]],
    'run' => ['2026-09-23', ['status' => 'done']],
    'eased to an easy run' => ['2026-09-24', ['session_type' => SessionType::Easy]],
]);

it('puts a volume step and a trial in one message', function (): void {
    $user = User::factory()->create();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => 14_000,
        'moving_time' => 7_000,
        'elapsed_time' => 7_000,
        'start_date_local' => Carbon::parse('2026-09-19 07:00:00'),
    ]);
    Season::factory()->for($user)->create(['starts_at' => '2026-08-31', 'ends_at' => '2026-12-13', 'anchor_weekly_volume_km' => 24.0, 'anchor_moved_from_km' => 20.0, 'anchor_moved_on' => '2026-09-21']);
    foreach (['2026-09-22' => SessionType::Easy, '2026-09-25' => SessionType::Easy, '2026-09-27' => SessionType::Long] as $date => $type) {
        PlannedSession::factory()->for($user)->create(['date' => $date, 'phase' => PlanPhase::Build, 'session_type' => $type, 'volume_multiplier' => 1.0]);
    }
    newsTrial($user);

    expect(app(WeekNews::class)->for($user, Carbon::today()))->toBe([
        'title' => 'Your plan moved up this week, from 20 to 24 km',
        'body' => "your recent weeks hold it. keep the easy runs easy. Thursday is a 5K time trial, in place of this week's quality session.",
        'volume_step' => true,
    ]);
});
