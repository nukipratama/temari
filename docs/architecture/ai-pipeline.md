---
title: AI narration pipeline
description: How AI copy flows from a narrator through a queued job into an Analysis row, with cadence, chaining, idempotency, cost ceilings, bounded self-heal, manual retry, and dead-lettering.
tags: [architecture, ai]
status: living
reviewed: 2026-11-09
code_refs:
  - app/Services/AI/AnalysisService.php
  - app/Services/AI/AnalysisDispatcher.php
  - app/Services/AI/AnalysisRowState.php
  - app/Services/AI/ChainResolver.php
  - app/Services/AI/AnalysisType.php
  - app/Services/AI/AnalysisStatus.php
  - app/Jobs/AI/AnalyzeBaseJob.php
  - app/Services/AI/GatewayBudgetPause.php
  - app/Jobs/AI/AnalyzeGroupJob.php
  - app/Jobs/AI/AnalyzeRowJob.php
  - app/Jobs/AI/AnalyzeActivityJob.php
  - app/Jobs/AI/AnalyzeWeeklyRecapJob.php
  - app/Models/AI/Analysis.php
  - app/Http/Controllers/Api/AnalysisController.php
  - config/ai.php
  - config/llm.php
  - config/horizon.php
  - routes/console.php
---

# AI narration pipeline

Every piece of AI-written *narration* in the app is one row in the `ai_analyses` table, modelled by [Analysis](app/Models/AI/Analysis.php). A row is identified by `(subject_type, subject_id, analysis_type, discriminator)` and carries a `status`, the generated `content`, and bookkeeping (`attempts`, `queued_at`, `generated_at`, `error`). The pipeline's job is to move that row through its lifecycle and fill `content` exactly once per intended regeneration. See [[data-model]] for the table.

The one AI surface **outside** this model is the scoped per-run Q&A ([[run-qa]]): a run accumulates many questions with different text, which the one-row-per-key model cannot hold, so it stores its own rows and dispatches its own job. It still reuses the narrator, the agent loop and the metering described here — see [[scoped-run-qa-not-an-analysis-row]].

## The shape

```
narrator (LLM)             ->  queued Job  ->  AnalysisRowState marks the row  ->  Analysis row (Done)
```

- **Narrators** ([app/Services/AI/Narrators/](app/Services/AI/Narrators/PostRunSpeechNarrator.php)) own the prompt + the LLM call for one kind of copy and return a string.
- **Jobs** ([app/Jobs/AI/](app/Jobs/AI/AnalyzeRowJob.php)) run on the queue, call the narrator, and settle the row.
- **[AnalysisService](app/Services/AI/AnalysisService.php)** is the public entry point: callers request narration through it, and it routes each request to the dispatcher.
- **[AnalysisDispatcher](app/Services/AI/AnalysisDispatcher.php)** decides whether to dispatch, applies the dispatch-time cost guards, and queues the job.
- **[AnalysisRowState](app/Services/AI/AnalysisRowState.php)** is the only writer of row state: it upserts and claims rows and marks them `Queued`/`Processing`/`Done`/`Failed`. The dependencies run one way, service to dispatcher to row state; the one step back up, a straddled early-pass row asking to be narrated again, goes through the `EarlyPassStraddled` event and its synchronous [RenarrateOnEarlyPassStraddled](app/Listeners/RenarrateOnEarlyPassStraddled.php) listener.

## AnalysisType and cadence

