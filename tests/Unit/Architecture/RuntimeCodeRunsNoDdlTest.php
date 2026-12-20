<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

arch('runtime code never reaches the schema builder', function (): void {
    expect(['App', 'Database\Seeders'])
        ->not->toUse([Schema::class, Builder::class, Blueprint::class]);
})->group('structure');

it('runs no raw statement or TRUNCATE at runtime, which the DML-only app user could not execute', function (): void {
    $offenders = collect([app_path(), base_path('routes'), database_path('seeders')])
        ->flatMap(fn (string $directory): array => File::allFiles($directory))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php'
            && preg_match('/(?:->|::)(?:statement|unprepared|truncate)\s*\(/', (string) file_get_contents($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => str_replace(base_path().'/', '', $file->getPathname()))
        ->values()
        ->all();

    expect($offenders)->toBe([]);
})->group('structure');
