<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Models\AI\Analysis;
use App\Models\StoryLine;
use App\Models\WeeklySnapshot;
use App\Services\AI\Agent\Tools\MonthRecordsTool;
use App\Services\AI\Agent\Tools\MonthRunsTool;
use App\Services\AI\Agent\Tools\WeekRecordsTool;
use App\Services\AI\Agent\Tools\WeekRunsTool;
use App\Services\AI\Agent\Tools\WeekTotalsTool;
use App\Services\AI\Agent\Tools\EffortContextTool;
use App\Services\AI\Agent\Tools\PerceivedEffortTool;
use App\Services\AI\Agent\Tools\GetThreadTool;
use App\Models\AI\RunQuestion;
use App\Services\AI\Agent\Tools\HrZonesTool;
use App\Services\AI\Agent\Tools\KmSplitsTool;
use App\Services\AI\Agent\Tools\LapsTool;
use App\Services\AI\Agent\Tools\RecentRunsTool;
use App\Services\AI\Agent\Tools\PersonalRecordsTool;
use App\Services\AI\Agent\Tools\RecentBaselineTool;
use App\Services\AI\Agent\Tools\RunSummaryTool;
use App\Services\AI\Agent\Tools\TerrainTool;
use App\Services\AI\Agent\Tools\TrainingLoadTool;
use App\Enums\IntentVerdict;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Enums\PaceBand;
use App\Enums\PlannedSessionStatus;
use App\Enums\PlanPhase;
use App\Enums\PlanOverrideKind;
use App\Models\PlanAdaptation;
use App\Services\AI\Agent\Tools\PlanAdherenceTool;
use App\Services\AI\Agent\Tools\RaceOutlookTool;
use App\Models\RaceGoal;
use App\Services\Run\Plan\RacePresenter;
use App\Services\Run\Plan\SupportedTimeHistory;
use App\Services\AI\Agent\Tools\PlanContextTool;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\TrainingBaseline;
use App\Services\AI\Agent\Tools\TrainingPacesTool;
use App\Services\AI\Agent\Tools\WeatherTool;
use App\Services\AI\Agent\Tools\WeekStateTool;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\Run\Metrics\RelativeEffort;
use App\Services\Run\Story\Contracts\VerdictNarrator;
use App\Actions\Run\Metrics\ResolveRunBaselineAction;
use App\Services\Run\Metrics\PaceFormatter;
use App\Services\Run\Metrics\TrainingLoad;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\AI\Agent\AgentTool;
use App\Services\AI\Agent\Tools\LifetimeStatsTool;
use App\Services\AI\Agent\Tools\MonthTotalsTool;
use App\Services\AI\Agent\Tools\TrendRangeTool;
use App\Services\Run\LifetimeStats;
use App\Services\AI\Agent\Tools\ProgressionSignalTool;
use App\Services\AI\Agent\Tools\PersonaMixTool;
use App\Services\Run\ProgressionSeriesBuilder;
use App\Support\Numeric;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * @return array{activity: Activity, detail: ActivityDetail}
 */
function agentToolFixture(): array
{
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $detail = ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today(),
        'distance' => 5000.0,
        'moving_time' => 1500,
        'elapsed_time' => 1500,
    ]);

    return ['activity' => $activity, 'detail' => $detail];
}

// ── the shape every tool shares ───────────────────────────────────────

function agentToolFor(string $class): AgentTool
{
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $user = $a->user;
    $today = nonNull($d->start_date_local);

    return match ($class) {
        HrZonesTool::class, KmSplitsTool::class, LapsTool::class, PerceivedEffortTool::class,
        PersonalRecordsTool::class, RunSummaryTool::class, TerrainTool::class, WeatherTool::class => new $class($a, $d),
        PersonaMixTool::class, WeekStateTool::class => new $class($user, $today),
        EffortContextTool::class => new EffortContextTool($a, $d, app(RelativeEffort::class)),
        GetThreadTool::class => new GetThreadTool($a, 1),
        WeekTotalsTool::class => new WeekTotalsTool(WeeklySnapshot::factory()->for($user)->create()),
        WeekRunsTool::class => new WeekRunsTool(WeeklySnapshot::factory()->for($user)->create(), app(VerdictNarrator::class)),
        WeekRecordsTool::class => new WeekRecordsTool(WeeklySnapshot::factory()->for($user)->create()),
        MonthRunsTool::class => new MonthRunsTool($user, $today->format('Y-m'), app(VerdictNarrator::class)),
        MonthRecordsTool::class => new MonthRecordsTool($user, $today->format('Y-m')),
        MonthTotalsTool::class => new MonthTotalsTool($user, $today->format('Y-m')),
        TrendRangeTool::class => new TrendRangeTool($user, '6w', new TrainingLoad()),
        LifetimeStatsTool::class => new LifetimeStatsTool($user, $today, app(LifetimeStats::class)),
        PlanAdherenceTool::class => new PlanAdherenceTool($user, $today, null),
        RaceOutlookTool::class => new RaceOutlookTool($user, $today, RaceGoal::factory()->for($user)->create(), app(RacePresenter::class), app(SupportedTimeHistory::class)),
        PlanContextTool::class => planContextTool($user, $today, $today),
        ProgressionSignalTool::class => new ProgressionSignalTool($user, $today, app(ProgressionSeriesBuilder::class)),
        RecentBaselineTool::class => new RecentBaselineTool($user, $today, new ResolveRunBaselineAction()),
        RecentRunsTool::class => new RecentRunsTool($user, $today, app(VerdictNarrator::class)),
        TrainingLoadTool::class => new TrainingLoadTool($user, $today, new TrainingLoad()),
        TrainingPacesTool::class => new TrainingPacesTool($user, $today, app(VdotEstimator::class), app(TrainingPaceCalculator::class)),
        default => throw new InvalidArgumentException("Unknown tool {$class}."),
    };
}

it('gives every tool an argument-free schema, so none can be pointed at another run, and a snake_case name and description the model can choose on', function (string $class): void {
    $tool = agentToolFor($class);

    expect($tool->parameters())->toEqual([
        'type' => 'object',
        'properties' => (object) [],
        'required' => [],
        'additionalProperties' => false,
    ])
        ->and($tool->name())->toMatch('/^get_[a-z_]+$/')
        ->and($tool->description())->not->toBe('');
})->with([
    EffortContextTool::class => [EffortContextTool::class],
    GetThreadTool::class => [GetThreadTool::class],
    HrZonesTool::class => [HrZonesTool::class],
    KmSplitsTool::class => [KmSplitsTool::class],
    LapsTool::class => [LapsTool::class],
    LifetimeStatsTool::class => [LifetimeStatsTool::class],
    MonthRecordsTool::class => [MonthRecordsTool::class],
    MonthRunsTool::class => [MonthRunsTool::class],
    MonthTotalsTool::class => [MonthTotalsTool::class],
    PerceivedEffortTool::class => [PerceivedEffortTool::class],
    PersonaMixTool::class => [PersonaMixTool::class],
    PersonalRecordsTool::class => [PersonalRecordsTool::class],
    PlanAdherenceTool::class => [PlanAdherenceTool::class],
    PlanContextTool::class => [PlanContextTool::class],
    ProgressionSignalTool::class => [ProgressionSignalTool::class],
    RaceOutlookTool::class => [RaceOutlookTool::class],
    RecentBaselineTool::class => [RecentBaselineTool::class],
    RecentRunsTool::class => [RecentRunsTool::class],
    RunSummaryTool::class => [RunSummaryTool::class],
    TerrainTool::class => [TerrainTool::class],
    TrainingLoadTool::class => [TrainingLoadTool::class],
    TrainingPacesTool::class => [TrainingPacesTool::class],
    TrendRangeTool::class => [TrendRangeTool::class],
    WeatherTool::class => [WeatherTool::class],
    WeekStateTool::class => [WeekStateTool::class],
    WeekTotalsTool::class => [WeekTotalsTool::class],
    WeekRunsTool::class => [WeekRunsTool::class],
    WeekRecordsTool::class => [WeekRecordsTool::class],
]);

// ── GetThreadTool ─────────────────────────────────────────────────────

function threadExchange(Activity $activity, string $question, ?int $userId = null, AnalysisStatus $status = AnalysisStatus::Done): RunQuestion
{
    return RunQuestion::factory()->create([
        'user_id' => $userId ?? $activity->user_id,
        'activity_id' => $activity->id,
        'question' => $question,
        'answer' => $status === AnalysisStatus::Done ? "answer to {$question}" : null,
        'status' => $status,
    ]);
}

it('reads this run earlier settled exchanges oldest first, without the one being answered', function (): void {
    ['activity' => $a] = agentToolFixture();
    threadExchange($a, 'first?');
    threadExchange($a, 'never came back?', status: AnalysisStatus::Failed);
    threadExchange($a, 'second?');
    $answering = threadExchange($a, 'why that?', status: AnalysisStatus::Processing);
    threadExchange($a, 'asked later?');

    expect(new GetThreadTool($a, $answering->id)->handle([]))->toBe(['thread' => [
        ['question' => 'first?', 'answer' => 'answer to first?'],
        ['question' => 'second?', 'answer' => 'answer to second?'],
    ]]);
});

it('keeps only the most recent six exchanges of a long thread', function (): void {
    ['activity' => $a] = agentToolFixture();
    foreach (range(1, 8) as $n) {
        threadExchange($a, "q{$n}?");
    }
    $answering = threadExchange($a, 'and now?', status: AnalysisStatus::Queued);

    expect(array_column(arrayOf(new GetThreadTool($a, $answering->id)->handle([])['thread']), 'question'))
        ->toBe(['q3?', 'q4?', 'q5?', 'q6?', 'q7?', 'q8?']);
});

