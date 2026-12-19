---
title: Each narrator's tier is reviewed config, with no default and no env override
description: config/azure_openai.php maps every LLM kind to the gateway tier smart or fast; an unmapped kind throws, and the per-narrator deployment env vars are gone.
tags: [decision, ai]
status: accepted
reviewed: 2026-12-01
code_refs:
  - config/llm.php
  - app/Services/AI/LlmClient.php
  - app/Services/AI/StructuredChatCaller.php
  - app/Services/AI/SelfHealer.php
  - tests/Unit/Services/AI/Narrators/NarratorsCoverageTest.php
---

> **Clamp voice superseded (noted 2026-12-07) by [[the-clamp-line-is-rule-based]].** `plan_clamp_voice` has no tier any more; the line is rule-based.

> **Card flavor retired (noted 2026-12-14) by [[the-card-has-no-narrated-flavor]].** `card_flavor` has no tier any more; nothing narrates it.

# Each narrator's tier is reviewed config, with no default and no env override

**Status:** Accepted (decided 2026-12-01)

> Supersedes [[azure-openai-routing]], whose "tune per kind by editing env, with no deploy" and "every entry defaults to the primary" no longer hold.

## Context

[[llm-calls-go-through-tokengate]] turned the deployment names into two gateway aliases, `fast` and `smart`, and tokengate maps each alias to an Azure deployment. That left temari's nine per-narrator `AZURE_OPENAI_*_DEPLOYMENT` env vars choosing between two values, each defaulting to a tenth `AZURE_OPENAI_DEPLOYMENT`. A prompt is tuned to a tier, so a tier change needs the same review as a prompt change, and an env edit on the host skips it. The default also hid mistakes: an unset or renamed key silently ran a narrator on the primary model.

## Decision

[config/azure_openai.php](config/llm.php) `narrators` maps every LLM kind to a plain `smart` or `fast`, with no `env()` read. There is no default tier and no override, and the `azure_openai.deployment` key and every `AZURE_OPENAI_*_DEPLOYMENT` env var are gone.

[AzureOpenAIClient::deploymentFor()](app/Services/AI/LlmClient.php) returns the mapped tier, sent as the request body's `model`, and throws a `LogicException` naming the kind when it has none. [StructuredChatCaller](app/Services/AI/StructuredChatCaller.php) is its only caller and always passes a kind.

Prod's map, which differs from [[azure-openai-routing]]: `post_run_speech`, `weekly_recap`, `monthly_recap`, `profile_voice` and `trend_read` run on `smart`; `briefing_mascot_voice`, `card_flavor`, `run_question`, `plan_clamp_voice` and the self-heal `budget_probe` run on `fast`. The exact map lives in config.

A test derives the kinds from the code, the narrators' `kind:` arguments and `SelfHealer::BUDGET_PROBE_KIND`, and fails both when a kind has no tier and when the map lists a kind no code uses. Each narrator's test asserts the tier it sends as the request `model`.

`NarrationGate`'s "unconfigured" check keeps reading the URI and the key only.

## Consequences

- **Enables:** a model change is a reviewed diff, and a new narrator cannot ship without a tier, since its call throws and the coverage test fails.
- **Costs:** changing a tier needs a deploy. Spend per tier is read in tokengate; `ai_token_usages.model` now stores the tier, not a deployment name.
- **Gotchas:** removing the env keys from a host's env file is a manual step after this deploys, and an old value left there is ignored.

## See also

- [[azure-openai-routing]] — the decision this supersedes
- [[llm-calls-go-through-tokengate]] — why the values are aliases
- [[ai-pipeline]] — the narrator pipeline these tiers serve
