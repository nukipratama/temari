<?php

declare(strict_types=1);

namespace App\Services\Weather;

/**
 * The one line, or nothing, that the forecast adds before a run. The
 * thresholds are set so most days show nothing: see
 * "The line before a run" in `docs/architecture/weather-integration.md`.
 *
 * @phpstan-import-type ForecastHour from OpenMeteoClient
 */
final class PreRunWeatherLine
{
    public const float LIKELY_RAIN_PCT = 70.0;

    public const float LIKELY_RAIN_MM = 1.0;

    public const float DRY_BELOW_PCT = 50.0;

    public const float DRY_BELOW_MM = 0.1;

    public const float HOT_FEELS_C = 35.0;

    public const float HOT_ABOVE_USUAL_C = 2.5;

    public const float EASIER_BY_C = 3.0;

    public const int BETTER_WITHIN_HOURS = 3;

    public const int LATEST_BETTER_HOUR = 21;

    /**
     * @param  array<int, ForecastHour>  $hours  keyed by local hour
     * @return array{kind: 'rain'|'heat', line: string, until_hour: int}|null
     */
    public static function pick(array $hours, int $runHour): ?array
    {
        $atRun = $hours[$runHour] ?? null;
        if ($atRun === null) {
            return null;
        }

        if (self::isLikelyRain($atRun)) {
            return self::line('rain', 'rain likely', 'dry', $runHour, self::firstLaterHour($hours, $runHour, self::isDry(...)));
        }

        if (self::isUnusuallyHot($atRun)) {
            $easierAt = $atRun['feels_c'] - self::EASIER_BY_C;

            return self::line('heat', 'unusually hot', 'easier', $runHour, self::firstLaterHour(
                $hours,
                $runHour,
                static fn (array $hour): bool => $hour['feels_c'] !== null && $hour['feels_c'] <= $easierAt && self::isDry($hour),
            ));
        }

        return null;
    }

    /**
     * @param  'rain'|'heat'  $kind
     * @return array{kind: 'rain'|'heat', line: string, until_hour: int}
     */
    private static function line(string $kind, string $problem, string $relief, int $runHour, ?int $betterHour): array
    {
        return [
            'kind' => $kind,
            'line' => "{$problem} at ".self::clock($runHour).($betterHour === null ? '' : ", {$relief} by ".self::clock($betterHour)),
            'until_hour' => $betterHour ?? $runHour + 1,
        ];
    }

    private static function clock(int $hour): string
    {
        return ($hour % 12 === 0 ? 12 : $hour % 12).($hour < 12 ? ' am' : ' pm');
    }

    /**
     * @param  array<int, ForecastHour>  $hours
     * @param  callable(ForecastHour): bool  $isBetter
     */
    private static function firstLaterHour(array $hours, int $runHour, callable $isBetter): ?int
    {
        for ($hour = $runHour + 1; $hour <= min($runHour + self::BETTER_WITHIN_HOURS, self::LATEST_BETTER_HOUR); $hour++) {
            if (isset($hours[$hour]) && $isBetter($hours[$hour])) {
                return $hour;
            }
        }

        return null;
    }

    /** @param  ForecastHour  $hour */
    private static function isLikelyRain(array $hour): bool
    {
        return $hour['rain_pct'] >= self::LIKELY_RAIN_PCT && $hour['rain_mm'] >= self::LIKELY_RAIN_MM;
    }

    /** @param  ForecastHour  $hour */
    private static function isDry(array $hour): bool
    {
        return $hour['rain_pct'] !== null && $hour['rain_pct'] < self::DRY_BELOW_PCT
            && $hour['rain_mm'] !== null && $hour['rain_mm'] < self::DRY_BELOW_MM;
    }

    /** @param  ForecastHour  $hour */
    private static function isUnusuallyHot(array $hour): bool
    {
        return $hour['feels_c'] >= self::HOT_FEELS_C
            && $hour['usual_feels_c'] !== null
            && $hour['feels_c'] - $hour['usual_feels_c'] >= self::HOT_ABOVE_USUAL_C;
    }
}
