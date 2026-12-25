<?php

use App\Services\Run\Story\Card\RunForm;
use App\Enums\Rarity;
use App\Services\Run\Story\Card\CardFacts;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Meta\MetaInformation;
use App\Enums\PerformanceEvidenceKind;
use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\AI\TokenUsage;
use App\Models\PerformanceEvidence;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\ActivityStream;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\Run\Metrics\HeartRateZones;
use App\Models\WeeklySnapshot;
use App\Enums\PlanPhase;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisOrigin;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Services\AI\AnalysisType;
use App\Enums\AdaptationReason;
use App\Services\Run\Plan\PlanInputs;
use App\Services\AI\Agent\AgentLoop;
use App\Services\AI\Agent\AgentTool;
use App\Services\AI\LlmCallThrottle;
use App\Services\AI\LlmClient;
use App\Services\AI\GatewayBudgetPause;
use App\Services\AI\NarratedAnalysis;
use App\Services\AI\NarrationOrigin;
use App\Services\AI\StructuredChatCaller;
use App\Actions\AI\RecordTokenUsageAction;
use Database\Factories\TrendDailySnapshotFactory;
use Database\Seeders\Demo\BlueprintLibrary;
use Database\Seeders\Demo\DemoRunSeeder;
use Database\Seeders\Demo\RunBlueprint;
use Database\Factories\WeeklySnapshotFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery\MockInterface;
use OpenAI\Testing\ClientFake;
use OpenAI\Exceptions\ErrorException;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Tests\TestCase;
use App\Enums\ExperienceLevel;
use App\Enums\IntentVerdict;
use App\Models\TrainingPreference;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\EffectiveSession;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanForecast;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\SeasonService;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TrainingBaseline;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)->in('Feature', 'Unit');

pest()->beforeEach(function (): void {
    // A Faker generator reseeds mt_rand at random from its destructor, so a stale per-test one collected mid-test would undo this seed.
    gc_collect_cycles();
    fake()->seed(crc32($this::class.$this->name()));
    WeeklySnapshotFactory::resetSequence();
    TrendDailySnapshotFactory::resetSequence();
    $this->app->bind(LlmCallThrottle::class, fn (): LlmCallThrottle => new LlmCallThrottle(function (int $seconds): void {
    }));

    Http::preventStrayRequests();
    // The local LLM call throttle shares one rate-limit bucket across every
    // call; clear it so one test's calls never count against the next.
    RateLimiter::clear('llm-calls');
    // Same for the dead-letter alert coalescing window — a test that fakes the
    // queue (so the flush never actually pulls/resets it) must not leave a
    // stale count behind for the next test's dead-letter assertions.
    Cache::forget('ai.dead_letter.window_count');
    // Same for the global aiPaused shared-prop cache — a test that mocks
    // NarrationGate::generationPaused() must not read a stale answer cached
    // by a previous test's mock.
    Cache::forget('ai-paused');
    // Pest CI skips `npm run build`; neutralize @vite() so Inertia roots render.
    $this->withoutVite();

    // openai-php uses Guzzle directly, so Http::preventStrayRequests can't catch it.
    // Bind a default ClientFake so any unmocked LlmClient::client() call
    // fails deterministically instead of hitting the network.
    $this->app->bind(LlmClient::class, function (): LlmClient {
        /** @var LlmClient&MockInterface $mock */
        $mock = Mockery::mock(LlmClient::class);
        $mock->shouldReceive('client')->andReturnUsing(fn () => new ClientFake([]));
        $mock->shouldReceive('deploymentFor')->andReturn('test-deployment');

        return $mock;
    });
})->in('Feature', 'Unit');

/**
 * Build a clean LLM Responses-API result for ClientFake. `from()` is used (not
 * ::fake(), whose recursive merge mangles outputText) so the decoded text is
 * exactly $content.
 *
 * @param  'completed'|'failed'|'in_progress'|'incomplete'  $status
 */
