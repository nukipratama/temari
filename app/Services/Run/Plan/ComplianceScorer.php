<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\IntentVerdict;
use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Enums\TimeTrialOutcome;
use App\Enums\PaceBand;
use App\Enums\SegmentKey;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\ActivityStream;
use App\Models\PlannedSession;
use App\Models\PlanAdaptation;
use App\Models\RecommendationRevision;
use App\Models\User;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Turns {@see PlannedSession} rows into the verdict each one needs written
 * back. Shared by the daily `plan:score-compliance` pass, which judges every
 * past-due row at once, and by ingest, which judges the single day a run
 * just landed on.
 *
 * The trailing-week context is why this is one class: {@see PlanRenderer::weekPhasesAndMultipliers()}
 * must not read a lone week as an isolated week 1.
 *
 * @phpstan-import-type Segment from RecommendationRevision
 */
final readonly class ComplianceScorer
{
    private const array STRONG_CONCERN_REASONS = ['severe_fatigue_or_soreness_reported', 'concerning_pain_reported', 'illness_reported'];

    public function __construct(
        private SessionMatcher $sessionMatcher,
        private TrainingBaseline $baseline,
        private RecommendationHistory $recommendationHistory,
        private VdotEstimator $vdotEstimator,
        private TrainingPaceCalculator $paceCalculator,
    ) {
    }

    /**
     * Each day is measured against the baseline as it stood that day, not today's.
     * `score` carries the session's intent as well as its distance;
     * `distance_score` is the distance ratio alone, and `intent` is null on a
     * day that was never credited.
     *
     * @param  Collection<int, PlannedSession>  $rows  the rows to judge
     * @return array<string, array{status: PlannedSessionStatus, score: int|null, ran_anyway: bool, distance_score: int|null, prescribed_km: float|null, unfloored_km: float|null, intent: array{verdict: IntentVerdict, evidence: array<string, int|float|string>}|null}>  Y-m-d => verdict
     */
    public function verdictsFor(User $user, Collection $rows, Carbon $today): array
    {
        $first = $rows->first();
        if ($first === null) {
            return [];
        }

        $rangeStart = $first->date->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(PlanRenderer::HISTORY_WEEKS);
        // A run's own local date can read a calendar day ahead of the server's,
        // for an athlete east of the app's timezone just after their midnight.
        $rangeEnd = $rows->pluck('date')->max();
        assert($rangeEnd === null || $rangeEnd instanceof Carbon);
        if (!$rangeEnd instanceof Carbon || $rangeEnd->lessThan($today)) {
            $rangeEnd = $today;
        }

        $contextRows = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$rangeStart->toDateString(), $rangeEnd->copy()->endOfWeek(Carbon::SUNDAY)->toDateString()])
            ->orderBy('date')
            ->get();

        $longRunKmByDate = [];
        $kmByBaseline = [];
        $unflooredByBaseline = [];
        $plannedKmByDate = [];
        $unflooredKmByDate = [];
        $effectiveByDate = [];
        $recommendationsByDate = [];
        $declaredAfterRunDates = [];
        $runsByDate = $this->runsByDate($user, $first->date, $rangeEnd);
        $shownByActivity = $this->recommendationHistory->beforeRuns($user->id, array_merge(...array_values($runsByDate)));
        $overriddenAt = self::overriddenAtByDate($user, $rows);
        foreach ($rows as $row) {
            $date = $row->date->toDateString();
            $baselineData = $longRunKmByDate[$date] ??= $this->baseline->forUser($user, $row->date);
            $longRunKm = (float) $baselineData['long_run_km'];
            $cap = $baselineData['long_run_cap_km'];
            $progressionCapKm = (float) $baselineData['long_run_progression_cap_km'];
            $selfScaled = $baselineData['self_scaled'];
            $easyFloorKm = $baselineData['easy_floor_km'];
            $unfloored = $unflooredByBaseline["{$longRunKm}:{$cap->key()}:{$progressionCapKm}:{$selfScaled}:{$easyFloorKm}"] ??= PlanRenderer::unflooredKmByDate($contextRows, $baselineData);
            $unflooredKmByDate[$date] = $unfloored[$date] ?? null;
            $anchor = collect($runsByDate[$date] ?? [])->sortByDesc('distance')->first();
            if ($row->made_up_from_id !== null && ! self::madeUpSessionShownFirst($row, $runsByDate[$date] ?? [], $shownByActivity)) {
                $declaredAfterRunDates[$date] = true;
            }
            $recommendation = $anchor === null || $row->race_moved_ran_km !== null || $row->made_up_on !== null || isset($declaredAfterRunDates[$date]) ? null : ($shownByActivity[$anchor->id] ?? null);
            if ($recommendation !== null && isset($overriddenAt[$date]) && $recommendation->getRawOriginal('shown_at') < $overriddenAt[$date]) {
                $recommendation = null;
            }
            if ($recommendation !== null) {
                $recommendationsByDate[$date] = $recommendation;
                $snapshot = clone $row;
                $snapshot->session_type = SessionType::from($recommendation->effective['session_type']);
                $snapshot->clamped_km = null;
                $snapshot->eased_pace_sec_per_km = null;
                $plannedKmByDate[$date] = (float) $recommendation->effective['distance_km'];
                $effectiveByDate[$date] = EffectiveSession::of($snapshot, $plannedKmByDate[$date]);

                continue;
            }
            $byDate = $kmByBaseline["{$longRunKm}:{$cap->key()}:{$progressionCapKm}:{$selfScaled}:{$easyFloorKm}"] ??= PlanRenderer::plannedKmByDate($contextRows, $longRunKm, $cap, $selfScaled, $progressionCapKm, $easyFloorKm);
            if (array_key_exists($date, $byDate)) {
                $effectiveByDate[$date] = EffectiveSession::of($row, $byDate[$date]);
                $plannedKmByDate[$date] = $effectiveByDate[$date]->coreKm;
            }
        }

        $excusedByDate = $rows->mapWithKeys(
            static fn (PlannedSession $session): array => [$session->date->toDateString() => $session->isExcused()],
        )->all();
        foreach ($recommendationsByDate as $date => $recommendation) {
            $excusedByDate[$date] = $recommendation->effective['skipped'] === true || $recommendation->effective['session_type'] === SessionType::Rest->value;
        }

        $typesByDate = array_map(static fn (RecommendationRevision $revision): SessionType => SessionType::from($revision->effective['session_type']), $recommendationsByDate);
        $verdicts = $this->sessionMatcher->scoreRange($user, $plannedKmByDate, $excusedByDate, $today, $typesByDate);
        $intents = $this->intentsFor($user, $rows, $effectiveByDate, $plannedKmByDate, $verdicts, $recommendationsByDate, $declaredAfterRunDates, $runsByDate, $user->hrProfile()['hr_zones'], $user->runnerProfile?->easyHrCapBpm() !== null);
        if ($user->runnerProfile?->hasExplicitZones() !== true) {
            $intents = array_map(static fn (array $intent): array => self::onHeartRate($intent['evidence'])
                ? ['verdict' => $intent['verdict'], 'evidence' => $intent['evidence'] + ['zones' => 'estimated']]
                : $intent, $intents);
        }

        $graded = [];
        foreach ($verdicts as $date => $verdict) {
            $intent = $intents[$date] ?? null;
            $graded[$date] = [
                ...SessionMatcher::withIntent($verdict, $intent['verdict'] ?? IntentVerdict::Unknown),
                'distance_score' => $verdict['score'],
                'prescribed_km' => $plannedKmByDate[$date] ?? null,
                'unfloored_km' => $unflooredKmByDate[$date] ?? null,
                'intent' => $intent,
            ];
        }

        return $graded;
    }

    /**
     * @param  Collection<int, PlannedSession>  $rows
     * @return array<string, string>  Y-m-d => when the athlete overrode that day, UTC
     */
    private static function overriddenAtByDate(User $user, Collection $rows): array
    {
        $byDate = [];
        $adaptations = PlanAdaptation::query()
            ->where('user_id', $user->id)
            ->whereIn('override_date', $rows->map(static fn (PlannedSession $row): string => $row->date->toDateString())->all())
            ->whereNotNull('overridden_at')
            ->get(['override_date', 'overridden_at']);
        foreach ($adaptations as $adaptation) {
            $at = $adaptation->getRawOriginal('overridden_at');
            if ($adaptation->override_date !== null && is_string($at)) {
                $byDate[$adaptation->override_date->toDateString()] = $at;
            }
        }

        return $byDate;
    }

    /**
     * @param  Collection<int, PlannedSession>  $rows
     * @param  array<string, EffectiveSession>  $effectiveByDate
     * @param  array<string, float>  $plannedKmByDate
     * @param  array<string, array{status: PlannedSessionStatus, score: int|null, ran_anyway: bool}>  $verdicts
     * @param  array<string, RecommendationRevision>  $recommendationsByDate
     * @param  array<string, true>  $declaredAfterRunDates
     * @param  array<string, list<ActivityDetail>>  $runsByDate
     * @param  array<string, array{lo: int, hi: int}>  $zones
     * @return array<string, array{verdict: IntentVerdict, evidence: array<string, int|float|string>}>
     */
    private function intentsFor(User $user, Collection $rows, array $effectiveByDate, array $plannedKmByDate, array $verdicts, array $recommendationsByDate, array $declaredAfterRunDates, array $runsByDate, array $zones, bool $heartRateCapped): array
    {
        $judged = $rows->filter(static fn (PlannedSession $row): bool => ($verdicts[$row->date->toDateString()]['status'] ?? null)?->isCredited() === true
            && in_array($effectiveByDate[$row->date->toDateString()]->sessionType, [SessionType::Easy, SessionType::Long, SessionType::Tempo, SessionType::Interval], true));
        if ($judged->isEmpty()) {
            return [];
        }

        $intents = [];
        foreach ($judged as $row) {
            $date = $row->date->toDateString();
            $trial = TimeTrial::of($row);
            $effectiveType = $effectiveByDate[$date]->sessionType;
            if ($trial instanceof TimeTrial && in_array($effectiveType, [SessionType::Tempo, SessionType::Interval], true)) {
                $intents[$date] = self::trialIntent($trial, $effectiveType, $runsByDate[$date] ?? [], $zones, $row->time_trial_outcome === TimeTrialOutcome::Confirmed);
                if (isset($declaredAfterRunDates[$date])) {
                    $intents[$date]['evidence']['advice_history'] = 'declared_after_run';
                }

                continue;
            }
            $streams = $effectiveType === SessionType::Easy && $row->session_type === SessionType::Easy ? [] : self::streamsOf($runsByDate[$date] ?? []);
            if (isset($declaredAfterRunDates[$date])) {
                $intents[$date] = $this->madeUpIntent($user, $row, $effectiveType, $plannedKmByDate[$date], $runsByDate[$date] ?? [], $heartRateCapped, $streams);

                continue;
            }
            $recommendation = $recommendationsByDate[$date] ?? null;
            $intents[$date] = $recommendation === null
                ? ['verdict' => IntentVerdict::Unknown, 'evidence' => ['advice_history' => 'unknown']]
                : self::shownIntent($recommendation, $runsByDate[$date] ?? [], $heartRateCapped, $streams);
        }

        return $intents;
    }

    /**
     * Grades the effective advice the athlete saw, and carries what the
     * original session was and what the runs actually did beside it, so an
     * eased session that got run hard, or an easy day with hard work added,
     * stays distinguishable from a plain miss.
     *
     * @param  list<ActivityDetail>  $runs
     * @param  array<int, array<string, mixed>>  $streams
     * @return array{verdict: IntentVerdict, evidence: array<string, int|float|string>}
     */
    private static function shownIntent(RecommendationRevision $recommendation, array $runs, bool $heartRateCapped, array $streams): array
    {
        $effectiveType = SessionType::from($recommendation->effective['session_type']);
        $effectiveSegments = self::segmentsOf($recommendation->effective['segments'] ?? []);
        $paces = $recommendation->effective['paces'] ?? null;
        $originalType = SessionType::tryFrom($recommendation->original['session_type'] ?? '') ?? $effectiveType;
        $originalSegments = self::segmentsOf($recommendation->original['segments'] ?? []);
        $originalHardMinutes = self::hardMinutes($originalSegments);
        $eased = $originalHardMinutes > 0.0
            && ($originalType !== $effectiveType || self::hardMinutes($effectiveSegments) < $originalHardMinutes);

        $reading = SessionIntentJudge::judge($effectiveType, $effectiveSegments, $paces, $runs, $heartRateCapped, $streams);
        $evidence = $reading['evidence'] + ['recommendation_revision_id' => $recommendation->id, 'advice_history' => 'shown', 'effective_type' => $effectiveType->value];
        $verdict = $reading['verdict'];

        if (! $eased) {
            $evidence['concern'] = 'none';
            if ($originalHardMinutes > 0.0 && $verdict !== IntentVerdict::Unknown) {
                $evidence['quality_progression'] = 'eligible';
            }

            return ['verdict' => $verdict, 'evidence' => $evidence];
        }

        $evidence['eased_from'] = $originalType->value;
        $evidence['concern'] = self::concernOf($recommendation->effective['readiness_assessment'] ?? null);
        $original = SessionIntentJudge::judge($originalType, $originalSegments, $paces, $runs, $heartRateCapped, $streams);
        if (in_array($original['verdict'], [IntentVerdict::Hit, IntentVerdict::TooHard], true)
            && in_array($original['evidence']['stimulus_family'] ?? null, ['tempo', 'interval', 'hard'], true)) {
            $evidence['original_completed'] = $original['evidence']['control'] ?? 'controlled';
            $evidence = array_diff_key($evidence, ['stimulus_family' => 0, 'stimulus_minutes' => 0, 'stimulus_source' => 0])
                + array_intersect_key($original['evidence'], ['stimulus_family' => 0, 'stimulus_minutes' => 0, 'stimulus_source' => 0]);
            $verdict = IntentVerdict::TooHard;
        }

        return ['verdict' => $verdict, 'evidence' => $evidence];
    }

    /**
     * @param  list<ActivityDetail>  $runs
     * @param  array<int, RecommendationRevision>  $shownByActivity
     */
    private static function madeUpSessionShownFirst(PlannedSession $row, array $runs, array $shownByActivity): bool
    {
        $firstRun = collect($runs)->filter(static fn (ActivityDetail $run): bool => $run->start_date_utc !== null)->sortBy('start_date_utc')->first();
        if ($firstRun === null) {
            return false;
        }

        return ($shownByActivity[$firstRun->id]->original['session_type'] ?? null) === $row->session_type->value;
    }

    /**
     * A make-up is judged against the session moved onto the day, which was
     * declared after the run, so it never teaches quality progression.
     *
     * @param  list<ActivityDetail>  $runs
     * @param  array<int, array<string, mixed>>  $streams
     * @return array{verdict: IntentVerdict, evidence: array<string, int|float|string>}
     */
    private function madeUpIntent(User $user, PlannedSession $row, SessionType $type, float $coreKm, array $runs, bool $heartRateCapped, array $streams): array
    {
        $paces = $this->paceCalculator->fromVdotResult($this->vdotEstimator->estimate($user, $row->date));
        $prescription = IntensityPrescription::fromSession($row);
        $segments = $prescription instanceof IntensityPrescription && $type->isQuality()
            ? SegmentGenerator::forPrescription($type, $row->phase, $coreKm, $paces, $prescription)
            : SegmentGenerator::forCoreKm($type, $row->phase, $row->race_distance_m === null ? null : (float) $row->race_distance_m, $coreKm, $paces);
        $reading = SessionIntentJudge::judge($type, $segments, $paces, $runs, $heartRateCapped, $streams);

        return [
            'verdict' => $reading['verdict'],
            'evidence' => $reading['evidence'] + ['advice_history' => 'declared_after_run', 'effective_type' => $type->value],
        ];
    }

    /**
     * A time trial is judged by whether any run on its day passed the trial's
     * gate, or the athlete confirmed it as all-out, never by the pace segments
     * it was written with.
     *
     * @param  list<ActivityDetail>  $runs
     * @param  array<string, array{lo: int, hi: int}>  $zones
     * @return array{verdict: IntentVerdict, evidence: array<string, int|float|string>}
     */
    private static function trialIntent(TimeTrial $trial, SessionType $effectiveType, array $runs, array $zones, bool $confirmed): array
    {
        foreach ($runs as $run) {
            $reading = $trial->reading($run);
            $passed = $trial->passes($reading, $zones);
            if ($passed !== null) {
                return [
                    'verdict' => IntentVerdict::Hit,
                    'evidence' => [
                        'time_trial' => $passed,
                        'time_trial_read' => $reading['source'],
                        ...($passed === TimeTrial::GATE_HEART_RATE ? ['time_trial_heart_rate_read' => (string) $reading['heart_rate_source']] : []),
                        'effective_type' => $effectiveType->value,
                    ],
                ];
            }
        }

        return [
            'verdict' => $confirmed ? IntentVerdict::Hit : IntentVerdict::Missed,
            'evidence' => ['time_trial' => $confirmed ? 'confirmed' : 'not_passed', 'effective_type' => $effectiveType->value],
        ];
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function onHeartRate(array $evidence): bool
    {
        return ($evidence['basis'] ?? null) === 'heart_rate' || ($evidence['stimulus_source'] ?? null) === 'heart_rate';
    }

    /**
     * A concern is strong only when the shown readiness ceiling was rest or
     * easy-only on a reported severe symptom; every other ease is mild.
     *
     * @param  array<string, mixed>|null  $assessment
     */
    private static function concernOf(?array $assessment): string
    {
        $stoppingCeiling = in_array($assessment['ceiling'] ?? null, [ReadinessCeiling::Rest->value, ReadinessCeiling::EasyOnly->value], true);
        /** @var list<string> $reasons */
        $reasons = $assessment['reasons'] ?? [];
        $severe = array_intersect(self::STRONG_CONCERN_REASONS, $reasons) !== [];

        return $stoppingCeiling && $severe ? 'strong' : 'mild';
    }

    /**
     * @param  list<Segment>  $segments
     * @return list<SessionSegment>
     */
    private static function segmentsOf(array $segments): array
    {
        return array_map(static fn (array $segment): SessionSegment => new SessionSegment(
            SegmentKey::from($segment['key']),
            $segment['minutes'],
            $segment['zone'],
            PaceBand::from($segment['pace_label']),
            $segment['pace_sec_per_km'],
            $segment['km'],
        ), $segments);
    }

    /** @param list<SessionSegment> $segments */
    private static function hardMinutes(array $segments): float
    {
        return array_sum(array_map(static fn (SessionSegment $segment): float => $segment->paceLabel === PaceBand::Easy ? 0.0 : ($segment->minutes ?? 0.0), $segments));
    }

    /**
     * The day's raw streams, keyed by activity id, for the judge to find blocks
     * the laps don't mark.
     *
     * @param  list<ActivityDetail>  $runs
     * @return array<int, array<string, mixed>>
     */
    private static function streamsOf(array $runs): array
    {
        if ($runs === []) {
            return [];
        }

        return ActivityStream::query()
            ->whereIn('activity_id', array_map(static fn (ActivityDetail $run): int => $run->activity_id, $runs))
            ->get(['activity_id', 'data'])
            ->mapWithKeys(static fn (ActivityStream $stream): array => [$stream->activity_id => $stream->data])
            ->all();
    }

    /**
     * @return array<string, list<ActivityDetail>>
     */
    private function runsByDate(User $user, Carbon $from, Carbon $to): array
    {
        $details = Activity::analyzedJoinConstraint(
            ActivityDetail::query()->join('activities', 'activities.id', '=', 'activity_details.activity_id'),
        )
            ->where('activities.user_id', $user->id)
            ->whereBetween('activity_details.start_date_local', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->orderBy('activity_details.start_date_local')
            ->get(['activity_details.*']);

        $byDate = [];
        foreach ($details as $detail) {
            if ($detail->start_date_local !== null) {
                $byDate[$detail->start_date_local->toDateString()][] = $detail;
            }
        }

        return $byDate;
    }

    /**
     * Writes one day's verdict the moment a run lands on it, but only ever upward: a day the athlete
     * has already earned is recorded, and anything short of credited is left `Planned` for the daily
     * pass to settle. A late-arriving run lifts a day the daily pass already wrote `missed`, and a
     * second run can raise `done` to `overreached` but never the reverse; a deleted run goes through
     * {@see self::regradeAfterDelete()} instead.
     */
    public function creditIfEarned(User $user, Carbon $date, Carbon $today): void
    {
        $row = PlannedSession::query()
            ->where('user_id', $user->id)
            ->where('date', $date->toDateString())
            ->first();
        if ($row === null) {
            return;
        }
        if ($row->race_moved_ran_km !== null) {
            $this->settleMovedRace($user, $row, $today);

            return;
        }

        $verdict = $this->verdictsFor($user, Collection::wrap([$row]), $today)[$date->toDateString()] ?? null;
        if ($verdict === null) {
            return;
        }
        if (! $verdict['status']->isCredited()) {
            self::rewriteIntent($row, null);

            return;
        }
        if ($verdict['score'] !== null && $row->compliance_score !== null && $verdict['score'] <= $row->compliance_score) {
            self::rewriteIntent($row, $verdict['intent'] ?? null);

            return;
        }

        self::applyVerdict($row, $verdict);
    }

    /**
     * Re-grades a day from the runs that survive a deletion, in either
     * direction: an overreached duplicate can drop to `done`, and a past day
     * whose only run was deleted drops to `missed`. An excused day keeps its
     * verdict.
     */
    public function regradeAfterDelete(User $user, Carbon $date, Carbon $today): void
    {
        $row = PlannedSession::query()
            ->where('user_id', $user->id)
            ->where('date', $date->toDateString())
            ->first();
        if ($row === null || $row->status === PlannedSessionStatus::Skip) {
            return;
        }
        if ($row->race_moved_ran_km !== null) {
            $this->settleMovedRace($user, $row, $today);

            return;
        }

        $verdict = $this->verdictsFor($user, Collection::wrap([$row]), $today)[$date->toDateString()] ?? null;
        if ($verdict !== null) {
            self::applyVerdict($row, $verdict);
        }
    }

    /**
     * Turns a day its race moved away from into an easy day of the km run on it, or a rest day when
     * nothing was run, and grades it as that. Runs again whenever the day's runs change. See
     * `docs/decisions/a-moved-race-leaves-an-ordinary-day.md`.
     */
    public function settleMovedRace(User $user, PlannedSession $row, Carbon $today): void
    {
        $ranKm = $this->sessionMatcher->activityByDate($user, $row->date, $row->date)[$row->date->toDateString()]['km'] ?? 0.0;

        $row->fill([
            'session_type' => $ranKm > 0.0 ? SessionType::Easy : SessionType::Rest,
            'race_distance_m' => null,
            'race_moved_ran_km' => $ranKm,
            'skipped' => false,
            'clamped_km' => null,
            'eased_pace_sec_per_km' => null,
            'readiness_assessment' => null,
            'status' => PlannedSessionStatus::Planned,
        ]);
        $verdict = SessionMatcher::scoreFor($ranKm, $ranKm, $row->date->lt($today), false);
        self::applyVerdict($row, [...$verdict, 'distance_score' => $verdict['score'], 'prescribed_km' => $ranKm, 'unfloored_km' => $ranKm]);
    }

    /**
     * Outside a deletion the earned score never moves down, but the intent
     * and stimulus read from the day's current runs replace what was stored
     * when they differ, so a revised, split or delayed recording cannot leave
     * stale evidence behind.
     *
     * @param  array{verdict: IntentVerdict, evidence: array<string, int|float|string>}|null  $intent
     */
    private static function rewriteIntent(PlannedSession $row, ?array $intent): void
    {
        $verdict = $intent['verdict'] ?? null;
        $evidence = $intent['evidence'] ?? null;
        if ($row->intent_verdict === $verdict && $row->intent_evidence == $evidence) {
            return;
        }

        $row->update(['intent_verdict' => $verdict, 'intent_evidence' => $evidence]);
    }

    /**
     * Records the denominator beside the verdict (prescribed km is otherwise recomputed from the
     * current baseline on every render) and persists the intent verdict and evidence the grade used.
     * A settled day keeps the `unfloored_km` it was first graded with.
     *
     * @param  array{status: PlannedSessionStatus, score: int|null, ran_anyway: bool, distance_score?: int|null, prescribed_km?: float|null, unfloored_km?: float|null, intent?: array{verdict: IntentVerdict, evidence: array<string, int|float|string>}|null}  $verdict
     */
    public static function applyVerdict(PlannedSession $row, array $verdict): void
    {
        $row->update([
            'status' => $verdict['status'],
            'compliance_score' => $verdict['score'],
            'distance_score' => $verdict['distance_score'] ?? null,
            'prescribed_km' => $verdict['prescribed_km'] ?? null,
            'unfloored_km' => $row->status === PlannedSessionStatus::Planned ? $verdict['unfloored_km'] ?? null : $row->unfloored_km,
            'ran_anyway' => $verdict['ran_anyway'],
            'intent_verdict' => $verdict['intent']['verdict'] ?? null,
            'intent_evidence' => $verdict['intent']['evidence'] ?? null,
        ]);
    }
}
