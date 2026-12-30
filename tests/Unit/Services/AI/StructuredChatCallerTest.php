<?php

declare(strict_types=1);

use App\Support\Config\AppConfig;
use OpenAI\Resources\Responses;
use OpenAI\Responses\Responses\CreateResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Models\User;
use App\Services\AI\CostCeilingLedger;
use App\Services\AI\GatewayBudgetPause;
use App\Exceptions\AI\RejectedOutputException;
use App\Exceptions\AI\TransientUpstreamException;
use App\Exceptions\AI\UnavailableException;
use App\Services\AI\Narrators\NarratorContinuity;
use App\Models\AI\TokenUsage;
use App\Services\AI\Agent\AgentLoop;
use App\Services\AI\Agent\AgentToolbox;
use App\Services\AI\LlmConfigCircuitBreaker;
use App\Services\AI\LlmClient;
use App\Services\Ops\MaintainerAlerter;
use App\Services\AI\ChatCallOptions;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\NarratedAnalysis;
use App\Services\AI\NarrationOrigin;
use App\Services\AI\StructuredChatCaller;
use App\Services\AI\Agent\AgentBudget;
use App\Actions\AI\RecordTokenUsageAction;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Testing\ClientFake;
use PHPUnit\Framework\Assert;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('llm.max_completion_tokens', 200);
});

/**
 * @param  array<string, int>|null  $usage  ['prompt_tokens' => …, 'completion_tokens' => …]
 */
function structuredCaller(string $content, ?array $usage = null, string $finishReason = 'stop'): StructuredChatCaller
{
    [$status, $reason] = $finishReason === 'length' ? ['incomplete', 'max_output_tokens'] : ['completed', null];
    $response = fakeLlmResponse($content, $status, $reason, $usage['prompt_tokens'] ?? 10, $usage['completion_tokens'] ?? 5);

    return fakeStructuredCaller(new ClientFake([$response]));
}

/**
 * @param  array<array-key, CreateResponse|Throwable|string>  $responses  queued ClientFake responses/throwables
 */
function callerWithResponses(array $responses): StructuredChatCaller
{
    return fakeStructuredCaller(new ClientFake($responses));
}

it('throws UnavailableException when structured output decodes to a non-object value', function (): void {
    structuredCaller('"just a string"')->call('kind', 'sys', [], 'schema', ['headline']);
})->throws(UnavailableException::class, 'structured output not an object');

it('throws UnavailableException when the model returns syntactically invalid JSON', function (): void {
    structuredCaller('{not valid json')->call('kind', 'sys', [], 'schema', ['headline']);
})->throws(UnavailableException::class, 'non-JSON');

it('throws UnavailableException when a required key is missing from the structured output', function (): void {
    structuredCaller(json_encode(['something_else' => 'x'], JSON_THROW_ON_ERROR))
        ->call('kind', 'sys', [], 'schema', ['headline']);
})->throws(UnavailableException::class, 'missing headline');

// A malformed answer is still a billed turn: metering sits upstream of the JSON
// decode, so the daily cost ceiling that reads this table sees the real spend.
it('records the turn it already paid for even when the response is malformed', function (): void {
    expect(fn () => structuredCaller('{not valid json')->call('kind', 'sys', [], 'schema', ['headline']))
        ->toThrow(UnavailableException::class);

    $row = nonNull(TokenUsage::query()->first());
    expect($row->prompt_tokens)->toBe(10)
        ->and($row->completion_tokens)->toBe(5)
        ->and($row->steps)->toBe(1);
});

it('returns the decoded payload when all required keys are present', function (): void {
    $payload = structuredCaller(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))
        ->call('kind', 'sys', [], 'schema', ['headline']);

    expect($payload)->toBe(['headline' => 'hi']);
});

// ── one emoji per answer ──

/**
 * @param  array<string, mixed>  $answer
 * @return array<string, mixed>
 */
function answerAfterEmojiCap(array $answer): array
{
    return structuredCaller(json_encode($answer, JSON_THROW_ON_ERROR))
        ->call('kind', 'sys', [], 'schema', array_keys($answer), propertySchema: ['claims' => ['type' => 'array']]);
}

it('keeps a single emoji in the body untouched', function (): void {
    $answer = ['title' => 'new pr', 'body' => 'a **sub-25** 5k 🔥 and “quiet” — café pace.'];

    expect(answerAfterEmojiCap($answer))->toBe($answer);
});

it('keeps only the first emoji when the title and the body each carry one', function (): void {
    $payload = answerAfterEmojiCap(['title' => 'new pr 🔥', 'body' => '**sub-25** on the 5k ✨.']);

    expect($payload)->toBe(['title' => 'new pr 🔥', 'body' => '**sub-25** on the 5k.']);
});

it('keeps the first emoji of a field and drops the rest of that field', function (): void {
    $payload = answerAfterEmojiCap(['body' => '🔥 solid 🛌 week ✨']);

    expect($payload['body'])->toBe('🔥 solid week');
});

it('keeps a whole emoji with its variation selector', function (): void {
    $answer = ['body' => "done \u{2714}\u{FE0F} today"];

    expect(answerAfterEmojiCap($answer))->toBe($answer);
});

it('counts a multi-codepoint emoji as one, kept or removed whole', function (string $emoji): void {
    $kept = answerAfterEmojiCap(['title' => "{$emoji} first", 'body' => 'then ✨ second']);
    $removed = answerAfterEmojiCap(['title' => 'then ✨ first', 'body' => "team {$emoji} ready"]);

    expect($kept)->toBe(['title' => "{$emoji} first", 'body' => 'then second'])
        ->and($removed)->toBe(['title' => 'then ✨ first', 'body' => 'team ready']);
})->with([
    'ZWJ family' => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"],
    'flag' => ["\u{1F1EE}\u{1F1E9}"],
    'keycap' => ["1\u{FE0F}\u{20E3}"],
    'skin tone' => ["\u{1F44D}\u{1F3FD}"],
    'variation selector' => ["\u{1F6CC}\u{FE0F}"],
]);

