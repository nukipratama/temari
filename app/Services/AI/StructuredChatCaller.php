<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Services\AI\Agent\AgentToolbox;
use Closure;
use App\Actions\AI\RecordTokenUsageAction;
use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\RejectedOutputException;
use App\Exceptions\AI\UnavailableException;
use App\Services\AI\Agent\AgentBudget;
use App\Services\AI\Agent\AgentLoop;
use App\Services\AI\Narrators\NarratorContinuity;
use Illuminate\Support\Facades\Log;
use JsonException;
use OpenAI\Responses\Responses\CreateResponse;

/**
 * Thin shared wrapper around the LLM Responses API call: the request, structured-JSON
 * decoding, logging and exception mapping every narrator otherwise duplicates.
 *
 * With a toolbox on the options the same call becomes an agent run bounded by {@see AgentBudget};
 * the content-filter strip-retry, truncation retry, exception taxonomy and metering hold across the
 * whole run, and the metering row sums it.
 */
final readonly class StructuredChatCaller
{
    /**
     * Hard ceiling for the truncation retry's bumped token cap, so a runaway
     * schema can't balloon a single block's cost.
     */
    private const int MAX_RETRY_OUTPUT_TOKENS = 4000;

    public function __construct(
        private LlmClient $llm,
        private RecordTokenUsageAction $recordUsage,
        private AgentLoop $loop,
        private NarrationOrigin $origin,
        private NarratedAnalysis $narrated,
    ) {
    }

    /**
     * @param  list<string>  $requiredKeys
     * @param  array<string, mixed>  $context
     * @param  array<string, array<string, mixed>>|null  $propertySchema  Per-key JSON-schema override for a required key whose value is not a plain string (e.g. a list of claim objects). A key absent here defaults to {"type": "string"}.
     * @return array<string, mixed>
     */
    public function call(
        string $kind,
        string $systemPrompt,
        array $context,
        string $schemaName,
        array $requiredKeys,
        ?ChatCallOptions $options = null,
        ?array $propertySchema = null,
    ): array {
        $options ??= new ChatCallOptions();
        $startedAt = microtime(true);
        $effectiveMaxTokens = $options->maxTokens ?? config()->integer('llm.max_completion_tokens');
        $deployment = $this->llm->deploymentFor($kind);
        $toolbox = $options->toolbox instanceof AgentToolbox && ! $options->toolbox->isEmpty() ? $options->toolbox : null;
        $budget = AgentBudget::fromConfig($options->maxSteps, $options->deadlineSeconds);

        $payload = [
            'model' => $deployment,
            'input' => [
                ['role' => 'system', 'content' => TemariPersona::systemPrompt()."\n\n".$systemPrompt],
                ['role' => 'user', 'content' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
            'max_output_tokens' => $effectiveMaxTokens,
            // Keyed on the narrator, never the user: the cacheable prefix is
            // byte-identical for everyone who calls it, and Azure already scopes
            // its cache per deployment, so this must not encode a model either.
            'prompt_cache_key' => $kind,
            'text' => ['format' => self::textFormat($schemaName, $requiredKeys, $propertySchema)],
        ];

        if ($options->temperature !== null) {
            $payload['temperature'] = $options->temperature;
        }

        if ($toolbox instanceof AgentToolbox) {
            $payload['tools'] = $toolbox->definitions();
        }

        // Everything below can throw after tokens have been billed, so the meter
        // runs in a finally; the daily cost ceiling reads the table it writes.
        $response = null;

        try {
            try {
                [$response, $input] = $this->loop->converse($kind, $payload, $toolbox, $budget, $startedAt);
            } catch (ContentFilterException $e) {
                // A stored continuity line fed back as input can trip Azure's
                // filter: strip the continuity keys and retry once, restarting
                // from the two base messages but keeping the budget, since the
                // tokens already burned were billed. If the retry still
                // content-filters, let it propagate.
                $strippedKeys = array_values(array_intersect(NarratorContinuity::CONTEXT_KEYS, array_keys($context)));
                if ($strippedKeys === []) {
                    throw $e;
                }

                $context = array_diff_key($context, array_flip(NarratorContinuity::CONTEXT_KEYS));
                $payload['input'][1]['content'] = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

                Log::info('narrator.ai.content_filter_retry', [
                    'kind' => $kind,
                    'stripped_keys' => $strippedKeys,
                ]);

                [$response, $input] = $this->loop->converse($kind, $payload, $toolbox, $budget, $startedAt);
            }

            // Truncated structured output is unparseable, so retry once at a higher
            // token cap, bounded by self::MAX_RETRY_OUTPUT_TOKENS. The retry replays
            // the conversation as it stands and forbids further tools, so the extra
            // budget buys the answer rather than another read.
            if (self::isTruncated($response)) {
                $retryMaxTokens = min((int) ceil($effectiveMaxTokens * 1.5), self::MAX_RETRY_OUTPUT_TOKENS);
                if ($retryMaxTokens > $effectiveMaxTokens) {
                    Log::warning('narrator.ai.truncated_retry', [
                        'kind' => $kind,
                        'max_output_tokens' => $effectiveMaxTokens,
                        'retry_max_output_tokens' => $retryMaxTokens,
                    ]);
                    $effectiveMaxTokens = $retryMaxTokens;
                    $response = $this->loop->forceAnswer($kind, $payload, $input, $effectiveMaxTokens, $budget, $startedAt);
                }
            }

            $decoded = $this->decoded($response, $requiredKeys, $propertySchema);

            // A narrator's own contract, checked after the schema's. The rewrite
            // replays the conversation with tools forbidden, so it costs one turn
            // and re-reads nothing.
            if ($options->validator instanceof Closure) {
                $complaint = ($options->validator)($decoded);

                if ($complaint !== null) {
                    Log::warning('narrator.ai.rejected_output', [
                        'kind' => $kind,
                        'complaint' => $complaint,
                        'output' => $response->outputText,
                    ]);

                    $input[] = ['role' => 'assistant', 'content' => (string) $response->outputText];
                    $input[] = ['role' => 'user', 'content' => $complaint];

                    $response = $this->loop->forceAnswer($kind, $payload, $input, $effectiveMaxTokens, $budget, $startedAt);
                    $decoded = $this->decoded($response, $requiredKeys, $propertySchema);
                    $complaint = ($options->validator)($decoded);

                    if ($complaint !== null) {
                        $keep = $options->keepOnSecondRejection instanceof Closure
                            ? ($options->keepOnSecondRejection)($decoded)
                            : $options->keepOnSecondRejection;

                        if (! $keep) {
                            throw new RejectedOutputException('LLM structured output rejected twice: '.$complaint);
                        }

                        Log::warning('narrator.ai.rejected_output_kept', [
                            'kind' => $kind,
                            'complaint' => $complaint,
                        ]);
                    }
                }
            }

            $truncated = self::isTruncated($response);

            if ($truncated) {
                Log::warning('narrator.ai.truncated', [
                    'kind' => $kind,
                    'output_tokens' => $budget->outputTokens(),
                    'max_output_tokens' => $effectiveMaxTokens,
                ]);
            }

            Log::info('narrator.ai.call', [
                'kind' => $kind,
                'status' => NarratorCallStatus::Ok->value,
                'latency_ms' => self::latencyMs($startedAt),
                'truncated' => $truncated,
                'steps' => $budget->steps(),
                'usage' => [
                    'input' => $budget->inputTokens(),
                    'output' => $budget->outputTokens(),
                    'total' => $budget->totalTokens(),
                    'cached' => $budget->cachedTokens(),
                    'reasoning' => $budget->reasoningTokens(),
                ],
            ]);

            return $decoded;
        } finally {
            $this->meter($kind, $budget, $deployment, $startedAt, $response, $options->userId);
        }
    }

    /**
     * The structured payload the run produced, or a terminal failure explaining
     * why it could not be read.
     *
     * @param  list<string>  $requiredKeys
     * @param  array<string, array<string, mixed>>|null  $propertySchema
     * @return array<string, mixed>
     */
    private function decoded(CreateResponse $response, array $requiredKeys, ?array $propertySchema): array
    {
        try {
            $decoded = json_decode($response->outputText ?? '', true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnavailableException('LLM returned non-JSON: '.$e->getMessage());
        }

        if (! is_array($decoded)) {
            throw new UnavailableException('LLM structured output not an object');
        }

        $keptEmoji = false;
        $decoded = self::withOneEmoji($decoded, $keptEmoji);

        /** @var array<string, mixed> $decoded */
        $missingLabel = $this->missingKeyLabel($decoded, $requiredKeys, $propertySchema);
        if ($missingLabel !== null) {
            throw new UnavailableException("LLM structured output missing {$missingLabel}");
        }

        return $decoded;
    }

    private static function withOneEmoji(mixed $value, bool &$kept): mixed
    {
        if (is_array($value)) {
            $capped = [];
            foreach ($value as $key => $item) {
                $capped[$key] = self::withOneEmoji($item, $kept);
            }

            return $capped;
        }

        if (! is_string($value)) {
            return $value;
        }

        $removed = "\u{E000}";
        $pictograph = '[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B50}\x{2B55}\x{2B1B}\x{2B1C}\x{231A}\x{231B}\x{23E9}-\x{23F3}\x{23F8}-\x{23FA}]';
        $modifiers = '[\x{FE0E}\x{FE0F}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]*';
        $base = '(?:[\x{1F1E6}-\x{1F1FF}]{2}|'.$pictograph.')';
        $glyph = $base.$modifiers.'(?:\x{200D}'.$base.$modifiers.')*';
        $keycap = '[0-9#*]\x{FE0F}?\x{20E3}';

        $marked = preg_replace_callback(
            "/(?<emoji>{$glyph}|{$keycap})|[\x{FE0E}\x{FE0F}\x{20E3}]/u",
            static function (array $match) use (&$kept, $removed): string {
                if (($match['emoji'] ?? '') === '') {
                    return '';
                }

                if (! $kept) {
                    $kept = true;

                    return $match[0];
                }

                return $removed;
            },
            $value,
        ) ?? $value;

        return preg_replace_callback(
            "/[ \t]*(?:{$removed}[ \t]*)+/u",
            static function (array $match) use ($marked): string {
                [$text, $offset] = $match[0];
                $next = $marked[$offset + strlen($text)] ?? '';

                if ($offset === 0 || $marked[$offset - 1] === "\n" || $next === '' || str_contains(".,;:!?)\n", $next)) {
                    return '';
                }

                return trim($text, " \t") === $text ? '' : ' ';
            },
            $marked,
            flags: PREG_OFFSET_CAPTURE,
        ) ?? $marked;
    }

    /**
     * Write the run's usage: the whole run's, not the last turn's, since a tool
     * loop bills every step and so does each retry.
     *
     * Called from a finally, so it also fires when the run threw after burning
     * turns. A run with no completed turn has nothing to report and is skipped.
     */
    private function meter(
        string $kind,
        AgentBudget $budget,
        string $deployment,
        float $startedAt,
        ?CreateResponse $response,
        ?int $userId,
    ): void {
        if ($budget->steps() === 0) {
            return;
        }

        ($this->recordUsage)(
            kind: $kind,
            usage: $budget,
            model: $deployment,
            latencyMs: self::latencyMs($startedAt),
            truncated: $response instanceof CreateResponse && self::isTruncated($response),
            userId: $userId,
            origin: $this->origin->current(),
            analysisId: $this->narrated->current(),
            runQuestionId: $this->narrated->currentRunQuestion(),
        );
    }


    private static function isTruncated(CreateResponse $response): bool
    {
        return $response->status === LlmResponseStatus::Incomplete->value
            && $response->incompleteDetails?->reason === 'max_output_tokens';
    }


    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<string>  $requiredKeys
     * @param  array<string, array<string, mixed>>|null  $propertySchema
     */
    private function missingKeyLabel(array $decoded, array $requiredKeys, ?array $propertySchema): ?string
    {
        $missing = [];
        foreach ($requiredKeys as $key) {
            if (! isset($decoded[$key]) || ! self::matchesPropertyType($decoded[$key], $propertySchema[$key] ?? null)) {
                $missing[] = $key;
            }
        }

        if ($missing === []) {
            return null;
        }

        return count($requiredKeys) === 1 ? $missing[0] : 'required fields';
    }

    /**
     * Whether a decoded value matches the shape its schema override declares.
     * Every required key defaults to a plain string; a key overridden to
     * `type: array` (e.g. a claims list) is checked as an array instead.
     *
     * @param  array<string, mixed>|null  $schema
     */
    private static function matchesPropertyType(mixed $value, ?array $schema): bool
    {
        return ($schema['type'] ?? 'string') === 'array' ? is_array($value) : is_string($value);
    }

    /**
     * The Responses API structured-output format (text.format): json_schema with
     * the fields flattened, unlike chat completions' nested `json_schema` wrapper.
     *
     * @param  list<string>  $requiredKeys
     * @param  array<string, array<string, mixed>>|null  $propertySchema
     * @return array{type: string, name: string, strict: bool, schema: array<string, mixed>}
     */
    private static function textFormat(string $schemaName, array $requiredKeys, ?array $propertySchema): array
    {
        $properties = [];
        foreach ($requiredKeys as $key) {
            $properties[$key] = $propertySchema[$key] ?? ['type' => 'string'];
        }

        return [
            'type' => 'json_schema',
            'name' => $schemaName,
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $properties,
                'required' => $requiredKeys,
            ],
        ];
    }

    private static function latencyMs(float $startedAt): int
    {
        return (int) ((microtime(true) - $startedAt) * 1000);
    }
}
