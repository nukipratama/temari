<?php

declare(strict_types=1);

use App\Services\Geo\PolylineEncoder;
use App\Services\Geo\RouteShape;

/**
 * @param  list<array{0: float, 1: float}>  $offsetsM  north and east of a made-up origin
 */
function routeShape(array $offsetsM, float $distanceM): ?RouteShape
{
    $points = array_map(
        static fn (array $offset): array => [-6.0 + $offset[0] / 111_320, 106.0 + $offset[1] / 110_710],
        $offsetsM,
    );

    return RouteShape::fromPolyline(new PolylineEncoder()->encode($points), $distanceM);
}

/**
 * @return list<array{0: float, 1: float}>
 */
function ellipse(float $northM, float $eastM, int $laps = 1, float $shiftNorthM = 0, float $shiftEastM = 0): array
{
    $points = [];
    for ($i = 0; $i <= 36 * $laps; $i++) {
        $angle = $i / 36 * 2 * M_PI;
        $points[] = [sin($angle) * $northM + $shiftNorthM, cos($angle) * $eastM + $shiftEastM];
    }

    return $points;
}

/**
 * @param  list<array{0: float, 1: float}>  $points
 * @return list<array{0: float, 1: float}>
 */
function drifted(array $points, float $driftM): array
{
    return array_map(
        static fn (array $point, int $i): array => [$point[0] + sin($i * 1.7) * $driftM, $point[1] + cos($i * 2.3) * $driftM],
        $points,
        array_keys($points),
    );
}

function sameRoute(?RouteShape $a, ?RouteShape $b): bool
{
    $a = nonNull($a);
    $b = nonNull($b);
    expect($a->isSameRouteAs($b))->toBe($b->isSameRouteAs($a));

    return $a->isSameRouteAs($b);
}

it('recognises the same loop through GPS drift', function (): void {
    $loop = ellipse(700, 900);

    expect(sameRoute(routeShape($loop, 5_000), routeShape(drifted($loop, 30), 5_100)))->toBeTrue();
});

it('counts a loop run the other way round as the same route', function (): void {
    $loop = ellipse(700, 900);

    expect(sameRoute(routeShape($loop, 5_000), routeShape(array_reverse($loop), 5_000)))->toBeTrue();
});

it('tells routes that only share a stretch apart', function (): void {
    $northLoop = [[0, 0], [0, 1000], [1000, 1000], [1000, 0], [0, 0]];
    $southLoop = [[0, 0], [0, 1000], [-1000, 1000], [-1000, 0], [0, 0]];

    expect(sameRoute(routeShape($northLoop, 4_000), routeShape($southLoop, 4_000)))->toBeFalse();
});

it('tells a run that turns off partway from one that carries on', function (): void {
    $straight = [[0, 0], [0, 2000], [0, 0]];
    $turnsOff = [[0, 0], [0, 1300], [700, 1300], [0, 1300], [0, 0]];

    expect(sameRoute(routeShape($straight, 4_000), routeShape($turnsOff, 4_000)))->toBeFalse();
});

it('fills the ground between sparse polyline points', function (): void {
    $sparse = [[0, 0], [0, 3000]];
    $dense = array_map(static fn (int $i): array => [0.0, $i * 100.0], range(0, 30));

    expect(sameRoute(routeShape($sparse, 3_000), routeShape($dense, 3_000)))->toBeTrue();
});

it('allows a 15% distance gap and no more', function (float $distanceM, bool $same): void {
    $loop = ellipse(700, 900);

    expect(sameRoute(routeShape($loop, 10_000), routeShape($loop, $distanceM)))->toBe($same);
})->with([
    'just inside' => [8_500, true],
    'just outside' => [8_490, false],
]);

it('matches a track session with another on the same track', function (): void {
    $track = ellipse(80, 45, laps: 12);

    expect(sameRoute(routeShape($track, 5_000), routeShape(drifted(ellipse(80, 45, laps: 13), 10), 5_400)))->toBeTrue();
});

it('does not match a different number of laps on the same small loop', function (): void {
    expect(sameRoute(routeShape(ellipse(80, 45, laps: 12), 5_000), routeShape(ellipse(80, 45, laps: 25), 10_000)))->toBeFalse();
});

it('tells two small loops a few blocks apart', function (): void {
    expect(sameRoute(routeShape(ellipse(80, 45, laps: 12), 5_000), routeShape(ellipse(80, 45, laps: 12, shiftEastM: 300), 5_000)))->toBeFalse();
});

it('does not match laps of a small loop with a longer route that passes through it', function (): void {
    $passingThrough = [...ellipse(80, 45), [0, 45], [0, 2400], [0, 45]];

    expect(sameRoute(routeShape(ellipse(80, 45, laps: 12), 5_000), routeShape($passingThrough, 5_000)))->toBeFalse();
});

it('has no shape without a route', function (?string $polyline, ?float $distanceM): void {
    expect(RouteShape::fromPolyline($polyline, $distanceM))->toBeNull();
})->with([
    'no polyline' => [null, 5_000.0],
    'an empty polyline' => ['', 5_000.0],
    'no distance' => ['_p~iF~ps|U_ulLnnqC_mqNvxq`@', null],
    'zero distance' => ['_p~iF~ps|U_ulLnnqC_mqNvxq`@', 0.0],
]);

it('has no shape for a watch that never left the spot', function (): void {
    expect(routeShape(drifted(array_fill(0, 40, [0.0, 0.0]), 15), 5_000))->toBeNull();
});

it('spans every distance that can still be the same route', function (): void {
    [$min, $max] = RouteShape::distanceRange(8_500);

    expect($min)->toBe(7_225.0)->and($max)->toBe(10_000.0);
});
