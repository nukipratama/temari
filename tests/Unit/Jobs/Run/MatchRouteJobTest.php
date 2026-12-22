<?php

declare(strict_types=1);

use App\Jobs\Run\MatchRouteJob;
use App\Models\Activity;
use App\Services\Run\Story\RouteMatchRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('records the route matches of the ingested run', function (): void {
    $activity = Activity::factory()->analyzed()->create();
    $recorder = $this->mock(RouteMatchRecorder::class);
    $recorder->shouldReceive('record')->once()->withArgs(fn (Activity $recorded): bool => $recorded->is($activity));

    new MatchRouteJob($activity->id)->handle($recorder);
});

it('does nothing for a run deleted before it ran', function (): void {
    $recorder = $this->mock(RouteMatchRecorder::class);
    $recorder->shouldNotReceive('record');

    new MatchRouteJob(999_999)->handle($recorder);
});
