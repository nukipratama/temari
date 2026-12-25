<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PersonalRecordStep;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\PaceFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function recordStep(User $user, string $category, float $valueSec, string $setAt, ?Activity $activity = null): PersonalRecordStep
{
    return PersonalRecordStep::factory()->for($user)->create([
        'category' => $category,
        'value_sec' => $valueSec,
        'set_at' => $setAt.' 07:00:00',
        'activity_id' => $activity?->id,
    ]);
}

/**
 * A run of whole kilometres at an even pace, with the best-pace windows it held.
 *
 * @param  array<string, int>  $bestPaces
 */
function recordsRun(User $user, string $date, int $km, int $kmSec, array $bestPaces = []): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $perKm = [];
    for ($i = 1; $i <= $km; $i++) {
        $perKm[] = ['km' => $i, 'pace' => PaceFormatter::format((float) $kmSec), 'elapsed_sec' => $kmSec, 'distance_m' => 1000];
    }
    ActivityDetail::factory()->for($activity)->create([
        'distance' => $km * 1000,
        'elapsed_time' => $km * $kmSec,
        'start_date_local' => $date.' 07:00:00',
        'stream_summary' => ['per_km' => $perKm, ...array_combine(
            array_map(fn (string $window): string => "best_{$window}_pace", array_keys($bestPaces)),
            array_map(fn (int $sec): string => PaceFormatter::format((float) $sec), $bestPaces),
        )],
    ]);

    return $activity;
}

it('lists every record in its group, with the best and when it was set, and nothing for one not yet set', function (): void {
    $user = User::factory()->create();
    $run = Activity::factory()->for($user)->create();
    recordStep($user, '5km', 1800.0, '2026-03-01');
    recordStep($user, '5km', 1750.0, '2026-04-01');
    recordStep($user, '5km', 1700.0, '2026-04-01', $run);
    recordStep($user, 'best_20min', 330.0, '2026-04-01', $run);
    recordStep(User::factory()->create(), '10km', 3000.0, '2026-04-01');

    $this->actingAs($user)->get('/records')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Index')
            ->where('groups.0.key', 'distances')
            ->where('groups.0.records', fn (Collection $records): bool => $records->pluck('category')->all() === ['1km', '5km', '10km', '15km', 'half_marathon', 'marathon'])
            ->where('groups.0.records.1', ['category' => '5km', 'value_sec' => 1700, 'set_at' => '2026-04-01', 'activity_id' => $run->id])
            ->where('groups.0.records.2', ['category' => '10km', 'value_sec' => null, 'set_at' => null, 'activity_id' => null])
            ->where('groups.1.key', 'pace')
            ->where('groups.1.records', fn (Collection $records): bool => $records->pluck('category')->all() === ['best_5min', 'best_10min', 'best_20min', 'best_30min', 'best_60min'])
            ->where('groups.1.records.2.value_sec', 330));
});

it('shows how a record came down, each step with its gain over the one before', function (): void {
    $user = User::factory()->create();
    $first = Activity::factory()->for($user)->create();
    $second = Activity::factory()->for($user)->create();
    recordStep($user, '5km', 1700.0, '2026-04-01', $second);
    recordStep($user, '5km', 1800.0, '2026-03-01', $first);

    $this->actingAs($user)->get('/records/5km')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Show')
            ->where('category', '5km')
            ->where('steps', [
                ['value_sec' => 1800, 'set_at' => '2026-03-01', 'activity_id' => $first->id, 'gain_sec' => null],
                ['value_sec' => 1700, 'set_at' => '2026-04-01', 'activity_id' => $second->id, 'gain_sec' => 100],
            ])
            ->where('goal_sec', null)
            ->missing('form'));
});

it('takes the later write as the record when two runs lowered it at the same moment', function (): void {
    $user = User::factory()->create();
    $slower = Activity::factory()->for($user)->create();
    $faster = Activity::factory()->for($user)->create();
    recordStep($user, '5km', 1700.0, '2026-04-01', $slower);
    recordStep($user, '5km', 1690.0, '2026-04-01', $faster);

    $this->actingAs($user)->get('/records')
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups.0.records.1.value_sec', 1690)
            ->where('groups.0.records.1.activity_id', $faster->id));
    $this->actingAs($user)->get('/records/5km')
        ->assertInertia(fn (Assert $page) => $page
            ->where('steps.1.value_sec', 1690)
            ->where('steps.1.gain_sec', 10));
});

it('skips the recent-form read for a record not set yet', function (): void {
    $user = User::factory()->create();
    recordsRun($user, now()->subWeek()->toDateString(), 5, 300);

    $this->actingAs($user)->get('/records/marathon')
        ->assertInertia(fn (Assert $page) => $page->where('steps', [])->where('form', []));
});

it('answers an unknown record with a 404', function (): void {
    $this->actingAs(User::factory()->create())->get('/records/3km')->assertNotFound();
});

it('draws the active race goal on the distance that race is run at, and nowhere else', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['distance_m' => 21_100, 'goal_time_sec' => 6_300, 'completed_at' => null]);

    $this->actingAs($user)->get('/records/half_marathon')
        ->assertInertia(fn (Assert $page) => $page->where('goal_sec', 6_300));
    $this->actingAs($user)->get('/records/10km')
        ->assertInertia(fn (Assert $page) => $page->where('goal_sec', null));
    $this->actingAs($user)->get('/records/best_60min')
        ->assertInertia(fn (Assert $page) => $page->where('goal_sec', null));
});

it('defers the weekly bests of the last 26 weeks as recent form', function (): void {
    Carbon::setTestNow('2026-12-16 12:00:00');
    $user = User::factory()->create();
    recordsRun($user, '2026-06-01', 5, 300);
    recordsRun($user, '2026-12-07', 5, 330);
    recordStep($user, '5km', 1500.0, '2026-06-01');
    $sixKm = recordsRun($user, '2026-12-09', 6, 320);
    $lastWeek = recordsRun($user, '2026-12-15', 5, 340);
    recordsRun($user, '2026-12-16', 3, 200);

    $this->actingAs($user)
        ->get('/records/5km', inertiaPartialHeaders($this->actingAs($user), '/records/5km', 'Records/Show', 'form'))
        ->assertJsonPath('props.form', [
            ['week' => '2026-12-07', 'date' => '2026-12-09', 'value_sec' => 1600, 'activity_id' => $sixKm->id],
            ['week' => '2026-12-14', 'date' => '2026-12-15', 'value_sec' => 1700, 'activity_id' => $lastWeek->id],
        ]);
});

it('reads a pace window\'s recent form from the best pace each week held over it', function (): void {
    Carbon::setTestNow('2026-12-16 12:00:00');
    $user = User::factory()->create();
    recordStep($user, 'best_20min', 300.0, '2026-06-01');
    recordsRun($user, '2026-12-08', 5, 330, ['20min' => 320]);
    $faster = recordsRun($user, '2026-12-10', 5, 330, ['20min' => 310]);
    recordsRun($user, '2026-12-15', 3, 330, ['5min' => 280]);

    $this->actingAs($user)
        ->get('/records/best_20min', inertiaPartialHeaders($this->actingAs($user), '/records/best_20min', 'Records/Show', 'form'))
        ->assertJsonPath('props.form', [['week' => '2026-12-07', 'date' => '2026-12-10', 'value_sec' => 310, 'activity_id' => $faster->id]]);
});
