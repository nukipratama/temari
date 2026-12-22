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
 * Reads a run against the athlete's own earlier runs on the same route: the first, the fastest and
 * the latest of those {@see PastYouMatcher::isSameKindOfRun()} calls comparable.
 */
class SameRouteBuilder
{
    public function __construct(private readonly PastYouMatcher $matcher)
    {
    }

    /**
     * @return array{visit: int, runs: list<array{roles: list<string>, activity_id: int, date: string, pace_sec_per_km: float, average_heartrate: float|null}>}|null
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

        $picks = [
            'first' => $comparable[0],
            'best' => array_reduce(
                $comparable,
                static fn (ComparableRun $best, ComparableRun $run): ComparableRun => $run->paceSecPerKm < $best->paceSecPerKm ? $run : $best,
                $comparable[0],
            ),
            'latest' => $comparable[count($comparable) - 1],
        ];

        $rows = [];
        foreach ($picks as $role => $run) {
            $rows[$run->activityId] ??= [
                'roles' => [],
                'activity_id' => $run->activityId,
                'date' => $run->startedAt->toDateString(),
                'pace_sec_per_km' => round($run->paceSecPerKm, 1),
                'average_heartrate' => $run->averageHeartrate === null ? null : round($run->averageHeartrate, 1),
            ];
            $rows[$run->activityId]['roles'][] = $role;
        }

        return ['visit' => count($runs) + 1, 'runs' => array_values($rows)];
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
