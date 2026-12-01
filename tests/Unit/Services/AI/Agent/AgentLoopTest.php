<?php

declare(strict_types=1);

use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Exceptions\AI\TransientUpstreamException;
use App\Exceptions\AI\UnavailableException;
use App\Services\AI\Agent\AgentBudget;
use App\Services\AI\Agent\AgentLoop;
use App\Services\AI\Agent\AgentToolbox;
use App\Services\AI\AzureCallThrottle;
use App\Services\AI\AzureConfigCircuitBreaker;
use App\Services\AI\AzureOpenAIClient;
use App\Services\AI\CostCeilingLedger;
use App\Services\AI\GatewayBudgetPause;
use App\Services\Ops\MaintainerAlerter;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Resources\Responses;
use OpenAI\Responses\Meta\MetaInformation;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Testing\ClientFake;

/**
 * @param  array<array-key, CreateResponse|Throwable|string>  $responses  queued ClientFake responses/throwables
 * @return array{0: AgentLoop, 1: ClientFake, 2: Mockery\MockInterface}
 */
function agentLoopWith(array $responses): array
{
    $client = new ClientFake($responses);
    /** @var AzureOpenAIClient&MockInterface $azure */
    $azure = Mockery::mock(AzureOpenAIClient::class);
    $azure->shouldReceive('client')->andReturn($client);
    /** @var AzureConfigCircuitBreaker&MockInterface $breaker */
    $breaker = Mockery::mock(AzureConfigCircuitBreaker::class);
    $breaker->shouldReceive('recordSuccess')->andReturnNull();
    $breaker->shouldReceive('recordFailure')->andReturnNull();

    return [agentLoop($azure, $breaker, new AzureCallThrottle()), $client, $breaker];
}

/**
 * An AgentLoop whose gateway budget pause, unless $pause is given, reports already tripped on every
 * refusal, with the ledger and alerter it would reach on a first trip mocked so the test stays DB-free.
 */
function agentLoop(AzureOpenAIClient $azure, AzureConfigCircuitBreaker $breaker, AzureCallThrottle $throttle, ?GatewayBudgetPause $pause = null): AgentLoop
{
    if (! $pause instanceof GatewayBudgetPause) {
        /** @var GatewayBudgetPause&MockInterface $pause */
        $pause = Mockery::mock(GatewayBudgetPause::class);
        $pause->shouldReceive('trip')->andReturnFalse();
    }

    /** @var CostCeilingLedger&MockInterface $ledger */
    $ledger = Mockery::mock(CostCeilingLedger::class);
    /** @var MaintainerAlerter&MockInterface $alerter */
    $alerter = Mockery::mock(MaintainerAlerter::class);

    return new AgentLoop($azure, $breaker, $throttle, $pause, $ledger, $alerter);
}

/**
 * @return array{model: string, input: list<array{role: string, content: string}>, max_output_tokens: int}
 */
function agentLoopPayload(): array
{
    return [
        'model' => 'gpt-test',
        'input' => [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => '{}'],
        ],
        'max_output_tokens' => 200,
    ];
}

function agentLoopBudget(int $maxSteps = 8, int $maxTokens = 30_000): AgentBudget
{
    return new AgentBudget($maxSteps, $maxTokens);
}

// ── one-shot: no toolbox ──────────────────────────────────────────────

it('issues exactly one request and records one step when there is no toolbox', function (): void {
    [$loop, $client] = agentLoopWith([fakeAzureResponse('{}', 'completed', null, 40, 10)]);
    $budget = agentLoopBudget();

    [$response, $input] = $loop->converse('briefing', agentLoopPayload(), null, $budget, microtime(true));

    expect($response->outputText)->toBe('{}')
        ->and($input)->toBe(agentLoopPayload()['input'])
        ->and($budget->steps())->toBe(1)
        ->and($budget->inputTokens())->toBe(40)
        ->and($budget->outputTokens())->toBe(10);

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && ! isset($params['tool_choice']));
});

it('folds the cached and reasoning breakdown of a turn into the budget', function (): void {
    [$loop] = agentLoopWith([fakeAzureResponse('{}', 'completed', null, 40, 10, 25, 4)]);
    $budget = agentLoopBudget();

    $loop->converse('briefing', agentLoopPayload(), null, $budget, microtime(true));

    expect($budget->cachedTokens())->toBe(25)->and($budget->reasoningTokens())->toBe(4);
});

