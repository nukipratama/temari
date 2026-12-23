<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

function tunnelledHealthPattern(): string
{
    $caddyfile = (string) File::get(base_path('docker/Caddyfile'));
    preg_match('/@tunnelledHealth \{\n\t\tpath_regexp (\S+)\n\t\theader Cf-Connecting-Ip \*\n\t\}\n\thandle @tunnelledHealth \{\n\t\trespond 404\n\t\}/', $caddyfile, $match);

    return $match[1] ?? '';
}

it('answers 404 to a tunnelled health check before PHP runs, leaving local probes alone', function (): void {
    $caddyfile = (string) File::get(base_path('docker/Caddyfile'));

    $matcher = strpos($caddyfile, '@tunnelledHealth {');
    $server = strpos($caddyfile, "\t\tphp_server");

    expect(tunnelledHealthPattern())->not->toBeEmpty()
        ->and($matcher)->toBeInt()
        ->and($server)->toBeInt();
    assert(is_int($matcher) && is_int($server));
    expect($matcher)->toBeLessThan($server);
})->group('structure');

it('covers every path Laravel routes to a health check, and nothing else', function (string $path, bool $blocked): void {
    expect(preg_match('#'.tunnelledHealthPattern().'#', $path) === 1)->toBe($blocked);
})->with([
    ['/up', true],
    ['/up/', true],
    ['/up/scheduler', true],
    ['/up/scheduler/', true],
    ['/index.php/up', true],
    ['/index.php/up/scheduler', true],
    ['/frankenphp-worker.php/up', true],
    ['/upx', false],
    ['/login', false],
    ['/runs/up', false],
])->group('structure');