it('reads only this run thread even when the call forges another run and user', function (): void {
    ['activity' => $mine] = agentToolFixture();
    ['activity' => $theirs] = agentToolFixture();
    ['activity' => $myOtherRun] = agentToolFixture();
    $myOtherRun->update(['user_id' => $mine->user_id]);
    threadExchange($mine, 'mine?');
    threadExchange($theirs, 'theirs?');
    threadExchange($myOtherRun, 'my other run?');
    threadExchange($mine, 'planted by someone else?', userId: $theirs->user_id);
    $answering = threadExchange($mine, 'why?', status: AnalysisStatus::Queued);

    $forged = new GetThreadTool($mine, $answering->id)->handle([
        'activity_id' => $theirs->id,
        'user_id' => $theirs->user_id,
        'limit' => 100,
    ]);

    expect(array_column(arrayOf($forged['thread']), 'question'))->toBe(['mine?']);
});

// ── RunSummaryTool ────────────────────────────────────────────────────

it('reads the run basics, doubling the one-leg cadence Strava stores', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['average_heartrate' => 155.0, 'max_heartrate' => 178, 'average_cadence' => 83.5]);

    expect(new RunSummaryTool($a, $d->refresh())->handle([]))->toMatchArray([
        'distance_km' => 5.0,
        'elapsed_time_sec' => 1500,
        'elapsed_time_formatted' => '25:00',
        'pace_formatted' => '5:00',
        'avg_hr' => 155.0,
        'max_hr' => 178,
        'avg_cadence_spm' => 167,
    ]);
});

it('formats a sub-4:00 pace and a past-hour duration the same way the app shows them', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['distance' => 42195.0, 'moving_time' => 9000, 'elapsed_time' => 9000]); // marathon, 3:33/km, 2:30:00

    $reading = new RunSummaryTool($a, $d->refresh())->handle([]);

    expect($reading['elapsed_time_formatted'])->toBe('2:30:00')
        ->and($reading['pace_formatted'])->toBe('3:33');
});

it('rounds the run distance to the one decimal the copy rule allows', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['distance' => 10_470.0]);

    expect(new RunSummaryTool($a, $d->refresh())->handle([]))->toMatchArray(['distance_km' => 10.5]);
});

it('leaves cadence null rather than doubling a missing value', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['average_cadence' => null]);

    expect(new RunSummaryTool($a, $d->refresh())->handle([])['avg_cadence_spm'])->toBeNull();
});

// ── KmSplitsTool ──────────────────────────────────────────────────────

it('reads the splits with the pace spread already banded into words', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => [
        'per_km' => [['km' => 1, 'pace' => '6:00'], ['km' => 2, 'pace' => '6:00']],
        'partial_split' => ['distance_m' => 700, 'pace' => '5:30', 'avg_hr' => 158],
        'pace_variability_sec' => 11.3,
        'negative_split' => true,
    ]]);

    $reading = new KmSplitsTool($a, $d->refresh())->handle([]);

    // Banded, never the raw figure: the model quoted "pace variability 68 detik
    // per km" at users, a number none of them can act on.
    expect($reading['pace_consistency'])->toBe('even')
        ->and($reading)->not->toHaveKey('pace_variability_sec')
        ->and($reading['per_km'])->toHaveCount(2)
        ->and($reading['finish_partial'])->toMatchArray(['distance_m' => 700, 'pace' => '5:30'])
        ->and($reading['negative_split'])->toBeTrue();
});

it('leaves the finish partial null when the run ends on a whole km', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['per_km' => [['km' => 1, 'pace' => '6:00']]]]);

    expect(new KmSplitsTool($a, $d->refresh())->handle([])['finish_partial'])->toBeNull();
});

it('reads null splits without fataling when there is no stream summary', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => null]);

    expect(new KmSplitsTool($a, $d->refresh())->handle([]))->toBe([
        'per_km' => null,
        'omitted_km' => 0,
        'fastest_km' => null,
        'slowest_km' => null,
        'finish_partial' => null,
        'negative_split' => null,
        'pace_consistency' => null,
    ]);
});

// The narrator prompt asks for "1-2 km paling menarik". Naming the extremes
// answers that directly instead of leaving the model to scan the table for them.
it('names the fastest and slowest kilometre outright', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['per_km' => [
        ['km' => 1, 'pace' => '6:00'],
        ['km' => 2, 'pace' => '5:20'],
        ['km' => 3, 'pace' => '6:30'],
    ]]]);

    $reading = new KmSplitsTool($a, $d->refresh())->handle([]);

    expect($reading['fastest_km'])->toBe(2)
        ->and($reading['slowest_km'])->toBe(3)
        ->and($reading['omitted_km'])->toBe(0)
        ->and($reading['per_km'])->toHaveCount(3);
});

it('leaves the extremes null when no split carries a readable pace', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['per_km' => [['km' => 1, 'pace' => '-']]]]);

    $reading = new KmSplitsTool($a, $d->refresh())->handle([]);

    expect($reading['fastest_km'])->toBeNull()
        ->and($reading['slowest_km'])->toBeNull();
});

it('samples a long run down while keeping the opening, the finish and both extremes', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();

    // 30 km, with the extremes buried mid-run where an even spread could miss them.
    $perKm = [];
    foreach (range(1, 30) as $km) {
        $perKm[] = ['km' => $km, 'pace' => '6:00'];
    }
    $perKm[12] = ['km' => 13, 'pace' => '4:30'];
    $perKm[19] = ['km' => 20, 'pace' => '7:45'];
    $d->update(['stream_summary' => ['per_km' => $perKm]]);

    $reading = new KmSplitsTool($a, $d->refresh())->handle([]);
    $kept = array_column(arrayOf($reading['per_km']), 'km');

    expect($reading['fastest_km'])->toBe(13)
        ->and($reading['slowest_km'])->toBe(20)
        // Opening and finish survive, so a closing-kick story is still readable.
        ->and($kept)->toContain(1)
        ->and($kept)->toContain(30)
        ->and($kept)->toContain(13)
        ->and($kept)->toContain(20)
        ->and(count($kept))->toBeLessThan(30)
        ->and($reading['omitted_km'])->toBe(30 - count($kept))
        // Still ordered by km, so the run reads front to back.
        ->and($kept)->toBe(array_values(array_unique($kept)))
        ->and($kept === collect($kept)->sort()->values()->all())->toBeTrue();
});

it('leaves a run at the sample size untouched', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $perKm = [];
    foreach (range(1, 12) as $km) {
        $perKm[] = ['km' => $km, 'pace' => '6:00'];
    }
    $d->update(['stream_summary' => ['per_km' => $perKm]]);

    $reading = new KmSplitsTool($a, $d->refresh())->handle([]);

    expect($reading['per_km'])->toHaveCount(12)
        ->and($reading['omitted_km'])->toBe(0);
});

// ── LapsTool ──────────────────────────────────────────────────────────

/**
 * A 13-lap interval session as the watch recorded it: warmup, six 400 m reps
 * with a jog between each, cooldown.
 *
 * @return list<array<string, int>>
 */
function agentToolIntervalLaps(): array
{
    $laps = [['distance_m' => 1000, 'elapsed_sec' => 440]];
    foreach ([108, 108, 110, 104, 109] as $rep) {
        $laps[] = ['distance_m' => 400, 'elapsed_sec' => $rep];
        $laps[] = ['distance_m' => 200, 'elapsed_sec' => 84];
    }
    $laps[] = ['distance_m' => 400, 'elapsed_sec' => 110];
    $laps[] = ['distance_m' => 1000, 'elapsed_sec' => 430];

    return array_map(
        fn (array $lap, int $index): array => ['lap' => $index + 1] + $lap,
        $laps,
        array_keys($laps),
    );
}

it('reads an interval session as a structure, counting the reps and the jogs between them', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['laps' => agentToolIntervalLaps()]]);

    $reading = new LapsTool($a, $d->refresh())->handle([]);

    expect($reading['lap_count'])->toBe(13)
        ->and($reading['laps'])->toHaveCount(13)
        ->and($reading['rep_count'])->toBe(6)
        ->and($reading['recovery_sec'])->toBe([84, 84, 84, 84, 84])
        ->and($reading['recovery_formatted'])->toBe(['1:24', '1:24', '1:24', '1:24', '1:24'])
        // The quickest rep, not the first one that happens to be quick.
        ->and($reading['fastest_lap'])->toBe(8)
        ->and($reading['slowest_lap'])->toBe(1);
});

it('counts a run with walking recoveries and a stub lap on stop as seven reps, and leaves the stub out', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $shape = [
        [604, 256], [400, 122], [144, 120], [400, 120], [168, 120], [400, 118], [156, 120], [400, 119],
        [168, 120], [400, 122], [156, 120], [400, 128], [168, 120], [400, 129], [14, 5],
    ];
    $d->update(['stream_summary' => ['laps' => array_map(
        fn (array $lap, int $index): array => ['lap' => $index + 1, 'distance_m' => $lap[0], 'elapsed_sec' => $lap[1]],
        $shape,
        array_keys($shape),
    )]]);

    $reading = new LapsTool($a, $d->refresh())->handle([]);

    expect($reading['lap_count'])->toBe(14)
        ->and($reading['rep_count'])->toBe(7)
        ->and($reading['recovery_sec'])->toBe([120, 120, 120, 120, 120, 120]);
});

