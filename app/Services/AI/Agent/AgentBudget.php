<?php

declare(strict_types=1);

namespace App\Services\AI\Agent;

use Carbon\CarbonImmutable;

/**
 * The per-block ceiling on an agent run, and the running total it is measured
 * against. Tokens count across every step, including an aborted attempt that is
 * being retried, because they were billed. See
 * docs/decisions/narration-agents-on-openai-php.md.
 */
final class AgentBudget
{
    public const string REASON_STEPS = 'max_steps';

    public const string REASON_TOKENS = 'max_tokens';

    public const int ARGUMENTS_SUMMARY_LENGTH = 200;

    private int $steps = 0;

    private int $inputTokens = 0;

    private int $outputTokens = 0;

    private int $totalTokens = 0;

    private int $cachedTokens = 0;

    private int $reasoningTokens = 0;

    private float $costUsd = 0.0;

    private int $unpricedSteps = 0;

    /** @var list<array{tool: string, arguments_summary: string, duration_ms: int}> */
    private array $toolCalls = [];

    private readonly ?CarbonImmutable $deadlineAt;

    /**
     * @param  int  $deadlineSeconds  Wall-clock ceiling on the whole run; 0 leaves it unbounded.
     */
    public function __construct(
        private readonly int $maxSteps,
        private readonly int $maxTokens,
        int $deadlineSeconds = 0,
    ) {
        $this->deadlineAt = $deadlineSeconds > 0 ? CarbonImmutable::now()->addSeconds($deadlineSeconds) : null;
    }

    /**
     * @param  int|null  $maxSteps  Per-narrator step ceiling; null takes the global default.
     * @param  int|null  $deadlineCeilingSeconds  Optional shorter ceiling for a caller sharing a larger job deadline.
     */
    public static function fromConfig(?int $maxSteps = null, ?int $deadlineCeilingSeconds = null): self
    {
        $deadlineSeconds = config()->integer('ai.agent.deadline_seconds');
        if ($deadlineCeilingSeconds !== null) {
            $deadlineSeconds = min($deadlineSeconds, max(1, $deadlineCeilingSeconds));
        }

        return new self(
            $maxSteps ?? config()->integer('ai.agent.max_steps'),
            config()->integer('ai.agent.max_tokens'),
            $deadlineSeconds,
        );
    }

    /**
     * Whether the run has spent its wall clock and must not start another
     * Azure request.
     */
    public function deadlinePassed(): bool
    {
        return $this->deadlineAt !== null && CarbonImmutable::now()->greaterThanOrEqualTo($this->deadlineAt);
    }

    /**
     * Fold one model turn's usage into the run. `total` is trusted when the provider reports it;
     * `cached` and `reasoning` are subsets of input and output, so they are never added to the
     * totals. `$costUsd` is the gateway's reported cost for the turn; null counts the turn as unpriced.
     */
    public function recordStep(
        int $inputTokens,
        int $outputTokens,
        int $totalTokens,
        int $cachedTokens = 0,
        int $reasoningTokens = 0,
        ?float $costUsd = null,
    ): void {
        $this->steps++;
        $this->inputTokens += $inputTokens;
        $this->outputTokens += $outputTokens;
        $this->totalTokens += $totalTokens > 0 ? $totalTokens : $inputTokens + $outputTokens;
        $this->cachedTokens += $cachedTokens;
        $this->reasoningTokens += $reasoningTokens;

        if ($costUsd === null) {
            $this->unpricedSteps++;
        } else {
            $this->costUsd += $costUsd;
        }
    }

    /**
     * Whether the model may be offered its tools again. False makes the next
     * turn a forced answer rather than an error: a capped run still returns
     * narration, from whatever it managed to read.
     */
    public function allowsToolStep(): bool
    {
        return $this->exhaustedReason() === null;
    }

    /** Which ceiling was hit, or null while the run is still within budget. */
    public function exhaustedReason(): ?string
    {
        if ($this->steps >= $this->maxSteps) {
            return self::REASON_STEPS;
        }

        return $this->totalTokens >= $this->maxTokens ? self::REASON_TOKENS : null;
    }

    public function steps(): int
    {
        return $this->steps;
    }

    public function inputTokens(): int
    {
        return $this->inputTokens;
    }

    public function outputTokens(): int
    {
        return $this->outputTokens;
    }

    public function totalTokens(): int
    {
        return $this->totalTokens;
    }

    /** Input tokens served from the provider's prompt cache, billed at a discount. */
    public function cachedTokens(): int
    {
        return $this->cachedTokens;
    }

    /** Output tokens spent on reasoning rather than the answer, billed as output. */
    public function reasoningTokens(): int
    {
        return $this->reasoningTokens;
    }

    /** USD the gateway reported across the run's priced steps. */
    public function costUsd(): float
    {
        return $this->costUsd;
    }

    /** Steps whose response carried no cost, so {@see self::costUsd()} under-counts the run. */
    public function unpricedSteps(): int
    {
        return $this->unpricedSteps;
    }

    /**
     * Fold one executed tool call into the run's trace. `$arguments` is the raw
     * JSON the model sent, truncated to {@see self::ARGUMENTS_SUMMARY_LENGTH} —
     * enough to tell two calls of the same tool apart without storing a payload
     * per row.
     */
    public function recordToolCall(string $tool, string $arguments, int $durationMs): void
    {
        $this->toolCalls[] = [
            'tool' => $tool,
            'arguments_summary' => mb_substr($arguments, 0, self::ARGUMENTS_SUMMARY_LENGTH),
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Every tool call the run made, in order.
     *
     * @return list<array{tool: string, arguments_summary: string, duration_ms: int}>
     */
    public function toolCalls(): array
    {
        return $this->toolCalls;
    }
}