function fakeLlmResponse(
    string $content,
    string $status = 'completed',
    ?string $truncateReason = null,
    int $inputTokens = 10,
    int $outputTokens = 5,
    int $cachedTokens = 0,
    int $reasoningTokens = 0,
    ?string $reportedCost = '0.0001',
): CreateResponse {
    return CreateResponse::from([
        'id' => 'resp_test', 'object' => 'response', 'created_at' => 0, 'status' => $status, 'error' => null,
        'incomplete_details' => $truncateReason !== null ? ['reason' => $truncateReason] : null,
        'instructions' => null, 'max_output_tokens' => null, 'model' => 'test', 'output_text' => null, 'prompt' => null,
        'output' => [[
            'type' => 'message', 'id' => 'msg_test', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => $content, 'annotations' => []]],
        ]],
        'parallel_tool_calls' => true, 'previous_response_id' => null, 'reasoning' => null, 'store' => true,
        'temperature' => 1.0, 'text' => ['format' => ['type' => 'text']], 'tool_choice' => 'auto', 'tools' => [],
        'top_p' => 1.0, 'truncation' => 'disabled',
        'usage' => [
            'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens,
            'total_tokens' => $inputTokens + $outputTokens,
            'input_tokens_details' => ['cached_tokens' => $cachedTokens],
            'output_tokens_details' => ['reasoning_tokens' => $reasoningTokens],
        ],
        'user' => null, 'metadata' => [],
    ], fakeGatewayMeta($reportedCost));
}

/** Response meta as tokengate sends it: the call's USD cost as a header, or no header for null. */
function fakeGatewayMeta(?string $reportedCost): MetaInformation
{
    return MetaInformation::from($reportedCost === null ? [] : [AgentLoop::COST_HEADER => [$reportedCost]]);
}

/** tokengate's refusal for a key whose budget is spent, as openai-php raises it. */
function gatewayBudgetRefusal(): ErrorException
{
    return new ErrorException([
        'message' => 'Budget has been exceeded! Key=temari-test (sk-...test) Current cost: 5.01, Max budget: 5.0',
        'type' => 'budget_exceeded',
        'param' => null,
        'code' => '422',
    ], new Psr7Response(422));
}

/**
 * A stand-in agent tool whose read is whatever $handler returns.
 *
 * @param  callable(array<string, mixed>): array<string, mixed>  $handler
 */
function fakeAgentTool(string $name, callable $handler): AgentTool
{
    return new class ($name, $handler) implements AgentTool {
        /** @param  callable(array<string, mixed>): array<string, mixed>  $handler */
        public function __construct(private readonly string $toolName, private $handler)
        {
        }

        public function name(): string
        {
            return $this->toolName;
        }

        public function description(): string
        {
            return 'a test read';
        }

        /** @return array<string, mixed> */
        public function parameters(): array
        {
            return ['type' => 'object', 'properties' => (object) [], 'required' => [], 'additionalProperties' => false];
        }

        /**
         * @param  array<string, mixed>  $arguments
         * @return array<string, mixed>
         */
        public function handle(array $arguments): array
        {
            return ($this->handler)($arguments);
        }
    };
}

/**
 * A Responses-API turn where the model asks for tools instead of answering.
 *
 * @param  list<array{name: string, arguments?: string}>  $calls
 */
function fakeLlmToolCallResponse(
    array $calls,
    int $inputTokens = 10,
    int $outputTokens = 5,
    int $cachedTokens = 0,
    int $reasoningTokens = 0,
    ?string $reportedCost = '0.0001',
): CreateResponse {
    $output = [];
    foreach ($calls as $index => $call) {
        $output[] = [
            'type' => 'function_call',
            'id' => 'fc_'.$index,
            'call_id' => 'call_'.$index,
            'name' => $call['name'],
            'arguments' => $call['arguments'] ?? '{}',
            'status' => 'completed',
        ];
    }

    return CreateResponse::from([
        'id' => 'resp_test', 'object' => 'response', 'created_at' => 0, 'status' => 'completed', 'error' => null,
        'incomplete_details' => null,
        'instructions' => null, 'max_output_tokens' => null, 'model' => 'test', 'output_text' => null, 'prompt' => null,
        'output' => $output,
        'parallel_tool_calls' => true, 'previous_response_id' => null, 'reasoning' => null, 'store' => true,
        'temperature' => 1.0, 'text' => ['format' => ['type' => 'text']], 'tool_choice' => 'auto', 'tools' => [],
        'top_p' => 1.0, 'truncation' => 'disabled',
        'usage' => [
            'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens,
            'total_tokens' => $inputTokens + $outputTokens,
            'input_tokens_details' => ['cached_tokens' => $cachedTokens],
            'output_tokens_details' => ['reasoning_tokens' => $reasoningTokens],
        ],
        'user' => null, 'metadata' => [],
    ], fakeGatewayMeta($reportedCost));
}

