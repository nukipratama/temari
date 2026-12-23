<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Run\Story\RouteMatchRecorder;
use Illuminate\Database\Migrations\Migration;

/** Pairs every athlete's existing runs that share a route; ingest pairs each new run from here on. */
return new class () extends Migration {
    public function up(): void
    {
        $recorder = app(RouteMatchRecorder::class);

        User::query()
            ->whereHas('activities')
            ->eachById(static fn (User $user) => $recorder->rebuildForUser($user));
    }

    public function down(): void
    {
    }
};
