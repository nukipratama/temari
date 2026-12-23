<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when an athlete's plan has been regenerated or reconciled with their runs, whether or not a row changed:
 * a late run trims the rest of the week without rewriting it.
 */
final readonly class PlanSettled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $userId)
    {
    }
}