/**
 * Wrap a scripted ClientFake in a mocked LlmClient + StructuredChatCaller —
 * the shared LLM-boundary fake reused across narrator/caller unit tests.
 */
function fakeStructuredCaller(ClientFake $client): StructuredChatCaller
{
    /** @var LlmClient&MockInterface $llm */
    $llm = Mockery::mock(LlmClient::class);
    $llm->shouldReceive('client')->andReturn($client);
    $llm->shouldReceive('deploymentFor')->andReturn('gpt-test');

    return new StructuredChatCaller(
        $llm,
        app(RecordTokenUsageAction::class),
        app(AgentLoop::class, ['llm' => $llm]),
        app(NarrationOrigin::class),
        app(NarratedAnalysis::class),
    );
}

/**
 * Like {@see fakeStructuredCaller} but resolves the request `model` through the real
 * LlmClient::deploymentFor(), so a test sees the tier config/llm.php maps.
 */
function tierRoutedCaller(ClientFake $client): StructuredChatCaller
{
    $llm = new class ($client) extends LlmClient {
        public function __construct(private readonly ClientFake $fake)
        {
        }

        public function client(): ClientFake
        {
            return $this->fake;
        }
    };

    return new StructuredChatCaller(
        $llm,
        app(RecordTokenUsageAction::class),
        app(AgentLoop::class, ['llm' => $llm]),
        app(NarrationOrigin::class),
        app(NarratedAnalysis::class),
    );
}

/**
 * Mocks AnalysisService::request() to capture every call's arguments instead
 * of hitting the real narration pipeline. Shared by the AI backfill/resume
 * command tests, which assert on the request() call shape (subject, type,
 * discriminator, delay, invalidate) rather than the pipeline's own behavior.
 *
 * @param  array<int, array<string, mixed>>  $captured
 */
function captureAnalysisServiceRequests(array &$captured): AnalysisService
{
    /** @var AnalysisService&MockInterface $service */
    $service = Mockery::mock(AnalysisService::class);
    $service->shouldReceive('request')
        ->andReturnUsing(function (string $subjectOrType, int $subjectId, AnalysisType $type, ?string $discriminator = null, ?int $delaySeconds = null, bool $invalidate = false) use (&$captured): Analysis {
            $captured[] = ['subjectOrType' => $subjectOrType, 'subjectId' => $subjectId, 'type' => $type, 'discriminator' => $discriminator, 'delaySeconds' => $delaySeconds, 'invalidate' => $invalidate] + ['ruleBased' => false];

            return new Analysis();
        });
    $service->shouldReceive('requestRuleBased')
        ->andReturnUsing(function (string $subjectOrType, int $subjectId, AnalysisType $type, AnalysisOrigin $reason, ?string $discriminator = null) use (&$captured): Analysis {
            $captured[] = ['subjectOrType' => $subjectOrType, 'subjectId' => $subjectId, 'type' => $type, 'discriminator' => $discriminator] + ['delaySeconds' => null, 'invalidate' => null, 'ruleBased' => true, 'reason' => $reason];

            return new Analysis();
        });
    $service->shouldReceive('requestProfileVoice')
        ->andReturnUsing(function (User $user, string $isoWeek, bool $invalidate = false) use (&$captured): Analysis {
            $captured[] = [
                'subjectOrType' => AnalysisType::PROFILE_VOICE_SUBJECT_TYPE,
                'subjectId' => $user->id,
                'type' => AnalysisType::ProfileVoice,
                'discriminator' => $isoWeek,
                'delaySeconds' => null,
                'invalidate' => $invalidate,
                'ruleBased' => false,
            ];

            return new Analysis();
        });
    $service->shouldReceive('requestDeferred')
        ->andReturnUsing(function (string $subjectOrType, int $subjectId, AnalysisType $type, ?string $discriminator = null) use (&$captured): Analysis {
            $captured[] = ['subjectOrType' => $subjectOrType, 'subjectId' => $subjectId, 'type' => $type, 'discriminator' => $discriminator] + ['delaySeconds' => null, 'invalidate' => null, 'ruleBased' => false];

            return new Analysis();
        });

    $service->shouldReceive('shouldServeRuleBased')->andReturn(false);
    $service->shouldReceive('requestBriefing')
        ->andReturnUsing(function (User $user, string $discriminator, bool $invalidate = false, ?int $delaySeconds = null) use (&$captured): Analysis {
            $captured[] = [
                'subjectOrType' => AnalysisType::BRIEFING_SUBJECT_TYPE,
                'subjectId' => $user->id,
                'type' => AnalysisType::BriefingMascotVoice,
                'discriminator' => $discriminator,
                'delaySeconds' => $delaySeconds,
                'invalidate' => $invalidate,
                'ruleBased' => false,
            ];

            return new Analysis();
        });

    return $service;
}

