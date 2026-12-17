<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /** @contract-migration */
    public function up(): void
    {
        Schema::table('training_preferences', function (Blueprint $table): void {
            $table->dropColumn('goal_type');
        });
    }

    public function down(): void
    {
        Schema::table('training_preferences', function (Blueprint $table): void {
            $table->string('goal_type')->nullable()->after('sessions_per_week');
        });
    }
};
