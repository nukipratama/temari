<?php

declare(strict_types=1);

use App\Actions\Run\Plan\ResolveRecentEasyPaceAction;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

function easyPaceRun(User $user, float $distanceM, ?int $movingSec, string $startedAt): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $distanceM,
        'moving_time' => $movingSec,
        'start_date_local' => $startedAt,
    ]);
}

it('takes the median moving pace of the runs of a kilometre or more in the window', function (): void {
    Carbon::setTestNow('2026-10-18 09:00:00');
    $user = User::factory()->create();
    easyPaceRun($user, 5_000, 2_250, '2026-10-17 07:00:00');
    easyPaceRun($user, 4_000, 1_880, '2026-10-12 07:00:00');
    easyPaceRun($user, 10_000, 5_000, '2026-10-01 07:00:00');

    expect(new ResolveRecentEasyPaceAction()($user->id, Carbon::today(), 28))->toBe(470.0);
});

it('leaves out short runs, runs with no moving time, runs before the window and the day asked about', function (): void {
    Carbon::setTestNow('2026-10-18 09:00:00');
    $user = User::factory()->create();
    easyPaceRun($user, 5_000, 2_350, '2026-10-17 07:00:00');
    easyPaceRun($user, 900, 200, '2026-10-16 07:00:00');
    easyPaceRun($user, 6_000, null, '2026-10-15 07:00:00');
    easyPaceRun($user, 6_000, 1_200, '2026-09-19 07:00:00');
    easyPaceRun($user, 6_000, 1_200, '2026-10-18 06:00:00');

    expect(new ResolveRecentEasyPaceAction()($user->id, Carbon::today(), 28))->toBe(470.0);
});

it('is null with no qualifying run', function (): void {
    $user = User::factory()->create();
    easyPaceRun($user, 800, 300, Carbon::yesterday()->setTime(7, 0)->toDateTimeString());

    expect(new ResolveRecentEasyPaceAction()($user->id, Carbon::today(), 28))->toBeNull();
});

it('reads identical questions once', function (): void {
    $user = User::factory()->create();
    $resolve = new ResolveRecentEasyPaceAction();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $resolve($user->id, Carbon::today(), 28);
    $resolve($user->id, Carbon::today(), 28);

    expect($queries)->toBe(1);
});

it('is one shared instance per request', function (): void {
    expect(app(ResolveRecentEasyPaceAction::class))->toBe(app(ResolveRecentEasyPaceAction::class));
});
