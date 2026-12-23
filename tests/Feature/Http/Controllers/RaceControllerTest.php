<?php

declare(strict_types=1);

use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PersonalRecord;
use App\Models\RaceGoal;
use App\Models\PlannedSession;
use Illuminate\Support\Carbon;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Support\SharedPropCacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function racePayload(array $overrides = []): array
{
    return [
        'race_date' => now()->addWeeks(12)->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'name' => 'Jakarta 10K',
        ...$overrides,
    ];
}

it('keeps a race name out of the page HTML and returns it escaped once the deferred props load', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['name' => '<!--<script>']);

    $this->withoutVite()->actingAs($user)->get('/race')
        ->assertSuccessful()
        ->assertDontSee('<!--<script>', escape: false);

    $this->actingAs($user)
        ->get('/race', inertiaPartialHeaders($this->actingAs($user), '/race', 'Race', 'race'))
        ->assertSuccessful()
        ->assertJsonPath('props.race.name', '<!--<script>');
});

it('paints the shell with the race, projection and past races deferred', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1_500.0]);
    RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'goal_time_sec' => 3_100]);

    $this->actingAs($user)->get('/race')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Race')
            ->where('has_race', true)
            ->missing('race')
            ->missing('projection')
            ->missing('pacing')
            ->missing('past_races')
            ->etc());
});

it('tells the shell there is no race without loading anything deferred', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->create();

    $this->actingAs($user)->get('/race')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('has_race', false)
            ->missing('race')
            ->missing('projection')
            ->missing('pacing')
            ->missing('past_races')
            ->etc());
});

it('loads the race, projection and past races together on the follow-up request', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1_500.0]);
    $race = RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'goal_time_sec' => 3_100]);

    $this->actingAs($user)
        ->get('/race', inertiaPartialHeaders($this->actingAs($user), '/race', 'Race', 'race,projection,past_races'))
        ->assertSuccessful()
        ->assertJsonPath('props.race.id', $race->id)
        ->assertJsonPath('props.projection.sample_size', 1)
        ->assertJsonPath('props.past_races', [])
        ->assertJsonMissingPath('props.has_race');
});

it('renders the page with no race and no projection for a fresh user, never surfacing another user\'s race', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->create(); // another user's active race

    $this->actingAs($user)->get('/race')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Race')
            ->where('has_race', false)
            ->missing('ctlTrend')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('race', null)
                ->where('projection', null)
                ->where('pacing', null)));
});

it('renders the active race and its projection when one exists', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1_500.0]);
    $race = RaceGoal::factory()->for($user)->create(['distance_m' => 10_000, 'goal_time_sec' => 3_100]);

    $this->actingAs($user)->get('/race')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Race')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('race.id', $race->id)
                ->where('race.distance_m', 10_000)
                ->where('projection.sample_size', 1)
                ->where('projection.confidence', 'low')
                ->where('projection.window', 'all')
                ->where('pacing.position', -1)
                ->where('pacing.editable', true)
                ->has('pacing.by_position', 13)
                ->has('pacing.by_position.-6', 10)));
});

it('creates the first race for a user with none and busts the shared active-race cache prop', function (): void {
    $user = User::factory()->create();
    $cacheKey = SharedPropCacheKey::ActiveRace->key($user->id);
    Cache::put($cacheKey, ['stale' => true]);

    $this->actingAs($user)
        ->post('/race', racePayload())
        ->assertRedirect()
        ->assertSessionHas('success');

    $race = nonNull(RaceGoal::query()->where('user_id', $user->id)->active()->first());
    expect($race->distance_m)->toBe(10_000)
        ->and($race->goal_time_sec)->toBe(3_000)
        ->and($race->name)->toBe('Jakarta 10K');

    expect(Cache::has($cacheKey))->toBeFalse();
});

it('starts a new event when the intent is new', function (): void {
    Carbon::setTestNow('2026-09-08 10:00:00');
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['name' => 'Old race', 'race_date' => Carbon::today()->addWeeks(20)->toDateString()]);

    $this->actingAs($user)
        ->post('/race', racePayload(['name' => 'New race', 'intent' => 'new']))
        ->assertRedirect();

    $active = RaceGoal::query()->where('user_id', $user->id)->active()->get();
    expect($active)->toHaveCount(1)
        ->and(nonNull($active->first())->name)->toBe('New race')
        ->and(RaceGoal::query()->where('user_id', $user->id)->count())->toBe(2);

    Carbon::setTestNow();
});