it('walks nested arrays in decoded order', function (): void {
    $payload = answerAfterEmojiCap([
        'claims' => [
            ['text' => 'steady week'],
            ['text' => 'long run 🔥 done 🔥', 'weight' => 3, 'flag' => true, 'note' => null],
            ['text' => 'recovery ✨'],
        ],
        'body' => 'closing 🛌',
    ]);

    expect($payload)->toBe([
        'claims' => [
            ['text' => 'steady week'],
            ['text' => 'long run 🔥 done', 'weight' => 3, 'flag' => true, 'note' => null],
            ['text' => 'recovery'],
        ],
        'body' => 'closing',
    ]);
});

it('still removes a dangling selector or keycap mark when there is no emoji', function (): void {
    expect(answerAfterEmojiCap(['body' => "a\u{FE0F}b\u{20E3}c"])['body'])->toBe('abc');
});

it('tidies the spacing around each emoji it removes', function (string $before, string $after): void {
    $payload = answerAfterEmojiCap(['title' => 'pr 🔥', 'body' => $before]);

    expect($payload)->toBe(['title' => 'pr 🔥', 'body' => $after]);
})->with([
    'mid sentence' => ['solid 🔥 week', 'solid week'],
    'before punctuation' => ['solid week 🔥.', 'solid week.'],
    'at the start' => ['🔥 solid week', 'solid week'],
    'at the end' => ['solid week 🔥', 'solid week'],
    'glued to a word' => ['solid🔥week', 'solidweek'],
    'two in a row' => ['solid 🔥🔥 week', 'solid week'],
    'two apart' => ['solid 🔥 week 🔥 ok', 'solid week ok'],
    'before a newline' => ["solid 🔥\nweek", "solid\nweek"],
    'at a line start' => ["solid\n🔥 week", "solid\nweek"],
    'only an emoji' => ['🔥', ''],
    'ZWJ sequence' => ['team 👨‍👩‍👧 ready', 'team ready'],
    'skin tone' => ['nice 👍🏽 one', 'nice one'],
    'flag' => ['race in 🇮🇩 today', 'race in today'],
    'keycap' => ['top 1️⃣ spot', 'top spot'],
    'dingbat' => ['done ✔️ today', 'done today'],
    'dangling selector' => ["a\u{FE0F}b", 'ab'],
]);

it('tidies the spacing when the kept emoji is followed by a removed one', function (): void {
    expect(answerAfterEmojiCap(['body' => 'solid 🔥 🔥 week'])['body'])->toBe('solid 🔥 week')
        ->and(answerAfterEmojiCap(['body' => 'solid 🔥 🔥.'])['body'])->toBe('solid 🔥.');
});

it('leaves text without emoji exactly as it came', function (string $text): void {
    expect(answerAfterEmojiCap(['body' => $text])['body'])->toBe($text);
})->with([
    'bold and punctuation' => ['**5:10/km** held, then  a fade (km 7–9); ok?'],
    'accents and quotes' => ['Café “crème” – naïve, señor’s déjà vu — fin'],
    'digits and symbols' => ['1 # * 2026 © ™ → 5% ≈ 10 km'],
    'newlines and double spaces' => ["line one\n\nline  two"],
    'cyrillic' => ['Бег по утрам'],
    'japanese' => ['朝のランニング、5キロ'],
    'devanagari with joiner' => ["क्\u{200D}ष दौड़"],
    'arabic with joiner' => ["می\u{200C}خواهم دویدن"],
]);

it('hands the validator the answer with the extra emoji already removed', function (): void {
    $seen = [];
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'fast 🔥 and ✨'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(
        validator: function (array $answer) use (&$seen): ?string {
            $seen[] = $answer['headline'];

            return null;
        },
    ));

    expect($seen)->toBe(['fast 🔥 and']);
});

// ── propertySchema: array-typed required keys (e.g. RunInsightNarrator's claims list) ──

it('accepts an array value for a required key overridden to type array', function (): void {
    $payload = structuredCaller(json_encode(['claims' => [['anchor' => 'metric:x']]], JSON_THROW_ON_ERROR))
        ->call('kind', 'sys', [], 'schema', ['claims'], propertySchema: ['claims' => ['type' => 'array']]);

    expect($payload)->toBe(['claims' => [['anchor' => 'metric:x']]]);
});

it('throws when a key overridden to type array comes back as a string instead', function (): void {
    structuredCaller(json_encode(['claims' => 'not an array'], JSON_THROW_ON_ERROR))
        ->call('kind', 'sys', [], 'schema', ['claims'], propertySchema: ['claims' => ['type' => 'array']]);
})->throws(UnavailableException::class, 'missing claims');

it('sends the array-typed schema override in the request, defaulting every other key to string', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['claims' => [], 'headline' => 'hi'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)->call(
        'kind',
        'sys',
        [],
        'schema',
        ['claims', 'headline'],
        propertySchema: ['claims' => ['type' => 'array', 'items' => ['type' => 'object']]],
    );

    $client->assertSent(Responses::class, function (string $method, array $params): bool {
        $properties = $params['text']['format']['schema']['properties'];

        return $method === 'create'
            && $properties['claims']['type'] === 'array'
            && $properties['headline'] === ['type' => 'string'];
    });
});

it('sends the narrator-tuned temperature in every request', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(temperature: 0.42));

    $client->assertSent(
        Responses::class,
        fn (string $method, array $params): bool => $method === 'create' && $params['temperature'] === 0.42,
    );
});

it('sends the default temperature when a narrator names none', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline']);

    $client->assertSent(
        Responses::class,
        fn (string $method, array $params): bool => $method === 'create' && $params['temperature'] === 0.8,
    );
});

it('omits temperature entirely for a kind that opts out', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(temperature: null));

    $client->assertSent(
        Responses::class,
        fn (string $method, array $params): bool => $method === 'create' && ! array_key_exists('temperature', $params),
    );
});

it('records a token-usage row on successful call', function (): void {
    structuredCaller(
        json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR),
        ['prompt_tokens' => 120, 'completion_tokens' => 45, 'total_tokens' => 165],
    )->call('briefing', 'sys', [], 'schema', ['headline']);

    $row = nonNull(TokenUsage::query()->first());
    expect($row->kind)->toBe('briefing')
        ->and($row->prompt_tokens)->toBe(120)
        ->and($row->completion_tokens)->toBe(45)
        ->and($row->total_tokens)->toBe(165)
        ->and($row->model)->toBe('gpt-test')
        ->and($row->truncated)->toBeFalse()
        ->and($row->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and($row->user_id)->toBeNull();
});

