<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('long-caches only build files that are served, leaving a missing one no-store', function (): void {
    $caddyfile = (string) File::get(base_path('docker/Caddyfile'));

    expect(preg_match('/handle @vite \{\n(.*?)\n\t\}/s', $caddyfile, $block))->toBe(1);

    $body = $block[1] ?? throw new InvalidArgumentException('@vite has no handle block.');

    expect($body)->toContain("\t\theader Cache-Control \"no-store\"\n")
        ->and($body)->toContain("\t\theader {\n\t\t\tCache-Control \"public, max-age=31536000, immutable\"\n\t\t\tmatch status 2xx 304\n\t\t}")
        ->and(substr_count($body, 'max-age=31536000'))->toBe(1);
})->group('structure');
