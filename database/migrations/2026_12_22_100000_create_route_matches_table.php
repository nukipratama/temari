<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('route_matches', function (Blueprint $table): void {
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('earlier_activity_id')->constrained('activities')->cascadeOnDelete();

            $table->primary(['activity_id', 'earlier_activity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_matches');
    }
};