it('records user_id when passed by the narrator', function (): void {
    // ai_token_usages.user_id has no FK constraint, so a literal id proves the
    // same pass-through behavior without persisting a User row.
    structuredCaller(
        json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR),
        ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    )->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(userId: 42));

    expect(nonNull(TokenUsage::query()->first())->user_id)->toBe(42);
});

it('flags truncated=true when the response stays length-truncated after the single retry', function (): void {
    $log = Log::spy();

    $truncated = fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR), 'incomplete', 'max_output_tokens', 80, 200);

    // Both the initial call and the bumped-token retry come back truncated, so
    // the recorded usage row carries truncated=true for the final response.
    callerWithResponses([$truncated, $truncated])
        ->call('briefing', 'sys', [], 'schema', ['headline']);

    $row = nonNull(TokenUsage::query()->first());
    expect($row->truncated)->toBeTrue();
    $log->shouldHaveReceived('warning')->with('narrator.ai.truncated', Mockery::any());
    $log->shouldHaveReceived('warning')->with('narrator.ai.truncated_retry', Mockery::any());
});

it('records the completed turns when the run dies part-way through the tool loop', function (): void {
    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']], 40, 10),
        new RuntimeException('upstream blew up on turn two'),
    ]);

    $caller = fakeStructuredCaller($client);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);

    expect(fn () => $caller->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(toolbox: $toolbox)))
        ->toThrow(UnavailableException::class);

    // Turn one was answered and billed before turn two failed, so it must reach
    // the table the daily cost ceiling reads.
    $row = nonNull(TokenUsage::query()->first());
    expect($row->prompt_tokens)->toBe(40)
        ->and($row->completion_tokens)->toBe(10)
        ->and($row->steps)->toBe(1);
});

it('records the cached and reasoning breakdown summed across the run', function (): void {
    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']], 100, 20, cachedTokens: 60, reasoningTokens: 12),
        fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR), 'completed', null, 150, 30, 90, 8),
    ]);

    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);
    fakeStructuredCaller($client)
        ->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(toolbox: $toolbox));

    $row = nonNull(TokenUsage::query()->first());
    expect($row->cached_tokens)->toBe(150)
        ->and($row->reasoning_tokens)->toBe(20)
        ->and($row->steps)->toBe(2);
});

it('meters the call against the origin the entry point declared, not the narrator', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR), 'completed', null, 10, 5)]);

    /** @var LlmClient&MockInterface $llm */
    $llm = Mockery::mock(LlmClient::class);
    $llm->shouldReceive('deploymentFor')->andReturn('gpt-test');
    $llm->shouldReceive('client')->andReturn($client);

    app(NarrationOrigin::class)->set(AnalysisOrigin::Recovery);

    new StructuredChatCaller($llm, app(RecordTokenUsageAction::class), app(AgentLoop::class, ['llm' => $llm]), app(NarrationOrigin::class), app(NarratedAnalysis::class))
        ->call('briefing', 'sys', [], 'schema', ['headline']);

    expect(nonNull(TokenUsage::query()->first())->origin)->toBe(AnalysisOrigin::Recovery);
});

it('records trend_read analytics with the initiating ingest or recovery origin', function (AnalysisOrigin $origin): void {
    app(NarrationOrigin::class)->set($origin);

    structuredCaller(
        json_encode(['reading' => 'load', 'title' => 'A steady week', 'description' => 'The load held steady.'], JSON_THROW_ON_ERROR),
        ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    )->call(
        'trend_read',
        'sys',
        [],
        'schema',
        ['reading', 'title', 'description'],
        options: new ChatCallOptions(userId: 42),
    );

    $row = TokenUsage::query()->sole();
    expect($row->kind)->toBe('trend_read')
        ->and($row->origin)->toBe($origin)
        ->and($row->user_id)->toBe(42);
})->with([
    'ingest' => AnalysisOrigin::Ingest,
    'recovery' => AnalysisOrigin::Recovery,
]);

it('meters an undeclared entry point as unattributed rather than guessing', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR), 'completed', null, 10, 5)]);

    /** @var LlmClient&MockInterface $llm */
    $llm = Mockery::mock(LlmClient::class);
    $llm->shouldReceive('deploymentFor')->andReturn('gpt-test');
    $llm->shouldReceive('client')->andReturn($client);

    new StructuredChatCaller($llm, app(RecordTokenUsageAction::class), app(AgentLoop::class, ['llm' => $llm]), app(NarrationOrigin::class), app(NarratedAnalysis::class))
        ->call('briefing', 'sys', [], 'schema', ['headline']);

    expect(nonNull(TokenUsage::query()->first())->origin)->toBe(AnalysisOrigin::Unknown);
});

it('does not record usage when LLM call fails', function (): void {
    /** @var LlmClient&MockInterface $llm */
    $llm = Mockery::mock(LlmClient::class);
    $llm->shouldReceive('deploymentFor')->andReturn('gpt-test');
    $llm->shouldReceive('client')->andThrow(new RuntimeException('network down'));

    $caller = new StructuredChatCaller($llm, app(RecordTokenUsageAction::class), app(AgentLoop::class, ['llm' => $llm]), app(NarrationOrigin::class), app(NarratedAnalysis::class));

    expect(fn () => $caller->call('briefing', 'sys', [], 'schema', ['headline']))
        ->toThrow(UnavailableException::class);

    expect(TokenUsage::query()->count())->toBe(0);
});

it('routes the per-kind client and records the resolved deployment', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR), 'completed', null, 10, 5)]);

    /** @var LlmClient&MockInterface $llm */
    $llm = Mockery::mock(LlmClient::class);
    // The kind routes through deploymentFor(): its resolved value is the request
    // body's `model` and the recorded usage row. The v1 client itself is the same
    // for every kind (deployment lives in the body, not the URL).
    $llm->shouldReceive('deploymentFor')->with('briefing')->andReturn('gpt-4o-briefing');
    $llm->shouldReceive('client')->andReturn($client);

    new StructuredChatCaller($llm, app(RecordTokenUsageAction::class), app(AgentLoop::class, ['llm' => $llm]), app(NarrationOrigin::class), app(NarratedAnalysis::class))
        ->call('briefing', 'sys', [], 'schema', ['headline']);

    expect(nonNull(TokenUsage::query()->first())->model)->toBe('gpt-4o-briefing');
});

