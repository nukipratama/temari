<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('race_goals', function (Blueprint $table): void {
            $table->timestamp('target_kept_at')->nullable()->after('pacing_position');
            $table->timestamp('date_kept_at')->nullable()->after('target_kept_at');
        });
    }

    public function down(): void
    {
        Schema::table('race_goals', function (Blueprint $table): void {
            $table->dropColumn(['target_kept_at', 'date_kept_at']);
        });
    }
};
