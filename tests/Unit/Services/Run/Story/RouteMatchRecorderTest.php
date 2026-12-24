<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Services\Geo\PolylineEncoder;
use App\Services\Run\Story\RouteMatchRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function loopPolyline(float $eastDeg = 0.0): string
{
    return new PolylineEncoder()->encode([
        [-6.0, 106.0 + $eastDeg],
        [-6.0, 106.01 + $eastDeg],
        [-6.01, 106.01 + $eastDeg],
        [-6.01, 106.0 + $eastDeg],
        [-6.0, 106.0 + $eastDeg],
    ]);
}

/** @param  array<string, mixed>  $overrides */
function routedRun(User $user, string $startedAt, array $overrides = []): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $startedAt,
        'distance' => 4_400,
        'elapsed_time' => 1_700,
        'summary_polyline' => loopPolyline(),
        ...$overrides,
    ]);

    return $activity;
}

/** @return list<array{int, int}> later run first */
function routePairs(): array
{
    return array_values(DB::table('route_matches')->orderBy('activity_id')->orderBy('earlier_activity_id')->get()
        ->map(static fn (object $row): array => [(int) $row->activity_id, (int) $row->earlier_activity_id])
        ->all());
}

it('pairs a run with every earlier run on its route', function (): void {
    $user = User::factory()->create();
    $first = routedRun($user, '2026-03-01 06:00:00');
    $second = routedRun($user, '2026-03-08 06:00:00');
    routedRun($user, '2026-03-10 06:00:00', ['summary_polyline' => loopPolyline(0.1)]);
    routedRun($user, '2026-03-11 06:00:00', ['distance' => 9_000]);
    $latest = routedRun($user, '2026-03-15 06:00:00');

    app(RouteMatchRecorder::class)->record($latest);

    expect(routePairs())->toBe([[$latest->id, $first->id], [$latest->id, $second->id]]);
});

it('points the later run at the earlier one when history lands out of order', function (): void {
    $user = User::factory()->create();
    $later = routedRun($user, '2026-03-15 06:00:00');
    $earlier = routedRun($user, '2026-03-01 06:00:00');

    app(RouteMatchRecorder::class)->record($earlier);

    expect(routePairs())->toBe([[$later->id, $earlier->id]]);
});

it('converges when a run is recorded again, and drops pairs its new route breaks', function (): void {
    $user = User::factory()->create();
    $first = routedRun($user, '2026-03-01 06:00:00');
    $second = routedRun($user, '2026-03-08 06:00:00');
    $third = routedRun($user, '2026-03-15 06:00:00');
    $recorder = app(RouteMatchRecorder::class);

    $recorder->record($second);
    $recorder->record($second);
    expect(routePairs())->toBe([[$second->id, $first->id], [$third->id, $second->id]]);

    nonNull($second->detail)->update(['summary_polyline' => null]);
    $recorder->record($second);
    expect(routePairs())->toBe([]);
});

it('never pairs two athletes who ran the same route', function (): void {
    $other = routedRun(User::factory()->create(), '2026-03-01 06:00:00');
    $mine = routedRun(User::factory()->create(), '2026-03-08 06:00:00');
    $recorder = app(RouteMatchRecorder::class);

    $recorder->record($mine);
    $recorder->rebuildForUser($mine->user);
    $recorder->rebuildForUser($other->user);

    expect(routePairs())->toBe([]);
});

it('does not count two uploads of one run as a repeat', function (): void {
    $user = User::factory()->create();
    routedRun($user, '2026-03-08 06:00:00');
    $duplicate = routedRun($user, '2026-03-08 06:01:00');

    app(RouteMatchRecorder::class)->record($duplicate);

    expect(routePairs())->toBe([]);
});

it('drops a deleted run from both sides of its pairs', function (): void {
    $user = User::factory()->create();
    $first = routedRun($user, '2026-03-01 06:00:00');
    $middle = routedRun($user, '2026-03-08 06:00:00');
    $last = routedRun($user, '2026-03-15 06:00:00');
    app(RouteMatchRecorder::class)->rebuildForUser($user);
    expect(routePairs())->toHaveCount(3);

    $middle->delete();

    expect(routePairs())->toBe([[$last->id, $first->id]]);
});

it('rebuilds one athlete without touching another', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $theirs = [routedRun($other, '2026-03-01 06:00:00'), routedRun($other, '2026-03-08 06:00:00')];
    $mine = [routedRun($user, '2026-03-01 06:00:00'), routedRun($user, '2026-03-08 06:00:00')];
    $recorder = app(RouteMatchRecorder::class);
    $recorder->rebuildForUser($other);
    $recorder->rebuildForUser($user);
    $recorder->rebuildForUser($user);

    expect(routePairs())->toBe([[$theirs[1]->id, $theirs[0]->id], [$mine[1]->id, $mine[0]->id]]);
});

it('rebuilds the same pairs as recording every run in turn, up to a neighbouring cell and the distance gap', function (): void {
    $user = User::factory()->create();
    $runs = [];
    foreach ([0.0, 0.0004, 0.0009, 0.0011, 0.0016, 0.003] as $i => $eastDeg) {
        foreach ([4_400, 5_100, 5_300] as $j => $distance) {
            $runs[] = routedRun($user, sprintf('2026-03-%02d 06:00:00', $i * 3 + $j + 1), [
                'summary_polyline' => loopPolyline($eastDeg),
                'distance' => $distance,
            ]);
        }
    }
    foreach ($runs as $run) {
        app(RouteMatchRecorder::class)->record($run);
    }
    $oneByOne = routePairs();

    app(RouteMatchRecorder::class)->rebuildForUser($user);

    expect(routePairs())->toBe($oneByOne)
        ->and(count($oneByOne))->toBeGreaterThan(0)->toBeLessThan(intdiv(count($runs) * (count($runs) - 1), 2));
});