it('RecordTokenUsageAction logs a warning when the DB insert throws', function (): void {
    $log = Log::spy();

    $usage = new AgentBudget(8, 30_000);
    $usage->recordStep(10, 5, 15, costUsd: 0.001);

    app(RecordTokenUsageAction::class)('briefing', $usage, str_repeat('m', 129));

    $log->shouldHaveReceived('warning')
        ->once()
        ->with('token_usage.record_failed', Mockery::on(fn (array $ctx) => $ctx['kind'] === 'briefing'));
});

it('RecordTokenUsageAction alerts the maintainer once when the DB insert throws, without propagating', function (): void {
    $log = Log::spy();

    $oversizedModel = str_repeat('m', 129);

    /** @var MaintainerAlerter&MockInterface $alerter */
    $alerter = Mockery::mock(MaintainerAlerter::class);
    app()->instance(MaintainerAlerter::class, $alerter);

    $alerter->shouldReceive('meteringFailed')
        ->once()
        ->with(QueryException::class, 42, 'briefing', $oversizedModel);

    $usage = new AgentBudget(8, 30_000);
    $usage->recordStep(10, 5, 15, costUsd: 0.001);

    expect(fn () => app(RecordTokenUsageAction::class)('briefing', $usage, $oversizedModel, userId: 42))
        ->not->toThrow(Throwable::class);

    $log->shouldHaveReceived('warning')->once()->with('token_usage.record_failed', Mockery::any());
});

it('RecordTokenUsageAction stores the gateway-reported cost summed over the run, without alerting', function (): void {
    /** @var MaintainerAlerter&MockInterface $alerter */
    $alerter = Mockery::mock(MaintainerAlerter::class);
    app()->instance(MaintainerAlerter::class, $alerter);
    $alerter->shouldNotReceive('meteringFailed');

    $usage = new AgentBudget(8, 30_000);
    $usage->recordStep(10, 5, 15, costUsd: 0.00002925);
    $usage->recordStep(10, 5, 15, costUsd: 0.0012);

    app(RecordTokenUsageAction::class)('briefing', $usage, 'smart', userId: 42);

    expect(nonNull(TokenUsage::query()->first())->cost_usd)->toEqualWithDelta(0.00122925, 1e-8);
});

it('RecordTokenUsageAction writes the row but alerts when a step reported no cost', function (): void {
    $log = Log::spy();
    /** @var MaintainerAlerter&MockInterface $alerter */
    $alerter = Mockery::mock(MaintainerAlerter::class);
    app()->instance(MaintainerAlerter::class, $alerter);
    $alerter->shouldReceive('meteringFailed')
        ->once()
        ->with('no x-litellm-response-cost header', 42, 'briefing', 'smart');

    $usage = new AgentBudget(8, 30_000);
    $usage->recordStep(10, 5, 15, costUsd: 0.001);
    $usage->recordStep(10, 5, 15);

    app(RecordTokenUsageAction::class)('briefing', $usage, 'smart', userId: 42);

    expect(nonNull(TokenUsage::query()->first())->cost_usd)->toEqualWithDelta(0.001, 1e-8);
    $log->shouldHaveReceived('warning')->once()->with('token_usage.cost_unreported', [
        'kind' => 'briefing',
        'model' => 'smart',
        'unpriced_steps' => 1,
    ]);
});

// ── transient vs terminal LLM-failure classification ────────────

function retryAfterOfTransientUpstream(Closure $call): ?int
{
    try {
        $call();
    } catch (TransientUpstreamException $e) {
        return $e->retryAfterSeconds;
    }

    Assert::fail('Expected a TransientUpstreamException.');
}

it('maps a 429 rate-limit into a retryable TransientUpstreamException carrying Retry-After', function (): void {
    $response = new Psr7Response(429, ['Retry-After' => '17']);

    expect(retryAfterOfTransientUpstream(fn () => callerWithResponses([new RateLimitException($response)])
        ->call('briefing', 'sys', [], 'schema', ['headline'])))->toBe(17);

    expect(TokenUsage::query()->count())->toBe(0);
});

it('keeps a schema/JSON failure terminal even though the HTTP call succeeded', function (): void {
    expect(fn () => callerWithResponses([fakeLlmResponse('{not json')])
        ->call('briefing', 'sys', [], 'schema', ['headline']))
        ->toThrow(UnavailableException::class, 'non-JSON');
});

// ── config/auth failures feed the LLM config circuit breaker ──

/** @return array{state: string, failures: int, opened_at: string|null} */
function configBreakerSnapshot(): array
{
    return new LlmConfigCircuitBreaker(new AppConfig())->snapshot();
}

it('counts a 401 auth failure toward the config circuit breaker', function (): void {
    $error = new ErrorException(['message' => 'unauthorized', 'type' => 'invalid_api_key'], new Psr7Response(401));

    expect(fn () => callerWithResponses([$error])->call('briefing', 'sys', [], 'schema', ['headline']))
        ->toThrow(UnavailableException::class);

    expect(configBreakerSnapshot())
        ->toMatchArray(['state' => LlmConfigCircuitBreaker::STATE_CLOSED, 'failures' => 1]);
});

it('trips the config breaker open after three consecutive auth failures', function (): void {
    $error = fn (): ErrorException => new ErrorException(['message' => 'unauthorized', 'type' => 'invalid_api_key'], new Psr7Response(401));

    for ($i = 0; $i < 3; $i++) {
        expect(fn () => callerWithResponses([$error()])->call('briefing', 'sys', [], 'schema', ['headline']))
            ->toThrow(UnavailableException::class);
    }

    expect(configBreakerSnapshot()['state'])->toBe(LlmConfigCircuitBreaker::STATE_OPEN);
});