it('hands back the lap rows of each rep, a rep split over two laps as one', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['laps' => [
        ['lap' => 1, 'distance_m' => 1000, 'elapsed_sec' => 440],
        ['lap' => 2, 'distance_m' => 300, 'elapsed_sec' => 80, 'pace' => '4:27'],
        ['lap' => 3, 'distance_m' => 300, 'elapsed_sec' => 80, 'pace' => '4:27'],
        ['lap' => 4, 'distance_m' => 200, 'elapsed_sec' => 120],
        ['lap' => 5, 'distance_m' => 600, 'elapsed_sec' => 160, 'pace' => '4:27'],
        ['lap' => 6, 'distance_m' => 200, 'elapsed_sec' => 120],
        ['lap' => 7, 'distance_m' => 1000, 'elapsed_sec' => 440],
    ]]]);
    $tool = new LapsTool($a, $d->refresh());

    expect(array_map(fn (array $rep): array => array_column($rep, 'lap'), $tool->repLaps()))->toBe([[2, 3], [5]])
        ->and($tool->handle([])['rep_count'])->toBe(2);
});

it('hands back no reps for laps without a fast-slow pattern or that are just the kilometres', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();

    expect(new LapsTool($a, $d->refresh())->repLaps())->toBe([]);

    $d->update(['stream_summary' => ['laps' => [
        ['lap' => 1, 'distance_m' => 1000, 'elapsed_sec' => 437],
        ['lap' => 2, 'distance_m' => 1000, 'elapsed_sec' => 300],
        ['lap' => 3, 'distance_m' => 1000, 'elapsed_sec' => 437],
        ['lap' => 4, 'distance_m' => 647, 'elapsed_sec' => 190],
    ]]]);

    expect(new LapsTool($a, $d->refresh())->repLaps())->toBe([]);
});

// get_km_splits already tells a plain auto-split run whole, so a second reading
// of the same kilometres is only an invitation to narrate them twice.
it('has nothing to add when the laps are just the kilometres', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['laps' => [
        ['lap' => 1, 'distance_m' => 1000, 'elapsed_sec' => 437],
        ['lap' => 2, 'distance_m' => 1000, 'elapsed_sec' => 439],
        ['lap' => 3, 'distance_m' => 1000, 'elapsed_sec' => 424],
        ['lap' => 4, 'distance_m' => 647, 'elapsed_sec' => 281],
    ]]]);

    expect(array_filter(new LapsTool($a, $d->refresh())->handle([]), fn (mixed $v): bool => $v !== null))->toBe([]);
});

it('reads null laps without fataling when there is no stream summary', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => null]);

    expect(new LapsTool($a, $d->refresh())->handle([]))->toBe([
        'lap_count' => null,
        'laps' => null,
        'fastest_lap' => null,
        'slowest_lap' => null,
        'rep_count' => null,
        'recovery_sec' => null,
        'recovery_formatted' => null,
        'pause_count' => null,
        'paused_laps' => null,
    ]);
});

// A lap press at the turnaround is not a workout. Calling it one would hand the
// splits note a rep structure to narrate that the runner never ran.
it('leaves the rep structure out when manual laps carry no fast-slow pattern', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['laps' => [
        ['lap' => 1, 'distance_m' => 2400, 'elapsed_sec' => 1010],
        ['lap' => 2, 'distance_m' => 2600, 'elapsed_sec' => 1080],
        ['lap' => 3, 'distance_m' => 647, 'elapsed_sec' => 281],
    ]]]);

    $reading = new LapsTool($a, $d->refresh())->handle([]);

    expect($reading['lap_count'])->toBe(3)
        ->and($reading['laps'])->toHaveCount(3)
        ->and($reading['rep_count'])->toBeNull()
        ->and($reading['recovery_sec'])->toBeNull()
        ->and($reading['recovery_formatted'])->toBeNull()
        ->and($reading['pause_count'])->toBeNull()
        ->and($reading['paused_laps'])->toBeNull();
});

it('reads short slow stop-and-go laps between long fast laps as a rep structure, with merged back-to-back laps', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['laps' => [
        ['lap' => 1, 'distance_m' => 1000, 'elapsed_sec' => 390],
        ['lap' => 2, 'distance_m' => 1000, 'elapsed_sec' => 395],
        ['lap' => 3, 'distance_m' => 60, 'elapsed_sec' => 48],
        ['lap' => 4, 'distance_m' => 1000, 'elapsed_sec' => 388],
        ['lap' => 5, 'distance_m' => 1000, 'elapsed_sec' => 392],
        ['lap' => 6, 'distance_m' => 75, 'elapsed_sec' => 50],
        ['lap' => 7, 'distance_m' => 1000, 'elapsed_sec' => 385],
        ['lap' => 8, 'distance_m' => 1000, 'elapsed_sec' => 390],
        ['lap' => 9, 'distance_m' => 80, 'elapsed_sec' => 45],
        ['lap' => 10, 'distance_m' => 1000, 'elapsed_sec' => 393],
        ['lap' => 11, 'distance_m' => 1000, 'elapsed_sec' => 389],
    ]]]);

    $reading = new LapsTool($a, $d->refresh())->handle([]);

    expect($reading['rep_count'])->toBe(4)
        ->and($reading['recovery_sec'])->toBe([48, 50, 45])
        ->and($reading['pause_count'])->toBeNull()
        ->and($reading['paused_laps'])->toBeNull();
});

it('flags short laps as pauses when the laps hold no fast-slow spread', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['laps' => [
        ['lap' => 1, 'distance_m' => 1000, 'elapsed_sec' => 390],
        ['lap' => 2, 'distance_m' => 1000, 'elapsed_sec' => 395],
        ['lap' => 3, 'distance_m' => 60, 'elapsed_sec' => 24],
        ['lap' => 4, 'distance_m' => 1000, 'elapsed_sec' => 388],
        ['lap' => 5, 'distance_m' => 75, 'elapsed_sec' => 30],
        ['lap' => 6, 'distance_m' => 1000, 'elapsed_sec' => 385],
        ['lap' => 7, 'distance_m' => 80, 'elapsed_sec' => 32],
        ['lap' => 8, 'distance_m' => 1000, 'elapsed_sec' => 393],
    ]]]);

    $reading = new LapsTool($a, $d->refresh())->handle([]);

    expect($reading['rep_count'])->toBeNull()
        ->and($reading['pause_count'])->toBe(3)
        ->and($reading['paused_laps'])->toBe([3, 5, 7]);
});

it('drops the row table on a run with too many laps but keeps the findings', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $laps = [];
    foreach (range(1, 24) as $lap) {
        $laps[] = ['lap' => $lap, 'distance_m' => 400, 'elapsed_sec' => 120];
    }
    $d->update(['stream_summary' => ['laps' => $laps]]);

    $reading = new LapsTool($a, $d->refresh())->handle([]);

    expect($reading['lap_count'])->toBe(24)
        ->and($reading['laps'])->toBeNull()
        ->and($reading['fastest_lap'])->toBe(1);
});

// ── HrZonesTool ───────────────────────────────────────────────────────

it('reads the zone split in both percent and minutes, with the session TRIMP', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'trimp_edwards' => 92.4,
        'stream_summary' => [
            'time_in_zone_pct' => ['Z2' => 70, 'Z3' => 30],
            'time_in_zone_min' => ['Z2' => 32, 'Z3' => 14],
        ],
    ]);

    expect(new HrZonesTool($a, $d->refresh())->handle([]))->toMatchArray([
        'zone_pct' => ['Z2' => 70, 'Z3' => 30],
        'time_in_zone_min' => ['Z2' => 32, 'Z3' => 14],
        'trimp' => 92.4,
        'intensity_label' => 'moderate',
    ]);
});

it('reads empty zones for a run with no heart rate', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => null, 'trimp_edwards' => null]);

    $reading = new HrZonesTool($a, $d->refresh())->handle([]);

    expect($reading['zone_pct'])->toBe([])
        ->and($reading['time_in_zone_min'])->toBeNull()
        ->and($reading['trimp'])->toBeNull()
        ->and($reading['intensity_label'])->toBeNull();
});

it('reads intensity_label light for a Z1/Z2-dominant session regardless of raw HR', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'stream_summary' => ['time_in_zone_pct' => ['Z1' => 5, 'Z2' => 95]],
    ]);

    expect(new HrZonesTool($a, $d->refresh())->handle([])['intensity_label'])->toBe('light');
});

it('reads intensity_label heavy when Z3-Z5 together cover at least half the session', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'stream_summary' => ['time_in_zone_pct' => ['Z2' => 49, 'Z3' => 30, 'Z4' => 21]],
    ]);

    expect(new HrZonesTool($a, $d->refresh())->handle([])['intensity_label'])->toBe('heavy');
});

// hr_drift carries an unsigned bpm and its own relation, resolved from the sign alone.
it('reads hr_drift from the stream summary with no signed field', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_hr_drift_bpm' => 7.5]]);

    expect(new HrZonesTool($a, $d->refresh())->handle([])['hr_drift'])
        ->toBe(['bpm' => 7.5, 'relation' => 'up']);
});

it('reads hr_drift with relation=down when HR fell across the run', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_hr_drift_bpm' => -7.5]]);

    expect(new HrZonesTool($a, $d->refresh())->handle([])['hr_drift'])
        ->toBe(['bpm' => 7.5, 'relation' => 'down']);
});

// Like hr_drift, cadence_drop carries no signed field even when cadence rose.
it('reads cadence_drop from the stream summary via RunSummaryTool with no signed field', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['cadence_drop_spm' => 4.0]]);

    expect(new RunSummaryTool($a, $d->refresh())->handle([])['cadence_drop'])
        ->toBe(['spm' => 4.0, 'relation' => 'dropped']);
});

