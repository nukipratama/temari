<?php

declare(strict_types=1);

use App\Events\ActivityIngested;
use App\Jobs\Run\PrepareForecastJob;
use App\Listeners\PrepareForecastOnRunImported;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function importsWaiting(): int
{
    return DB::table('jobs')->where('payload', 'like', '%PrepareForecastOnRunImported%')->count();
}

/** @return list<int> the athletes a forecast is prepared for once every import has been waited out */
function forecastsPreparedAfterImports(): array
{
    $prepared = [];
    Queue::before(function (JobProcessing $event) use (&$prepared): void {
        if ($event->job->resolveName() === PrepareForecastJob::class) {
            $job = unserialize($event->job->payload()['data']['command']);
            assert($job instanceof PrepareForecastJob);
            $prepared[] = $job->userId;
        }
    });
    DB::table('jobs')->where('payload', 'not like', '%PrepareForecastOnRunImported%')->delete();
    test()->travel(PrepareForecastOnRunImported::SETTLE_SECONDS + 1)->seconds();
    test()->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 2048, '--sleep' => 0.01])->assertSuccessful();

    return $prepared;
}

beforeEach(fn () => config()->set('queue.default', 'database'));

it('prepares once for all the runs an athlete imports together, and once per athlete', function (): void {
    [$many, $one] = User::factory()->count(2)->create()->all();
    foreach (Activity::factory()->for($many)->count(3)->create() as $activity) {
        ActivityIngested::dispatch($activity->id);
    }
    ActivityIngested::dispatch(Activity::factory()->for($one)->create()->id);

    expect(importsWaiting())->toBe(4)->and(forecastsPreparedAfterImports())->toEqualCanonicalizing([$many->id, $one->id]);
});

it('waits for the import to settle first', function (): void {
    $this->freezeTime();
    ActivityIngested::dispatch(Activity::factory()->create()->id);

    $availableAt = DB::table('jobs')->where('payload', 'like', '%PrepareForecastOnRunImported%')->value('available_at');

    expect($availableAt)->toBe(now()->addSeconds(PrepareForecastOnRunImported::SETTLE_SECONDS)->getTimestamp());
});

it('has nothing to prepare for a run deleted while it waited', function (): void {
    $activity = Activity::factory()->create();
    ActivityIngested::dispatch($activity->id);
    $activity->delete();

    expect(forecastsPreparedAfterImports())->toBe([]);
});