it('does not count a 429 rate-limit toward the config breaker', function (): void {
    expect(fn () => callerWithResponses([new RateLimitException(new Psr7Response(429))])
        ->call('briefing', 'sys', [], 'schema', ['headline']))
        ->toThrow(TransientUpstreamException::class);

    expect(configBreakerSnapshot())
        ->toMatchArray(['state' => LlmConfigCircuitBreaker::STATE_CLOSED, 'failures' => 0]);
});

it('resets the config-breaker streak on a successful call', function (): void {
    // Two auth failures build a streak, then a healthy call clears it.
    $error = fn (): ErrorException => new ErrorException(['message' => 'unauthorized', 'type' => 'invalid_api_key'], new Psr7Response(401));
    for ($i = 0; $i < 2; $i++) {
        expect(fn () => callerWithResponses([$error()])->call('briefing', 'sys', [], 'schema', ['headline']))
            ->toThrow(UnavailableException::class);
    }
    expect(configBreakerSnapshot()['failures'])->toBe(2);

    structuredCaller(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))
        ->call('briefing', 'sys', [], 'schema', ['headline']);

    expect(configBreakerSnapshot()['failures'])->toBe(0);
});

// ── single higher-token retry on truncation ───────────────────────

it('retries once at a higher token cap when the first response is truncated', function (): void {
    $log = Log::spy();

    // First response truncated, second (retry) is complete and valid.
    $caller = callerWithResponses([
        fakeLlmResponse(json_encode(['headline' => 'partial'], JSON_THROW_ON_ERROR), 'incomplete', 'max_output_tokens'),
        fakeLlmResponse(json_encode(['headline' => 'complete'], JSON_THROW_ON_ERROR)),
    ]);

    $payload = $caller->call('briefing', 'sys', [], 'schema', ['headline'], new ChatCallOptions(maxTokens: 200));

    expect($payload)->toBe(['headline' => 'complete']);
    $log->shouldHaveReceived('warning')
        ->once()
        ->with('narrator.ai.truncated_retry', Mockery::on(
            fn (array $ctx): bool => $ctx['max_output_tokens'] === 200 && $ctx['retry_max_output_tokens'] === 300,
        ));
});

it('retries truncation at most once and surfaces the still-truncated second response', function (): void {
    // Both responses truncated: caller must not loop, it accepts the 2nd as-is.
    $caller = callerWithResponses([
        fakeLlmResponse(json_encode(['headline' => 'one'], JSON_THROW_ON_ERROR), 'incomplete', 'max_output_tokens'),
        fakeLlmResponse(json_encode(['headline' => 'two'], JSON_THROW_ON_ERROR), 'incomplete', 'max_output_tokens'),
    ]);

    $payload = $caller->call('briefing', 'sys', [], 'schema', ['headline'], new ChatCallOptions(maxTokens: 200));

    // Only two responses were queued; a third call would throw "No fake responses left".
    expect($payload)->toBe(['headline' => 'two']);
});

it('records the truncated first turn when the higher-cap retry itself blows up', function (): void {
    $caller = callerWithResponses([
        fakeLlmResponse(json_encode(['headline' => 'partial'], JSON_THROW_ON_ERROR), 'incomplete', 'max_output_tokens', 80, 200),
        new RuntimeException('upstream blew up on the retry'),
    ]);

    expect(fn () => $caller->call('briefing', 'sys', [], 'schema', ['headline'], new ChatCallOptions(maxTokens: 200)))
        ->toThrow(UnavailableException::class);

    $row = nonNull(TokenUsage::query()->first());
    expect($row->prompt_tokens)->toBe(80)
        ->and($row->completion_tokens)->toBe(200)
        ->and($row->steps)->toBe(1);
});

// ── content-filter: distinct terminal type + continuity-strip retry ───

function contentFilterError(): ErrorException
{
    return new ErrorException(
        ['message' => 'blocked', 'type' => 'invalid_request_error', 'code' => 'content_filter'],
        new Psr7Response(400),
    );
}

it('maps a content_filter ErrorException into a terminal ContentFilterException', function (): void {
    // No continuity keys in context, so there is nothing to strip and it propagates.
    expect(fn () => callerWithResponses([contentFilterError()])
        ->call('briefing_mascot_voice', 'sys', ['name' => 'Nuki'], 'schema', ['speech']))
        ->toThrow(ContentFilterException::class, 'LLM call failed');

    expect(TokenUsage::query()->count())->toBe(0);
});

it('strips continuity context and retries once when the first attempt content-filters', function (): void {
    $log = Log::spy();

    $client = new ClientFake([
        contentFilterError(),
        fakeLlmResponse(json_encode(['speech' => 'clean'], JSON_THROW_ON_ERROR)),
    ]);

    $payload = fakeStructuredCaller($client)->call(
        'briefing_mascot_voice',
        'sys',
        ['name' => 'Nuki', 'prev_narrative' => 'poison', 'prev_opener' => 'poison', 'recent_openers' => ['poison']],
        'TemariBriefingMascotVoice',
        ['speech'],
    );

    expect($payload)->toBe(['speech' => 'clean']);

    // The retry request must have dropped the continuity keys from the user JSON.
    $client->assertSent(Responses::class, function (string $method, array $params): bool {
        $userMessage = $params['input'][1]['content'];

        return $method === 'create'
            && ! str_contains($userMessage, 'prev_narrative')
            && ! str_contains($userMessage, 'recent_openers')
            && str_contains($userMessage, 'Nuki');
    });

    $log->shouldHaveReceived('info')->with('narrator.ai.content_filter_retry', Mockery::on(
        fn (array $ctx): bool => $ctx['kind'] === 'briefing_mascot_voice'
            && $ctx['stripped_keys'] === NarratorContinuity::CONTEXT_KEYS,
    ));
});

it('propagates ContentFilterException when the continuity-stripped retry still content-filters', function (): void {
    $client = new ClientFake([contentFilterError(), contentFilterError()]);

    expect(fn () => fakeStructuredCaller($client)->call(
        'briefing_mascot_voice',
        'sys',
        ['prev_narrative' => 'poison', 'prev_opener' => 'poison', 'recent_openers' => ['poison']],
        'schema',
        ['speech'],
    ))->toThrow(ContentFilterException::class);
});

