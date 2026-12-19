<?php

declare(strict_types=1);

use App\Enums\Badge;

it('returns a non-empty label for every case', function (Badge $badge): void {
    expect($badge->label())->not->toBe('')->toBeString();
})->with(Badge::cases());

it('exposes a representative label', function (): void {
    expect(Badge::HeatTamer->label())->toBe('🔥 Heat Tamer')
        ->and(Badge::Headwind->label())->toBe('🌬️ Headwind');
});
