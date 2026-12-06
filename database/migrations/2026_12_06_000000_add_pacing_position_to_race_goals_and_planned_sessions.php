<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('race_goals', function (Blueprint $table): void {
            $table->tinyInteger('pacing_position')->nullable()->after('goal_time_sec');
        });
        Schema::table('planned_sessions', function (Blueprint $table): void {
            $table->tinyInteger('pacing_position')->nullable()->after('fall_off_tilt');
        });
    }

    public function down(): void
    {
        Schema::table('race_goals', function (Blueprint $table): void {
            $table->dropColumn('pacing_position');
        });
        Schema::table('planned_sessions', function (Blueprint $table): void {
            $table->dropColumn('pacing_position');
        });
    }
};