// ── output-side content filter: 200 incomplete/content_filter parity ──

function outputFilteredResponse(): CreateResponse
{
    return fakeLlmResponse('', 'incomplete', 'content_filter');
}

it('maps an output-filtered 200 response into a terminal ContentFilterException', function (): void {
    // No continuity keys to strip, so the mapped exception propagates.
    expect(fn () => callerWithResponses([outputFilteredResponse()])
        ->call('briefing_mascot_voice', 'sys', ['name' => 'Nuki'], 'schema', ['speech']))
        ->toThrow(ContentFilterException::class, 'output filtered');

    $row = nonNull(TokenUsage::query()->first());
    expect($row->prompt_tokens)->toBe(10)
        ->and($row->completion_tokens)->toBe(5)
        ->and($row->steps)->toBe(1);
});

it('strips continuity and retries when the first response is output-filtered', function (): void {
    $log = Log::spy();

    $payload = callerWithResponses([
        outputFilteredResponse(),
        fakeLlmResponse(json_encode(['speech' => 'clean'], JSON_THROW_ON_ERROR)),
    ])->call(
        'briefing_mascot_voice',
        'sys',
        ['name' => 'Nuki', 'prev_narrative' => 'poison', 'prev_opener' => 'poison', 'recent_openers' => ['poison']],
        'TemariBriefingMascotVoice',
        ['speech'],
    );

    expect($payload)->toBe(['speech' => 'clean']);

    $log->shouldHaveReceived('info')->with('narrator.ai.content_filter_retry', Mockery::on(
        fn (array $ctx): bool => $ctx['stripped_keys'] === NarratorContinuity::CONTEXT_KEYS,
    ));
});

it('meters both the filtered turn and the strip-retry that followed it', function (): void {
    callerWithResponses([
        outputFilteredResponse(),
        fakeLlmResponse(json_encode(['speech' => 'clean'], JSON_THROW_ON_ERROR)),
    ])->call(
        'briefing_mascot_voice',
        'sys',
        ['prev_narrative' => 'poison', 'prev_opener' => 'poison', 'recent_openers' => ['poison']],
        'schema',
        ['speech'],
    );

    $row = nonNull(TokenUsage::query()->first());
    expect($row->prompt_tokens)->toBe(20)
        ->and($row->completion_tokens)->toBe(10)
        ->and($row->steps)->toBe(2);
});

it('propagates ContentFilterException when the output-filtered retry is still filtered', function (): void {
    // Both responses output-filtered: reaches the job so it can degrade to rule-based.
    expect(fn () => callerWithResponses([outputFilteredResponse(), outputFilteredResponse()])
        ->call('briefing_mascot_voice', 'sys', ['prev_narrative' => 'poison', 'prev_opener' => 'poison', 'recent_openers' => ['poison']], 'schema', ['speech']))
        ->toThrow(ContentFilterException::class);
});

it('does not retry truncation once the bumped cap would hit the ceiling', function (): void {
    $log = Log::spy();

    // maxTokens already at the ceiling: 1.5x cannot exceed it, so no retry fires.
    $caller = callerWithResponses([
        fakeLlmResponse(json_encode(['headline' => 'capped'], JSON_THROW_ON_ERROR), 'incomplete', 'max_output_tokens'),
    ]);

    $payload = $caller->call('briefing', 'sys', [], 'schema', ['headline'], new ChatCallOptions(maxTokens: 4000));

    expect($payload)->toBe(['headline' => 'capped']);
    $log->shouldNotHaveReceived('warning', ['narrator.ai.truncated_retry', Mockery::any()]);
});

// ── agent loop: tools, and the per-block ceiling on them ──────────────

it('runs a tool the model asks for and feeds the reading back before it answers', function (): void {
    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']]),
        fakeLlmResponse(json_encode(['headline' => 'read it'], JSON_THROW_ON_ERROR)),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 42])]);

    $payload = fakeStructuredCaller($client)
        ->call('run_insight', 'sys', [], 'schema', ['headline'], new ChatCallOptions(toolbox: $toolbox));

    expect($payload)->toBe(['headline' => 'read it']);

    // The answering request replays the call and its output as conversation.
    $client->assertSent(Responses::class, function (string $method, array $params): bool {
        $last = end($params['input']);

        return $method === 'create'
            && ($last['type'] ?? null) === 'function_call_output'
            && $last['output'] === '{"value":42}';
    });
});

it('offers the toolbox as tool declarations on the first turn', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => [])]);

    fakeStructuredCaller($client)
        ->call('run_insight', 'sys', [], 'schema', ['headline'], new ChatCallOptions(toolbox: $toolbox));

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && $params['tools'][0]['name'] === 'get_thing'
        && $params['tool_choice'] === 'auto');
});

it('sends no tools at all for a narrator that has none', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline']);

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && ! isset($params['tools'])
        && ! isset($params['tool_choice']));
});

it('sums token usage across every step of an agent run into one metering row', function (): void {
    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']], inputTokens: 100, outputTokens: 10),
        fakeLlmResponse(json_encode(['headline' => 'done'], JSON_THROW_ON_ERROR), inputTokens: 200, outputTokens: 20),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);

    fakeStructuredCaller($client)
        ->call('run_insight', 'sys', [], 'schema', ['headline'], new ChatCallOptions(toolbox: $toolbox));

    $row = nonNull(TokenUsage::query()->first());
    expect($row->prompt_tokens)->toBe(300)
        ->and($row->completion_tokens)->toBe(30)
        ->and($row->total_tokens)->toBe(330)
        ->and($row->kind)->toBe('run_insight');
});

it('stops offering tools at the step ceiling and still returns narration', function (): void {
    $log = Log::spy();
    config()->set('ai.agent.max_steps', 2);

    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']]),
        fakeLlmToolCallResponse([['name' => 'get_thing']]),
        fakeLlmResponse(json_encode(['headline' => 'capped but written'], JSON_THROW_ON_ERROR)),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);

    $payload = fakeStructuredCaller($client)
        ->call('run_insight', 'sys', [], 'schema', ['headline'], new ChatCallOptions(toolbox: $toolbox));

    expect($payload)->toBe(['headline' => 'capped but written'])
        ->and(nonNull(TokenUsage::query()->first())->total_tokens)->toBe(45);

    $client->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
        && $params['tool_choice'] === 'none');

    $log->shouldHaveReceived('warning')->with('narrator.ai.agent_capped', Mockery::on(
        fn (array $ctx): bool => $ctx['reason'] === 'max_steps' && $ctx['kind'] === 'run_insight',
    ));
});

