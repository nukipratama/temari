<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Metrics\ResolveDistanceRecordsAction;
use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveRecentEasyPaceAction;
use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Actions\Run\Plan\ResolveTrainingPreferenceAction;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Services\Run\Metrics\VdotEstimator;
use App\Support\RunningBuild;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps what {@see PlanForecast} and {@see LongRunReach} worked out, under a fingerprint of the rows
 * they read, so a changed plan, run or race never finds the answer from before it.
 *
 * @phpstan-type Following array{km_by_week: array<string, float>, longest_run_km: float}|null
 * @phpstan-type LaterRace array{race_date: string, long_run_km: float}|null
 */
final readonly class ForecastStore
{
    /** The tables whose rows for the athlete are read whole. {@see self::fingerprint()} reads planned sessions and runs apart. */
    private const array TABLES = [
        'fitness_anchors',
        'performance_evidence',
        'personal_records',
        'plan_adaptations',
        'race_goal_changes',
        'race_goals',
        'seasons',
        'training_preferences',
        'weekly_snapshots',
    ];

    /** What a page view or a finished season writes on the season row and no forecast reads. */
    private const array SEASON_STAMPS = [
        'block_goals_appended_at',
        'performance_state',
        'process_pct',
        'record_settled_at',
        'under_ready_noted_at',
        'updated_at',
    ];

    /** How far back a run's time in each zone is read. */
    private const int ZONE_WEEKS = 8;

    private const int KEPT_DAYS = 2;

    public function __construct(
        private PlanForecast $forecast,
        private LongRunReach $longRunReach,
        private ResolveActiveRaceAction $activeRace,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ResolveTrailingWeeksAction $trailingWeeks,
        private ResolveTrainingPreferenceAction $trainingPreference,
        private ResolveRecentLongestRunAction $recentLongestRun,
        private ResolveRecentEasyPaceAction $recentEasyPace,
        private ResolveDistanceRecordsAction $distanceRecords,
        private VdotEstimator $vdotEstimator,
    ) {
    }

    /** @return Following */
    public function following(User $user, Season $season, Carbon $today): ?array
    {
        /** @var Following */
        return $this->answer('following', $user, $season, $today, fn (): ?array => $this->forecast->following($user, $season, $today));
    }

    /** @return array{km: float, tapering: bool}|null {@see LongRunReach::shortfall()} */
    public function shortfall(User $user, Season $season, RaceGoal $race, Carbon $today): ?array
    {
        return LongRunReach::isMeasured($season, $race, $today)
            ? $this->longRunReach->shortfall($user, $season, $race, $today, $this->following($user, $season, $today))
            : null;
    }

    /**
     * The later race day already worked out for the athlete as they stand now, none being needed where
     * the longest run gets far enough. Never runs the forecast itself.
     *
     * @return array{answer: LaterRace}|null null when it still has to be worked out
     */
    public function knownLaterRace(User $user, Season $season, RaceGoal $race, Carbon $today): ?array
    {
        if (! LongRunReach::isMeasured($season, $race, $today)) {
            return ['answer' => null];
        }

        $state = self::state($user, $season, $today);
        /** @var array{answer: Following}|null $following */
        $following = Cache::get(self::key('following', $user, $state));
        if ($following === null) {
            return null;
        }
        if ($following['answer'] === null || $this->longRunReach->shortfall($user, $season, $race, $today, $following['answer']) === null) {
            return ['answer' => null];
        }

        /** @var array{answer: LaterRace}|null */
        return Cache::get(self::key('later-race', $user, $state));
    }

    /** Works out everything the Plan and Race pages ask of the forecast, where it is not known yet. */
    public function prepare(User $user, Season $season, RaceGoal $race, Carbon $today): void
    {
        $following = $this->following($user, $season, $today);
        if ($this->longRunReach->shortfall($user, $season, $race, $today, $following) !== null && LongRunReach::mayMove($race, $today)) {
            $this->answer('later-race', $user, $season, $today, fn (): ?array => $this->longRunReach->laterRace($user, $season, $race->fresh() ?? $race, $today));
        }
    }

    /**
     * @param  Closure(): (array<string, mixed>|null)  $workOut
     * @return array<string, mixed>|null
     */
    private function answer(string $question, User $user, Season $season, Carbon $today, Closure $workOut): ?array
    {
        $state = self::state($user, $season, $today);
        $key = self::key($question, $user, $state);
        /** @var array{answer: array<string, mixed>|null}|null $known */
        $known = Cache::get($key);
        if ($known !== null) {
            return $known['answer'];
        }

        $this->forgetReads($user);
        $answer = $workOut();
        if (self::state($user, $season, $today) === $state) {
            Cache::put($key, ['answer' => $answer], now()->addDays(self::KEPT_DAYS));
        }

        return $answer;
    }

    /** Drops what this request read before the fingerprint was taken, which may be older than the rows it names. */
    private function forgetReads(User $user): void
    {
        $this->activeRace->forget($user->id);
        $this->plannedSessions->forget($user->id);
        $this->trailingWeeks->forget($user->id);
        $this->trainingPreference->forget($user->id);
        $this->recentLongestRun->forget();
        $this->recentEasyPace->forget();
        $this->distanceRecords->forget($user->id);
        $this->vdotEstimator->forget($user);
    }

    private static function key(string $question, User $user, string $state): string
    {
        return "plan-forecast:{$question}:{$user->id}:{$state}";
    }

    private static function state(User $user, Season $season, Carbon $today): string
    {
        return hash('xxh128', serialize([RunningBuild::commit(), $today->toDateString(), self::withoutStamps($season->getAttributes()), self::fingerprint($user, $season, $today)]));
    }

    /**
     * @param  array<string, mixed>  $season
     * @return array<string, mixed>
     */
    private static function withoutStamps(array $season): array
    {
        return array_diff_key($season, array_flip(self::SEASON_STAMPS));
    }

    /** @return list<mixed> */
    private static function fingerprint(User $user, Season $season, Carbon $today): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[] = DB::table($table)->where('user_id', $user->id)->orderBy('id')->get()
                ->map(static fn (object $row): array => $table === 'seasons' ? self::withoutStamps((array) $row) : (array) $row)->all();
        }
        $since = $today->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(self::ZONE_WEEKS);

        return [
            ...$rows,
            PlannedSession::query()->where('user_id', $user->id)->where('date', '>=', $since->min($season->starts_at)->copy()->startOfWeek(Carbon::MONDAY)->toDateString())->orderBy('id')->toBase()->get()->map(static fn (object $row): array => (array) $row)->all(),
            (array) PlannedSession::query()->where('user_id', $user->id)->toBase()->selectRaw('count(*) as sessions, sum(crc32(concat(id, updated_at))) as versions')->first(),
            (array) ActivityDetail::query()->forUser($user->id)->toBase()
                ->selectRaw("count(*) as runs, sum(crc32(concat_ws('|', activity_details.id, activity_details.updated_at, start_date_local, distance, elapsed_time, moving_time, ifnull(whole_run_record_sec, '-'), ifnull(trimp_edwards, '-'), has_heartrate))) as versions")
                ->selectRaw('sum(if(start_date_local >= ?, crc32(stream_summary), 0)) as zones', [$since->toDateString()])
                ->first(),
        ];
    }
}
