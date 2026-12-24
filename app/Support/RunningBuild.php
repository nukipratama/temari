<?php

declare(strict_types=1);

namespace App\Support;

final class RunningBuild
{
    private const int SHORT_COMMIT_LENGTH = 7;

    public static function commit(): ?string
    {
        $commit = config('app.commit');

        return is_string($commit) ? $commit : null;
    }

    public static function line(): ?string
    {
        $commit = self::commit();
        $version = config('app.version');

        return match (true) {
            $commit === null => null,
            is_string($version) => $version.' · '.self::short($commit),
            default => self::short($commit),
        };
    }

    public static function short(string $commit): string
    {
        return substr($commit, 0, self::SHORT_COMMIT_LENGTH);
    }
}
