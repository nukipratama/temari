<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why the periodizer changed this week from what the phase schedule alone
 * would have produced ({@see \App\Services\Run\Plan\PlanAdapter}). Exactly
 * one reason wins per week, in the priority order the adapter evaluates
 * them: adherence first, then how last week was actually run, missed
 * stimulus, and race-pace feedback last. `LowReadiness`, `HighMonotony`,
 * `HighStrain` and `BehindRacePace` are no longer produced; stored weeks may
 * still carry them.
 */
enum AdaptationReason: string
{
    case Steady = 'steady';
    case LowReadiness = 'low_readiness';
    case HighMonotony = 'high_monotony';
    case HighStrain = 'high_strain';
    case MissedWeek = 'missed_week';
    case MissedStimulus = 'missed_stimulus';
    case RanTooHard = 'ran_too_hard';
    case BehindRacePace = 'behind_race_pace';
    case AheadOfRacePace = 'ahead_of_race_pace';

    public function isDeload(): bool
    {
        return match ($this) {
            self::LowReadiness, self::HighMonotony, self::HighStrain, self::MissedWeek => true,
            self::Steady, self::MissedStimulus, self::RanTooHard, self::BehindRacePace, self::AheadOfRacePace => false,
        };
    }

    /** Whether the reason moved the week off what the phase schedule asked for. */
    public function changesWeek(): bool
    {
        return ! in_array($this, [self::Steady, self::AheadOfRacePace], true);
    }

    public function headline(): string
    {
        return match ($this) {
            self::Steady => 'on plan',
            self::LowReadiness, self::HighMonotony, self::HighStrain, self::MissedWeek => 'deload week',
            self::MissedStimulus => 'quality holds',
            self::BehindRacePace => 'one more quality session',
            self::RanTooHard => 'one less quality session',
            self::AheadOfRacePace => 'ahead of pace',
        };
    }

    public function detail(int $adherencePct, ?int $stimulusAdherencePct = null, int $qualityDelta = 0): string
    {
        return match ($this) {
            self::Steady => "you finished {$adherencePct}% of last week's sessions. nothing to change, the plan stands.",
            self::LowReadiness => 'your readiness sits at rest-only today, so this week drops to deload volume with no quality work.',
            self::HighMonotony => 'every day last week carried the same load, so this week is a deload.',
            self::HighStrain => 'last week\'s strain ran well past what your fitness supports. this week backs off to deload volume.',
            self::MissedWeek => "you finished {$adherencePct}% of last week's sessions. this week comes back smaller, not doubled.",
            self::MissedStimulus => sprintf(
                "you ran %s of last week's distance, but %s of the latest settled key work landed. %s",
                self::percentageLabel($adherencePct),
                self::percentageLabel($stimulusAdherencePct ?? 0, qualify: true),
                $qualityDelta < 0
                    ? 'the key work was not absorbed, so this week carries one less quality session.'
                    : 'this week does not add another quality session until it does.',
            ),
            self::RanTooHard => 'you ran last week harder than it was written, so this week carries one less quality session. the easy days need somewhere to be easy.',
            self::BehindRacePace => 'your projected finish is behind your goal time. one extra quality session a week from here.',
            self::AheadOfRacePace => 'your projected finish is already inside your goal time. fitness ahead of schedule is not a reason to back off, so the week stands as written.',
        };
    }

    private static function percentageLabel(int $percentage, bool $qualify = false): string
    {
        $label = match ($percentage) {
            0 => 'none',
            50 => 'half',
            100 => 'all',
            default => "{$percentage}%",
        };

        return $qualify && ! in_array($percentage, [0, 100], true) ? "only {$label}" : $label;
    }
}