it('reads cadence_drop with relation=rose when cadence sped up across the run', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['cadence_drop_spm' => -4.0]]);

    expect(new RunSummaryTool($a, $d->refresh())->handle([])['cadence_drop'])
        ->toBe(['spm' => 4.0, 'relation' => 'rose']);
});

// ── TerrainTool ───────────────────────────────────────────────────────

it('reads Strava elevation gain alongside the steepest grade and the flat-adjusted pace', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'total_elevation_gain' => 48,
        'stream_summary' => ['max_grade_pct' => 9.5, 'gap_pace' => '5:40'],
    ]);

    expect(new TerrainTool($a, $d->refresh())->handle([]))->toMatchArray([
        'elevation_gain_m' => 48.0,
        'max_grade' => ['pct' => 9.5, 'relation' => 'climb'],
        'gap_pace' => '5:40',
    ]);
});

// max_grade carries its own relation, so a descent is never misread as a climb.
it('reads max_grade with relation=descent on a net-downhill run', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['max_grade_pct' => -6.0]]);

    expect(new TerrainTool($a, $d->refresh())->handle([])['max_grade'])
        ->toBe(['pct' => 6.0, 'relation' => 'descent']);
});

// ── WeatherTool ───────────────────────────────────────────────────────

it('reads the weather with the rain flag carrying whether it was observed or forecast', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'weather_temp_c' => 32,
        'weather_humidity_pct' => 80,
        'weather_rain_detected' => true,
        'weather_rain_is_forecast' => true,
        'weather_wind_speed_kmh' => 28,
    ]);

    expect(new WeatherTool($a, $d->refresh())->handle([]))->toMatchArray([
        'weather_temp_c' => 32,
        'weather_humidity_pct' => 80,
        'ran_hot' => true,
        'weather_rain' => true,
        'weather_rain_source' => 'forecast',
        'weather_wind_speed_kmh' => 28,
    ]);
});

// ── EffortContextTool ─────────────────────────────────────────────────

it('reads a Strava-tagged workout as a tagged intent', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'workout_type' => 3, // Strava "Workout"
        'stream_summary' => ['time_in_zone_pct' => ['Z2' => 90, 'Z3' => 10]],
    ]);

    expect(new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([])['session_intent'])
        ->toBe(['intent' => 'workout', 'source' => 'tagged']);
});

it('infers a workout intent from a Z3-Z4 heavy untagged run', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'workout_type' => null,
        'stream_summary' => ['time_in_zone_pct' => ['Z2' => 15, 'Z3' => 47, 'Z4' => 34, 'Z5' => 4]],
    ]);

    expect(new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([])['session_intent'])
        ->toBe(['intent' => 'workout', 'source' => 'inferred']);
});

it('reads an untagged run on a planned tempo day as a planned workout', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'workout_type' => null,
        'stream_summary' => ['time_in_zone_pct' => ['Z2' => 90, 'Z3' => 10]],
    ]);
    PlannedSession::factory()->for($a->user)->create(['date' => nonNull($d->start_date_local)->toDateString(), 'session_type' => SessionType::Tempo]);

    expect(new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([])['session_intent'])
        ->toBe(['intent' => 'workout', 'source' => 'planned']);
});

it('reads the athlete\'s effort score against the range the day\'s session usually feels', function (int $score, string $relation): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['perceived_effort' => $score]);
    PlannedSession::factory()->for($a->user)->create(['date' => nonNull($d->start_date_local)->toDateString(), 'session_type' => SessionType::Tempo]);

    expect(new PerceivedEffortTool($a, $d->refresh())->handle([]))->toBe([
        'score' => $score,
        'session_type' => 'tempo',
        'target' => ['low' => 6, 'high' => 7],
        'relation' => $relation,
    ]);
})->with([
    'below' => [4, 'below'],
    'within' => [6, 'within'],
    'above' => [9, 'above'],
]);

it('reads an effort score with no range when no plan covered the day', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['perceived_effort' => 5]);

    expect(new PerceivedEffortTool($a, $d->refresh())->handle([]))
        ->toBe(['score' => 5, 'session_type' => null, 'target' => null, 'relation' => null]);
});

it('says plainly when no effort score was logged', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['perceived_effort' => null]);

    expect(new PerceivedEffortTool($a, $d->refresh())->handle([]))->toBe(['score' => null]);
});

it('reads relative effort with no comparison when the history is still one run deep', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['trimp_edwards' => 92.4]);

    expect(new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([])['relative_effort'])
        ->toBe(['trimp' => 92.4, 'baseline' => null, 'ratio' => null, 'band' => null]);
});

// decoupling carries an unsigned pct plus its own relation (up/down/flat),
// using DecouplingBands::TIGHT as the flat band.
it('reads decoupling with no signed field, relation=up on a real drift', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 14.0]]);

    expect(new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([])['decoupling'])
        ->toBe(['pct' => 14.0, 'relation' => 'up']);
});

it('reads decoupling with relation=down when cardiac drift improved', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => -14.0]]);

    expect(new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([])['decoupling'])
        ->toBe(['pct' => 14.0, 'relation' => 'down']);
});

// ── TrainingLoadTool + RecentBaselineTool ─────────────────────────────

it('reads the 28-day baseline and the load state from a prior run', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $prior = Activity::factory()->for($a->user)->analyzed()->create();
    ActivityDetail::factory()->for($prior)->create([
        'start_date_local' => Carbon::today()->subDays(5),
        'distance' => 10000.0,
        'moving_time' => 3600, // 6:00/km
        'elapsed_time' => 3600,
        'average_heartrate' => 150.0,
        'trimp_edwards' => 80.0,
        'stream_summary' => [
            'drift_metric_version' => 2,
            'steady_effort_decoupling_pct' => 6.0,
            'time_in_zone_min' => ['Z2' => 40],
        ],
    ]);

    $baseline = new RecentBaselineTool($a->user, nonNull($d->start_date_local), new ResolveRunBaselineAction())->handle([])['recent_baseline_28d'];
    $load = new TrainingLoadTool($a->user, nonNull($d->start_date_local), new TrainingLoad())->handle([])['training_load'];

    expect($baseline)->toMatchArray([
        'runs' => 1,
        'avg_pace_sec_per_km' => 360,
        'avg_pace_formatted' => '6:00',
        'avg_hr' => 150,
        // No bare signed avg_decoupling_pct.
        'avg_decoupling' => ['pct' => 6.0, 'relation' => 'up'],
    ])
        ->and($baseline)->not->toHaveKey('avg_decoupling_pct')
        ->and($load)->toHaveKeys(['acute_7d', 'chronic_42d', 'load_balance'])
        ->and($load)->not->toHaveKeys(['form', 'form_status'])
        ->and(data_get($load, 'load_balance'))->toBeIn(['fresh', 'steady', 'heavy', null]);
});

it('reads a null training load rather than inventing one with no TRIMP history', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['trimp_edwards' => null]);

    expect(new TrainingLoadTool($a->user, nonNull($d->start_date_local), new TrainingLoad())->handle([]))->toBe(['training_load' => null]);
});

it('excludes the run being narrated from its own baseline', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update(['average_heartrate' => 190.0]);

    expect(new RecentBaselineTool($a->user, nonNull($d->start_date_local), new ResolveRunBaselineAction(), $a->id)->handle([])['recent_baseline_28d'])
        ->toBeNull();
});

// ── TrainingPacesTool ─────────────────────────────────────────────────

it('reads easy and threshold paces derived from the runner VDOT', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    PersonalRecord::factory()->for($a->user)->create(['category' => '5km', 'value_sec' => 1200]);
    seedConfirmedEffort($a->user, 5000, 1200);

    $reading = new TrainingPacesTool($a->user, nonNull($d->start_date_local), app(VdotEstimator::class), app(TrainingPaceCalculator::class))->handle([]);

    expect($reading['easy_pace_sec'])->toBeInt()
        ->and($reading['threshold_pace_sec'])->toBeInt()
        ->and($reading['easy_pace_sec'])->toBeGreaterThan(Numeric::float($reading['threshold_pace_sec']))
        ->and($reading['easy_pace_formatted'])->toBe(PaceFormatter::format(Numeric::float($reading['easy_pace_sec'])))
        ->and($reading['threshold_pace_formatted'])->toBe(PaceFormatter::format(Numeric::float($reading['threshold_pace_sec'])));
});

it('reads null paces when the runner has no VDOT-eligible PR', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();

    $reading = new TrainingPacesTool($a->user, nonNull($d->start_date_local), app(VdotEstimator::class), app(TrainingPaceCalculator::class))->handle([]);

    expect($reading['easy_pace_sec'])->toBeNull()
        ->and($reading['threshold_pace_sec'])->toBeNull()
        ->and($reading['easy_pace_formatted'])->toBeNull()
        ->and($reading['threshold_pace_formatted'])->toBeNull();
});

it('formats a sub-4:00 interval pace for a fast runner', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    PersonalRecord::factory()->for($a->user)->create(['category' => '5km', 'value_sec' => 780]); // 14:00 5K, elite-ish
    seedConfirmedEffort($a->user, 5000, 780);

    $reading = new TrainingPacesTool($a->user, nonNull($d->start_date_local), app(VdotEstimator::class), app(TrainingPaceCalculator::class))->handle([]);

    expect($reading['interval_pace_sec'])->toBeLessThan(240)
        ->and($reading['interval_pace_formatted'])->toBe(PaceFormatter::format(Numeric::float($reading['interval_pace_sec'])));
});

// ── PersonalRecordsTool ───────────────────────────────────────────────

