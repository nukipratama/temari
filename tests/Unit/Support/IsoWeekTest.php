<?php

declare(strict_types=1);

use App\Support\IsoWeek;

it('finds the Monday and Sunday around a day, across a year end', function (string $day, string $monday, string $sunday): void {
    expect(IsoWeek::mondayOf($day))->toBe($monday)->and(IsoWeek::sundayOf($day))->toBe($sunday);
})->with([
    'a Monday' => ['2026-12-21', '2026-12-21', '2026-12-27'],
    'a Sunday' => ['2026-12-27', '2026-12-21', '2026-12-27'],
    'the new year' => ['2027-01-01', '2026-12-28', '2027-01-03'],
]);

it('lists the seven days from a day, and the day after it', function (): void {
    expect(IsoWeek::daysFrom('2028-02-26'))->toBe(['2028-02-26', '2028-02-27', '2028-02-28', '2028-02-29', '2028-03-01', '2028-03-02', '2028-03-03'])
        ->and(IsoWeek::dayAfter('2026-12-31'))->toBe('2027-01-01');
});