it('folds the gateway-reported cost of every turn into the budget', function (): void {
    [$loop] = agentLoopWith([
        fakeAzureToolCallResponse([['name' => 'get_thing']], reportedCost: '2.925e-05'),
        fakeAzureResponse('{}', reportedCost: '0.0012'),
    ]);
    $budget = agentLoopBudget();
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['ok' => true])]);

    $loop->converse('briefing', agentLoopPayload(), $toolbox, $budget, microtime(true));

    expect($budget->costUsd())->toEqualWithDelta(0.00122925, 1e-12)
        ->and($budget->unpricedSteps())->toBe(0);
});

it('counts a turn without a numeric cost header as unpriced', function (?string $header): void {
    [$loop] = agentLoopWith([fakeAzureResponse('{}', reportedCost: $header)]);
    $budget = agentLoopBudget();

    $loop->converse('briefing', agentLoopPayload(), null, $budget, microtime(true));

    expect($budget->costUsd())->toBe(0.0)
        ->and($budget->unpricedSteps())->toBe(1);
})->with([
    'no header' => [null],
    'not a number' => ['n/a'],
]);

it('meters a recorded reasoning-model response carrying cache-write token details', function (): void {
    $recorded = json_decode(<<<'JSON'
        {
            "id": "resp_recorded",
            "object": "response",
            "created_at": 1790000000,
            "status": "completed",
            "background": false,
            "content_filters": null,
            "error": null,
            "incomplete_details": null,
            "instructions": null,
            "max_output_tokens": 1200,
            "max_tool_calls": null,
            "model": "gpt-5-mini",
            "output": [
                {"id": "rs_recorded", "type": "reasoning", "summary": []},
                {
                    "id": "msg_recorded",
                    "type": "message",
                    "status": "completed",
                    "role": "assistant",
                    "content": [{"type": "output_text", "text": "{\"read\":\"steady\"}", "annotations": [], "logprobs": []}]
                }
            ],
            "parallel_tool_calls": true,
            "previous_response_id": null,
            "prompt_cache_key": null,
            "reasoning": {"effort": "low", "summary": null},
            "safety_identifier": null,
            "service_tier": "default",
            "store": true,
            "temperature": 1.0,
            "text": {"format": {"type": "text"}, "verbosity": "medium"},
            "tool_choice": "auto",
            "tools": [],
            "top_logprobs": 0,
            "top_p": 1.0,
            "truncation": "disabled",
            "usage": {
                "input_tokens": 2310,
                "input_tokens_details": {"cached_tokens": 1792, "cache_write_tokens": 512},
                "output_tokens": 418,
                "output_tokens_details": {"reasoning_tokens": 256},
                "total_tokens": 2728
            },
            "user": null,
            "metadata": {}
        }
        JSON, true, flags: JSON_THROW_ON_ERROR);

    /** @var Closure(array<string, mixed>, MetaInformation): CreateResponse $fromRecorded */
    $fromRecorded = CreateResponse::from(...);
    [$loop] = agentLoopWith([$fromRecorded($recorded, MetaInformation::from([]))]);
    $budget = agentLoopBudget();

    [$response] = $loop->converse('briefing', agentLoopPayload(), null, $budget, microtime(true));

    expect($response->outputText)->toBe('{"read":"steady"}')
        ->and($budget->inputTokens())->toBe(2310)
        ->and($budget->outputTokens())->toBe(418)
        ->and($budget->totalTokens())->toBe(2728)
        ->and($budget->cachedTokens())->toBe(1792)
        ->and($budget->reasoningTokens())->toBe(256);
});

// ── the tool loop ─────────────────────────────────────────────────────

it('feeds a tool reading back into the conversation before the model answers', function (): void {
    [$loop, $client] = agentLoopWith([
        fakeAzureToolCallResponse([['name' => 'get_thing']]),
        fakeAzureResponse('{}'),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 42])]);
    $budget = agentLoopBudget();

    [, $input] = $loop->converse('run_insight', agentLoopPayload(), $toolbox, $budget, microtime(true));

    $last = arrayOf(end($input));
    expect($budget->steps())->toBe(2)
        ->and($last['type'])->toBe('function_call_output')
        ->and($last['output'])->toBe('{"value":42}');

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && $params['tool_choice'] === 'auto');
});

