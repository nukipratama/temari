<?php

declare(strict_types=1);

use App\Exceptions\AI\ContentFilterException;
use App\Exceptions\AI\GatewayBudgetExceededException;
use App\Exceptions\AI\TransientUpstreamException;
use App\Exceptions\AI\UnavailableException;
use App\Services\AI\LlmFailureMapper;
use GuzzleHttp\Psr7\Response as Psr7Response;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Exceptions\ServerException;
use OpenAI\Exceptions\TransporterException;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * @param  array<string, string>  $extra
 * @param  array<string, string>  $headers
 */
function llmError(int $status, string $message = 'boom', array $extra = [], array $headers = []): ErrorException
{
    return new ErrorException(
        ['message' => $message, 'type' => 'invalid_request_error'] + $extra,
        new Psr7Response($status, $headers),
    );
}

function retryAfterOf(Throwable $e): ?int
{
    return $e instanceof TransientUpstreamException ? $e->retryAfterSeconds : throw $e;
}

function transporterFailure(string $message = 'read timed out'): TransporterException
{
    return new TransporterException(new class ($message) extends RuntimeException implements ClientExceptionInterface {});
}

// ── content filter ────────────────────────────────────────────────────

it('maps an error carrying the content_filter code to a ContentFilterException', function (): void {
    $mapped = LlmFailureMapper::map(llmError(400, 'blocked', ['code' => 'content_filter']));

    expect($mapped)->toBeInstanceOf(ContentFilterException::class)
        ->and($mapped->getMessage())->toBe('LLM call failed: blocked');
});

it('maps a content-filter prose message with no code to a ContentFilterException', function (): void {
    $mapped = LlmFailureMapper::map(llmError(400, 'The response was filtered due to Azure OpenAI content management policy.'));

    expect($mapped)->toBeInstanceOf(ContentFilterException::class);
});

it('detects the content_filter substring in the message as a fallback', function (): void {
    expect(LlmFailureMapper::map(llmError(400, 'rejected: CONTENT_FILTER triggered')))
        ->toBeInstanceOf(ContentFilterException::class);
});

it('never treats a non-ErrorException as a content filter', function (): void {
    expect(LlmFailureMapper::map(new RuntimeException('content management policy')))
        ->toBeInstanceOf(UnavailableException::class);
});

it('detects the ContentPolicyViolationError prefix tokengate adds to a filtered call', function (): void {
    $mapped = LlmFailureMapper::map(llmError(400, 'litellm.ContentPolicyViolationError: The prompt was rejected.', ['code' => '400']));

    expect($mapped)->toBeInstanceOf(ContentFilterException::class);
});

it('matches the ContentPolicyViolationError prefix case-insensitively', function (): void {
    expect(LlmFailureMapper::map(llmError(400, 'litellm.contentpolicyviolationerror: rejected', ['code' => '400'])))
        ->toBeInstanceOf(ContentFilterException::class);
});

it('keeps the original throwable as the previous exception', function (): void {
    $original = llmError(400, 'blocked', ['code' => 'content_filter']);

    expect(LlmFailureMapper::map($original)->getPrevious())->toBe($original);
});

// ── transient vs terminal ─────────────────────────────────────────────

it('maps a RateLimitException to a transient failure carrying Retry-After', function (): void {
    $mapped = LlmFailureMapper::map(new RateLimitException(new Psr7Response(429, ['Retry-After' => '17'])));

    expect($mapped)->toBeInstanceOf(TransientUpstreamException::class)
        ->and(retryAfterOf($mapped))->toBe(17);
});

it('leaves Retry-After null when the header is absent', function (): void {
    expect(retryAfterOf(LlmFailureMapper::map(new RateLimitException(new Psr7Response(429)))))->toBeNull();
});

