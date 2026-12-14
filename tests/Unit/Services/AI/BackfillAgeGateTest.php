<?php

declare(strict_types=1);

use App\Services\AI\AnalysisType;
use App\Services\AI\BackfillAgeGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-14 09:00:00');
    config()->set('ai.backfill_max_age_days', 84);
});

function backfillAgeGate(): BackfillAgeGate
{
    return new BackfillAgeGate();
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('treats the cutoff day itself as too old and the day before it as narratable', function (): void {
    expect(backfillAgeGate()->isTooOld(Carbon::now()->subDays(84)))->toBeTrue()
        ->and(backfillAgeGate()->isTooOld(Carbon::now()->subDays(83)))->toBeFalse();
});

it('reads the cutoff from config rather than hardcoding it', function (): void {
    config()->set('ai.backfill_max_age_days', 365);

    expect(backfillAgeGate()->isTooOld(Carbon::now()->subDays(84)))->toBeFalse();
});

it('narrates an undated run, since there is no age to judge it by', function (): void {
    expect(backfillAgeGate()->isTooOld(null))->toBeFalse();
});

it('blocks a hand-crafted briefing trigger for a long-past day', function (): void {
    expect(backfillAgeGate()->blocksManualTrigger(AnalysisType::BriefingMascotVoice, 1, '2019-03-05'))->toBeTrue()
        ->and(backfillAgeGate()->blocksManualTrigger(AnalysisType::BriefingMascotVoice, 1, '2026-08-14'))->toBeFalse();
});

it('leaves the chained types to the chain resolver', function (AnalysisType $type): void {
    expect(backfillAgeGate()->blocksManualTrigger($type, 1, null))->toBeFalse();
})->with([
    'post_run_speech' => [AnalysisType::PostRunSpeech],
    'run_insight' => [AnalysisType::RunInsight],
    'weekly_recap' => [AnalysisType::WeeklyRecap],
    'monthly_recap' => [AnalysisType::MonthlyRecap],
]);

it('never blocks the types whose material is current whatever its date', function (): void {
    expect(backfillAgeGate()->blocksManualTrigger(AnalysisType::ProfileVoice, 1, '2019-W03'))->toBeFalse()
        ->and(backfillAgeGate()->blocksManualTrigger(AnalysisType::TrendRead, 1, '30d'))->toBeFalse();
});

it('states a choice for every analysis type, so a new one cannot slip through unjudged', function (): void {
    foreach (AnalysisType::cases() as $type) {
        expect(backfillAgeGate()->blocksManualTrigger($type, 1, null))->toBeBool();
    }
});