it('returns the first turn that asks for no tools', function (): void {
    [$loop] = agentLoopWith([fakeAzureResponse('{"headline":"straight to it"}')]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => [])]);
    $budget = agentLoopBudget();

    [$response] = $loop->converse('run_insight', agentLoopPayload(), $toolbox, $budget, microtime(true));

    expect($response->outputText)->toBe('{"headline":"straight to it"}')
        ->and($budget->steps())->toBe(1);
});

it('forbids tools once the step ceiling is hit and returns the forced answer', function (): void {
    $log = Log::spy();

    [$loop, $client] = agentLoopWith([
        fakeAzureToolCallResponse([['name' => 'get_thing']]),
        fakeAzureResponse('{"headline":"capped"}'),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);
    $budget = agentLoopBudget(maxSteps: 1);

    [$response] = $loop->converse('run_insight', agentLoopPayload(), $toolbox, $budget, microtime(true));

    expect($response->outputText)->toBe('{"headline":"capped"}')
        ->and($budget->steps())->toBe(2);

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && $params['tool_choice'] === 'none');

    $log->shouldHaveReceived('warning')->with('narrator.ai.agent_capped', Mockery::on(
        fn (array $ctx): bool => $ctx['reason'] === AgentBudget::REASON_STEPS && $ctx['kind'] === 'run_insight',
    ));
    $log->shouldHaveReceived('info')->with('narrator.ai.tool_step', Mockery::on(
        fn (array $ctx): bool => $ctx['tools'] === ['get_thing'],
    ));
});

it('keeps the turns it already billed when a later turn throws', function (): void {
    [$loop] = agentLoopWith([
        fakeAzureToolCallResponse([['name' => 'get_thing']], 100, 20),
        new RuntimeException('upstream blew up on turn two'),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);
    $budget = agentLoopBudget();

    expect(fn () => $loop->converse('run_insight', agentLoopPayload(), $toolbox, $budget, microtime(true)))
        ->toThrow(UnavailableException::class);

    expect($budget->steps())->toBe(1)
        ->and($budget->totalTokens())->toBe(120);
});

it('blocks on the local throttle before every Azure call', function (): void {
    $client = new ClientFake([fakeAzureResponse('{}'), fakeAzureResponse('{}')]);
    /** @var AzureOpenAIClient&MockInterface $azure */
    $azure = Mockery::mock(AzureOpenAIClient::class);
    $azure->shouldReceive('client')->andReturn($client);
    /** @var AzureConfigCircuitBreaker&MockInterface $breaker */
    $breaker = Mockery::mock(AzureConfigCircuitBreaker::class);
    $breaker->shouldReceive('recordSuccess')->andReturnNull();
    /** @var AzureCallThrottle&MockInterface $throttle */
    $throttle = Mockery::mock(AzureCallThrottle::class);
    $throttle->shouldReceive('block')->twice();
    $loop = agentLoop($azure, $breaker, $throttle);

    $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true));
    $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true));
});

// ── the forced answer (truncation replay) ─────────────────────────────

it('replays the conversation at the raised cap with tools forbidden', function (): void {
    [$loop, $client] = agentLoopWith([fakeAzureResponse('{"headline":"full"}', 'completed', null, 50, 20)]);
    $payload = agentLoopPayload() + ['tools' => [['name' => 'get_thing']]];
    $input = [...agentLoopPayload()['input'], ['type' => 'function_call_output', 'call_id' => 'call_0', 'output' => '{}']];
    $budget = agentLoopBudget();

    $response = $loop->forceAnswer('run_insight', $payload, $input, 300, $budget, microtime(true));

    expect($response->outputText)->toBe('{"headline":"full"}')
        ->and($budget->steps())->toBe(1)
        ->and($budget->totalTokens())->toBe(70);

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && $params['max_output_tokens'] === 300
        && $params['tool_choice'] === 'none'
        && $params['input'] === $input);
});

it('sends no tool_choice on a forced answer for a payload that carries no tools', function (): void {
    [$loop, $client] = agentLoopWith([fakeAzureResponse('{}')]);

    $loop->forceAnswer('briefing', agentLoopPayload(), agentLoopPayload()['input'], 300, agentLoopBudget(), microtime(true));

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && ! isset($params['tool_choice']));
});

