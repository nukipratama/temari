<?php

declare(strict_types=1);

use App\Services\AI\LlmClient;
use OpenAI\Contracts\ClientContract;
use OpenAI\ValueObjects\Transporter\BaseUri;
use OpenAI\ValueObjects\Transporter\QueryParams;

beforeEach(function (): void {
    config()->set('llm.api_key', 'fake');
    config()->set('llm.timeout', 8);
    config()->set('llm.uri', 'https://my-res.openai.azure.com');
});

// ── client() ─────────────────────────────────────────────────────────────

it('builds an openai client for the v1 endpoint', function (): void {
    expect(new LlmClient()->client())->toBeInstanceOf(ClientContract::class);
});

it('builds an openai client when the endpoint is empty (no baseUri)', function (): void {
    config()->set('llm.uri', '');

    expect(new LlmClient()->client())->toBeInstanceOf(ClientContract::class);
});

it('builds an openai client with no custom http client when timeout is 0', function (): void {
    config()->set('llm.timeout', 0);

    expect(new LlmClient()->client())->toBeInstanceOf(ClientContract::class);
});

it('targets the v1 GA surface with no api-version query parameter', function (): void {
    $client = new LlmClient()->client();

    $transporter = new ReflectionProperty($client, 'transporter')->getValue($client);
    expect($transporter)->toBeObject();
    assert(is_object($transporter));
    $baseUri = new ReflectionProperty($transporter, 'baseUri')->getValue($transporter);
    $queryParams = new ReflectionProperty($transporter, 'queryParams')->getValue($transporter);
    expect($baseUri)->toBeInstanceOf(BaseUri::class)
        ->and($queryParams)->toBeInstanceOf(QueryParams::class);
    assert($baseUri instanceof BaseUri && $queryParams instanceof QueryParams);

    expect($baseUri->toString())->toBe('https://my-res.openai.azure.com/openai/v1/')
        ->and($queryParams->toArray())->not->toHaveKey('api-version');
});

// ── deploymentFor(): the tier mapped to the kind, never a fallback ────────

it('returns the tier mapped to the kind', function (string $tier): void {
    config()->set('llm.narrators.briefing', $tier);

    expect(new LlmClient()->deploymentFor('briefing'))->toBe($tier);
})->with(['smart', 'fast']);

it('throws naming the kind when it has no tier', function (): void {
    expect(fn (): string => new LlmClient()->deploymentFor('no-such-kind'))
        ->toThrow(LogicException::class, 'no-such-kind');
});

it('throws for a kind whose tier is empty', function (): void {
    config()->set('llm.narrators.briefing', '');

    expect(fn (): string => new LlmClient()->deploymentFor('briefing'))
        ->toThrow(LogicException::class, 'briefing');
});
