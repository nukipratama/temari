<?php

declare(strict_types=1);

namespace App\Exceptions\AI;

use RuntimeException;

/**
 * Raised when tokengate refuses a call because temari's key budget is spent. Neither transient
 * nor terminal: the refusal trips {@see \App\Services\AI\GatewayBudgetPause}, and the caller serves
 * its block rule-based the way it would under the app-wide cost ceiling.
 */
class GatewayBudgetExceededException extends RuntimeException
{
}
