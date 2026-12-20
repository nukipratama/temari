<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

/**
 * Opcache JIT miscompiled code inside the long-lived FrankenPHP worker, so the
 * shared docker/php.ini (COPY'd to zz-app.ini) keeps it off and only Horizon
 * opts back in through its own ini scan directory.
 */
it('disables JIT while keeping opcache enabled in the production php.ini', function (): void {
    $ini = (string) File::get(base_path('docker/php.ini'));

    expect($ini)->toMatch('/^opcache\.enable\s*=\s*1$/m')
        ->and($ini)->toMatch('/^opcache\.jit\s*=\s*disable$/m')
        ->and($ini)->toMatch('/^opcache\.jit_buffer_size\s*=\s*0$/m');
})->group('structure');

it('enables tracing JIT for the horizon service alone through an extra ini scan directory', function (): void {
    $ini = (string) File::get(base_path('docker/php-horizon-jit.ini'));
    $stages = explode("\nFROM ", (string) File::get(base_path('Dockerfile')));
    $services = arrayOf(data_get(Yaml::parseFile(base_path('compose.prod.yaml')), 'services'));
    $scanDirs = collect($services)
        ->filter(fn (mixed $service): bool => data_get($service, 'image') === 'temari/app:latest')
        ->map(fn (mixed $service): mixed => data_get($service, 'environment.PHP_INI_SCAN_DIR'));

    expect($ini)->toMatch('/^opcache\.jit\s*=\s*tracing$/m')
        ->and($ini)->toMatch('/^opcache\.jit_buffer_size\s*=\s*[1-9]\d*M$/m')
        ->and(end($stages))->toMatch('#^COPY docker/php-horizon-jit\.ini /usr/local/etc/php/conf\.d-horizon/zz-horizon-jit\.ini$#m')
        ->and($scanDirs->keys()->all())->toEqualCanonicalizing(['app', 'horizon', 'scheduler', 'pulse'])
        ->and($scanDirs->filter()->all())->toBe(['horizon' => ':/usr/local/etc/php/conf.d-horizon'])
        ->and(data_get($services, 'horizon.environment.APP_ENV'))->toBe('production');
})->group('structure');
