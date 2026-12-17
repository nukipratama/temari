<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Actions\Run\Plan\ResolvePlannedSessionsAction;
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
 * @phpstan-type WeekSize array{reason: string, changed: bool, line: string, facts: list<Fact>}
 */
final readonly class WeekSizeExplainer
{
    public function __construct(
        private TrainingBaseline $baseline,
        private ResolvePlannedSessionsAction $plannedSessions,
        private ResolveSeasonAction $season,
    ) {
    }

    /** @return WeekSize|null null unless something changed this week */
    public function changeFor(User $user, Carbon $today): ?array
    {
        $season = $this->season->currentAsOf($user->id, $today);
        $weekSize = $season instanceof Season ? $this->explain($user, $season, $today) : null;

        return $weekSize !== null && $weekSize['changed'] ? $weekSize : null;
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
        $reason = self::reasonFor($season, $phase, $weekStart, $easyOnFloor, $longOnFloor, self::builds($season, $week, $baseline, $multiplier, $longUnderCap));

        return [
            'reason' => $reason->value,
            'changed' => match ($reason) {
                WeekSizeReason::Recovery, WeekSizeReason::Raised, WeekSizeReason::Lowered => true,
                WeekSizeReason::Taper => $phaseByWeek->get($weekStart->copy()->subWeek()->toDateString()) !== PlanPhase::Taper,
                WeekSizeReason::Comeback => $season->return_step_started_at?->isSameDay($weekStart) === true,
                WeekSizeReason::Floor, WeekSizeReason::Building, WeekSizeReason::Steady => false,
            },
            'line' => self::line($reason, $season, $baseline, $easyOnFloor === true),
            'facts' => [
                self::levelFact($season, $weekStart, $baseline),
                ...self::limitFacts($phase, $baseline, $week, $multiplier, $easyOnFloor === true, $longOnFloor === true, $longUnderCap),
                self::growthFact($season, $phase, $easyOnFloor === true || $longOnFloor === true),
            ],
        ];
    }

    /**
     * A recovery or taper week is named for its cut only where one shows: with every run on its floor
     * the week is no lighter. Elsewhere the easy runs decide, since they are most of the week.
     */
    private static function reasonFor(Season $season, PlanPhase $phase, Carbon $weekStart, ?bool $easyOnFloor, ?bool $longOnFloor, bool $builds): WeekSizeReason
    {
        $isCut = in_array($phase, [PlanPhase::Deload, PlanPhase::Taper], true);
        if ($isCut && ($longOnFloor !== true || $easyOnFloor === false)) {
            return $phase === PlanPhase::Taper ? WeekSizeReason::Taper : WeekSizeReason::Recovery;
        }

        $movedKm = $season->anchor_moved_from_km !== null && $season->anchor_moved_on?->isSameDay($weekStart) === true
            ? round($season->levelKm() - $season->anchor_moved_from_km, 1)
            : 0.0;

        return match (true) {
            $easyOnFloor ?? $longOnFloor === true => WeekSizeReason::Floor,
            self::comebackSetsLevel($season) => WeekSizeReason::Comeback,
            $movedKm > 0.0 => WeekSizeReason::Raised,
            $movedKm < 0.0 => WeekSizeReason::Lowered,
            $builds => WeekSizeReason::Building,
            default => WeekSizeReason::Steady,
        };
    }

    /** @param  Baseline  $baseline */
    private static function line(WeekSizeReason $reason, Season $season, array $baseline, bool $easyOnFloor): string
    {
        $levelKm = self::km(self::levelKm($season, $baseline));
        $progress = SeasonService::returnProgress($season);

        return match ($reason) {
            WeekSizeReason::Recovery => 'a recovery week, lighter on purpose.',
            WeekSizeReason::Taper => 'the taper: less running now, fresher legs on race day.',
            WeekSizeReason::Floor => $easyOnFloor
                ? 'your easy runs sit at the '.TrainingBaseline::EASY_FLOOR_MINUTES.'-minute minimum, and that sets the size.'
                : 'your long run sits at its minimum, and that sets the size.',
            WeekSizeReason::Comeback => sprintf('coming back from a break: step %d of %d.', $progress['step'] ?? 1, $progress['steps'] ?? 1),
            WeekSizeReason::Raised => sprintf('your plan moved up this week, from %s to %s km.', self::km((float) $season->anchor_moved_from_km), $levelKm),
            WeekSizeReason::Lowered => sprintf('your plan moved down this week, from %s to %s km.', self::km((float) $season->anchor_moved_from_km), $levelKm),
            WeekSizeReason::Building => 'building toward race day, a little more at a time.',
            WeekSizeReason::Steady => "a steady week, holding your level at {$levelKm} km.",
        };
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
                default => 'your level, averaged over training and recovery weeks.',
            },
        ];
    }

    /**
     * @param  Baseline  $baseline
     * @param  Collection<int, PlannedSession>  $week
     * @return list<Fact>
     */
    private static function limitFacts(PlanPhase $phase, array $baseline, Collection $week, float $multiplier, bool $easyOnFloor, bool $longOnFloor, bool $longUnderCap): array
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
                'note' => $capShare < 1.0
                    ? sprintf('a lighter week keeps it to %d%% of what your recent runs allow.', (int) round($capShare * 100))
                    : 'at most 10% past your longest of the last 30 days.',
            ];
        } elseif ($longKm !== null && $longKm >= round($baseline['long_run_cap_km']->longKm, 1)) {
            $facts[] = ['label' => 'longest run', 'value' => self::km($longKm).' km', 'note' => 'as long as this plan lets it get.'];
        }

        return $facts;
    }

    /**
     * The level grows past what it asks for before the floors, so a week they lift counts as growth when
     * run as written and any other week does not.
     *
     * @return Fact
     */
    private static function growthFact(Season $season, PlanPhase $phase, bool $floorLiftsWeek): array
    {
        $progress = SeasonService::returnProgress($season);

        return ['label' => 'to grow', ...match (true) {
            $phase === PlanPhase::Taper => ['value' => 'after the race', 'note' => 'nothing grows during the taper.'],
            $progress !== null && $progress['next_km'] === null => ['value' => 'after the comeback', 'note' => 'your plan already holds more than you ran before the break.'],
            $progress !== null => [
                'value' => self::km($progress['next_km']).' km a week next',
                'note' => sprintf(
                    'after %d %s, if you run at least %d%% of the plan.',
                    $progress['step_weeks'] * $progress['next_in_steps'],
                    $progress['step_weeks'] * $progress['next_in_steps'] === 1 ? 'week' : 'weeks',
                    (int) round(SeasonService::FOLLOWED_SHARE * 100),
                ),
            ],
            $season->increases_held => ['value' => 'on hold', 'note' => 'it waits until your recent runs are scored.'],
            default => [
                'value' => AnchorGrowth::STEADY_WEEKS.' steady weeks',
                'note' => $floorLiftsWeek
                    ? 'run the weeks as planned and keep the easy runs easy.'
                    : 'run a little more than planned each week and keep the easy runs easy.',
            ],
        }];
    }

    /**
     * Whether a race block asks this week for more than its level: the ramp lifts it, or the long run
     * is still climbing to the race's distance under the 110% cap.
     *
     * @param  Collection<int, PlannedSession>  $week
     * @param  Baseline  $baseline
     */
    private static function builds(Season $season, Collection $week, array $baseline, float $multiplier, bool $longUnderCap): bool
    {
        if ($season->race_goal_id === null || $season->increases_held) {
            return false;
        }

        return $longUnderCap || array_any(
            [SessionType::Easy, SessionType::Long],
            static fn (SessionType $type): bool => self::kmOf($type, $week, $baseline, $multiplier) > self::kmOf($type, $week, $baseline, 1.0),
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
        $day = $week->first(static fn (PlannedSession $session): bool => $session->session_type === $type);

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