it('lets a narrator tighten the step ceiling below the global default', function (): void {
    $log = Log::spy();
    config()->set('ai.agent.max_steps', 8);

    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']]),
        fakeLlmToolCallResponse([['name' => 'get_thing']]),
        fakeLlmResponse(json_encode(['headline' => 'capped early'], JSON_THROW_ON_ERROR)),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);

    $payload = fakeStructuredCaller($client)->call(
        'weekly_recap',
        'sys',
        [],
        'schema',
        ['headline'],
        new ChatCallOptions(toolbox: $toolbox, maxSteps: 2),
    );

    expect($payload)->toBe(['headline' => 'capped early']);

    $log->shouldHaveReceived('warning')->with('narrator.ai.agent_capped', Mockery::on(
        fn (array $ctx): bool => $ctx['reason'] === 'max_steps' && $ctx['steps'] === 2,
    ));
});

it('stops offering tools at the token ceiling and still returns narration', function (): void {
    $log = Log::spy();
    config()->set('ai.agent.max_tokens', 50);

    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing']], inputTokens: 100, outputTokens: 10),
        fakeLlmResponse(json_encode(['headline' => 'capped'], JSON_THROW_ON_ERROR)),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => ['value' => 1])]);

    $payload = fakeStructuredCaller($client)
        ->call('run_insight', 'sys', [], 'schema', ['headline'], new ChatCallOptions(toolbox: $toolbox));

    expect($payload)->toBe(['headline' => 'capped']);
    $log->shouldHaveReceived('warning')->with('narrator.ai.agent_capped', Mockery::on(
        fn (array $ctx): bool => $ctx['reason'] === 'max_tokens',
    ));
});

it('keeps the budget across a content-filter retry so the strip cannot double the spend', function (): void {
    config()->set('ai.agent.max_steps', 8);

    $client = new ClientFake([
        contentFilterError(),
        fakeLlmResponse(json_encode(['speech' => 'clean'], JSON_THROW_ON_ERROR), inputTokens: 70, outputTokens: 30),
    ]);
    $toolbox = new AgentToolbox([fakeAgentTool('get_thing', fn (): array => [])]);

    $payload = fakeStructuredCaller($client)->call(
        'briefing_mascot_voice',
        'sys',
        ['prev_narrative' => 'poison', 'prev_opener' => 'poison', 'recent_openers' => ['poison']],
        'schema',
        ['speech'],
        new ChatCallOptions(toolbox: $toolbox),
    );

    expect($payload)->toBe(['speech' => 'clean'])
        ->and(nonNull(TokenUsage::query()->first())->total_tokens)->toBe(100);
});

// ── Prompt cache key ─────────────────────────────────────────────────

// The cacheable prefix is the persona plus the narrator's own prompt and tool
// schemas -- identical for every user who calls that narrator. Keying per user
// would shard one shared prefix across the whole user base.
it('keys the prompt cache on the narrator, not the caller', function (): void {
    $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);

    fakeStructuredCaller($client)
        ->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(userId: 42));

    $client->assertSent(
        Responses::class,
        fn (string $method, array $params): bool => $params['prompt_cache_key'] === 'briefing',
    );
});

it('sends the same cache key for two different users of one narrator', function (): void {
    $keys = [];
    foreach ([7, 99] as $userId) {
        $client = new ClientFake([fakeLlmResponse(json_encode(['headline' => 'hi'], JSON_THROW_ON_ERROR))]);
        fakeStructuredCaller($client)
            ->call('briefing_mascot_voice', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(userId: $userId));
        $client->assertSent(Responses::class, function (string $method, array $params) use (&$keys): bool {
            $keys[] = $params['prompt_cache_key'];

            return true;
        });
    }

    expect($keys)->toBe(['briefing_mascot_voice', 'briefing_mascot_voice']);
});

// A narrator contract the JSON schema cannot express (the profile voice
// may quote only the figures it committed to two slots) is checked here, and a
// rejected answer is handed back once with the complaint attached.
it('re-asks once with the complaint when a validator rejects the answer', function (): void {
    $client = new ClientFake([
        fakeLlmResponse(json_encode(['headline' => 'first'], JSON_THROW_ON_ERROR)),
        fakeLlmResponse(json_encode(['headline' => 'second'], JSON_THROW_ON_ERROR)),
    ]);

    $decoded = fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(
        validator: fn (array $answer): ?string => $answer['headline'] === 'first' ? 'say something else' : null,
    ));

    expect($decoded['headline'])->toBe('second');

    $client->assertSent(Responses::class, function (string $method, array $params): bool {
        $turns = array_slice($params['input'], -2);

        return count($params['input']) === 4
            && $turns[0] === ['role' => 'assistant', 'content' => json_encode(['headline' => 'first'], JSON_THROW_ON_ERROR)]
            && $turns[1] === ['role' => 'user', 'content' => 'say something else'];
    });
});

it('throws when the answer the validator asked for is rejected too', function (): void {
    $client = new ClientFake([
        fakeLlmResponse(json_encode(['headline' => 'first'], JSON_THROW_ON_ERROR)),
        fakeLlmResponse(json_encode(['headline' => 'second'], JSON_THROW_ON_ERROR)),
    ]);

    expect(fn () => fakeStructuredCaller($client)->call('briefing', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(
        validator: fn (array $answer): string => 'still wrong',
    )))->toThrow(RejectedOutputException::class, 'rejected twice: still wrong');
});

