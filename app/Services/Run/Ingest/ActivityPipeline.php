<?php

declare(strict_types=1);

namespace App\Services\Run\Ingest;

use App\Services\Weather\WeatherSnapshot;
use App\Actions\AI\SettleEarlyNarrationAction;
use App\Actions\Gamification\DetectActivityMilestonesAction;
use App\Actions\Run\DeleteIngestedRunAction;
use App\Enums\IngestState;
use App\Enums\StravaReadPriority;
use App\Enums\StravaReadSource;
use App\Events\ActivityIngested;
use App\Jobs\Geo\ResolveActivityLocationJob;
use App\Jobs\Run\MatchRouteJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\ActivityStream;
use App\Models\StravaConnection;
use App\Models\User;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Metrics\HeartRateZones;
use App\Services\Run\Metrics\StreamSummary;
use App\Services\Run\Metrics\TrainingLoad;
use App\Services\Run\Metrics\WeeklyAggregator;
use App\Services\Run\Plan\PlanRecalibrationDispatch;
use App\Services\Run\Plan\RecalibratedSummaries;
use App\Services\Run\Story\RunCardFactory;
use App\Services\Run\Story\Temari;
use App\Services\Strava\Exceptions\StravaCircuitOpenException;
use App\Services\Strava\Exceptions\StravaConnectionRevokedException;
use App\Services\Strava\Exceptions\StravaRateLimitedException;
use App\Services\Strava\Exceptions\StravaTokenRefreshFailedException;
use App\Services\Strava\Exceptions\StravaTokenRefreshTransientException;
use App\Services\Strava\RunSportType;
use App\Services\Strava\StravaClient;
use App\Support\Config\AppConfig;
use App\Support\Config\AppConfigKey;
use App\Services\Weather\OpenMeteoClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

// Idempotent: re-running refreshes all artifacts. Each compute step is
// best-effort — one failure (no HR stream, weather API down) doesn't
// block the others.
class ActivityPipeline
{
    public function __construct(
        private readonly StravaClient $client,
        private readonly StreamAnalysis $streamAnalysis,
        private readonly TrainingLoad $trainingLoad,
        private readonly PersonalRecords $personalRecords,
        private readonly OpenMeteoClient $weather,
        private readonly RunCardFactory $cardFactory,
        private readonly Temari $temari,
        private readonly WeeklyAggregator $weeklyAggregator,
        private readonly DetectActivityMilestonesAction $milestoneDetector,
        private readonly AppConfig $config,
        private readonly HydrationBacklog $backlog,
        private readonly SettleEarlyNarrationAction $settleEarlyNarration,
        private readonly DeleteIngestedRunAction $deleteIngestedRun,
    ) {
    }

