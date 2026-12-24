<?php

declare(strict_types=1);

namespace App\Console\Commands\Run;

use App\Jobs\Run\RegenerateWeekPlanJob;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Weekly regeneration for every user's periodized plan (see
 * `routes/console.php`), one queued job per user, demo included. The
 * regenerate is deterministic and free.
 */
#[Signature('plan:regenerate {--user= : Limit to one user id}')]
#[Description('Queue a regeneration of every user\'s periodized plan today-forward')]
class RegeneratePlanCommand extends Command
{
    public function handle(): int
    {
        $userId = $this->option('user');

        $users = User::query()
            ->when($userId !== null, fn ($query) => $query->where('id', (int) $userId))
            ->orderBy('id')
            ->get(['id']);
        foreach ($users as $user) {
            RegenerateWeekPlanJob::dispatch($user->id);
        }

        $this->info("Queued the plan regeneration for {$users->count()} user(s).");

        return self::SUCCESS;
    }
}