it('records no step when the forced answer itself throws', function (): void {
    [$loop] = agentLoopWith([new RuntimeException('gone')]);
    $budget = agentLoopBudget();

    expect(fn () => $loop->forceAnswer('briefing', agentLoopPayload(), agentLoopPayload()['input'], 300, $budget, microtime(true)))
        ->toThrow(UnavailableException::class);

    expect($budget->steps())->toBe(0);
});

// ── failure mapping and the config breaker ────────────────────────────

it('maps an upstream failure through the Azure failure taxonomy', function (): void {
    [$loop] = agentLoopWith([new ErrorException(['message' => 'slow down', 'type' => 'rate_limit_exceeded'], new Psr7Response(429))]);

    expect(fn () => $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true)))
        ->toThrow(TransientUpstreamException::class, 'Azure OpenAI call failed');
});

it('counts a config/auth failure toward the breaker and logs the failed call', function (): void {
    $log = Log::spy();

    [$loop, , $breaker] = agentLoopWith([new ErrorException(['message' => 'unauthorized', 'type' => 'invalid_api_key'], new Psr7Response(401))]);

    expect(fn () => $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true)))
        ->toThrow(UnavailableException::class);

    $breaker->shouldHaveReceived('recordFailure')->once();
    $breaker->shouldNotHaveReceived('recordSuccess');
    $log->shouldHaveReceived('warning')->with('narrator.ai.call', Mockery::on(
        fn (array $ctx): bool => $ctx['status'] === 'fail' && $ctx['kind'] === 'briefing',
    ));
});

it('leaves the breaker alone for a transient rate limit', function (): void {
    [$loop, , $breaker] = agentLoopWith([new ErrorException(['message' => 'slow down', 'type' => 'rate_limit_exceeded'], new Psr7Response(429))]);

    expect(fn () => $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true)))
        ->toThrow(TransientUpstreamException::class);

    $breaker->shouldNotHaveReceived('recordFailure');
});

it('trips the gateway budget pause on a budget refusal and throws it as its own type, leaving the breaker alone', function (): void {
    /** @var GatewayBudgetPause&MockInterface $pause */
    $pause = Mockery::mock(GatewayBudgetPause::class);
    $pause->shouldReceive('trip')->once()->andReturnFalse();
    $client = new ClientFake([gatewayBudgetRefusal()]);
    /** @var AzureOpenAIClient&MockInterface $azure */
    $azure = Mockery::mock(AzureOpenAIClient::class);
    $azure->shouldReceive('client')->andReturn($client);
    /** @var AzureConfigCircuitBreaker&MockInterface $breaker */
    $breaker = Mockery::mock(AzureConfigCircuitBreaker::class);
    $loop = agentLoop($azure, $breaker, new AzureCallThrottle(), $pause);

    expect(fn () => $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true)))
        ->toThrow(GatewayBudgetExceededException::class);

    $breaker->shouldNotHaveReceived('recordFailure');
});

it('records no second trip and sends no second alert while the pause is already tripped', function (): void {
    [$loop] = agentLoopWith([gatewayBudgetRefusal()]);

    expect(fn () => $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true)))
        ->toThrow(GatewayBudgetExceededException::class);
});

it('resets the breaker streak on a call that reached Azure', function (): void {
    [$loop, , $breaker] = agentLoopWith([fakeAzureResponse('{}')]);

    $loop->converse('briefing', agentLoopPayload(), null, agentLoopBudget(), microtime(true));

    $breaker->shouldHaveReceived('recordSuccess')->once();
});

// ── output-side content filter: 200 + incomplete + content_filter ─────

it('throws a ContentFilterException for an output-filtered 200 response', function (): void {
    [$loop] = agentLoopWith([fakeAzureResponse('', 'incomplete', 'content_filter')]);

    expect(fn () => $loop->converse('briefing_mascot_voice', agentLoopPayload(), null, agentLoopBudget(), microtime(true)))
        ->toThrow(ContentFilterException::class, 'output filtered by content management policy');
});

it('records the step for an output-filtered turn, which Azure processed and billed', function (): void {
    [$loop] = agentLoopWith([fakeAzureResponse('', 'incomplete', 'content_filter', 60, 15)]);
    $budget = agentLoopBudget();

    expect(fn () => $loop->converse('briefing_mascot_voice', agentLoopPayload(), null, $budget, microtime(true)))
        ->toThrow(ContentFilterException::class);

    expect($budget->steps())->toBe(1)
        ->and($budget->inputTokens())->toBe(60)
        ->and($budget->outputTokens())->toBe(15);
});

