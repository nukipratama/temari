<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Run\Metrics\PersonalRecords;
use Illuminate\Database\Migrations\Migration;

/** Writes every athlete's past record steps by re-detecting their records oldest-first. */
return new class () extends Migration {
    public function up(): void
    {
        $personalRecords = app(PersonalRecords::class);

        User::query()
            ->whereHas('activities')
            ->eachById(static fn (User $user) => $personalRecords->rebuildForUser($user));
    }

    public function down(): void
    {
    }
};
