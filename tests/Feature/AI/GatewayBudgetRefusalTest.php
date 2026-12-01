<?php

declare(strict_types=1);

use App\Jobs\AI\AnalyzeActivityJob;
use App\Jobs\AI\AnalyzeWeeklyRecapJob;
use App\Jobs\AI\SendMaintainerAlertJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\AI\TokenUsage;
use App\Models\StoryLine;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\AI\AzureOpenAIClient;
use App\Services\AI\GatewayBudgetPause;
use App\Services\AI\SelfHealer;
use App\Services\AI\ServedBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Testing\ClientFake;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'services.telegram.bot_token' => 'test-bot-token',
        'azure_openai.timeout' => 5,
        'ai.agent.deadline_seconds' => 20,
        'horizon.defaults.supervisor-ai.timeout' => 90,
    ]);
    Bus::fake();
    TelegramConnection::factory()->for(User::factory()->admin())->create(['chat_id' => 9001]);
});

function gatewayAnswering(CreateResponse|Throwable ...$responses): void
{
    $client = new ClientFake($responses);
    /** @var AzureOpenAIClient&MockInterface $azure */
    $azure = Mockery::mock(AzureOpenAIClient::class);
    $azure->shouldReceive('client')->andReturn($client);
    $azure->shouldReceive('deploymentFor')->andReturn('gpt-test');
    app()->instance(AzureOpenAIClient::class, $azure);
}

function narratedRunAwaitingItsSpeech(): Activity
{
    $activity = Activity::factory()->for(User::factory())->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::today(),
        'distance' => 5000.0,
        'moving_time' => 1500,
        'elapsed_time' => 1500,
    ]);
    StoryLine::factory()->create([
        'activity_id' => $activity->id,
        'user_id' => $activity->user_id,
        'kind' => StoryLine::KIND_POST_RUN,
        'mood' => 'blazing',
    ]);

    return $activity;
}

function otherAthletesQueuedRecap(): Analysis
{
    return Analysis::factory()->queued()->create([
        'subject_type' => WeeklySnapshot::class,
        'subject_id' => WeeklySnapshot::factory()->create()->id,
        'analysis_type' => AnalysisType::WeeklyRecap,
        'discriminator' => null,
    ]);
}

/** The speech the refusal hits, then another athlete's queued recap, each run as its queue worker would. */
function runIntoTheSpentBudget(Activity $activity, Analysis $recap): void
{
    new AnalyzeActivityJob($activity->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));
    app()->forgetScopedInstances();
    new AnalyzeWeeklyRecapJob($recap->id)->handle(app(AnalysisService::class), app(AnalysisRowState::class));
}

function gatewayBudgetAlerts(): int
{
    return Bus::dispatched(
        SendMaintainerAlertJob::class,
        fn (SendMaintainerAlertJob $job): bool => str_contains($job->message, 'key budget is spent'),
    )->count();
}

it('pauses narration on a budget refusal, serving the refused block and other athletes\' blocks rule-based with one alert', function (): void {
    gatewayAnswering(gatewayBudgetRefusal());
    $activity = narratedRunAwaitingItsSpeech();
    $recap = otherAthletesQueuedRecap();

    runIntoTheSpentBudget($activity, $recap);

    $speech = nonNull(Analysis::query()->forSubject(Activity::class, $activity->id, AnalysisType::PostRunSpeech)->first());
    expect(app(GatewayBudgetPause::class)->isTripped())->toBeTrue();
    foreach ([$speech, $recap->refresh()] as $row) {
        expect($row->status)->toBe(AnalysisStatus::Done)
            ->and($row->served_by)->toBe(ServedBy::RuleBased)
            ->and($row->rule_based_reason)->toBe(AnalysisOrigin::Capped)
            ->and($row->error)->toBeNull();
    }
    expect(gatewayBudgetAlerts())->toBe(1)
        ->and(Bus::dispatched(SendMaintainerAlertJob::class, fn (SendMaintainerAlertJob $job): bool => str_contains($job->message, '3 athletes are now served rule-based'))->count())->toBe(1);
});

it('lifts the pause on the next self-heal when the probe is answered, metering the probe', function (): void {
    gatewayAnswering(gatewayBudgetRefusal(), fakeAzureResponse('{"ok":"yes"}', reportedCost: '0.00003'));
    runIntoTheSpentBudget(narratedRunAwaitingItsSpeech(), otherAthletesQueuedRecap());

    $this->artisan('ai:self-heal')->assertSuccessful();

    $probe = nonNull(TokenUsage::query()->where('kind', SelfHealer::BUDGET_PROBE_KIND)->sole());
    expect(app(GatewayBudgetPause::class)->isTripped())->toBeFalse()
        ->and($probe->cost_usd)->toBe(0.00003)
        ->and($probe->origin)->toBe(AnalysisOrigin::Recovery)
        ->and(gatewayBudgetAlerts())->toBe(1);
});

it('lifts the pause on the next self-heal when the probe is let through but its answer will not decode', function (): void {
    gatewayAnswering(gatewayBudgetRefusal(), fakeAzureResponse('not json'));
    runIntoTheSpentBudget(narratedRunAwaitingItsSpeech(), otherAthletesQueuedRecap());

    $this->artisan('ai:self-heal')->assertSuccessful();

    expect(app(GatewayBudgetPause::class)->isTripped())->toBeFalse()
        ->and(gatewayBudgetAlerts())->toBe(1);
});

it('stays paused without a second alert when the next self-heal\'s probe is refused too', function (): void {
    gatewayAnswering(gatewayBudgetRefusal(), gatewayBudgetRefusal());
    runIntoTheSpentBudget(narratedRunAwaitingItsSpeech(), otherAthletesQueuedRecap());
    $trippedAt = app(GatewayBudgetPause::class)->trippedAt();

    $this->artisan('ai:self-heal')
        ->expectsOutputToContain('Skipped: AI generation is paused')
        ->assertSuccessful();

    expect(app(GatewayBudgetPause::class)->trippedAt())->toBe($trippedAt)
        ->and(TokenUsage::query()->count())->toBe(0)
        ->and(gatewayBudgetAlerts())->toBe(1)
        ->and(Bus::dispatched(SendMaintainerAlertJob::class)->count())->toBe(1);
});
