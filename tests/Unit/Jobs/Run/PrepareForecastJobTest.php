<?php

declare(strict_types=1);

use App\Jobs\Run\PrepareForecastJob;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Plan\ForecastStore;
use App\Services\Run\Plan\LongRunReach;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\SeasonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-21 08:00:00');
    Queue::fake();
});
afterEach(fn () => Carbon::setTestNow());

it('works out the later race before the page asks', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 15.0), 3, 21_097, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    $season = nonNull(app(SeasonService::class)->peekCurrent($user, Carbon::today()));

    app()->call(new PrepareForecastJob($user->id)->handle(...));

    $known = nonNull(app(ForecastStore::class)->knownLaterRace($user, $season, $race, Carbon::today()));
    expect($known['answer'])->not->toBeNull()->toBe(app(LongRunReach::class)->laterRace($user, $season, $race, Carbon::today()));
});

it('leaves the later race alone once the athlete keeps the date', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 15.0), 3, 21_097, '2026-11-15', 1_917);
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $race = RaceGoal::query()->where('user_id', $user->id)->sole();
    $race->update(['date_kept_at' => now()]);

    app()->call(new PrepareForecastJob($user->id)->handle(...));

    expect(app(ForecastStore::class)->knownLaterRace($user, nonNull(app(SeasonService::class)->peekCurrent($user, Carbon::today())), $race, Carbon::today()))->toBeNull();
});

it('works out the weeks ahead that Plan shows for a marathon too, though Race asks nothing of them', function (): void {
    $user = forecastAthlete(array_fill(0, 20, 45.0), 5, 42_195, '2026-12-20');
    app(Periodizer::class)->regenerate($user, Carbon::today());
    app()->forgetScopedInstances();

    app()->call(new PrepareForecastJob($user->id)->handle(...));

    app()->forgetScopedInstances();
    $season = nonNull(app(SeasonService::class)->peekCurrent($user, Carbon::today()));
    DB::enableQueryLog();
    $following = app(ForecastStore::class)->following($user, $season, Carbon::today());

    expect(implode(' ', array_column(DB::getQueryLog(), 'query')))->not->toContain('max(`distance`)')
        ->and(nonNull($following)['km_by_week'])->not->toBeEmpty();
});

it('has nothing to prepare without an athlete, a race or a season', function (): void {
    $cache = Cache::spy();

    app()->call(new PrepareForecastJob(0)->handle(...));
    app()->call(new PrepareForecastJob(User::factory()->create()->id)->handle(...));
    app()->call(new PrepareForecastJob(RaceGoal::factory()->create()->user_id)->handle(...));

    $cache->shouldNotHaveReceived('put');
});

it('queues one preparation per athlete', function (): void {
    expect(new PrepareForecastJob(7)->uniqueId())->toBe('7');
});
