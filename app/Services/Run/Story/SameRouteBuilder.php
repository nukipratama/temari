<?php

declare(strict_types=1);

namespace App\Services\Run\Story;

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Services\Run\Plan\PlannedSessionTypes;
use App\Support\Numeric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reads a run against the athlete's own earlier runs on the same route: every visit is
 * counted, and the fastest and latest come from those {@see PastYouMatcher::isSameKindOfRun()} calls comparable.
 */
class SameRouteBuilder
{
    public function __construct(private readonly PastYouMatcher $matcher)
    {
    }

    /**
     * `fastest` is null when the latest comparable run is also the fastest.
     *
     * @return array{visit: int, fastest: array{activity_id: int, pace_sec_per_km: float}|null, latest: array{activity_id: int, pace_sec_per_km: float}}|null
     */
    public function build(Activity $activity): ?array
    {
        $earlierIds = DB::table('route_matches')
            ->where('activity_id', $activity->id)
            ->pluck('earlier_activity_id')
            ->map(Numeric::int(...))
            ->values()
            ->all();
        if ($earlierIds === []) {
            return null;
        }

        $runs = $this->comparableRuns($activity->user_id, [...$earlierIds, $activity->id]);
        $current = array_pop($runs);
        if ($current?->activityId !== $activity->id) {
            return null;
        }

        $comparable = array_values(array_filter(
            $runs,
            fn (ComparableRun $past): bool => $this->matcher->isSameKindOfRun($current, $past),
        ));
        if ($comparable === []) {
            return null;
        }

        $latest = $comparable[count($comparable) - 1];
        $fastest = array_reduce(
            $comparable,
            static fn (ComparableRun $best, ComparableRun $run): ComparableRun => $run->paceSecPerKm < $best->paceSecPerKm ? $run : $best,
            $latest,
        );

        return [
            'visit' => count($runs) + 1,
            'fastest' => $fastest === $latest ? null : self::pace($fastest),
            'latest' => self::pace($latest),
        ];
    }

    /** @return array{activity_id: int, pace_sec_per_km: float} */
    private static function pace(ComparableRun $run): array
    {
        return ['activity_id' => $run->activityId, 'pace_sec_per_km' => round($run->paceSecPerKm, 1)];
    }

    /**
     * @param  list<int>  $activityIds
     * @return list<ComparableRun> oldest first
     */
    private function comparableRuns(int $userId, array $activityIds): array
    {
        $rows = ActivityDetail::query()
            ->forUser($userId)
            ->whereIn('activities.id', $activityIds)
            ->whereNotNull('activity_details.start_date_local')
            ->orderBy('activity_details.start_date_local')
            ->select([
                'activity_details.activity_id',
                'activity_details.start_date_local',
                'activity_details.distance',
                'activity_details.elapsed_time',
                'activity_details.average_heartrate',
                'activity_details.total_elevation_gain',
                'activity_details.weather_temp_c',
                'activities.ingest_state',
            ])
            ->toBase()
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $plannedTypes = PlannedSessionTypes::byDate(
            $userId,
            Carbon::parse((string) $rows->first()->start_date_local)->startOfDay(),
            Carbon::parse((string) $rows->last()->start_date_local)->endOfDay(),
        );

        return array_values(array_filter($rows->map(static function (object $row) use ($plannedTypes): ?ComparableRun {
            $values = (array) $row;
            $values['planned_session_type'] = ($plannedTypes[Carbon::parse($values['start_date_local'])->toDateString()] ?? null)?->value;

            return ComparableRun::fromRow($values);
        })->all()));
    }
}
