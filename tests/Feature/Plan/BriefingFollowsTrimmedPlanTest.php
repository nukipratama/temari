<?php

declare(strict_types=1);

use App\Enums\PlannedSessionStatus;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Jobs\AI\AnalyzeBriefingMascotVoiceJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisType;
use App\Services\AI\Narrators\BriefingMascotVoiceNarrator;
use App\Services\AI\RuleBased\RuleBasedNarrationFiller;
use App\Services\Run\Plan\CurrentWeekKm;
use App\Services\Run\Plan\PlanReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

const TRIM_TODAY = '2026-10-08';

beforeEach(fn () => Carbon::setTestNow(TRIM_TODAY.' 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function trimRun(User $user, string $date, float $km): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => $date.' 07:00:00',
        'distance' => $km * 1000,
        'moving_time' => null,
    ]);
}

/** A week with easy days on Wednesday, today and Saturday and a Sunday long run. */
function trimWeek(): User
{
    $user = User::factory()->create();
    trimRun($user, '2026-09-24', 10.0);

    foreach ([
        '2026-10-05' => SessionType::Rest,
        '2026-10-06' => SessionType::Rest,
        '2026-10-07' => SessionType::Easy,
        TRIM_TODAY => SessionType::Easy,
        '2026-10-09' => SessionType::Rest,
        '2026-10-10' => SessionType::Easy,
        '2026-10-11' => SessionType::Long,
    ] as $date => $type) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'phase' => PlanPhase::Deload,
            'session_type' => $type,
            'volume_multiplier' => 1.0,
        ]);
    }

    return $user;
}

function reconcileTrimWeek(User $user): void
{
    User::query()->whereKey($user->id)->update(['plan_reconciliation_pending_from' => '2026-10-07']);
    app(PlanReconciliationService::class)->drain($user->id);
}

function shownKmToday(User $user): float
{
    return nonNull(app(CurrentWeekKm::class)->forUser($user, Carbon::today()))['km_by_date'][TRIM_TODAY];
}

/** @return array<string, mixed> */
function narratorsPlanToday(User $user): array
{
    $days = app(BriefingMascotVoiceNarrator::class)->context($user, Carbon::today())['get_planned_sessions'];

    /** @var array<string, mixed> */
    return arrayOf(data_get($days, 'days.0'));
}

function narratedBriefing(User $user): Analysis
{
    $narrator = Mockery::mock(BriefingMascotVoiceNarrator::class);
    $narrator->shouldReceive('generate')->andReturn('easy run today.');
    app()->instance(BriefingMascotVoiceNarrator::class, $narrator);

    $row = Analysis::factory()->queued()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => TRIM_TODAY,
    ]);
    new AnalyzeBriefingMascotVoiceJob($row->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    return $row->refresh();
}

it('writes the rule-based briefing against the trimmed distance Home shows', function (): void {
    $user = trimWeek();
    $untrimmedKm = shownKmToday($user);
    trimRun($user, '2026-10-07', 12.0);
    trimRun($user, TRIM_TODAY, 3.0);
    $shownKm = shownKmToday($user);
    $row = new Analysis()->forceFill([
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'subject_id' => $user->id,
        'discriminator' => TRIM_TODAY,
    ]);

    expect($shownKm)->toBeLessThan($untrimmedKm)
        ->and(app(RuleBasedNarrationFiller::class)->fillFor($row))
        ->toContain('against '.number_format($shownKm, 1).' km planned');
});

it('narrates the briefing again when a late run trims today after it was written', function (): void {
    $user = trimWeek();
    reconcileTrimWeek($user);
    $writtenAgainstKm = shownKmToday($user);
    $briefing = narratedBriefing($user);
    Bus::fake([AnalyzeBriefingMascotVoiceJob::class]);

    trimRun($user, '2026-10-07', 6.0);
    reconcileTrimWeek($user);

    expect(shownKmToday($user))->toBeLessThan($writtenAgainstKm);
    Bus::assertDispatchedTimes(AnalyzeBriefingMascotVoiceJob::class, 1);
    Bus::assertDispatched(fn (AnalyzeBriefingMascotVoiceJob $job): bool => $job->analysisId === $briefing->id);
});

it('keeps the briefing when a reconciliation leaves today as it was written', function (): void {
    $user = trimWeek();
    reconcileTrimWeek($user);
    narratedBriefing($user);
    Bus::fake([AnalyzeBriefingMascotVoiceJob::class]);

    reconcileTrimWeek($user);

    Bus::assertNotDispatched(AnalyzeBriefingMascotVoiceJob::class);
});

it('gives the narrator the km a credited day was graded against, as Home shows it', function (): void {
    $user = trimWeek();
    trimRun($user, '2026-10-07', 12.0);
    $trimmedKm = shownKmToday($user);
    PlannedSession::query()->where('user_id', $user->id)->where('date', TRIM_TODAY)->sole()
        ->update(['prescribed_km' => 2.6, 'status' => PlannedSessionStatus::Done]);

    expect($trimmedKm)->toBeLessThan(2.6)
        ->and(narratorsPlanToday($user)['distance_km'])->toBe(2.6);
});
