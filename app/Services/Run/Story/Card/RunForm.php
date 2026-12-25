<?php

declare(strict_types=1);

namespace App\Services\Run\Story\Card;

/**
 * Which composition the run earns. Resolved in {@see CardFacts::from()} and
 * read by every print, so "form follows the run" means the same thing on all of
 * them.
 */
enum RunForm: string
{
    case Easy = 'easy';
    case Long = 'long';
    case Race = 'race';
    case Pr = 'pr';
    case NoGps = 'nogps';
}
