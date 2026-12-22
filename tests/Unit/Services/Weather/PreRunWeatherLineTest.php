<?php

declare(strict_types=1);

use App\Services\Weather\PreRunWeatherLine;

/**
 * A dry, ordinary day, with the given hours changed.
 *
 * @param  array<int, array<string, float|null>>  $changes
 * @return array<int, array{rain_pct: float|null, rain_mm: float|null, feels_c: float|null, usual_feels_c: float|null}>
 */
function forecastHours(array $changes = []): array
{
    $hours = [];
    foreach (range(0, 23) as $hour) {
        $change = $changes[$hour] ?? [];
        $value = static fn (string $key, float $ordinary): ?float => array_key_exists($key, $change) ? $change[$key] : $ordinary;
        $hours[$hour] = [
            'rain_pct' => $value('rain_pct', 10.0),
            'rain_mm' => $value('rain_mm', 0.0),
            'feels_c' => $value('feels_c', 33.0),
            'usual_feels_c' => $value('usual_feels_c', 33.0),
        ];
    }

    return $hours;
}

const LIKELY_RAIN = ['rain_pct' => 70.0, 'rain_mm' => 1.0];
const UNUSUAL_HEAT = ['feels_c' => 36.0, 'usual_feels_c' => 33.0];

it('says nothing on an ordinary day', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours(), 6))->toBeNull();
});

it('says nothing when only another hour is wet or hot', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours([5 => LIKELY_RAIN, 7 => LIKELY_RAIN, 8 => UNUSUAL_HEAT]), 6))->toBeNull();
});

it('names a later dry hour', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours([6 => LIKELY_RAIN, 7 => LIKELY_RAIN]), 6))
        ->toBe(['kind' => 'rain', 'line' => 'rain likely at 6 am, dry by 8 am', 'until_hour' => 8]);
});

it('names only the rain when no dry hour is near', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours(array_fill(6, 4, LIKELY_RAIN)), 6))
        ->toBe(['kind' => 'rain', 'line' => 'rain likely at 6 am', 'until_hour' => 7]);
});

it('never calls an hour dry on a coin flip or a drizzle', function (array $almostDry): void {
    expect(PreRunWeatherLine::pick(forecastHours([6 => LIKELY_RAIN, 7 => $almostDry, 8 => $almostDry, 9 => $almostDry]), 6)['line'] ?? null)
        ->toBe('rain likely at 6 am');
})->with([
    'even odds' => [['rain_pct' => 50.0]],
    'drizzle' => [['rain_mm' => 0.1]],
    'no reading' => [['rain_pct' => null]],
]);

it('needs both the chance and the amount before it calls rain likely', function (array $hour): void {
    expect(PreRunWeatherLine::pick(forecastHours([6 => $hour]), 6))->toBeNull();
})->with([
    'under 70%' => [['rain_pct' => 69.0, 'rain_mm' => 5.0]],
    'under a millimetre' => [['rain_pct' => 95.0, 'rain_mm' => 0.9]],
    'no chance given' => [['rain_pct' => null, 'rain_mm' => 5.0]],
    'no amount given' => [['rain_pct' => 95.0, 'rain_mm' => null]],
]);

it('names unusual heat, and a clearly easier hour when there is one', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours([17 => UNUSUAL_HEAT, 18 => ['feels_c' => 34.0]]), 17))
        ->toBe(['kind' => 'heat', 'line' => 'unusually hot at 5 pm, easier by 7 pm', 'until_hour' => 19]);

    $hotEvening = array_fill(17, 5, UNUSUAL_HEAT);
    expect(PreRunWeatherLine::pick(forecastHours($hotEvening), 17))
        ->toBe(['kind' => 'heat', 'line' => 'unusually hot at 5 pm', 'until_hour' => 18]);
});

it('never sends an athlete from the heat into the rain', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours([17 => UNUSUAL_HEAT, 18 => LIKELY_RAIN, 19 => LIKELY_RAIN, 20 => LIKELY_RAIN]), 17)['line'] ?? null)
        ->toBe('unusually hot at 5 pm');
});

it('needs heat that is both high and out of the ordinary', function (array $hour): void {
    expect(PreRunWeatherLine::pick(forecastHours([6 => $hour]), 6))->toBeNull();
})->with([
    'high but usual here' => [['feels_c' => 38.0, 'usual_feels_c' => 36.0]],
    'unusual but not high' => [['feels_c' => 34.9, 'usual_feels_c' => 30.0]],
    'nothing to compare with' => [['feels_c' => 40.0, 'usual_feels_c' => null]],
    'no reading' => [['feels_c' => null]],
]);

it('lets rain win over heat, so there is only ever one line', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours([6 => [...LIKELY_RAIN, ...UNUSUAL_HEAT]]), 6)['line'] ?? null)
        ->toBe('rain likely at 6 am, dry by 7 am');
});

it('never suggests an hour past 21', function (): void {
    expect(PreRunWeatherLine::pick(forecastHours([21 => LIKELY_RAIN]), 21))
        ->toBe(['kind' => 'rain', 'line' => 'rain likely at 9 pm', 'until_hour' => 22]);
});

it('says nothing for an hour the forecast does not hold', function (): void {
    expect(PreRunWeatherLine::pick([], 6))->toBeNull();
});

it('writes noon and midnight as 12', function (int $hour, string $line): void {
    expect(PreRunWeatherLine::pick(forecastHours([$hour => LIKELY_RAIN]), $hour)['line'] ?? null)->toBe($line);
})->with([
    [0, 'rain likely at 12 am, dry by 1 am'],
    [11, 'rain likely at 11 am, dry by 12 pm'],
    [12, 'rain likely at 12 pm, dry by 1 pm'],
]);
