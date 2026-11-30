<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @param  list<array{model: string|null, prompt_tokens: int, completion_tokens: int, cached_tokens: int}>  $rows
 * @return array<string, float>
 */
function backfillCostUsd(array $rows): array
{
    $original = config('database.connections.analytics');
    config(['database.connections.analytics' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::purge('analytics');

    try {
        Schema::connection('analytics')->create('ai_token_usages', function (Blueprint $table): void {
            $table->id();
            $table->string('model', 128)->nullable();
            $table->unsignedInteger('prompt_tokens');
            $table->unsignedInteger('completion_tokens');
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->unsignedInteger('reasoning_tokens')->default(0);
        });
        DB::connection('analytics')->table('ai_token_usages')->insert($rows);

        $migration = require base_path('database/migrations/analytics/2026_11_30_100000_add_cost_usd_to_ai_token_usages_table.php');
        $migration->up();

        $costs = [];
        foreach (DB::connection('analytics')->table('ai_token_usages')->orderBy('id')->get() as $row) {
            $costs[$row->id.':'.($row->model ?? 'null')] = (float) $row->cost_usd;
        }

        return $costs;
    } finally {
        config(['database.connections.analytics' => $original]);
        DB::purge('analytics');
    }
}

it('prices every past row of a priced model at its frozen rate, cached input at the cache rate', function (): void {
    $costs = backfillCostUsd([
        ['model' => 'nuki-5.2', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 100_000, 'cached_tokens' => 600_000],
        ['model' => 'smart', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 100_000, 'cached_tokens' => 600_000],
        ['model' => 'nuki-5.4-mini', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 100_000, 'cached_tokens' => 600_000],
        ['model' => 'fast', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 100_000, 'cached_tokens' => 600_000],
    ]);

    expect($costs['1:nuki-5.2'])->toEqualWithDelta(0.4 * 1.75 + 0.6 * 0.17 + 0.1 * 14.00, 1e-8)
        ->and($costs['2:smart'])->toEqualWithDelta(0.4 * 1.75 + 0.6 * 0.17 + 0.1 * 14.00, 1e-8)
        ->and($costs['3:nuki-5.4-mini'])->toEqualWithDelta(0.4 * 0.75 + 0.6 * 0.075 + 0.1 * 4.50, 1e-8)
        ->and($costs['4:fast'])->toEqualWithDelta(0.4 * 0.75 + 0.6 * 0.075 + 0.1 * 4.50, 1e-8);
});

it('bills a cached count above the prompt count as all-cached, never negative input', function (): void {
    $costs = backfillCostUsd([
        ['model' => 'nuki-5.4-mini', 'prompt_tokens' => 1_000, 'completion_tokens' => 0, 'cached_tokens' => 5_000],
    ]);

    expect($costs['1:nuki-5.4-mini'])->toEqualWithDelta(1_000 * 0.075 / 1_000_000, 1e-10);
});

it('leaves a row of an unpriced or unnamed model at zero, as it cost before', function (): void {
    $costs = backfillCostUsd([
        ['model' => 'gpt-4o', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 1_000_000, 'cached_tokens' => 0],
        ['model' => null, 'prompt_tokens' => 1_000_000, 'completion_tokens' => 1_000_000, 'cached_tokens' => 0],
    ]);

    expect($costs)->toBe(['1:gpt-4o' => 0.0, '2:null' => 0.0]);
});
