<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Marks a race created before outcomes existed as pending when it was still to be run the day they were added and was not retired before its own day. */
return new class () extends Migration {
    public function up(): void
    {
        DB::table('race_goals')
            ->whereNull('outcome')
            ->where('race_date', '>=', '2026-10-02')
            ->where(fn (Builder $query): Builder => $query->whereNull('completed_at')->orWhereColumn('completed_at', '>=', 'race_date'))
            ->update(['outcome' => 'pending']);
    }

    public function down(): void
    {
    }
};
