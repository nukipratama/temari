<?php

declare(strict_types=1);

use App\Models\ActivityDetail;
use App\Services\AI\RuleBased\RuleBasedRunInsights;

/** @param  array<string, mixed>  $attributes */
function detailWith(array $attributes): ActivityDetail
{
    return new ActivityDetail(['activity_id' => 1, ...$attributes]);
}

it('returns no claims for a run with no notable stream data', function (): void {
    expect(RuleBasedRunInsights::claims(detailWith([])))->toBe([]);
});

// ── decoupling ───────────────────────────────────────────────────────

it('blames the heat rather than the aerobic base when a hot run decouples', function (): void {
    $hot = detailWith(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 14.2], 'weather_temp_c' => 33, 'weather_humidity_pct' => 60]);
    $mild = detailWith(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 14.2], 'weather_temp_c' => 24]);

    expect(RuleBasedRunInsights::claims($hot)[0])
        ->toMatchArray(['anchor' => 'metric:decoupling', 'value' => '+14.2%'])
        ->and(RuleBasedRunInsights::claims($hot)[0]['text'])->toContain('heat talking')
        ->and(RuleBasedRunInsights::claims($mild)[0]['text'])->toContain('not drinking enough')
        ->and(RuleBasedRunInsights::claims($mild)[0]['text'])->not->toContain('aerobic base');
});

it('writes a one-sentence claim in lowercase and a two-sentence claim in sentence case', function (): void {
    $summary = ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 14.2];
    $hot = detailWith(['stream_summary' => $summary, 'weather_temp_c' => 33, 'weather_humidity_pct' => 60]);
    $mild = detailWith(['stream_summary' => $summary, 'weather_temp_c' => 24]);

    expect(RuleBasedRunInsights::claims($hot)[0]['text'])->toStartWith('decoupling climbed')
        ->and(RuleBasedRunInsights::claims($mild)[0]['text'])->toStartWith('Decoupling drifted up. A long run');
});

// 8.4% sits inside the band ordinary runs occupy, so it reads as normal rather
// than as the aerobic base slipping.
it('calls moderate decoupling normal and stays silent below the floor', function (): void {
    expect(RuleBasedRunInsights::claims(detailWith(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 8.4]]))[0]['text'])
        ->toContain('normal range')
        ->and(RuleBasedRunInsights::claims(detailWith(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 1.1]]))[0]['text'])
        ->toContain('held steady against pace');
});

it('writes a decoupling that came down with its own minus sign, never +-', function (): void {
    expect(RuleBasedRunInsights::claims(detailWith(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => -2.3]]))[0]['value'])
        ->toBe('-2.3%');
});

it('does not turn a versionless historical figure into a new drift claim', function (): void {
    expect(RuleBasedRunInsights::claims(detailWith(['stream_summary' => ['decoupling_pct' => 14.2]])))->toBe([]);
});

// ── split direction ──────────────────────────────────────────────────

it('anchors a negative split to metric:negative_split', function (): void {
    $detail = detailWith(['stream_summary' => [
        'negative_split' => true,
        'per_km' => [['km' => 1, 'pace' => '6:00'], ['km' => 2, 'pace' => '5:30']],
    ]]);

    expect(RuleBasedRunInsights::claims($detail)[0])
        ->toMatchArray(['anchor' => 'metric:negative_split']);
});

it('anchors the fastest km to split:<n> when there is no negative split', function (): void {
    $detail = detailWith(['stream_summary' => ['per_km' => [
        ['km' => 1, 'pace' => '6:00'],
        ['km' => 2, 'pace' => '5:20'],
        ['km' => 3, 'pace' => '5:50'],
    ]]]);

    expect(RuleBasedRunInsights::claims($detail)[0])
        ->toMatchArray(['anchor' => 'split:2', 'value' => '5:20']);
});

it('skips the split claim on fewer than 3 readable km', function (): void {
    $detail = detailWith(['stream_summary' => ['per_km' => [
        ['km' => 1, 'pace' => '6:00'],
        ['km' => 2, 'pace' => '5:20'],
    ]]]);

    expect(RuleBasedRunInsights::claims($detail))->toBe([]);
});

// ── grade ────────────────────────────────────────────────────────────

it('claims a notable climb via metric:grade, and stays quiet on flat terrain', function (): void {
    $steep = detailWith(['stream_summary' => ['max_grade_pct' => 11.5]]);
    $flat = detailWith(['stream_summary' => ['max_grade_pct' => 3.0]]);

    expect(RuleBasedRunInsights::claims($steep)[0])
        ->toMatchArray(['anchor' => 'metric:grade', 'value' => '11.5%'])
        ->and(RuleBasedRunInsights::claims($flat))->toBe([]);
});

// ── zone dominance ───────────────────────────────────────────────────

it('claims the dominant zone once it holds most of the session', function (): void {
    $detail = detailWith(['stream_summary' => ['time_in_zone_pct' => ['Z1' => 5.0, 'Z2' => 85.0, 'Z3' => 10.0]]]);

    expect(RuleBasedRunInsights::claims($detail)[0])
        ->toMatchArray(['anchor' => 'zone:z2', 'value' => '85%']);
});

it('stays quiet on zones when no single zone dominates', function (): void {
    $detail = detailWith(['stream_summary' => ['time_in_zone_pct' => ['Z1' => 30.0, 'Z2' => 35.0, 'Z3' => 35.0]]]);

    expect(RuleBasedRunInsights::claims($detail))->toBe([]);
});

it('derives zone shares from minutes when percentages are missing', function (): void {
    $detail = detailWith(['stream_summary' => ['time_in_zone_min' => ['Z1' => 5.0, 'Z2' => 35.0, 'Z3' => 10.0]]]);

    expect(RuleBasedRunInsights::claims($detail)[0])
        ->toMatchArray(['anchor' => 'zone:z2', 'value' => '70%']);
});

// ── pace variability ─────────────────────────────────────────────────

it('claims notable pace variability via metric:pace_variability', function (): void {
    $detail = detailWith(['stream_summary' => ['pace_variability_sec' => 45.0]]);

    expect(RuleBasedRunInsights::claims($detail)[0])
        ->toMatchArray(['anchor' => 'metric:pace_variability']);
});

// ── shape ────────────────────────────────────────────────────────────

it('caps claims at 3 even when every candidate signal is present', function (): void {
    $detail = detailWith(['stream_summary' => [
        'drift_metric_version' => 2,
        'steady_effort_decoupling_pct' => 8.0,
        'negative_split' => true,
        'max_grade_pct' => 12.0,
        'time_in_zone_pct' => ['Z2' => 90.0],
        'pace_variability_sec' => 45.0,
    ]]);

    expect(RuleBasedRunInsights::claims($detail))->toHaveCount(3);
});

it('every claim carries the anchor/text/value/delta shape', function (): void {
    $detail = detailWith(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 8.0]]);

    expect(RuleBasedRunInsights::claims($detail)[0])
        ->toHaveKeys(['anchor', 'text', 'value', 'delta']);
});