it('reads the records this run broke', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    PersonalRecord::factory()->for($a->user)->create([
        'activity_id' => $a->id,
        'category' => '5km',
        'value_sec' => 1500,
    ]);

    expect(new PersonalRecordsTool($a, $d)->handle([])['personal_records'])
        ->toBe([['category' => '5 km', 'value_sec' => 1500.0, 'value_formatted' => '25:00']]);
});

it('formats a past-hour PR the same way the profile page shows it', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    PersonalRecord::factory()->for($a->user)->create([
        'activity_id' => $a->id,
        'category' => 'marathon',
        'value_sec' => 9007.0,
    ]);

    expect(data_get(new PersonalRecordsTool($a, $d)->handle([]), 'personal_records.0.value_formatted'))
        ->toBe('2:30:07');
});

it('reads an empty record list for a run that broke nothing, so no PR can be invented', function (): void {
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    // A record the user holds from some *other* run must not count as this run's.
    PersonalRecord::factory()->for($a->user)->create(['category' => '5km', 'value_sec' => 1400]);

    expect(new PersonalRecordsTool($a, $d)->handle([])['personal_records'])->toBe([]);
});

// ── WeekStateTool ─────────────────────────────────────────────────────

it('reads the whole week picture in one call, since it is produced in one query pass', function (): void {
    ['activity' => $a] = agentToolFixture();

    $reading = new WeekStateTool($a->user, Carbon::today())->handle([]);

    expect($reading)->toHaveKeys([
        'this_week_runs', 'last_week_runs', 'this_week_km', 'last_week_km',
        'recovery_hours', 'ran_today', 'days_since_last_run', 'load_balance',
        'time_bucket', 'consecutive_weeks_active', 'long_term_load_trend',
        'volume_ramp', 'readiness_ceiling', 'build_nudge',
    ]);
});

it('reads a ran_today of true on a day the runner already ran', function (): void {
    ['activity' => $a] = agentToolFixture();

    expect(new WeekStateTool($a->user, Carbon::today())->handle([])['ran_today'])
        ->toBeTrue();
});

// ── RecentRunsTool ────────────────────────────────────────────────────

it('reads the recent runs as mood, distance, intensity and a one-liner', function (): void {
    ['activity' => $a] = agentToolFixture();
    StoryLine::factory()->create([
        'user_id' => $a->user_id,
        'activity_id' => $a->id,
        'kind' => StoryLine::KIND_POST_RUN,
    ]);
    // The timeline's one-liner IS the post-run speech, so a run without a Done
    // speech row is not yet a verdict.
    Analysis::factory()->create([
        'subject_type' => Activity::class,
        'subject_id' => $a->id,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'status' => AnalysisStatus::Done,
        'content' => 'A tidy run.',
    ]);

    $reading = new RecentRunsTool($a->user, Carbon::today(), app(VerdictNarrator::class))->handle([]);

    expect($reading['recent_runs'])->toBeArray()->toHaveCount(1)
        ->and(data_get($reading, 'recent_runs.0'))->toHaveKeys(['mood', 'km', 'intensity', 'oneline']);
});

it('reads an empty recent-runs list for a runner with no history', function (): void {
    $user = User::factory()->create();

    expect(new RecentRunsTool($user, Carbon::today(), app(VerdictNarrator::class))->handle([])['recent_runs'])
        ->toBe([]);
});

// ── ProgressionSignalTool ────────────────────────────────────────────

function seedProgressionEfforts(User $user, string $category, float $distance, int $earliest, int $latest): void
{
    PersonalRecord::factory()->for($user)->create([
        'category' => $category,
        'value_sec' => min($earliest, $latest),
        'set_at' => '2020-01-01',
    ]);
    foreach ([[Carbon::today()->subWeeks(25), $earliest], [Carbon::today()->subDays(7), $latest]] as [$date, $seconds]) {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => $date,
            'distance' => $distance,
            'elapsed_time' => $seconds,
        ]);
    }
}

it('ranks distances by relative improvement, so a longer distance cannot win on spread alone', function (): void {
    $user = User::factory()->create();
    seedProgressionEfforts($user, '5km', 5000.0, 1500, 1380);
    seedProgressionEfforts($user, '10km', 10000.0, 3300, 3100);

    $reading = new ProgressionSignalTool($user, Carbon::today(), app(ProgressionSeriesBuilder::class))->handle([]);

    expect($reading['progression_signal'])->toBe([
        'label' => '5 km',
        'relation' => 'faster',
        'delta_sec' => 120,
        'delta_formatted' => '2:00',
    ]);
});

it('reads a regressing distance as slower with an unsigned delta', function (): void {
    $user = User::factory()->create();
    seedProgressionEfforts($user, '5km', 5000.0, 1500, 1980);

    $reading = new ProgressionSignalTool($user, Carbon::today(), app(ProgressionSeriesBuilder::class))->handle([]);

    expect($reading['progression_signal'])->toBe([
        'label' => '5 km',
        'relation' => 'slower',
        'delta_sec' => 480,
        'delta_formatted' => '8:00',
    ]);
});

it('names the distance the runner has improved most, from one series build', function (): void {
    $user = User::factory()->create();

    seedProgressionEfforts($user, '5km', 5000.0, 1500, 1440);
    seedProgressionEfforts($user, '10km', 10000.0, 3300, 3000);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $reading = new ProgressionSignalTool($user, Carbon::today(), app(ProgressionSeriesBuilder::class))->handle([]);

    expect($reading['progression_signal'])->not->toBeNull()
        ->and(data_get($reading, 'progression_signal.delta_sec'))->toBe(300)
        // The formatted sibling is what the narrator quotes; without it the model
        // wrote the raw seconds and contradicted the progression card beside it.
        ->and(data_get($reading, 'progression_signal.delta_formatted'))->toBe('5:00')
        // One read for the records, one series build for all of them -- not one
        // full ActivityDetail scan per category.
        ->and($queries)->toBeLessThanOrEqual(3);
});

it('reads a null progression signal when no distance has two efforts to compare', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1500]);

    expect(new ProgressionSignalTool($user, Carbon::today(), app(ProgressionSeriesBuilder::class))->handle([])['progression_signal'])
        ->toBeNull();
});

// ── PersonaMixTool ───────────────────────────────────────────────────

// The full-window mix is folded from the two halves rather than asked for as a
// third overlapping group-by, so it has to stay exactly what a third query
// would have returned.
it('folds the full mood mix from its two halves', function (): void {
    $user = User::factory()->create();
    $asOf = Carbon::parse('2026-06-15 08:00:00');

    // LOOKBACK_WEEKS is 12, so the halfway mark is 6 weeks back.
    $seed = function (string $mood, Carbon $when) use ($user): void {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create(['start_date_local' => $when]);
        StoryLine::query()->create([
            'user_id' => $user->id, 'activity_id' => $activity->id,
            'kind' => StoryLine::KIND_POST_RUN, 'mood' => $mood,
            'speech' => null,
        ]);
    };

    $seed('blazing', $asOf->copy()->subWeeks(2));
    $seed('blazing', $asOf->copy()->subWeeks(3));
    $seed('chill', $asOf->copy()->subWeeks(8));

    $reading = new PersonaMixTool($user, $asOf)->handle([]);

    expect($reading['total_runs'])->toBe(3)
        ->and($reading['persona_mix'])->toBe([
            ['mood' => 'blazing', 'count' => 2, 'percent' => 66.7],
            ['mood' => 'chill', 'count' => 1, 'percent' => 33.3],
        ])
        ->and($reading['persona_mix_recent'])->toBe([['mood' => 'blazing', 'count' => 2, 'percent' => 100.0]])
        ->and($reading['persona_mix_earlier'])->toBe([['mood' => 'chill', 'count' => 1, 'percent' => 100.0]]);
});

it('reads an empty mood mix when the runner has no story lines', function (): void {
    $user = User::factory()->create();

    $reading = new PersonaMixTool($user, Carbon::today())->handle([]);

    expect($reading['persona_mix'])->toBe([])
        ->and($reading['total_runs'])->toBe(0);
});

// ── PlanContextTool ───────────────────────────────────────────────────

function planContextTool(User $user, Carbon $from, Carbon $through, ?int $activityId = null): PlanContextTool
{
    return new PlanContextTool(
        $user,
        $from,
        $through,
        app(TrainingBaseline::class),
        app(VdotEstimator::class),
        app(TrainingPaceCalculator::class),
        $activityId,
    );
}

it('reads what the plan prescribed across the span it is bound to', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->toDateString(),
        'session_type' => SessionType::Tempo,
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->copy()->addDay()->toDateString(),
        'session_type' => SessionType::Easy,
    ]);

    $reading = planContextTool($user, $monday, $monday->copy()->addDay())->handle([]);

    expect(array_column(arrayOf($reading['days']), 'session_type'))->toBe(['tempo', 'easy'])
        ->and(array_column(arrayOf($reading['days']), 'date'))->toBe(['2026-09-07', '2026-09-08']);
});

it('marks the day the athlete chose to run as written after the plan eased or dropped it', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    foreach (range(0, 2) as $offset) {
        PlannedSession::factory()->for($user)->create(['date' => $monday->copy()->addDays($offset)->toDateString(), 'session_type' => SessionType::Easy]);
    }
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-09-07',
        'override_kind' => PlanOverrideKind::WeeklyDrop,
        'override_date' => '2026-09-08',
    ]);

    $reading = planContextTool($user, $monday, $monday->copy()->addDays(2))->handle([]);

    expect(array_column(arrayOf($reading['days']), 'overridden'))->toBe([false, true, false])
        ->and(planContextTool($user, $monday, $monday)->description())->toContain('overridden true');
});

