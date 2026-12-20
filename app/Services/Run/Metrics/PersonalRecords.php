<?php

declare(strict_types=1);

namespace App\Services\Run\Metrics;

use App\Actions\Run\Metrics\ResolveHardEffortsAction;
use App\Enums\PrCategory;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordStep;
use App\Models\User;
use Generator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use App\Actions\Run\Metrics\ResolveDistanceRecordsAction;

class PersonalRecords
{
    private const int WHOLE_RUN_RECORDS_LOCK_SECONDS = 30;

    private const int WHOLE_RUN_RECORDS_LOCK_WAIT_SECONDS = 15;

    public function __construct(
        private readonly ResolveDistanceRecordsAction $distanceRecords,
        private readonly VdotEstimator $vdotEstimator,
    ) {
    }

    /**
     * Rebuild the user's personal records from scratch across their remaining
     * activities, oldest-first. Used after an activity is deleted: detectAndStore
     * only ever *lowers* a record, so a deleted run leaves its PR row orphaned
     * (activity_id nulled) with a now-unbeatable time. Dropping every PR and
     * re-detecting chronologically restores the true best of the surviving runs.
     * Whole-run record times are re-judged first, so the anchor reads them current.
     */
    public function rebuildForUser(User $user): void
    {
        $this->storeWholeRunRecords($user);
        $this->vdotEstimator->captureProvisionalAnchor($user);
        PersonalRecord::query()->where('user_id', $user->id)->delete();
        PersonalRecordStep::query()->where('user_id', $user->id)->delete();
        $this->distanceRecords->forget($user->id);

        foreach ($this->chronologically($user) as $activity) {
            $detail = $activity->detail;
            if ($detail !== null) {
                $this->storeRecords($activity, $detail);
            }
        }

        $this->vdotEstimator->forget($user);
        $this->vdotEstimator->captureProvisionalAnchor($user);
    }

    /**
     * The runs that set a record on the day they were run, each judged against
     * every earlier run rather than against whatever happened to be ingested
     * before it. Writes nothing.
     *
     * @return list<int>
     */
    public function recordSettingActivityIds(User $user): array
    {
        $setters = [];
        foreach ($this->recordsOnTheirDate($user) as $detail => $records) {
            if ($records !== []) {
                $setters[] = $detail->activity_id;
            }
        }

        return $setters;
    }

    /**
     * Stores on each run the time of its distance record on its own date when
     * that record covers essentially the whole run, the hard efforts
     * {@see ResolveHardEffortsAction} reads, and clears it from every other run.
     * Inside a transaction it stores them at once, and again under the athlete's
     * lock once the transaction commits, since a run another transaction commits
     * meanwhile is invisible inside this one.
     */
    public function storeWholeRunRecords(User $user): void
    {
        if (DB::transactionLevel() > 0) {
            $this->writeWholeRunRecords($user);
        }

        DB::afterCommit(function () use ($user): void {
            try {
                Cache::lock(self::wholeRunRecordsLockKey($user->id), self::WHOLE_RUN_RECORDS_LOCK_SECONDS)
                    ->block(self::WHOLE_RUN_RECORDS_LOCK_WAIT_SECONDS, fn () => $this->writeWholeRunRecords($user));
            } catch (LockTimeoutException $e) {
                report($e);
            }
        });
    }

    public static function wholeRunRecordsLockKey(int $userId): string
    {
        return "whole-run-records:{$userId}";
    }

    private function writeWholeRunRecords(User $user): void
    {
        $changed = [];
        foreach ($this->recordsOnTheirDate($user) as $detail => $records) {
            $category = ResolveHardEffortsAction::wholeRunCategory((float) ($detail->distance ?? 0));
            $recordSec = $category instanceof PrCategory ? $records[$category->value] ?? null : null;
            if ($recordSec !== $detail->whole_run_record_sec) {
                $changed[$detail->id] = $recordSec;
            }
        }

        foreach ($changed as $detailId => $recordSec) {
            // Bound as a string at full precision: PDO rounds a float parameter to 14 digits.
            ActivityDetail::query()->whereKey($detailId)->update(['whole_run_record_sec' => $recordSec === null ? null : sprintf('%.17g', $recordSec)]);
        }
    }

