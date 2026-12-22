<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
use App\Actions\Run\Plan\ResolveRecentLongestRunAction;
use App\Actions\Run\Plan\ResolveSeasonAction;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Enums\WeekSizeReason;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Models\User;
use App\Services\Run\Metrics\DecimalFormatter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Says in fixed wording why the current week is the size it is. It sizes nothing itself: each of the
 * week's Easy and Long days is asked of {@see SegmentGenerator::coreKmFor()} again without one of its
 * limits, and a limit that changes the answer is one that binds.
 *
 * @phpstan-type Baseline array{sessions_per_week: int, weekly_volume_km: float, long_run_km: float, long_run_cap_km: LongRunCap, long_run_progression_cap_km: float, self_scaled: bool, easy_floor_km: float|null}
 * @phpstan-type Fact array{label: string, value: string, note: string}
 * @phpstan-type ReturnProgress array{step: int, steps: int, next: array{km: float, in_weeks: int}|null}
 * @phpstan-type WeekSize array{reason: string, changed: bool, line: string, facts: list<Fact>}
 */
final readonly class WeekSizeExplainer
{
    private const array LIGHTER_PHASES = [PlanPhase::Deload, PlanPhase::Taper];

    public function __construct(
        private TrainingBaseline $baseline,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ResolveSeasonAction $season,
        private ResolveRecentLongestRunAction $recentLongestRun,
    ) {
    }

    /** @return WeekSize|null null unless something changed this week */
    public function changeFor(User $user, Carbon $today): ?array
    {
        $season = $this->season->currentAsOf($user->id, $today);
        $weekSize = $season instanceof Season ? $this->explain($user, $season, $today) : null;

        return $weekSize !== null && $weekSize['changed'] ? $weekSize : null;
    }

    /**
     * The week's step in volume, when its own line names one: a level that moved or a comeback step. A
     * drop counts in a recovery week too, since the level stays down after it. A season's first week
     * opens at its level rather than stepping to it, and a volume floor filled in late corrects the
     * level, so neither is a step.
     *
     * @return array{line: string, why: string}|null
     */
    public function stepFor(User $user, Carbon $today): ?array
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $season = $this->season->currentAsOf($user->id, $today);
        if (! $season instanceof Season || $season->starts_at->greaterThanOrEqualTo($weekStart) || self::movedKm($season, $weekStart) === 0.0) {
            return null;
        }

        $weekSize = $this->changeFor($user, $today);
        if ($weekSize === null) {
            return null;
        }

        $fromKm = (float) $season->anchor_moved_from_km;
        $loweredWhy = "you've run less than planned lately, so it builds again from where you are.";

        return match (WeekSizeReason::from($weekSize['reason'])) {
            WeekSizeReason::Raised => (float) $season->anchor_weekly_volume_km > $fromKm ? ['line' => $weekSize['line'], 'why' => 'your recent weeks hold it. keep the easy runs easy.'] : null,
            WeekSizeReason::Lowered => ['line' => $weekSize['line'], 'why' => $loweredWhy],
            WeekSizeReason::Comeback => ['line' => $weekSize['line'], 'why' => self::comebackStepWhy($season, $fromKm, $today)],
            WeekSizeReason::Recovery => self::movedKm($season, $weekStart) < 0.0 ? ['line' => self::movedLine($season, $season->levelKm()), 'why' => "{$loweredWhy} this one is a recovery week too."] : null,
            WeekSizeReason::Taper, WeekSizeReason::Floor, WeekSizeReason::ShortRuns, WeekSizeReason::Building, WeekSizeReason::Steady => null,
        };
    }

    /** @return WeekSize|null null when the week holds no session */
    public function explain(User $user, Season $season, Carbon $today): ?array
    {
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $weekKey = $weekStart->toDateString();
        $sessionsByWeek = ($this->plannedSessions)($user->id, $weekStart->copy()->subWeeks(PlanRenderer::HISTORY_WEEKS)->toDateString(), $weekStart->copy()->addDays(6)->toDateString())
            ->groupBy(static fn (PlannedSession $session): string => $session->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString());
        $week = $sessionsByWeek->get($weekKey);
        if ($week === null || $week->every(static fn (PlannedSession $session): bool => $session->session_type === SessionType::Rest)) {
            return null;
        }

        $baseline = $this->baseline->forSeason($user, $today, $season);
        [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers($sessionsByWeek, $baseline['self_scaled']);
        $phase = $phaseByWeek->get($weekKey) ?? PlanPhase::Base;
        $multiplier = $multiplierByWeek[$weekKey] ?? 1.0;

        $easyOnFloor = self::sitsOnFloor(SessionType::Easy, $week, $baseline, $multiplier);
        $longOnFloor = self::sitsOnFloor(SessionType::Long, $week, $baseline, $multiplier);
        $longUnderCap = $longOnFloor !== true && self::longRunMeetsCap($week, $baseline, $multiplier);
        $uncutMultiplier = $multiplier / PhaseSchedule::longRunCapShare($phase);
        $uncutWeek = self::uncutWeek($week, $phase, $uncutMultiplier);
        $isCut = in_array($phase, self::LIGHTER_PHASES, true) && (($phase === PlanPhase::Taper && $longOnFloor === null) || array_any(
            [SessionType::Easy, SessionType::Long],
            static fn (SessionType $type): bool => self::kmOf($type, $week, $baseline, $multiplier) < self::kmOf($type, $uncutWeek, $baseline, $uncutMultiplier),
        ));
        $longestKm = (($this->recentLongestRun)($user->id, $today, TrainingBaseline::RECENT_RUN_WINDOW_DAYS) ?? 0.0) / 1000;
        $reason = self::reasonFor($season, $phase, $weekStart, $easyOnFloor, $longOnFloor, $isCut, $longestKm > 0.0 && self::capKeepsUnderLevel($season, $week, $baseline), self::builds($season, $phase, $week, $baseline, $multiplier, $longUnderCap));
        $progress = SeasonService::returnProgress($season, $today);

        return [
            'reason' => $reason->value,
            'changed' => match ($reason) {
                WeekSizeReason::Recovery, WeekSizeReason::Raised, WeekSizeReason::Lowered => true,
                WeekSizeReason::Taper => $phaseByWeek->get($weekStart->copy()->subWeek()->toDateString()) !== PlanPhase::Taper,
                WeekSizeReason::Comeback => $season->return_step_started_at?->isSameDay($weekStart) === true,
                WeekSizeReason::Floor, WeekSizeReason::ShortRuns, WeekSizeReason::Building, WeekSizeReason::Steady => false,
            },
            'line' => self::line($reason, $season, $baseline, $progress, $easyOnFloor === true),
            'facts' => [
                self::levelFact($season, $weekStart, $baseline),
                ...self::limitFacts($phase, $baseline, $week, $multiplier, $easyOnFloor === true, $longOnFloor === true, $longUnderCap, $longestKm),
                self::growthFact($season, $phase, $progress, self::growsAsWritten($uncutWeek, $baseline)),
            ],
        ];
    }

    /**
     * A recovery or taper week is named for its cut only where one shows: not while the 110% cap or the
     * floors hold its runs as long as a training week's. Elsewhere the easy runs decide, since they are
     * most of the week.
     */
    private static function reasonFor(Season $season, PlanPhase $phase, Carbon $weekStart, ?bool $easyOnFloor, ?bool $longOnFloor, bool $isCut, bool $keptSmall, bool $builds): WeekSizeReason
    {
        if ($isCut) {
            return $phase === PlanPhase::Taper ? WeekSizeReason::Taper : WeekSizeReason::Recovery;
        }

        $movedKm = self::movedKm($season, $weekStart);

        return match (true) {
            $easyOnFloor ?? $longOnFloor === true => WeekSizeReason::Floor,
            $keptSmall && ! $builds => WeekSizeReason::ShortRuns,
            self::comebackSetsLevel($season) => WeekSizeReason::Comeback,
            $movedKm > 0.0 => WeekSizeReason::Raised,
            $movedKm < 0.0 => WeekSizeReason::Lowered,
            $builds => WeekSizeReason::Building,
            default => WeekSizeReason::Steady,
        };
    }

    /**
     * @param  Baseline  $baseline
     * @param  ReturnProgress|null  $progress
     */
    private static function line(WeekSizeReason $reason, Season $season, array $baseline, ?array $progress, bool $easyOnFloor): string
    {
        return match ($reason) {
            WeekSizeReason::Recovery => 'a recovery week, lighter on purpose.',
            WeekSizeReason::Taper => 'the taper: less running now, fresher legs on race day.',
            WeekSizeReason::Floor => $easyOnFloor
                ? 'your easy runs sit at the '.TrainingBaseline::EASY_FLOOR_MINUTES.'-minute minimum, and that sets the size.'
                : 'your long run sits at its minimum, and that sets the size.',
            WeekSizeReason::ShortRuns => 'your recent runs are short, so this week stays small.',
            WeekSizeReason::Comeback => sprintf('coming back from a break: step %d of %d.', $progress['step'] ?? 1, $progress['steps'] ?? 1),
            WeekSizeReason::Raised, WeekSizeReason::Lowered => self::movedLine($season, self::levelKm($season, $baseline)),
            WeekSizeReason::Building => 'building toward race day, a little more at a time.',
            WeekSizeReason::Steady => "a steady week, your level hasn't moved.",
        };
    }

    private static function movedLine(Season $season, float $levelKm): string
    {
        $fromKm = (float) $season->anchor_moved_from_km;

        return sprintf('your plan moved %s this week, from %s to %s km.', $levelKm > $fromKm ? 'up' : 'down', self::km($fromKm), self::km($levelKm));
    }

    private static function comebackStepWhy(Season $season, float $fromKm, Carbon $today): string
    {
        $next = SeasonService::returnProgress($season, $today)['next'] ?? null;
        $moved = sprintf('your plan moves from %s to %s km a week.', self::km($fromKm), self::km($season->levelKm()));

        return $next === null ? $moved : sprintf('%s next is %s km, %s', $moved, self::km($next['km']), self::nextStepTerms($next['in_weeks']));
    }

    private static function nextStepTerms(int $inWeeks): string
    {
        return sprintf('after %d %s, if you run at least %d%% of the plan.', $inWeeks, $inWeeks === 1 ? 'week' : 'weeks', (int) round(SeasonService::FOLLOWED_SHARE * 100));
    }

    /** How far the level moved this week, in the one decimal the copy shows. */
    private static function movedKm(Season $season, Carbon $weekStart): float
    {
        return $season->anchor_moved_from_km !== null && $season->anchor_moved_on?->isSameDay($weekStart) === true
            ? round($season->levelKm(), 1) - round($season->anchor_moved_from_km, 1)
            : 0.0;
    }

    /**
     * @param  Baseline  $baseline
     * @return Fact
     */
    private static function levelFact(Season $season, Carbon $weekStart, array $baseline): array
    {
        $movedFromKm = $season->anchor_moved_on?->isSameDay($weekStart) === true ? $season->anchor_moved_from_km : null;
        $levelKm = self::levelKm($season, $baseline);

        return [
            'label' => 'built on',
            'value' => self::km($levelKm).' km a week',
            'note' => match (true) {
                self::comebackSetsLevel($season) => 'climbing back to the '.self::km((float) $season->return_level_km).' km a week you ran before the break.',
                $movedFromKm !== null && self::km($movedFromKm) !== self::km($levelKm) => 'it was '.self::km($movedFromKm).' km until this week.',
                default => 'your current level. single weeks land above or below it.',
            },
        ];
    }

    /**
     * @param  Baseline  $baseline
     * @param  Collection<int, PlannedSession>  $week
     * @return list<Fact>
     */
    private static function limitFacts(PlanPhase $phase, array $baseline, Collection $week, float $multiplier, bool $easyOnFloor, bool $longOnFloor, bool $longUnderCap, float $longestKm): array
    {
        $facts = [];
        if ($easyOnFloor) {
            $facts[] = [
                'label' => 'shortest easy run',
                'value' => TrainingBaseline::EASY_FLOOR_MINUTES.' min',
                'note' => 'about '.self::km(SegmentGenerator::easyFloorKm($baseline['easy_floor_km'])).' km for you. easy runs never go under it, even when your level asks for less.',
            ];
        }

        $longKm = self::kmOf(SessionType::Long, $week, $baseline, $multiplier);
        if ($longOnFloor) {
            return [...$facts, ['label' => 'shortest long run', 'value' => self::km((float) $longKm).' km', 'note' => 'a quarter longer than your shortest easy run.']];
        }

        $capShare = PhaseSchedule::longRunCapShare($phase);
        if ($longUnderCap) {
            $facts[] = [
                'label' => 'longest run',
                'value' => self::km((float) $longKm).' km',
                'note' => match (true) {
                    $longKm < $baseline['long_run_progression_cap_km'] => sprintf('a lighter week keeps it to %d%% of what your recent runs allow.', (int) round($capShare * 100)),
                    $longKm <= round($longestKm * TrainingBaseline::MAX_RECENT_LONG_RUN_INCREASE, 1) => 'at most 10% past your longest of the last 30 days.',
                    default => 'kept short until the last 30 days hold a longer run.',
                },
            ];
        } elseif ($longKm !== null && $longKm >= round($baseline['long_run_cap_km']->longKm, 1)) {
            $facts[] = ['label' => 'longest run', 'value' => self::km($longKm).' km', 'note' => 'as long as this plan lets it get.'];
        }

        return $facts;
    }

    /**
     * @param  ReturnProgress|null  $progress
     * @return Fact
     */
    private static function growthFact(Season $season, PlanPhase $phase, ?array $progress, bool $growsAsWritten): array
    {
        return ['label' => 'to grow', ...match (true) {
            $phase === PlanPhase::Taper => ['value' => 'after the race', 'note' => 'nothing grows during the taper.'],
            $progress !== null && $progress['next'] === null => ['value' => 'after the comeback', 'note' => 'your plan already holds more than you ran before the break.'],
            $progress !== null => [
                'value' => self::km($progress['next']['km']).' km a week next',
                'note' => self::nextStepTerms($progress['next']['in_weeks']),
            ],
            $season->increases_held => ['value' => 'on hold', 'note' => 'it waits until your recent runs are scored.'],
            default => [
                'value' => AnchorGrowth::STEADY_WEEKS.' steady weeks',
                'note' => $growsAsWritten
                    ? 'run the weeks as planned and keep the easy runs easy.'
                    : 'run a little more than planned each week and keep the easy runs easy.',
            ],
        }];
    }

    /**
     * The week at its training size, with a recovery or taper week's cut undone.
     *
     * @param  Collection<int, PlannedSession>  $week
     * @return Collection<int, PlannedSession>
     */
    private static function uncutWeek(Collection $week, PlanPhase $phase, float $uncutMultiplier): Collection
    {
        $uncutPhase = in_array($phase, self::LIGHTER_PHASES, true) ? PlanPhase::Base : $phase;

        return $week->map(static fn (PlannedSession $session): PlannedSession => (clone $session)->fill(['phase' => $uncutPhase, 'volume_multiplier' => $uncutMultiplier]));
    }

    /**
     * Whether a training week run exactly as written passes what its level asks for before the floors,
     * which is how {@see AnchorGrowth} reads it.
     *
     * @param  Collection<int, PlannedSession>  $uncutWeek
     * @param  Baseline  $baseline
     */
    private static function growsAsWritten(Collection $uncutWeek, array $baseline): bool
    {
        $askedKm = PlanRenderer::plannedKmByDate($uncutWeek, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);

        return round(array_sum($askedKm), 1) > round(array_sum(PlanRenderer::unflooredKmByDate($uncutWeek, $baseline)), 1);
    }

    /**
     * Whether the 110% cap takes the week under the level it is built on, or under its days' share of
     * that level when the plan starts midweek. The race's pull on the long run is left out, so a long
     * run that is only short of the race does not count.
     *
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     */
    private static function capKeepsUnderLevel(Season $season, Collection $week, array $baseline): bool
    {
        $cap = $baseline['long_run_cap_km'];
        $levelLongRunKm = $cap->otherDaysBaselineKm ?? $baseline['long_run_km'];
        $weekKm = static fn (float $longRunKm, float $progressionCapKm): float => round(array_sum(PlanRenderer::plannedKmByDate($week, $longRunKm, $cap, $baseline['self_scaled'], $progressionCapKm, $baseline['easy_floor_km'])), 1);
        $capKm = $baseline['long_run_progression_cap_km'];

        return $weekKm($baseline['long_run_km'], $capKm) < round(self::levelKm($season, $baseline) * $week->count() / Carbon::DAYS_PER_WEEK, 1)
            && $weekKm($levelLongRunKm, $capKm) < $weekKm($levelLongRunKm, INF);
    }

    /**
     * Whether a race block is climbing this week: the ramp lifts it past its level, a race moved later
     * has it climbing back to that level, or the long run is still short of the race's distance under
     * the 110% cap.
     *
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     */
    private static function builds(Season $season, PlanPhase $phase, Collection $week, array $baseline, float $multiplier, bool $longUnderCap): bool
    {
        if ($season->race_goal_id === null || $season->increases_held || in_array($phase, self::LIGHTER_PHASES, true)) {
            return false;
        }

        return $longUnderCap || array_any(
            [SessionType::Easy, SessionType::Long],
            static fn (SessionType $type): bool => self::kmOf($type, $week, $baseline, $multiplier) !== self::kmOf($type, $week, $baseline, 1.0),
        );
    }

    /**
     * Null when the week has no such day. A floor over the 110% cap is not reached, so that day sits on the cap.
     *
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     */
    private static function sitsOnFloor(SessionType $type, Collection $week, array $baseline, float $multiplier): ?bool
    {
        $km = self::kmOf($type, $week, $baseline, $multiplier);

        return $km === null ? null : $km === round(SegmentGenerator::floorKmFor($type, $baseline['easy_floor_km']), 1)
            && $km > self::kmOf($type, $week, [...$baseline, 'easy_floor_km' => null], $multiplier);
    }

    /**
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     */
    private static function longRunMeetsCap(Collection $week, array $baseline, float $multiplier): bool
    {
        return self::kmOf(SessionType::Long, $week, $baseline, $multiplier) < self::kmOf(SessionType::Long, $week, [...$baseline, 'long_run_progression_cap_km' => INF], $multiplier);
    }

    /**
     * What the week's first day of this type asks for; its Easy days all ask the same.
     *
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     */
    private static function kmOf(SessionType $type, Collection $week, array $baseline, float $multiplier): ?float
    {
        $day = $week->first(static fn (PlannedSession $session): bool => $session->session_type === $type && $session->race_moved_ran_km === null);

        return $day === null ? null : SegmentGenerator::coreKmFor(
            $type,
            PlanRenderer::easyDayCount($week),
            $baseline['long_run_km'],
            $multiplier,
            $baseline['long_run_cap_km'],
            longRunProgressionCapKm: $baseline['long_run_progression_cap_km'],
            fallOffTilt: $day->fall_off_tilt,
            prescription: IntensityPrescription::fromSession($day),
            easyFloorKm: $baseline['easy_floor_km'],
            phase: $day->phase,
        );
    }

    /** A race season's volume floor can hold the level above the comeback's own step. */
    private static function comebackSetsLevel(Season $season): bool
    {
        return $season->return_level_km !== null && (float) $season->anchor_weekly_volume_km >= (float) $season->volume_floor_km;
    }

    /** @param  Baseline  $baseline */
    private static function levelKm(Season $season, array $baseline): float
    {
        return max($season->levelKm(), $baseline['weekly_volume_km']);
    }

    private static function km(float $km): string
    {
        return DecimalFormatter::trimmed($km);
    }
}
