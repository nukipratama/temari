<?php

declare(strict_types=1);

namespace App\Services\Run\Metrics;

use App\Actions\Run\Metrics\ResolveHardEffortsAction;
use App\Enums\PrCategory;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordStep;
use App\Models\RunCard;
use App\Models\User;
use App\Services\Run\Ingest\HydrationBacklog;
use App\Services\Run\Story\RunCardFactory;
use App\Services\Run\Story\Temari;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Support\Numeric;
use Throwable;
use App\Actions\Run\Metrics\ResolveDistanceRecordsAction;

class PersonalRecords
{
    private const int RECORD_WALK_LOCK_SECONDS = 30;

    private const int RECORD_WALK_LOCK_WAIT_SECONDS = 15;

    public function __construct(
        private readonly ResolveDistanceRecordsAction $distanceRecords,
        private readonly VdotEstimator $vdotEstimator,
        private readonly RunCardFactory $cardFactory,
        private readonly Temari $temari,
        private readonly HydrationBacklog $backlog,
    ) {
    }

    /**
     * Rebuild the user's personal records from scratch across their remaining
     * activities, oldest-first. Used after an activity is deleted: detectAndStore
     * only ever *lowers* a record, so a deleted run leaves its PR row orphaned
     * (activity_id nulled) with a now-unbeatable time. Replacing every PR with
     * the surviving runs' records in date order restores the true best of the surviving runs.
     * Whole-run record times are re-judged first, so the anchor reads them current.
     * The post-commit walk then replays the records again if a run another
     * transaction committed meanwhile changes them.
     */
    public function rebuildForUser(User $user): void
    {
        $this->writeWholeRunRecords($user);
        $this->replayRecords($user);
        $this->walkAfterCommit($user, convergeRecords: true);
    }