/**
 * Stages an Analysis row for a Telegram push-notification test: Done (with
 * $content) by default, or still-pending when $done is false.
 */
function doneAnalysisFor(
    string $subjectType,
    int $subjectId,
    AnalysisType $type,
    ?string $discriminator = null,
    bool $done = true,
    string $content = 'Done.',
): Analysis {
    $factory = Analysis::factory();
    $factory = $done ? $factory->done($content) : $factory;

    return $factory->create([
        'analysis_type' => $type,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'discriminator' => $discriminator,
    ]);
}

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn () => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * The asset version a partial (`X-Inertia-Partial-Data`) request to `$url` has
 * to echo back. Shared by the controller tests that assert closure props are
 * skipped on the analysis poller's `router.reload({ only })`.
 *
 * It has to be read off a real response: Inertia 409s a partial request whose
 * `X-Inertia-Version` does not match, and the middleware only computes that
 * value while handling a request. Read it off the HTML page, since a bare
 * Inertia GET 409s too; the page object is the text content of a
 * <script type="application/json"> block, not a data-page attribute.
 *
 * @param  TestCase  $actingAs  The authenticated test case.
 */
function inertiaVersionFor(TestCase $actingAs, string $url): string
{
    $html = $actingAs->get($url)->getContent();
    preg_match('/type="application\/json">(.*?)<\/script>/s', (string) $html, $matches);
    $page = json_decode(html_entity_decode($matches[1] ?? ''), true);
    $version = is_array($page) ? ($page['version'] ?? '') : '';

    return is_scalar($version) ? (string) $version : '';
}

/**
 * Headers for the follow-up request `<Deferred>` fires once the shell has
 * painted, and for the `only:` reloads the analysis pollers fire. Such a
 * response is bare JSON rather than the HTML page object, so assert it with
 * assertJsonPath()/json() rather than assertInertia()/viewData().
 *
 * @param  TestCase  $actingAs  The authenticated test case.
 * @return array<string, string>
 */
function inertiaPartialHeaders(TestCase $actingAs, string $url, string $component, string $props): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => inertiaVersionFor($actingAs, $url),
        'X-Inertia-Partial-Component' => $component,
        'X-Inertia-Partial-Data' => $props,
    ];
}

/**
 * Backdates a race season roughly 9 weeks and fills its past days with a
 * rest/easy/tempo/long rotation, so a Plan/Profile query-budget fixture
 * exercises SeasonGamificationContext over a real stretch of past days
 * instead of the day-old season a plain factory create gives.
 */
function seedPastSeasonWeeks(User $user, RaceGoal $race): void
{
    Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'anchor_weekly_volume_km' => 30.0,
        'volume_floor_km' => 20.0,
        'block_goals_appended_at' => Carbon::today(),
        'starts_at' => Carbon::today()->subWeeks(9)->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);

    foreach (range(1, 62) as $daysAgo) {
        $sessionType = match (true) {
            $daysAgo % 7 === 0 => SessionType::Rest,
            $daysAgo % 7 === 3 => SessionType::Long,
            $daysAgo % 7 === 5 => SessionType::Tempo,
            default => SessionType::Easy,
        };
        PlannedSession::factory()->for($user)->create([
            'date' => Carbon::today()->subDays($daysAgo)->toDateString(),
            'session_type' => $sessionType,
        ]);
    }
}

/** A Strava OAuth user carrying the token fields Socialite sets on a real one. */
function socialiteUserMock(string $token, string $refreshToken, int $expiresIn): SocialiteUser&MockInterface
{
    /** @var SocialiteUser&MockInterface $user */
    $user = Mockery::mock(SocialiteUser::class);
    $user->token = $token;
    $user->refreshToken = $refreshToken;
    $user->expiresIn = $expiresIn;

    return $user;
}

/**
 * Fails the test on null, so a nullable model read can be used without `?->`.
 *
 * @template T
 *
 * @param  T|null  $value
 * @return T
 */
function nonNull(mixed $value): mixed
{
    expect($value)->not->toBeNull();
    assert($value !== null);

    return $value;
}

