<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Effort;
use App\Jobs\Geo\ResolveActivityLocationJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\RunCard;
use App\Models\StoryLine;
use App\Models\User;
use App\Services\AI\AnalysisType;
use App\Services\AI\Narrators\NarrationContent;
use App\Services\Run\Ingest\DetailHydrator;
use App\Services\Run\Metrics\PrBibResolver;
use App\Services\Run\Metrics\RunHardMinutes;
use App\Services\Run\Metrics\RunEffort;
use App\Services\Run\Plan\PacingReview;
use App\Services\Run\Story\Card\CardFacts;
use App\Services\Run\Story\CardPresenter;
use App\Services\Run\Story\PastYouDuelBuilder;
use App\Services\Run\Story\PastYouMatcher;
use App\Services\Run\Story\SameRouteBuilder;
use App\Services\Run\Story\Temari;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class RunController extends Controller
{
    private const array RUN_INSIGHT_TYPES = [
        AnalysisType::PostRunSpeech,
        AnalysisType::RunInsight,
    ];

    /**
     * How long one run-detail view reserves the right to re-dispatch a location
     * resolve. `ShouldBeUnique` only dedupes while the job is queued or running,
     * so this guard covers the gap after a transient Nominatim miss finishes
     * without stamping `location_resolved_at`. Matched to the job's own
     * `uniqueFor`.
     */
    private const int LOCATION_DISPATCH_GUARD_SECONDS = 600;

    private const array ACTIVITY_FIELDS = ['id', 'user_id', 'strava_external_id', 'analyzed_at', 'ingest_state'];

    private const array DETAIL_FIELDS = [
        'id',
        'activity_id',
        'name',
        'start_date_local',
        'distance',
        'elapsed_time',
        'total_elevation_gain',
        'average_heartrate',
        'max_heartrate',
        'average_cadence',
        'trimp_edwards',
        'perceived_effort',
        'workout_type',
        'location_name',
        'location_country',
        'weather_temp_c',
        'weather_temp_max_c',
        'weather_humidity_pct',
        'weather_dew_point_c',
        'weather_apparent_temp_c',
        'weather_rain_detected',
        'weather_wind_speed_kmh',
        'weather_wind_gust_kmh',
        'weather_wind_direction_deg',
        'weather_rain_is_forecast',
        'summary_polyline',
        'stream_summary',
    ];

    private const array UNREAD_STREAM_SUMMARY_KEYS = ['steady_effort_hr_drift_bpm', 'drift_metric_version', 'high_hr_sec_by_gap_pace'];

    private const array UNREAD_PER_KM_KEYS = ['distance_m', 'elapsed_sec', 'high_hr_sec_by_gap_pace'];

    public function show(Request $request, Activity $activity, PastYouMatcher $matcher, CardPresenter $cards, DetailHydrator $hydrator, PastYouDuelBuilder $duelBuilder, PrBibResolver $prBib, RunHardMinutes $hardMinutes, SameRouteBuilder $sameRoute): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->can('view', $activity), 404);

        $activity->loadMissing(['detail', 'runCard']);
        $detail = $activity->detail;
        abort_if($detail === null, 404, 'Activity not yet analyzed.');

        $awaitingDetail = $hydrator->hydrate($activity->id);

        if ($detail->start_lat !== null
            && $detail->location_resolved_at === null
            && Cache::lock("geo:resolve-dispatch:{$detail->id}", self::LOCATION_DISPATCH_GUARD_SECONDS)->get()) {
            ResolveActivityLocationJob::dispatch($detail->id);
        }

        // Lazy, not deferred: a closure only skips work on a partial reload
        // that doesn't name it, and still runs on first paint. Memoized, since
        // the insight props plus the notification cooldown all read it.
        /** @var Collection<string, Analysis>|null $loadedAnalyses */
        $loadedAnalyses = null;
        $loadAnalyses = function () use ($activity, &$loadedAnalyses): Collection {
            return $loadedAnalyses ??= Analysis::query()
                ->where('subject_type', Activity::class)
                ->where('subject_id', $activity->id)
                ->whereIn('analysis_type', self::RUN_INSIGHT_TYPES)
                ->get()
                ->keyBy(fn (Analysis $row): string => $row->analysis_type->value);
        };

        $payloadFor = fn (AnalysisType $type): array => Analysis::toPayload(
            $loadAnalyses()->get($type->value),
            $type,
            Activity::class,
            $activity->id,
        );

        $viewedEffort = null;
        $effortFor = function () use ($user, $activity, $detail, &$viewedEffort): Effort {
            return $viewedEffort ??= RunEffort::forDetails($user->id, collect([$detail]))[$activity->id] ?? Effort::Unknown;
        };

        return Inertia::render('Runs/Show', [
            // `activity` is already hydrated for the 404 guards above, so a
            // closure would defer nothing.
            'activity' => Arr::only($activity->withoutRelations()->toArray(), self::ACTIVITY_FIELDS),
            // Closured so a poll reloading only the insight props skips the effort lookup.
            'detail' => fn (): array => [
                ...$this->detailPayload($detail),
                'effort' => $effortFor()->value,
            ],
            // True only when this view queued the deeper fetch, so the notice
            // promising "it fills itself in" is never shown to a run nothing is
            // coming for (demo data, a revoked connection, an already-detailed row).
            'awaitingDetail' => $awaitingDetail,
            'card' => fn (): ?array => $this->cardPayload($cards, $activity->runCard, $user, $effortFor, $loadAnalyses()->get(AnalysisType::PostRunSpeech->value)?->narration()),
            'storyLine' => fn (): ?StoryLine => StoryLine::query()
                ->where('activity_id', $activity->id)
                ->where('kind', StoryLine::KIND_POST_RUN)
                ->first()
                ?->makeHidden(['created_at', 'updated_at']),
            // Backend-computed mood for the (rare) window before the post-run
            // StoryLine lands, so the detail mascot matches the share card
            // instead of diverging into a frontend heuristic.
            'moodFallback' => fn (): string => Temari::moodForActivityOrDefault($activity)->value,
            // Per-activity narration is a connected + chained kind: only the chain
            // head (the user's latest run) may regenerate ("Reread"); historical
            // runs are resume-only, so re-narrating mid-history can't desync the
            // later runs that quoted their old narrative.
            'isChainHead' => fn (): bool => Activity::latestIdForUser($user->id) === $activity->id,
            'speechAnalysis' => fn (): array => [
                ...$payloadFor(AnalysisType::PostRunSpeech),
                'claims' => $loadAnalyses()->get(AnalysisType::PostRunSpeech->value)?->narration()?->claims,
            ],
            'runInsight' => fn (): array => $payloadFor(AnalysisType::RunInsight),
            'pastYou' => function () use ($matcher, $hydrator, $activity, $detail, $effortFor, $duelBuilder): ?array {
                $match = $matcher->findMatchContext($activity, $detail);
                if ($match !== null) {
                    $hydrator->hydrate($match['past_activity_id']);
                    $match['effort'] = $effortFor()->value;
                    $pastDetail = ActivityDetail::query()
                        ->where('activity_id', $match['past_activity_id'])
                        ->first();
                    $match['duel'] = $pastDetail === null ? null : $duelBuilder->build($detail, $pastDetail);
                }

                return $match;
            },
            'sameRoute' => fn (): ?array => $sameRoute->build($activity),
            'prBib' => fn (): ?array => $prBib->resolve($activity, $detail),
            'hardMinutes' => fn (): ?array => $hardMinutes->for($user, $detail),
            'pacingReview' => fn (): ?array => PacingReview::for($user, $detail),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(ActivityDetail $detail): array
    {
        $payload = Arr::only($detail->toArray(), self::DETAIL_FIELDS);
        $payload['ran_hot'] = $detail->ranHot();
        $summary = $payload['stream_summary'] ?? null;

        if (is_array($summary)) {
            $summary = Arr::except($summary, self::UNREAD_STREAM_SUMMARY_KEYS);
            if (is_array($summary['per_km'] ?? null)) {
                $summary['per_km'] = array_map(
                    function (mixed $km): array {
                        assert(is_array($km));

                        return Arr::except($km, self::UNREAD_PER_KM_KEYS);
                    },
                    $summary['per_km'],
                );
            }
            $payload['stream_summary'] = $summary;
        }

        return $payload;
    }

    /**
     * @param  Closure(): Effort  $effortFor
     * @return array<string, mixed>|null
     */
    private function cardPayload(CardPresenter $cards, ?RunCard $card, User $user, Closure $effortFor, ?NarrationContent $speech): ?array
    {
        if (!$card instanceof RunCard) {
            return null;
        }

        return [
            ...$cards->base($card),
            'facts' => CardFacts::from($card, $effortFor(), $speech?->shareLine())->toArray(),
            'edition' => $cards->edition($card, $user->id),
            'public_share_url' => route('activities.show', ['activity' => $card->activity_id]),
        ];
    }
}
