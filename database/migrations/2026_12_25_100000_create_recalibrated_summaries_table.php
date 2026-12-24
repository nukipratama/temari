<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('recalibrated_summaries', function (Blueprint $table): void {
            $table->foreignId('activity_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('zones_hash', 32);
            $table->json('stream_summary')->nullable();
            $table->double('trimp_edwards')->nullable();
            $table->text('record_times')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recalibrated_summaries');
    }
};
