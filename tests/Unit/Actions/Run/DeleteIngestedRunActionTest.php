<?php

declare(strict_types=1);

use App\Actions\Run\DeleteIngestedRunAction;
use App\Enums\PerformanceEvidenceKind;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\PerformanceEvidence;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordStep;
use App\Models\RaceGoal;
use App\Models\RunCard;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\AnalysisType;
use App\Services\Run\Metrics\WeeklyAggregator;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(fn () => Bus::fake());

function deletableRun(User $user, CarbonInterface $startedAt): Activity
{
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => 5_000,
        'start_date_local' => $startedAt,
        'trimp_edwards' => 80,
    ]);

    return $activity;
}

function cardedDeletableRun(User $user, string $date, int $secPerKm, bool $prSet): Activity
{
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'distance' => 5_000,
        'start_date_local' => $date,
        'stream_summary' => ['per_km' => array_map(static fn (int $km): array => [
            'km' => $km, 'pace' => sprintf('%d:%02d', intdiv($secPerKm, 60), $secPerKm % 60), 'elapsed_sec' => $secPerKm, 'distance_m' => 1000,
        ], range(1, 5))],
    ]);
    RunCard::factory()->create(['activity_id' => $activity->id, 'pr_set' => $prSet]);

    return $activity;
}

it('hands a deleted record\'s PR claim to the later run it hid, even one committed while the delete ran', function (): void {
    $user = User::factory()->create();
    $first = cardedDeletableRun($user, '2026-01-01 07:00:00', 360, true);
    $doomed = cardedDeletableRun($user, '2026-02-01 07:00:00', 300, true);
    $hidden = null;

    DB::transaction(function () use ($user, $doomed, &$hidden): void {
        app(DeleteIngestedRunAction::class)($doomed);
        $hidden = cardedDeletableRun($user, '2026-03-01 07:00:00', 330, false);
    });

    expect(nonNull($first->runCard()->value('pr_set')))->toBeTrue()
        ->and(nonNull(nonNull($hidden)->runCard()->value('pr_set')))->toBeTrue();
});

it('hands a deleted record to the later run it hid, steps included, even one committed while the delete ran', function (): void {
    $user = User::factory()->create();
    $first = cardedDeletableRun($user, '2026-01-01 07:00:00', 360, true);
    $doomed = cardedDeletableRun($user, '2026-02-01 07:00:00', 300, true);
    $hidden = null;

    DB::transaction(function () use ($user, $doomed, &$hidden): void {
        app(DeleteIngestedRunAction::class)($doomed);
        $hidden = cardedDeletableRun($user, '2026-03-01 07:00:00', 330, false);
    });

    $hiddenId = nonNull($hidden)->id;
    expect(PersonalRecord::query()->where('user_id', $user->id)->where('category', '5km')->value('activity_id'))->toBe($hiddenId)
        ->and(PersonalRecordStep::query()->where('user_id', $user->id)->where('category', '5km')->orderBy('set_at')->pluck('activity_id')->all())
        ->toBe([$first->id, $hiddenId]);
});

it('deletes the run and heals its week, records, narration and dirty marks', function (): void {
    $user = User::factory()->create();
    $day = now()->startOfWeek()->subWeek()->addDay()->setTime(6, 0);
    $doomed = deletableRun($user, $day);
    $survivor = deletableRun($user, $day->copy()->addDay());
    app(WeeklyAggregator::class)->rebuildFor($user);
    $weekEnding = $day->copy()->endOfWeek(CarbonInterface::SUNDAY)->toDateString();
    PersonalRecord::factory()->for($user)->forActivity($doomed)->create(['category' => '5km']);
    Analysis::factory()->create(['subject_type' => Activity::class, 'subject_id' => $doomed->id, 'analysis_type' => AnalysisType::PostRunSpeech]);
    Analysis::factory()->create(['subject_type' => Activity::class, 'subject_id' => $survivor->id, 'analysis_type' => AnalysisType::PostRunSpeech]);

    app(DeleteIngestedRunAction::class)($doomed);

    $user->refresh();
    expect(Activity::query()->withStubs()->whereKey($doomed->id)->exists())->toBeFalse()
        ->and(WeeklySnapshot::query()->where('user_id', $user->id)->where('week_ending', $weekEnding)->value('runs'))->toBe(1)
        ->and(PersonalRecord::query()->where('user_id', $user->id)->whereNull('activity_id')->exists())->toBeFalse()
        ->and(Analysis::query()->where('subject_type', Activity::class)->where('subject_id', $doomed->id)->exists())->toBeFalse()
        ->and(Analysis::query()->where('subject_type', Activity::class)->where('subject_id', $survivor->id)->exists())->toBeTrue()
        ->and($user->trend_snapshots_pending_from?->toDateString())->toBe($day->toDateString())
        ->and($user->plan_reconciliation_pending_from?->toDateString())->toBe($day->toDateString());
});

it('drops the emptied weeks when the deleted run was the only one', function (): void {
    $user = User::factory()->create();
    $sole = deletableRun($user, now()->startOfWeek()->subWeek()->addDay());
    app(WeeklyAggregator::class)->rebuildFor($user);
    expect(WeeklySnapshot::query()->where('user_id', $user->id)->exists())->toBeTrue();

    app(DeleteIngestedRunAction::class)($sole);

    expect(WeeklySnapshot::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('retracts the run\'s time-trial evidence', function (): void {
    $user = User::factory()->create();
    $doomed = deletableRun($user, now()->startOfWeek()->subWeek()->addDay()->setTime(6, 0));
    $test = runEvidence($user, $doomed, PerformanceEvidenceKind::Test);

    app(DeleteIngestedRunAction::class)($doomed);

    expect(PerformanceEvidence::query()->whereKey($test->id)->exists())->toBeFalse();
});

it('keeps a race result the athlete confirmed from the run', function (): void {
    $user = User::factory()->create();
    $doomed = deletableRun($user, now()->startOfWeek()->subWeek()->addDay()->setTime(6, 0));
    $race = runEvidence($user, $doomed, PerformanceEvidenceKind::Race, RaceGoal::factory()->for($user)->completed()->create()->id);

    app(DeleteIngestedRunAction::class)($doomed);

    expect($race->refresh()->activity_id)->toBeNull();
});
