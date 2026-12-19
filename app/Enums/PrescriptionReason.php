<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why the plan gave a day the session it has, stored on the row, with the one line the app and the
 * notifications both show for it. `null` on a row also covers a reason the plan no longer gives.
 */
enum PrescriptionReason: string
{
    case ConservativeStart = 'conservative start with sparse comparable evidence';
    case Progressed = 'progressed after the latest comparable session was hit';
    case SteppedDown = 'stepped down after the latest comparable session was too hard';
    case Held = 'held after the latest comparable session';
    case CarriedOver = 'carried over from the last build quality session';
    case HalfOfPeak = 'half the last peak session, at its pace and rep length';
    case TwoRunWeek = 'modest quality for an established two-run week';
    case EasyTimeReserve = 'bounded by this week’s easy-time reserve';
    case DayDistance = 'bounded by the distance this day holds';
    case FastFinish = 'fast finish at race pace';
    case TrialForQuality = 'a time trial in place of this week’s quality session';
    case TrialForEasyRun = 'a time trial in place of an easy run';
    case TrialForLongRun = 'a time trial in place of the long run';
    case NoSafeRoom = 'easy because the week has no safe room for meaningful quality';
    case BudgetSpent = 'easy because the weekly hard-minute budget is spent';
    case HardDaysFull = 'easy because the weekly hard-day budget is already full';
    case HardDaySpacing = 'easy to preserve recovery between hard days';
    case DayTooShort = 'easy because the outing cannot safely fit the minimum quality structure';
    case UnmeasuredHardRun = 'easy because demanding work this week has unmeasured hard minutes';
    case RaceRecovery = 'easy while recovering from the race';
    case NoFastFinishBudget = 'no fast finish because the weekly hard-minute budget is spent';
    case NoFastFinishHardDays = 'no fast finish because the week already has two hard days';
    case NoFastFinishSpacing = 'no fast finish to preserve recovery between hard days';

    /** Whether the reason explains hard work the day holds, rather than why it has none. */
    public function explainsWork(): bool
    {
        return match ($this) {
            self::ConservativeStart, self::Progressed, self::SteppedDown, self::Held, self::CarriedOver, self::HalfOfPeak,
            self::TwoRunWeek, self::EasyTimeReserve, self::DayDistance, self::FastFinish,
            self::TrialForQuality, self::TrialForEasyRun, self::TrialForLongRun => true,
            self::NoSafeRoom, self::BudgetSpent, self::HardDaysFull, self::HardDaySpacing, self::DayTooShort,
            self::UnmeasuredHardRun, self::RaceRecovery,
            self::NoFastFinishBudget, self::NoFastFinishHardDays, self::NoFastFinishSpacing => false,
        };
    }

    /** Whether the week's two-hard-day count took the hard work off the day. */
    public function isHardDayCount(): bool
    {
        return $this === self::HardDaysFull || $this === self::NoFastFinishHardDays;
    }

    /** What a time trial takes the place of, null for any other reason. */
    public function trialReplaces(): ?string
    {
        return match ($this) {
            self::TrialForQuality => "this week's quality session",
            self::TrialForEasyRun => 'an easy run',
            self::TrialForLongRun => "this week's long run",
            default => null,
        };
    }

    public function line(): string
    {
        return match ($this) {
            self::ConservativeStart => 'starting modest. not enough sessions like this yet to size it up.',
            self::Progressed => 'a step up. you hit the last one.',
            self::SteppedDown => 'a notch down. the last one ran too hot.',
            self::Held => 'same dose as last time. nail it before it grows.',
            self::CarriedOver => 'picks up where your last build session left off.',
            self::HalfOfPeak => 'half your last peak session, at the same pace. enough to stay sharp.',
            self::TwoRunWeek => 'kept short. two runs a week leave room for ten hard minutes at most.',
            self::EasyTimeReserve => 'capped so the week keeps enough easy running around it.',
            self::DayDistance => 'a shorter set. your recent runs are too short for the full one.',
            self::FastFinish => "you've run this far lately, so the end can go faster.",
            self::TrialForQuality, self::TrialForEasyRun, self::TrialForLongRun => "it takes the place of {$this->trialReplaces()}.",
            self::NoSafeRoom => 'kept easy. the week has no safe room for real quality.',
            self::BudgetSpent => "kept easy. this week's hard minutes are already spent.",
            self::HardDaysFull, self::NoFastFinishHardDays => 'this week already has two hard days, so this one is easy.',
            self::HardDaySpacing => 'kept easy. too close to another hard day.',
            self::DayTooShort => "kept easy. the day's too short to fit a proper quality set.",
            self::UnmeasuredHardRun => "kept easy. a hard run this week couldn't be measured, so the plan leaves room for it.",
            self::RaceRecovery => "kept easy. you're still recovering from the race.",
            self::NoFastFinishBudget => "no fast finish. this week's hard minutes are already spent.",
            self::NoFastFinishSpacing => 'no fast finish. too close to another hard day.',
        };
    }

    /**
     * The line for a day the weekly hard-minute budget changed, with the budget's own numbers.
     *
     * @param  array{cap_minutes: int, left_minutes: int, needed_minutes: int}  $budget
     */
    public static function budgetLine(?self $reason, array $budget): string
    {
        $used = $budget['cap_minutes'] - $budget['left_minutes'];
        $spent = "{$used} of this week's {$budget['cap_minutes']} hard min are spent or booked";

        return match ($reason) {
            self::NoFastFinishBudget => "{$spent}. the {$budget['needed_minutes']}-min fast finish doesn't fit.",
            self::BudgetSpent => "{$spent}, so this one stays easy.",
            default => "{$spent}, which leaves {$budget['left_minutes']} for this one.",
        };
    }
}
