<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Marks a race created before outcomes existed, but not yet run on the day they were added, as pending, so its result can be asked for. */
return new class () extends Migration {
    public function up(): void
    {
        DB::table('race_goals')
            ->whereNull('outcome')
            ->where('race_date', '>=', '2026-10-02')
            ->update(['outcome' => 'pending']);
    }

    public function down(): void
    {
    }
};