it('does not rebuild the plan or add history when the same race is submitted again', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => now()->addWeeks(12)->toDateString(), 'distance_m' => 10_000, 'goal_time_sec' => 3_000, 'name' => 'Jakarta 10K']);
    Bus::fake();

    $this->actingAs($user)->post('/race', racePayload())->assertRedirect();

    Bus::assertNothingDispatched();
    expect($race->changes()->count())->toBe(0)
        ->and(PlannedSession::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('shares the active race app-wide via the activeRace prop', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['name' => 'Shared race', 'distance_m' => 5_000]);

    $this->actingAs($user)->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->where('activeRace.name', 'Shared race')
            ->where('activeRace.distance_m', 5_000));
});

/**
 * A race replaces the plan's whole structure — PhaseSchedule::forRace()
 * supersedes the self-scaled arc. Waiting for Monday trained the athlete
 * against an arc their own goal had superseded, while the flash message said
 * Temari would keep the plan honest against it.
 */
it('reshapes the plan the moment a race is set', function (): void {
    Carbon::setTestNow('2026-09-08 10:00:00'); // a Tuesday
    $user = User::factory()->create();

    expect(PlannedSession::query()->where('user_id', $user->id)->count())->toBe(0);

    $this->actingAs($user)->post('/race', [
        'race_date' => Carbon::today()->addMonths(4)->toDateString(),
        'distance_m' => 21_097,
        'goal_time_sec' => 7_200,
        'name' => 'A half',
    ])->assertSessionHasNoErrors();

    expect(PlannedSession::query()->where('user_id', $user->id)->count())->toBeGreaterThan(0);

    Carbon::setTestNow();
});

it('refuses the demo account a race save or clear, billing nothing and writing nothing', function (): void {
    $demo = User::factory()->create(['is_demo' => true]);
    $race = RaceGoal::factory()->for($demo)->create(['name' => 'Seeded half']);
    Bus::fake();

    $this->actingAs($demo)
        ->post('/race', racePayload(['name' => 'visit evil.example']), ['X-Inertia' => 'true'])
        ->assertRedirect()
        ->assertSessionHasErrors('demo');
    $this->actingAs($demo)->postJson('/race', racePayload(['name' => 'visit evil.example']))->assertForbidden();
    $this->actingAs($demo)->deleteJson('/race')->assertForbidden();

    Bus::assertNothingDispatched();
    expect(RaceGoal::query()->where('user_id', $demo->id)->sole()->name)->toBe('Seeded half')
        ->and($race->refresh()->completed_at)->toBeNull();
});

/**
 * `/race` had only GET and POST: a race could be superseded by another but
 * never simply called off, so a wrong date was stuck until it passed while the
 * plan kept building phases toward it.
 */
it('clears the active race, keeping it on record, and rebuilds the plan without it', function (): void {
    Carbon::setTestNow('2026-09-08 10:00:00');
    $user = User::factory()->create();
    $race = RaceGoal::query()->create([
        'user_id' => $user->id,
        'race_date' => Carbon::today()->addMonths(4)->toDateString(),
        'distance_m' => 21_097,
        'goal_time_sec' => 7_200,
        'name' => 'A half',
    ]);

    $this->actingAs($user)->delete('/race')->assertSessionHasNoErrors();

    expect($race->refresh()->completed_at)->not->toBeNull()
        ->and(RaceGoal::query()->where('user_id', $user->id)->active()->exists())->toBeFalse()
        ->and(PlannedSession::query()->where('user_id', $user->id)->count())->toBeGreaterThan(0)
        ->and(RaceGoal::query()->where('user_id', $user->id)->count())->toBe(1);

    Carbon::setTestNow();
});

