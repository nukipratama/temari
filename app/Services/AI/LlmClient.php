<?php

declare(strict_types=1);

namespace App\Services\AI;

use GuzzleHttp\Client;
use LogicException;
use OpenAI;
use OpenAI\Contracts\ClientContract;

class LlmClient
{
    public function client(): ClientContract
    {
        $endpoint = rtrim(config()->string('llm.uri'), '/');
        $timeout = config()->integer('llm.timeout');

        $factory = OpenAI::factory()
            ->withHttpHeader('api-key', config()->string('llm.api_key'))
            // Azure's OpenAI-compatible v1 GA surface needs no api-version; the
            // deployment is selected by the request body's `model` field.
            ->withHttpHeader('User-Agent', 'Temari/1.0');

        if ($endpoint !== '') {
            $factory = $factory->withBaseUri("{$endpoint}/openai/v1");
        }
        if ($timeout > 0) {
            $factory = $factory->withHttpClient(new Client(['timeout' => $timeout]));
        }

        return $factory->make();
    }

    public function deploymentFor(string $kind): string
    {
        $tier = config("llm.narrators.{$kind}");

        if (! is_string($tier) || $tier === '') {
            throw new LogicException("No gateway tier is mapped for LLM kind [{$kind}] in config/llm.php.");
        }

        return $tier;
    }
}
