<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

/** Monday-based weeks over Y-m-d strings, for loops too hot to build a Carbon per row. */
final class IsoWeek
{
    public static function mondayOf(string $day): string
    {
        $date = new DateTimeImmutable($day);

        return $date->modify('-'.((int) $date->format('N') - 1).' days')->format('Y-m-d');
    }

    public static function dayAfter(string $day): string
    {
        return new DateTimeImmutable($day)->modify('+1 day')->format('Y-m-d');
    }

    /** @return list<string> the seven days from `$monday` on */
    public static function daysFrom(string $monday): array
    {
        $date = new DateTimeImmutable($monday);

        return array_map(static fn (int $offset): string => $date->modify("+{$offset} days")->format('Y-m-d'), range(0, 6));
    }

    public static function sundayOf(string $day): string
    {
        $date = new DateTimeImmutable($day);

        return $date->modify('+'.(7 - (int) $date->format('N')).' days')->format('Y-m-d');
    }
}