The full catalogue of copy kinds lives in the [AnalysisType](app/Services/AI/AnalysisType.php) enum (don't hand-copy the cases; they change). Each case answers a few questions in one place:

- How often a type (re)generates isn't a property on the enum: per-activity types fire on every ingest via the post-ingest cascade, daily/weekly/monthly types are deferred to the scheduled commands in [routes/console.php](routes/console.php) so a multi-run window isn't re-billed per run, and on-demand types only fire on an explicit user click. See [[llm-triggers]] for the origin each type actually dispatches from.
- `jobClass()` maps the type to its concrete [AnalyzeBaseJob](app/Jobs/AI/AnalyzeBaseJob.php) subclass.
- `subjectType()` maps it to a model class or a synthetic string subject (e.g. `briefing_user_day`, `monthly_recap_user_month`) — the subject for daily/weekly/monthly copy is a user+period token, not a row.
- `isChained()`, `isZoneDependent()` are flags consumed below. PostRunSpeech and the retired RunInsight are zone-dependent unconditionally: their rows carry no flag saying whether a `zone:<z>` claim was used, and a false "calculated with old zones" hint costs nothing while a missed one would show numbers computed under zones the user has since changed.

Recurring recap windows are modelled by [RecapPeriod](app/Services/AI/RecapPeriod.php) — it resolves the current open period's boundaries (e.g. which ISO week is "this week", which calendar month is "this month") and is used by the scheduled commands and `AnalysisController::trigger()` to gate deferred dispatch (see [[deferred-recap-windowing]]).

## Group jobs vs row jobs

There are two job base classes, both extending [AnalyzeBaseJob](app/Jobs/AI/AnalyzeBaseJob.php):

- **[AnalyzeRowJob](app/Jobs/AI/AnalyzeRowJob.php)** carries a single `analysisId`, generates one row's content, marks it `Done`. Most types use this.
- **[AnalyzeGroupJob](app/Jobs/AI/AnalyzeGroupJob.php)** carries `(subjectId, discriminator)` and narrates several rows of one subject together. [AnalyzeActivityJob](app/Jobs/AI/AnalyzeActivityJob.php) is the only group, and since the run insight merged into the post-run speech it holds that one row: it generates the speech when the job deadline has room, and leaves it Pending for self-heal when its worst-case call cannot fit. Which types belong to a group is the single source of truth `AnalysisType::groupJobClass()`; `AnalyzeGroupJob::groupedTypes()` derives from it. The retired `RunInsight` has no group and no job (`jobClass()` throws), so an old run's row is never touched by a re-run.

`AnalysisService::request()` routes to `AnalysisDispatcher::dispatchGroup()` when the type has a group job, else `dispatchRow()`.

## Dispatch, idempotency, and the cost ceiling

`AnalysisService::request()` upserts the row (`firstOrCreate`) and only dispatches when `NarrationGate::autoDispatchEnabled()` is true AND the row actually needs work. The guards (see [[idempotent-dispatch-cost-ceiling]]):

- **Idempotency at upsert** — row jobs use `AnalysisRowState::claimForDispatch()`'s conditional update over a Pending/Failed row. Group jobs lock the full sibling set in one transaction (`claimGroupForDispatch()`), assign a shared generation token, and queue the eligible rows together; they dispatch only when no sibling is already Queued or Processing. `wasRecentlyCreated` is true only for rows this call inserted, even when another caller wins an `INSERT IGNORE` race. A `Done` or `Queued` row is left alone unless explicitly invalidated, so a same-day re-run of the daily briefing dispatches only the still-missing types.
- **Idempotency at execution** — jobs carry their generation token, and every state write checks that the row still has that token. Group jobs also require the token on every sibling before starting. A stale job exits without changing the newer generation, while `AnalyzeRowJob::handle()` and `AnalyzeGroupJob::handle()` still early-exit for rows already `Done`.
- **Atomic attempts** — each real run increments `attempts` in the database instead of writing a value calculated from a stale model, so concurrent claims cannot lose an increment.
- **`afterCommit()`** — `dispatchPending()` defers the enqueue until the surrounding DB transaction commits, so a job can't run before (or be orphaned by a rollback of) the row it targets.
- **Daily cost ceiling, per athlete** — `autoDispatchEnabled()` splits into `dispatchAllowedIgnoringBudget()` and `dailyCostCeilingExceeded()`. `llm.daily_cost_ceiling_per_user` defaults to **$1.00/athlete/day** (an operator can set a today-only override per athlete); the athlete is resolved from the row's subject via [AnalysisSubjectMap::ownerId()](app/Services/AI/AnalysisSubjectMap.php) at both dispatch sites. Once *that athlete's* spend today exceeds it, auto-dispatch is skipped until midnight resets the daily cost, and — because the budget is the *only* stop that resolves on a clock rather than on a fix — a `Pending` row is filled from the rule-based filler and marked `Done` instead of resting `Pending` (a `Failed` row is excluded, so a real fault keeps its dead-letter visibility) (`AnalysisService::costCeilingDegraded()` / `AnalysisRowState::degradeToRuleBased()`, and the same branch in `haltForPausedGeneration()` for an already-queued job). Every other stop still pauses to `Pending`; see [[cost-ceiling-degrades-to-rule-based]]. The trip time and the resulting fill count are recorded per day by [CostCeilingLedger](app/Services/AI/CostCeilingLedger.php) and shown on `/devtools/narration`. A null ceiling never gates. The `analytics` aggregate behind it is memoized per scope *and per athlete*: `AnalysisService`, `AnalysisDispatcher` and `AnalysisRowState` are `scoped` bindings, so one HTTP request or one queue job reads a given athlete's day spend once however many rows it fans out over (an ingest asked ~6 times before); a scope touching several athletes reads one aggregate each. Only the cost read is memoized — the kill switch, the config breaker and the gateway budget pause stay live, so a breaker reset or a lift still resumes generation mid-scope. Nothing bills inside that scope: dispatch only enqueues, and the gate that actually guards spend is `haltForPausedGeneration()` in the analyze job, which runs in a separate process with its own fresh read. Manual triggers stay refused past the athlete's own ceiling (`generationPaused($userId)` still counts it), so the degrade is not a bypass. Above the per-athlete slice sits tokengate's key budget. A budget refusal (HTTP 422, error type `budget_exceeded`, mapped by [LlmFailureMapper](app/Services/AI/LlmFailureMapper.php) to `GatewayBudgetExceededException`) trips [GatewayBudgetPause](app/Services/AI/GatewayBudgetPause.php) in `AgentLoop::createResponse()`, and `dailyCostCeilingExceeded()` checks that pause first: while it holds every athlete degrades the same way, callers with no athlete in hand (the /pulse status line, `ai:self-heal`) are paused too, and the trip sends one maintainer alert. The call that was refused degrades its own rows the same way (`AnalyzeBaseJob::degradeToRuleBased()`), so it never fails or dead-letters. The pause lifts when `ai:self-heal` sends a `budget_probe` call tokengate does not refuse, not at midnight; see [[gateway-budget-is-the-app-wide-cap]]. A replay (`AnalysisOrigin::Replay`) is measured against its own `llm.replay_daily_cap` and the budget pause, never the athlete's slice.
- **Per-block agent budget** — the ceiling above is read once, *before* the job is queued, so it cannot stop a tool-calling narration mid-run. `ai.agent.max_steps` / `ai.agent.max_tokens` in [config/ai.php](config/ai.php) bound one block instead; see [[narration-agents-on-openai-php]]. `max_steps` is only the **default**: it is sized for the widest toolbox (PostRunSpeech's fourteen tools), and every extra turn re-bills the whole prompt prefix including the persona, so a narrator holding one or two tools tightens it through `ChatCallOptions::$maxSteps` ([ChatCallOptions](app/Services/AI/ChatCallOptions.php) → [AgentBudget::fromConfig](app/Services/AI/Agent/AgentBudget.php)). The floor for an override is `2 * (tools + 1)` — one pass is at most `tools + 1` turns since every tool is argument-free and worth calling once, and the content-filter retry replays that pass on the same budget, so anything tighter would have the retry answer with no readings at all.
- **Wall-clock deadline** — steps and tokens bound what a run *costs*, not how long it *holds a worker*: `max_steps` alone allows `max_steps * llm.timeout` (10 x 90 s = 900 s) against a 360 s worker timeout, and a worker kill lands mid-request, with the step billed and the block empty. `ai.agent.deadline_seconds` ([config/ai.php](config/ai.php), 240 s) is checked before every LLM request ([AgentLoop](app/Services/AI/Agent/AgentLoop.php), [AgentBudget](app/Services/AI/Agent/AgentBudget.php)). Activity groups share one deadline from job start with a 10 s safety margin; the speech receives only the time left, and is skipped unless its full configured deadline plus one request timeout fits. A single narrator can overshoot its deadline by the request already in flight, so `deadline_seconds + llm.timeout + safety margin` must stay under the supervisor timeout; [AgentDeadlineFitsWorkerTest](tests/Unit/Architecture/AgentDeadlineFitsWorkerTest.php) checks the single-call and multi-call bounds, and that `queue.connections.redis.retry_after` stays above every worker timeout. The per-request timeout is *not* narrowed to the remaining budget: a cut-off request surfaces as a `TransporterException`, which the taxonomy reads as transient and retries — the opposite of giving up.
- **Metering survives failure.** `StructuredChatCaller` writes the usage row from a `finally`, so a run that dies mid-loop still reports the turns it already burned. It used to record only after a successful decode, which meant a flaky row under-reported roughly `TRIES` times its real spend — to the very ceiling above, which reads that table. A run with no completed turn writes nothing. Each row also carries `cached_tokens`, `reasoning_tokens`, `steps` and `cost_usd`, the USD the gateway reported for the run's turns ([[llm-cost-comes-from-the-gateway]]).

**Queue.** Every analyze job declares `$queue = 'ai'` on [AnalyzeBaseJob](app/Jobs/AI/AnalyzeBaseJob.php) — not configurable, since there is one right answer. The `supervisor-ai` Horizon supervisor ([config/horizon.php](config/horizon.php)) serves it at a 360 s timeout against the 60 s the rest of the queue lives by, because a tool-calling run takes several LLM round trips. That timeout is the outer safety margin behind the run's own wall-clock deadline (above), not the real bound. Production splits the container's 4 workers 2/2, so a narration backlog can never occupy every worker and stall Strava ingest behind it.

**Completion side effect (notifications).** `AnalysisRowState::markDone()` fans out an `AnalysisReadyNotification` for the notifiable types — a queued Laravel notification — gated on registered-type (`NotificationEligibility::isNotifiable()`) + not under `withoutDispatching` (so the demo seed never notifies); it resolves the owner and calls `$user->notify(...->afterCommit())`. The notification's `via()` owns the rest of the gating (demo / configured bot token / non-revoked connection / recency / master-switch opt-in), and the `TelegramChannel` holds the `notification_deliveries` unique `(analysis_id, channel)` claim, so a Horizon retry of an AI job (which re-runs `markDone`) never double-messages. A second channel (web push) fans out from the same `via()`. See [[telegram-notifications]].

## Chained narration

Some kinds are "connected" — each link reads the previous same-kind narrative and may only be narrated after its chronological predecessor is `Done`. `AnalysisType::isChained()` lists them (weekly recap, monthly recap, and the per-activity group). See [[chained-narration]].

Propagation is a hook fired after a row/group completes: `AnalyzeRowJob::afterDone()` (e.g. [AnalyzeWeeklyRecapJob](app/Jobs/AI/AnalyzeWeeklyRecapJob.php) dispatches the next Pending week) and the group-level `AnalyzeGroupJob::afterGroupDone()` (e.g. [AnalyzeActivityJob](app/Jobs/AI/AnalyzeActivityJob.php) dispatches the next chronological activity group). Both:

- dispatch the successor with `invalidate: false`, so under a tripped cost ceiling or AI-off env the dispatch is a clean no-op and the chain **pauses** (rows stay Pending) rather than injecting filler;
- are **best-effort** — any error is logged and swallowed so a chain-advance failure never flips an already-billed Done row back to Failed.

A stalled block is re-kicked hourly by the `ai:self-heal` command ([SelfHealCommand](app/Console/Commands/AI/SelfHealCommand.php)) in [routes/console.php](routes/console.php): it re-dispatches the earliest stalled block per user (the chains, plus the standalone card-flavor narration) with `invalidate:false` so it never re-bills, early-exits while generation is paused (after sending one probe call first when tokengate's budget pause is the only stop), and bounds Failed retries by `Analysis::MAX_SELF_HEAL_ATTEMPTS` before dead-lettering (see below).

*Which* link either path targets is resolved in one place, [ChainResolver](app/Services/AI/ChainResolver.php) — but by two deliberately different predicates, and they are not interchangeable. A user click resumes the earliest **unfilled** link (no Done recap, whatever its attempt count); the hourly sweep only re-kicks the earliest **stalled** one (Pending or Failed *under* the retry budget, demo users excluded). That gap is the dead-letter: a block that burned its budget is re-armable by hand, and the automatic net reaches it again only for the one attempt after a pause lifts (below).

## Deferred recaps (windowing)

The still-open current week/month never narrates on demand — its recap row is staged `Pending` (via `AnalysisService::requestDeferred()`) and filled only once the period closes: by `ai:weekly-recap` (Monday 00:16) or the hourly `ai:self-heal` for a week, and by `ai:self-heal` alone for a month, in [routes/console.php](routes/console.php). `AnalysisController::trigger()` guards this with `AnalysisService::isStillOpenRecapPeriod()`, returning the inert row unchanged. A Pending recap for the open window is therefore expected, not a backlog. See [[deferred-recap-windowing]].

## Retry: bounded, then manual

A `Failed` block gets a bounded automatic retry from `ai:self-heal` (above) and then dead-letters; after that only a person re-arms it, with one exception: when a non-ceiling pause lifts, an active athlete's block that failed from one sweep before the pause began is set one attempt short of the limit and re-dispatched once ([SelfHealer::retryFailedDuringPause()](app/Services/AI/SelfHealer.php), [[failed-during-a-pause-retried-once-on-resume]]). The bound, not a no-retry rule, is what keeps LLM cost predictable. See [[bounded-self-heal-and-dead-letter]] and [[per-block-manual-retry]].

- **Failure model** — [AnalyzeBaseJob](app/Jobs/AI/AnalyzeBaseJob.php) sets `#[Tries]` and `#[Backoff]` from its `TRIES` (3) and `BACKOFF_SECONDS` constants, and a `#[Timeout]` equal to the `supervisor-ai` worker timeout (360 s). `settleFailure()` re-queues + releases a `TransientUpstreamException` (429/5xx/timeout, honoring `Retry-After` capped at 600s) while a try remains; a terminal `UnavailableException` (bad schema / malformed JSON) is swallowed so the worker stops; anything else is rethrown into `failed_jobs`. The `failed()` hook marks a row stuck in `Processing` (worker died) back to `Failed` so it becomes re-dispatchable.
- **One budget, not two** — `TRIES` and `Analysis::MAX_SELF_HEAL_ATTEMPTS` are not independent ceilings that multiply. `attempts` bumps once per real run (`markProcessing`), so both draw from it: `settleFailure()` stops releasing once the row's budget is spent, and `haltForSpentRetryBudget()` ([AnalyzeBaseJob](app/Jobs/AI/AnalyzeBaseJob.php)) refuses a queue-driven re-entry — a rethrow being retried, or a run whose worker died mid-flight — that the budget can no longer pay for, settling the row `Failed` so it dead-letters rather than resting where no sweep can see it. Total billed LLM runs a block can fail in a row is therefore exactly `MAX_SELF_HEAL_ATTEMPTS`, plus one for each real pause it failed during: `markDone()` resets `attempts` when the row lands, and short of that only a person re-arms it — an invalidation whose declared origin is `AnalysisOrigin::User` resets `attempts`, a system re-narration does not ([[dispatch-claims-the-row]]). Every *dispatch* marks its row `Queued` first, which is what separates a human "Try again" (still runs) from the queue re-entering a row it already failed. A **paused** row never reaches `markProcessing`, so a pause of any length costs nothing and can never dead-letter a block.
- **Retry path** — a failed block shows a "Try again" empty state; the user re-dispatches via `POST` to `AnalysisController::trigger()`. For chained kinds, a click does **not** narrate the clicked row in isolation — [ChainResolver](app/Services/AI/ChainResolver.php)`::earliestUnfilledLink()` resumes the earliest unfilled link forward (`invalidate: false`, no re-bill of Done siblings), and only a genuine chain **head** regenerate (`isHeadRegenerate()`) re-narrates that exact row with `invalidate: true`. A `cooldownRemaining()` (a 15-minute Redis-backed [Cooldown](app/Support/Cooldown.php) opened at `markDone` for a user-started narration only) suppresses rapid re-triggers; a system narration opens none, so Reread works right after it. Developers can also retry from Horizon's failed-jobs tab.
- **Paused trigger** — while `generationPaused()` (the same signal behind the `aiPaused` shared prop), `trigger()` refuses with **409** carrying the current row payload, ahead of the chain-resume and zone-recompute branches: no row is staged, nothing is invalidated, no cooldown moves. The client hides the affordance already, so the 409 only catches a hand-crafted POST or a pause that flipped after page load; [useAnalysisTrigger](resources/js/hooks/useAnalysisTrigger.ts) treats it as benign (restores the server status, no error state) and reloads so `aiPaused` catches up. The **demo** branch sits ahead of the guard: a demo "Reread" is a rule-based fill, not an LLM dispatch, so it keeps working while paused.

## Rule-based fallback (gateway unconfigured)

LLM calls go through an OpenAI-compatible client ([LlmClient](app/Services/AI/LlmClient.php)) pointed at the tokengate gateway ([[llm-calls-go-through-tokengate]]), configured by [config/llm.php](config/llm.php) (host + key, and the `smart`/`fast` tier each kind runs on; see [[narrator-tiers-are-reviewed-config]]). When `llm.uri` or `llm.api_key` is empty, `autoDispatchEnabled()` returns false and **no job is dispatched** — rows stay `Pending` (dev/demo without credentials).

Two distinct things still produce content without the LLM:

1. **Every live type is narrated.** The run-insight blocks were the last types filled inline from arithmetic; their claims come from the post-run speech's call now, so there is no longer a no-queue, no-token path in `dispatchRow()`. **A real account's block is templated only past a cost ceiling.** When generation is paused (AI off / gateway unset / config breaker tripped) a single-row LLM block stays honestly `Pending` (an existing Done keeps its real prose) and `ai:self-heal` fills it once generation resumes. Past the per-athlete or app-wide cost ceiling a `Pending` block is instead filled rule-based and marked `Done` (see the ceiling bullet above). A block that reaches the LLM and keeps failing is bounded by `Analysis::MAX_SELF_HEAL_ATTEMPTS`, then **dead-lettered** — surfaced per-user on `/devtools/narration` ([NarrationOverviewController](app/Http/Controllers/NarrationOverviewController.php)) with a manual "Try again" that re-arms the budget.
2. **Demo seed** — the demo seeder backfills every Analysis row through [RuleBasedNarrationFiller](app/Services/AI/RuleBased/RuleBasedNarrationFiller.php) under `AnalysisService::withoutDispatching()`, so seeding spends no tokens (on a real account the filler runs only past a cost ceiling). The "Reread" button stays live for the demo, but its trigger is filled rule-based instead of dispatching, so it spends no tokens either — see [[demo-triggers-served-rule-based]].

## What the prompts and schemas were measured to need

Findings from live output that explain why a narrator's schema or prompt is shaped the way it is. [NarratorsCoverageTest](tests/Unit/Services/AI/Narrators/NarratorsCoverageTest.php) pins each one.

- **A schema bounds the numbers; a prose rule does not.** Three separate no-stacking rules in the [TrendReadNarrator](app/Services/AI/Narrators/TrendReadNarrator.php) prompt still produced 4-5 metric families and 9-10 numbers against a stated ceiling of 3. Making the model name its one reading in the schema before writing brought that to 1.5 families and 2.2 numbers. The enum is the mechanism: a family added to the prompt without a matching enum value is unpickable, silently. [ProfileVoiceNarrator](app/Services/AI/Narrators/ProfileVoiceNarrator.php) takes the same route, with two required evidence slots and nothing else quotable, after live output stacked four figures.
- **A one-turn tool plan caps the agent at two steps.** Across 830 production rows, the prompts of RunInsight, PostRunSpeech, ProfileVoice, CardFlavor and BriefingMascotVoice taught the model to front-load every tool call into one turn and stop, so each landed on exactly 2 steps against a 4-8 step budget. [AgentLoop](app/Services/AI/Agent/AgentLoop.php) supports more steps, so the fix is prompt wording, not loop code.
- **A data list that reads as already given suppresses tool calls.** The same production audit found that 6-27% of live calls from three tool-holding narrators, the weekly and monthly recaps among them, made zero tool calls, because the prompt's scope and data list read as if the numbers had been handed over, and the prompt never named its tool. Each recap prompt now names its tool (`get_week_totals`, `get_month_totals`) and says the data is not handed up front.
- **A missing sensor is not a claim.** The old fixed three-slot run-insight schema needed the prompt to redirect "technical" and "zones" around a missing sensor, and that wording had to be validated twice against production. Adaptive claims move the guarantee into code: an anchor with no real reading behind it is not a candidate, and the anchor resolver ([RunAnchorResolver](app/Services/AI/Anchor/RunAnchorResolver.php)) drops it even when the model emits it.

## See also

- [[llm-triggers]] — the other half of this note: the full inventory of what can call a model, who *starts* a dispatch, and everything that stops one.
- [[run-ingest-pipeline]] — what triggers the post-ingest cascade that calls `request()`.
- [[analytics-db]] — `ai_token_usages` metering that backs the daily cost ceiling.
- [[data-model]] — the `ai_analyses` table.
- [[run-qa]] — the one AI surface that reuses this machinery without using the row model.
