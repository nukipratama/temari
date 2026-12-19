<?php

declare(strict_types=1);

namespace App\Console\Commands\Run;

use App\Actions\AI\RecentlyActiveUsers;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanChangeNotice;
use App\Services\Run\Plan\PlanRegenerateCooldown;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Weekly regeneration for every user's periodized plan (see
 * `routes/console.php`). The regenerate is deterministic and free, and runs
 * for every user, demo included.
 */
#[Signature('plan:regenerate {--user= : Limit to one user id}')]
#[Description('Regenerate every user\'s periodized plan today-forward')]
class RegeneratePlanCommand extends Command
{
    public function handle(
        Periodizer $periodizer,
        RecentlyActiveUsers $activeUsers,
        PlanRegenerateCooldown $regenerateCooldown,
        PlanChangeNotice $planChangeNotice,
    ): int {
        $userId = $this->option('user');

        $users = User::query()
            ->when($userId !== null, fn ($query) => $query->where('id', (int) $userId))
            ->cursor();

        $narratable = array_flip($activeUsers->ids());

        $count = 0;
        $failed = 0;
        foreach ($users as $user) {
            // One athlete's data must never cost every athlete after them
            // their week. This ran as a bare loop until a race goal whose day
            // had passed made PhaseSchedule::forRace() throw, and the whole
            // command died on the first user holding one.
            try {
                $periodizer->regenerate($user);
                $planChangeNotice->announceWeek($user, Carbon::today(), weekJustWritten: Carbon::today()->isMonday());

                if (isset($narratable[$user->id])) {
                    $regenerateCooldown->start($user);
                }

                $count++;
            } catch (Throwable $e) {
                $failed++;
                report($e);
                Log::error('plan.regenerate.user_failed', [
                    'user_id' => $user->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Regenerated the plan for {$count} user(s)."
            .($failed > 0 ? " {$failed} failed; see the log." : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