/** @return array<mixed> */
function arrayOf(mixed $value): array
{
    expect($value)->toBeArray();
    assert(is_array($value));

    return $value;
}

function telegramRequestText(Request $request): string
{
    $text = $request['text'];

    return is_string($text) ? $text : throw new InvalidArgumentException('Telegram text is not a string.');
}

function mockStravaDriver(callable $configure): MockInterface
{
    $driver = Mockery::mock(AbstractProvider::class);
    $driver->shouldReceive('redirectUrl')
        ->once()
        ->with(route('auth.strava.callback'))
        ->andReturnSelf();

    $configure($driver);

    Socialite::shouldReceive('driver')->once()->with('strava')->andReturn($driver);

    return $driver;
}

/** @return array{message: string, errors: list<array{resource: string, field: string, code: string}>} */
function stravaBadRequest(string $resource, string $field): array
{
    return [
        'message' => 'Bad Request',
        'errors' => [['resource' => $resource, 'field' => $field, 'code' => 'invalid']],
    ];
}

/**
 * A share-card fixture built straight from the value object, so a style test
 * asserts on what it draws rather than on how a run resolves into facts (that
 * is CardFactsTest's job). Override any field by name.
 *
 * @param  list<string>  $badges
 * @param  list<float>  $paceProfile
 */
function cardFacts(
    RunForm $form = RunForm::Easy,
    Rarity $rarity = Rarity::Common,
    ?string $polyline = '_p~iF~ps|U_ulLnnqC_mqNvxq`@',
    ?string $heartRate = '142',
    ?string $elevation = '18',
    ?string $weather = '29°C',
    string $dateShort = '13.09.26',
    string $clock = '05:41',
    array $badges = [],
    array $paceProfile = [],
): CardFacts {
    return new CardFacts(
        form: $form,
        rarity: $rarity,
        kind: mb_strtoupper(str_replace('nogps', 'no gps', $form->value)).' RUN',
        km: '5.28',
        distanceKm: 5.28,
        time: '32:18',
        pace: '6:07',
        heartRate: $heartRate,
        elevation: $elevation,
        place: 'Senayan, Jakarta Pusat',
        placeShort: 'SENAYAN',
        weather: $weather,
        dateLong: 'SUN 13 SEP 2026',
        dateShort: $dateShort,
        clock: $clock,
        badges: $badges,
        serial: 'TMR-0418',
        polyline: $polyline,
        raceName: $form === RunForm::Race ? 'JAKARTA CITY 10K' : null,
        raceDistance: $form === RunForm::Race ? '10K' : null,
        paceProfile: $paceProfile,
    );
}

/** Push ONE athlete's spend to $2.50, over a $1.00 per-athlete ceiling. */
function breachTheCeilingFor(int $userId): void
{
    config(['llm.daily_cost_ceiling_per_user' => 1.0]);

    spend($userId, 2.50);
}

/** Trip the pause tokengate's spent key budget imposes, leaving every athlete's own slice untouched. */
function tripTheGatewayBudget(): void
{
    config(['llm.daily_cost_ceiling_per_user' => 100.0]);

    app(GatewayBudgetPause::class)->trip();
}

function spend(int $userId, float $costUsd, ?AnalysisOrigin $origin = null): void
{
    TokenUsage::query()->create([
        'user_id' => $userId,
        ...($origin instanceof AnalysisOrigin ? ['origin' => $origin] : []),
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => $costUsd, 'model' => 'gpt-4o', 'created_at' => Carbon::now(),
    ]);
}

/** A confirmed hard effort, so the athlete has a supported VDOT without seeding any runs. */
function seedConfirmedEffort(User $user, int $meters, int $seconds, ?Carbon $on = null): PerformanceEvidence
{
    $on ??= Carbon::today()->subMonths(4);

    return PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => Activity::factory()->for($user)->create()->id, 'kind' => 'test', 'distance_m' => $meters, 'elapsed_time_sec' => $seconds,
        'performed_on' => $on->toDateString(), 'confirmed_at' => $on->copy()->startOfDay(),
    ]);
}

/** A long run that ended within the last day, so readiness lands on moderate_ok; freezes the clock at 08:00 unless a test already did. */
function seedDemandingRunYesterday(User $user): void
{
    if (! Carbon::hasTestNow()) {
        Carbon::setTestNow(Carbon::today()->setTime(8, 0));
    }

    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->subDay()->setTime(12, 0),
        'elapsed_time' => 6000,
        'distance' => 12_000,
    ]);
}