it('keeps the re-asked answer and logs the complaint when the call opts in and it is rejected too', function (): void {
    $log = Log::spy();
    $client = new ClientFake([
        fakeLlmResponse(json_encode(['headline' => 'first'], JSON_THROW_ON_ERROR)),
        fakeLlmResponse(json_encode(['headline' => 'second'], JSON_THROW_ON_ERROR)),
    ]);

    $decoded = fakeStructuredCaller($client)->call('weekly_recap', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(
        validator: fn (array $answer): string => 'still wrong',
        keepOnSecondRejection: true,
    ));

    expect($decoded['headline'])->toBe('second');
    $log->shouldHaveReceived('warning')->with('narrator.ai.rejected_output_kept', ['kind' => 'weekly_recap', 'complaint' => 'still wrong'])->once();
});

it('asks a keep closure with the re-asked answer whether to keep it or throw', function (bool $keep): void {
    $seen = [];
    $client = new ClientFake([
        fakeLlmResponse(json_encode(['headline' => 'first'], JSON_THROW_ON_ERROR)),
        fakeLlmResponse(json_encode(['headline' => 'second'], JSON_THROW_ON_ERROR)),
    ]);

    $call = function () use ($client, &$seen, $keep): array {
        return fakeStructuredCaller($client)->call('post_run_speech', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(
            validator: fn (array $answer): string => 'still wrong',
            keepOnSecondRejection: function (array $answer) use (&$seen, $keep): bool {
                $seen[] = $answer['headline'];

                return $keep;
            },
        ));
    };

    if ($keep) {
        expect($call()['headline'])->toBe('second');
    } else {
        expect($call)->toThrow(RejectedOutputException::class, 'rejected twice: still wrong');
    }
    expect($seen)->toBe(['second']);
})->with([
    'kept' => [true],
    'thrown' => [false],
]);

it('caps the emoji of a kept re-asked answer and hands the validator the capped one', function (): void {
    $seen = [];
    $client = new ClientFake([
        fakeLlmResponse(json_encode(['headline' => 'first 🔥 and ✨'], JSON_THROW_ON_ERROR)),
        fakeLlmResponse(json_encode(['headline' => 'second 🔥 and ✨'], JSON_THROW_ON_ERROR)),
    ]);

    $decoded = fakeStructuredCaller($client)->call('weekly_recap', 'sys', [], 'schema', ['headline'], options: new ChatCallOptions(
        validator: function (array $answer) use (&$seen): string {
            $seen[] = $answer['headline'];

            return 'still wrong';
        },
        keepOnSecondRejection: true,
    ));

    expect($seen)->toBe(['first 🔥 and', 'second 🔥 and'])
        ->and($decoded['headline'])->toBe('second 🔥 and');
});

// ── metering: joining a usage row back to the block it paid for ────────

it('stamps the analysis row being narrated onto the usage row', function (): void {
    $caller = structuredCaller(json_encode(['headline' => 'ok'], JSON_THROW_ON_ERROR));

    app(NarratedAnalysis::class)->during(
        77,
        fn (): array => $caller->call('briefing', 'sys', [], 'schema', ['headline']),
    );

    expect(nonNull(TokenUsage::query()->first())->analysis_id)->toBe(77);
});

it('stamps the run question being answered onto the usage row', function (): void {
    $caller = structuredCaller(json_encode(['headline' => 'ok'], JSON_THROW_ON_ERROR));

    app(NarratedAnalysis::class)->duringRunQuestion(
        31,
        fn (): array => $caller->call('run_question', 'sys', [], 'schema', ['headline']),
    );

    expect(nonNull(TokenUsage::query()->first())->run_question_id)->toBe(31);
});

it('leaves analysis_id null for a call made outside a narration', function (): void {
    structuredCaller(json_encode(['headline' => 'ok'], JSON_THROW_ON_ERROR))
        ->call('run_question', 'sys', [], 'schema', ['headline']);

    expect(nonNull(TokenUsage::query()->first())->analysis_id)->toBeNull();
});

it('writes the run tool trace onto the usage row, in call order', function (): void {
    $client = new ClientFake([
        fakeLlmToolCallResponse([['name' => 'get_thing', 'arguments' => '{"id":1}']]),
        fakeLlmToolCallResponse([['name' => 'get_other']]),
        fakeLlmResponse(json_encode(['headline' => 'read it'], JSON_THROW_ON_ERROR)),
    ]);
    $toolbox = new AgentToolbox([
        fakeAgentTool('get_thing', fn (): array => ['value' => 42]),
        fakeAgentTool('get_other', fn (): array => ['value' => 1]),
    ]);

    fakeStructuredCaller($client)
        ->call('run_insight', 'sys', [], 'schema', ['headline'], new ChatCallOptions(toolbox: $toolbox));

    $trace = arrayOf(nonNull(TokenUsage::query()->first())->tool_calls);

    expect(array_column($trace, 'tool'))->toBe(['get_thing', 'get_other'])
        ->and(data_get($trace, '0.arguments_summary'))->toBe('{"id":1}')
        ->and(data_get($trace, '0.duration_ms'))->toBeInt();
});

it('leaves tool_calls null for a one-shot call that used no tools', function (): void {
    structuredCaller(json_encode(['headline' => 'ok'], JSON_THROW_ON_ERROR))
        ->call('briefing', 'sys', [], 'schema', ['headline']);

    expect(nonNull(TokenUsage::query()->first())->tool_calls)->toBeNull();
});

it('trips the gateway budget pause on the first refusal only, recording the trip and alerting with the non-demo athlete count', function (): void {
    $this->freezeTime();

    User::factory()->count(2)->create();
    User::factory()->demo()->create();
    /** @var MaintainerAlerter&MockInterface $alerter */
    $alerter = Mockery::mock(MaintainerAlerter::class);
    $alerter->shouldReceive('gatewayBudgetSpent')->once()->with(2);
    app()->instance(MaintainerAlerter::class, $alerter);
    $caller = callerWithResponses([gatewayBudgetRefusal(), gatewayBudgetRefusal()]);

    foreach ([1, 2] as $ignored) {
        expect(fn () => $caller->call('briefing', 'sys', [], 'schema', ['headline']))
            ->toThrow(GatewayBudgetExceededException::class);
    }

    expect(app(GatewayBudgetPause::class)->isTripped())->toBeTrue()
        ->and(app(CostCeilingLedger::class)->today()['trippedAt'])->toBe(app(GatewayBudgetPause::class)->trippedAt())
        ->and(TokenUsage::query()->count())->toBe(0);
});
