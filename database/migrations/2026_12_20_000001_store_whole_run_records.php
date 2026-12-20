<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Run\Metrics\PersonalRecords;
use Illuminate\Database\Migrations\Migration;

/** Stores each athlete's whole-run record times, which hard-effort reads take instead of scanning every run's splits. */
return new class () extends Migration {
    public function up(): void
    {
        $personalRecords = app(PersonalRecords::class);

        User::query()
            ->whereHas('activities')
            ->eachById(static fn (User $user) => $personalRecords->storeWholeRunRecords($user));
    }

    public function down(): void
    {
    }
};
