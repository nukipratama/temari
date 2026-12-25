<?php

declare(strict_types=1);

use App\Jobs\Run\PrepareForecastJob;
use App\Models\AI\Analysis;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    Queue::fake();
});
afterEach(fn () => Carbon::setTestNow());

it('queues one job per athlete with an active race, the demo included, spread over ten minutes', function (): void {
    $racing = RaceGoal::factory()->count(3)->create(['race_date' => '2026-11-15'])->pluck('user_id');
    $demo = RaceGoal::factory()->for(User::factory()->create(['is_demo' => true]))->create(['race_date' => '2026-11-15'])->user_id;
    User::factory()->create();
    RaceGoal::factory()->create(['race_date' => '2026-08-02', 'completed_at' => now()]);

    Queue::fake();

    $this->artisan('plan:prepare-forecasts')->expectsOutputToContain('4 athlete(s)')->assertSuccessful();

    $jobs = Queue::pushed(PrepareForecastJob::class);
    expect($jobs->pluck('userId')->all())->toBe([...$racing->all(), $demo])
        ->and($jobs->pluck('delay')->all())->toBe([0, 150, 300, 450])
        ->and(Queue::pushedJobs())->toHaveCount(1);
});

it('runs at 03:52, once the nightly work the forecast reads is done', function (): void {
    $event = nonNull(collect(app(Schedule::class)->events())->first(fn (ScheduledEvent $e): bool => str_ends_with((string) $e->command, 'plan:prepare-forecasts')));

    expect($event->expression)->toBe('52 3 * * *')->and($event->timezone)->toBe(config('app.timezone'));
});

it('has the answers ready for the pages opened that day, and asks nothing of a model', function (int $raceM, string $raceDate, float $weekKm): void {
    $user = forecastAthlete(array_fill(0, 20, $weekKm), 5, $raceM, $raceDate);
    app(Periodizer::class)->regenerate($user, Carbon::today());

    Carbon::setTestNow('2026-09-22 03:52:00');
    app()->forgetScopedInstances();
    $this->artisan('plan:prepare-forecasts')->assertSuccessful();
    Queue::assertPushed(PrepareForecastJob::class, fn (PrepareForecastJob $job): bool => $job->userId === $user->id);
    app()->forgetScopedInstances();
    app()->call(new PrepareForecastJob($user->id)->handle(...));
    expect(Analysis::query()->count())->toBe(0);

    Carbon::setTestNow('2026-09-22 23:59:00');
    app()->forgetScopedInstances();
    Queue::fake();
    $this->actingAs($user);
    $ask = fn (string $url, string $component, string $props) => $this->get($url, inertiaPartialHeaders($this, $url, $component, $props))->assertOk()->json('props');
    $stored = [];
    Event::listen(KeyWritten::class, function (KeyWritten $written) use (&$stored): void {
        $stored[] = $written->key;
    });

    $plan = $ask('/plan', 'Plan', 'forecast');
    $race = $ask('/race', 'Race', 'race,longest_run');
    $later = $ask('/race', 'Race', 'later_race');

    expect(preg_grep('/^plan-forecast:/', $stored))->toBe([])
        ->and(data_get($plan, 'forecast'))->not->toBeEmpty()
        ->and(data_get($race, 'race'))->not->toBeNull()
        ->and(data_get($later, 'later_race'))->not->toBe('pending');
    Queue::assertNotPushed(PrepareForecastJob::class);
})->with([
    'a half marathon out of reach' => [21_097, '2026-11-15', 15.0],
    'a marathon' => [42_195, '2026-12-20', 45.0],
]);
