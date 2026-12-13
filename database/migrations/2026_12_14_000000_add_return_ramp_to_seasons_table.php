<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('seasons', function (Blueprint $table): void {
            $table->decimal('return_level_km', 6, 2)->nullable()->after('increases_held');
            $table->unsignedSmallInteger('return_break_weeks')->nullable()->after('return_level_km');
            $table->unsignedTinyInteger('return_step')->nullable()->after('return_break_weeks');
            $table->date('return_step_started_at')->nullable()->after('return_step');
        });
    }

    public function down(): void
    {
        Schema::table('seasons', function (Blueprint $table): void {
            $table->dropColumn(['return_level_km', 'return_break_weeks', 'return_step', 'return_step_started_at']);
        });
    }
};