// ── the wall-clock deadline ───────────────────────────────────────────

/** A toolbox whose single read costs a whole Azure request timeout of wall clock. */
function agentLoopSlowToolbox(int $secondsPerStep = 90): AgentToolbox
{
    return new AgentToolbox([fakeAgentTool('get_thing', function () use ($secondsPerStep): array {
        Carbon::setTestNow(Carbon::now()->addSeconds($secondsPerStep));

        return ['value' => 1];
    })]);
}

it('runs every step it is allowed when no deadline bounds the wall clock', function (): void {
    Carbon::setTestNow('2026-09-09 06:00:00');
    $start = Carbon::now();

    [$loop, $client] = agentLoopWith([
        ...array_fill(0, 10, fakeAzureToolCallResponse([['name' => 'get_thing']])),
        fakeAzureResponse('{"headline":"finally"}'),
    ]);
    $budget = new AgentBudget(maxSteps: 10, maxTokens: 30_000);

    $loop->converse('run_insight', agentLoopPayload(), agentLoopSlowToolbox(), $budget, microtime(true));

    expect($budget->steps())->toBe(11)
        ->and((int) $start->diffInSeconds(Carbon::now()))->toBe(900);

    $client->assertSent(Responses::class, 11);
});

it('gives up before starting a step once the run passes its deadline', function (): void {
    $log = Log::spy();
    Carbon::setTestNow('2026-09-09 06:00:00');

    [$loop, $client] = agentLoopWith(array_fill(0, 10, fakeAzureToolCallResponse([['name' => 'get_thing']])));
    $budget = new AgentBudget(maxSteps: 10, maxTokens: 30_000, deadlineSeconds: 240);

    expect(fn () => $loop->converse('run_insight', agentLoopPayload(), agentLoopSlowToolbox(), $budget, microtime(true)))
        ->toThrow(UnavailableException::class, 'wall-clock deadline');

    expect($budget->steps())->toBe(3);

    $client->assertSent(Responses::class, 3);

    $log->shouldHaveReceived('warning')->with('narrator.ai.agent_deadline', Mockery::on(
        fn (array $ctx): bool => $ctx['kind'] === 'run_insight' && $ctx['steps'] === 3,
    ));
});

it('refuses the forced answer replay once the deadline has passed', function (): void {
    Carbon::setTestNow('2026-09-09 06:00:00');

    [$loop, $client] = agentLoopWith([fakeAzureResponse('{}')]);
    $budget = new AgentBudget(maxSteps: 10, maxTokens: 30_000, deadlineSeconds: 240);

    Carbon::setTestNow(Carbon::now()->addSeconds(241));

    expect(fn () => $loop->forceAnswer('run_insight', agentLoopPayload(), agentLoopPayload()['input'], 300, $budget, microtime(true)))
        ->toThrow(UnavailableException::class, 'wall-clock deadline');

    $client->assertNothingSent();
});

it('gives up when the wait for a throttle slot is what spends the deadline', function (): void {
    Carbon::setTestNow('2026-09-09 06:00:00');

    $client = new ClientFake([fakeAzureResponse('{}')]);
    /** @var AzureOpenAIClient&MockInterface $azure */
    $azure = Mockery::mock(AzureOpenAIClient::class);
    $azure->shouldReceive('client')->andReturn($client);
    /** @var AzureConfigCircuitBreaker&MockInterface $breaker */
    $breaker = Mockery::mock(AzureConfigCircuitBreaker::class);
    $breaker->shouldReceive('recordSuccess')->andReturnNull();
    /** @var AzureCallThrottle&MockInterface $throttle */
    $throttle = Mockery::mock(AzureCallThrottle::class);
    $throttle->shouldReceive('block')->once()->andReturnUsing(function (): void {
        Carbon::setTestNow(Carbon::now()->addSeconds(241));
    });
    $loop = agentLoop($azure, $breaker, $throttle);
    $budget = new AgentBudget(maxSteps: 10, maxTokens: 30_000, deadlineSeconds: 240);

    expect(fn () => $loop->converse('run_insight', agentLoopPayload(), null, $budget, microtime(true)))
        ->toThrow(UnavailableException::class, 'wall-clock deadline');

    $client->assertNothingSent();
});