/** A scored-low previous week, which reads as a missed week and deloads the plan. */
function seedMissedLastWeek(User $user): void
{
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->startOfWeek(Carbon::MONDAY)->subWeek()->addDay()->toDateString(),
        'session_type' => SessionType::Easy,
        'status' => PlannedSessionStatus::Missed,
        'distance_score' => 10,
        'compliance_score' => 10,
    ]);
}

function runEvidence(User $user, Activity $activity, PerformanceEvidenceKind $kind, ?int $raceGoalId = null): PerformanceEvidence
{
    return PerformanceEvidence::query()->create([
        'user_id' => $user->id, 'activity_id' => $activity->id, 'race_goal_id' => $raceGoalId, 'kind' => $kind,
        'distance_m' => 5_000, 'elapsed_time_sec' => 1_200,
        'performed_on' => Carbon::today()->toDateString(), 'confirmed_at' => now(),
    ]);
}

const SLIM_DEMO_BLUEPRINTS = ['5K time trial', 'Fresh tempo 8K', '10K race-pace effort', 'Yesterday shakeout'];

function seedSlimDemo(): User
{
    app()->bind(BlueprintLibrary::class, fn (): BlueprintLibrary => new class () extends BlueprintLibrary {
        public function all(): array
        {
            return array_values(array_filter(
                parent::all(),
                fn (RunBlueprint $blueprint): bool => in_array($blueprint->name, SLIM_DEMO_BLUEPRINTS, true),
            ));
        }
    });

    config()->set('services.telegram.bot_token', 'test-token');
    Queue::fake();
    Notification::fake();

    test()->artisan('demo:seed')->assertSuccessful();

    $user = User::query()->where('email', DemoRunSeeder::DEMO_USER_EMAIL)->firstOrFail();
    expect(Activity::query()->where('user_id', $user->id)->count())->toBe(count(SLIM_DEMO_BLUEPRINTS) + 1);

    return $user;
}

/** The Monday the arc opens on, and the Saturday the goal race is run. */
const ARC_OPENS = '2026-09-07';

const GOAL_RACE_DAY = '2026-10-31';

/**
 * The prod athlete `tests/Feature/Plan` walks the arc for: experienced, four
 * sessions a week on Mon/Wed/Fri with a Saturday long run, chasing a 10K.
 * Stated as inputs rather than seeded, so the arc it trains is asserted
 * without a database.
 */
function arcInputs(
    string $today = ARC_OPENS,
    bool $deload = false,
    AdaptationReason $reason = AdaptationReason::Steady,
    ?string $raceDay = GOAL_RACE_DAY,
): PlanInputs {
    $seasonEnd = $raceDay ?? '2026-11-29';

    return new PlanInputs(
        userId: 1,
        today: Carbon::parse($today),
        seasonStart: Carbon::parse(ARC_OPENS),
        seasonEnd: Carbon::parse($seasonEnd),
        recovery: null,
        raceDate: $raceDay === null ? null : Carbon::parse($raceDay),
        raceDistanceM: $raceDay === null ? null : 10_000.0,
        sessionsPerWeek: 4,
        runDays: [1, 3, 5, 6],
        longRunDay: 6,
        adaptation: ['reason' => $reason, 'deload' => $deload, 'quality_delta' => 0, 'adherence_pct' => 100, 'stimulus_adherence_pct' => 100],
        pinnedDates: [],
        settledDates: [],
        projectedRaceSeconds: 3_540.0,
        timeTrialEvidenceDates: [$seasonEnd],
    );
}

/**
 * @param  array<string, mixed>  $overrides  PlanInputs constructor arguments by name
 */
function planInputsWith(PlanInputs $base, array $overrides): PlanInputs
{
    return new ReflectionClass(PlanInputs::class)->newInstanceArgs([...get_object_vars($base), ...$overrides]);
}

/**
 * @template T of object
 *
 * @param  class-string<T>  $job
 * @return Collection<int, T>
 */
function pushedJobs(string $job): Collection
{
    $queue = Queue::getFacadeRoot();

    if (! $queue instanceof QueueFake) {
        throw new InvalidArgumentException('Queue is not faked.');
    }

    return $queue->pushed($job)->values()->map(
        fn (mixed $pushed) => $pushed instanceof $job ? $pushed : throw new InvalidArgumentException("Pushed job is not a {$job}."),
    );
}

