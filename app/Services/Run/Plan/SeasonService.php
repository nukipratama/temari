<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Enums\RaceSupport;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\SeasonGoal;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Ingest\HydrationBacklog;
use App\Services\Gamification\SeasonGamificationContext;
use App\Services\Gamification\SeasonRecordBuilder;
use App\Support\Numeric;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Actions\Run\Plan\ResolveSeasonAction;

/**
 * Ensures a user always has a current {@see Season}, generates its general {@see SeasonGoal} rows
 * once at creation, recounts the planned-count targets from the plan {@see self::recountPlannedGoals()},
 * appends a race season's race-margin goal on the first call on or after block open, and sizes its
 * peak-week goal once from the forecast ({@see self::freezePeakWeekGoal()}). Read fresh every
 * call, mirroring {@see Periodizer}'s "a mode switch takes effect at the next call" rule.
 *
 * Called from both {@see PlanPageAssembler} and {@see Periodizer::regenerate()}; the two call sites
 * are idempotent against each other, see {@see self::isCurrent()}.
 */
final readonly class SeasonService
{
    /** Self-scaled seasons match the periodizer's own materialization horizon. */
    public const int SELF_SCALED_WEEKS = Periodizer::HORIZON_WEEKS;

    /**
     * How far the athlete's own trailing volume has to fall BELOW the stored anchor before the arc is
     * re-anchored down mid-season.
     */
    private const float REANCHOR_COLLAPSE_FRACTION = 0.25;

    /** The share of a prescription an athlete has to run for it to count as followed. */
    public const float FOLLOWED_SHARE = 1 - self::REANCHOR_COLLAPSE_FRACTION;

    private const int FOLLOW_THROUGH_WEEKS = 6;

    /** A return from a break runs while the trailing volume sits below this share of the established level. */
    private const float RETURN_TRIGGER_SHARE = TrainingBaseline::AT_LEVEL_SHARE;

    /** Daniels' longest short-break category, 6 to 28 days, in whole weeks. */
    private const int RETURN_SHORT_BREAK_WEEKS = 4;

    /** Daniels' longest timed-thirds category, up to 8 weeks. */
    private const int RETURN_MEDIUM_BREAK_WEEKS = 8;

    private const array RETURN_SHORT_STEPS = [0.5, 0.75];

    private const array RETURN_MEDIUM_STEPS = [0.33, 0.5, 0.75];

    private const array RETURN_LONG_STEPS = [0.33, 0.5, 0.70, 0.85];

    private const int RETURN_LONG_STEP_WEEKS = 3;

    /** Every week count short of the longest block, spelled out for the under-ready line. */
    private const array WEEK_COUNT_WORDS = [
        'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen',
    ];

    private const string RACE_MARGIN_METRIC = 'season_race_goal_met';

    public const string PEAK_WEEKLY_KM_METRIC = 'season_peak_weekly_km';

    /** The share of the season's planned sessions of a kind that its goal asks for. */
    private const int PLANNED_GOAL_PERCENT = 80;

    private const array PLANNED_COUNT_GOALS = [
        'season_sessions_completed' => ['title' => 'Complete your planned sessions', 'unit' => 'sessions'],
        'season_quality_completed' => ['title' => 'Nail your quality sessions', 'unit' => 'sessions'],
        'season_rest_honored' => ['title' => 'Honor your rest days', 'unit' => 'days'],
    ];

    public function __construct(
        private TrainingBaseline $baseline,
        private ResolveActiveRaceAction $activeRace,
        private ResolveSeasonAction $season,
        private HydrationBacklog $hydrationBacklog,
        private SeasonRecordBuilder $records,
        private AnchorGrowth $growth,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ResolveTrailingWeeksAction $trailingWeeks,
    ) {
    }

    /** The same rules reading a projection, for {@see self::projectLevel()} alone. */
    public function reading(PlanProjection $projection): self
    {
        return clone($this, [
            'baseline' => $this->baseline->reading($projection),
            'growth' => $this->growth->reading($projection),
            'plannedSessions' => $projection->sessions,
            'trailingWeeks' => $projection->weeks,
        ]);
    }

    /**
     * What a Monday's regeneration does to the season's level, on the model alone. Increases held for
     * unscored load count as released by then.
     */
    public function projectLevel(Season $season, User $user, Carbon $monday): void
    {
        $this->moveAnchor($season, $user, $monday);
        $season->fill(['increases_held' => false]);
        $season->fill($this->grownLevel($season, $user, $monday));
    }

    public function ensureCurrent(User $user, Carbon $today): Season
    {
        try {
            return DB::transaction(function () use ($user, $today): Season {
                User::query()->whereKey($user->id)->lockForUpdate()->first();
                $this->season->forget($user->id);
                $this->activeRace->forget($user->id);

                return $this->ensureCurrentLocked($user, $today);
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->season->forget($user->id);

            return $this->season->latest($user->id) ?? throw $e;
        }
    }

    private function ensureCurrentLocked(User $user, Carbon $today): Season
    {
        [$today, $race, $current] = $this->currentContext($user, $today);

        if ($current !== null && $this->isCurrent($current, $race, $today)) {
            $this->moveAnchor($current, $user, $today);
            if ($current->isDirty()) {
                $current->save();
            }
            if ($race !== null) {
                $this->syncEndsAtToRaceDate($current, $race);
                $this->appendBlockGoals($current, $race, $today);
            }

            return $current;
        }

        $trailingKm = $this->baseline->trailingWeeklyVolumeKm($user, $today);
        $anchorKm = round($trailingKm, 2);
        if ($current?->anchor_weekly_volume_km !== null) {
            $followed = $this->followedPrescription($user, $today) === true;
            $anchorKm = match (true) {
                $current->return_level_km !== null => $followed ? $current->anchor_weekly_volume_km : min($anchorKm, $current->anchor_weekly_volume_km),
                $followed => max($anchorKm, $current->anchor_weekly_volume_km),
                default => $anchorKm,
            };
        }
        $volumeFloorKm = match (true) {
            $race === null => null,
            $current?->return_level_km !== null => min(round($trailingKm, 2), $anchorKm),
            default => $this->baseline->recentWeeklyMeanKm($user, $today),
        };
        $increasesHeld = $race !== null && $this->hydrationBacklog->recentLoadAwaitsScoring($user->id, $today);
        $endsAt = $race?->race_date->toDateString() ?? $today->copy()->addWeeks(self::SELF_SCALED_WEEKS)->toDateString();
        $levelMove = $current !== null && $current->levelKm() > 0.0 ? self::movedThisWeek($current, $current->levelKm(), $today) : [];
        $blockGoalsAppendedAt = $race !== null && self::blockHasOpened($race, $today) ? Carbon::now() : null;

        // A mode switch on the day the current season started retargets that row in place:
        // `unique(user_id, starts_at)` forbids a second row for the same day.
        if ($current !== null && ! $today->isAfter($current->ends_at) && $current->starts_at->isSameDay($today)) {
            $current->fill([
                ...$levelMove,
                'race_goal_id' => $race?->id,
                'anchor_weekly_volume_km' => $anchorKm,
                'volume_floor_km' => $volumeFloorKm,
                'increases_held' => $increasesHeld,
                'block_goals_appended_at' => $blockGoalsAppendedAt,
                'ends_at' => $endsAt,
            ]);
            $this->rampBackFromBreak($current, $user, $today, $trailingKm);
            $current->save();
            SeasonGoal::query()->where('season_id', $current->id)->delete();
            $this->generateGoals($current, $user, $race, $today);

            return $current;
        }

        if ($current !== null && ! $today->isAfter($current->ends_at)) {
            // Still within its stored window but the mode switched (race
            // set/cleared) — close it early rather than leave it claiming
            // a window it no longer covers.
            $current->update(['ends_at' => $today->copy()->subDay()]);
        }

        if ($current !== null) {
            $this->recountGoals($current);
            $this->records->settle($user, $current, $today);
        }

        $season = Season::query()->create([
            ...$levelMove,
            'user_id' => $user->id,
            'race_goal_id' => $race?->id,
            'anchor_weekly_volume_km' => $anchorKm,
            'volume_floor_km' => $volumeFloorKm,
            'increases_held' => $increasesHeld,
            'block_goals_appended_at' => $blockGoalsAppendedAt,
            'starts_at' => $today->toDateString(),
            'ends_at' => $endsAt,
            'return_level_km' => $current?->return_level_km,
            'return_break_weeks' => $current?->return_break_weeks,
            'return_step' => $current?->return_step,
            'return_step_started_at' => $current?->return_step_started_at?->toDateString(),
        ]);
        $this->rampBackFromBreak($season, $user, $today, $trailingKm);
        if ($season->isDirty()) {
            $season->save();
        }

        $this->generateGoals($season, $user, $race, $today);

        return $season;
    }

    /** Carries the season a race was trained in on to the race's new date, in place of any that opened after the date it left. */
    public function resumeFor(RaceGoal $race, Carbon $previousDate): void
    {
        $season = Season::query()
            ->where('race_goal_id', $race->id)
            ->where('starts_at', '<=', $previousDate->toDateString())
            ->orderByDesc('starts_at')
            ->first();
        if ($season === null) {
            return;
        }

        Season::query()
            ->where('user_id', $race->user_id)
            ->where(fn (Builder $query): Builder => $query->whereNull('race_goal_id')->orWhere('race_goal_id', $race->id))
            ->where('starts_at', '>', $previousDate->toDateString())
            ->get()
            ->each->delete();

        $season->update([
            'ends_at' => $race->race_date->toDateString(),
            'process_pct' => null,
            'performance_state' => null,
            'record_settled_at' => null,
        ]);
    }

    /**
     * Sets the current season's sessions, quality and rest-day targets to
     * {@see self::PLANNED_GOAL_PERCENT} of its planned rows of each kind, and
     * removes the goal for a kind the plan never schedules. A season with no
     * plan written yet keeps the targets it opened with.
     */
    public function recountPlannedGoals(User $user): void
    {
        $season = $this->season->latest($user->id);
        if ($season instanceof Season) {
            $this->recountGoals($season);
        }
    }

    private function recountGoals(Season $season): void
    {
        $sessions = PlannedSession::query()
            ->where('user_id', $season->user_id)
            ->whereBetween('date', [$season->starts_at->toDateString(), $season->ends_at->toDateString()])
            ->get(['session_type', 'made_up_on', 'prescription_race_context']);
        if ($sessions->isEmpty()) {
            return;
        }

        $counts = [
            'season_sessions_completed' => $sessions->filter(fn (PlannedSession $s): bool => $s->session_type !== SessionType::Rest)->count(),
            'season_quality_completed' => $sessions->filter(fn (PlannedSession $s): bool => in_array($s->session_type, [SessionType::Tempo, SessionType::Interval, SessionType::Race], true)
                && ! TimeTrial::isTrial($s->prescription_race_context))->count(),
            'season_rest_honored' => $sessions->filter(fn (PlannedSession $s): bool => $s->session_type === SessionType::Rest && $s->made_up_on === null)->count(),
        ];

        $existing = SeasonGoal::query()
            ->where('season_id', $season->id)
            ->whereIn('metric', array_keys(self::PLANNED_COUNT_GOALS))
            ->get()
            ->keyBy('metric');

        foreach (self::PLANNED_COUNT_GOALS as $metric => $goal) {
            $row = $existing->get($metric);
            if ($counts[$metric] === 0) {
                $row?->delete();

                continue;
            }

            $target = ceil($counts[$metric] * self::PLANNED_GOAL_PERCENT / 100);
            if ($row === null) {
                SeasonGoal::query()->create([...$goal, 'season_id' => $season->id, 'metric' => $metric, 'metric_key' => null, 'target' => $target]);
            } else {
                $row->update(['target' => $target]);
            }
        }
    }

    /**
     * The read-only counterpart to {@see self::ensureCurrent()}: returns the
     * current season if one already exists and is still valid, `null`
     * otherwise. Never creates, updates, or closes a {@see Season} row — for
     * a consumer (like the Profile page) that must not trigger the same
     * creation side effects a Plan page load does.
     */
    public function peekCurrent(User $user, Carbon $today): ?Season
    {
        [$today, $race, $current] = $this->currentContext($user, $today);

        return ($current !== null && $this->isCurrent($current, $race, $today)) ? $current : null;
    }

    /**
     * @return array{0: Carbon, 1: ?RaceGoal, 2: ?Season}
     */
    private function currentContext(User $user, Carbon $today): array
    {
        $today = $today->copy()->startOfDay();
        $race = ($this->activeRace)($user->id);
        $current = $this->season->latest($user->id);

        return [$today, $race, $current];
    }

    /** Moves the anchor down past a collapse or along a return from a break, and dates the move, or the one a volume floor filled in late makes. */
    private function moveAnchor(Season $season, User $user, Carbon $today): void
    {
        $openingAnchorKm = $season->anchor_weekly_volume_km;
        $openingLevelKm = $season->levelKm();
        $wasReturning = $season->return_level_km !== null;

        $this->reanchorIfCollapsed($season, $user, $today);

        $returnEnded = $wasReturning && $season->return_level_km === null;
        if ($returnEnded || ($openingAnchorKm !== null && ($season->anchor_weekly_volume_km !== $openingAnchorKm || $season->levelKm() !== $openingLevelKm))) {
            $season->fill(self::movedThisWeek($season, $openingLevelKm, $today));
        }
    }

    /**
     * A season opened before the arc was anchored is backfilled to where the athlete stands now; an
     * anchored one moves down when the athlete has fallen {@see self::REANCHOR_COLLAPSE_FRACTION}
     * below it and below what the plan asked of them, and a return from a break then lifts it, see
     * {@see self::rampBackFromBreak()}. A race season's volume floor follows the first two rules, and comes down to the trailing mean when a return starts.
     */
    private function reanchorIfCollapsed(Season $season, User $user, Carbon $today): void
    {
        $anchor = $season->anchor_weekly_volume_km;
        $trailing = $this->baseline->trailingWeeklyVolumeKm($user, $today);
        $collapsed = $anchor !== null && $trailing < $anchor * (1 - self::REANCHOR_COLLAPSE_FRACTION)
            && $this->followedPrescription($user, $today) !== true;

        if ($anchor === null || $collapsed) {
            $season->fill(['anchor_weekly_volume_km' => round($trailing, 2)]);
        }

        $this->rampBackFromBreak($season, $user, $today, $trailing);

        if ($season->race_goal_id === null) {
            return;
        }

        if ($collapsed) {
            $season->fill(['volume_floor_km' => round($trailing, 2)]);
        } elseif ($season->volume_floor_km === null) {
            $season->fill(['volume_floor_km' => $this->baseline->recentWeeklyMeanKm($user, $season->starts_at)]);
        }
    }

    /** Steps the anchor back to the established level, frozen on the season at the ramp's start and raised only by its steps after that, see `docs/decisions/a-return-from-a-break-follows-its-steps-from-a-held-level.md`. */
    private function rampBackFromBreak(Season $season, User $user, Carbon $today, float $trailingKm): void
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $fromKm = (float) $season->anchor_weekly_volume_km;

        if ($season->return_level_km === null) {
            $levelKm = $this->baseline->establishedLevelKm($user, $today);
            if ($levelKm === null || max($trailingKm, $fromKm) >= $levelKm * self::RETURN_TRIGGER_SHARE) {
                return;
            }
            $breakWeeks = $this->baseline->weeksSinceKm($user, $today, $levelKm * self::RETURN_TRIGGER_SHARE);
            if ($breakWeeks < 1) {
                return;
            }
            $season->fill(['return_level_km' => $levelKm, 'return_break_weeks' => $breakWeeks, 'return_step' => 0, 'return_step_started_at' => $weekStart->toDateString()]);
            $fromKm = max($fromKm, $trailingKm);
            if ($season->volume_floor_km !== null) {
                $season->fill(['volume_floor_km' => round($trailingKm, 2)]);
            }
        }

        $levelKm = (float) $season->return_level_km;
        $steps = self::returnSteps((int) $season->return_break_weeks);
        $step = (int) $season->return_step;
        $stepRan = $season->return_step_started_at !== null
            && (int) $season->return_step_started_at->diffInWeeks($weekStart) >= self::returnStepWeeks((int) $season->return_break_weeks);

        if ($stepRan && $this->followedPrescription($user, $today, 1) === true) {
            $step++;
            if ($step < count($steps)) {
                $season->fill(['return_step' => $step, 'return_step_started_at' => $weekStart->toDateString()]);
            }
        }

        $anchorKm = round(max($fromKm, ($steps[$step] ?? 1.0) * $levelKm), 2);
        if ($step >= count($steps)) {
            $season->fill(['anchor_weekly_volume_km' => $anchorKm, 'return_level_km' => null, 'return_break_weeks' => null, 'return_step' => null, 'return_step_started_at' => null]);
        } elseif ($season->anchor_weekly_volume_km !== $anchorKm) {
            $season->fill(['anchor_weekly_volume_km' => $anchorKm]);
        }
    }

    /** @return list<float> each step's share of the established level, by the break's length in weeks */
    private static function returnSteps(int $breakWeeks): array
    {
        return match (true) {
            $breakWeeks <= self::RETURN_SHORT_BREAK_WEEKS => self::RETURN_SHORT_STEPS,
            $breakWeeks <= self::RETURN_MEDIUM_BREAK_WEEKS => self::RETURN_MEDIUM_STEPS,
            default => self::RETURN_LONG_STEPS,
        };
    }

    /** Up to Daniels' eight weeks the return lasts as long as the break, split evenly across its steps and rounded up. */
    private static function returnStepWeeks(int $breakWeeks): int
    {
        return $breakWeeks > self::RETURN_MEDIUM_BREAK_WEEKS
            ? self::RETURN_LONG_STEP_WEEKS
            : max(1, (int) ceil($breakWeeks / count(self::returnSteps($breakWeeks))));
    }

    /**
     * Whether the athlete ran at least what the plan asked of them over the
     * last `$weeks` completed weeks it prescribed, so a plan that eased them
     * down never reads as a collapse. Null when no settled week carries a prescription.
     */
    private function followedPrescription(User $user, Carbon $today, int $weeks = self::FOLLOW_THROUGH_WEEKS): ?bool
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $from = $weekStart->copy()->subWeeks($weeks);

        $prescribedKmByWeek = ($this->plannedSessions)($user->id, $from->toDateString(), $weekStart->copy()->subDay()->toDateString())
            ->whereNotNull('prescribed_km')
            ->groupBy(fn (PlannedSession $session): string => $session->date->copy()->endOfWeek(Carbon::SUNDAY)->toDateString())
            ->map(fn ($sessions): float => Numeric::float($sessions->sum('prescribed_km')));
        if ($prescribedKmByWeek->isEmpty()) {
            return null;
        }

        $actualKm = Numeric::float(($this->trailingWeeks)($user->id, $today->toDateString(), ResolveTrailingWeeksAction::MAX_WEEKS)
            ->filter(static fn (WeeklySnapshot $week): bool => $prescribedKmByWeek->has($week->week_ending->toDateString()))
            ->sum('distance_km'));

        return $actualKm >= array_sum($prescribedKmByWeek->all()) * self::FOLLOWED_SHARE;
    }

    /**
     * Lets a held season's block ramp once the load guard can judge it. Only
     * a regeneration calls this, so the multipliers it stamps and the
     * baseline every render reads flip together.
     */
    public function releaseHeldIncreases(Season $season, User $user, Carbon $today): void
    {
        if ($season->increases_held && ! $this->hydrationBacklog->recentLoadAwaitsScoring($user->id, $today)) {
            $season->update(['increases_held' => false]);
        }
    }

    /**
     * Raises the anchor, and a race season's volume floor with it, to the level {@see AnchorGrowth}
     * finds. Only a full regeneration calls this: an ingest reconciliation can leave the stored rows
     * as they are, and they have to change with the baseline every render reads.
     */
    public function growAnchor(Season $season, User $user, Carbon $today): void
    {
        $grown = $this->grownLevel($season, $user, $today);
        if ($grown !== []) {
            $season->update($grown);
        }
    }

    /** @return array<string, float|string|null> empty while the anchor stays where it is */
    private function grownLevel(Season $season, User $user, Carbon $today): array
    {
        $levelKm = $this->growth->levelKm($user, $season, $today);

        return $levelKm === null ? [] : [
            ...self::movedThisWeek($season, $season->levelKm(), $today),
            'anchor_weekly_volume_km' => $levelKm,
            'volume_floor_km' => $season->volume_floor_km === null ? null : $levelKm,
        ];
    }

    /**
     * Dates an anchor move to this week. A second move in the same week keeps the level the week opened at.
     *
     * @return array{anchor_moved_on: string, anchor_moved_from_km: float|null}
     */
    private static function movedThisWeek(Season $season, float $openingLevelKm, Carbon $today): array
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $movedAlready = $season->anchor_moved_on?->isSameDay($weekStart) === true;

        return [
            'anchor_moved_on' => $weekStart->toDateString(),
            'anchor_moved_from_km' => $movedAlready ? $season->anchor_moved_from_km : $openingLevelKm,
        ];
    }

    /**
     * Where a return from a break stands: the step it is on, counted from one, how many there are, and
     * the next step that lifts {@see Season::levelKm()}, which a race season's volume floor can already
     * hold above the first ones, with the fewest weeks from `$today`'s until it starts. Null outside a return.
     *
     * @return array{step: int, steps: int, next: array{km: float, in_weeks: int}|null}|null
     */
    public static function returnProgress(Season $season, Carbon $today): ?array
    {
        if ($season->return_level_km === null) {
            return null;
        }
        $steps = self::returnSteps((int) $season->return_break_weeks);
        $step = (int) $season->return_step;
        $ahead = array_map(static fn (float $share): float => round($share * $season->return_level_km, 2), [...array_slice($steps, $step + 1), 1.0]);
        $next = array_find_key($ahead, static fn (float $km): bool => $km > $season->levelKm());
        $stepWeeks = self::returnStepWeeks((int) $season->return_break_weeks);
        $weeksRun = (int) $season->return_step_started_at?->diffInWeeks($today->copy()->startOfWeek(Carbon::MONDAY));

        return [
            'step' => $step + 1,
            'steps' => count($steps),
            'next' => $next === null ? null : ['km' => $ahead[$next], 'in_weeks' => max(1, $stepWeeks - $weeksRun) + $next * $stepWeeks],
        ];
    }

    /**
     * A race-oriented season ends on its race day per `docs/features/plan-periodizer.md`. Refreshes
     * `ends_at` when the race row was edited in place (same `race_goal_id`), which
     * {@see self::isCurrent()} would not notice.
     */
    private function syncEndsAtToRaceDate(Season $season, RaceGoal $race): void
    {
        if (! $season->ends_at->isSameDay($race->race_date)) {
            $season->update(['ends_at' => $race->race_date->toDateString()]);
        }
    }

    private function isCurrent(Season $season, ?RaceGoal $race, Carbon $today): bool
    {
        if ($today->isAfter($season->ends_at)) {
            return false;
        }

        return $race instanceof RaceGoal ? $season->race_goal_id === $race->id : $season->race_goal_id === null;
    }

    private function generateGoals(Season $season, User $user, ?RaceGoal $race, Carbon $today): void
    {
        $baselineData = $this->baseline->forUser($user, $today);
        $sessionsPerWeek = $baselineData['sessions_per_week'];

        $weeks = $race instanceof RaceGoal
            ? PhaseSchedule::forRace($today, $race->race_date, (float) $race->distance_m)
            : PhaseSchedule::selfScaled($today, self::SELF_SCALED_WEEKS);
        $weekCount = count($weeks);

        $phases = array_column($weeks, 'phase');
        $zones = array_column($weeks, 'zone');
        $multipliers = PhaseSchedule::volumeMultipliers($phases, !$race instanceof RaceGoal || $season->increases_held, $zones);
        $raceDistanceM = $race instanceof RaceGoal ? (float) $race->distance_m : null;

        $qualityTotal = 0;
        foreach ($phases as $index => $phase) {
            $qualityTotal += WeekPlanBuilder::qualitySlotCount($phase, $sessionsPerWeek, $raceDistanceM, !$race instanceof RaceGoal, $zones[$index]);
        }

        $longestLongRunKm = LongRunBuildUp::longestKm($phases, $multipliers, $this->baseline->forSeason($user, $today, $season, staged: false)['long_run_km'], $baselineData['long_run_cap_km'], $baselineData['long_run_progression_cap_km'], $baselineData['easy_floor_km']);
        $sessionsTotal = $sessionsPerWeek * $weekCount;
        $restDaysTotal = (7 - $sessionsPerWeek) * $weekCount;

        $goals = [
            [
                ...self::PLANNED_COUNT_GOALS['season_sessions_completed'],
                'metric' => 'season_sessions_completed',
                'metric_key' => null,
                'target' => (float) max(1, $sessionsTotal),
            ],
            [
                ...self::PLANNED_COUNT_GOALS['season_quality_completed'],
                'metric' => 'season_quality_completed',
                'metric_key' => null,
                'target' => (float) max(1, $qualityTotal),
            ],
            [
                'title' => 'Run this season\'s longest long run',
                'metric' => 'season_longest_long_run_km',
                'metric_key' => null,
                'target' => max(1.0, round($longestLongRunKm, 1)),
                'unit' => 'km',
            ],
            [
                ...self::PLANNED_COUNT_GOALS['season_rest_honored'],
                'metric' => 'season_rest_honored',
                'metric_key' => null,
                'target' => (float) max(1, $restDaysTotal),
            ],
        ];

        if (!$race instanceof RaceGoal) {
            $goals[] = self::consistencyGoal($season);
        } elseif (self::blockHasOpened($race, $today)) {
            $goals[] = self::raceMarginGoal();
        }

        foreach ($goals as $goal) {
            SeasonGoal::query()->firstOrCreate(
                ['season_id' => $season->id, 'metric' => $goal['metric']],
                $goal,
            );
        }
    }

    /**
     * The once-only line for a season that opened with less than a full block
     * left before race week. Stamped as it is served, so it never repeats.
     */
    public function takeUnderReadyLine(Season $season): ?string
    {
        $race = $season->raceGoal;
        if ($race === null || $season->under_ready_noted_at !== null || ! RaceSupport::forDistance((float) $race->distance_m)->dedicatedPreparation()) {
            return null;
        }

        $raceWeek = $race->race_date->copy()->startOfWeek(Carbon::MONDAY);
        $blockOpen = PhaseSchedule::blockOpensOn($race->race_date, (float) $race->distance_m);
        $weeks = (int) $season->starts_at->copy()->startOfWeek(Carbon::MONDAY)->max($blockOpen)->diffInWeeks($raceWeek) + 1;

        if ($weeks >= (int) $blockOpen->diffInWeeks($raceWeek) + 1) {
            return null;
        }

        $season->update(['under_ready_noted_at' => Carbon::now()]);

        return self::WEEK_COUNT_WORDS[$weeks - 1].' '.Str::plural('week', $weeks)
            ." is tighter than I'd pick for this one, so we build what we can and race what we've built.";
    }

    private static function blockHasOpened(RaceGoal $race, Carbon $today): bool
    {
        return RaceSupport::forDistance((float) $race->distance_m)->dedicatedPreparation()
            && ! $today->lessThan(PhaseSchedule::blockOpensOn($race->race_date, (float) $race->distance_m));
    }

    /**
     * The race-margin goal for a season opened before its block, added the
     * first time it is read on or after block open and stamped so later reads skip the database.
     * The peak-week goal waits for the forecast, {@see self::freezePeakWeekGoal()}.
     */
    private function appendBlockGoals(Season $season, RaceGoal $race, Carbon $today): void
    {
        if ($season->block_goals_appended_at !== null || ! self::blockHasOpened($race, $today)) {
            return;
        }

        SeasonGoal::query()->firstOrCreate(
            ['season_id' => $season->id, 'metric' => self::RACE_MARGIN_METRIC],
            self::raceMarginGoal(),
        );

        $season->update(['block_goals_appended_at' => Carbon::now()]);
    }

    /**
     * @return array{title: string, metric: string, metric_key: null, target: float, unit: string}
     */
    private static function raceMarginGoal(): array
    {
        $marginPct = (int) round(SeasonGamificationContext::RACE_MARGIN_FRACTION * 100);

        return [
            'title' => "Finish within {$marginPct}% of your goal time",
            'metric' => self::RACE_MARGIN_METRIC,
            'metric_key' => null,
            'target' => 1.0,
            'unit' => 'race',
        ];
    }

    /**
     * The current race season whose peak-week goal still waits for its target from the forecast:
     * its block has opened and the goal is missing with a week before race week still ahead to size
     * it from, or it opened on the season-start figure and has not been frozen.
     */
    public function awaitingPeakWeekTarget(User $user, Carbon $today): ?Season
    {
        [$today, $race, $season] = $this->currentContext($user, $today);
        if ($season === null || $race === null || ! $this->isCurrent($season, $race, $today) || ! self::blockHasOpened($race, $today)) {
            return null;
        }

        $goal = SeasonGoal::query()->where('season_id', $season->id)->where('metric', self::PEAK_WEEKLY_KM_METRIC)->first();
        if ($goal === null) {
            return $today->copy()->startOfWeek(Carbon::MONDAY)->addWeek()->lt(self::raceWeekStart($season)) ? $season : null;
        }

        return $goal->target_frozen_at === null ? $season : null;
    }

    /**
     * Sizes the season's peak-week goal once, from the forecast's biggest week before race week, and
     * freezes it: the target never follows the forecast after this. A goal that opened on the
     * season-start figure and is already reached keeps that figure.
     *
     * @param  array<string, float>  $kmByWeek  {@see PlanForecast::following()}
     */
    public function freezePeakWeekGoal(Season $season, array $kmByWeek): void
    {
        DB::transaction(function () use ($season, $kmByWeek): void {
            $goal = SeasonGoal::query()->where('season_id', $season->id)->where('metric', self::PEAK_WEEKLY_KM_METRIC)->lockForUpdate()->first();
            if ($goal?->target_frozen_at !== null) {
                return;
            }

            $raceWeekStart = self::raceWeekStart($season)->toDateString();
            $beforeRaceWeek = array_filter($kmByWeek, static fn (string $monday): bool => $monday < $raceWeekStart, ARRAY_FILTER_USE_KEY);
            $targetKm = $beforeRaceWeek === [] ? null : max(1.0, round(max($beforeRaceWeek), 1));
            if ($goal === null) {
                if ($targetKm !== null) {
                    SeasonGoal::query()->create([...self::peakWeeklyKmGoal($targetKm), 'season_id' => $season->id, 'target_frozen_at' => Carbon::now()]);
                }

                return;
            }

            $reached = SeasonGamificationContext::peakWeeklyKm($season->user_id, $season) >= $goal->target;
            $goal->update([
                ...($reached || $targetKm === null ? [] : ['target' => $targetKm]),
                'target_frozen_at' => Carbon::now(),
            ]);
        });
    }

    private static function raceWeekStart(Season $season): Carbon
    {
        return $season->ends_at->copy()->startOfWeek(Carbon::MONDAY);
    }

    /**
     * @return array{title: string, metric: string, metric_key: null, target: float, unit: string}
     */
    private static function peakWeeklyKmGoal(float $targetKm): array
    {
        return [
            'title' => 'Run your peak training week',
            'metric' => self::PEAK_WEEKLY_KM_METRIC,
            'metric_key' => null,
            'target' => $targetKm,
            'unit' => 'km',
        ];
    }

    /**
     * @return array{title: string, metric: string, metric_key: null, target: float, unit: string}
     */
    private static function consistencyGoal(Season $season): array
    {
        $weeks = 0;
        for ($sunday = $season->starts_at->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay(); $sunday->lte($season->ends_at); $sunday->addWeek()) {
            $weeks++;
        }

        return [
            'title' => 'Run your planned volume week by week',
            'metric' => 'season_consistent_weeks',
            'metric_key' => null,
            'target' => (float) max(1, $weeks),
            'unit' => 'weeks',
        ];
    }
}
