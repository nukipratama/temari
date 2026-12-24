<?php

declare(strict_types=1);

namespace App\Services\Geo;

/**
 * The ground a run covered, as the set of grid cells its polyline passes through.
 * Order, direction and lap count are gone, so a reversed loop has the same shape.
 */
final readonly class RouteShape
{
    private const float CELL_DEG = 0.0005;

    private const int ROW_STRIDE = 1_000_000;

    private const float MIN_SHARED_CELLS = 0.8;

    private const float MAX_DISTANCE_GAP = 0.15;

    /** A treadmill or stalled watch scribbles over a few cells; the smallest running track covers more. */
    private const int MIN_CELLS = 5;

    /**
     * @param  array<int, true>  $cells
     * @param  array<int, true>  $reach  the cells and their neighbours
     */
    private function __construct(private array $cells, private array $reach, private float $distanceM)
    {
    }

    public static function fromPolyline(?string $polyline, ?float $distanceM): ?self
    {
        if ($polyline === null || $distanceM === null || $distanceM <= 0) {
            return null;
        }

        $cells = [];
        $previous = null;
        foreach (new PolylineDecoder()->decode($polyline) as $point) {
            $from = $previous ?? $point;
            $steps = max(1, (int) ceil(max(abs($point[0] - $from[0]), abs($point[1] - $from[1])) / (self::CELL_DEG / 2)));
            for ($step = 0; $step <= $steps; $step++) {
                $row = (int) floor(($from[0] + ($point[0] - $from[0]) * $step / $steps) / self::CELL_DEG);
                $column = (int) floor(($from[1] + ($point[1] - $from[1]) * $step / $steps) / self::CELL_DEG);
                $cells[$row * self::ROW_STRIDE + $column] = true;
            }
            $previous = $point;
        }

        return count($cells) < self::MIN_CELLS ? null : new self($cells, self::reachOf($cells), $distanceM);
    }

    /** @return array{0: float, 1: float} the shortest and longest distance that can still be the same route */
    public static function distanceRange(float $distanceM): array
    {
        return [$distanceM * (1 - self::MAX_DISTANCE_GAP), $distanceM / (1 - self::MAX_DISTANCE_GAP)];
    }

    public function isSameRouteAs(self $other): bool
    {
        $longer = max($this->distanceM, $other->distanceM);

        return abs($this->distanceM - $other->distanceM) <= $longer * self::MAX_DISTANCE_GAP
            && $this->shareCoveredBy($other) >= self::MIN_SHARED_CELLS
            && $other->shareCoveredBy($this) >= self::MIN_SHARED_CELLS;
    }

    private function shareCoveredBy(self $other): float
    {
        return count(array_intersect_key($this->cells, $other->reach)) / count($this->cells);
    }

    /**
     * @param  array<int, true>  $cells
     * @return array<int, true>
     */
    private static function reachOf(array $cells): array
    {
        $reach = [];
        foreach (array_keys($cells) as $cell) {
            for ($row = -1; $row <= 1; $row++) {
                for ($column = -1; $column <= 1; $column++) {
                    $reach[$cell + $row * self::ROW_STRIDE + $column] = true;
                }
            }
        }

        return $reach;
    }
}
