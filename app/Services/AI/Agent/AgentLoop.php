<?php

declare(strict_types=1);

namespace App\Services\AI\Agent;

use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Exceptions\AI\UnavailableException;
use App\Models\User;
use App\Services\AI\AzureCallThrottle;
use App\Services\AI\AzureConfigCircuitBreaker;
use App\Services\AI\AzureFailureMapper;
use App\Services\AI\AzureOpenAIClient;
use App\Services\AI\CostCeilingLedger;
use App\Services\AI\GatewayBudgetPause;
use App\Services\AI\NarratorCallStatus;
use App\Services\Ops\MaintainerAlerter;
use Illuminate\Support\Facades\Log;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\Output\OutputFunctionToolCall;
use Throwable;

/**
 * The request side of a narration call: one Responses API turn, and the
 * multi-step tool-calling run built out of them. Every turn it completes is
 * folded into the caller's {@see AgentBudget} as it happens, so a run that
 * throws mid-loop still leaves the turns it burned on the budget.
 */
final readonly class AgentLoop
{
    public const string COST_HEADER = 'x-litellm-response-cost';

    public function __construct(
        private AzureOpenAIClient $azure,
        private AzureConfigCircuitBreaker $configBreaker,
        private AzureCallThrottle $throttle,
        private GatewayBudgetPause $budgetPause,
        private CostCeilingLedger $ceilingLedger,
        private MaintainerAlerter $alerter,
    ) {
    }

    /**
     * Take the model's turn until it stops asking for tools, and return both the answering response
     * and the conversation that produced it. Without a toolbox this is one request.
     *
     * A capped run answers from what it managed to read rather than failing.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: CreateResponse, 1: list<array<string, mixed>>}
     */
    public function converse(
        string $kind,
        array $payload,
        ?AgentToolbox $toolbox,
        AgentBudget $budget,
        float $startedAt,
    ): array {
        /** @var list<array<string, mixed>> $input */
        $input = $payload['input'];

        if (!$toolbox instanceof AgentToolbox) {
            return [$this->createResponse($kind, $payload, $budget, $startedAt), $input];
        }

        while (true) {
            $toolsAllowed = $budget->allowsToolStep();
            $payload['input'] = $input;
            $payload['tool_choice'] = $toolsAllowed ? 'auto' : 'none';

            $response = $this->createResponse($kind, $payload, $budget, $startedAt);

            $calls = self::functionCalls($response);
            if ($calls === [] || ! $toolsAllowed) {
                return [$response, $input];
            }

            foreach ($calls as $call) {
                $invokedAt = microtime(true);
                $output = $toolbox->invoke($call->name, $call->arguments);
                $budget->recordToolCall($call->name, $call->arguments, self::latencyMs($invokedAt));

                $input[] = $call->toArray();
                $input[] = [
                    'type' => 'function_call_output',
                    'call_id' => $call->callId,
                    'output' => $output,
                ];
            }

            Log::info('narrator.ai.tool_step', [
                'kind' => $kind,
                'step' => $budget->steps(),
                'tools' => array_map(fn (OutputFunctionToolCall $call): string => $call->name, $calls),
            ]);

            if (! $budget->allowsToolStep()) {
                Log::warning('narrator.ai.agent_capped', [
                    'kind' => $kind,
                    'reason' => $budget->exhaustedReason(),
                    'steps' => $budget->steps(),
                    'total_tokens' => $budget->totalTokens(),
                ]);
            }
        }
    }

    /**
     * Replay the run so it must answer now: the conversation so far, a raised
     * token cap, and no further tools.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $input
     */
    public function forceAnswer(
        string $kind,
        array $payload,
        array $input,
        int $maxTokens,
        AgentBudget $budget,
        float $startedAt,
    ): CreateResponse {
        return $this->createResponse($kind, self::forcedAnswerPayload($payload, $input, $maxTokens), $budget, $startedAt);
    }

    /**
     * Issue one Responses API request, folding its usage into the budget and mapping any Azure
     * failure into the caller's transient/terminal exception taxonomy. A gateway budget refusal
     * trips the app-wide pause, and the refusal that trips it records the trip and alerts.
     *
     * A run past its wall-clock deadline starts no further request: it gives up terminally here, at
     * a step boundary.
     *
     * @param  array<string, mixed>  $payload
     */
    private function createResponse(string $kind, array $payload, AgentBudget $budget, float $startedAt): CreateResponse
    {
        $this->failIfDeadlinePassed($kind, $budget, $startedAt);

        $this->throttle->block();

        $this->failIfDeadlinePassed($kind, $budget, $startedAt);

        try {
            $response = $this->azure->client()->responses()->create($payload);
        } catch (Throwable $e) {
            Log::warning('narrator.ai.call', [
                'kind' => $kind,
                'status' => NarratorCallStatus::Fail->value,
                'error' => $e->getMessage(),
                'latency_ms' => self::latencyMs($startedAt),
            ]);

            if (AzureFailureMapper::isConfigAuthFailure($e)) {
                $this->configBreaker->recordFailure();
            }

            $mapped = AzureFailureMapper::map($e);

            if ($mapped instanceof GatewayBudgetExceededException && $this->budgetPause->trip()) {
                $this->ceilingLedger->recordTrip();
                $this->alerter->gatewayBudgetSpent(User::query()->notDemo()->count());
            }

            throw $mapped;
        }

        $this->configBreaker->recordSuccess();
        $budget->recordStep(...self::usageOf($response));

        if (AzureFailureMapper::isOutputContentFiltered($response)) {
            throw new ContentFilterException('Azure OpenAI call failed: output filtered by content management policy');
        }

        return $response;
    }

    private function failIfDeadlinePassed(string $kind, AgentBudget $budget, float $startedAt): void
    {
        if (! $budget->deadlinePassed()) {
            return;
        }

        Log::warning('narrator.ai.agent_deadline', [
            'kind' => $kind,
            'steps' => $budget->steps(),
            'total_tokens' => $budget->totalTokens(),
            'latency_ms' => self::latencyMs($startedAt),
        ]);

        throw new UnavailableException(
            'Azure OpenAI run gave up at its wall-clock deadline after '.$budget->steps().' steps',
        );
    }

    /**
     * The function calls the model asked for this turn, if any.
     *
     * @return list<OutputFunctionToolCall>
     */
    private static function functionCalls(CreateResponse $response): array
    {
        return array_values(array_filter(
            $response->output,
            fn (object $item): bool => $item instanceof OutputFunctionToolCall,
        ));
    }

    /**
     * The turn's usage, in the order {@see AgentBudget::recordStep()} takes it. Cached input and
     * reasoning output are breakdowns the provider reports alongside the totals; the cost is the
     * gateway's `x-litellm-response-cost` header, null when it is missing or not a number.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: float|null} input, output, total, cached, reasoning, cost
     */
    private static function usageOf(CreateResponse $response): array
    {
        $cost = $response->meta()->custom->toArray()[self::COST_HEADER] ?? null;

        return [
            $response->usage->inputTokens ?? 0,
            $response->usage->outputTokens ?? 0,
            $response->usage->totalTokens ?? 0,
            $response->usage->inputTokensDetails->cachedTokens ?? 0,
            $response->usage->outputTokensDetails->reasoningTokens ?? 0,
            is_numeric($cost) ? (float) $cost : null,
        ];
    }

    /**
     * The payload replayed when the run must answer now: the conversation so
     * far, a raised token cap, and no further tools.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $input
     * @return array<string, mixed>
     */
    private static function forcedAnswerPayload(array $payload, array $input, int $maxTokens): array
    {
        $payload['input'] = $input;
        $payload['max_output_tokens'] = $maxTokens;
        if (isset($payload['tools'])) {
            $payload['tool_choice'] = 'none';
        }

        return $payload;
    }

    private static function latencyMs(float $startedAt): int
    {
        return (int) ((microtime(true) - $startedAt) * 1000);
    }
}
