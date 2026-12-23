<?php

declare(strict_types=1);

use App\Console\Commands\ScheduleHeartbeatCommand;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->freezeTime());

function storeSchedulerHeartbeatAged(?int $ageSeconds): void
{
    $connection = Mockery::mock();
    $connection->shouldReceive('get')
        ->with(ScheduleHeartbeatCommand::KEY)
        ->andReturn($ageSeconds === null ? false : (string) (Carbon::now()->getTimestamp() - $ageSeconds));

    Redis::shouldReceive('connection')->with('default')->andReturn($connection);
}

it('answers ok while the scheduler heartbeat is fresh', function (): void {
    storeSchedulerHeartbeatAged(ScheduleHeartbeatCommand::STALE_AFTER_SECONDS);

    $this->getJson('/up/scheduler')
        ->assertOk()
        ->assertExactJson(['status' => 'ok']);
});

it('answers 503 when the heartbeat is stale or missing', function (?int $age): void {
    storeSchedulerHeartbeatAged($age);

    $this->getJson('/up/scheduler')
        ->assertServiceUnavailable()
        ->assertExactJson(['status' => 'failing']);
})->with([
    'stale' => [ScheduleHeartbeatCommand::STALE_AFTER_SECONDS + 1],
    'missing' => [null],
]);

it('answers 503 without the connection error when redis is unreachable', function (): void {
    Redis::shouldReceive('connection')->with('default')->andThrow(new RuntimeException('Connection refused'));

    $this->getJson('/up/scheduler')
        ->assertServiceUnavailable()
        ->assertExactJson(['status' => 'failing']);
});

it('keeps answering while maintenance is active', function (): void {
    app()->maintenanceMode()->activate([]);
    storeSchedulerHeartbeatAged(0);

    $this->getJson('/up/scheduler')->assertOk();
});

it('leaves /up green while the scheduler is stopped, since deploys poll it then', function (): void {
    Event::fake([DiagnosingHealth::class]);
    storeSchedulerHeartbeatAged(null);

    $this->get('/up')->assertOk();
});