/**
 * Tuesday 2026-09-15 of a 10K block's Build week, three weeks before race week: two easy days of
 * last week ran over the heart-rate cap, so the plan drops this week's one quality session.
 */
function seedRanTooHardWeek(User $user): void
{
    Carbon::setTestNow('2026-09-15 08:00:00');
    foreach (range(0, 3) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::today()->subWeeks($i)->toDateString(),
            'runs' => 4,
            'distance_km' => 30.0,
        ]);
    }
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-10-11', 'distance_m' => 10_000, 'completed_at' => null]);
    foreach (['2026-09-08', '2026-09-10'] as $date) {
        PlannedSession::factory()->for($user)->create([
            'date' => $date,
            'phase' => PlanPhase::Build,
            'session_type' => SessionType::Easy,
            'status' => PlannedSessionStatus::Done,
            'compliance_score' => 100,
            'distance_score' => 100,
        ]);
        ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
            'start_date_local' => Carbon::parse($date.' 06:00:00'),
            'moving_time' => 3000,
            'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => 720],
        ]);
    }
}

/** A 100 m run this morning: too short to credit the day, but it caps today's readiness at easy only. */
function seedShortRunToday(User $user): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user))->create([
        'start_date_local' => Carbon::today()->setTime(6, 0),
        'distance' => 100,
        'elapsed_time' => 40,
        'moving_time' => 40,
    ]);
}

function forecastRun(User $user, Carbon $day, float $km, int $seconds): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => $km * 1000,
        'moving_time' => $seconds,
        'elapsed_time' => $seconds,
        'start_date_local' => $day->copy()->setTime(7, 0),
        'stream_summary' => ['easy_cap_bpm' => 150, 'over_easy_cap_sec' => 0],
    ]);
}

function forecastSnapshot(User $user, Carbon $sunday, float $km, int $runs): void
{
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => $sunday->toDateString(), 'distance_km' => $km, 'runs' => $km > 0.0 ? $runs : 0, 'form_status' => 'optimal']);
}

/** @param  list<float>  $weeksKm  each past week's distance, oldest first */
function forecastAthlete(array $weeksKm, int $sessions, ?int $raceM, ?string $raceDate, int $fiveKSec = 1_500): User
{
    $user = User::factory()->create();
    foreach (array_reverse($weeksKm) as $i => $km) {
        $sunday = Carbon::today()->subDay()->subWeeks($i);
        forecastSnapshot($user, $sunday, $km, $sessions);
        if ($km > 0.0) {
            forecastRun($user, $sunday, round($km * 0.4, 1), (int) ($km * 0.4 * 420));
        }
    }
    seedConfirmedEffort($user, 5_000, $fiveKSec, Carbon::today()->subWeek());
    TrainingPreference::query()->create(['user_id' => $user->id, 'experience_level' => ExperienceLevel::Experienced, 'sessions_per_week' => $sessions]);
    if ($raceM !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => $raceM, 'goal_time_sec' => (int) round($fiveKSec * ($raceM / 5_000) ** 1.06)]);
    }

    return $user;
}

/** @return array<string, float> Y-m-d => what the plan asks of each day of the week, sized as of `$asOf` */
function forecastAskedKm(User $user, Carbon $monday, Carbon $asOf): array
{
    app()->forgetScopedInstances();
    $rows = PlannedSession::query()->where('user_id', $user->id)->whereBetween('date', [$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()])->orderBy('date')->get();
    $baseline = app(TrainingBaseline::class)->forUser($user, $asOf);

    return PlanRenderer::plannedKmByDate($rows, $baseline['long_run_km'], $baseline['long_run_cap_km'], $baseline['self_scaled'], $baseline['long_run_progression_cap_km'], $baseline['easy_floor_km']);
}

/** Runs the days of a week in a date range at `$share` of what each asks for, grading each as its run lands. */
function forecastRunDays(User $user, Carbon $from, Carbon $to, float $share = 1.0): void
{
    $monday = $from->copy()->startOfWeek(Carbon::MONDAY);
    for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
        Carbon::setTestNow($day->copy()->setTime(8, 0));
        $row = PlannedSession::query()->where('user_id', $user->id)->where('date', $day->toDateString())->firstOrFail();
        $km = round(EffectiveSession::of($row, forecastAskedKm($user, $monday, $day)[$day->toDateString()])->coreKm * $share, 2);
        if ($km > 0.0 && ! $row->isExcused()) {
            forecastRun($user, $day, $km, TimeTrial::of($row)->aimTimeSec ?? (int) ($km * 420));
        }
        app(ComplianceScorer::class)->creditIfEarned($user, $day, $day);
        if (($row->prescribed_hard_minutes ?? 0) > 0) {
            $row->refresh()->update(['intent_verdict' => IntentVerdict::Hit, 'intent_evidence' => ['quality_progression' => 'eligible']]);
        }
    }
}

