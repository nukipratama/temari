---
title: LLM calls go through the tokengate gateway
description: Narration reaches Azure OpenAI through the owner's tokengate LiteLLM gateway on the same host, over a shared Docker network, with the unchanged openai-php client.
tags: [decision, ai]
status: accepted
reviewed: 2026-11-29
code_refs:
  - app/Services/AI/LlmClient.php
  - config/llm.php
  - compose.prod.yaml
---

# LLM calls go through the tokengate gateway

**Status:** Accepted (2026-11-29)

> **Fact update, 2026-11-30.** The decision stands. Cost is no longer priced from `azure_openai.prices`, which is gone: each row stores the cost tokengate reports, so going back to direct Azure is no longer env-only; see [[llm-cost-comes-from-the-gateway]].

> **Fact update, 2026-12-01.** The decision stands. tokengate no longer falls back from `smart` to `fast` for temari: both keys carry `disable_fallbacks: true`, so a `smart` call that errors returns the error instead of being served by the cheaper model, and the Gotchas' fallback note covers only earlier rows.

## Context

The owner runs tokengate, a LiteLLM proxy that holds the only Azure OpenAI key, issues one key per project and environment with a spend budget, and logs every request. It runs on the same homelab host as temari's prod stack and is published on the host's loopback and on the owner's tailnet. Inside a container, loopback is the container itself, and tailnet names don't resolve.

## Decision

temari sends every LLM call to tokengate instead of to Azure.

- **No client change.** LiteLLM serves `/openai/v1/responses` and accepts the `api-key` header, so [AzureOpenAIClient::client()](app/Services/AI/LlmClient.php) works unchanged. Only the env values differ: `AZURE_OPENAI_URI` is tokengate, `AZURE_OPENAI_API_KEY` is temari's tokengate key, and deployments are tokengate's aliases `fast` and `smart`.
- **Prod reaches it over a shared Docker network.** The app tier in [compose.prod.yaml](compose.prod.yaml) joins the external `tokengate` network, which tokengate creates and where it exposes only its ingress, and calls `http://tokengate:4000`. tokengate must be up before a temari deploy.
- **Local dev reaches it over the tailnet**, with the `temari-dev` key. That key is live, so the local `.env` keeps it blank like every other live key: the owner pastes it for a run and blanks it again.
- **Keys:** service-account keys under a tokengate team `temari`, limited to `smart` and `fast`: `temari-prod` with a $2/day budget and `temari-dev` with $1/day. temari's own ceilings are separate, and the app-wide default ($5/day) sits above tokengate's $2/day, so tokengate's budget binds first unless the prod ceiling is set below it.
- **Cost:** metering still records the requested name, now `fast` or `smart`, and [config/azure_openai.php](config/llm.php) `prices` carries both aliases at their deployments' rates.

## Consequences

- **Enables:** one place to see, cap and log temari's spend next to the owner's other projects, and no Azure key in temari's env.
- **Costs:** tokengate is now on the narration path. When it's down, calls fail as connection errors and the existing transient retry and config breaker handle them. A spent tokengate budget fails calls with a terminal 422 until tokengate resets it. The block fails and goes through the bounded self-heal and dead-letter, instead of degrading to rule-based the way temari's own ceiling does.
- **Gotchas:** tokengate falls back from `smart` to `fast`, so a `smart` row may have been served by the cheaper model and its estimate overstates. Going back to direct Azure is an env-only change: the Azure host, key and deployment names, whose prices are still listed.

## See also

- [[azure-openai-routing]] — per-narrator routing, unchanged except that the names are aliases
- [[narration-agents-on-openai-php]] — the client seam this rides on
