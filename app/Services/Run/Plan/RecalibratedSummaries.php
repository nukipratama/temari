<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\ActivityStream;
use App\Models\User;
use App\Services\Run\Ingest\ActivityPipeline;
use App\Services\Run\Metrics\PersonalRecords;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Holds the summaries a recalibration has worked out until every run has one,
 * in a table nothing else reads. A held summary counts only for the zones it
 * was worked out under and the recalibration it was started by, so a changed
 * profile or an abandoned recalibration never mixes into the result.
 */
final readonly class RecalibratedSummaries
{
    private const string TABLE = 'recalibrated_summaries';

    private const int PART_SIZE = 25;

    public const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(private ActivityPipeline $pipeline)
    {
    }

    /** Works out the next runs without one and returns whether there were any. */
    public function computeNext(User $user, CarbonInterface $startedAt): bool
    {
        $activityIds = $this->outstanding($user, $startedAt)
            ->orderBy('activities.id')
            ->limit(self::PART_SIZE)
            ->pluck('activities.id');
        if ($activityIds->isEmpty()) {
            return false;
        }

        $this->hold($user, $activityIds);

        return true;
    }

    /** Works out every run without one and returns how many had streams to read. */
    public function computeAll(User $user, CarbonInterface $startedAt): int
    {
        $recomputed = 0;
        foreach ($this->outstanding($user, $startedAt)->orderBy('activities.id')->pluck('activities.id')->chunk(self::PART_SIZE) as $activityIds) {
            $recomputed += $this->hold($user, $activityIds);
        }

        return $recomputed;
    }

    /** @param  Collection<int, mixed>  $activityIds */
    private function hold(User $user, Collection $activityIds): int
    {
        return DB::transaction(function () use ($user, $activityIds): int {
            $details = ActivityDetail::query()->whereIn('activity_id', $activityIds)->orderBy('activity_id')->lockForUpdate()->get();
            $streams = ActivityStream::query()->whereIn('activity_id', $activityIds)->orderBy('activity_id')->sharedLock()->get()->keyBy('activity_id');

            $rows = [];
            $recomputed = 0;
            foreach ($details as $detail) {
                $data = $streams->get($detail->activity_id)->data ?? [];
                if ($data !== []) {
                    $detail->fill($this->pipeline->summaryFor($user, $detail, $data));
                    $recomputed++;
                }
                if ($detail->isDirty('stream_summary')) {
                    $detail->record_times = PersonalRecords::categoryValues($detail);
                }
                $attributes = $detail->getAttributes();
                $rows[] = [
                    'activity_id' => $detail->activity_id,
                    'zones_hash' => self::zonesHash($user),
                    'stream_summary' => $attributes['stream_summary'],
                    'trimp_edwards' => $attributes['trimp_edwards'],
                    'record_times' => $attributes['record_times'],
                    'created_at' => Carbon::now(),
                ];
            }
            DB::table(self::TABLE)->upsert($rows, ['activity_id'], ['zones_hash', 'stream_summary', 'trimp_edwards', 'record_times', 'created_at']);

            return $recomputed;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /** @return Builder<Activity> the runs with stored streams still to be worked out */
    public function outstanding(User $user, CarbonInterface $startedAt): Builder
    {
        return Activity::query()
            ->join('activity_details', 'activity_details.activity_id', '=', 'activities.id')
            ->join('activity_streams', 'activity_streams.activity_id', '=', 'activities.id')
            ->leftJoin(self::TABLE, fn (JoinClause $join) => $join
                ->on(self::TABLE.'.activity_id', '=', 'activities.id')
                ->where(self::TABLE.'.zones_hash', self::zonesHash($user))
                ->where(self::TABLE.'.created_at', '>=', $startedAt))
            ->where('activities.user_id', $user->id)
            ->whereNull(self::TABLE.'.activity_id');
    }

    /** Moves every held summary onto its run. */
    public function apply(User $user): void
    {
        DB::table('activity_details')
            ->join(self::TABLE, self::TABLE.'.activity_id', '=', 'activity_details.activity_id')
            ->join('activities', 'activities.id', '=', 'activity_details.activity_id')
            ->where('activities.user_id', $user->id)
            ->update([
                'activity_details.stream_summary' => DB::raw(self::TABLE.'.stream_summary'),
                'activity_details.trimp_edwards' => DB::raw(self::TABLE.'.trimp_edwards'),
                'activity_details.record_times' => DB::raw('COALESCE('.self::TABLE.'.record_times, activity_details.record_times)'),
                'activity_details.updated_at' => Carbon::now(),
            ]);
        DB::table(self::TABLE)->whereIn('activity_id', Activity::query()->withStubs()->where('user_id', $user->id)->select('id'))->delete();
    }

    /** Drops the held summaries of runs whose detail or streams were just stored. */
    public static function forget(int ...$activityIds): void
    {
        DB::table(self::TABLE)->whereIn('activity_id', $activityIds)->delete();
    }

    private static function zonesHash(User $user): string
    {
        $profile = $user->hrProfile();

        return md5((string) json_encode([$profile['hr_zones'], $profile['optimal_cadence_spm']]));
    }
}