    /**
     * Each run with the records it set, judged against every earlier run.
     *
     * @return Generator<ActivityDetail, array<string, float>>
     */
    private function recordsOnTheirDate(User $user): Generator
    {
        $best = [];
        foreach ($this->chronologically($user) as $activity) {
            $detail = $activity->detail;
            if ($detail === null) {
                continue;
            }

            $records = [];
            foreach (static::categoryValues($detail) as $category => $value) {
                if (isset($best[$category]) && $value >= $best[$category]) {
                    continue;
                }

                $best[$category] = $value;
                $records[$category] = $value;
            }

            yield $detail => $records;
        }
    }

    /**
     * @return LazyCollection<int, Activity>
     */
    private function chronologically(User $user): LazyCollection
    {
        return Activity::query()
            ->join('activity_details', 'activity_details.activity_id', '=', 'activities.id')
            ->where('activities.user_id', $user->id)
            ->whereNotNull('activity_details.start_date_local')
            ->orderBy('activity_details.start_date_local')
            ->orderBy('activities.id')
            ->with('detail')
            ->select('activities.*')
            ->lazy();
    }

    /**
     * @return list<string>
     */
    public function detectAndStore(Activity $activity, ActivityDetail $detail): array
    {
        return DB::transaction(function () use ($activity, $detail): array {
            $this->storeWholeRunRecords($activity->user);
            $this->vdotEstimator->captureProvisionalAnchor($activity->user);

            $broken = $this->storeRecords($activity, $detail);

            $this->vdotEstimator->forget($activity->user);
            $this->vdotEstimator->captureProvisionalAnchor($activity->user);

            return $broken;
        });
    }

    /** @return list<string> */
    private function storeRecords(Activity $activity, ActivityDetail $detail): array
    {
        $setAt = $detail->start_date_local ?? Carbon::now();
        $broken = [];

        foreach (static::categoryValues($detail) as $category => $value) {
            if ($this->updateIfFaster($activity, PrCategory::from($category), $value, $setAt)) {
                $broken[] = $category;
            }
        }

        return $broken;
    }

    /**
     * The run's time for every category it qualifies for: distances first, then efforts.
     *
     * @return array<string, float>
     */
    public static function categoryValues(ActivityDetail $detail): array
    {
        $summary = StreamSummary::fromArray($detail->streamSummary());
        $values = RunDistanceTimes::forDetail($detail);

        foreach (PrCategory::efforts() as $category) {
            $window = $category->effortWindow();
            if ($window === null) {
                continue;
            }
            $label = $summary->bestPace($window);
            $value = $label === null ? null : PaceFormatter::parse($label);
            if ($value !== null) {
                $values[$category->value] = $value;
            }
        }

        return $values;
    }

    private function updateIfFaster(Activity $activity, PrCategory $category, float $value, Carbon $setAt): bool
    {
        // Locked read + write in one transaction: two activities for the same
        // user can be ingested concurrently on different workers, and a plain
        // check-then-act here let both pass the "no existing PR" check and
        // race each other into the user_id+category unique constraint.
        return DB::transaction(function () use ($activity, $category, $value, $setAt): bool {
            $existing = PersonalRecord::query()
                ->where('user_id', $activity->user_id)
                ->where('category', $category->value)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $value >= $existing->value_sec) {
                return false;
            }

            PersonalRecord::query()->updateOrCreate(
                [
                    'user_id' => $activity->user_id,
                    'category' => $category,
                ],
                [
                    'value_sec' => $value,
                    'activity_id' => $activity->id,
                    'set_at' => $setAt,
                ],
            );

            PersonalRecordStep::query()
                ->where('user_id', $activity->user_id)
                ->where('category', $category->value)
                ->where('set_at', '>', $setAt)
                ->delete();
            PersonalRecordStep::query()->create([
                'user_id' => $activity->user_id,
                'category' => $category,
                'value_sec' => $value,
                'activity_id' => $activity->id,
                'set_at' => $setAt,
            ]);

            return true;
        });
    }
}
