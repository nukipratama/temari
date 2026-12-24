<?php

declare(strict_types=1);

use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\ProjectedSession;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('reads every column as the saved row does', function (): void {
    $row = PlannedSession::factory()->for(User::factory())->create(['date' => '2026-09-24', 'prescribed_km' => 6.5, 'prescription_race_context' => ['distance_m' => 10_000, 'share' => 0.5]])->fresh();
    $row = nonNull($row);

    $day = ProjectedSession::from($row);

    foreach (array_keys($row->getAttributes()) as $column) {
        expect($day->{$column})->toEqual($row->{$column})->and(isset($day->{$column}))->toBe(isset($row->{$column}));
    }
});

it('reads back what it is given the way a saved row would', function (): void {
    $day = new ProjectedSession(['date' => '2026-09-24', 'session_type' => SessionType::Tempo, 'status' => PlannedSessionStatus::Planned]);
    $copy = clone $day;

    $copy->fill(['status' => PlannedSessionStatus::Done, 'prescription_race_context' => ['pace' => 300.0, 'type' => SessionType::Long]]);

    expect($copy->status)->toBe(PlannedSessionStatus::Done)
        ->and($copy->prescription_race_context)->toBe(['pace' => 300, 'type' => 'long'])
        ->and($day->status)->toBe(PlannedSessionStatus::Planned)
        ->and($day->day())->toBe('2026-09-24');
});

it('hands a collection the value it was given over the one the row held', function (): void {
    $row = PlannedSession::factory()->for(User::factory())->create(['date' => '2026-09-24', 'prescribed_km' => 6.5, 'unfloored_km' => 6.0])->fresh();
    $day = ProjectedSession::from(nonNull($row))->fill(['prescribed_km' => 8.25, 'unfloored_km' => null]);

    expect(collect([$day])->sum('prescribed_km'))->toBe(8.25)
        ->and(collect([$day])->whereNotNull('unfloored_km'))->toBeEmpty()
        ->and($day['prescribed_km'])->toBe(8.25)
        ->and(isset($day['unfloored_km'], $day->unfloored_km))->toBeFalse();
});