it('marks the made-up day, not the emptied one, when an overridden session was made up', function (): void {
    $user = User::factory()->create();
    $tuesday = PlannedSession::factory()->for($user)->create(['date' => '2026-09-08', 'session_type' => SessionType::Rest, 'made_up_on' => '2026-09-10']);
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-09', 'session_type' => SessionType::Easy]);
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-10', 'session_type' => SessionType::Tempo, 'made_up_from_id' => $tuesday->id]);
    PlanAdaptation::factory()->for($user)->create([
        'week_start' => '2026-09-07',
        'override_kind' => PlanOverrideKind::ReadinessEase,
        'override_date' => '2026-09-08',
    ]);

    $reading = planContextTool($user, Carbon::parse('2026-09-08'), Carbon::parse('2026-09-10'))->handle([]);
    $madeUpOnly = planContextTool($user, Carbon::parse('2026-09-10'), Carbon::parse('2026-09-10'))->handle([]);

    expect(array_column(arrayOf($reading['days']), 'overridden'))->toBe([false, false, true])
        ->and(array_column(arrayOf($madeUpOnly['days']), 'overridden'))->toBe([true]);
});

it('carries a detailed run and persisted intent beside the plan row', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $today,
        'distance' => 10_000,
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'status' => PlannedSessionStatus::Overreached,
        'prescribed_km' => 6.2,
        'intent_verdict' => IntentVerdict::TooHard,
    ]);

    $reading = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($reading, 'completed_km'))->toBe(10.0)
        ->and(data_get($reading, 'intent'))->toBe('it ran harder than the easy effort the day asked for');
});

it('carries the numbers behind a judged quality day beside its verdict', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Overreached,
        'intent_verdict' => IntentVerdict::TooHard,
        'intent_evidence' => ['block_minutes' => 20, 'target_pace_sec' => 363, 'window' => '20min', 'window_pace_sec' => 330, 'control' => 'excessive'],
    ]);

    $reading = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($reading, 'intent'))->toBe('the hard block ran well past the effort it asked for')
        ->and(data_get($reading, 'intent_detail'))->toBe('best 20-minute stretch averaged 5:30/km, well quicker than the 6:03/km target pace');
});

it('quotes the pace the run showed beside the hill-adjusted pace the verdict judged', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => $today, 'distance' => 10_000, 'elapsed_time' => 4_000]);
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Easy,
        'status' => PlannedSessionStatus::Done,
        'intent_verdict' => IntentVerdict::Hit,
        'intent_evidence' => ['pace_sec' => 360, 'ceiling_pace_sec' => 408, 'basis' => 'pace'],
    ]);

    expect(data_get(planContextTool($user, $today, $today)->handle([]), 'days.0.intent_detail'))
        ->toBe('averaged 6:40/km; effort-adjusted for hills that is 6:00/km');
});

it('keeps total distance separate from the distance credited on a multi-run tempo day', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    $session = PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Partial,
        'prescribed_km' => 8.0,
        'distance_score' => 63,
        'compliance_score' => 63,
    ]);

    foreach ([5_000, 5_000] as $distance) {
        $activity = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => $today,
            'distance' => $distance,
        ]);
    }

    $reading = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($reading, 'completed_km'))->toBe(10.0)
        ->and(data_get($reading, 'credited_km'))->toBe(5.0)
        ->and(data_get($reading, 'distance_score'))->toBe($session->distance_score);
});

it('tells a run narrator its own run\'s share of a two-run day, and the day narrators nothing extra', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Easy,
        'status' => PlannedSessionStatus::Overreached,
        'prescribed_km' => 2.3,
    ]);
    $runs = [];
    foreach (['06:44:00' => 2_810, '07:30:00' => 3_830] as $time => $distance) {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => $today->toDateString().' '.$time,
            'distance' => $distance,
        ]);
        $runs[] = $activity;
    }

    $first = data_get(planContextTool($user, $today, $today, $runs[0]->id)->handle([]), 'days.0');
    $day = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($first, 'completed_km'))->toBe(6.6)
        ->and(data_get($first, 'this_run_km'))->toBe(2.8)
        ->and(data_get($first, 'runs_that_day'))->toBe(2)
        ->and($day)->not->toHaveKey('this_run_km')
        ->and($day)->not->toHaveKey('runs_that_day');
});

it('adds no share when the run narrated is the day\'s only run', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create(['date' => $today->toDateString(), 'session_type' => SessionType::Easy]);
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create(['start_date_local' => $today->toDateString().' 06:00:00', 'distance' => 5_000]);

    expect(data_get(planContextTool($user, $today, $today, $activity->id)->handle([]), 'days.0'))
        ->not->toHaveKey('this_run_km');
});

/** The span is the binding, so a day outside it is another block's business. */
it('leaves out a day outside the span', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PlannedSession::factory()->for($user)->create(['date' => $monday->toDateString()]);
    PlannedSession::factory()->for($user)->create(['date' => $monday->copy()->addWeek()->toDateString()]);

    $reading = planContextTool($user, $monday, $monday)->handle([]);

    expect($reading['days'])->toHaveCount(1);
});

/**
 * ComplianceScorer writes prescribed_km the morning after a day passes, so
 * today and every future day would read null and the model would be told the
 * plan asked for no distance at all.
 */
it('derives the distance for a day the scorer has not reached yet', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Long,
        'prescribed_km' => null,
    ]);

    $reading = planContextTool($user, $today, $today)->handle([]);

    expect(data_get($reading, 'days.0.distance_km'))->toBeGreaterThan(0.0);
});

/**
 * This tool falls back to the {@see PlanRenderer::coreKmForSession()} figure, which must carry the
 * week's real volume multiplier rather than a hardcoded 1.0.
 */
it('scales the fallback distance by the week\'s own volume multiplier', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => 15_000,
        'start_date_local' => $today->copy()->subDays(2),
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Long,
        'phase' => PlanPhase::Build,
        'volume_multiplier' => 1.3,
    ]);
    $longRunKm = app(TrainingBaseline::class)->forUser($user, $today)['long_run_km'];
    $flatOldReading = round($longRunKm, 1); // the pre-fix figure: multiplier hardcoded to 1.0

    $reading = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($reading, 'distance_km'))
        ->toBe(round($longRunKm * 1.3, 1))
        ->and(data_get($reading, 'distance_km'))->not->toBe($flatOldReading);
});

it('caps a planned-session fallback at recent single-run capacity', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today()->subDay(),
        'distance' => 2_000.0,
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Long,
        'prescribed_km' => null,
    ]);

    expect(data_get(planContextTool($user, Carbon::today(), Carbon::today())->handle([]), 'days.0.distance_km'))->toBe(3.0);
});

/**
 * The real case the briefing reads: a tempo eased to easy with its distance
 * held is the easy run at easy pace, and tempo is only what it was eased from.
 */
it('reads a tempo day eased to easy as the easy run, at easy pace, tempo only as context', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1200]);
    seedConfirmedEffort($user, 5000, 1200);
    $today = Carbon::today();
    $session = PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Tempo,
    ]);
    $baseline = app(TrainingBaseline::class)->forUser($user, $today);
    $storedKm = PlanRenderer::coreKmForSession($session, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled']);
    $session->update(['clamped_km' => $storedKm]);
    $paces = nonNull(app(TrainingPaceCalculator::class)->fromVdotResult(app(VdotEstimator::class)->estimate($user, $today)));

    $day = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($day, 'session_type'))->toBe('easy')
        ->and(data_get($day, 'distance_km'))->toBe($storedKm)
        ->and(data_get($day, 'target_pace_sec'))->toBe($paces['easy'])
        ->and(data_get($day, 'eased_from'))->toBe(['session_type' => 'tempo']);
});

it('reads a day eased to a shorter run at the eased distance, naming the original', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Tempo,
        'clamped_km' => 1.0,
    ]);

    $day = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($day, 'session_type'))->toBe('easy')
        ->and(data_get($day, 'distance_km'))->toBe(1.0)
        ->and(data_get($day, 'eased_from.session_type'))->toBe('tempo')
        ->and(data_get($day, 'eased_from.distance_km'))->toBeGreaterThan(1.0);
});

it('leaves an un-eased day with no easing to explain', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create(['date' => $today->toDateString(), 'session_type' => SessionType::Tempo]);

    $reading = planContextTool($user, $today, $today)->handle([]);

    expect($reading)->toHaveKey('days.0')
        ->and(data_get($reading, 'days.0'))->not->toHaveKey('eased_from');
});

/** A pace-only ease keeps session_type unchanged and swaps the target pace, naming what it replaced. */
it('reads a pace-only ease as the eased pace, naming the pace it replaced', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1200]);
    seedConfirmedEffort($user, 5000, 1200);
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Long,
        'eased_pace_sec_per_km' => 400,
    ]);
    $easyPace = nonNull(app(TrainingPaceCalculator::class)
        ->fromVdotResult(app(VdotEstimator::class)->estimate($user, $today)))['easy'];

    $day = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($day, 'session_type'))->toBe('long')
        ->and(data_get($day, 'target_pace_sec'))->toBe(400)
        ->and(data_get($day, 'target_pace_formatted'))->toBe(PaceFormatter::format(400.0))
        ->and($day)->not->toHaveKey('eased_from')
        ->and(data_get($day, 'pace_eased_from'))->toBe([
            'pace_sec' => $easyPace,
            'pace_formatted' => PaceFormatter::format((float) $easyPace),
        ]);
});

it('leaves an un-pace-eased day with no pace easing to explain', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create(['date' => $today->toDateString(), 'session_type' => SessionType::Easy]);

    $reading = planContextTool($user, $today, $today)->handle([]);

    expect($reading)->toHaveKey('days.0')
        ->and(data_get($reading, 'days.0'))->not->toHaveKey('pace_eased_from');
});

