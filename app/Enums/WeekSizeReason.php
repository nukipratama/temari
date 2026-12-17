<?php

declare(strict_types=1);

namespace App\Enums;

/** What decides the size of the current training week, as {@see \App\Services\Run\Plan\WeekSizeExplainer} reads it. */
enum WeekSizeReason: string
{
    case Recovery = 'recovery';
    case Taper = 'taper';
    case Floor = 'floor';
    case ShortRuns = 'short_runs';
    case Comeback = 'comeback';
    case Raised = 'raised';
    case Lowered = 'lowered';
    case Building = 'building';
    case Steady = 'steady';
}
