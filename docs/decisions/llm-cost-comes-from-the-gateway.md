---
title: LLM cost comes from the gateway
description: Each metered call stores the USD cost tokengate reports for it; the hand-kept price map is gone, and past rows were backfilled from its last rates.
tags: [decision, ai]
status: accepted
reviewed: 2026-11-30
code_refs:
  - app/Services/AI/Agent/AgentLoop.php
  - app/Services/AI/Agent/AgentBudget.php
  - app/Actions/AI/RecordTokenUsageAction.php
  - app/Services/AI/TokenUsageQuery.php
  - database/migrations/analytics/2026_11_30_100000_add_cost_usd_to_ai_token_usages_table.php
---

# LLM cost comes from the gateway

**Status:** Accepted (2026-11-30)

## Context

Every call goes through tokengate ([[llm-calls-go-through-tokengate]]), which prices each request itself and returns that price in the `x-litellm-response-cost` response header. temari priced calls a second time from a hand-kept per-1M rate map in `config/azure_openai.php`, so two sources could disagree, and a rate change needed a temari deploy. The owner settled on recording the gateway's figure instead (issue #2531).

## Decision

- **Cost is stored per call.** `ai_token_usages.cost_usd` holds what tokengate reported. [AgentLoop::usageOf()](app/Services/AI/Agent/AgentLoop.php) reads the header on each turn, [AgentBudget::costUsd()](app/Services/AI/Agent/AgentBudget.php) sums the run's turns, and [RecordTokenUsageAction](app/Actions/AI/RecordTokenUsageAction.php) writes the sum.
- **A missing cost alerts.** A turn without a numeric header counts in `AgentBudget::unpricedSteps()`. The row is still written with the turns that were priced, and `MaintainerAlerter::meteringFailed()` fires, so a gap shows instead of reading as $0.
- **Every spend read sums the column.** [TokenUsageQuery::dailyCost()](app/Services/AI/TokenUsageQuery.php) feeds the per-athlete and replay caps, the spend digest and the Pulse cards, and the /devtools/narration reads `SUM(cost_usd)`.
- **The price map is gone.** `LlmCostCalculator` and `azure_openai.prices` were deleted, along with the per-1M rate column on the deployment table.
- **History was backfilled from frozen rates.** The migration copies the map's last rates for `nuki-5.2`/`smart` and `nuki-5.4-mini`/`fast` into itself and prices every existing row with the old formula, cached input clamped to the prompt count. Rows of any other model keep 0, which is what they cost before.

## Consequences

- **Enables:** one source of truth for spend, shared with tokengate's own budget and logs, and no rate upkeep in temari.
- **Costs:** switching back to direct Azure is no longer env-only. Azure sends no cost header, so every call would alert and record a cost of 0 until temari priced calls again.
- **Gotchas:** openai-php drops a custom header whose value is the string `"0"`, so a reported cost of exactly `"0"` reads as missing. The migration's rates are frozen inputs, not live config: editing them later would not re-price anything.

## See also

- [[llm-calls-go-through-tokengate]] — the gateway this reads from
- [[idempotent-dispatch-cost-ceiling]] — the daily ceiling, now summed from the stored cost
- [[analytics-db]] — where `ai_token_usages` lives