it('prefers the scored distance once the scorer has written one', function (): void {
    $user = User::factory()->create();
    $yesterday = Carbon::yesterday();
    PlannedSession::factory()->for($user)->create([
        'date' => $yesterday->toDateString(),
        'session_type' => SessionType::Long,
        'prescribed_km' => 12.34,
    ]);

    $reading = planContextTool($user, $yesterday, $yesterday)->handle([]);

    expect(data_get($reading, 'days.0.distance_km'))->toBe(12.3);
});

/**
 * The row stores no pace, so each day's target is its session type read against
 * the athlete's current VDOT. A rest day has no pace to hit, and offering one
 * would invite a run.
 */
it('targets each day at the pace its session type calls for', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PersonalRecord::factory()->for($user)->create([
        'category' => '5km',
        'value_sec' => 1200,
        'set_at' => $monday->copy()->subYear(),
    ]);
    seedConfirmedEffort($user, 5000, 1200, $monday->copy()->subYear());
    foreach ([SessionType::Easy, SessionType::Tempo, SessionType::Rest] as $offset => $type) {
        PlannedSession::factory()->for($user)->create([
            'date' => $monday->copy()->addDays($offset)->toDateString(),
            'session_type' => $type,
        ]);
    }

    $days = arrayOf(planContextTool($user, $monday, $monday->copy()->addDays(2))->handle([])['days']);
    $paces = array_column($days, 'target_pace_sec');

    expect($paces[0])->toBeInt()
        ->and($paces[1])->toBeInt()
        ->and($paces[0])->toBeGreaterThan($paces[1])
        ->and($paces[2])->toBeNull()
        ->and(data_get($days, '0.target_pace_formatted'))->toBe(PaceFormatter::format(Numeric::float(data_get($paces, '0'))))
        ->and(data_get($days, '1.target_pace_formatted'))->toBe(PaceFormatter::format(Numeric::float(data_get($paces, '1'))))
        ->and($days)->toHaveKey('2.target_pace_formatted')
        ->and(data_get($days, '2.target_pace_formatted'))->toBeNull();
});

/**
 * {@see \App\Services\Run\Plan\SegmentGenerator::raceSegments()} races anything
 * short of marathon distance at threshold effort, not marathon effort — a 5K
 * race day must target the same pace, not the much slower marathon band.
 */
it('targets a sub-marathon race day at threshold pace, not marathon pace', function (): void {
    $user = User::factory()->create();
    PersonalRecord::factory()->for($user)->create(['category' => '5km', 'value_sec' => 1200]);
    seedConfirmedEffort($user, 5000, 1200);
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Race,
        'race_distance_m' => 5000,
    ]);

    $paces = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    $expectedThreshold = nonNull(app(TrainingPaceCalculator::class)
        ->fromVdotResult(app(VdotEstimator::class)->estimate($user, $today)))['threshold'];

    expect(data_get($paces, 'target_pace_sec'))->toBe($expectedThreshold);
});

/** A brand-new athlete has no VDOT, and a guessed pace is worse than none. */
it('carries no target pace at all until the PR history can estimate a VDOT', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Tempo,
    ]);

    $reading = planContextTool($user, $today, $today)->handle([]);

    expect($reading)->toHaveKey('days.0.target_pace_sec')
        ->and(data_get($reading, 'days.0.target_pace_sec'))->toBeNull();
});

it('answers with an empty span rather than failing when no plan covers it', function (): void {
    $user = User::factory()->create();

    expect(planContextTool($user, Carbon::today(), Carbon::today())->handle([]))->toBe(['days' => []]);
});

// ── PlanAdherenceTool ─────────────────────────────────────────────────

/**
 * @param  array<int, array<string, mixed>>  $sessions
 */
function seedPlan(User $user, array $sessions): void
{
    foreach ($sessions as $attributes) {
        PlannedSession::factory()->for($user)->create($attributes);
    }
}

it('counts how the plan was held rather than listing the days', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');

    seedPlan($user, [
        ['date' => $monday->toDateString(), 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100],
        ['date' => $monday->copy()->addDay()->toDateString(), 'status' => PlannedSessionStatus::Missed, 'compliance_score' => 0],
        ['date' => $monday->copy()->addDays(2)->toDateString(), 'status' => PlannedSessionStatus::Partial, 'compliance_score' => 50],
        ['date' => $monday->copy()->addDays(3)->toDateString(), 'status' => PlannedSessionStatus::Overreached, 'compliance_score' => 150],
        ['date' => $monday->copy()->addDays(4)->toDateString(), 'status' => PlannedSessionStatus::Skip, 'skipped' => true, 'ran_anyway' => true],
    ]);

    $reading = new PlanAdherenceTool($user, $monday->copy()->addDays(4), $monday)->handle([]);

    expect($reading)->toMatchArray([
        'from' => '2026-09-07',
        'through' => '2026-09-11',
        'prescribed' => 5,
        'done' => 1,
        'missed' => 1,
        'partial' => 1,
        'overreached' => 1,
        'excused' => 1,
        'ran_anyway' => 1,
    ]);
});

/** The excused day is never scored, so it must not drag the average toward zero. */
it('averages compliance across the graded days only', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');

    seedPlan($user, [
        ['date' => $monday->toDateString(), 'status' => PlannedSessionStatus::Done, 'compliance_score' => 90],
        ['date' => $monday->copy()->addDay()->toDateString(), 'status' => PlannedSessionStatus::Partial, 'compliance_score' => 60],
        ['date' => $monday->copy()->addDays(2)->toDateString(), 'status' => PlannedSessionStatus::Skip, 'skipped' => true],
    ]);

    expect(new PlanAdherenceTool($user, $monday->copy()->addDays(2), $monday)->handle([])['mean_compliance'])->toBe(75);
});

/** A future day is prescribed but not yet lived, so counting it would report a miss that has not happened. */
it('stops at the as-of date and never counts a day still ahead', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();

    seedPlan($user, [
        ['date' => $today->toDateString(), 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100],
        ['date' => $today->copy()->addDay()->toDateString(), 'status' => PlannedSessionStatus::Planned],
    ]);

    expect(new PlanAdherenceTool($user, $today, null)->handle([])['prescribed'])->toBe(1);
});

/** A null `from` is what the profile voice binds: the athlete's whole history. */
it('reads the whole history when given no lower bound', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();

    seedPlan($user, [
        ['date' => $today->copy()->subYears(2)->toDateString(), 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100],
        ['date' => $today->toDateString(), 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100],
    ]);

    $reading = new PlanAdherenceTool($user, $today, null)->handle([]);

    expect($reading['prescribed'])->toBe(2)->and($reading['from'])->toBeNull();
});

it('reports a plan-less athlete as zero prescribed rather than failing', function (): void {
    $user = User::factory()->create();

    $reading = new PlanAdherenceTool($user, Carbon::today(), null)->handle([]);

    expect($reading['prescribed'])->toBe(0)->and($reading['mean_compliance'])->toBeNull();
});

it('never counts another athlete plan', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    seedPlan(User::factory()->create(), [
        ['date' => $today->toDateString(), 'status' => PlannedSessionStatus::Done, 'compliance_score' => 100],
    ]);

    expect(new PlanAdherenceTool($user, $today, null)->handle([])['prescribed'])->toBe(0);
});

// ── Structural guard: no tool payload exposes a signed delta ──

/**
 * Recursively asserts a tool payload carries no bare signed delta: none of
 * the retired key names show up anywhere in the tree (at any depth, under
 * any parent), and no numeric leaf is negative. Generic over the whole
 * payload tree, so a new field added to any of these tools is checked for free.
 *
 * @param  list<string>  $retiredKeys
 */
function assertNoSignedDelta(mixed $node, array $retiredKeys): void
{
    if (is_array($node)) {
        foreach ($node as $key => $value) {
            if (is_string($key)) {
                expect(in_array($key, $retiredKeys, true))->toBeFalse();
            }
            assertNoSignedDelta($value, $retiredKeys);
        }

        return;
    }

    if (is_int($node) || is_float($node)) {
        expect($node)->toBeGreaterThanOrEqual(0);
    }
}

it('exposes no signed numeric field across every tool payload that carries a delta', function (): void {
    // Every fixture below is built on the "negative" side of a converted
    // field, so a bare signed number fails instead of passing by accident on
    // all-positive data.
    ['activity' => $a, 'detail' => $d] = agentToolFixture();
    $d->update([
        'weather_temp_c' => null,
        'average_heartrate' => 150.0, // current run: 5 km in 1500 s, 5:00/km
        'stream_summary' => [
            'drift_metric_version' => 2,
            'steady_effort_hr_drift_bpm' => -7.5,
            'cadence_drop_spm' => -4.0,
            'steady_effort_decoupling_pct' => -14.0,
            'max_grade_pct' => -6.0,
        ],
    ]);

    $snapshot = WeeklySnapshot::factory()->for($a->user)->create([
        'week_ending' => Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString(),
        'form' => -8.0,
        'avg_decoupling' => -6.4,
        'avg_decoupling_v2' => -6.4,
    ]);

    $payloads = [
        new HrZonesTool($a, $d->refresh())->handle([]),
        new RunSummaryTool($a, $d->refresh())->handle([]),
        new TerrainTool($a, $d->refresh())->handle([]),
        new EffortContextTool($a, $d->refresh(), app(RelativeEffort::class))->handle([]),
        new RecentBaselineTool($a->user, nonNull($d->start_date_local), new ResolveRunBaselineAction())->handle([]),
        new TrainingLoadTool($a->user, nonNull($d->start_date_local), new TrainingLoad())->handle([]),
        new WeekTotalsTool($snapshot)->handle([]),
        new WeekStateTool($a->user, Carbon::today())->handle([]),
    ];

    $retiredKeys = [
        'pace_diff_sec', 'time_diff_sec', 'hr_diff_bpm', 'decoupling_pct',
        'hr_drift_bpm', 'cadence_drop_spm', 'max_grade_pct', 'avg_decoupling_pct',
        'volume_ramp_pct',
    ];

    foreach ($payloads as $payload) {
        assertNoSignedDelta($payload, $retiredKeys);
    }
});

