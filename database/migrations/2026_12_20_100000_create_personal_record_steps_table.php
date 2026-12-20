<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('personal_record_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 30);
            $table->double('value_sec');
            $table->foreignId('activity_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('set_at');
            $table->timestamps();

            $table->index(['user_id', 'category', 'set_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_record_steps');
    }
};
