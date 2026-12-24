<?php

declare(strict_types=1);

namespace App\Jobs\Run;

use App\Actions\AI\RecentlyActiveUsers;
use App\Console\SchedulerChain;
use App\Models\User;
use App\Services\Ops\MaintainerAlerter;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanChangeNotice;
use App\Services\Run\Plan\PlanRegenerateCooldown;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One athlete's share of the weekly `plan:regenerate`. A job that gives up
 * on a Monday clears the command's done-this-week mark, so the next tick tries again.
 */
#[Backoff([30, 120])]
#[MaxExceptions(3)]
#[Timeout(120)]
#[UniqueFor(3600)]
final class RegenerateWeekPlanJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $userId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(50);
    }

    public function handle(
        Periodizer $periodizer,
        PlanChangeNotice $planChangeNotice,
        RecentlyActiveUsers $activeUsers,
        PlanRegenerateCooldown $regenerateCooldown,
        MaintainerAlerter $alerter,
    ): void {
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }

        try {
            $periodizer->regenerate($user);
        } catch (LockTimeoutException) {
            $this->release(10);

            return;
        }

        $planChangeNotice->announceWeek($user, Carbon::today(), weekJustWritten: Carbon::today()->isMonday());
        if ($activeUsers->includes($user)) {
            $regenerateCooldown->start($user);
        }
        $alerter->athletesRecovered($this->incident());
    }

    public function failed(Throwable $exception): void
    {
        Log::error('plan.regenerate.user_failed', [
            'user_id' => $this->userId,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
        if (Carbon::today()->isMonday()) {
            SchedulerChain::forgetDoneThisWeek(SchedulerChain::PLAN_REGENERATE);
        }
        app(MaintainerAlerter::class)->athletesFailed($this->incident(), 1);
    }

    private function incident(): string
    {
        return SchedulerChain::PLAN_REGENERATE." --user={$this->userId}";
    }
}
