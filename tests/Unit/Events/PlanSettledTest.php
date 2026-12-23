<?php

declare(strict_types=1);

use App\Events\PlanSettled;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

it('fires once a plan is regenerated and again when it is reconciled, changed or not', function (): void {
    $user = User::factory()->create();
    Event::fake([PlanSettled::class]);

    app(Periodizer::class)->regenerate($user);
    app(Periodizer::class)->regenerateIfChanged($user);
    app(Periodizer::class)->regenerateIfChanged($user);

    Event::assertDispatchedTimes(PlanSettled::class, 3);
    Event::assertDispatched(fn (PlanSettled $event): bool => $event->userId === $user->id);
});
