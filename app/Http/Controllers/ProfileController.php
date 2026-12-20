<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Models\AI\Analysis;
use App\Models\PersonalRecord;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Actions\Run\Metrics\EstimateThresholdAction;
use App\Services\Gamification\SeasonPayloadBuilder;
use App\Services\Run\LifetimeStats;
use App\Services\Run\Metrics\TimeInZoneSummary;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\SeasonSummaryBuilder;
use App\Services\Run\Plan\WeekSessionTypesBuilder;
use App\Services\Run\Story\Temari;
use App\Services\Run\Story\Vibe;
use App\Services\AI\AnalysisType;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Enums\PrCategory;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * @var list<PrCategory>
     */
    private const array RECORD_CATEGORIES = [
        PrCategory::Km5,
        PrCategory::Km10,
        PrCategory::HalfMarathon,
        PrCategory::Marathon,
    ];

    public function __invoke(
        Request $request,
        LifetimeStats $lifetimeStats,
        VdotEstimator $vdotEstimator,
        EstimateThresholdAction $thresholdEstimator,
        TrainingPaceCalculator $trainingPaceCalculator,
        TimeInZoneSummary $timeInZoneSummary,
        SeasonService $seasonService,
        SeasonPayloadBuilder $seasonPayloadBuilder,
        SeasonSummaryBuilder $seasonSummaryBuilder,
        ResolveActiveRaceAction $activeRace,
        WeekSessionTypesBuilder $weekSessionTypes,
        Vibe $vibe,
        Temari $temari,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $today = Carbon::today();

        // Two requests serve this page: the initial render, then Inertia's
        // partial for the deferred props, which runs the whole action again.
        // Every prop is a closure so the partial resolves only what it asked
        // for, and the two that share the lifetime totals memoize them.
        $lifetime = null;
        $loadLifetime = function () use (&$lifetime, $lifetimeStats, $user): array {
            $lifetime ??= $lifetimeStats->forUser($user);

            return $lifetime;
        };

        // peekCurrent, never ensureCurrent: opening Profile must not create a
        // season or fire the grant side effects a Plan page load does.
        $season = null;
        $seasonResolved = false;
        $loadSeason = function () use (&$season, &$seasonResolved, $seasonService, $user, $today): ?Season {
            if (! $seasonResolved) {
                $season = $seasonService->peekCurrent($user, $today);
                $seasonResolved = true;
            }

            return $season;
        };

        return Inertia::render('Profile', [
            'identity' => fn (): array => [
                'name' => $user->name,
                'avatar_url' => $user->avatar_url,
                'first_run_at' => $loadLifetime()['first_run_at'],
                'member_since' => $user->created_at?->toIso8601String(),
                'strava_connected' => $user->stravaConnection !== null,
            ],
            'stats' => fn (): array => [
                'total_runs' => $loadLifetime()['total_runs'],
                'total_km' => $loadLifetime()['total_km'],
                'longest_run_km' => $loadLifetime()['longest_km'],
                'has_activity' => $loadLifetime()['has_activity'],
            ],
            'profileVoice' => fn (): array => $this->resolveProfileVoice($user),
            'mood' => fn (): string => $temari->moodForVibe($vibe->current($user, $today))->value,
            'records' => fn (): array => $this->records($user),
            'fitness' => Inertia::defer(fn (): ?array => $this->fitness($vdotEstimator, $thresholdEstimator, $trainingPaceCalculator, $weekSessionTypes, $user, $today, $activeRace)),
            'timeInZone' => Inertia::defer(fn (): ?array => $timeInZoneSummary->forUser($user, $today) ?: null),
            'season' => Inertia::defer(fn (): ?array => $seasonPayloadBuilder->profileSeasonPayload($user, $loadSeason(), $today)),
            'seasonWeeks' => Inertia::defer(function () use ($loadSeason, $seasonSummaryBuilder, $user, $today): ?array {
                $season = $loadSeason();

                return $season instanceof Season ? $seasonSummaryBuilder->build($user, $season, $today) : null;
            }),
        ]);
    }

    /**
     * @return array{vdot: float|null, quality_vdot: float|null, vdot_source: array{category: string, set_at: string, stale: bool, confidence: string, evidence_id: int|null, evidence_kind: string|null, distance_m: int|null, corroborating_quality_count: int, quality_category: string|null, quality_set_at: string|null, quality_evidence_kind: string|null, quality_distance_m: int|null}|null, threshold_pace_sec: float|null, threshold_confidence: string|null, training_paces: array{easy: int, marathon: int, threshold: int, interval: int}|null, week_sessions: list<array{weekday: string, session_type: string, distance_km: float, is_today: bool}>}|null
     */
    private function fitness(VdotEstimator $vdotEstimator, EstimateThresholdAction $thresholdEstimator, TrainingPaceCalculator $trainingPaceCalculator, WeekSessionTypesBuilder $weekSessionTypes, User $user, Carbon $today, ResolveActiveRaceAction $activeRace): ?array
    {
        $vdot = $vdotEstimator->estimate($user);
        $threshold = $thresholdEstimator($user);

        if ($vdot === null && $threshold === null) {
            return null;
        }

        $paces = $trainingPaceCalculator->fromVdotResult($vdot);
        $race = $activeRace($user->id);
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;

        return [
            'vdot' => $vdot['vdot'] ?? null,
            'quality_vdot' => $vdot['quality_vdot'] ?? null,
            'vdot_source' => $vdot === null ? null : VdotEstimator::sourceSummary($vdot),
            'threshold_pace_sec' => $threshold['pace_sec'] ?? null,
            'threshold_confidence' => $threshold['confidence'] ?? null,
            'training_paces' => $paces,
            'week_sessions' => $weekSessionTypes->forUser($user, $today, $paces, $raceDistanceM),
        ];
    }

    /**
     * @return array{id: int|null, status: string, content: string|null, type: string, subject_type: string, subject_id: int, discriminator: string|null}
     */
    private function resolveProfileVoice(User $user): array
    {
        // Cache the voice per ISO week — the mood mix behind it doesn't shift by
        // the hour, and the narrator pulls 12 weeks of history regardless.
        $discriminator = AnalysisType::currentIsoWeek();
        $subjectType = AnalysisType::PROFILE_VOICE_SUBJECT_TYPE;

        $row = Analysis::query()
            ->forSubject($subjectType, $user->id, AnalysisType::ProfileVoice, $discriminator)
            ->first();

        return Analysis::toPayload($row, AnalysisType::ProfileVoice, $subjectType, $user->id, $discriminator);
    }

    /**
     * @return list<array{category: string, value_sec: float|null, set_at: string|null}>
     */
    private function records(User $user): array
    {
        $records = PersonalRecord::query()
            ->where('user_id', $user->id)
            ->whereIn('category', self::RECORD_CATEGORIES)
            ->get()
            ->keyBy(fn (PersonalRecord $record): string => $record->category->value);

        return array_map(fn (PrCategory $category): array => [
            'category' => $category->value,
            'value_sec' => $records->get($category->value)?->value_sec,
            'set_at' => $records->get($category->value)?->set_at->toDateString(),
        ], self::RECORD_CATEGORIES);
    }
}
