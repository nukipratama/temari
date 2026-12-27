<?php

declare(strict_types=1);

namespace App\Actions\Run\Metrics;

use App\Enums\PrCategory;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Support\Numeric;
use Illuminate\Support\Carbon;

/**
 * The athlete's unconfirmed hard whole-run efforts and their other runs, read
 * in date order from the whole-run record times
 * {@see \App\Services\Run\Metrics\PersonalRecords::storeWholeRunRecords()} stores.
 *
 * A run is a hard effort when it set a distance record on its own date and the
 * record covers essentially the whole run; a fast segment inside a longer run
 * never counts, and neither the Strava workout tag nor heart rate plays a part.
 *
 * @phpstan-type HardEffort array{activity_id: int, date: Carbon, distance_m: float, time_sec: float, basis: string, run_distance_m: float}
 * @phpstan-type TrainingRun array{activity_id: int, date: Carbon, distance_m: float, time_sec: float}
 * @phpstan-type Efforts array{efforts: list<HardEffort>, runs: list<TrainingRun>}
 */
class ResolveHardEffortsAction
{
    public const float MIN_METERS = 3_000.0;

    public const float WHOLE_RUN_TOLERANCE = 0.10;

    /** @var array<int, Efforts> */
    private array $memo = [];

    /** @return Efforts */
    public function __invoke(int $userId): array
    {
        return $this->memo[$userId] ??= $this->resolve($userId);
    }

    public function forget(int $userId): void
    {
        unset($this->memo[$userId]);
    }

    /**
     * The one record distance a run of this length covers whole, if any.
     */
    public static function wholeRunCategory(float $meters): ?PrCategory
    {
        foreach (PrCategory::distances() as $category) {
            $categoryMeters = (float) $category->distanceMeters();
            if ($categoryMeters >= self::MIN_METERS && abs($meters - $categoryMeters) / $categoryMeters <= self::WHOLE_RUN_TOLERANCE) {
                return $category;
            }
        }

        return null;
    }

    /** @return Efforts */
    private function resolve(int $userId): array
    {
        $rows = Activity::analyzedJoinConstraint(
            ActivityDetail::query()->join('activities', 'activities.id', '=', 'activity_details.activity_id'),
        )
            ->where('activities.user_id', $userId)
            ->whereNotNull('activity_details.start_date_local')
            ->where('activity_details.distance', '>=', self::MIN_METERS)
            ->orderBy('activity_details.start_date_local')
            ->orderBy('activity_details.activity_id')
            ->toBase()
            ->get([
                'activity_details.activity_id', 'activity_details.start_date_local', 'activity_details.distance',
                'activity_details.elapsed_time', 'activity_details.moving_time', 'activity_details.whole_run_record_sec',
            ]);

        $efforts = [];
        $runs = [];

        foreach ($rows as $row) {
            assert(is_string($row->start_date_local));
            $time = Numeric::float($row->elapsed_time ?? $row->moving_time);
            $date = Carbon::createFromFormat('Y-m-d H:i:s', $row->start_date_local);
            if ($time <= 0 || !$date instanceof Carbon) {
                continue;
            }

            $activityId = Numeric::int($row->activity_id);
            $distance = Numeric::float($row->distance);
            $category = $row->whole_run_record_sec === null ? null : self::wholeRunCategory($distance);
            if (! $category instanceof PrCategory) {
                $runs[] = ['activity_id' => $activityId, 'date' => $date, 'distance_m' => $distance, 'time_sec' => $time];
            } else {
                $efforts[] = ['activity_id' => $activityId, 'date' => $date, 'distance_m' => (float) $category->distanceMeters(), 'time_sec' => Numeric::float($row->whole_run_record_sec), 'basis' => $category->value, 'run_distance_m' => $distance];
            }
        }

        return ['efforts' => $efforts, 'runs' => $runs];
    }
}