    private function replayRecords(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // A read before this lock would hide a run that commits while the lock is awaited.
            PersonalRecord::query()->where('user_id', $user->id)->lockForUpdate()->get();
            $this->vdotEstimator->captureProvisionalAnchor($user);
            PersonalRecord::query()->where('user_id', $user->id)->delete();
            PersonalRecordStep::query()->where('user_id', $user->id)->delete();

            $now = Carbon::now();
            $steps = [];
            $bests = [];
            foreach ($this->recordsOnTheirDate($user) as $run) {
                foreach ($run['records'] as $category => $value) {
                    $steps[] = $bests[$category] = [
                        'user_id' => $user->id,
                        'category' => $category,
                        'value_sec' => $value,
                        'activity_id' => $run['activity_id'],
                        'set_at' => $run['start_date_local'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            PersonalRecord::query()->insert(array_values($bests));
            PersonalRecordStep::query()->insert($steps);
            $this->distanceRecords->forget($user->id);

            $this->vdotEstimator->forget($user);
            $this->vdotEstimator->captureProvisionalAnchor($user);
        }, attempts: 3);
    }

    /**
     * The runs that set a record on the day they were run, each judged against
     * every earlier run rather than against whatever happened to be ingested
     * before it. Stores none of its verdicts.
     *
     * @return list<int>
     */
    public function recordSettingActivityIds(User $user): array
    {
        $setters = [];
        foreach ($this->recordsOnTheirDate($user) as $run) {
            if ($run['records'] !== []) {
                $setters[] = $run['activity_id'];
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
     * meanwhile is invisible inside this one. That second walk also re-judges
     * every card's PR claim.
     */
    public function storeWholeRunRecords(User $user): void
    {
        if (DB::transactionLevel() > 0) {
            $this->writeWholeRunRecords($user);
        }

        $this->walkAfterCommit($user, convergeRecords: false);
    }

    /**
     * A throw inside the walk is reported, not thrown, for the reason a lock
     * wait that runs out is {@see underRecordWalkLock()}.
     */
    private function walkAfterCommit(User $user, bool $convergeRecords): void
    {
        DB::afterCommit(fn () => $this->underRecordWalkLock($user, function () use ($user, $convergeRecords): void {
            try {
                $records = $this->writeWholeRunRecords($user);
                $this->rejudgeCardClaims($user, array_map(static fn (array $set): bool => $set !== [], $records));
                if ($convergeRecords && ! $this->storedRecordsMatch($user, $records)) {
                    $this->replayRecords($user);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }));
    }

    /**
     * @param  array<int, array<string, float>>  $records
     */
    private function storedRecordsMatch(User $user, array $records): bool
    {
        $steps = [];
        $bests = [];
        foreach ($records as $activityId => $set) {
            foreach ($set as $category => $value) {
                $steps[] = $bests[$category] = self::recordKey($category, $activityId, $value);
            }
        }

        $storedSteps = PersonalRecordStep::query()->where('user_id', $user->id)->get()
            ->map(static fn (PersonalRecordStep $step): string => self::recordKey($step->category->value, $step->activity_id, $step->value_sec))
            ->all();
        $storedBests = PersonalRecord::query()->where('user_id', $user->id)->get()
            ->map(static fn (PersonalRecord $record): string => self::recordKey($record->category->value, $record->activity_id, $record->value_sec))
            ->all();

        return self::sameKeys($storedSteps, $steps) && self::sameKeys($storedBests, $bests);
    }

    private static function recordKey(string $category, ?int $activityId, float $valueSec): string
    {
        return sprintf('%s:%s:%.6f', $category, $activityId ?? '-', $valueSec);
    }

    /**
     * @param  array<array-key, string>  $a
     * @param  array<array-key, string>  $b
     */
    private static function sameKeys(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * Serializes the athlete's post-commit record walks, so the last one sees
     * every committed run. A wait that runs out is reported, not thrown: the
     * caller has committed, and the athlete's next write walks again.
     */
    public function underRecordWalkLock(User $user, Closure $walk): void
    {
        try {
            Cache::lock(self::recordWalkLockKey($user->id), self::RECORD_WALK_LOCK_SECONDS)
                ->block(self::RECORD_WALK_LOCK_WAIT_SECONDS, $walk);
        } catch (LockTimeoutException $e) {
            report($e);
        }
    }

    public static function recordWalkLockKey(int $userId): string
    {
        return "record-walk:{$userId}";
    }

    /**
     * @return array<int, array<string, float>> the records each run set on its own date, keyed by activity id
     */
    private function writeWholeRunRecords(User $user): array
    {
        $recordsByRun = [];
        $changed = [];
        foreach ($this->recordsOnTheirDate($user) as $run) {
            $recordsByRun[$run['activity_id']] = $run['records'];
            $category = ResolveHardEffortsAction::wholeRunCategory($run['distance']);
            $recordSec = $category instanceof PrCategory ? $run['records'][$category->value] ?? null : null;
            if ($recordSec !== $run['whole_run_record_sec']) {
                $changed[$run['detail_id']] = $recordSec;
            }
        }

        foreach ($changed as $detailId => $recordSec) {
            // Bound as a string at full precision: PDO rounds a float parameter to 14 digits.
            ActivityDetail::query()->whereKey($detailId)->update(['whole_run_record_sec' => $recordSec === null ? null : sprintf('%.17g', $recordSec)]);
        }

        return $recordsByRun;
    }

    /**
     * Rebuilds each card whose PR claim disagrees with its run's verdict, and
     * the mood that reads it. A run with an earlier run still awaiting
     * hydration has no verdict yet, as at ingest.
     *
     * @param  array<int, bool>  $setters
     */
    private function rejudgeCardClaims(User $user, array $setters): void
    {
        $pendingFrom = $this->backlog->awaitingHydration([$user->id])->min('activity_details.start_date_local');

        $wrong = RunCard::query()
            ->join('activity_details', 'activity_details.activity_id', '=', 'run_cards.activity_id')
            ->join('activities', 'activities.id', '=', 'run_cards.activity_id')
            ->where('activities.user_id', $user->id)
            ->when($pendingFrom !== null, fn (Builder $query) => $query->where('activity_details.start_date_local', '<=', $pendingFrom))
            ->get(['run_cards.activity_id', 'run_cards.pr_set'])
            ->filter(fn (RunCard $card): bool => isset($setters[$card->activity_id]) && $setters[$card->activity_id] !== $card->pr_set)
            ->pluck('activity_id');
        if ($wrong->isEmpty()) {
            return;
        }

        foreach (Activity::query()->whereKey($wrong)->with('detail')->get() as $activity) {
            $detail = $activity->detail;
            if ($detail !== null) {
                $this->cardFactory->build($activity, $detail, $setters[$activity->id]);
                $this->temari->refreshPostRunMood($activity, $detail);
            }
        }
    }

    /**
     * Each run, oldest first, with the records it set, judged against every earlier run.
     *
     * @return Generator<int, array{detail_id: int, activity_id: int, start_date_local: string, distance: float, whole_run_record_sec: float|null, records: array<string, float>}>
     */
    private function recordsOnTheirDate(User $user): Generator
    {
        $filled = $this->fillRecordTimes($user);
        $rows = $this->datedDetails($user)
            ->orderBy('activity_details.start_date_local')
            ->orderBy('activity_details.activity_id')
            ->toBase()
            ->get([
                'activity_details.id', 'activity_details.activity_id', 'activity_details.start_date_local',
                'activity_details.distance', 'activity_details.whole_run_record_sec', 'activity_details.record_times',
            ]);

        $best = [];
        foreach ($rows as $row) {
            $detailId = Numeric::int($row->id);
            $times = is_string($row->record_times) ? json_decode($row->record_times, true) : $filled[$detailId] ?? [];
            assert(is_array($times) && is_string($row->start_date_local));

            $records = [];
            foreach ($times as $category => $value) {
                $value = Numeric::float($value);
                if (isset($best[$category]) && $value >= $best[$category]) {
                    continue;
                }

                $best[$category] = $value;
                $records[(string) $category] = $value;
            }

            yield [
                'detail_id' => $detailId,
                'activity_id' => Numeric::int($row->activity_id),
                'start_date_local' => $row->start_date_local,
                'distance' => Numeric::float($row->distance),
                'whole_run_record_sec' => $row->whole_run_record_sec === null ? null : Numeric::float($row->whole_run_record_sec),
                'records' => $records,
            ];
        }
    }

    /**
     * Stores the category times of the runs that have none. Each run stays
     * locked from the read to the write, so its times always belong to the
     * distance and summary stored beside them.
     *
     * @return array<int, array<string, float>> keyed by detail id
     */
    private function fillRecordTimes(User $user): array
    {
        $filled = [];
        $missing = $this->datedDetails($user)
            ->whereNull('activity_details.record_times')
            ->orderBy('activity_details.activity_id')
            ->pluck('activity_details.id');

        foreach ($missing as $id) {
            DB::transaction(function () use ($id, &$filled): void {
                $detail = ActivityDetail::query()->whereKey($id)->lockForUpdate()->first(['id', 'distance', 'stream_summary', 'record_times']);
                if ($detail === null) {
                    return;
                }

                $filled[$detail->id] = $detail->record_times ?? static::categoryValues($detail);
                if ($detail->record_times === null) {
                    ActivityDetail::query()->whereKey($id)->update(['record_times' => json_encode($filled[$detail->id], JSON_THROW_ON_ERROR)]);
                }
            });
        }

        return $filled;
    }

    /** @return Builder<ActivityDetail> */
    private function datedDetails(User $user): Builder
    {
        return ActivityDetail::query()->forUser($user->id)->whereNotNull('activity_details.start_date_local');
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