it('does nothing when there is no race of its own to clear, never clearing another athlete\'s race', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $theirs = RaceGoal::query()->create([
        'user_id' => $other->id,
        'race_date' => Carbon::today()->addMonths(4)->toDateString(),
        'distance_m' => 21_097,
        'goal_time_sec' => 7_200,
        'name' => 'Theirs',
    ]);

    $this->actingAs($user)->delete('/race')->assertSessionHasNoErrors();

    expect($theirs->refresh()->completed_at)->toBeNull()
        ->and(PlannedSession::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('rejects an invalid submission and persists nothing', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/race', racePayload(['distance_m' => 100]))
        ->assertSessionHasErrors('distance_m');

    expect(RaceGoal::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('answers the 11th race save or clear within a minute with 429, counting nothing else against it', function (string $method): void {
    $user = User::factory()->create();

    foreach (range(1, 5) as $view) {
        $this->actingAs($user)->postJson('/plan/recommendations/shown', [])->assertUnprocessable();
    }

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->{$method}('/race', [])->assertStatus($method === 'deleteJson' ? 302 : 422);
    }

    $this->actingAs($user)->{$method}('/race', [])->assertTooManyRequests();
})->with(['save' => ['postJson'], 'clear' => ['deleteJson']]);

it('loads how far the longest run gets with the race, and the later race on its own', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->create(['race_date' => now()->addWeeks(6)->toDateString()]);
    app(Periodizer::class)->regenerate($user);

    $this->actingAs($user)->get('/race')->assertSuccessful()->assertInertia(fn (Assert $page) => $page
        ->missing('longest_run')
        ->missing('later_race')
        ->etc());
    $this->actingAs($user)
        ->get('/race', inertiaPartialHeaders($this->actingAs($user), '/race', 'Race', 'race,longest_run'))
        ->assertSuccessful()
        ->assertJsonPath('props.longest_run.tapering', false)
        ->assertJsonMissingPath('props.later_race');
    $this->actingAs($user)
        ->get('/race', inertiaPartialHeaders($this->actingAs($user), '/race', 'Race', 'later_race'))
        ->assertSuccessful()
        ->assertJsonPath('props.later_race.long_run_km', 10);
});

it('has no longest run or later race to tell without a race', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/race', inertiaPartialHeaders($this->actingAs($user), '/race', 'Race', 'longest_run,later_race'))
        ->assertSuccessful()
        ->assertJsonPath('props.longest_run', null)
        ->assertJsonPath('props.later_race', null);
});

it('offers the race that just closed to the form on first paint until its result is recorded', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->completed()->create([
        'race_date' => now()->subDay()->toDateString(), 'distance_m' => 10_000, 'goal_time_sec' => 3_000, 'name' => 'Jakarta 10K', 'outcome' => RaceOutcome::Pending,
    ]);
    $closedRace = fn (): mixed => $this->actingAs($user)
        ->get('/race')->assertSuccessful()->inertiaProps('closed_race');
    $offered = $closedRace();

    $race->update(['outcome' => RaceOutcome::DidNotRun]);

    expect($offered)->toBe(['distance_m' => 10_000, 'goal_time_sec' => 3_000, 'name' => 'Jakarta 10K'])
        ->and($closedRace())->toBeNull();
});

it('rebuilds the plan when a just-closed race is given a new date', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->completed()->create([
        'race_date' => now()->subDay()->toDateString(), 'distance_m' => 10_000, 'goal_time_sec' => 3_000, 'name' => 'Jakarta 10K', 'outcome' => RaceOutcome::Pending,
    ]);
    $newDate = now()->addWeeks(3)->toDateString();

    $this->actingAs($user)->post('/race', racePayload(['race_date' => $newDate]))->assertRedirect();

    expect(RaceGoal::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$race->id])
        ->and(PlannedSession::query()->where('user_id', $user->id)->where('session_type', SessionType::Race)->pluck('date')->map->toDateString()->all())->toBe([$newDate]);
});

it('offers no closed race to the form when it was run', function (): void {
    $user = User::factory()->create();
    RaceGoal::factory()->for($user)->completed()->create(['race_date' => now()->subDay()->toDateString(), 'distance_m' => 10_000, 'outcome' => RaceOutcome::Pending]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create(['start_date_local' => now()->subDay()->setTime(7, 0)->toDateTimeString(), 'distance' => 10_050]);

    expect($this->actingAs($user)->get('/race')->assertSuccessful()->inertiaProps('closed_race'))->toBeNull();
});