it('names goal-pace work and its goal pace to the plan tools, and nothing on an ordinary quality day', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->toDateString(),
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 16,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track'],
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->copy()->addDays(2)->toDateString(),
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
    ]);

    $days = planContextTool($user, $monday, $monday->copy()->addDays(2))->handle([])['days'];

    expect(data_get($days, '0.goal_pace'))->toBe('10k')
        ->and(data_get($days, '0.target_pace_sec'))->toBe(300)
        ->and(data_get($days, '0.target_pace_formatted'))->toBe('5:00')
        ->and($days)->toHaveKey('1')
        ->and(data_get($days, '1'))->not->toHaveKey('goal_pace');
});

it('names a time trial, its distance and its aim to the plan tools, and nothing on an ordinary quality day', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->toDateString(),
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0],
    ]);
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->copy()->addDays(2)->toDateString(),
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
    ]);

    $days = planContextTool($user, $monday, $monday->copy()->addDays(2))->handle([])['days'];

    expect(data_get($days, '0.time_trial'))->toBe(['distance_km' => 5.0, 'aim_time' => '25:00'])
        ->and(data_get($days, '0.target_pace_sec'))->toBe(300)
        ->and(data_get($days, '0.distance_km'))->toBe(5.0)
        ->and($days)->toHaveKey('1')
        ->and(data_get($days, '1'))->not->toHaveKey('time_trial');
});

it('hands race day its pacing plan from its race, at the goal pace', function (?int $position, bool $closed, string $strategy, ?float $spread, string $firstKm): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
    ]);
    RaceGoal::factory()->for($user)->create([
        'race_date' => $today->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_660,
        'pacing_position' => $position,
        'completed_at' => $closed ? $today : null,
    ]);

    $day = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect(data_get($day, 'target_pace_sec'))->toBe(366)
        ->and(data_get($day, 'target_pace_formatted'))->toBe('6:06')
        ->and(data_get($day, 'pacing_plan.strategy'))->toBe($strategy)
        ->and(data_get($day, 'pacing_plan.spread_pct'))->toBe($spread)
        ->and(data_get($day, 'pacing_plan.first_km_pace'))->toBe($firstKm)
        ->and(arrayOf(data_get($day, 'pacing_plan.km_paces')))->toHaveCount(10)
        ->and($day)->not->toHaveKey('pacing');
})->with([
    'no position set, the default' => [null, false, 'negative split', 0.5, '6:08'],
    'a positive split set' => [3, false, 'positive split', 1.5, '6:01'],
    'an even split on a closed race' => [0, true, 'even', null, '6:06'],
]);

it('keeps the band pace and offers no pacing plan on a race day with no race goal', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create([
        'date' => $today->toDateString(),
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
    ]);

    $day = data_get(planContextTool($user, $today, $today)->handle([]), 'days.0');

    expect($day)->not->toHaveKey('pacing_plan')
        ->and($day)->toHaveKey('target_pace_sec');
});

it('hands a time trial its pacing plan from the row, and no eased trial or ordinary day one', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    $trial = [
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0],
    ];
    PlannedSession::factory()->for($user)->create([...$trial, 'date' => $monday->toDateString(), 'pacing_position' => 3]);
    PlannedSession::factory()->for($user)->create([...$trial, 'date' => $monday->copy()->addDay()->toDateString(), 'clamped_km' => 1.0]);
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->copy()->addDays(2)->toDateString(),
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
    ]);

    $days = planContextTool($user, $monday, $monday->copy()->addDays(2))->handle([])['days'];

    expect(data_get($days, '0.pacing_plan.strategy'))->toBe('positive split')
        ->and(data_get($days, '0.pacing_plan.spread_pct'))->toBe(1.5)
        ->and(arrayOf(data_get($days, '0.pacing_plan.km_paces')))->toHaveCount(5)
        ->and(data_get($days, '0.target_pace_sec'))->toBe(300)
        ->and(data_get($days, '1.session_type'))->toBe('easy')
        ->and(data_get($days, '1'))->not->toHaveKey('pacing_plan')
        ->and(data_get($days, '2'))->not->toHaveKey('pacing_plan');
});

it('looks up race goals once, and only when the span holds a race day', function (): void {
    $user = User::factory()->create();
    $today = Carbon::today();
    PlannedSession::factory()->for($user)->create(['date' => $today->toDateString(), 'session_type' => SessionType::Easy]);
    PlannedSession::factory()->for($user)->create(['date' => $today->copy()->addDay()->toDateString(), 'session_type' => SessionType::Race, 'race_distance_m' => 10_000]);
    RaceGoal::factory()->for($user)->create(['race_date' => $today->copy()->addDay()->toDateString()]);

    $raceGoalQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$raceGoalQueries): void {
        $raceGoalQueries += str_contains($query->sql, 'from `race_goals` where `user_id` = ? and `race_date` between') ? 1 : 0;
    });

    planContextTool($user, $today, $today)->handle([]);
    $withoutRaceDay = $raceGoalQueries;
    planContextTool($user, $today, $today->copy()->addDay())->handle([]);

    expect($withoutRaceDay)->toBe(0)
        ->and($raceGoalQueries)->toBe(1);
});

it('names stepping-stone work and its pace to the plan tools, never as goal pace', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->toDateString(),
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 16,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 291,
        'prescription_race_context' => ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 291, 'kind' => '10k', 'band' => 'unsupported'],
    ]);

    $days = planContextTool($user, $monday, $monday)->handle([])['days'];

    expect(data_get($days, '0.stepping_stone'))->toBe('10k')
        ->and(data_get($days, '0'))->not->toHaveKey('goal_pace')
        ->and(data_get($days, '0.target_pace_sec'))->toBe(291)
        ->and(data_get($days, '0.target_pace_formatted'))->toBe('4:51');
});

it('tells the plan tools where ambitious stepping-stone work closes at goal pace', function (): void {
    $user = User::factory()->create();
    $monday = Carbon::parse('2026-09-07');
    PlannedSession::factory()->for($user)->create([
        'date' => $monday->toDateString(),
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 16,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 306,
        'prescription_race_context' => ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 306, 'kind' => '10k', 'band' => 'ambitious', 'final_pace_sec_per_km' => 296],
    ]);

    $tool = planContextTool($user, $monday, $monday);
    $days = $tool->handle([])['days'];

    expect(data_get($days, '0.stepping_stone'))->toBe('10k')
        ->and(data_get($days, '0.closing_goal_pace_formatted'))->toBe('4:56')
        ->and(data_get($days, '0'))->not->toHaveKey('goal_pace')
        ->and(data_get($days, '0.target_pace_formatted'))->toBe('5:06')
        ->and($tool->description())->toContain('closing_goal_pace_formatted');
});

it('names a fast-finish long run to the plan tools by its fast block, never as goal-pace work', function (): void {
    $user = User::factory()->create();
    $sunday = Carbon::parse('2026-09-13');
    PlannedSession::factory()->for($user)->create([
        'date' => $sunday->toDateString(),
        'session_type' => SessionType::Long,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 290,
        'prescription_race_context' => ['kind' => 'fast_finish', 'race_kind' => '5k', 'distance_m' => 5_000, 'pace_kind' => '10k', 'pace_source' => 'supported'],
    ]);

    $tool = planContextTool($user, $sunday, $sunday);
    $days = $tool->handle([])['days'];

    expect(data_get($days, '0.session_type'))->toBe('long')
        ->and(data_get($days, '0.fast_finish'))->toBe(['pace_kind' => '10k', 'pace_source' => 'supported', 'minutes' => 20, 'pace_formatted' => '4:50'])
        ->and(data_get($days, '0'))->not->toHaveKey('goal_pace')
        ->and(data_get($days, '0'))->not->toHaveKey('stepping_stone')
        ->and($tool->description())->toContain('fast_finish');
});

it('names an unsupported marathon race long to the plan tools by its stepping-stone pace', function (): void {
    $user = User::factory()->create();
    $sunday = Carbon::parse('2026-09-13');
    PlannedSession::factory()->for($user)->create([
        'date' => $sunday->toDateString(),
        'session_type' => SessionType::Long,
        'prescribed_hard_minutes' => 40,
        'prescribed_pace_band' => PaceBand::Marathon,
        'prescribed_pace_sec_per_km' => 330,
        'prescription_race_context' => ['distance_m' => 42_195, 'goal_pace_sec_per_km' => 330, 'kind' => 'marathon', 'band' => 'unsupported'],
    ]);

    $tool = planContextTool($user, $sunday, $sunday);
    $days = $tool->handle([])['days'];

    expect(data_get($days, '0.session_type'))->toBe('long')
        ->and(data_get($days, '0.race_long'))->toBe(['pace_kind' => 'marathon', 'pace_source' => 'stepping_stone', 'minutes' => 40, 'pace_formatted' => '5:30'])
        ->and(data_get($days, '0'))->not->toHaveKey('goal_pace')
        ->and($tool->description())->toContain('race_long');
});
