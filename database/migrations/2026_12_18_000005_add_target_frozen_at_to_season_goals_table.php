<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('season_goals', function (Blueprint $table): void {
            $table->timestamp('target_frozen_at')->nullable()->after('target');
        });
    }

    public function down(): void
    {
        Schema::table('season_goals', function (Blueprint $table): void {
            $table->dropColumn('target_frozen_at');
        });
    }
};
