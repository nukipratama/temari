<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table): void {
            $table->index(['user_id', 'fetched_at']);
        });
        Schema::table('planned_sessions', function (Blueprint $table): void {
            $table->index(['status', 'date', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('planned_sessions', function (Blueprint $table): void {
            $table->dropIndex(['status', 'date', 'user_id']);
        });
        Schema::table('activities', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'fetched_at']);
        });
    }
};
