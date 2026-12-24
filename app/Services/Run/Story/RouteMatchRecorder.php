<?php

declare(strict_types=1);

namespace App\Services\Run\Story;

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Services\Geo\RouteShape;
use App\Support\Numeric;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stores which of an athlete's own runs share a route, so a page load never decodes a polyline.
 * Each pair is kept once, from the later run to the earlier one.
 *
 * @phpstan-type RoutedRun array{id: int, startedAt: Carbon, endedAt: Carbon, distanceM: float, shape: RouteShape}
 */
class RouteMatchRecorder
{
    private const int INSERT_CHUNK = 500;

    private const int DEADLOCK_ATTEMPTS = 3;

    /** Idempotent, and pairs in both directions of time, since history is ingested out of order. */
    public function record(Activity $activity): void
    {
        $run = $this->routedRuns($activity->user_id, fn (Builder $query) => $query->where('activities.id', $activity->id))[0] ?? null;

        $pairs = [];
        if ($run !== null) {
            $others = $this->routedRuns($activity->user_id, fn (Builder $query) => $query
                ->where('activities.id', '!=', $activity->id)
                ->whereBetween('activity_details.distance', RouteShape::distanceRange($run['distanceM'])));
            foreach ($others as $other) {
                $pairs[] = $this->pair($run, $other);
            }
        }

        DB::transaction(function () use ($activity, $pairs): void {
            DB::table('route_matches')
                ->where('activity_id', $activity->id)
                ->orWhere('earlier_activity_id', $activity->id)
                ->delete();
            $this->insert($pairs);
        }, self::DEADLOCK_ATTEMPTS);
    }

    public function rebuildForUser(User $user): void
    {
        $runs = $this->routedRuns($user->id);

        DB::transaction(function () use ($user, $runs): void {
            DB::table('route_matches')
                ->whereIn('activity_id', Activity::query()->withStubs()->where('user_id', $user->id)->select('id'))
                ->delete();
            foreach ($runs as $i => $run) {
                $this->insert(array_map(
                    fn (array $other): ?array => $this->pair($run, $other),
                    array_slice($runs, $i + 1),
                ));
            }
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Two uploads of one run overlap in time, and are not a repeat of the route.
     *
     * @param  RoutedRun  $a
     * @param  RoutedRun  $b
     * @return array{activity_id: int, earlier_activity_id: int}|null
     */
    private function pair(array $a, array $b): ?array
    {
        if (! $a['shape']->isSameRouteAs($b['shape'])) {
            return null;
        }

        [$earlier, $later] = $a['startedAt']->lte($b['startedAt']) ? [$a, $b] : [$b, $a];
        if ($earlier['endedAt']->gt($later['startedAt'])) {
            return null;
        }

        return ['activity_id' => $later['id'], 'earlier_activity_id' => $earlier['id']];
    }

    /** @param  list<array{activity_id: int, earlier_activity_id: int}|null>  $pairs */
    private function insert(array $pairs): void
    {
        foreach (array_chunk(array_filter($pairs), self::INSERT_CHUNK) as $chunk) {
            DB::table('route_matches')->insertOrIgnore($chunk);
        }
    }

    /**
     * @param  (callable(Builder<ActivityDetail>): mixed)|null  $constrain
     * @return list<RoutedRun>
     */
    private function routedRuns(int $userId, ?callable $constrain = null): array
    {
        $query = ActivityDetail::query()
            ->forUser($userId)
            ->whereNotNull('activity_details.summary_polyline')
            ->whereNotNull('activity_details.start_date_local')
            ->select([
                'activity_details.activity_id',
                'activity_details.start_date_local',
                'activity_details.elapsed_time',
                'activity_details.distance',
                'activity_details.summary_polyline',
            ]);
        if ($constrain !== null) {
            $constrain($query);
        }

        $runs = [];
        foreach ($query->toBase()->get() as $row) {
            $distanceM = Numeric::float($row->distance);
            $shape = RouteShape::fromPolyline((string) $row->summary_polyline, $distanceM);
            if (! $shape instanceof RouteShape) {
                continue;
            }

            $startedAt = Carbon::parse((string) $row->start_date_local);
            $runs[] = [
                'id' => (int) $row->activity_id,
                'startedAt' => $startedAt,
                'endedAt' => $startedAt->copy()->addSeconds(Numeric::int($row->elapsed_time)),
                'distanceM' => $distanceM,
                'shape' => $shape,
            ];
        }

        return $runs;
    }
}
