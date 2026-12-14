<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\PlanPhase;
use Illuminate\Support\Carbon;

/**
 * Which weeks of a season hold a time trial. A race season counts back from
 * race week, a season with no race counts forward from its own start, and a
 * season with no supported time or no quality slot opens with a baseline
 * trial in its second week, the cadence following it; a trial
 * due in a scheduled Deload week falls due the week before it, a trial that
 * cannot be placed in its week moves to the next week of its cycle, and a
 * skipped trial is offered once more the week after. See
 * `docs/decisions/a-time-trial-every-six-weeks.md` and
 * `docs/decisions/a-season-with-no-supported-time-gets-a-baseline-trial.md`.
 */
final class TimeTrialSchedule
{
    public const int CADENCE_WEEKS = 6;

    public const int LAST_TRIAL_WEEKS_BEFORE_RACE = 4;

    public const int TRIAL_FREE_WEEKS_BEFORE_RACE = 2;

    public const int SELF_SCALED_FIRST_WEEK = 3;

    public const int BASELINE_WEEK = 2;

    public const int BASELINE_CLEAR_WEEKS = 4;

    public const int RECENT_EVIDENCE_WEEKS = 4;

    /** @var list<string> */
    private readonly array $dueWeeks;

    /** @var array<string, true> */
    private array $trialWeeks = [];

    private readonly bool $opensWithBaseline;

    private ?string $baselineWeek = null;

    /** @param  list<string>  $deloadWeeks  the Mondays of the arc's Deload weeks */
    public function __construct(private readonly PlanInputs $inputs, array $deloadWeeks = [])
    {
        $this->dueWeeks = array_map(
            static fn (string $due): string => in_array($due, $deloadWeeks, true) ? Carbon::parse($due)->subWeek()->toDateString() : $due,
            self::dueWeeks($inputs),
        );
        $this->opensWithBaseline = self::opensWithBaseline($inputs);
        $baselineAbandoned = array_any($inputs->timeTrials, static fn (array $trial): bool => ($trial['baseline'] ?? false) && $trial['retry'] && $trial['skipped']);
        foreach ($inputs->timeTrials as $trial) {
            $this->trialWeeks[self::weekOf($trial['date'])] = true;
            if (($trial['baseline'] ?? false) && (!$baselineAbandoned || !$trial['skipped'])) {
                $this->baselineWeek = max($this->baselineWeek ?? '', self::weekOf($trial['date']));
            }
        }
    }

    /**
     * The Mondays a trial falls due, oldest first.
     *
     * @return list<string>
     */
    public static function dueWeeks(PlanInputs $inputs): array
    {
        $arcStart = $inputs->arcStart();
        $baseline = self::opensWithBaseline($inputs) ? $arcStart->copy()->addWeeks(self::BASELINE_WEEK - 1) : null;
        $weeks = [];
        if ($inputs->raceDate instanceof Carbon) {
            $first = $baseline?->copy()->addWeeks(self::BASELINE_CLEAR_WEEKS + 1) ?? $arcStart;
            $week = $inputs->raceDate->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(self::LAST_TRIAL_WEEKS_BEFORE_RACE);
            for (; $week->gte($first); $week = $week->copy()->subWeeks(self::CADENCE_WEEKS)) {
                array_unshift($weeks, $week->toDateString());
            }

            return $baseline instanceof Carbon ? [$baseline->toDateString(), ...$weeks] : $weeks;
        }

        $week = $baseline ?? $arcStart->copy()->addWeeks(self::SELF_SCALED_FIRST_WEEK - 1);
        for (; $week->lte($inputs->seasonEnd); $week = $week->copy()->addWeeks(self::CADENCE_WEEKS)) {
            $weeks[] = $week->toDateString();
        }

        return $weeks;
    }

    /** The trial this week should hold, or null. */
    public function forWeek(Carbon $weekStart, PlanPhase $phase): ?TimeTrial
    {
        if (! $this->allows($weekStart, $phase)) {
            return null;
        }

        $aimTimeSec = $this->inputs->timeTrialAimSec;
        $week = $weekStart->toDateString();
        $distanceM = TimeTrial::distanceFor($aimTimeSec === null || ! $this->inputs->hasQualitySlot() ? null : $this->inputs->raceDistanceM);
        $due = array_last(array_filter($this->dueWeeks, static fn (string $dueWeek): bool => $dueWeek <= $week));
        if ($due !== null && ! $this->cycleHasTrial($due) && ! $this->hasEvidenceSince($due)) {
            $baseline = $this->opensWithBaseline && $due === $this->dueWeeks[0];
            if ($baseline || $this->clearOfBaseline($weekStart)) {
                return new TimeTrial($distanceM, $aimTimeSec, baseline: $baseline);
            }
        }

        $previous = $weekStart->copy()->subWeek()->toDateString();
        $skipped = array_find(
            $this->inputs->timeTrials,
            static fn (array $trial): bool => ! $trial['retry'] && $trial['skipped'] && self::weekOf($trial['date']) === $previous,
        );

        $baseline = $skipped['baseline'] ?? false;

        return $skipped !== null && ! isset($this->trialWeeks[$week]) && ! $this->hasEvidenceSince($previous) && ($baseline || $this->clearOfBaseline($weekStart))
            ? new TimeTrial($distanceM, $aimTimeSec, retry: true, baseline: $baseline)
            : null;
    }

    private static function opensWithBaseline(PlanInputs $inputs): bool
    {
        return $inputs->timeTrialAimSec === null
            || ! $inputs->hasQualitySlot()
            || array_any($inputs->timeTrials, static fn (array $trial): bool => $trial['baseline'] ?? false);
    }

    public function placedIn(Carbon $weekStart, bool $baseline = false): void
    {
        $this->trialWeeks[$weekStart->toDateString()] = true;
        if ($baseline) {
            $this->baselineWeek = $weekStart->toDateString();
        }
    }

    /** No other trial lands in the clear weeks after the week the baseline actually ran, however late it slipped. */
    private function clearOfBaseline(Carbon $weekStart): bool
    {
        return $this->baselineWeek === null
            || $weekStart->gte(Carbon::parse($this->baselineWeek)->addWeeks(self::BASELINE_CLEAR_WEEKS + 1));
    }

    private function allows(Carbon $weekStart, PlanPhase $phase): bool
    {
        if ($phase === PlanPhase::Deload) {
            return false;
        }

        return ! PreRaceWindow::contains($weekStart, $this->inputs->raceDate);
    }

    private function cycleHasTrial(string $due): bool
    {
        $next = array_find($this->dueWeeks, static fn (string $dueWeek): bool => $dueWeek > $due);

        return array_any(
            array_keys($this->trialWeeks),
            static fn (string $week): bool => $week >= $due && ($next === null || $week < $next),
        );
    }

    private function hasEvidenceSince(string $week): bool
    {
        $from = Carbon::parse($week)->subWeeks(self::RECENT_EVIDENCE_WEEKS)->toDateString();

        return array_any($this->inputs->timeTrialEvidenceDates, static fn (string $date): bool => $date >= $from);
    }

    private static function weekOf(string $date): string
    {
        return Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
    }
}