    public function ingest(Activity $activity, StravaReadSource $source = StravaReadSource::IngestSweep, StravaReadPriority $priority = StravaReadPriority::Live): void
    {
        if ($activity->user->is_demo || $this->stravaIngestDisabled()) {
            return;
        }

        $connection = $activity->user->stravaConnection;
        if ($connection === null) {
            Log::warning('ingest skipped — user has no Strava connection', [
                'activity_id' => $activity->id,
            ]);

            return;
        }

        $credentialVersion = $connection->credential_version;

        try {
            $detail = $this->client
                ->get($connection, "/activities/{$activity->strava_external_id}", $source, $priority)
                ->json();
        } catch (StravaRateLimitedException|StravaCircuitOpenException|ConnectionException $e) {
            // Rethrow rather than retry here: IngestActivityJob re-queues with its
            // own exponential backoff.
            throw $e;
        } catch (StravaConnectionRevokedException|StravaTokenRefreshFailedException $e) {
            $this->markConnectionRevoked($activity, $connection, $credentialVersion, $e);

            return;
        } catch (StravaTokenRefreshTransientException $e) {
            // A momentary token-endpoint blip (401 / 429 / 5xx / timeout) is not a
            // deauthorization: rethrow so IngestActivityJob retries with backoff
            // instead of revoking a healthy connection.
            throw $e;
        } catch (Throwable $e) {
            $this->settleIfGaveUp($activity, $this->handleDetailFailure($activity, $e));

            return;
        }

        if (! is_array($detail)) {
            $this->settleIfGaveUp($activity, $this->handleDetailFailure($activity, new RuntimeException('Strava returned non-array detail')));

            return;
        }

        /** @var array<string, mixed> $detail */
        if (RunSportType::isExplicitlyNotRun($detail)) {
            $this->rejectNonRunUpload($activity, $detail);

            return;
        }

        $detailModel = $this->storeDetail($activity, $detail);

        $streams = $this->fetchStreams($activity, $connection, $source, $priority);
        if ($streams !== null) {
            $this->storeStreams($activity, $streams);
            RecalibratedSummaries::forget($activity->id);
        }

        $this->computeAndStoreSummary($activity, $detailModel, $streams);
        $this->lookupWeather($detailModel);

        // A run whose older history (within past-you's reach) hasn't hydrated
        // yet would mint a PR off an incomplete past — every early run would
        // look like a best. Deferred here, made whole by
        // SettleEarlyNarrationAction once that history lands.
        $deferPrDetection = $detailModel->start_date_local !== null
            && $this->backlog->awaitsOlderHydration($activity->user_id, $detailModel->start_date_local);

        // Wrapped in a transaction so analyzed_at rolls back with the story layer:
        // a PR / card / Temari / milestone throw must leave the stub drainable,
        // never stranded "analyzed" with a half-built story and no AI cascade.
        DB::transaction(function () use ($activity, $detailModel, $deferPrDetection): void {
            $activity->update([
                'analyzed_at' => now(),
                'ingest_state' => IngestState::Detailed,
                'detail_fail_count' => 0,
            ]);

            if ($activity->personalRecords()->exists()) {
                $this->personalRecords->rebuildForUser($activity->user);
                $newPrCategories = [];
            } elseif ($deferPrDetection) {
                $this->personalRecords->storeWholeRunRecords($activity->user);
                $newPrCategories = [];
            } else {
                $newPrCategories = $this->personalRecords->detectAndStore($activity, $detailModel);
            }

            // Story layer must run after PR detection — Temari mood reads PR rows.
            $this->cardFactory->build($activity, $detailModel);
            $this->temari->postRunLine($activity, $detailModel);
            ($this->milestoneDetector)($activity, $detailModel, $newPrCategories);
        });

        ($this->settleEarlyNarration)($activity->user, $detailModel->start_date_local);
        $this->dispatchIngestedEvent($activity);
        $this->scheduleLocationResolution($detailModel);
        MatchRouteJob::dispatch($activity->id)->afterCommit();
    }

    /**
     * Fired only once the transaction above commits: a story-layer throw rolls
     * analyzed_at back too, so a half-ingested run must never reach the AI fan-out.
     */
    private function dispatchIngestedEvent(Activity $activity): void
    {
        ActivityIngested::dispatch($activity->id);
    }

    /**
     * Reverse-geocodes the start point so location_name is populated for GPS
     * runs; skipped for non-GPS activities (treadmill / manual). Dispatched
     * afterCommit so the queued job never reads a detail row the rolled-back
     * transaction never wrote — geo:backfill-locations catches transient misses.
     */
    private function scheduleLocationResolution(ActivityDetail $detail): void
    {
        if ($detail->start_lat === null || $detail->start_lng === null) {
            return;
        }

        ResolveActivityLocationJob::dispatch($detail->id)->afterCommit();
    }

    /**
     * Strava kill-switch, checked on the ingest side: leaves the stub pending
     * (analyzed_at stays null) so the drain resumes once re-enabled.
     */
    private function stravaIngestDisabled(): bool
    {
        return ! $this->config->boolean(AppConfigKey::StravaEnabled);
    }