it('leaves Retry-After null when the header is an HTTP date rather than delta-seconds', function (): void {
    $mapped = LlmFailureMapper::map(new RateLimitException(new Psr7Response(429, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'])));

    expect(retryAfterOf($mapped))->toBeNull();
});

it('maps a ServerException to a transient failure', function (): void {
    expect(LlmFailureMapper::map(new ServerException(new Psr7Response(503))))
        ->toBeInstanceOf(TransientUpstreamException::class);
});

it('maps an ErrorException carrying a 429 to a transient failure with its Retry-After', function (): void {
    $mapped = LlmFailureMapper::map(llmError(429, 'slow down', [], ['Retry-After' => '5']));

    expect($mapped)->toBeInstanceOf(TransientUpstreamException::class)
        ->and(retryAfterOf($mapped))->toBe(5);
});

it('maps an ErrorException carrying a 5xx to a transient failure', function (): void {
    expect(LlmFailureMapper::map(llmError(502)))->toBeInstanceOf(TransientUpstreamException::class);
});

it('maps a TransporterException to a transient failure with no delay', function (): void {
    $mapped = LlmFailureMapper::map(transporterFailure());

    expect($mapped)->toBeInstanceOf(TransientUpstreamException::class)
        ->and(retryAfterOf($mapped))->toBeNull();
});

it('keeps a permanent 4xx terminal', function (): void {
    expect(LlmFailureMapper::map(llmError(400, 'bad request')))->toBeInstanceOf(UnavailableException::class);
});

it('keeps an unrecognised throwable terminal', function (): void {
    expect(LlmFailureMapper::map(new RuntimeException('who knows')))->toBeInstanceOf(UnavailableException::class);
});

// ── config/auth failures ──────────────────────────────────────────────

it('counts a 401 as a config/auth failure', function (): void {
    expect(LlmFailureMapper::isConfigAuthFailure(llmError(401)))->toBeTrue();
});

it('counts a 403 as a config/auth failure', function (): void {
    expect(LlmFailureMapper::isConfigAuthFailure(llmError(403)))->toBeTrue();
});

it('counts a connection/DNS failure as a config/auth failure', function (): void {
    expect(LlmFailureMapper::isConfigAuthFailure(transporterFailure('could not resolve host')))->toBeTrue();
});

it('does not count a 429 or a 500 as a config/auth failure', function (): void {
    expect(LlmFailureMapper::isConfigAuthFailure(llmError(429)))->toBeFalse()
        ->and(LlmFailureMapper::isConfigAuthFailure(llmError(500)))->toBeFalse();
});

it('does not count an arbitrary throwable as a config/auth failure', function (): void {
    expect(LlmFailureMapper::isConfigAuthFailure(new RuntimeException('nope')))->toBeFalse();
});

// ── output-side content filter (200 + incomplete) ─────────────────────

it('flags a 200 response marked incomplete for content_filter', function (): void {
    expect(LlmFailureMapper::isOutputContentFiltered(fakeLlmResponse('', 'incomplete', 'content_filter')))->toBeTrue();
});

it('does not flag a length-truncated incomplete response as output-filtered', function (): void {
    expect(LlmFailureMapper::isOutputContentFiltered(fakeLlmResponse('{}', 'incomplete', 'max_output_tokens')))->toBeFalse();
});

it('does not flag a completed response as output-filtered', function (): void {
    expect(LlmFailureMapper::isOutputContentFiltered(fakeLlmResponse('{}')))->toBeFalse();
});

// ── gateway budget refusal ────────────────────────────────────────────

it('maps tokengate\'s budget refusal to its own exception, neither transient nor terminal', function (): void {
    $refusal = gatewayBudgetRefusal();
    $mapped = LlmFailureMapper::map($refusal);

    expect($mapped)->toBeInstanceOf(GatewayBudgetExceededException::class)
        ->and($mapped)->not->toBeInstanceOf(UnavailableException::class)
        ->and($mapped)->not->toBeInstanceOf(TransientUpstreamException::class)
        ->and($mapped->getPrevious())->toBe($refusal);
});

it('matches the budget refusal by its error type, not its message', function (): void {
    expect(LlmFailureMapper::map(llmError(422, 'Budget has been exceeded! Key=x')))
        ->toBeInstanceOf(UnavailableException::class);
});

it('does not count a budget refusal as a config/auth failure', function (): void {
    expect(LlmFailureMapper::isConfigAuthFailure(gatewayBudgetRefusal()))->toBeFalse();
});