function forecastCloseWeek(User $user, Carbon $monday): void
{
    $ranKm = (float) ActivityDetail::query()->forUser($user->id)->whereBetween('start_date_local', [$monday->copy()->startOfDay(), $monday->copy()->addDays(6)->endOfDay()])->sum('distance') / 1000;
    forecastSnapshot($user, $monday->copy()->addDays(6), $ranKm, 3);
    Carbon::setTestNow($monday->copy()->addWeek()->setTime(8, 0));
    app()->forgetScopedInstances();
    $unsettled = PlannedSession::query()->where('user_id', $user->id)->where('status', PlannedSessionStatus::Planned)->where('date', '<', Carbon::today()->toDateString())->orderBy('date')->get();
    $verdicts = app(ComplianceScorer::class)->verdictsFor($user, $unsettled, Carbon::today());
    foreach ($unsettled as $row) {
        ComplianceScorer::applyVerdict($row, $verdicts[$row->date->toDateString()]);
    }
    app()->forgetScopedInstances();
}

/**
 * The forecast as the Plan page reads it, after settling the season.
 *
 * @return array<string, float>
 */
function forecastFor(User $user): array
{
    app()->forgetScopedInstances();

    return app(PlanForecast::class)->following($user, app(SeasonService::class)->ensureCurrent($user, Carbon::today()), Carbon::today())['km_by_week'] ?? [];
}

/**
 * Plans each remaining week on its Monday, runs it as written and returns what each Monday asked for.
 *
 * @return array<string, float>
 */
function forecastFollowed(User $user, int $weeks): array
{
    $asked = [];
    for ($i = 0; $i < $weeks; $i++) {
        $monday = Carbon::today();
        app()->forgetScopedInstances();
        app(Periodizer::class)->regenerate($user, $monday);
        $asked[$monday->toDateString()] = round(array_sum(forecastAskedKm($user, $monday, $monday)), 1);
        forecastRunDays($user, $monday, $monday->copy()->addDays(6));
        forecastCloseWeek($user, $monday);
    }

    return $asked;
}

/**
 * @param  array<string, float>  $asked
 * @param  array<string, float>  $forecast
 */
function expectForecastHeld(array $asked, array $forecast): void
{
    expect(array_keys($forecast))->toBe(array_keys($asked));
    foreach ($asked as $monday => $km) {
        expect($forecast[$monday])->toEqualWithDelta($km, 0.1001, "week of {$monday}");
    }
}

/** @return array{data: array<string, array{data: list<int|float>}>} */
function steadyStream(int $seconds, int $heartRate): array
{
    $ticks = range(0, $seconds, 10);

    return ['data' => [
        'time' => ['data' => $ticks],
        'distance' => ['data' => array_map(static fn (int $t): float => $t * 2.9, $ticks)],
        'velocity_smooth' => ['data' => array_fill(0, count($ticks), 2.9)],
        'heartrate' => ['data' => array_map(static fn (int $t): int => $heartRate + intdiv($t, 120), $ticks)],
    ]];
}

function athleteWithStoredRuns(int $count): User
{
    $user = User::factory()->create();
    RunnerProfile::factory()->for($user)->create(['max_hr' => 190, 'resting_hr' => 50, 'hr_zones' => HeartRateZones::derive(190, 50)]);
    foreach (range(1, $count) as $daysAgo) {
        $activity = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => Carbon::today()->subDays($daysAgo)->setTime(6, 0),
            'distance' => 3_480,
            'elapsed_time' => 1_200,
            'max_heartrate' => 170,
            'splits_metric' => array_map(static fn (int $km): array => [
                'split' => $km, 'distance' => 1_003.7, 'moving_time' => 345 + $km, 'elapsed_time' => 345 + $km, 'elevation_difference' => 0,
            ], [1, 2, 3]),
            'stream_summary' => null,
            'trimp_edwards' => null,
        ]);
        ActivityStream::factory()->for($activity)->create(steadyStream(1_200, 120 + $daysAgo));
    }

    return $user;
}
