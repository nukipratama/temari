---
title: tokengate's key budget is the app-wide cap
description: The app-wide daily ceiling is deleted; a budget refusal from tokengate pauses narration app-wide, serves every block rule-based, alerts once, and lifts when an hourly probe is not refused.
tags: [decision, ai, cost]
status: accepted
reviewed: 2026-12-01
code_refs:
  - app/Services/AI/AzureFailureMapper.php
  - app/Exceptions/AI/GatewayBudgetExceededException.php
  - app/Services/AI/GatewayBudgetPause.php
  - app/Services/AI/Agent/AgentLoop.php
  - app/Services/AI/NarrationGate.php
  - app/Jobs/AI/AnalyzeBaseJob.php
  - app/Jobs/AI/AnswerRunQuestionJob.php
  - app/Services/AI/SelfHealer.php
  - app/Console/Commands/AI/SelfHealCommand.php
  - app/Services/Ops/MaintainerAlerter.php
  - app/Services/AI/TokenUsageReport.php
  - resources/js/components/narration/TodayPanel.tsx
  - resources/js/components/narration/FaultStrip.tsx
---

# tokengate's key budget is the app-wide cap

**Status:** Accepted (decided 2026-11-30, built 2026-12-01). Supersedes
[[app-wide-ceiling-above-the-per-athlete-one]].

## Context

Every LLM call goes through tokengate ([[llm-calls-go-through-tokengate]]), and temari stores the
cost tokengate reports for each one ([[llm-cost-comes-from-the-gateway]]). The `temari-prod` key
carries its own budget there, and homeward watches it and warns at 80%. temari's own app-wide
ceiling, `daily_cost_ceiling_total`, summed the same spend against a second figure, so two systems
held the same limit and could disagree about it.

A spent key is refused before tokengate calls Azure, so the refusal costs nothing. Measured on
LiteLLM v1.108.15, openai-php raises `ErrorException` with status 422 and `getErrorType()`
`budget_exceeded`. Before this decision temari read that as a terminal failure: the block failed
and dead-lettered.

## Decision

**1. The refusal is its own failure.** [`AzureFailureMapper::map()`](app/Services/AI/AzureFailureMapper.php)
maps an `ErrorException` whose error type is `budget_exceeded` to
[GatewayBudgetExceededException](app/Exceptions/AI/GatewayBudgetExceededException.php). It matches
the type, never the message, and the exception is neither transient nor terminal. It never counts
toward the config circuit breaker. The mapper also reads LiteLLM's `ContentPolicyViolationError`
message prefix as a content-filter rejection, since through the proxy the error code is the HTTP
status rather than `content_filter`.

**2. A durable pause, tripped in one place.** [GatewayBudgetPause](app/Services/AI/GatewayBudgetPause.php)
keeps its trip time in `app_config`, like the config breaker. `AgentLoop::createResponse()` trips it
on a refusal. `trip()` returns true only for the call that moves it from lifted to tripped, under a
lock, so concurrent workers raise one alert between them: that call records the
[CostCeilingLedger](app/Services/AI/CostCeilingLedger.php) trip and sends
[`MaintainerAlerter::gatewayBudgetSpent()`](app/Services/Ops/MaintainerAlerter.php), naming how
many non-demo athletes are now served rule-based. It is temari's only push for the event:
`syncPauseState()` records the `cost_ceiling` pause but sends no "stopped narrating" or "narrating
again" push for it. homeward also alerts and names the key; both are intended.

**3. The gate reads the pause.** `NarrationGate::dailyCostCeilingExceeded()` asks
`GatewayBudgetPause::isTripped()` where it used to sum app-wide spend. Everything the old total
did still holds, because it goes through the same branch: pending blocks are filled rule-based,
a `Failed` row stays `Failed`, callers with no athlete in hand are paused, the demo is served
rule-based regardless, and `pauseReason()` still reports `cost_ceiling`. The per-athlete ceiling,
its today-only override and the replay cap are unchanged. `daily_cost_ceiling_total` and the 80%
`totalCeilingApproaching()` warning are deleted.

**4. The call that hit the refusal degrades like a call that found the pause first.**
`AnalyzeBaseJob::degradeToRuleBased()` serves a row job's row or a group job's pending rows through
`AnalysisRowState::degradeToRuleBased()`, so they are never failed, never dead-lettered, and burn
no queue retry. `AnswerRunQuestionJob` gives its rule-based answer. The eval command is the one
caller with nothing to degrade: it records the refusal as that fixture's failure.

**5. An hourly probe lifts it.** While the pause is the only stop, `ai:self-heal`
([SelfHealCommand](app/Console/Commands/AI/SelfHealCommand.php)) calls
[`SelfHealer::probeGatewayBudget()`](app/Services/AI/SelfHealer.php): one `budget_probe` call
through `StructuredChatCaller`, so it is throttled, metered at its reported cost and breaker-aware.
Any answer but a refusal lifts the pause and logs `ai.gateway_budget_resumed`, with the probe's
failure, if any, as `probe_failure`: a failed decode, a 429, a 5xx or a 401/403 all mean tokengate
let the call past its budget check, and the config breaker gates narration on its own. A probe that
never reaches tokengate (an `OpenAI\Exceptions\TransporterException` anywhere in its cause chain:
connection refused, DNS, read timeout) proves nothing, so it leaves the pause tripped and logs
`ai.gateway_budget_probe_unreachable`. A refusal leaves it tripped, and `trip()` returning false keeps it from alerting again. The pause no longer lifts at midnight, because tokengate resets the budget on its own
clock. Blocks already served rule-based are not re-dispatched, as with every ceiling-degraded block
([[failed-during-a-pause-retried-once-on-resume]]).

**6. Spend and pause state, no budget meter.** `/devtools/narration` keeps today's spend and token
figures and, while paused, says so with the trip time ([TodayPanel](resources/js/components/narration/TodayPanel.tsx),
[FaultStrip](resources/js/components/narration/FaultStrip.tsx), fed by
[TokenUsageReport](app/Services/AI/TokenUsageReport.php)'s `budget.gatewayPausedAt`). Pulse's
Burn-down card drops its LLM bar, the AI pipeline card drops its ceiling figure, and the spend
digest drops its "of $X" headline. The budget itself is read in tokengate.

## Consequences

- **Enables:** one owner for the app-wide limit, set where the money is spent, and a spent key
  degrades narration instead of dead-lettering it.
- **Costs:** temari cannot warn before the budget runs out; the 80% warning comes from homeward
  only. The probe bills one small call an hour while the budget is spent, and only then.
- **Gotchas:** a refusal reaches temari only on a call, so a pause trips on the first refused call
  after the budget runs out, and a call already past its first step when it is refused has billed
  those steps. The pause lifts at most an hour after tokengate resets the budget.

## See also

- [[app-wide-ceiling-above-the-per-athlete-one]] — the configured total this replaces
- [[cost-ceiling-degrades-to-rule-based]] — what a hit spend stop does, shared by the pause
- [[llm-calls-go-through-tokengate]] · [[llm-cost-comes-from-the-gateway]]