    /**
     * A 401, or a permanently rejected refresh token, means the athlete
     * deauthorized Strava. detail_fail_count is deliberately left untouched —
     * a revocation is not the activity's fault and must not burn its retry
     * budget (mirrors SyncActivitiesJob).
     */
    private function markConnectionRevoked(Activity $activity, StravaConnection $connection, int $credentialVersion, Throwable $e): void
    {
        $revoked = $connection->markRevoked(expectedCredentialVersion: $credentialVersion, stravaRejected: true);
        Log::log($revoked ? 'warning' : 'info', $revoked
            ? 'ingest revoked connection after Strava auth failure'
            : 'ingest ignored a stale Strava auth failure after credentials changed', [
            'activity_id' => $activity->id,
            'reason' => $e->getMessage(),
        ]);
    }

    /**
     * Rejects a non-run upload (the webhook fires for every activity type) before it mints a
     * PR / card / weekly snapshot or bills the AI narrator. A run later re-typed on Strava heals
     * like a delete.
     *
     * @param  array<string, mixed>  $detail
     */
    private function rejectNonRunUpload(Activity $activity, array $detail): void
    {
        Log::info('ingest dropped a non-run activity', [
            'activity_id' => $activity->id,
            'sport_type' => $detail['sport_type'] ?? $detail['type'] ?? null,
        ]);
        $user = $activity->user;
        if ($activity->detail()->exists()) {
            ($this->deleteIngestedRun)($activity);
        } else {
            $activity->delete();
        }
        ($this->settleEarlyNarration)($user);
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function storeDetail(Activity $activity, array $detail): ActivityDetail
    {
        $store = static fn (): ActivityDetail => DB::transaction(static function () use ($activity, $detail): ActivityDetail {
            $stored = ActivityDetail::query()->updateOrCreate(
                ['activity_id' => $activity->id],
                StravaDetailMapper::detail($detail),
            );
            RecalibratedSummaries::forget($activity->id);

            return $stored;
        }, RecalibratedSummaries::DEADLOCK_ATTEMPTS);

        try {
            return $store();
        } catch (UniqueConstraintViolationException) {
            // A sync inserted the row after this transaction's snapshot; only a new transaction can see it.
            return $store();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchStreams(Activity $activity, StravaConnection $connection, StravaReadSource $source, StravaReadPriority $priority): ?array
    {
        try {
            $streams = $this->client
                ->get($connection, "/activities/{$activity->strava_external_id}/streams", $source, $priority, [
                    'keys' => 'time,distance,heartrate,cadence,velocity_smooth,altitude,latlng,grade_smooth',
                    'key_by_type' => 'true',
                ])
                ->json();
            if (! is_array($streams)) {
                return null;
            }

            /** @var array<string, mixed> $streams */
            return $streams;
        } catch (StravaRateLimitedException|StravaCircuitOpenException|ConnectionException $e) {
            // The detail is already stored; re-queue the job rather than
            // silently drop the streams.
            throw $e;
        } catch (RequestException $e) {
            // Streams are best-effort: 404 (no streams, e.g. treadmill/manual)
            // and other 4xx/5xx alike just log and continue without them.
            Log::info('streams fetch failed (non-fatal)', [
                'activity_id' => $activity->id,
                'status' => $e->response->status(),
                'error' => $e->getMessage(),
            ]);

            return null;
        } catch (Throwable $e) {
            Log::info('streams fetch failed (non-fatal)', [
                'activity_id' => $activity->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Pull the HTTP status off a failed Strava request, when the throwable
     * carries one. Non-HTTP throwables (transport errors, runtime guards)
     * return null and are treated as transient.
     */
    private function httpStatus(Throwable $reason): ?int
    {
        if ($reason instanceof RequestException) {
            return $reason->response->status();
        }

        return null;
    }

    /**
     * 404 (deleted) / 403 (unshared) etc. — permanent, no amount of retrying
     * recovers it, unlike a transient 5xx or transport error.
     */
    private function isPermanentClientError(?int $status): bool
    {
        return $status !== null && $status >= 400 && $status < 500;
    }

    /**
     * @param  array<string, mixed>  $streams
     */
    private function storeStreams(Activity $activity, array $streams): void
    {
        ActivityStream::query()->updateOrCreate(
            ['activity_id' => $activity->id],
            ['data' => $streams],
        );
    }

    /**
     * Raise the athlete's max HR when their own history beats it. The ceiling is the highest
     * plausible `max_heartrate` across the whole history, so ingest order does not matter.
     *
     * Zones are re-derived only for a profile the athlete never spoke for; a `strava` or `manual`
     * source is left alone.
     */
    private function reconcileMaxHeartRate(Activity $activity): void
    {
        $user = $activity->user;
        $observed = $this->highestPlausibleMaxHr($user);

        if ($observed === null) {
            return;
        }

        $profile = $user->runnerProfile;

        // Most athletes have no profile row (one only exists after a manual edit
        // or a Strava sync with custom zones), so compare against the effective
        // default too — keying off the row alone would leave that majority
        // never corrected.
        $currentMax = $profile->max_hr ?? config()->integer('runner.max_hr');
        if ($observed <= $currentMax) {
            return;
        }

        $restingHr = $profile->resting_hr ?? config()->integer('runner.resting_hr');

        if ($profile === null) {
            $user->runnerProfile()->create([
                'source' => 'observed',
                'max_hr' => $observed,
                'resting_hr' => $restingHr,
                'hr_zones' => HeartRateZones::derive($observed, $restingHr),
                'optimal_cadence_spm' => config()->integer('runner.optimal_cadence_spm'),
            ]);

            // The relation cached a null before the row existed.
            $user->unsetRelation('runnerProfile');
            PlanRecalibrationDispatch::forUserId($user->id);

            return;
        }

        // Updating in place keeps the loaded relation current, so the zone read
        // that follows sees the new bands without another query.
        $profile->update($profile->hasExplicitZones()
            ? ['max_hr' => $observed]
            : ['max_hr' => $observed, 'hr_zones' => HeartRateZones::derive($observed, $restingHr)]);
        PlanRecalibrationDispatch::forUserId($user->id);
    }

    /**
     * The athlete's highest believable peak across their whole history. Not AnalyzedScope-guarded:
     * it runs before the current activity's own `analyzed_at` is set.
     */
    private function highestPlausibleMaxHr(User $user): ?int
    {
        $max = ActivityDetail::query()
            ->join('activities', 'activities.id', '=', 'activity_details.activity_id')
            ->where('activities.user_id', $user->id)
            ->whereBetween('activity_details.max_heartrate', [HeartRateZones::MIN_MAX_HR, HeartRateZones::MAX_MAX_HR])
            ->max('activity_details.max_heartrate');
        assert($max === null || is_numeric($max));

        return $max === null ? null : (int) round((float) $max);
    }

    /**
     * @param  array<string, mixed>|null  $streams
     */
    private function computeAndStoreSummary(Activity $activity, ActivityDetail $detail, ?array $streams): void
    {
        if ($streams === null) {
            return;
        }

        $this->reconcileMaxHeartRate($activity);

        DB::transaction(function () use ($activity, $detail, $streams): void {
            $current = ActivityDetail::query()->whereKey($detail->id)->lockForUpdate()->first();
            if ($current === null) {
                return;
            }
            $detail->setRawAttributes($current->getAttributes(), sync: true);

            // Not $detail->activity: during ingest the row is still a stub, and
            // AnalyzedScope would resolve that belongsTo to null.
            $detail->update($this->summaryFor($activity->user, $detail, $streams));
        }, RecalibratedSummaries::DEADLOCK_ATTEMPTS);
    }

    /**
     * What the run's streams say under the athlete's current heart-rate zones. Writes nothing.
     *
     * @param  array<string, mixed>  $streams
     * @return array{stream_summary: array<string, mixed>|null, trimp_edwards: float|null}
     */
    public function summaryFor(User $user, ActivityDetail $detail, array $streams): array
    {
        $profile = $user->hrProfile();

        $summary = $this->streamAnalysis->compute(
            $streams,
            $profile['hr_zones'],
            is_array($detail->splits_metric) ? $detail->splits_metric : null,
            $profile['optimal_cadence_spm'],
            $detail->distance,
            $detail->laps(),
        );

        $minutesInZone = StreamSummary::fromArray($summary)->zoneMinutes();

        return [
            'stream_summary' => $summary === [] ? null : $summary,
            'trimp_edwards' => $minutesInZone !== null ? $this->trainingLoad->edwardsTrimp($minutesInZone) : null,
        ];
    }

    /**
     * Recompute a single activity's `stream_summary` / `trimp_edwards` from its already-stored
     * streams using the user's current heart-rate zones, then rebuild that week's snapshot forward.
     * Makes no Strava HTTP calls; no-op when the activity has no stored streams or detail row.
     *
     * `$rebuildAggregates` is for batch callers to switch off and roll the snapshots once at the end.
     */
    public function recomputeSummary(Activity $activity, bool $rebuildAggregates = true): void
    {
        $detail = $activity->detail;
        $stream = $activity->stream;
        if ($detail === null || $stream === null || $stream->data === []) {
            return;
        }

        $this->computeAndStoreSummary($activity, $detail, $stream->data);

        if ($rebuildAggregates && $detail->start_date_local !== null) {
            $this->weeklyAggregator->rebuildForwardFrom($activity->user, $detail->start_date_local);
        }
    }

    /**
     * Best-effort weather lookup. If either coords or start time are missing,
     * no weather is stored.
     */
    private function lookupWeather(ActivityDetail $detail): void
    {
        if ($detail->start_lat === null || $detail->start_lng === null || $detail->start_date_local === null) {
            return;
        }

        $startedAt = CarbonImmutable::instance($detail->start_date_local);

        try {
            $snapshot = $this->weather->fetchForActivity(
                (float) $detail->start_lat,
                (float) $detail->start_lng,
                $startedAt,
                $detail->elapsed_time ?? 0,
            );
        } catch (Throwable $e) {
            // Best-effort (see class header): must never block ingest, or the
            // activity is left an un-ingestable stub forever.
            Log::warning('weather lookup failed (non-fatal)', [
                'activity_id' => $detail->activity_id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if (!$snapshot instanceof WeatherSnapshot) {
            return;
        }

        $detail->update($snapshot->toActivityDetailAttributes());
    }

    /**
     * @return bool  whether this attempt gave up for good (detail_fail_count
     *               reached {@see Activity::MAX_DETAIL_FETCH_ATTEMPTS}), which
     *               can leave the athlete's backlog empty.
     */
    private function handleDetailFailure(Activity $activity, Throwable $reason): bool
    {
        $status = $this->httpStatus($reason);
        $count = $activity->detail_fail_count + 1;

        if ($this->isPermanentClientError($status) && $activity->detail()->doesntExist()) {
            $activity->delete();
            Log::info('detail fetch hit a permanent 4xx; deleted the stub', [
                'activity_id' => $activity->id,
                'status' => $status,
                'reason' => $reason->getMessage(),
            ]);

            return true;
        }

        if ($this->isPermanentClientError($status)) {
            $activity->update([
                'detail_fail_count' => $count,
                'analyzed_at' => now(),
            ]);
            Log::info('detail fetch hit a permanent 4xx; marking handled', [
                'activity_id' => $activity->id,
                'status' => $status,
                'reason' => $reason->getMessage(),
            ]);

            return $count >= Activity::MAX_DETAIL_FETCH_ATTEMPTS;
        }

        if ($count >= Activity::MAX_DETAIL_FETCH_ATTEMPTS) {
            $activity->update([
                'detail_fail_count' => $count,
                'analyzed_at' => now(),
            ]);
            Log::warning('detail fetch giving up after max attempts', [
                'activity_id' => $activity->id,
                'attempts' => $count,
                'reason' => $reason->getMessage(),
            ]);

            return true;
        }

        $activity->update(['detail_fail_count' => $count]);
        Log::info('detail fetch failed; will retry on next run', [
            'activity_id' => $activity->id,
            'attempts' => $count,
            'reason' => $reason->getMessage(),
        ]);

        return false;
    }

    /**
     * A give-up removes the activity from the backlog same as a success would
     * — see {@see SettleEarlyNarrationAction}.
     */
    private function settleIfGaveUp(Activity $activity, bool $gaveUp): void
    {
        if ($gaveUp) {
            ($this->settleEarlyNarration)($activity->user);
        }
    }
}
