<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each call cost in USD, as the gateway reports it. Rows written before the gateway
 * reported a cost are backfilled from the per-1M rates the app priced them with until now.
 */
return new class () extends Migration {
    /**
     * Frozen copy of config azure_openai.prices on 2026-11-30: input, cached input, output.
     *
     * @var array<string, array{string, string, string}>
     */
    private const array RATES_PER_1M = [
        'nuki-5.2' => ['1.75', '0.17', '14.00'],
        'smart' => ['1.75', '0.17', '14.00'],
        'nuki-5.4-mini' => ['0.75', '0.075', '4.50'],
        'fast' => ['0.75', '0.075', '4.50'],
    ];

    public function up(): void
    {
        Schema::connection('analytics')->table('ai_token_usages', function (Blueprint $table): void {
            $table->decimal('cost_usd', 12, 8)->default(0)->after('reasoning_tokens');
        });

        $cached = 'CASE WHEN cached_tokens > prompt_tokens THEN prompt_tokens WHEN cached_tokens < 0 THEN 0 ELSE cached_tokens END';

        foreach (self::RATES_PER_1M as $model => [$input, $cachedInput, $output]) {
            DB::connection('analytics')->table('ai_token_usages')
                ->where('model', $model)
                ->update([
                    // Multiplied rather than divided by 1e6 so MySQL keeps every decimal place.
                    'cost_usd' => DB::raw(
                        "((prompt_tokens - ({$cached})) * {$input} + ({$cached}) * {$cachedInput} + completion_tokens * {$output}) * 0.000001",
                    ),
                ]);
        }
    }

    public function down(): void
    {
        Schema::connection('analytics')->table('ai_token_usages', function (Blueprint $table): void {
            $table->dropColumn('cost_usd');
        });
    }
};
